<?php

/**
 * Legal hold checks reuse work (DirListings, one holds read per check). Nothing
 * reused may outlive the change that makes it wrong: a rename or a new entry in
 * a listed folder, a swapped folder, a hold placed or released in the same
 * request.
 *
 * The DirListings block hands contains() the lstat() of the NEW entry, which is
 * what a case-insensitive filesystem opens under the old name, so it also runs on
 * a case-sensitive one.
 *
 * Usage: php packages/core/tests/integration/test-legal-hold-check-cache.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use FluxFiles\ApiException;
use FluxFiles\Claims;
use FluxFiles\DirListings;
use FluxFiles\DiskManager;
use FluxFiles\FileManager;
use FluxFiles\StorageMetadataHandler;

$green = "\033[32m"; $red = "\033[31m"; $yellow = "\033[33m"; $reset = "\033[0m";
$passed = 0; $failed = 0;

function test(string $name, callable $fn): void
{
    global $passed, $failed, $green, $red, $reset;
    try { $fn(); echo "  {$green}PASS{$reset} {$name}\n"; $passed++; }
    catch (\Throwable $e) { echo "  {$red}FAIL{$reset} {$name}: {$e->getMessage()}\n"; $failed++; }
}
function assertTrue($c, string $m = ''): void { if (!$c) throw new \RuntimeException($m ?: 'expected true'); }
function assertEqual($e, $a, string $m = ''): void { if ($e !== $a) throw new \RuntimeException($m ?: 'expected ' . json_encode($e) . ' got ' . json_encode($a)); }

$tmpRoots = [];
register_shutdown_function(static function () use (&$tmpRoots): void {
    foreach ($tmpRoots as $dir) {
        if (!is_dir($dir)) {
            continue;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $entry) {
            $entry->isDir() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
        }
        @rmdir($dir);
    }
});

function tmpRoot(): string
{
    global $tmpRoots;
    $root = sys_get_temp_dir() . '/fluxfiles-hold-cache-' . bin2hex(random_bytes(6));
    mkdir($root, 0777, true);
    $tmpRoots[] = $root;
    return $root;
}

function entry(string $path): array
{
    clearstatcache(true, $path);
    $stat = lstat($path);
    assertTrue($stat !== false, "no entry at {$path}");
    return $stat;
}

/**
 * A folder whose files are older than the filesystem time of the folder itself,
 * so that a listing of it is served from the cache.
 *
 * @param list<string> $folders
 */
function aged(array $folders): string
{
    $root = tmpRoot();
    foreach ($folders as $folder) {
        mkdir("{$root}/{$folder}");
        file_put_contents("{$root}/{$folder}/a.txt", 'a');
        file_put_contents("{$root}/{$folder}/b.txt", 'b');
    }
    sleep(1);
    foreach ($folders as $folder) {
        file_put_contents("{$root}/{$folder}/newer.txt", 'n');
    }
    return $root;
}

function isCached(DirListings $listings, string $dir): bool
{
    $p = new \ReflectionProperty(DirListings::class, 'dirs');
    $p->setAccessible(true);
    return isset($p->getValue($listings)[$dir]);
}

/** @return array{0:FileManager,1:string,2:StorageMetadataHandler} fm, disk root, metadata */
function makeFM(): array
{
    $root = tmpRoot();
    $dm = new DiskManager(['local' => ['driver' => 'local', 'root' => $root, 'url' => '/storage']]);
    $meta = new StorageMetadataHandler($dm);
    $claims = new Claims('tester', ['read', 'write', 'delete'], ['local'], '', 50, null, 0);
    mkdir("{$root}/docs");
    foreach (['a.txt', 'b.txt', 'c.txt', 'held.txt'] as $name) {
        file_put_contents("{$root}/docs/{$name}", $name);
    }
    return [new FileManager($dm, $claims, $meta), $root, $meta];
}

