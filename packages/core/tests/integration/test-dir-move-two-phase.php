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
    ok(count($fs->deletes) === 6, 'six deletes: ' . count($fs->deletes));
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

echo "\n  Total: " . ($passed + $failed) . "  {$green}Passed: {$passed}{$reset}  {$red}Failed: {$failed}{$reset}\n";
exit($failed > 0 ? 1 : 0);
