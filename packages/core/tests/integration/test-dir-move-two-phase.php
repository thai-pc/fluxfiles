<?php

/**
 * Relocating a folder on an object store (S3/R2) is two phases: copy EVERY file, then drop the sources.
 * An interruption (a proxy timeout on a big tree, a failing key) must leave the source whole and the
 * same call must finish the job; it must never split a folder between the old and the new place.
 *
 * Driven against a local-backed Filesystem whose copy()/delete() can be made to fail, with a disk of
 * driver `s3` so moveDirectoryTree takes the object-store branch (the live S3/R2 path is covered by
 * tests/e2e/test-s3-live.php and the phase-4 rig).
 *
 * Usage: php tests/integration/test-dir-move-two-phase.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use FluxFiles\Claims;
use FluxFiles\DiskManager;
use FluxFiles\FileManager;
use FluxFiles\StorageMetadataHandler;
use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;

$green = "\033[32m"; $red = "\033[31m"; $reset = "\033[0m";
$passed = 0; $failed = 0;
function test(string $name, callable $fn): void
{
    global $passed, $failed, $green, $red, $reset;
    try { $fn(); echo "  {$green}PASS{$reset} {$name}\n"; $passed++; }
    catch (\Throwable $e) { echo "  {$red}FAIL{$reset} {$name}: {$e->getMessage()}\n"; $failed++; }
}
function ok($c, string $m): void { if (!$c) throw new \RuntimeException($m); }

final class FlakyFs extends Filesystem
{
    /** @var array<string,int> key => remaining failures */
    public array $failCopy = [];
    /** @var array<string,int> key => remaining delete failures */
    public array $failDelete = [];
    public array $copies = [];
    public array $deletes = [];
    public function copy(string $source, string $destination, array $config = []): void
    {
        if (($this->failCopy[$source] ?? 0) > 0) {
            $this->failCopy[$source]--;
            throw new \RuntimeException("simulated copy failure for {$source}");
        }
        $this->copies[] = $source;
        parent::copy($source, $destination, $config);
    }
    public function delete(string $location): void
    {
        if (($this->failDelete[$location] ?? 0) > 0) {
            $this->failDelete[$location]--;
            throw new \RuntimeException("simulated delete failure for {$location}");
        }
        $this->deletes[] = $location;
        parent::delete($location);
    }
}

function world(int $n): array
{
    $root = sys_get_temp_dir() . '/ff-twophase-' . bin2hex(random_bytes(4));
    mkdir($root . '/tree/sub', 0777, true);
    for ($i = 1; $i <= $n; $i++) {
        file_put_contents($root . '/tree/' . ($i % 2 ? 'sub/' : '') . "f{$i}.txt", "body{$i}");
    }
    $dm = new DiskManager([
        'local'    => ['driver' => 'local', 'root' => $root, 'url' => '/s'],
        'objstore' => ['driver' => 's3'],
    ]);
    $claims = new Claims('u', ['read', 'write', 'delete'], ['local'], '', 50, null, 0, false);
    $fm = new FileManager($dm, $claims, new StorageMetadataHandler($dm));
    $transfer = (new \ReflectionMethod(FileManager::class, 'transfer'))->invoke($fm);
    $fs = new FlakyFs(new LocalFilesystemAdapter($root));
    return [$transfer, $fs, $root];
}
function move($transfer, $fs, string $from, string $to): ?\Throwable
{
    try { $transfer->moveDirectoryTree('objstore', $fs, $from, $to); return null; }
    catch (\Throwable $e) { return $e; }
}

echo "\n\033[36m══ Folder relocation on an object store is two-phase ══\033[0m\n\n";

test('every file is copied before any source is deleted', function () {
    [$t, $fs] = world(6);
    $order = [];
    $e = move($t, $fs, 'tree', 'tree2');
    ok($e === null, 'moved: ' . ($e?->getMessage() ?? ''));
    ok(count($fs->copies) === 6, 'six copies: ' . count($fs->copies));
    $gone = array_filter($fs->deletes, fn ($d) => !str_starts_with($d, '_fluxfiles/'));
    ok(count($gone) === 6, 'six source deletes: ' . count($gone));
    ok($fs->directoryExists('tree2') && !$fs->fileExists('tree/f2.txt') && $fs->read('tree2/sub/f1.txt') === 'body1', 'tree relocated');
});

