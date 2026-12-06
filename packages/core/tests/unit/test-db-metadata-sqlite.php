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

// ═══════════════════════════════════════════════════════════════
echo "{$yellow}► save()/get() roundtrip{$reset}\n";
// ═══════════════════════════════════════════════════════════════

test('get() returns null for an untouched key', function () use ($repo, $disk) {
    assertEqual(null, $repo->get($disk, 'nope.txt'));
});

test('save() then get() roundtrips title/alt/caption/tags/uploaded_by', function () use ($repo, $disk) {
    $repo->save($disk, 'photo.jpg', [
        'title' => 'A Photo', 'alt_text' => 'alt', 'caption' => 'cap', 'tags' => 'a,b',
        'uploaded_by' => 'user-1', 'mime' => 'image/jpeg', 'size' => 1234,
        'width' => 800, 'height' => 600, 'modified' => 1000, 'created' => 900,
    ]);
    $meta = $repo->get($disk, 'photo.jpg');
    assertEqual('A Photo', $meta['title']);
    assertEqual('alt', $meta['alt_text']);
    assertEqual('cap', $meta['caption']);
    assertEqual('a,b', $meta['tags']);
    assertEqual('user-1', $meta['uploaded_by']);
});

test('save() with only upload-time fields still yields "" defaults for text fields', function () use ($repo, $disk) {
    $repo->save($disk, 'plain.jpg', [
        'uploaded_by' => 'user-2', 'size' => 10, 'modified' => 100, 'created' => 100,
    ]);
    $meta = $repo->get($disk, 'plain.jpg');
    assertEqual('', $meta['title']);
    assertEqual('', $meta['alt_text']);
    assertEqual('', $meta['caption']);
    assertEqual('', $meta['tags']);
});

test('created_at is sticky on the first write and not overwritten by a later save()', function () use ($repo, $disk) {
    $repo->save($disk, 'sticky.jpg', ['uploaded_by' => 'u', 'created' => 500]);
    $repo->save($disk, 'sticky.jpg', ['uploaded_by' => 'u', 'created' => 999]);
    $bulk = $repo->getBulk($disk, ['sticky.jpg']);
    assertEqual(500, $bulk['sticky.jpg']['created']);
});

// ═══════════════════════════════════════════════════════════════
echo "\n{$yellow}► indexFile(){$reset}\n";
// ═══════════════════════════════════════════════════════════════

test('indexFile(overwrite=false) is a true no-op on an existing row', function () use ($repo, $disk) {
    $repo->indexFile($disk, 'idx.jpg', ['mime' => 'image/jpeg', 'size' => 1], false);
    $second = $repo->indexFile($disk, 'idx.jpg', ['mime' => 'image/png', 'size' => 999], false);
    assertEqual(false, $second);
    $bulk = $repo->getBulk($disk, ['idx.jpg']);
    assertEqual('image/jpeg', $bulk['idx.jpg']['mime']);
    assertEqual(1, $bulk['idx.jpg']['size']);
});

test('indexFile(overwrite=true) updates the row and returns true', function () use ($repo, $disk) {
    $repo->indexFile($disk, 'idx2.jpg', ['mime' => 'image/jpeg', 'size' => 1], false);
    $result = $repo->indexFile($disk, 'idx2.jpg', ['mime' => 'image/png', 'size' => 999], true);
    assertEqual(true, $result);
    $bulk = $repo->getBulk($disk, ['idx2.jpg']);
    assertEqual('image/png', $bulk['idx2.jpg']['mime']);
    assertEqual(999, $bulk['idx2.jpg']['size']);
});

// ═══════════════════════════════════════════════════════════════
echo "\n{$yellow}► saveHash() before save() (real upload ordering){$reset}\n";
// ═══════════════════════════════════════════════════════════════

test('saveHash() on a brand-new key, then save(), preserves the hash', function () use ($repo, $disk) {
    $repo->saveHash($disk, 'hashed.jpg', 'deadbeef');
    $repo->save($disk, 'hashed.jpg', ['uploaded_by' => 'u3', 'size' => 5, 'modified' => 1, 'created' => 1]);
    $found = $repo->findByHash($disk, 'deadbeef');
    assertTrue($found !== null, 'findByHash should locate the row saveHash() created');
    assertEqual('hashed.jpg', $found['file_key']);
});

