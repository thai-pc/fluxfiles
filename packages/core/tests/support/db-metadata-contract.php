<?php

/**
 * The DB metadata contract (docs/design/ONE-SQL-HANDLER-DESIGN.md): what every SQL-backed
 * MetadataRepositoryInterface must do, whatever host runs it. Run by the core handler on
 * SQLite, MySQL and PostgreSQL, and by the Laravel and WordPress handlers on their own
 * schemas.
 *
 * The host passes a handler over EMPTY tables whose DiskManager has a local-driver disk
 * named $disk rooted at $storageRoot (an existing, empty directory). The tests run in
 * order on that one handler and may build on each other's rows.
 *
 * @return array<string, callable(): void> test name => body (throws on failure)
 */

declare(strict_types=1);

function fxc_ok($cond, string $msg = 'expected true'): void
{
    if (!$cond) {
        throw new \RuntimeException($msg);
    }
}

function fxc_eq($expected, $actual, string $msg = ''): void
{
    if ($expected !== $actual) {
        throw new \RuntimeException(($msg !== '' ? $msg . ': ' : '') . 'expected ' . json_encode($expected) . ' got ' . json_encode($actual));
    }
}

function fx_db_contract_tests(\FluxFiles\MetadataRepositoryInterface $repo, string $disk, \FluxFiles\DiskManager $diskManager, string $storageRoot): array
{
    return [
        'get() returns null for an untouched key' => function () use ($repo, $disk) {
        fxc_eq(null, $repo->get($disk, 'nope.txt'));
    },
        'save() then get() roundtrips title/alt/caption/tags/uploaded_by' => function () use ($repo, $disk) {
        $repo->save($disk, 'photo.jpg', [
            'title' => 'A Photo', 'alt_text' => 'alt', 'caption' => 'cap', 'tags' => 'a,b',
            'uploaded_by' => 'user-1', 'mime' => 'image/jpeg', 'size' => 1234,
            'width' => 800, 'height' => 600, 'modified' => 1000, 'created' => 900,
        ]);
        $meta = $repo->get($disk, 'photo.jpg');
        fxc_eq('A Photo', $meta['title']);
        fxc_eq('alt', $meta['alt_text']);
        fxc_eq('cap', $meta['caption']);
        fxc_eq('a,b', $meta['tags']);
        fxc_eq('user-1', $meta['uploaded_by']);
    },
        'save() with only upload-time fields still yields "" defaults for text fields' => function () use ($repo, $disk) {
        $repo->save($disk, 'plain.jpg', [
            'uploaded_by' => 'user-2', 'size' => 10, 'modified' => 100, 'created' => 100,
        ]);
        $meta = $repo->get($disk, 'plain.jpg');
        fxc_eq('', $meta['title']);
        fxc_eq('', $meta['alt_text']);
        fxc_eq('', $meta['caption']);
        fxc_eq('', $meta['tags']);
    },
        'created_at is sticky on the first write and not overwritten by a later save()' => function () use ($repo, $disk) {
        $repo->save($disk, 'sticky.jpg', ['uploaded_by' => 'u', 'created' => 500]);
        $repo->save($disk, 'sticky.jpg', ['uploaded_by' => 'u', 'created' => 999]);
        $bulk = $repo->getBulk($disk, ['sticky.jpg']);
        fxc_eq(500, $bulk['sticky.jpg']['created']);
    },
        'indexFile(overwrite=false) is a true no-op on an existing row' => function () use ($repo, $disk) {
        $repo->indexFile($disk, 'idx.jpg', ['mime' => 'image/jpeg', 'size' => 1], false);
        $second = $repo->indexFile($disk, 'idx.jpg', ['mime' => 'image/png', 'size' => 999], false);
        fxc_eq(false, $second);
        $bulk = $repo->getBulk($disk, ['idx.jpg']);
        fxc_eq('image/jpeg', $bulk['idx.jpg']['mime']);
        fxc_eq(1, $bulk['idx.jpg']['size']);
    },
        'indexFile(overwrite=true) updates the row and returns true' => function () use ($repo, $disk) {
        $repo->indexFile($disk, 'idx2.jpg', ['mime' => 'image/jpeg', 'size' => 1], false);
        $result = $repo->indexFile($disk, 'idx2.jpg', ['mime' => 'image/png', 'size' => 999], true);
        fxc_eq(true, $result);
        $bulk = $repo->getBulk($disk, ['idx2.jpg']);
        fxc_eq('image/png', $bulk['idx2.jpg']['mime']);
        fxc_eq(999, $bulk['idx2.jpg']['size']);
    },
        'saveHash() on a brand-new key, then save(), preserves the hash' => function () use ($repo, $disk) {
        $repo->saveHash($disk, 'hashed.jpg', 'deadbeef');
        $repo->save($disk, 'hashed.jpg', ['uploaded_by' => 'u3', 'size' => 5, 'modified' => 1, 'created' => 1]);
        $found = $repo->findByHash($disk, 'deadbeef');
        fxc_ok($found !== null, 'findByHash should locate the row saveHash() created');
        fxc_eq('hashed.jpg', $found['file_key']);
    },
        'search() finds by title within a path prefix and excludes reserved/hidden paths' => function () use ($repo, $disk) {
        $repo->save($disk, 'docs/report.pdf', ['title' => 'Quarterly Report', 'uploaded_by' => 'u']);
        $repo->save($disk, 'docs/.hidden.pdf', ['title' => 'Quarterly Report', 'uploaded_by' => 'u']);
        $repo->save($disk, '_fluxfiles/meta/x.json', ['title' => 'Quarterly Report', 'uploaded_by' => 'u']);
        $repo->save($disk, 'other/report.pdf', ['title' => 'Quarterly Report', 'uploaded_by' => 'u']);
    
        $results = $repo->search($disk, 'Quarterly', 50, 'docs');
        $keys = array_column($results, 'file_key');
        fxc_ok(in_array('docs/report.pdf', $keys, true), 'finds the in-scope match');
        fxc_ok(!in_array('docs/.hidden.pdf', $keys, true), 'excludes hidden path by default');
        fxc_ok(!in_array('_fluxfiles/meta/x.json', $keys, true), 'excludes reserved path');
        fxc_ok(!in_array('other/report.pdf', $keys, true), 'excludes out-of-prefix match');
    },
        'search() highlight wraps the match in <mark>' => function () use ($repo, $disk) {
        $repo->save($disk, 'mark-test.txt', ['title' => 'Highlight Me', 'uploaded_by' => 'u']);
        $results = $repo->search($disk, 'Highlight', 50, '');
        $row = null;
        foreach ($results as $r) {
            if ($r['file_key'] === 'mark-test.txt') {
                $row = $r;
            }
        }
        fxc_ok($row !== null);
        fxc_ok(str_contains($row['title_hl'], '<mark>'), 'title_hl should contain <mark>');
    },
        'search() respects the limit' => function () use ($repo, $disk) {
        for ($i = 0; $i < 5; $i++) {
            $repo->save($disk, "limit-test-{$i}.txt", ['title' => 'LimitCase', 'uploaded_by' => 'u']);
        }
        $results = $repo->search($disk, 'LimitCase', 3, '');
        fxc_eq(3, count($results));
    },
        'renameChildren() moves a whole subtree' => function () use ($repo, $disk) {
        $repo->save($disk, 'movefrom/a.txt', ['title' => 'A', 'uploaded_by' => 'u']);
        $repo->save($disk, 'movefrom/b.txt', ['title' => 'B', 'uploaded_by' => 'u']);
        $count = $repo->renameChildren($disk, 'movefrom', 'moveto');
        fxc_eq(2, $count);
        fxc_eq(null, $repo->get($disk, 'movefrom/a.txt'));
        fxc_ok($repo->get($disk, 'moveto/a.txt') !== null);
    },
        'renameChildren() collision: renamed/source entry wins over an existing destination row' => function () use ($repo, $disk) {
        $repo->save($disk, 'coll-src/f.txt', ['title' => 'FromSource', 'uploaded_by' => 'u']);
        $repo->save($disk, 'coll-dst/f.txt', ['title' => 'AlreadyThere', 'uploaded_by' => 'u']);
        $repo->renameChildren($disk, 'coll-src', 'coll-dst');
        $meta = $repo->get($disk, 'coll-dst/f.txt');
        fxc_eq('FromSource', $meta['title']);
    },
        'trackDir()/dirsCreated() round trip' => function () use ($repo, $disk) {
        $repo->trackDir($disk, 'projects/alpha');
        $dirs = $repo->dirsCreated($disk);
        fxc_ok(array_key_exists('projects/alpha', $dirs));
    },
        'trackParents() tracks every ancestor segment' => function () use ($repo, $disk) {
        $repo->trackParents($disk, 'projects/beta/gamma/file.txt');
        $dirs = $repo->dirsCreated($disk);
        fxc_ok(array_key_exists('projects', $dirs));
        fxc_ok(array_key_exists('projects/beta', $dirs));
        fxc_ok(array_key_exists('projects/beta/gamma', $dirs));
    },
        'searchFolders() finds a tracked directory by name' => function () use ($repo, $disk) {
        $repo->trackDir($disk, 'searchable-dir');
        $results = $repo->searchFolders($disk, 'searchable', 50, '');
        $keys = array_column($results, 'dir_key');
        fxc_ok(in_array('searchable-dir', $keys, true));
    },
        'renameDirPrefix() destination wins on collision' => function () use ($repo, $disk) {
        $repo->trackDir($disk, 'dir-coll-src');
        $repo->trackDir($disk, 'dir-coll-dst');
        $repo->renameDirPrefix($disk, 'dir-coll-src', 'dir-coll-dst');
        $dirs = $repo->dirsCreated($disk);
        fxc_ok(array_key_exists('dir-coll-dst', $dirs), 'destination entry survives');
        fxc_ok(!array_key_exists('dir-coll-src', $dirs), 'source entry is gone either way');
    },
        'deleteDirPrefix() removes a directory subtree' => function () use ($repo, $disk) {
        $repo->trackDir($disk, 'del-dir');
        $repo->trackDir($disk, 'del-dir/child');
        $count = $repo->deleteDirPrefix($disk, 'del-dir');
        fxc_ok($count >= 2);
        $dirs = $repo->dirsCreated($disk);
        fxc_ok(!array_key_exists('del-dir', $dirs));
    },
        'findByHash() respects pathPrefix and ownerUserId scoping' => function () use ($repo, $disk) {
        $repo->saveHash($disk, 'scope/owned-by-a.txt', 'hash-scope-1');
        $repo->save($disk, 'scope/owned-by-a.txt', ['uploaded_by' => 'user-a']);
    
        $found = $repo->findByHash($disk, 'hash-scope-1', 'scope', 'user-a');
        fxc_ok($found !== null);
    
        $notFound = $repo->findByHash($disk, 'hash-scope-1', 'other-scope', 'user-a');
        fxc_eq(null, $notFound);
    
        $wrongOwner = $repo->findByHash($disk, 'hash-scope-1', 'scope', 'user-b');
        fxc_eq(null, $wrongOwner);
    },
        'addTrash()/getTrash()/removeTrash() round trip a file entry' => function () use ($repo, $disk) {
        $repo->addTrash($disk, 'trash-id-1', [
            'original_key' => 'was/here.txt', 'disk' => $disk, 'basename' => 'here.txt',
            'size' => 42, 'deleted_at' => 111, 'deleted_by' => 'u',
            'variants' => ['thumb' => 'x'], 'meta' => ['title' => 'T'],
        ]);
        $entry = $repo->getTrash($disk, 'trash-id-1');
        fxc_ok($entry !== null);
        fxc_eq('was/here.txt', $entry['original_key']);
        fxc_eq(false, $entry['is_dir']);
        fxc_eq(['thumb' => 'x'], $entry['variants']);
        fxc_eq([], $entry['files']);
    
        $repo->removeTrash($disk, 'trash-id-1');
        fxc_eq(null, $repo->getTrash($disk, 'trash-id-1'));
    },
        'addTrash() round trips a directory entry with files/dirs arrays' => function () use ($repo, $disk) {
        $repo->addTrash($disk, 'trash-id-2', [
            'original_key' => 'was/a/dir', 'disk' => $disk, 'basename' => 'dir',
            'is_dir' => true, 'size' => 100, 'deleted_at' => 222, 'deleted_by' => 'u',
            'files' => ['a.txt', 'b.txt'], 'dirs' => ['sub'],
        ]);
        $entry = $repo->getTrash($disk, 'trash-id-2');
        fxc_eq(true, $entry['is_dir']);
        fxc_eq(['a.txt', 'b.txt'], $entry['files']);
        fxc_eq(['sub'], $entry['dirs']);
        fxc_eq([], $entry['variants'], 'variants defaults to [] on a directory entry');
    },
        'allTrash() returns every entry for a disk keyed by id' => function () use ($repo, $disk) {
        $repo->addTrash($disk, 'trash-id-3', ['original_key' => 'x', 'disk' => $disk]);
        $all = $repo->allTrash($disk);
        fxc_ok(array_key_exists('trash-id-3', $all));
    },
        'audit()/readAudit() round trip' => function () use ($repo, $disk) {
        $repo->audit($disk, 'upload', ['user_id' => 'u1', 'file_key' => 'f.txt', 'ip' => '1.2.3.4']);
        $entries = $repo->readAudit($disk);
        $found = false;
        foreach ($entries as $e) {
            if ($e['action'] === 'upload' && $e['file_key'] === 'f.txt') {
                $found = true;
            }
        }
        fxc_ok($found);
    },
        'readAudit(userId) filters to that user only' => function () use ($repo, $disk) {
        $repo->audit($disk, 'delete', ['user_id' => 'user-filter-a', 'file_key' => 'a.txt']);
        $repo->audit($disk, 'delete', ['user_id' => 'user-filter-b', 'file_key' => 'b.txt']);
        $entries = $repo->readAudit($disk, 'user-filter-a');
        foreach ($entries as $e) {
            fxc_eq('user-filter-a', $e['user_id']);
        }
    },
        'readAuditArchive() is always empty — no archive concept in DB mode' => function () use ($repo, $disk) {
        fxc_eq([], $repo->readAuditArchive($disk));
    },
        'purgeAuditBefore() removes old rows and archives_deleted is always 0' => function () use ($repo, $disk) {
        $repo->audit($disk, 'old-action', ['user_id' => 'u', 'file_key' => 'old.txt']);
        // Directly age the row so it falls before the purge cutoff.
        $conn = null;
        $result = $repo->purgeAuditBefore($disk, time() + 3600);
        fxc_eq(0, $result['archives_deleted']);
        fxc_ok($result['live_lines_removed'] >= 1);
    },
        'countChildren() counts a real file with no DB row, and ignores a DB row with no real file' => function () use ($repo, $disk, $diskManager, $storageRoot) {
        mkdir($storageRoot . '/count-test', 0775, true);
        file_put_contents($storageRoot . '/count-test/untracked.txt', 'hello');
    
        $repo->save($disk, 'count-test/phantom.txt', ['uploaded_by' => 'u']);
    
        $count = $repo->countChildren($disk, 'count-test');
        fxc_eq(1, $count, 'only the real file on disk should be counted');
    },
        'delete() removes a single row' => function () use ($repo, $disk) {
        $repo->save($disk, 'to-delete.txt', ['uploaded_by' => 'u']);
        $repo->delete($disk, 'to-delete.txt');
        fxc_eq(null, $repo->get($disk, 'to-delete.txt'));
    },
        'deleteChildren() removes a whole subtree' => function () use ($repo, $disk) {
        $repo->save($disk, 'del-tree/a.txt', ['uploaded_by' => 'u']);
        $repo->save($disk, 'del-tree/b.txt', ['uploaded_by' => 'u']);
        $count = $repo->deleteChildren($disk, 'del-tree');
        fxc_eq(2, $count);
        fxc_eq(null, $repo->get($disk, 'del-tree/a.txt'));
    },
        'addHold()/getHold() roundtrip' => function () use ($repo, $disk) {
        $repo->addHold($disk, 'h1', [
            'path' => 'docs/contract.pdf', 'is_dir' => false, 'reason' => 'litigation',
            'placed_by' => 'admin', 'placed_at' => 1000,
        ]);
        $hold = $repo->getHold($disk, 'h1');
        fxc_eq('docs/contract.pdf', $hold['path']);
        fxc_eq('litigation', $hold['reason']);
        fxc_eq(null, $hold['released_at']);
    },
        'countActiveHolds() counts only non-released holds' => function () use ($repo, $disk) {
        $repo->addHold($disk, 'h2', ['path' => 'a.txt', 'placed_at' => 1000]);
        $repo->addHold($disk, 'h3', ['path' => 'b.txt', 'placed_at' => 1000]);
        $repo->releaseHold($disk, 'h3', ['released_at' => 2000, 'released_by' => 'admin', 'release_reason' => 'done']);
        $active = $repo->countActiveHolds($disk);
        fxc_ok($active >= 2, "expected at least 2 active holds, got {$active}");
        $released = $repo->getHold($disk, 'h3');
        fxc_eq(2000, $released['released_at']);
    },
        'holdCovering() matches the exact path and an ancestor folder, not a released hold' => function () use ($repo, $disk) {
        $repo->addHold($disk, 'h4', ['path' => 'projects/alpha', 'is_dir' => true, 'placed_at' => 1000]);
        fxc_ok($repo->holdCovering($disk, 'projects/alpha') !== null, 'exact path should be covered');
        fxc_ok($repo->holdCovering($disk, 'projects/alpha/file.txt') !== null, 'descendant of held folder should be covered');
        fxc_eq(null, $repo->holdCovering($disk, 'projects/beta'), 'unrelated path should not be covered');
    },
        'holdCovering() is NOT bidirectional (a hold on a child does not cover its parent)' => function () use ($repo, $disk) {
        $repo->addHold($disk, 'h5', ['path' => 'projects/gamma/child.txt', 'placed_at' => 1000]);
        fxc_eq(null, $repo->holdCovering($disk, 'projects/gamma'));
    },
        'holdBlocking() IS bidirectional (a hold on a child blocks its parent folder)' => function () use ($repo, $disk) {
        $repo->addHold($disk, 'h6', ['path' => 'projects/delta/child.txt', 'placed_at' => 1000]);
        fxc_ok($repo->holdBlocking($disk, 'projects/delta') !== null, 'ancestor of a held descendant should be blocked');
    },
        'allHolds() returns every hold on the disk, keyed by id' => function () use ($repo, $disk) {
        $all = $repo->allHolds($disk);
        fxc_ok(isset($all['h1']), 'h1 should be present');
        fxc_ok(isset($all['h4']), 'h4 should be present');
    },
        'getBulk() returns the same shape: row fields for hits, null for misses, input order' => function () use ($repo, $disk) {
        $repo->indexFile($disk, 'gb/a.jpg', ['title' => 'A', 'mime' => 'image/jpeg', 'width' => 3, 'height' => 4, 'size' => 99, 'uploaded_by' => 'u1']);
        $bulk = $repo->getBulk($disk, ['gb/missing.jpg', 'gb/a.jpg']);
        fxc_eq(['gb/missing.jpg', 'gb/a.jpg'], array_keys($bulk), 'input order');
        fxc_eq(null, $bulk['gb/missing.jpg'], 'miss is null');
        fxc_eq(['title', 'alt_text', 'caption', 'tags', 'uploaded_by', 'mime', 'width', 'height', 'size', 'modified', 'created'], array_keys($bulk['gb/a.jpg']), 'row shape');
        fxc_eq('A', $bulk['gb/a.jpg']['title']);
        fxc_eq('u1', $bulk['gb/a.jpg']['uploaded_by']);
        fxc_eq(99, (int) $bulk['gb/a.jpg']['size']);
        fxc_eq([], $repo->getBulk($disk, []), 'empty input');
    },
        'getBulk() over 1200 keys (chunked) finds every hit, nulls the rest, scopes by disk' => function () use ($repo, $disk) {
        $keys = [];
        for ($i = 0; $i < 1200; $i++) {
            $keys[] = "gbm/f{$i}.txt";
            if ($i % 3 === 0) { $repo->indexFile($disk, "gbm/f{$i}.txt", ['title' => "T{$i}"]); }
        }
        $repo->indexFile('otherdisk', 'gbm/f1.txt', ['title' => 'wrong disk']);
        $bulk = $repo->getBulk($disk, $keys);
        fxc_eq(1200, count($bulk), 'one result per key');
        for ($i = 0; $i < 1200; $i++) {
            if ($i % 3 === 0) { fxc_eq("T{$i}", $bulk["gbm/f{$i}.txt"]['title'], "hit $i"); }
            else { fxc_eq(null, $bulk["gbm/f{$i}.txt"], "miss $i"); }
        }
    },
        'copyIndexEntry() carries the whole row (hash, mime, size, dims, dates, null text) to another key' => function () use ($repo, $disk) {
        $repo->indexFile($disk, 'ci/src.jpg', ['mime' => 'image/jpeg', 'width' => 10, 'height' => 20, 'size' => 555, 'modified' => 1700000000, 'created' => 1600000000, 'uploaded_by' => 'o', 'file_hash' => 'abc123']);
        $repo->save($disk, 'ci/dst.jpg', ['uploaded_by' => 'o']); // what the old copyMetadata() did: sidecar fields only
        $repo->copyIndexEntry($disk, 'ci/src.jpg', $disk, 'ci/dst.jpg');
        $b = $repo->getBulk($disk, ['ci/src.jpg', 'ci/dst.jpg']);
        fxc_eq($b['ci/src.jpg'], $b['ci/dst.jpg'], 'public row fields equal');
        fxc_eq(null, $b['ci/dst.jpg']['title'], 'null title stays null (not "")');
        fxc_eq('image/jpeg', $b['ci/dst.jpg']['mime']);
        $dups = $repo->findByHash($disk, 'abc123');
        fxc_ok($dups !== null, 'hash carried');
        $repo->copyIndexEntry($disk, 'ci/none.jpg', $disk, 'ci/other.jpg'); // no source row: no-op
        fxc_eq(null, $repo->getBulk($disk, ['ci/other.jpg'])['ci/other.jpg'], 'nothing created');
    },
        'copyIndexEntry() keeps the destination owner and stamps fresh dates for a copy; get() sees an owned row with a NULL title' => function () use ($repo, $disk) {
        $repo->indexFile($disk, 'n9/src.jpg', ['uploaded_by' => 'src', 'mime' => 'image/jpeg', 'size' => 5, 'created' => 100, 'modified' => 200]);
        $repo->save($disk, 'n9/dst.jpg', ['uploaded_by' => 'copier']);
        $repo->copyIndexEntry($disk, 'n9/src.jpg', $disk, 'n9/dst.jpg', false, true);
        $r = $repo->getBulk($disk, ['n9/dst.jpg'])['n9/dst.jpg'];
        fxc_eq('copier', $r['uploaded_by'], 'a copy belongs to the copier');
        fxc_ok((int) $r['created'] >= time() - 10 && (int) $r['modified'] >= time() - 10, 'fresh dates on copy');
        fxc_eq('image/jpeg', $r['mime']);
        $repo->copyIndexEntry($disk, 'n9/src.jpg', $disk, 'n9/moved.jpg');           // move/rename form
        $m = $repo->getBulk($disk, ['n9/moved.jpg'])['n9/moved.jpg'];
        fxc_eq(100, (int) $m['created'], 'move keeps created');
        fxc_eq('src', $m['uploaded_by'], 'no destination row: source owner');
        // N8: a row with an owner but a NULL title is NOT "no metadata" (core: null only when both are null).
        $g = $repo->get($disk, 'n9/src.jpg');
        fxc_ok($g !== null && $g['uploaded_by'] === 'src', 'owned row with NULL title is returned by get()');
    },
        'copyIndexEntry() on a MOVE carries the source owner; a leftover destination row never decides (a copy keeps the destination)' => function () use ($repo, $disk) {
        $repo->indexFile($disk, 'n10/src.jpg', ['uploaded_by' => 'alice', 'mime' => 'image/jpeg', 'size' => 5]);
        $repo->save($disk, 'n10/leftover.jpg', ['uploaded_by' => 'mallory']);       // stale row from an out-of-band delete
        $repo->copyIndexEntry($disk, 'n10/src.jpg', $disk, 'n10/leftover.jpg', true);
        fxc_eq('alice', $repo->getBulk($disk, ['n10/leftover.jpg'])['n10/leftover.jpg']['uploaded_by'], 'a move keeps the source owner');
        $repo->save($disk, 'n10/copy.jpg', ['uploaded_by' => 'bob']);
        $repo->copyIndexEntry($disk, 'n10/src.jpg', $disk, 'n10/copy.jpg', false, true);
        fxc_eq('bob', $repo->getBulk($disk, ['n10/copy.jpg'])['n10/copy.jpg']['uploaded_by'], 'a copy keeps what save() decided');
    },
        'root hold (path "", "/" or ".") covers every nested path in the DB backend' => function () use ($repo, $disk) {
        foreach (['rootA' => '', 'rootB' => '/', 'rootC' => '.'] as $hid => $p) {
            $repo->addHold($disk, $hid, ['path' => $p, 'placed_at' => 1]);
            fxc_ok($repo->holdBlocking($disk, 'free/x.txt') !== null, "holdBlocking under '{$p}'");
            fxc_ok($repo->holdCovering($disk, 'free/x.txt') !== null, "holdCovering under '{$p}'");
            fxc_ok($repo->holdsCoveringMany($disk, ['free/x.txt'])['free/x.txt'] !== null, "holdsCoveringMany under '{$p}'");
            $repo->releaseHold($disk, $hid, ['released_at' => 2, 'released_by' => 'a', 'release_reason' => 'x']);
        }
    },
        'DB backend: the disk root is blocked by ANY active hold (bidirectional) but only "covered" by a root hold' => function () use ($repo, $disk) {
        $repo->addHold($disk, 'sub1', ['path' => 'contracts', 'placed_at' => 1]);
        foreach (['', '/', '.', '..', './', '\\'] as $root) {
            fxc_ok($repo->holdBlocking($disk, $root) !== null, "holdBlocking('{$root}') sees the nested hold");
            fxc_ok($repo->holdCovering($disk, $root) === null, "holdCovering('{$root}') is not covered by a nested hold");
        }
        $repo->releaseHold($disk, 'sub1', ['released_at' => 2, 'released_by' => 'a', 'release_reason' => 'x']);
        // Hand-edited / migrated odd spellings still mean the root.
        foreach (['././', '/..', '\\', '..'] as $i => $p) {
            $repo->addHold($disk, "odd{$i}", ['path' => $p, 'placed_at' => 1]);
            fxc_ok($repo->holdBlocking($disk, 'free/x.txt') !== null, "hold stored as '{$p}' covers nested paths");
            $repo->releaseHold($disk, "odd{$i}", ['released_at' => 2, 'released_by' => 'a', 'release_reason' => 'x']);
        }
    },

        // ── Added with the contract (docs/design/ONE-SQL-HANDLER-DESIGN.md): what the three
        //    hand-kept handlers disagreed on, or what no host tested. ──────────────────────
        'contract: numeric columns come back as ints from getBulk() and search()' => function () use ($repo) {
            $d = 'c-ints';
            $repo->save($d, 'n/img.png', ['title' => 'typed', 'size' => 1234, 'width' => 640, 'height' => 480, 'modified' => 1700000000, 'created' => 1600000000]);
            $e = $repo->getBulk($d, ['n/img.png'])['n/img.png'];
            foreach (['size' => 1234, 'width' => 640, 'height' => 480, 'modified' => 1700000000, 'created' => 1600000000] as $k => $v) {
                fxc_eq($v, $e[$k], "getBulk {$k}");
            }
            $r = $repo->search($d, 'typed')[0];
            fxc_eq([1234, 640, 480], [$r['size'], $r['width'], $r['height']], 'search size/width/height');
            $repo->save($d, 'n/bare.txt', ['uploaded_by' => 'u']);
            $e = $repo->getBulk($d, ['n/bare.txt'])['n/bare.txt'];
            fxc_eq([null, null, null], [$e['size'], $e['width'], $e['height']], 'unknown numbers stay null');
        },
        'contract: LIKE metacharacters in a path are literal (%, _, backslash)' => function () use ($repo) {
            $d = 'c-like';
            foreach (['100%/a.txt', '100x/b.txt', 'a_b/c.txt', 'aXb/d.txt', 'back\\slash/e.txt', 'backXslash/f.txt'] as $k) {
                $repo->save($d, $k, ['title' => 'meta']);
            }
            fxc_eq(['100%/a.txt'], array_column($repo->search($d, 'meta', 50, '100%'), 'file_key'), 'search under 100%');
            fxc_eq(['a_b/c.txt'], array_column($repo->search($d, 'meta', 50, 'a_b'), 'file_key'), 'search under a_b');
            fxc_eq(['back\\slash/e.txt'], array_column($repo->search($d, 'meta', 50, 'back\\slash'), 'file_key'), 'search under back\\slash');
            fxc_eq(1, $repo->renameChildren($d, '100%', 'pct'), 'renameChildren 100% moves one row');
            fxc_ok($repo->get($d, 'pct/a.txt') !== null && $repo->get($d, '100x/b.txt') !== null, '100x untouched');
            fxc_eq(1, $repo->deleteChildren($d, 'a_b'), 'deleteChildren a_b deletes one row');
            fxc_ok($repo->get($d, 'aXb/d.txt') !== null, 'aXb untouched');
            fxc_ok(count($repo->search($d, '100%')) === 0 && count($repo->search($d, 'a_b')) === 0, 'the query is literal too');
            fxc_eq(['back\\slash/e.txt'], array_column($repo->search($d, 'slash/e', 50), 'file_key'), 'a backslash in the query matches only itself');
            $repo->trackDir($d, '50%/x');
            $repo->trackDir($d, '50a/x');
            fxc_eq(['50%/x'], array_column($repo->searchFolders($d, 'x', 50, '50%'), 'dir_key'), 'searchFolders under 50%');
            fxc_eq(1, $repo->renameDirPrefix($d, '50%', 'fifty'), 'renameDirPrefix 50%');
            fxc_ok(array_key_exists('fifty/x', $repo->dirsCreated($d)), 'renamed');
            fxc_ok(array_key_exists('50a/x', $repo->dirsCreated($d)), '50a untouched');
        },
        'contract: prefix matches are byte-exact (case and underscore)' => function () use ($repo) {
            $d = 'c-case';
            $repo->save($d, 'docs/report.txt', ['title' => 'Bob report', 'uploaded_by' => 'bob']);
            $repo->save($d, 'DOCS/a.txt', ['title' => 'Alice report', 'uploaded_by' => 'alice']);
            $repo->save($d, 'acme/x.txt', ['title' => 'tenant one report']);
            $repo->save($d, 'ACME/y.txt', ['title' => 'tenant two report']);
            $repo->deleteChildren($d, 'DOCS');
            fxc_ok($repo->get($d, 'docs/report.txt') !== null, 'deleting DOCS/ must not wipe docs/ rows');
            fxc_eq(null, $repo->get($d, 'DOCS/a.txt'), 'DOCS/ rows are deleted');
            fxc_eq(['acme/x.txt'], array_column($repo->search($d, 'report', 50, 'acme'), 'file_key'), 'search scoped to acme');
            $repo->trackDir($d, 'shared/inner');
            $repo->trackDir($d, 'SHARED/inner');
            $repo->deleteDirPrefix($d, 'SHARED');
            $dirs = array_keys($repo->dirsCreated($d));
            fxc_ok(in_array('shared/inner', $dirs, true) && !in_array('SHARED/inner', $dirs, true), 'deleteDirPrefix is exact: ' . json_encode($dirs));
            fxc_eq(['shared/inner'], array_column($repo->searchFolders($d, 'inner', 50, 'shared'), 'dir_key'), 'searchFolders is exact');
            fxc_eq(1, $repo->renameChildren($d, 'docs', 'papers'), 'renameChildren docs leaves no DOCS row behind');
        },
        'contract: FLUXFILES_HIDDEN_NAMES entries never come back from search() or searchFolders()' => function () use ($repo) {
            $d = 'c-hidden';
            $prev = $_ENV['FLUXFILES_HIDDEN_NAMES'] ?? null;
            $_ENV['FLUXFILES_HIDDEN_NAMES'] = '_thumbs, Thumbs.db';
            try {
                $repo->save($d, 'pics/_thumbs/a.jpg', ['title' => 'hidme']);
                $repo->save($d, 'pics/Thumbs.db', ['title' => 'hidme']);
                $repo->save($d, 'pics/real.jpg', ['title' => 'hidme']);
                $repo->trackDir($d, 'pics/_thumbs');
                $repo->trackDir($d, 'pics/_thumbsup');
                fxc_eq(['pics/real.jpg'], array_column($repo->search($d, 'hidme'), 'file_key'), 'search');
                fxc_eq(['pics/real.jpg'], array_column($repo->search($d, 'hidme', 50, '', true), 'file_key'), 'search with includeHidden still hides them');
                fxc_eq(['pics/_thumbsup'], array_column($repo->searchFolders($d, 'thumbs'), 'dir_key'), 'searchFolders');
                // The tenant's own prefix is never judged.
                $repo->save($d, '_thumbs/own.jpg', ['title' => 'mine']);
                fxc_eq(['_thumbs/own.jpg'], array_column($repo->search($d, 'mine', 50, '_thumbs'), 'file_key'), 'a prefix that is itself a hidden name');
            } finally {
                if ($prev === null) {
                    unset($_ENV['FLUXFILES_HIDDEN_NAMES']);
                } else {
                    $_ENV['FLUXFILES_HIDDEN_NAMES'] = $prev;
                }
            }
        },
        'contract: insertDirectoriesPreservingTimestamp() keeps timestamps, NULL included, and ignores existing rows' => function () use ($repo) {
            $d = 'c-dirs';
            $repo->trackDir($d, 'old');
            $before = $repo->dirsCreated($d)['old'];
            $n = $repo->insertDirectoriesPreservingTimestamp($d, ['old' => 5, 'a' => 1600000000, 'a/b' => null, '/c/' => 7, '' => 1, '_fluxfiles/x' => 1]);
            fxc_eq(3, $n, 'a, a/b and c are new; old exists; empty and reserved are skipped');
            $dirs = $repo->dirsCreated($d);
            fxc_eq($before, $dirs['old'], 'an existing row keeps its time');
            fxc_eq(1600000000, $dirs['a'], 'a');
            fxc_ok(array_key_exists('a/b', $dirs) && $dirs['a/b'] === null, 'a NULL time stays NULL: ' . json_encode($dirs['a/b'] ?? 'missing'));
            fxc_eq(7, $dirs['c'] ?? null, 'trimmed key');
            fxc_eq(4, count($dirs), 'nothing else stored');
        },
        'contract: insertAuditEntries() / existingAuditContentHashes(): dedupe on content_hash, NULL hashes never collide, 600 hashes at once' => function () use ($repo) {
            $d = 'c-audit-import';
            $row = fn (string $action, ?string $h, int $ts) => ['action' => $action, 'user_id' => 'u', 'file_key' => 'k', 'ip' => null,
                'user_agent' => null, 'detail' => ['n' => 1, 'path' => 'a/b'], 'created_at' => $ts, 'content_hash' => $h];
            fxc_eq(2, $repo->insertAuditEntries($d, [$row('a', str_repeat('1', 64), 10), $row('b', str_repeat('2', 64), 11)]), 'two new');
            fxc_eq(0, $repo->insertAuditEntries($d, [$row('a', str_repeat('1', 64), 10)]), 'a known content_hash is skipped');
            fxc_eq(2, $repo->insertAuditEntries($d, [$row('c', null, 12), $row('d', null, 13)]), 'two NULL content hashes are two rows');
            $entries = $repo->readAudit($d);
            fxc_eq(['a', 'b', 'c', 'd'], array_column($entries, 'action'), 'oldest first');
            fxc_eq('{"n":1,"path":"a/b"}', $entries[0]['detail'], 'array detail stored as JSON, slashes unescaped');
            $many = [];
            for ($i = 0; $i < 600; $i++) {
                $many[] = $row('m', hash('sha256', "m{$i}"), 100 + $i);
            }
            fxc_eq(600, $repo->insertAuditEntries($d, $many), '600 rows');
            $ask = array_merge(array_column($many, 'content_hash'), [str_repeat('1', 64), str_repeat('1', 64), str_repeat('9', 64)]);
            $found = $repo->existingAuditContentHashes($d, $ask);
            sort($found);
            $want = array_merge(array_column($many, 'content_hash'), [str_repeat('1', 64)]);
            sort($want);
            fxc_eq($want, $found, 'every known hash once, the unknown one absent');
            fxc_eq([], $repo->existingAuditContentHashes('c-other', [str_repeat('1', 64)]), 'scoped by disk');
            fxc_eq([], $repo->existingAuditContentHashes($d, []), 'empty in, empty out');
        },
        'contract: readAuditWindow() filters by user, time and newest N, oldest first' => function () use ($repo) {
            $d = 'c-window';
            $repo->insertAuditEntries($d, [
                ['action' => 'a1', 'user_id' => 'alice', 'created_at' => 100, 'content_hash' => str_repeat('a', 64)],
                ['action' => 'b1', 'user_id' => 'bob', 'created_at' => 200, 'content_hash' => str_repeat('b', 64)],
                ['action' => 'a2', 'user_id' => 'alice', 'created_at' => 300, 'content_hash' => str_repeat('c', 64)],
                ['action' => 'a3', 'user_id' => 'alice', 'created_at' => 400, 'content_hash' => str_repeat('d', 64)],
            ]);
            fxc_eq(['a2', 'a3'], array_column($repo->readAuditWindow($d, 250, null, 'alice'), 'action'), 'since + user');
            fxc_eq(['a2', 'a3'], array_column($repo->readAuditWindow($d, null, 2), 'action'), 'newest 2, oldest first');
            fxc_eq(['a3'], array_column($repo->readAuditWindow($d, null, 1, 'alice'), 'action'), 'newest 1 for alice');
            fxc_eq(400, $repo->readAuditWindow($d, null, 1)[0]['created_at'], 'created_at is an int');
        },
        'contract: with a secret, audit() chains every entry and each one verifies' => function () use ($repo) {
            $d = 'c-chain';
            \FluxFiles\AuditChain::configure(str_repeat('s', 40));
            try {
                foreach (['upload', 'rename', 'delete'] as $i => $a) {
                    $repo->audit($d, $a, ['user_id' => 'u' . $i, 'file_key' => "f{$i}.txt", 'ip' => '10.0.0.1', 'detail' => "d{$i}"]);
                }
                $rows = $repo->readAudit($d);
                fxc_eq(['upload', 'rename', 'delete'], array_column($rows, 'action'), 'three entries');
                $key = \FluxFiles\AuditChain::key();
                $prev = '';
                foreach ($rows as $i => $r) {
                    fxc_eq($prev, (string) $r['prev_hash'], "entry {$i} links to its predecessor");
                    fxc_ok(\FluxFiles\AuditChain::isAuthentic($r, $key), "entry {$i} verifies");
                    $prev = (string) $r['entry_hash'];
                }
            } finally {
                \FluxFiles\AuditChain::configure('');
            }
            $repo->audit($d, 'unchained', ['user_id' => 'u']);
            $last = $repo->readAuditWindow($d, null, 1)[0];
            fxc_ok($last['action'] === 'unchained' && $last['entry_hash'] === null && $last['prev_hash'] === null, 'without a secret: stored unchained');
        },
        'contract: holds round-trip placed_by_scope, NULLs and released state' => function () use ($repo) {
            $d = 'c-holds';
            $repo->addHold($d, 'h1', ['path' => 'a/b.txt', 'placed_by' => 'admin', 'placed_by_scope' => 'tenant1', 'placed_at' => 10, 'reason' => 'case 1']);
            $repo->addHold($d, 'h2', ['path' => 'dir', 'is_dir' => true, 'placed_at' => 11]);
            $h1 = $repo->getHold($d, 'h1');
            fxc_eq(['a/b.txt', false, 'case 1', 'admin', 'tenant1', 10, null], [$h1['path'], $h1['is_dir'], $h1['reason'], $h1['placed_by'], $h1['placed_by_scope'] ?? 'missing', $h1['placed_at'], $h1['released_at']], 'h1');
            $h2 = $repo->getHold($d, 'h2');
            fxc_eq([true, null, null], [$h2['is_dir'], $h2['reason'], $h2['placed_by']], 'h2 NULLs stay NULL');
            fxc_eq(2, $repo->countActiveHolds($d), 'two active');
            $repo->releaseHold($d, 'h2', ['released_at' => 20, 'released_by' => 'admin', 'release_reason' => 'done']);
            fxc_eq(1, $repo->countActiveHolds($d), 'one active after a release');
            fxc_eq(20, $repo->getHold($d, 'h2')['released_at'], 'released_at is an int');
        },
        'contract: trash entries round-trip JSON fields and types' => function () use ($repo) {
            $d = 'c-trash';
            $repo->addTrash($d, 't1', ['original_key' => 'x/ü é.txt', 'basename' => 'ü é.txt', 'size' => 9, 'deleted_at' => 50, 'deleted_by' => 'u',
                'variants' => ['thumb' => 'x/_v/t.webp'], 'meta' => ['title' => 'Ünïcode / slash']]);
            $t = $repo->getTrash($d, 't1');
            fxc_eq(['x/ü é.txt', 9, 50, false, ['thumb' => 'x/_v/t.webp'], ['title' => 'Ünïcode / slash']],
                [$t['original_key'], $t['size'], $t['deleted_at'], $t['is_dir'], $t['variants'], $t['meta']], 'fields');
            $repo->addTrash($d, 't1', ['original_key' => 'x/renamed.txt', 'size' => 1, 'deleted_at' => 60]);
            fxc_eq(['x/renamed.txt', 1], [$repo->getTrash($d, 't1')['original_key'], $repo->getTrash($d, 't1')['size']], 'addTrash on an existing id replaces it');
            $repo->removeTrash($d, 't1');
            fxc_eq(null, $repo->getTrash($d, 't1'), 'removed');
            fxc_eq([], $repo->allTrash($d), 'empty');
        },
    ];
}