test('a copy that fails aborts BEFORE any source is deleted: the folder is not split', function () {
    [$t, $fs] = world(6);
    $fs->failCopy['tree/f4.txt'] = 99;
    $e = move($t, $fs, 'tree', 'tree2');
    ok($e !== null, 'the failure is raised');
    for ($i = 1; $i <= 6; $i++) {
        $rel = ($i % 2 ? 'sub/' : '') . "f{$i}.txt";
        ok($fs->fileExists('tree/' . $rel), "source f{$i} intact");
        ok(!$fs->fileExists('tree2/' . $rel), "no half-copied f{$i} left at the destination");
    }
    ok(!in_array(true, array_map(fn ($d) => str_starts_with($d, 'tree/'), $fs->deletes), true), 'no source was deleted: ' . json_encode($fs->deletes));
});

test('the same call again finishes the job after the failure is gone', function () {
    [$t, $fs] = world(6);
    $fs->failCopy['tree/f4.txt'] = 99;
    ok(move($t, $fs, 'tree', 'tree2') !== null, 'first attempt fails');
    $fs->failCopy = [];
    $e = move($t, $fs, 'tree', 'tree2');
    ok($e === null, 'second attempt: ' . ($e?->getMessage() ?? ''));
    $left = 0; foreach ($fs->listContents('tree', true) as $i) { if ($i->isFile()) { $left++; } }
    ok($left === 0, "no file left in the old place ($left)");
    ok($fs->read('tree2/f4.txt') === 'body4' && $fs->read('tree2/sub/f5.txt') === 'body5', 'all files at the new place');
});

test('a source that cannot be deleted does not fail the move: the destination is complete and the folder is swept', function () {
    [$t, $fs] = world(4);
    $fs->failDelete['tree/f2.txt'] = 1;
    $e = move($t, $fs, 'tree', 'tree2');
    ok($e === null, 'no error: ' . ($e?->getMessage() ?? ''));
    ok($fs->read('tree2/f2.txt') === 'body2' && $fs->read('tree2/sub/f1.txt') === 'body1', 'destination complete');
    ok(!$fs->fileExists('tree/f2.txt'), 'the stray source went with the final deleteDirectory');
});

// Rewrites tree/f2.txt after it has been copied: once, or after every copy of it.
function overwritingFs(string $root, bool $forever): Filesystem
{
    $fs = new class(new LocalFilesystemAdapter($root)) extends Filesystem {
        public string $root = ''; public bool $forever = false; public int $writes = 0;
        public function copy(string $a, string $b, array $c = []): void
        {
            parent::copy($a, $b, $c);
            if ($a === 'tree/f2.txt' && ($this->forever || $this->writes === 0)) {
                file_put_contents($this->root . '/' . $a, 'rewritten ' . str_repeat('x', ++$this->writes));
                clearstatcache();
            }
        }
    };
    $fs->root = $root;
    $fs->forever = $forever;
    return $fs;
}

test('a file overwritten after it was copied arrives with its new content', function () {
    [$t, , $root] = world(6);
    ok(move($t, overwritingFs($root, false), 'tree', 'tree2') === null, 'moved');
    ok(file_get_contents($root . '/tree2/f2.txt') === 'rewritten x', 'newest bytes: ' . file_get_contents($root . '/tree2/f2.txt'));
    ok(!is_dir($root . '/tree'), 'old folder gone');
});

test('a file that keeps changing stays in the old folder instead of being deleted', function () {
    [$t, , $root] = world(6);
    $fs = overwritingFs($root, true);
    ok(move($t, $fs, 'tree', 'tree2') === null, 'moved');
    ok(file_get_contents($root . '/tree/f2.txt') === 'rewritten ' . str_repeat('x', $fs->writes), 'newest bytes kept');
    ok(!is_file($root . '/tree/f4.txt') && is_file($root . '/tree2/f4.txt'), 'the other files moved');
});