// ═══════════════════════════════════════════════════════════════
echo "\n{$yellow}► search(){$reset}\n";
// ═══════════════════════════════════════════════════════════════

test('search() finds by title within a path prefix and excludes reserved/hidden paths', function () use ($repo, $disk) {
    $repo->save($disk, 'docs/report.pdf', ['title' => 'Quarterly Report', 'uploaded_by' => 'u']);
    $repo->save($disk, 'docs/.hidden.pdf', ['title' => 'Quarterly Report', 'uploaded_by' => 'u']);
    $repo->save($disk, '_fluxfiles/meta/x.json', ['title' => 'Quarterly Report', 'uploaded_by' => 'u']);
    $repo->save($disk, 'other/report.pdf', ['title' => 'Quarterly Report', 'uploaded_by' => 'u']);

    $results = $repo->search($disk, 'Quarterly', 50, 'docs');
    $keys = array_column($results, 'file_key');
    assertTrue(in_array('docs/report.pdf', $keys, true), 'finds the in-scope match');
    assertTrue(!in_array('docs/.hidden.pdf', $keys, true), 'excludes hidden path by default');
    assertTrue(!in_array('_fluxfiles/meta/x.json', $keys, true), 'excludes reserved path');
    assertTrue(!in_array('other/report.pdf', $keys, true), 'excludes out-of-prefix match');
});

test('search() highlight wraps the match in <mark>', function () use ($repo, $disk) {
    $repo->save($disk, 'mark-test.txt', ['title' => 'Highlight Me', 'uploaded_by' => 'u']);
    $results = $repo->search($disk, 'Highlight', 50, '');
    $row = null;
    foreach ($results as $r) {
        if ($r['file_key'] === 'mark-test.txt') {
            $row = $r;
        }
    }
    assertTrue($row !== null);
    assertTrue(str_contains($row['title_hl'], '<mark>'), 'title_hl should contain <mark>');
});

test('search() respects the limit', function () use ($repo, $disk) {
    for ($i = 0; $i < 5; $i++) {
        $repo->save($disk, "limit-test-{$i}.txt", ['title' => 'LimitCase', 'uploaded_by' => 'u']);
    }
    $results = $repo->search($disk, 'LimitCase', 3, '');
    assertEqual(3, count($results));
});

// ═══════════════════════════════════════════════════════════════
echo "\n{$yellow}► renameChildren() — source wins on collision{$reset}\n";
// ═══════════════════════════════════════════════════════════════

test('renameChildren() moves a whole subtree', function () use ($repo, $disk) {
    $repo->save($disk, 'movefrom/a.txt', ['title' => 'A', 'uploaded_by' => 'u']);
    $repo->save($disk, 'movefrom/b.txt', ['title' => 'B', 'uploaded_by' => 'u']);
    $count = $repo->renameChildren($disk, 'movefrom', 'moveto');
    assertEqual(2, $count);
    assertEqual(null, $repo->get($disk, 'movefrom/a.txt'));
    assertTrue($repo->get($disk, 'moveto/a.txt') !== null);
});

test('renameChildren() collision: renamed/source entry wins over an existing destination row', function () use ($repo, $disk) {
    $repo->save($disk, 'coll-src/f.txt', ['title' => 'FromSource', 'uploaded_by' => 'u']);
    $repo->save($disk, 'coll-dst/f.txt', ['title' => 'AlreadyThere', 'uploaded_by' => 'u']);
    $repo->renameChildren($disk, 'coll-src', 'coll-dst');
    $meta = $repo->get($disk, 'coll-dst/f.txt');
    assertEqual('FromSource', $meta['title']);
});

// ═══════════════════════════════════════════════════════════════
echo "\n{$yellow}► directory index{$reset}\n";
// ═══════════════════════════════════════════════════════════════

