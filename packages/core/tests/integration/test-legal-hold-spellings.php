<?php

/**
 * Legal hold vs. path spellings: a hold must apply to the file or folder, not to
 * one spelling of its path (letter case, full case folding, Unicode form, parent
 * folders), with the JSON and the SQLite metadata backend.
 *
 * The first block is pure comparison. The second goes through FileManager on a
 * real local disk; a case runs only when this filesystem opens the other spelling
 * as the same entry (macOS APFS does, a Linux ext4 runner skips it). The
 * "disk check only" backend switches the path comparison off, so it stands for a
 * host without ext-intl: only the look at the entry itself protects the file.
 *
 * Usage: php packages/core/tests/integration/test-legal-hold-spellings.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use FluxFiles\ApiException;
use FluxFiles\Claims;
use FluxFiles\Db\Connection;
use FluxFiles\Db\DbMetadataHandler;
use FluxFiles\Db\MigrationRunner;
use FluxFiles\DiskManager;
use FluxFiles\FileManager;
use FluxFiles\ReservedPaths;
use FluxFiles\StorageMetadataHandler;

$green = "\033[32m"; $red = "\033[31m"; $yellow = "\033[33m"; $reset = "\033[0m";
$passed = 0; $failed = 0; $skipped = 0;

function test(string $name, callable $fn): void
{
    global $passed, $failed, $green, $red, $reset;
    try { $fn(); echo "  {$green}PASS{$reset} {$name}\n"; $passed++; }
    catch (\Throwable $e) { echo "  {$red}FAIL{$reset} {$name}: {$e->getMessage()}\n"; $failed++; }
}
function assertTrue($c, string $m = ''): void { if (!$c) throw new \RuntimeException($m ?: 'expected true'); }
function assertEqual($e, $a, string $m = ''): void { if ($e !== $a) throw new \RuntimeException($m ?: 'expected ' . json_encode($e) . ' got ' . json_encode($a)); }

/** Stands for a host where the string comparison misses the pair (no ext-intl). */
class DiskCheckOnlyMetadataHandler extends StorageMetadataHandler
{
    public function holdBlocking(string $disk, string $scopedPath): ?array
    {
        return null;
    }
}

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

/** @return array{0:FileManager,1:string,2:object} fm, disk root, metadata backend */
function makeFM(string $backend): array
{
    global $tmpRoots;
    $root = sys_get_temp_dir() . '/fluxfiles-hold-spell-' . bin2hex(random_bytes(6));
    mkdir($root, 0777, true);
    $tmpRoots[] = $root;
    $dm = new DiskManager(['local' => ['driver' => 'local', 'root' => $root, 'url' => '/storage']]);
    if ($backend === 'sqlite') {
        $conn = new Connection('sqlite::memory:');
        (new MigrationRunner($conn))->migrate(__DIR__ . '/../../db/migrations');
        $meta = new DbMetadataHandler($conn, $dm);
    } else {
        $meta = $backend === 'disk check only' ? new DiskCheckOnlyMetadataHandler($dm) : new StorageMetadataHandler($dm);
    }
    $claims = new Claims('tester', ['read', 'write', 'delete', 'audit'], ['local'], '', 50, null, 0);
    $claims->uploadCollision = 'overwrite';
    $claims->allowCodeEdit = true;
    return [new FileManager($dm, $claims, $meta), $root, $meta];
}

function placeHold(object $meta, string $path, bool $isDir = false): void
{
    $meta->addHold('local', bin2hex(random_bytes(4)), [
        'path' => $path, 'is_dir' => $isDir, 'disk' => 'local',
        'reason' => 'test hold', 'placed_by' => 'admin', 'placed_at' => time(),
        'released_at' => null, 'released_by' => null, 'release_reason' => null,
    ]);
}

function png(): string
{
    static $png = null;
    if ($png === null) {
        $img = imagecreatetruecolor(8, 8);
        ob_start();
        imagepng($img);
        $png = (string) ob_get_clean();
    }
    return $png;
}

function put(string $root, string $path, ?string $content = null): void
{
    if (!is_dir(dirname($root . '/' . $path))) {
        mkdir(dirname($root . '/' . $path), 0777, true);
    }
    file_put_contents($root . '/' . $path, $content ?? png());
}