function placeHold(StorageMetadataHandler $meta, string $path, string $id = 'h1'): void
{
    $meta->addHold('local', $id, [
        'path' => $path, 'is_dir' => false, 'disk' => 'local', 'reason' => 'test', 'placed_by' => 'admin',
        'placed_at' => time(), 'released_at' => null, 'released_by' => null, 'release_reason' => null,
    ]);
}

/** @return ?string the error code a removal of $key answered, null when it went through */
function remove(FileManager $fm, string $key, string $mode = 'delete'): ?string
{
    $code = null;
    $fm->removeKeys('local', [$key], $mode, static function (string $k, string $rel, ?ApiException $e) use (&$code): void {
        $code = $e === null ? null : $e->getErrorCode();
    });
    return $code;
}

// HFS+, exFAT and FAT32 keep the ctime on rename: there a cached listing cannot
// see a rename made outside the disk adapter (documented in DirListings).
$probe = tmpRoot();
file_put_contents("{$probe}/before", 'x');
$ctime = entry("{$probe}/before")['ctime'];
sleep(2); // FAT timestamps are that coarse
rename("{$probe}/before", "{$probe}/after");
$renameSetsCtime = entry("{$probe}/after")['ctime'] !== $ctime;

/** For cases that rely on a rename made outside the disk adapter being seen. */
function testExternalRename(string $name, callable $fn): void
{
    global $renameSetsCtime, $yellow, $reset;
    if ($renameSetsCtime) {
        test($name, $fn);
    } else {
        echo "  {$yellow}SKIP{$reset} {$name}: rename leaves ctime unchanged on this filesystem\n";
    }
}

echo "\nDirListings\n";

test('a listed name is answered from the cache', function () {
    $root = aged(['d']);
    $l = new DirListings();
    assertEqual(true, $l->contains("{$root}/d", 'a.txt', entry("{$root}/d/a.txt")));
    assertTrue(isCached($l, "{$root}/d"), PHP_OS_FAMILY === 'Windows' ? '' : 'nothing was cached');
    assertEqual(true, $l->contains("{$root}/d", 'b.txt', entry("{$root}/d/b.txt")));
});

testExternalRename('a case-only rename after the listing is seen', function () {
    $root = aged(['d']);
    $l = new DirListings();
    $l->contains("{$root}/d", 'a.txt', entry("{$root}/d/a.txt"));
    rename("{$root}/d/a.txt", "{$root}/d/A.txt");
    assertEqual(false, $l->contains("{$root}/d", 'a.txt', entry("{$root}/d/A.txt")));
});

test('a name removed and created again in another case is seen', function () {
    $root = aged(['d']);
    $l = new DirListings();
    $l->contains("{$root}/d", 'a.txt', entry("{$root}/d/a.txt"));
    unlink("{$root}/d/a.txt");
    file_put_contents("{$root}/d/A.txt", 'new');
    assertEqual(false, $l->contains("{$root}/d", 'a.txt', entry("{$root}/d/A.txt")));
});

testExternalRename('an old file renamed onto a removed name is seen', function () {
    $root = aged(['d']);
    $l = new DirListings();
    $l->contains("{$root}/d", 'a.txt', entry("{$root}/d/a.txt"));
    unlink("{$root}/d/a.txt");
    rename("{$root}/d/b.txt", "{$root}/d/A.txt");
    assertEqual(false, $l->contains("{$root}/d", 'a.txt', entry("{$root}/d/A.txt")));
});

test('changes in the same second as the listing are seen', function () {
    $root = tmpRoot();
    file_put_contents("{$root}/a.txt", 'a');
    $l = new DirListings();
    assertEqual(true, $l->contains($root, 'a.txt', entry("{$root}/a.txt")));
    rename("{$root}/a.txt", "{$root}/A.txt");
    assertEqual(false, $l->contains($root, 'a.txt', entry("{$root}/A.txt")));
});