test('trackDir()/dirsCreated() round trip', function () use ($repo, $disk) {
    $repo->trackDir($disk, 'projects/alpha');
    $dirs = $repo->dirsCreated($disk);
    assertTrue(array_key_exists('projects/alpha', $dirs));
});

test('trackParents() tracks every ancestor segment', function () use ($repo, $disk) {
    $repo->trackParents($disk, 'projects/beta/gamma/file.txt');
    $dirs = $repo->dirsCreated($disk);
    assertTrue(array_key_exists('projects', $dirs));
    assertTrue(array_key_exists('projects/beta', $dirs));
    assertTrue(array_key_exists('projects/beta/gamma', $dirs));
});

test('searchFolders() finds a tracked directory by name', function () use ($repo, $disk) {
    $repo->trackDir($disk, 'searchable-dir');
    $results = $repo->searchFolders($disk, 'searchable', 50, '');
    $keys = array_column($results, 'dir_key');
    assertTrue(in_array('searchable-dir', $keys, true));
});

test('renameDirPrefix() destination wins on collision', function () use ($repo, $disk) {
    $repo->trackDir($disk, 'dir-coll-src');
    $repo->trackDir($disk, 'dir-coll-dst');
    $repo->renameDirPrefix($disk, 'dir-coll-src', 'dir-coll-dst');
    $dirs = $repo->dirsCreated($disk);
    assertTrue(array_key_exists('dir-coll-dst', $dirs), 'destination entry survives');
    assertTrue(!array_key_exists('dir-coll-src', $dirs), 'source entry is gone either way');
});

test('deleteDirPrefix() removes a directory subtree', function () use ($repo, $disk) {
    $repo->trackDir($disk, 'del-dir');
    $repo->trackDir($disk, 'del-dir/child');
    $count = $repo->deleteDirPrefix($disk, 'del-dir');
    assertTrue($count >= 2);
    $dirs = $repo->dirsCreated($disk);
    assertTrue(!array_key_exists('del-dir', $dirs));
});

// ═══════════════════════════════════════════════════════════════
echo "\n{$yellow}► findByHash() scoping{$reset}\n";
// ═══════════════════════════════════════════════════════════════

test('findByHash() respects pathPrefix and ownerUserId scoping', function () use ($repo, $disk) {
    $repo->saveHash($disk, 'scope/owned-by-a.txt', 'hash-scope-1');
    $repo->save($disk, 'scope/owned-by-a.txt', ['uploaded_by' => 'user-a']);

    $found = $repo->findByHash($disk, 'hash-scope-1', 'scope', 'user-a');
    assertTrue($found !== null);

    $notFound = $repo->findByHash($disk, 'hash-scope-1', 'other-scope', 'user-a');
    assertEqual(null, $notFound);

    $wrongOwner = $repo->findByHash($disk, 'hash-scope-1', 'scope', 'user-b');
    assertEqual(null, $wrongOwner);
});

// ═══════════════════════════════════════════════════════════════
echo "\n{$yellow}► trash{$reset}\n";
// ═══════════════════════════════════════════════════════════════

test('addTrash()/getTrash()/removeTrash() round trip a file entry', function () use ($repo, $disk) {
    $repo->addTrash($disk, 'trash-id-1', [
        'original_key' => 'was/here.txt', 'disk' => $disk, 'basename' => 'here.txt',
        'size' => 42, 'deleted_at' => 111, 'deleted_by' => 'u',
        'variants' => ['thumb' => 'x'], 'meta' => ['title' => 'T'],
    ]);
    $entry = $repo->getTrash($disk, 'trash-id-1');
    assertTrue($entry !== null);
    assertEqual('was/here.txt', $entry['original_key']);
    assertEqual(false, $entry['is_dir']);
    assertEqual(['thumb' => 'x'], $entry['variants']);
    assertEqual([], $entry['files']);

    $repo->removeTrash($disk, 'trash-id-1');
    assertEqual(null, $repo->getTrash($disk, 'trash-id-1'));
});

