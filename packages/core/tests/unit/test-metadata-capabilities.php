<?php

/**
 * Metadata capabilities (docs/design/METADATA-CAPABILITIES-DESIGN.md).
 *
 * Abilities only one backend has are narrow FluxFiles\Metadata\* interfaces, and
 * callers test for the ability, never for the concrete class and never with
 * method_exists(). The methods every backend has are part of
 * MetadataRepositoryInterface (test-metadata-repository-interface.php checks their
 * signatures).
 *
 * Usage: php tests/unit/test-metadata-capabilities.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use FluxFiles\Claims;
use FluxFiles\Db\Connection;
use FluxFiles\Db\DbMetadataHandler;
use FluxFiles\Db\MigrationRunner;
use FluxFiles\DiskManager;
use FluxFiles\FileManager;
use FluxFiles\Metadata;
use FluxFiles\MetadataRepositoryInterface;
use FluxFiles\StorageMetadataHandler;

$green = "\033[32m"; $red = "\033[31m"; $cyan = "\033[36m"; $reset = "\033[0m";
$passed = 0; $failed = 0;
function test(string $n, callable $f): void {
    global $passed, $failed, $green, $red, $reset;
    try { $f(); echo "  {$green}PASS{$reset} {$n}\n"; $passed++; }
    catch (\Throwable $e) { echo "  {$red}FAIL{$reset} {$n}: {$e->getMessage()}\n"; $failed++; }
}
function assertSame($expected, $actual, string $m): void {
    if ($expected !== $actual) {
        throw new \RuntimeException($m . ' — expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

const CAPABILITIES = [
    Metadata\IndexBatching::class,
    Metadata\TrashPreflight::class,
    Metadata\IndexOwnerLookup::class,
    Metadata\IndexSizeReport::class,
    Metadata\OwnerInObjectHeaders::class,
    Metadata\StrictRead::class,
    Metadata\StrictOwner::class,
    Metadata\IndexSnapshot::class,
];

echo "\n{$cyan}══ Metadata capabilities ══{$reset}\n\n";

test('the JSON backend has every capability', function () {
    foreach (CAPABILITIES as $cap) {
        assertSame(true, is_subclass_of(StorageMetadataHandler::class, $cap), "StorageMetadataHandler implements {$cap}");
    }
});

test('the DB backend has none of them (its rows are authoritative; no index file, no batch)', function () {
    foreach (CAPABILITIES as $cap) {
        assertSame(false, is_subclass_of(DbMetadataHandler::class, $cap), "DbMetadataHandler must not implement {$cap}");
    }
});

test('every capability interface lives in api/Metadata/ and is listed here', function () {
    $found = [];
    foreach (glob(__DIR__ . '/../../api/Metadata/*.php') ?: [] as $f) {
        $found[] = 'FluxFiles\\Metadata\\' . basename($f, '.php');
    }
    sort($found);
    $listed = CAPABILITIES;
    sort($listed);
    assertSame($listed, $found, 'api/Metadata/ interfaces');
});

test('no caller under api/ asks for the concrete JSON class or probes with method_exists', function () {
    $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(__DIR__ . '/../../api', \FilesystemIterator::SKIP_DOTS));
    $probe = '/method_exists\(\s*\$[A-Za-z_>\-]+\s*,\s*[\'"](copyIndexEntry|s3WriteMetadata|readAuditWindow|indexBytes|indexOwners'
        . '|assertTrashWritable|beginIndexBatch|endIndexBatch|checkpointIndexBatch)[\'"]/';
    foreach ($it as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }
        $src = (string) file_get_contents($file->getPathname());
        $rel = substr($file->getPathname(), strlen(realpath(__DIR__ . '/../../api')) + 1);
        assertSame(0, preg_match('/instanceof\s+\\\\?(FluxFiles\\\\)?StorageMetadataHandler\b/', $src), "{$rel}: instanceof StorageMetadataHandler — test for a Metadata\\* capability instead");
        assertSame(0, preg_match($probe, $src), "{$rel}: method_exists() probe on the metadata backend");
    }
});

// A backend that is NOT the JSON class but has the ability gets it used: the point of
// testing for the interface rather than for StorageMetadataHandler.
final class BatchingDbHandler extends DbMetadataHandler implements Metadata\IndexBatching
{
    /** @var string[] */
    public array $calls = [];
    public function beginIndexBatch(string $disk): void { $this->calls[] = "begin:{$disk}"; }
    public function endIndexBatch(string $disk): void { $this->calls[] = "end:{$disk}"; }
    public function checkpointIndexBatch(string $disk): void { $this->calls[] = "checkpoint:{$disk}"; }
}

$root = sys_get_temp_dir() . '/ff-metacap-' . bin2hex(random_bytes(4));
mkdir($root, 0777, true);
$dm = new DiskManager(['local' => ['driver' => 'local', 'root' => $root, 'url' => '/s']]);
$conn = new Connection('sqlite::memory:');
(new MigrationRunner($conn))->migrate(__DIR__ . '/../../db/migrations');
$claims = new Claims('u1', ['read', 'write'], ['local'], '', 10, null, 0, false);

test('FileManager batches through any backend that implements IndexBatching', function () use ($dm, $conn, $claims) {
    $meta = new BatchingDbHandler($conn, $dm);
    $fm = new FileManager($dm, $claims, $meta);
    $r = $fm->withIndexBatch('local', static fn (): string => 'ran');
    assertSame('ran', $r, 'callback result');
    assertSame(['begin:local', 'end:local'], $meta->calls, 'batch calls');
});

test('FileManager skips batching on a backend without the ability', function () use ($dm, $conn, $claims) {
    $fm = new FileManager($dm, $claims, new DbMetadataHandler($conn, $dm));
    assertSame('ran', $fm->withIndexBatch('local', static fn (): string => 'ran'), 'callback still runs');
});

test('chunkInitMetadata is [] when the owner does not live in object headers', function () use ($dm, $conn, $claims) {
    $fm = new FileManager($dm, $claims, new DbMetadataHandler($conn, $dm));
    assertSame([], $fm->chunkInitMetadata('local', 'a.bin'), 'DB backend');
});

exec('rm -rf ' . escapeshellarg($root));

echo "\n  Total: " . ($passed + $failed) . "  {$green}Passed: {$passed}{$reset}  {$red}Failed: {$failed}{$reset}\n\n";
exit($failed > 0 ? 1 : 0);