test('another folder moved into the place of a listed one is seen', function () {
    $root = aged(['d', 'e']);
    rename("{$root}/e/a.txt", "{$root}/e/A.txt");
    sleep(1);
    file_put_contents("{$root}/e/later.txt", 'n');
    $l = new DirListings();
    $l->contains("{$root}/d", 'a.txt', entry("{$root}/d/a.txt"));
    rename("{$root}/d", "{$root}/gone");
    rename("{$root}/e", "{$root}/d");
    assertEqual(false, $l->contains("{$root}/d", 'a.txt', entry("{$root}/d/A.txt")));
});

test('a removal reported by the disk adapter drops the name and the folders under it', function () {
    $root = aged(['d']);
    $l = new DirListings();
    $l->contains($root, 'd', entry("{$root}/d"));
    $l->contains("{$root}/d", 'a.txt', entry("{$root}/d/a.txt"));
    $l->forget("{$root}/d");
    assertTrue(!isCached($l, "{$root}/d"), 'listing of a removed folder kept');
    $p = new \ReflectionProperty(DirListings::class, 'dirs');
    $p->setAccessible(true);
    assertTrue(!isset($p->getValue($l)[$root]['names']['d']), 'removed name kept');
});

test('the cache is capped by the total number of names', function () {
    $root = aged(['d', 'e', 'f']); // same entries in each
    // Counted, not assumed: macOS adds "._" files to folders on FAT volumes.
    $l = new DirListings(2 * count(scandir("{$root}/d")) + 1);
    foreach (['d', 'e'] as $dir) {
        assertEqual(true, $l->contains("{$root}/{$dir}", 'a.txt', entry("{$root}/{$dir}/a.txt")));
    }
    if (PHP_OS_FAMILY === 'Windows') {
        return;
    }
    assertTrue(isCached($l, "{$root}/d") && isCached($l, "{$root}/e"), 'two folders fit');
    assertEqual(true, $l->contains("{$root}/f", 'a.txt', entry("{$root}/f/a.txt")));
    assertTrue(!isCached($l, "{$root}/d") && !isCached($l, "{$root}/e"), 'earlier listings not evicted');
    assertTrue(isCached($l, "{$root}/f"), 'the new listing is not cached');
    $single = new DirListings(2);
    assertEqual(true, $single->contains("{$root}/d", 'a.txt', entry("{$root}/d/a.txt")));
    assertTrue(isCached($single, "{$root}/d"), 'a folder over the cap is still kept, alone');
});

test('a very long path is folded but not memoized', function () {
    assertEqual(str_repeat('a', 2000), StorageMetadataHandler::canonicalHoldPath(str_repeat('A', 2000)));
    $before = memory_get_usage();
    for ($i = 0; $i < 100; $i++) {
        StorageMetadataHandler::canonicalHoldPath($i . str_repeat('x', 100000));
    }
    $retained = memory_get_usage() - $before;
    assertTrue($retained < 1000000, "{$retained} bytes retained");
});

echo "\nWithin one request\n";

// The other spelling only reaches the file where the filesystem folds case.
$probe = tmpRoot();
file_put_contents("{$probe}/probe", 'x');
$folds = file_exists("{$probe}/PROBE");

if ($folds) {
    test('a file renamed after its folder was checked keeps the stored-spelling rule', function () {
        [$fm, , $meta] = makeFM();
        placeHold($meta, 'docs/held.txt');
        sleep(1);
        assertEqual(null, remove($fm, 'docs/a.txt'), 'first removal');
        $fm->rename('local', 'docs/b.txt', 'moved.txt');
        assertEqual('path_case_mismatch', remove($fm, 'docs/MOVED.txt'));
        assertEqual(null, remove($fm, 'docs/moved.txt'), 'stored spelling');
    });

    test('a file created outside FileManager in the same request is caught', function () {
        [$fm, $root, $meta] = makeFM();
        placeHold($meta, 'docs/held.txt');
        sleep(1);
        assertEqual(null, remove($fm, 'docs/a.txt'), 'first removal');
        file_put_contents("{$root}/docs/New.txt", 'n');
        assertEqual('path_case_mismatch', remove($fm, 'docs/new.txt'));
    });

    testExternalRename('a file renamed outside FileManager in the same request is caught', function () {
        [$fm, $root, $meta] = makeFM();
        placeHold($meta, 'docs/held.txt');
        sleep(1);
        assertEqual(null, remove($fm, 'docs/a.txt'), 'first removal');
        rename("{$root}/docs/c.txt", "{$root}/docs/C.txt");
        assertEqual('path_case_mismatch', remove($fm, 'docs/c.txt'));
        assertTrue(is_file("{$root}/docs/C.txt"), 'file must still be there');
    });
} else {
    echo "  {$yellow}SKIP{$reset} stored-spelling cases: this filesystem is case-sensitive\n";
}