test('addTrash() round trips a directory entry with files/dirs arrays', function () use ($repo, $disk) {
    $repo->addTrash($disk, 'trash-id-2', [
        'original_key' => 'was/a/dir', 'disk' => $disk, 'basename' => 'dir',
        'is_dir' => true, 'size' => 100, 'deleted_at' => 222, 'deleted_by' => 'u',
        'files' => ['a.txt', 'b.txt'], 'dirs' => ['sub'],
    ]);
    $entry = $repo->getTrash($disk, 'trash-id-2');
    assertEqual(true, $entry['is_dir']);
    assertEqual(['a.txt', 'b.txt'], $entry['files']);
    assertEqual(['sub'], $entry['dirs']);
    assertEqual([], $entry['variants'], 'variants defaults to [] on a directory entry');
});

test('allTrash() returns every entry for a disk keyed by id', function () use ($repo, $disk) {
    $repo->addTrash($disk, 'trash-id-3', ['original_key' => 'x', 'disk' => $disk]);
    $all = $repo->allTrash($disk);
    assertTrue(array_key_exists('trash-id-3', $all));
});

// ═══════════════════════════════════════════════════════════════
echo "\n{$yellow}► audit log{$reset}\n";
// ═══════════════════════════════════════════════════════════════

test('audit()/readAudit() round trip', function () use ($repo, $disk) {
    $repo->audit($disk, 'upload', ['user_id' => 'u1', 'file_key' => 'f.txt', 'ip' => '1.2.3.4']);
    $entries = $repo->readAudit($disk);
    $found = false;
    foreach ($entries as $e) {
        if ($e['action'] === 'upload' && $e['file_key'] === 'f.txt') {
            $found = true;
        }
    }
    assertTrue($found);
});

test('readAudit(userId) filters to that user only', function () use ($repo, $disk) {
    $repo->audit($disk, 'delete', ['user_id' => 'user-filter-a', 'file_key' => 'a.txt']);
    $repo->audit($disk, 'delete', ['user_id' => 'user-filter-b', 'file_key' => 'b.txt']);
    $entries = $repo->readAudit($disk, 'user-filter-a');
    foreach ($entries as $e) {
        assertEqual('user-filter-a', $e['user_id']);
    }
});

test('readAuditArchive() is always empty — no archive concept in DB mode', function () use ($repo, $disk) {
    assertEqual([], $repo->readAuditArchive($disk));
});

test('purgeAuditBefore() removes old rows and archives_deleted is always 0', function () use ($repo, $disk) {
    $repo->audit($disk, 'old-action', ['user_id' => 'u', 'file_key' => 'old.txt']);
    // Directly age the row so it falls before the purge cutoff.
    $conn = null;
    $result = $repo->purgeAuditBefore($disk, time() + 3600);
    assertEqual(0, $result['archives_deleted']);
    assertTrue($result['live_lines_removed'] >= 1);
});

// ═══════════════════════════════════════════════════════════════
echo "\n{$yellow}► countChildren() — live storage walk, not COUNT(*){$reset}\n";
// ═══════════════════════════════════════════════════════════════

test('countChildren() counts a real file with no DB row, and ignores a DB row with no real file', function () use ($repo, $disk, $diskManager, $storageRoot) {
    mkdir($storageRoot . '/count-test', 0775, true);
    file_put_contents($storageRoot . '/count-test/untracked.txt', 'hello');

    $repo->save($disk, 'count-test/phantom.txt', ['uploaded_by' => 'u']);

    $count = $repo->countChildren($disk, 'count-test');
    assertEqual(1, $count, 'only the real file on disk should be counted');
});

// ═══════════════════════════════════════════════════════════════
echo "\n{$yellow}► delete()/deleteChildren(){$reset}\n";
// ═══════════════════════════════════════════════════════════════

test('delete() removes a single row', function () use ($repo, $disk) {
    $repo->save($disk, 'to-delete.txt', ['uploaded_by' => 'u']);
    $repo->delete($disk, 'to-delete.txt');
    assertEqual(null, $repo->get($disk, 'to-delete.txt'));
});