function upload(FileManager $fm, string $key, string $content): void
{
    $tmp = tempnam(sys_get_temp_dir(), 'fxt');
    file_put_contents($tmp, $content);
    $dir = dirname($key) === '.' ? '' : dirname($key);
    $leaf = substr($key, $dir === '' ? 0 : strlen($dir) + 1);
    try {
        $fm->upload('local', $dir, ['name' => $leaf, 'tmp_name' => $tmp, 'size' => strlen($content), 'type' => 'image/png', 'error' => 0]);
    } finally {
        @unlink($tmp);
    }
}

/** Every route that changes or removes a file, aimed at $key. */
function fileRoutes(): array
{
    $bulk = static function (FileManager $fm, string $key, string $mode): void {
        $fm->removeKeys('local', [$key], $mode, static function ($k, $rel, $error): void {
            if ($error !== null) {
                throw $error;
            }
        });
    };
    return [
        'delete'           => static fn (FileManager $fm, string $key) => $fm->delete('local', $key),
        'trash'            => static fn (FileManager $fm, string $key) => $fm->trash('local', $key),
        'rename'           => static fn (FileManager $fm, string $key) => $fm->rename('local', $key, 'other.png'),
        'move'             => static fn (FileManager $fm, string $key) => $fm->move('local', $key, 'elsewhere/moved.png'),
        'upload overwrite' => static fn (FileManager $fm, string $key) => upload($fm, $key, 'changed'),
        'chunk/tus start'  => static fn (FileManager $fm, string $key) => $fm->validateChunkUpload('local', $key, 7),
        'content save'     => static fn (FileManager $fm, string $key) => $fm->putContent('local', $key, 'changed'),
        'watermark'        => static fn (FileManager $fm, string $key) => $fm->applyWatermark('local', $key, ['text' => 'x']),
        'crop'             => static fn (FileManager $fm, string $key) => $fm->cropImage('local', $key, 0, 0, 4, 4),
        'module write'     => static fn (FileManager $fm, string $key) => $fm->writeScopedFile('local', $key, 'changed'),
        'metadata/module'  => static fn (FileManager $fm, string $key) => $fm->assertCanModifyScopedPath('local', $key),
        'retention trash'  => static fn (FileManager $fm, string $key) => $bulk($fm, $key, 'trash'),
        'retention delete' => static fn (FileManager $fm, string $key) => $bulk($fm, $key, 'delete'),
        'unzip overwrite'  => static function (FileManager $fm, string $key): void {
            global $zipRoot;
            $zip = new \ZipArchive();
            $zip->open($zipRoot . '/a.zip', \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
            $zip->addFromString($key, 'changed');
            $zip->close();
            $fm->extractZip('local', 'a.zip', '/');
        },
    ];
}

function assertRefused(callable $fn): void
{
    try {
        $fn();
    } catch (ApiException $e) {
        assertTrue(
            in_array($e->getErrorCode(), ['legal_hold_active', 'path_case_mismatch'], true),
            'refused for another reason: ' . $e->getErrorCode() . ' ' . $e->getMessage()
        );
        return;
    }
    throw new \RuntimeException('not refused');
}

$nfc = "B\u{00E1}o c\u{00E1}o";
$nfd = "Ba\u{0301}o ca\u{0301}o";

echo "\n{$yellow}► path comparison{$reset}\n";

test('a hold covers other spellings of its path, its children and its parents', function () use ($nfc, $nfd) {
    $pairs = [
        ['secret.pdf', "\u{017F}ecret.pdf"],
        ["stra\u{00DF}e.pdf", 'STRASSE.pdf'],
        ['STRASSE.pdf', "stra\u{00DF}e.pdf"],
        ['file.pdf', "\u{FB01}le.pdf"],
        ['docs/a.pdf', "Do\u{200B}cs/A.pdf"],
        ['docs/a.pdf', "docs/a.pdf\u{F000}"],
        ['/docs\\a.pdf', 'docs/a.pdf'],
    ];
    if (class_exists(\Normalizer::class)) {
        $pairs[] = ["$nfc.pdf", "$nfd.pdf"];
        $pairs[] = ["$nfd/x.pdf", "$nfc/x.pdf"];
    }
    foreach ($pairs as [$held, $target]) {
        $label = json_encode([$held, $target]);
        assertTrue(StorageMetadataHandler::holdPathOverlaps($held, $target, false), "same path $label");
        assertTrue(StorageMetadataHandler::holdPathOverlaps("top/$held", "top/$target/child", false), "child $label");
        assertTrue(StorageMetadataHandler::holdPathOverlaps("$held/child", $target, true), "parent $label");
    }
});

test('different names stay different', function () {
    foreach ([['secret.pdf', 'secrets.pdf'], ['docs/a.pdf', 'docs/b.pdf'], ['resume.pdf', "r\u{00E9}sum\u{00E9}.pdf"], ['a:b', 'a']] as [$held, $target]) {
        assertTrue(!StorageMetadataHandler::holdPathOverlaps($held, $target, true), json_encode([$held, $target]));
    }
});

test('U+F000 is ignored by the reserved-name folding too', function () {
    assertTrue(ReservedPaths::isReservedKey("_fluxfiles\u{F000}/audit.jsonl"));
});

foreach (['json', 'sqlite'] as $backend) {
    test("$backend: stored holds match other spellings", function () use ($backend) {
        [, , $meta] = makeFM($backend);
        placeHold($meta, "evidence/stra\u{00DF}e.pdf");
        assertTrue($meta->holdBlocking('local', 'EVIDENCE/STRASSE.pdf') !== null, 'same file');
        assertTrue($meta->holdBlocking('local', 'Evidence') !== null, 'parent folder');
        assertTrue($meta->holdCovering('local', 'EVIDENCE/STRASSE.pdf') !== null, 'badge/status');
        assertEqual(null, $meta->holdBlocking('local', 'evidence/other.pdf'));
    });
}

// ── real filesystem ─────────────────────────────────────────────

/** Does this filesystem open $other as the entry created under $name? */
function sameEntry(string $name, string $other): bool
{
    global $tmpRoots;
    $dir = sys_get_temp_dir() . '/fluxfiles-hold-probe-' . bin2hex(random_bytes(6));
    mkdir($dir);
    $tmpRoots[] = $dir;
    file_put_contents("$dir/$name", '1');
    clearstatcache();
    return file_exists("$dir/$other");
}

// label => [name on disk, spelling in the hold, spelling in the request]
$cases = [
    'letter case'              => ['Secret.png', 'Secret.png', 'SECRET.PNG'],
    'long s'                   => ['secret.png', 'secret.png', "\u{017F}ecret.png"],
    'sharp s'                  => ["stra\u{00DF}e.png", "stra\u{00DF}e.png", 'STRASSE.png'],
    'sharp s, hold respelled'  => ["stra\u{00DF}e.png", 'STRASSE.png', "stra\u{00DF}e.png"],
    'NFD request'              => ["$nfc.png", "$nfc.png", "$nfd.png"],
    'NFD hold, exact request'  => ["$nfc.png", "$nfd.png", "$nfc.png"],
    'NFD hold, third spelling' => ["$nfc.png", "$nfd.png", "B\u{00C1}O C\u{00C1}O.png"],
];

$zipRoot = '';
foreach ($cases as $case => [$stored, $holdAs, $request]) {
    echo "\n{$yellow}► {$case}{$reset}\n";
    if (!sameEntry($stored, $holdAs) || !sameEntry($stored, $request)) {
        echo "  SKIP this filesystem treats the spellings as different names\n";
        $skipped++;
        continue;
    }
    foreach (['json', 'sqlite', 'disk check only'] as $backend) {
        foreach (fileRoutes() as $route => $call) {
            test("$backend: $route", function () use ($backend, $call, $stored, $holdAs, $request) {
                global $zipRoot;
                [$fm, $root, $meta] = makeFM($backend);
                $zipRoot = $root;
                put($root, $stored);
                placeHold($meta, $holdAs);
                assertRefused(fn () => $call($fm, $request));
                clearstatcache();
                assertTrue(in_array($stored, scandir($root), true), 'held file is gone or renamed');
                assertTrue(file_get_contents("$root/$stored") === png(), 'held file was changed');
            });
        }
        test("$backend: isHeld", function () use ($backend, $stored, $holdAs, $request) {
            [$fm, $root, $meta] = makeFM($backend);
            put($root, $stored);
            placeHold($meta, $holdAs);
            assertTrue($fm->isHeld('local', $request));
        });
    }
}

echo "\n{$yellow}► held folders and their parents{$reset}\n";

$folder = "H\u{1ED3} s\u{01A1}";
$folderNfd = class_exists(\Normalizer::class) ? \Normalizer::normalize($folder, \Normalizer::FORM_D) : "Ho\u{0302}\u{0300} so\u{031B}";
if (!sameEntry($folder, $folderNfd) || !sameEntry('Archive', 'ARCHIVE')) {
    echo "  SKIP this filesystem treats the spellings as different names\n";
    $skipped++;
} else {
    foreach (['json', 'sqlite', 'disk check only'] as $backend) {
        // [hold path as stored, is it a folder, path the request names]
        $folderCases = [
            'held folder under another form'   => ["Archive/$folder", true, "ARCHIVE/$folderNfd"],
            'parent of the held folder'        => ["Archive/$folder", true, 'ARCHIVE'],
            'parent of a respelled held file'  => ["archive/$folderNfd/a.png", false, "Archive/$folder"],
            'exact parent of a respelled hold' => ["ARCHIVE/$folderNfd/a.png", false, 'Archive'],
        ];
        foreach ($folderCases as $label => [$holdAs, $isDir, $request]) {
            $routes = [
                'delete' => static fn (FileManager $fm) => $fm->delete('local', $request),
                'trash'  => static fn (FileManager $fm) => $fm->trash('local', $request),
                'rename' => static fn (FileManager $fm) => $fm->rename('local', $request, 'renamed'),
                'move'   => static fn (FileManager $fm) => $fm->move('local', $request, 'moved-here'),
            ];
            foreach ($routes as $route => $call) {
                test("$backend: $label, $route", function () use ($backend, $call, $holdAs, $isDir, $folder) {
                    [$fm, $root, $meta] = makeFM($backend);
                    put($root, "Archive/$folder/a.png");
                    placeHold($meta, $holdAs, $isDir);
                    assertRefused(fn () => $call($fm));
                    clearstatcache();
                    assertTrue(is_file("$root/Archive/$folder/a.png"), 'held file is gone');
                    assertTrue(in_array('Archive', scandir($root), true), 'parent renamed');
                });
            }
        }
        test("$backend: a file inside a held folder, reached through another spelling", function () use ($backend, $folder, $folderNfd) {
            [$fm, $root, $meta] = makeFM($backend);
            put($root, "Archive/$folder/a.png");
            placeHold($meta, "archive/$folderNfd", true);
            assertRefused(fn () => $fm->delete('local', "Archive/$folder/a.png"));
            assertRefused(fn () => $fm->putContent('local', "ARCHIVE/$folder/A.PNG", 'changed'));
        });
    }
}

echo "\n{$yellow}► no over-blocking{$reset}\n";

foreach (['json', 'sqlite'] as $backend) {
    test("$backend: unrelated files stay writable next to a hold", function () use ($backend, $nfc) {
        [$fm, $root, $meta] = makeFM($backend);
        put($root, 'held/a.png');
        put($root, "free/$nfc.png");
        put($root, 'free/b.png');
        placeHold($meta, 'held', true);
        $fm->putContent('local', "free/$nfc.png", 'changed');
        $fm->rename('local', 'free/b.png', 'B.png');
        $fm->move('local', 'free/B.png', 'free/c.png');
        upload($fm, 'free/c.png', png());
        $fm->trash('local', 'free/c.png');
        $fm->delete('local', 'free');
        assertTrue(is_file("$root/held/a.png"));
    });

    test("$backend: a trash entry is purged and restored by its record, not by what is on disk now", function () use ($backend) {
        [$fm, $root, $meta] = makeFM($backend);
        put($root, 'Notes.png');
        put($root, 'Draft.png');
        put($root, 'held.png');
        $fm->trash('local', 'Notes.png');
        $fm->trash('local', 'Draft.png');
        put($root, 'NOTES.png');
        placeHold($meta, 'held.png');
        $ids = array_column($fm->listTrash('local'), 'trash_id', 'name');
        $fm->restore('local', (string) $ids['Draft.png']);
        $fm->purgeTrash('local', (string) $ids['Notes.png']);
        assertTrue(is_file("$root/Draft.png"));
    });

    test("$backend: a released hold changes nothing", function () use ($backend) {
        [$fm, $root, $meta] = makeFM($backend);
        put($root, 'a.png');
        $meta->addHold('local', 'gone', ['path' => 'a.png', 'placed_at' => time(), 'released_at' => time()]);
        $fm->delete('local', 'a.png');
        assertTrue(!file_exists("$root/a.png"));
    });
}

echo "\n  Total: " . ($passed + $failed) . "  Passed: {$passed}  Failed: {$failed}  Skipped groups: {$skipped}\n\n";
exit($failed > 0 ? 1 : 0);
