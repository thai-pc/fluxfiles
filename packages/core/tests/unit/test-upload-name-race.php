<?php

/**
 * Same-named uploads in flight at the same moment: every one must end up as its own
 * file ('rename'), or exactly one wins ('reject'). Forks real processes.
 *
 * Usage: php packages/core/tests/unit/test-upload-name-race.php
 */

declare(strict_types=1);

require __DIR__ . '/../../vendor/autoload.php';

use FluxFiles\ApiException;
use FluxFiles\Claims;
use FluxFiles\DiskManager;
use FluxFiles\FileManager;
use FluxFiles\Files\NameLock;
use FluxFiles\StorageMetadataHandler;

if (!function_exists('pcntl_fork')) {
    echo "skip: pcntl not available\n";
    exit(0);
}

$passed = 0; $failed = 0;
function test(string $n, callable $f): void {
    global $passed, $failed;
    try { $f(); echo "  PASS {$n}\n"; $passed++; }
    catch (\Throwable $e) { echo "  FAIL {$n}: {$e->getMessage()}\n"; $failed++; }
}
function assertEqual($e, $a, string $m = ''): void { if ($e !== $a) throw new \RuntimeException(($m ? $m . ': ' : '') . 'expected ' . json_encode($e) . ' got ' . json_encode($a)); }

/** Holds every payload write for a moment, so uploads in flight overlap for certain. */
final class SlowDisks extends DiskManager {
    private array $slow = [];
    public function disk(string $name): \League\Flysystem\Filesystem {
        return $this->slow[$name] ??= new class(new \League\Flysystem\Local\LocalFilesystemAdapter((string) $this->config($name)['root'])) extends \League\Flysystem\Filesystem {
            public function writeStream(string $location, $contents, array $config = []): void {
                usleep(150000);
                parent::writeStream($location, $contents, $config);
            }
        };
    }
}

/**
 * Upload each name from its own process at once.
 *
 * @param list<string> $names
 * @return array{0:int,1:int,2:string,3:float} succeeded, refused as name_conflict, root, seconds
 */
function race(array $names, string $collision): array {
    $root = sys_get_temp_dir() . '/ff-name-race-' . uniqid();
    @mkdir($root, 0777, true);
    $dm = new SlowDisks(['local' => ['driver' => 'local', 'root' => $root, 'url' => '/s']]);
    $claims = new Claims('u', ['read', 'write'], ['local'], '', 50, null, 0);
    $claims->uploadCollision = $collision;
    $start = microtime(true);
    $kids = [];
    foreach ($names as $i => $name) {
        $pid = pcntl_fork();
        if ($pid === 0) {
            $tmp = tempnam(sys_get_temp_dir(), 'ffr');
            file_put_contents($tmp, "sender {$i}");
            $fm = new FileManager($dm, $claims, new StorageMetadataHandler($dm));
            try {
                $fm->upload('local', 'inbox', ['name' => $name, 'tmp_name' => $tmp, 'size' => filesize($tmp), 'type' => 'text/plain', 'error' => 0]);
            } catch (ApiException $e) {
                exit($e->getErrorCode() === 'name_conflict' ? 2 : 1);
            } catch (\Throwable $e) {
                exit(1);
            }
            exit(0);
        }
        $kids[] = $pid;
    }
    $ok = 0; $conflict = 0;
    foreach ($kids as $pid) {
        pcntl_waitpid($pid, $status);
        $code = pcntl_wexitstatus($status);
        $ok += $code === 0 ? 1 : 0;
        $conflict += $code === 2 ? 1 : 0;
    }
    return [$ok, $conflict, $root, microtime(true) - $start];
}

/** @return list<string> the distinct contents on disk */
function contents(string $root): array {
    $out = array_map('file_get_contents', glob("{$root}/inbox/*.txt") ?: []);
    sort($out);
    return $out;
}

test('rename: four same-named uploads at once are four files', function () {
    [$ok, , $root] = race(array_fill(0, 4, 'same.txt'), 'rename');
    assertEqual(4, $ok);
    assertEqual(['sender 0', 'sender 1', 'sender 2', 'sender 3'], contents($root));
});

test('rename: a literal "name (1)" upload shares the lock of "name"', function () {
    [$ok, , $root] = race(['a.txt', 'a.txt', 'a (1).txt', 'A.txt'], 'rename');
    assertEqual(4, $ok);
    assertEqual(4, count(contents($root)));
});

test('reject: only one of the same-named uploads wins', function () {
    [$ok, $conflict, $root] = race(array_fill(0, 4, 'same.txt'), 'reject');
    assertEqual([1, 3], [$ok, $conflict]);
    assertEqual(1, count(contents($root)));
});

test('a lock taken twice in one process does not deadlock, and release frees it', function () {
    $disk = ['driver' => 'local', 'root' => '/x'];
    $a = NameLock::acquire($disk, 'd/f.txt');
    $b = NameLock::acquire($disk, 'd/f (2).txt');
    $b->release();
    $a->release();
    $c = NameLock::acquire($disk, 'd/f.txt');
    $c->release();
    assertEqual(true, true);
});

echo "\n  Passed: {$passed}  Failed: {$failed}\n";
exit($failed > 0 ? 1 : 0);