test('deleteChildren() removes a whole subtree', function () use ($repo, $disk) {
    $repo->save($disk, 'del-tree/a.txt', ['uploaded_by' => 'u']);
    $repo->save($disk, 'del-tree/b.txt', ['uploaded_by' => 'u']);
    $count = $repo->deleteChildren($disk, 'del-tree');
    assertEqual(2, $count);
    assertEqual(null, $repo->get($disk, 'del-tree/a.txt'));
});

// ═══════════════════════════════════════════════════════════════
echo "\n{$yellow}► S3/R2 breadcrumb (docs/design/DB-STORAGE-MIGRATION-DESIGN.md §8){$reset}\n";
// ═══════════════════════════════════════════════════════════════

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

// ═══════════════════════════════════════════════════════════════
echo "\n{$yellow}► legal hold storage primitives{$reset}\n";
// ═══════════════════════════════════════════════════════════════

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

test('addHold()/getHold() roundtrip', function () use ($repo, $disk) {
    $repo->addHold($disk, 'h1', [
        'path' => 'docs/contract.pdf', 'is_dir' => false, 'reason' => 'litigation',
        'placed_by' => 'admin', 'placed_at' => 1000,
    ]);
    $hold = $repo->getHold($disk, 'h1');
    assertEqual('docs/contract.pdf', $hold['path']);
    assertEqual('litigation', $hold['reason']);
    assertEqual(null, $hold['released_at']);
});

test('countActiveHolds() counts only non-released holds', function () use ($repo, $disk) {
    $repo->addHold($disk, 'h2', ['path' => 'a.txt', 'placed_at' => 1000]);
    $repo->addHold($disk, 'h3', ['path' => 'b.txt', 'placed_at' => 1000]);
    $repo->releaseHold($disk, 'h3', ['released_at' => 2000, 'released_by' => 'admin', 'release_reason' => 'done']);
    $active = $repo->countActiveHolds($disk);
    assertTrue($active >= 2, "expected at least 2 active holds, got {$active}");
    $released = $repo->getHold($disk, 'h3');
    assertEqual(2000, $released['released_at']);
});

test('holdCovering() matches the exact path and an ancestor folder, not a released hold', function () use ($repo, $disk) {
    $repo->addHold($disk, 'h4', ['path' => 'projects/alpha', 'is_dir' => true, 'placed_at' => 1000]);
    assertTrue($repo->holdCovering($disk, 'projects/alpha') !== null, 'exact path should be covered');
    assertTrue($repo->holdCovering($disk, 'projects/alpha/file.txt') !== null, 'descendant of held folder should be covered');
    assertEqual(null, $repo->holdCovering($disk, 'projects/beta'), 'unrelated path should not be covered');
});

test('holdCovering() is NOT bidirectional (a hold on a child does not cover its parent)', function () use ($repo, $disk) {
    $repo->addHold($disk, 'h5', ['path' => 'projects/gamma/child.txt', 'placed_at' => 1000]);
    assertEqual(null, $repo->holdCovering($disk, 'projects/gamma'));
});

test('holdBlocking() IS bidirectional (a hold on a child blocks its parent folder)', function () use ($repo, $disk) {
    $repo->addHold($disk, 'h6', ['path' => 'projects/delta/child.txt', 'placed_at' => 1000]);
    assertTrue($repo->holdBlocking($disk, 'projects/delta') !== null, 'ancestor of a held descendant should be blocked');
});

test('allHolds() returns every hold on the disk, keyed by id', function () use ($repo, $disk) {
    $all = $repo->allHolds($disk);
    assertTrue(isset($all['h1']), 'h1 should be present');
    assertTrue(isset($all['h4']), 'h4 should be present');
});

// ═══════════════════════════════════════════════════════════════
// Cleanup
// ═══════════════════════════════════════════════════════════════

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

// ═══════════════════════════════════════════════════════════════
echo "\n{$yellow}► getBulk() batching + copyIndexEntry(){$reset}\n";
// ═══════════════════════════════════════════════════════════════