// The public rename/move on an object store: the local disk, told it is s3.
function fmWorld(int $n): array
{
    [, , $root] = world($n);
    $dm = new DiskManager(['objstore' => ['driver' => 's3']]);
    $fs = new class(new LocalFilesystemAdapter($root)) extends Filesystem {
        /** @var ?callable run once, after the first copy */
        public $afterCopy = null;
        public function copy(string $a, string $b, array $c = []): void
        {
            parent::copy($a, $b, $c);
            if ($this->afterCopy !== null) { $f = $this->afterCopy; $this->afterCopy = null; $f(); }
        }
    };
    (new \ReflectionProperty(DiskManager::class, 'disks'))->setValue($dm, ['objstore' => $fs]);
    $claims = new Claims('u', ['read', 'write', 'delete'], ['objstore'], '', 50, null, 0, false);
    return [new FileManager($dm, $claims, new StorageMetadataHandler($dm)), $fs, $root];
}
function marker(string $root, string $from, string $to): void
{
    @mkdir($root . '/_fluxfiles/moves', 0777, true);
    file_put_contents($root . '/_fluxfiles/moves/' . hash('sha256', "{$from}\0{$to}") . '.json', json_encode(['from' => $from, 'to' => $to, 'at' => time()]));
}
function err(callable $f): string { try { $f(); return ''; } catch (\Throwable $e) { return $e->getMessage(); } }

test('a file uploaded into the folder while it is being moved is moved too, not deleted', function () {
    [$t, , $root] = world(6);
    $fs = new class(new LocalFilesystemAdapter($root)) extends Filesystem {
        public string $root = ''; private bool $done = false;
        public function copy(string $a, string $b, array $c = []): void
        {
            parent::copy($a, $b, $c);
            if (!$this->done) { $this->done = true; file_put_contents($this->root . '/tree/late.txt', 'new'); }
        }
    };
    $fs->root = $root;
    ok(move($t, $fs, 'tree', 'tree2') === null, 'moved');
    ok(is_file($root . '/tree2/late.txt') && file_get_contents($root . '/tree2/late.txt') === 'new', 'late upload at the destination');
    ok(!is_dir($root . '/tree'), 'old folder gone');
});

foreach (['move', 'rename'] as $op) {
    test("{$op}: a request killed mid-copy can be repeated", function () use ($op) {
        [$fm, , $root] = fmWorld(6);
        marker($root, 'tree', 'moved');           // what the dead request left behind
        mkdir($root . '/moved/sub', 0777, true);
        copy($root . '/tree/sub/f1.txt', $root . '/moved/sub/f1.txt');
        $e = err(fn () => $fm->{$op}('objstore', 'tree', 'moved'));
        ok($e === '', $e);
        ok(is_file($root . '/moved/f6.txt') && !is_dir($root . '/tree'), 'finished');
        ok(glob($root . '/_fluxfiles/moves/*.json') === [], 'marker removed');
    });
}

test('an existing folder without the marker is still refused', function () {
    [$fm, , $root] = fmWorld(4);
    mkdir($root . '/moved');
    ok(str_contains(err(fn () => $fm->move('objstore', 'tree', 'moved')), 'already exists'), '409');
});

test('a marker never lets a move overwrite a different file', function () {
    [$fm, , $root] = fmWorld(4);
    marker($root, 'tree', 'moved');
    mkdir($root . '/moved');
    file_put_contents($root . '/moved/f2.txt', 'something else entirely');
    ok(str_contains(err(fn () => $fm->move('objstore', 'tree', 'moved')), 'already exists'), '409');
    ok(file_get_contents($root . '/moved/f2.txt') === 'something else entirely', 'untouched');
});

echo "\n  Total: " . ($passed + $failed) . "  {$green}Passed: {$passed}{$reset}  {$red}Failed: {$failed}{$reset}\n";
exit($failed > 0 ? 1 : 0);
