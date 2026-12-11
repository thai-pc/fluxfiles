<?php

/**
 * Behavioral test suite for FluxFiles\Db\DbMetadataHandler over a temp SQLite
 * file — the `db` storage backend's metadata/index/trash/audit store.
 *
 * Usage:
 *   php tests/unit/test-db-metadata-sqlite.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../../embed.php';

use FluxFiles\Db\Connection;
use FluxFiles\Db\DbMetadataHandler;
use FluxFiles\Db\MigrationRunner;
use FluxFiles\DiskManager;

$green  = "\033[32m";
$red    = "\033[31m";
$yellow = "\033[33m";
$cyan   = "\033[36m";
$reset  = "\033[0m";

$passed = 0;
$failed = 0;

function test(string $name, callable $fn): void
{
    global $passed, $failed, $green, $red, $reset;
    try {
        $fn();
        echo "  {$green}PASS{$reset} {$name}\n";
        $passed++;
    } catch (\Throwable $e) {
        echo "  {$red}FAIL{$reset} {$name}: {$e->getMessage()}\n";
        $failed++;
    }
}

function assertEqual($expected, $actual, string $msg = ''): void
{
    if ($expected !== $actual) {
        throw new \RuntimeException(
            $msg ?: 'Expected ' . json_encode($expected) . ' but got ' . json_encode($actual)
        );
    }
}

function assertTrue(bool $cond, string $msg = 'expected true'): void
{
    if (!$cond) {
        throw new \RuntimeException($msg);
    }
}

$dbFile = '/tmp/ff_test_db_metadata_' . getmypid() . '.sqlite3';
$storageRoot = '/tmp/ff_test_db_metadata_storage_' . getmypid();

@unlink($dbFile);
if (is_dir($storageRoot)) {
    exec('rm -rf ' . escapeshellarg($storageRoot));
}
mkdir($storageRoot, 0775, true);

$conn = new Connection('sqlite:' . $dbFile);
(new MigrationRunner($conn))->migrate(__DIR__ . '/../../db/migrations');

$diskManager = new DiskManager([
    'local' => ['driver' => 'local', 'root' => $storageRoot, 'url' => '/storage'],
]);

$repo = new DbMetadataHandler($conn, $diskManager);
$disk = 'local';

echo "\n{$cyan}╔══════════════════════════════════════════════════╗{$reset}\n";
echo "{$cyan}║      DbMetadataHandler (SQLite) Test Suite        ║{$reset}\n";
echo "{$cyan}╚══════════════════════════════════════════════════╝{$reset}\n\n";

echo "{$yellow}► the DB metadata contract (tests/support/db-metadata-contract.php){$reset}\n";
require_once __DIR__ . '/../support/db-metadata-contract.php';
foreach (fx_db_contract_tests($repo, $disk, $diskManager, $storageRoot) as $name => $fn) {
    test($name, $fn);
}

echo "\n{$yellow}► core only: the S3 breadcrumb, migration 0009, the exporter{$reset}\n";

test('save() on a non-S3 (local) disk never stamps object_uuid', function () use ($repo, $conn, $disk) {
    $repo->save($disk, 'local-file.txt', ['title' => 'Local', 'uploaded_by' => 'u']);
    $stmt = $conn->pdo()->prepare('SELECT object_uuid FROM file_metadata WHERE disk = ? AND path_hash = ?');
    $stmt->execute([$disk, hash('sha256', 'local-file.txt')]);
    assertEqual(null, $stmt->fetch()['object_uuid']);
});

test('indexFile() on a non-S3 (local) disk never stamps object_uuid', function () use ($repo, $conn, $disk) {
    $repo->indexFile($disk, 'local-indexed.txt', ['uploaded_by' => 'u', 'size' => 1, 'modified' => 1, 'created' => 1], true);
    $stmt = $conn->pdo()->prepare('SELECT object_uuid FROM file_metadata WHERE disk = ? AND path_hash = ?');
    $stmt->execute([$disk, hash('sha256', 'local-indexed.txt')]);
    assertEqual(null, $stmt->fetch()['object_uuid']);
});

test('save() never overwrites an already-stamped object_uuid — the breadcrumb is immutable once set', function () use ($repo, $conn, $disk) {
    $repo->save($disk, 'stamped.txt', ['title' => 'V1', 'uploaded_by' => 'u']);
    $conn->pdo()->prepare('UPDATE file_metadata SET object_uuid = ? WHERE disk = ? AND path_hash = ?')
        ->execute(['preset-uuid', $disk, hash('sha256', 'stamped.txt')]);

    $repo->save($disk, 'stamped.txt', ['title' => 'V2', 'uploaded_by' => 'u']);

    $stmt = $conn->pdo()->prepare('SELECT title, object_uuid FROM file_metadata WHERE disk = ? AND path_hash = ?');
    $stmt->execute([$disk, hash('sha256', 'stamped.txt')]);
    $row = $stmt->fetch();
    assertEqual('V2', $row['title'], 'the rest of the row must still update normally');
    assertEqual('preset-uuid', $row['object_uuid'], 'an existing breadcrumb must never be replaced');
});

test('indexFile() never overwrites an already-stamped object_uuid', function () use ($repo, $conn, $disk) {
    $repo->indexFile($disk, 'stamped-indexed.txt', ['uploaded_by' => 'u', 'size' => 1, 'modified' => 1, 'created' => 1], true);
    $conn->pdo()->prepare('UPDATE file_metadata SET object_uuid = ? WHERE disk = ? AND path_hash = ?')
        ->execute(['preset-uuid-2', $disk, hash('sha256', 'stamped-indexed.txt')]);

    $repo->indexFile($disk, 'stamped-indexed.txt', ['uploaded_by' => 'u', 'size' => 2, 'modified' => 2, 'created' => 1], true);

    $stmt = $conn->pdo()->prepare('SELECT size, object_uuid FROM file_metadata WHERE disk = ? AND path_hash = ?');
    $stmt->execute([$disk, hash('sha256', 'stamped-indexed.txt')]);
    $row = $stmt->fetch();
    assertEqual(2, (int) $row['size'], 'the rest of the row must still update normally');
    assertEqual('preset-uuid-2', $row['object_uuid'], 'an existing breadcrumb must never be replaced');
});

test('addHold() keeps placed_by_scope (migration 0009) and still writes without the column', function () use ($repo, $disk, $diskManager) {
    $repo->addHold($disk, 'scope1', ['path' => 'a/b.txt', 'placed_by' => 'admin', 'placed_by_scope' => '', 'placed_at' => 1]);
    assertEqual('', $repo->getHold($disk, 'scope1')['placed_by_scope'] ?? null, 'unscoped admin scope round-trips');
    $repo->addHold($disk, 'scope2', ['path' => 'a/c.txt', 'placed_by_scope' => 'tenant1', 'placed_at' => 1]);
    assertEqual('tenant1', $repo->getHold($disk, 'scope2')['placed_by_scope'] ?? null);
    // A DB that hasn't run 0009 yet: the hold is still placed, just without the scope.
    $old = new Connection('sqlite::memory:');
    (new MigrationRunner($old))->migrate(__DIR__ . '/../../db/migrations');
    $old->pdo()->exec('ALTER TABLE legal_holds DROP COLUMN placed_by_scope');
    $oldRepo = new DbMetadataHandler($old, $diskManager);
    $prev = ini_set('error_log', '/dev/null');
    $oldRepo->addHold($disk, 'scope3', ['path' => 'x.txt', 'placed_by_scope' => 't', 'placed_at' => 1]);
    ini_set('error_log', (string) $prev);
    $h = $oldRepo->getHold($disk, 'scope3');
    assertTrue($h !== null && !isset($h['placed_by_scope']), 'placed without the scope column');
});

test('MetadataImporter never reassigns or wipes an existing owner', function () use ($repo, $disk, $conn) {
    $repo->save($disk, 'own/victim.txt', ['uploaded_by' => 'victim', 'title' => 'v']);
    $repo->save($disk, 'own/orphan.txt', ['title' => 'o']);
    $importer = new \FluxFiles\Db\MetadataImporter($conn);
    $res = $importer->import($disk, [
        ['path' => 'own/victim.txt', 'owner' => null, 'title' => 'changed'],     // wipe attempt
        ['path' => 'own/orphan.txt', 'owner' => 'attacker', 'title' => 'o2'],    // fills a null owner
        ['path' => 'own/fresh.txt', 'owner' => 'restored', 'title' => 'f'],      // new row keeps owner
    ], fn () => true, null);
    assertEqual([], $res['errors'] ?? [], 'no errors');
    assertEqual('victim', $repo->get($disk, 'own/victim.txt')['uploaded_by'] ?? null, 'owner not wiped');
    assertEqual('changed', $repo->get($disk, 'own/victim.txt')['title'] ?? null, 'other fields still restored');
    $res = $importer->import($disk, [['path' => 'own/victim.txt', 'owner' => 'attacker']], fn () => true, null);
    assertEqual('victim', $repo->get($disk, 'own/victim.txt')['uploaded_by'] ?? null, 'owner not reassigned');
    assertEqual('attacker', $repo->get($disk, 'own/orphan.txt')['uploaded_by'] ?? null, 'ownerless row filled');
    assertEqual('restored', $repo->get($disk, 'own/fresh.txt')['uploaded_by'] ?? null, 'new row owner kept');
});

test('audit 2026-12-06: prefix matches are byte-exact (SQLite LIKE ignores case)', function () use ($repo, $conn) {
    $d = 'casecheck';
    $repo->save($d, 'docs/report.txt', ['title' => 'Bob report', 'uploaded_by' => 'bob']);
    $repo->save($d, 'DOCS/a.txt', ['title' => 'Alice report', 'uploaded_by' => 'alice']);
    $repo->save($d, 'acme/x.txt', ['title' => 'tenant one report']);
    $repo->save($d, 'ACME/y.txt', ['title' => 'tenant two report']);
    $repo->save($d, 'a_b/z.txt', ['title' => 'underscore report']);
    $repo->save($d, 'aXb/w.txt', ['title' => 'wildcard report']);

    $repo->deleteChildren($d, 'DOCS');
    assertTrue($repo->get($d, 'docs/report.txt') !== null, "deleting DOCS/ must not wipe docs/ rows (owner_only bypass)");
    assertEqual(null, $repo->get($d, 'DOCS/a.txt'), 'DOCS/ rows are deleted');

    $paths = array_column($repo->search($d, 'report', 50, 'acme'), 'file_key');
    assertTrue(in_array('acme/x.txt', $paths, true) && !in_array('ACME/y.txt', $paths, true), 'search scoped to acme never returns ACME rows: ' . json_encode($paths));
    $paths = array_column($repo->search($d, 'report', 50, 'a_b'), 'file_key');
    assertTrue($paths === ['a_b/z.txt'], 'underscore stays literal: ' . json_encode($paths));

    $repo->trackDir($d, 'shared/inner');
    $repo->trackDir($d, 'SHARED/inner');
    $repo->deleteDirPrefix($d, 'SHARED');
    $dirs = array_keys($repo->dirsCreated($d));
    assertTrue(in_array('shared/inner', $dirs, true) && !in_array('SHARED/inner', $dirs, true), 'deleteDirPrefix is exact: ' . json_encode($dirs));
    $folders = array_column($repo->searchFolders($d, 'inner', 50, 'shared'), 'dir_key');
    assertTrue($folders === ['shared/inner'], 'searchFolders is exact: ' . json_encode($folders));

    $rows = iterator_to_array((new \FluxFiles\Db\MetadataExporter($conn))->rows($d, 'acme'), false);
    assertEqual(['acme/x.txt'], array_column($rows, 'path'), 'export is exact');
    $repo->save($d, 'acme/.env', ['title' => 'secret']);
    $fm = new \FluxFiles\FileManager(new \FluxFiles\DiskManager(['local' => ['driver' => 'local', 'root' => sys_get_temp_dir()]]),
        new \FluxFiles\Claims('u', ['read'], ['local'], 'acme', 10, null, 0), $repo);
    $rows = iterator_to_array((new \FluxFiles\Db\MetadataExporter($conn))->rows($d, 'acme', null, fn (string $p): bool => $fm->isPathVisibleToToken($p)), false);
    assertEqual(['acme/x.txt'], array_column($rows, 'path'), 'export skips dotfiles without show_hidden');
});

@unlink($dbFile);
@unlink($dbFile . '-wal');
@unlink($dbFile . '-shm');
exec('rm -rf ' . escapeshellarg($storageRoot));

// ═══════════════════════════════════════════════════════════════
// Summary
// ═══════════════════════════════════════════════════════════════

echo "\n{$cyan}══════════════════════════════════════════════════{$reset}\n";
echo "{$cyan}  Results: {$green}{$passed} passed{$reset}";
if ($failed > 0) {
    echo ", {$red}{$failed} failed{$reset}";
}
echo "\n{$cyan}══════════════════════════════════════════════════{$reset}\n\n";

exit($failed > 0 ? 1 : 0);