test('getBulk() returns the same shape: row fields for hits, null for misses, input order', function () use ($repo, $disk) {
    $repo->indexFile($disk, 'gb/a.jpg', ['title' => 'A', 'mime' => 'image/jpeg', 'width' => 3, 'height' => 4, 'size' => 99, 'uploaded_by' => 'u1']);
    $bulk = $repo->getBulk($disk, ['gb/missing.jpg', 'gb/a.jpg']);
    assertEqual(['gb/missing.jpg', 'gb/a.jpg'], array_keys($bulk), 'input order');
    assertEqual(null, $bulk['gb/missing.jpg'], 'miss is null');
    assertEqual(['title', 'alt_text', 'caption', 'tags', 'uploaded_by', 'mime', 'width', 'height', 'size', 'modified', 'created'], array_keys($bulk['gb/a.jpg']), 'row shape');
    assertEqual('A', $bulk['gb/a.jpg']['title']);
    assertEqual('u1', $bulk['gb/a.jpg']['uploaded_by']);
    assertEqual(99, (int) $bulk['gb/a.jpg']['size']);
    assertEqual([], $repo->getBulk($disk, []), 'empty input');
});

test('getBulk() over 1200 keys (chunked) finds every hit, nulls the rest, scopes by disk', function () use ($repo, $disk) {
    $keys = [];
    for ($i = 0; $i < 1200; $i++) {
        $keys[] = "gbm/f{$i}.txt";
        if ($i % 3 === 0) { $repo->indexFile($disk, "gbm/f{$i}.txt", ['title' => "T{$i}"]); }
    }
    $repo->indexFile('otherdisk', 'gbm/f1.txt', ['title' => 'wrong disk']);
    $bulk = $repo->getBulk($disk, $keys);
    assertEqual(1200, count($bulk), 'one result per key');
    for ($i = 0; $i < 1200; $i++) {
        if ($i % 3 === 0) { assertEqual("T{$i}", $bulk["gbm/f{$i}.txt"]['title'], "hit $i"); }
        else { assertEqual(null, $bulk["gbm/f{$i}.txt"], "miss $i"); }
    }
});

test('copyIndexEntry() carries the whole row (hash, mime, size, dims, dates, null text) to another key', function () use ($repo, $disk) {
    $repo->indexFile($disk, 'ci/src.jpg', ['mime' => 'image/jpeg', 'width' => 10, 'height' => 20, 'size' => 555, 'modified' => 1700000000, 'created' => 1600000000, 'uploaded_by' => 'o', 'file_hash' => 'abc123']);
    $repo->save($disk, 'ci/dst.jpg', ['uploaded_by' => 'o']); // what the old copyMetadata() did: sidecar fields only
    $repo->copyIndexEntry($disk, 'ci/src.jpg', $disk, 'ci/dst.jpg');
    $b = $repo->getBulk($disk, ['ci/src.jpg', 'ci/dst.jpg']);
    assertEqual($b['ci/src.jpg'], $b['ci/dst.jpg'], 'public row fields equal');
    assertEqual(null, $b['ci/dst.jpg']['title'], 'null title stays null (not "")');
    assertEqual('image/jpeg', $b['ci/dst.jpg']['mime']);
    $dups = $repo->findByHash($disk, 'abc123');
    assertTrue($dups !== null, 'hash carried');
    $repo->copyIndexEntry($disk, 'ci/none.jpg', $disk, 'ci/other.jpg'); // no source row: no-op
    assertEqual(null, $repo->getBulk($disk, ['ci/other.jpg'])['ci/other.jpg'], 'nothing created');
});