test('a hold placed between two removals of one bulk call is enforced', function () {
    [$fm, $root, $meta] = makeFM();
    $codes = [];
    $fm->removeKeys('local', ['docs/a.txt', 'docs/b.txt'], 'delete', function (string $k, string $rel, ?ApiException $e) use (&$codes, $meta): void {
        $codes[$k] = $e === null ? null : $e->getErrorCode();
        if ($k === 'docs/a.txt') {
            placeHold($meta, 'docs/b.txt');
        }
    });
    assertEqual(['docs/a.txt' => null, 'docs/b.txt' => 'legal_hold_active'], $codes);
    assertTrue(is_file("{$root}/docs/b.txt"));
});

test('a hold released in the same request no longer blocks', function () {
    [$fm, , $meta] = makeFM();
    placeHold($meta, 'docs/a.txt');
    assertEqual('legal_hold_active', remove($fm, 'docs/a.txt', 'trash'));
    $meta->releaseHold('local', 'h1', ['released_at' => time(), 'released_by' => 'admin', 'release_reason' => 'x']);
    assertEqual(null, remove($fm, 'docs/a.txt', 'trash'));
});

test('one check reads the holds once, and the next check reads them again', function () {
    $root = tmpRoot();
    file_put_contents("{$root}/a.txt", 'a');
    $dm = new DiskManager(['local' => ['driver' => 'local', 'root' => $root, 'url' => '/storage']]);
    $meta = new class($dm) extends StorageMetadataHandler {
        public int $reads = 0;
        protected function readHolds(string $disk): array
        {
            $this->reads++;
            return parent::readHolds($disk);
        }
    };
    $fm = new FileManager($dm, new Claims('tester', ['read', 'write', 'delete'], ['local'], '', 50, null, 0), $meta);
    foreach ([false, true] as $withHold) {
        if ($withHold) {
            placeHold($meta, 'other.txt');
        }
        foreach ([1, 2] as $ignored) {
            $meta->reads = 0;
            $fm->access()->assertNoActiveHold('local', 'a.txt');
            assertEqual(1, $meta->reads, 'assertNoActiveHold');
            $meta->reads = 0;
            $fm->access()->assertNoHoldIfExists('local', 'a.txt');
            assertEqual(1, $meta->reads, 'assertNoHoldIfExists');
            $meta->reads = 0;
            assertTrue(!$fm->isHeld('local', 'a.txt'));
            assertEqual(1, $meta->reads, 'isHeld');
        }
    }
});

test('a refused check leaves nothing pinned', function () {
    [$fm, , $meta] = makeFM();
    placeHold($meta, 'docs/a.txt');
    try {
        $fm->access()->assertNoActiveHold('local', 'docs/a.txt');
        assertTrue(false, 'expected a refusal');
    } catch (ApiException $e) {
        assertEqual('legal_hold_active', $e->getErrorCode());
    }
    placeHold($meta, 'docs/b.txt', 'h2');
    assertTrue($fm->isHeld('local', 'docs/b.txt'), 'the later hold must be read');
});

echo "\n  Total: " . ($passed + $failed) . "  Passed: {$passed}  Failed: {$failed}\n";
exit($failed === 0 ? 0 : 1);