test('copyIndexEntry() keeps the destination owner and stamps fresh dates for a copy; get() sees an owned row with a NULL title', function () use ($repo, $disk) {
    $repo->indexFile($disk, 'n9/src.jpg', ['uploaded_by' => 'src', 'mime' => 'image/jpeg', 'size' => 5, 'created' => 100, 'modified' => 200]);
    $repo->save($disk, 'n9/dst.jpg', ['uploaded_by' => 'copier']);
    $repo->copyIndexEntry($disk, 'n9/src.jpg', $disk, 'n9/dst.jpg', false, true);
    $r = $repo->getBulk($disk, ['n9/dst.jpg'])['n9/dst.jpg'];
    assertEqual('copier', $r['uploaded_by'], 'a copy belongs to the copier');
    assertTrue((int) $r['created'] >= time() - 10 && (int) $r['modified'] >= time() - 10, 'fresh dates on copy');
    assertEqual('image/jpeg', $r['mime']);
    $repo->copyIndexEntry($disk, 'n9/src.jpg', $disk, 'n9/moved.jpg');           // move/rename form
    $m = $repo->getBulk($disk, ['n9/moved.jpg'])['n9/moved.jpg'];
    assertEqual(100, (int) $m['created'], 'move keeps created');
    assertEqual('src', $m['uploaded_by'], 'no destination row: source owner');
    // N8: a row with an owner but a NULL title is NOT "no metadata" (core: null only when both are null).
    $g = $repo->get($disk, 'n9/src.jpg');
    assertTrue($g !== null && $g['uploaded_by'] === 'src', 'owned row with NULL title is returned by get()');
});

test('copyIndexEntry() on a MOVE carries the source owner; a leftover destination row never decides (a copy keeps the destination)', function () use ($repo, $disk) {
    $repo->indexFile($disk, 'n10/src.jpg', ['uploaded_by' => 'alice', 'mime' => 'image/jpeg', 'size' => 5]);
    $repo->save($disk, 'n10/leftover.jpg', ['uploaded_by' => 'mallory']);       // stale row from an out-of-band delete
    $repo->copyIndexEntry($disk, 'n10/src.jpg', $disk, 'n10/leftover.jpg', true);
    assertEqual('alice', $repo->getBulk($disk, ['n10/leftover.jpg'])['n10/leftover.jpg']['uploaded_by'], 'a move keeps the source owner');
    $repo->save($disk, 'n10/copy.jpg', ['uploaded_by' => 'bob']);
    $repo->copyIndexEntry($disk, 'n10/src.jpg', $disk, 'n10/copy.jpg', false, true);
    assertEqual('bob', $repo->getBulk($disk, ['n10/copy.jpg'])['n10/copy.jpg']['uploaded_by'], 'a copy keeps what save() decided');
});

test('root hold (path "", "/" or ".") covers every nested path in the DB backend', function () use ($repo, $disk) {
    foreach (['rootA' => '', 'rootB' => '/', 'rootC' => '.'] as $hid => $p) {
        $repo->addHold($disk, $hid, ['path' => $p, 'placed_at' => 1]);
        assertTrue($repo->holdBlocking($disk, 'free/x.txt') !== null, "holdBlocking under '{$p}'");
        assertTrue($repo->holdCovering($disk, 'free/x.txt') !== null, "holdCovering under '{$p}'");
        assertTrue($repo->holdsCoveringMany($disk, ['free/x.txt'])['free/x.txt'] !== null, "holdsCoveringMany under '{$p}'");
        $repo->releaseHold($disk, $hid, ['released_at' => 2, 'released_by' => 'a', 'release_reason' => 'x']);
    }
});

test('DB backend: the disk root is blocked by ANY active hold (bidirectional) but only "covered" by a root hold', function () use ($repo, $disk) {
    $repo->addHold($disk, 'sub1', ['path' => 'contracts', 'placed_at' => 1]);
    foreach (['', '/', '.', '..', './', '\\'] as $root) {
        assertTrue($repo->holdBlocking($disk, $root) !== null, "holdBlocking('{$root}') sees the nested hold");
        assertTrue($repo->holdCovering($disk, $root) === null, "holdCovering('{$root}') is not covered by a nested hold");
    }
    $repo->releaseHold($disk, 'sub1', ['released_at' => 2, 'released_by' => 'a', 'release_reason' => 'x']);
    // Hand-edited / migrated odd spellings still mean the root.
    foreach (['././', '/..', '\\', '..'] as $i => $p) {
        $repo->addHold($disk, "odd{$i}", ['path' => $p, 'placed_at' => 1]);
        assertTrue($repo->holdBlocking($disk, 'free/x.txt') !== null, "hold stored as '{$p}' covers nested paths");
        $repo->releaseHold($disk, "odd{$i}", ['released_at' => 2, 'released_by' => 'a', 'release_reason' => 'x']);
    }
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
