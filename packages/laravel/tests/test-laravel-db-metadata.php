<?php

/**
 * Behavioral test suite for FluxFiles\Laravel\LaravelDbMetadataHandler over an
 * in-memory SQLite connection via Laravel's standalone Capsule manager (no full
 * Laravel app boot). Mirrors packages/core/tests/unit/test-db-metadata-sqlite.php
 * — same scenarios, since both backends must stay behaviorally interchangeable.
 *
 * Usage:
 *   php packages/laravel/tests/test-laravel-db-metadata.php
 */

declare(strict_types=1);

$green = "\033[32m"; $red = "\033[31m"; $yellow = "\033[33m"; $cyan = "\033[36m"; $reset = "\033[0m";
$passed = 0; $failed = 0;

function test(string $name, callable $fn): void
{
    global $passed, $failed, $green, $red, $reset;
    try { $fn(); echo "  {$green}PASS{$reset} {$name}\n"; $passed++; }
    catch (\Throwable $e) { echo "  {$red}FAIL{$reset} {$name}: {$e->getMessage()}\n"; $failed++; }
}
function assertTrue($c, string $m = 'expected true'): void { if (!$c) throw new \RuntimeException($m); }
function assertEqual($e, $a, string $m = ''): void { if ($e !== $a) throw new \RuntimeException($m ?: "Expected " . json_encode($e) . " got " . json_encode($a)); }

// ── Laravel-less bootstrap: vendor/autoload.php here already pulls in
// illuminate/database + fluxfiles/fluxfiles (see packages/laravel/composer.json).
require_once __DIR__ . '/../vendor/autoload.php';
// Run against the monorepo core (the source of truth for the shared classes —
// Db\MetadataRowLogic, RateLimiterFactory, AuditChain, ...): its autoloader is
// registered last, so it wins over the composer-installed copy in vendor/.
$coreAutoload = getenv('FLUXFILES_CORE_AUTOLOAD') ?: __DIR__ . '/../../core/vendor/autoload.php';
if (is_file($coreAutoload)) {
    require_once $coreAutoload;
}
require_once __DIR__ . '/../../core/tests/support/chain-verify.php';
require_once __DIR__ . '/../src/LaravelPdoConnection.php';
require_once __DIR__ . '/../src/LaravelDbMetadataHandler.php';

use FluxFiles\DiskManager;
use FluxFiles\Laravel\LaravelDbMetadataHandler;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Facade;

if (!function_exists('config')) {
    function config($key, $default = null) { return $key === 'fluxfiles.db_connection' ? ($GLOBALS['FX_DB_CONN'] ?? null) : $default; }
}

$capsule = new Capsule();
$capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
$capsule->setAsGlobal();
$capsule->bootEloquent();
// LaravelDbMetadataHandler uses the DB:: facade, which resolves through a
// facade "application" container (not Capsule's own static instance) — bind
// 'db' there so DB::connection() finds Capsule's DatabaseManager.
$capsule->getContainer()->instance('db', $capsule->getDatabaseManager());
Facade::setFacadeApplication($capsule->getContainer());

$schema = $capsule->schema();

$schema->create('fluxfiles_file_metadata', function (Blueprint $table) {
    $table->id();
    $table->string('disk', 64);
    $table->string('owner', 191)->nullable();
    $table->text('path');
    $table->char('path_hash', 64);
    $table->text('title')->nullable();
    $table->text('alt_text')->nullable();
    $table->text('caption')->nullable();
    $table->text('tags')->nullable();
    $table->string('mime', 191)->nullable();
    $table->bigInteger('size')->nullable();
    $table->integer('width')->nullable();
    $table->integer('height')->nullable();
    $table->string('file_hash', 64)->nullable();
    $table->smallInteger('watermarked')->nullable();
    $table->string('object_uuid', 64)->nullable();
    $table->bigInteger('created_at')->nullable();
    $table->bigInteger('modified_at')->nullable();
    $table->json('extra')->nullable();
    $table->unique(['disk', 'path_hash']);
    $table->index(['disk', 'owner']);
    $table->index(['disk', 'file_hash']);
    $table->index(['disk', 'path']);
});

$schema->create('fluxfiles_directories', function (Blueprint $table) {
    $table->id();
    $table->string('disk', 64);
    $table->text('path');
    $table->char('path_hash', 64);
    $table->bigInteger('created_at')->nullable();
    $table->unique(['disk', 'path_hash']);
    $table->index(['disk', 'path']);
});

$schema->create('fluxfiles_trash', function (Blueprint $table) {
    $table->string('disk', 64);
    $table->string('id', 64);
    $table->string('owner', 191)->nullable();
    $table->text('original_key');
    $table->string('basename', 512)->nullable();
    $table->smallInteger('is_dir')->default(0);
    $table->bigInteger('size')->nullable();
    $table->bigInteger('deleted_at')->nullable();
    $table->json('variants')->nullable();
    $table->json('meta')->nullable();
    $table->json('files')->nullable();
    $table->json('dirs')->nullable();
    $table->primary(['disk', 'id']);
    $table->index(['disk', 'owner']);
    $table->index(['disk', 'deleted_at']);
});

$schema->create('fluxfiles_audit_log', function (Blueprint $table) {
    $table->id();
    $table->string('disk', 64);
    $table->string('owner', 191)->nullable();
    $table->string('action', 191);
    $table->text('file_key')->nullable();
    $table->string('ip', 64)->nullable();
    $table->text('user_agent')->nullable();
    $table->text('detail')->nullable();
    $table->bigInteger('created_at');
    // 2026_10_14_000000_add_fluxfiles_audit_chain
    $table->string('prev_hash', 64)->nullable();
    $table->string('entry_hash', 64)->nullable();
    $table->index(['disk', 'owner', 'created_at']);
    $table->index(['disk', 'created_at']);
    $table->index(['disk', 'action', 'created_at']);
});

$schema->create('fluxfiles_audit_chain_head', function (Blueprint $table) {
    $table->string('disk', 64)->primary();
    $table->string('head_hash', 64);
});

$schema->create('fluxfiles_legal_holds', function (Blueprint $table) {
    $table->string('disk', 64);
    $table->string('id', 64);
    $table->text('path');
    $table->smallInteger('is_dir')->default(0);
    $table->text('reason')->nullable();
    $table->string('placed_by', 191)->nullable();
    $table->bigInteger('placed_at')->nullable();
    $table->bigInteger('released_at')->nullable();
    $table->string('released_by', 191)->nullable();
    $table->text('release_reason')->nullable();
    $table->primary(['disk', 'id']);
    $table->index(['disk', 'released_at']);
});

$storageRoot = '/tmp/ff_test_laravel_db_metadata_storage_' . getmypid();
if (is_dir($storageRoot)) {
    exec('rm -rf ' . escapeshellarg($storageRoot));
}
mkdir($storageRoot, 0775, true);

$diskManager = new DiskManager([
    'local' => ['driver' => 'local', 'root' => $storageRoot, 'url' => '/storage'],
]);

$repo = new LaravelDbMetadataHandler($diskManager, null);
$disk = 'local';

echo "\n{$cyan}╔══════════════════════════════════════════════════╗{$reset}\n";
echo "{$cyan}║   LaravelDbMetadataHandler (Capsule/SQLite) Suite  ║{$reset}\n";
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

test('created_at is sticky on the first write and not overwritten by a later save()', function () use ($repo, $disk) {
    $repo->save($disk, 'sticky.jpg', ['uploaded_by' => 'u', 'created' => 500]);
    $repo->save($disk, 'sticky.jpg', ['uploaded_by' => 'u', 'created' => 999]);
    $bulk = $repo->getBulk($disk, ['sticky.jpg']);
    assertEqual(500, $bulk['sticky.jpg']['created']);
});

test('getBulk() batches keys: misses are null, hits keep shape, >500 keys chunk correctly', function () use ($repo, $disk) {
    $keys = [];
    for ($i = 0; $i < 620; $i++) {
        $keys[] = "bulk/f{$i}.jpg";
    }
    $repo->save($disk, 'bulk/f0.jpg', ['uploaded_by' => 'b', 'size' => 10]);
    $repo->save($disk, 'bulk/f619.jpg', ['uploaded_by' => 'b', 'size' => 20]);
    $bulk = $repo->getBulk($disk, $keys);
    assertEqual(620, count($bulk));
    assertEqual(10, $bulk['bulk/f0.jpg']['size']);
    assertEqual(20, $bulk['bulk/f619.jpg']['size']);
    assertEqual(null, $bulk['bulk/f300.jpg']);
    assertEqual(['title','alt_text','caption','tags','uploaded_by','mime','width','height','size','modified','created'], array_keys($bulk['bulk/f0.jpg']));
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
echo "\n{$yellow}► copyIndexEntry(){$reset}\n";
// ═══════════════════════════════════════════════════════════════

test('copyIndexEntry() carries every index field (same disk and cross-disk), keeps null-vs-"" and no-ops without a source', function () use ($repo, $disk) {
    $repo->indexFile($disk, 'cp-src.jpg', [
        'uploaded_by' => 'owner-1', 'mime' => 'image/jpeg', 'size' => 1234, 'width' => 640, 'height' => 480,
        'created' => 111, 'modified' => 222, 'file_hash' => 'cafef00d',
    ], true);
    $repo->copyIndexEntry($disk, 'cp-src.jpg', $disk, 'cp-dst.jpg');
    $repo->copyIndexEntry($disk, 'cp-src.jpg', 'other', 'cp-x.jpg');
    foreach ([[$disk, 'cp-dst.jpg'], ['other', 'cp-x.jpg']] as [$d, $k]) {
        $r = $repo->getBulk($d, [$k])[$k];
        assertTrue($r !== null, "$d/$k row should exist");
        assertEqual('owner-1', $r['uploaded_by']);
        assertEqual('image/jpeg', $r['mime']);
        assertEqual(1234, (int) $r['size']);
        assertEqual(640, (int) $r['width']);
        assertEqual(480, (int) $r['height']);
        assertEqual(111, (int) $r['created']);
        assertEqual(222, (int) $r['modified']);
        // indexFile() left the text columns NULL; the copy must not turn them into "".
        assertEqual(null, $r['title']);
        assertEqual(null, $r['tags']);
        $found = $repo->findByHash($d, 'cafef00d');
        assertTrue($found !== null, 'file_hash should be carried');
    }
    // "" stays "" (a saved-but-empty sidecar), distinct from NULL.
    $repo->save($disk, 'cp-text.jpg', ['uploaded_by' => 'u', 'title' => '', 'tags' => 'a,b', 'created' => 1, 'modified' => 2]);
    $repo->copyIndexEntry($disk, 'cp-text.jpg', $disk, 'cp-text2.jpg');
    $r = $repo->getBulk($disk, ['cp-text2.jpg'])['cp-text2.jpg'];
    assertEqual('', $r['title']);
    assertEqual('a,b', $r['tags']);
    // Missing source: nothing is created.
    $repo->copyIndexEntry($disk, 'cp-missing.jpg', $disk, 'cp-never.jpg');
    assertEqual(null, $repo->getBulk($disk, ['cp-never.jpg'])['cp-never.jpg']);
});

test('copyIndexEntry() keeps the destination owner and stamps fresh dates for a copy; get() sees an owned row with a NULL title', function () use ($repo, $disk) {
    $repo->indexFile($disk, 'n9/src.jpg', ['uploaded_by' => 'src', 'mime' => 'image/jpeg', 'size' => 5, 'created' => 100, 'modified' => 200], true);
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
    $repo->indexFile($disk, 'n10/src.jpg', ['uploaded_by' => 'alice', 'mime' => 'image/jpeg', 'size' => 5], true);
    $repo->save($disk, 'n10/leftover.jpg', ['uploaded_by' => 'mallory']);       // stale row from an out-of-band delete
    $repo->copyIndexEntry($disk, 'n10/src.jpg', $disk, 'n10/leftover.jpg', true);
    assertEqual('alice', $repo->getBulk($disk, ['n10/leftover.jpg'])['n10/leftover.jpg']['uploaded_by'], 'a move keeps the source owner');
    $repo->save($disk, 'n10/copy.jpg', ['uploaded_by' => 'bob']);
    $repo->copyIndexEntry($disk, 'n10/src.jpg', $disk, 'n10/copy.jpg', false, true);
    assertEqual('bob', $repo->getBulk($disk, ['n10/copy.jpg'])['n10/copy.jpg']['uploaded_by'], 'a copy keeps what save() decided');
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
echo "\n{$yellow}► LIKE metacharacters are escaped (ESCAPE clause — SQLite has no default){$reset}\n";
// ═══════════════════════════════════════════════════════════════
// Regression (A-N1): the pattern was backslash-escaped but the SQL had no
// ESCAPE clause, which only works where backslash is LIKE's DEFAULT escape
// (MySQL/Postgres). On SQLite a tenant prefix like `user_1` matched none of its
// own children, and a literal `_`/`%` in a search term matched nothing.

test('search() within a prefix containing "_" finds the tenant\'s files', function () use ($repo, $disk) {
    $repo->save($disk, 'user_1/doc.txt', ['title' => 'UnderscoreTenant', 'uploaded_by' => 'u']);
    $repo->save($disk, 'userX1/doc.txt', ['title' => 'UnderscoreTenant', 'uploaded_by' => 'u']);
    $keys = array_column($repo->search($disk, 'UnderscoreTenant', 50, 'user_1'), 'file_key');
    assertEqual(['user_1/doc.txt'], $keys, '"_" in the prefix is literal, not a one-char wildcard');
});

test('search() treats "_" and "%" in the query literally', function () use ($repo, $disk) {
    $repo->save($disk, 'wild/a_b.txt', ['title' => 'wc', 'uploaded_by' => 'u']);
    $repo->save($disk, 'wild/axb.txt', ['title' => 'wc', 'uploaded_by' => 'u']);
    $repo->save($disk, 'wild/100%.txt', ['title' => 'wc', 'uploaded_by' => 'u']);
    $repo->save($disk, 'wild/1000.txt', ['title' => 'wc', 'uploaded_by' => 'u']);
    $repo->save($disk, 'wild/bang!.txt', ['title' => 'wc', 'uploaded_by' => 'u']);
    assertEqual(['wild/a_b.txt'], array_column($repo->search($disk, 'a_b', 50, 'wild'), 'file_key'), 'literal _');
    assertEqual(['wild/100%.txt'], array_column($repo->search($disk, '100%', 50, 'wild'), 'file_key'), 'literal %');
    assertEqual(['wild/bang!.txt'], array_column($repo->search($disk, 'bang!', 50, 'wild'), 'file_key'), 'the escape char itself is literal too');
});

test('deleteChildren()/renameChildren() reach the subtree of a prefix containing "_"', function () use ($repo, $disk) {
    $repo->save($disk, 'ren_src/a.txt', ['title' => 'A', 'uploaded_by' => 'u']);
    $repo->save($disk, 'ren_src/sub/b.txt', ['title' => 'B', 'uploaded_by' => 'u']);
    assertEqual(2, $repo->renameChildren($disk, 'ren_src', 'ren_dst'), 'both children renamed');
    assertTrue($repo->get($disk, 'ren_dst/sub/b.txt') !== null, 'nested child moved');

    $repo->save($disk, 'del_me/a.txt', ['title' => 'A', 'uploaded_by' => 'u']);
    $repo->save($disk, 'delXme/keep.txt', ['title' => 'K', 'uploaded_by' => 'u']);
    $repo->deleteChildren($disk, 'del_me');
    assertEqual(null, $repo->get($disk, 'del_me/a.txt'), 'child of the "_" prefix deleted');
    assertTrue($repo->get($disk, 'delXme/keep.txt') !== null, 'a sibling the "_" would have wildcard-matched survives');
});

test('directory index: searchFolders()/renameDirPrefix()/deleteDirPrefix() under a "_" prefix', function () use ($repo, $disk) {
    $repo->trackDir($disk, 'team_a/photos');
    $repo->trackDir($disk, 'teamXa/photos');
    assertEqual(['team_a/photos'], array_column($repo->searchFolders($disk, 'photos', 50, 'team_a'), 'dir_key'), 'searchFolders scoped literally');

    $repo->renameDirPrefix($disk, 'team_a', 'team_b');
    $dirs = $repo->dirsCreated($disk);
    assertTrue(array_key_exists('team_b/photos', $dirs), 'child dir re-keyed');
    assertTrue(array_key_exists('teamXa/photos', $dirs), 'wildcard-lookalike sibling untouched');

    $repo->deleteDirPrefix($disk, 'team_b');
    assertTrue(!array_key_exists('team_b/photos', $repo->dirsCreated($disk)), 'child dir deleted');
});

test('audit 2026-12-06: prefix matches are byte-exact (SQLite LIKE ignores case)', function () use ($repo) {
    $d = 'casecheck';
    $repo->save($d, 'docs/report.txt', ['title' => 'Bob report', 'uploaded_by' => 'bob']);
    $repo->save($d, 'DOCS/a.txt', ['title' => 'Alice report', 'uploaded_by' => 'alice']);
    $repo->save($d, 'acme/x.txt', ['title' => 'tenant one report']);
    $repo->save($d, 'ACME/y.txt', ['title' => 'tenant two report']);
    $repo->deleteChildren($d, 'DOCS');
    assertTrue($repo->get($d, 'docs/report.txt') !== null, 'deleting DOCS/ must not wipe docs/ rows (owner_only bypass)');
    assertEqual(null, $repo->get($d, 'DOCS/a.txt'), 'DOCS/ rows are deleted');
    assertEqual(['acme/x.txt'], array_column($repo->search($d, 'report', 50, 'acme'), 'file_key'), 'search scoped exactly');
    $repo->trackDir($d, 'shared/inner');
    $repo->trackDir($d, 'SHARED/inner');
    $repo->deleteDirPrefix($d, 'SHARED');
    $dirs = $repo->dirsCreated($d);
    assertTrue(array_key_exists('shared/inner', $dirs) && !array_key_exists('SHARED/inner', $dirs), 'deleteDirPrefix exact');
    assertEqual(['shared/inner'], array_column($repo->searchFolders($d, 'inner', 50, 'shared'), 'dir_key'), 'searchFolders exact');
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
    $result = $repo->purgeAuditBefore($disk, time() + 3600);
    assertEqual(0, $result['archives_deleted']);
    assertTrue($result['live_lines_removed'] >= 1);
});

// ═══════════════════════════════════════════════════════════════
echo "\n{$yellow}► countChildren() — live storage walk, not COUNT(*){$reset}\n";
// ═══════════════════════════════════════════════════════════════

test('countChildren() counts a real file with no DB row, and ignores a DB row with no real file', function () use ($repo, $disk, $storageRoot) {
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
echo "\n{$yellow}► legal hold storage primitives{$reset}\n";
// ═══════════════════════════════════════════════════════════════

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

test('holdBlocking() matches case-insensitively (same file on a case-insensitive filesystem)', function () use ($repo, $disk) {
    $repo->addHold($disk, 'h6c', ['path' => 'Legal/Contract.PDF', 'placed_at' => 1000]);
    assertTrue($repo->holdBlocking($disk, 'legal/contract.pdf') !== null, 'different letter case is still the held file');
    assertTrue($repo->holdBlocking($disk, 'LEGAL') !== null, 'its parent folder in another case is blocked too');
});

test('addHold(): before the scope migration the hold is still placed; after it the scope round-trips', function () use ($repo, $disk, $schema) {
    $prev = ini_set('error_log', '/dev/null');
    $repo->addHold($disk, 'hs1', ['path' => 'scoped/a.txt', 'placed_by_scope' => 'tenant1', 'placed_at' => 1]);
    ini_set('error_log', (string) $prev);
    $h = $repo->getHold($disk, 'hs1');
    assertTrue($h !== null && !isset($h['placed_by_scope']), 'placed without the (missing) column');
    $schema->table('fluxfiles_legal_holds', function (Blueprint $table) { $table->text('placed_by_scope')->nullable(); });
    $repo->addHold($disk, 'hs2', ['path' => 'scoped/b.txt', 'placed_by_scope' => 'tenant1', 'placed_at' => 1]);
    assertEqual('tenant1', $repo->getHold($disk, 'hs2')['placed_by_scope'] ?? null, 'scope round-trips once migrated');
});

test('allHolds() returns every hold on the disk, keyed by id', function () use ($repo, $disk) {
    $all = $repo->allHolds($disk);
    assertTrue(isset($all['h1']), 'h1 should be present');
    assertTrue(isset($all['h4']), 'h4 should be present');
});

// ═══════════════════════════════════════════════════════════════
// Cleanup
// ═══════════════════════════════════════════════════════════════

test('audit(): entries are HMAC-chained and an edited row is detected', function () use ($repo, $disk) {
    \FluxFiles\AuditChain::configure(str_repeat('k', 40));
    try {
        for ($i = 0; $i < 4; $i++) {
            $repo->audit($disk, 'upload', ['user_id' => 'u', 'file_key' => "chain/{$i}.txt", 'ip' => '1.2.3.4', 'user_agent' => 'ua']);
        }
        $r = fxChainVerify($repo->readAudit($disk));
        assertTrue($r['ok'] && $r['chained'] >= 4 && $r['gaps'] === 0, 'clean chain: ' . json_encode($r));
        $head = Capsule::connection()->table('fluxfiles_audit_chain_head')->where('disk', $disk)->value('head_hash');
        assertTrue($head === $r['head'], 'head row tracks the newest entry');
        Capsule::connection()->table('fluxfiles_audit_log')->where('file_key', 'chain/1.txt')->update(['owner' => 'nobody']);
        assertTrue(count(fxChainVerify($repo->readAudit($disk))['tampered']) === 1, 'edit detected');
    } finally {
        \FluxFiles\AuditChain::configure('');
    }
});

test('readAuditWindow(): SQL-side limit/since/user window, oldest-first, same entry shape as readAudit()', function () use ($repo, $disk) {
    $conn = Capsule::connection();
    $win = 'window-disk';
    $now = time();
    foreach ([[$now - 300, 'a', 'old'], [$now - 200, 'b', 'mid1'], [$now - 100, 'a', 'mid2'], [$now - 10, 'b', 'new']] as $i => [$ts, $user, $key]) {
        $conn->table('fluxfiles_audit_log')->insert([
            'disk' => $win, 'owner' => $user, 'action' => 'upload', 'file_key' => $key,
            'ip' => null, 'user_agent' => null, 'detail' => null, 'created_at' => $ts,
        ]);
    }
    assertEqual(['old', 'mid1', 'mid2', 'new'], array_column($repo->readAuditWindow($win), 'file_key'), 'no window = everything, oldest first');
    assertEqual($repo->readAudit($win), $repo->readAuditWindow($win), 'readAudit() is the unwindowed readAuditWindow()');
    assertEqual(['mid2', 'new'], array_column($repo->readAuditWindow($win, null, 2), 'file_key'), 'limit = the NEWEST n, still chronological');
    assertEqual(['mid1', 'mid2', 'new'], array_column($repo->readAuditWindow($win, $now - 250), 'file_key'), 'since');
    assertEqual(['mid1', 'new'], array_column($repo->readAuditWindow($win, null, null, 'b'), 'file_key'), 'user filter');
    assertEqual(['new'], array_column($repo->readAuditWindow($win, $now - 250, 1, 'b'), 'file_key'), 'all three combine');
    $row = $repo->readAuditWindow($win, null, 1)[0];
    foreach (['user_id', 'action', 'disk', 'file_key', 'ip', 'user_agent', 'detail', 'created_at', 'prev_hash', 'entry_hash'] as $k) {
        assertTrue(array_key_exists($k, $row), "entry has {$k}");
    }
    // The page query never loads the table: only the LIMITed rows come back.
    $conn->enableQueryLog();
    $repo->readAuditWindow($win, null, 2);
    $conn->disableQueryLog();
    assertTrue(str_contains(strtolower(implode(' ', array_column($conn->getQueryLog(), 'query'))), 'limit 2'), 'LIMIT is applied in SQL');
});

test('the handler is core\'s: no SQL of its own, no S3 breadcrumb (docs/design/ONE-SQL-HANDLER-DESIGN.md)', function () {
    $src = (string) file_get_contents(__DIR__ . '/../src/LaravelDbMetadataHandler.php');
    assertTrue(str_contains($src, 'extends DbMetadataHandler'), 'extends core\'s handler');
    assertTrue(str_contains($src, 'new LaravelSqlExecutor($connection), $diskManager, false'), 'Laravel executor, breadcrumb off');
    assertTrue(!preg_match('/\b(SELECT|INSERT|UPDATE|DELETE)\b|->table\(|DB::/', $src), 'no SQL or query builder left in the handler');
});

// ── The DB metadata contract on the package's REAL migrations ───────────────
// tests/support/db-metadata-contract.php is the one suite every host runs. Here it runs on
// the schema the shipped migrations create (not the inline schema above), on a plain and a
// prefixed connection, so a migration that forgets the prefix fails too.
require_once __DIR__ . '/../src/LaravelSqlExecutor.php';
require_once __DIR__ . '/../../core/tests/support/db-metadata-contract.php';
/** A Capsule connection config from one of core's FXTEST_DB_* DSNs, or null when unset. */
$fxServerConn = function (string $env, string $driver, string $prefix): ?array {
    $dsn = getenv("FXTEST_DB_{$env}_DSN");
    if (!$dsn) {
        return null;
    }
    $parts = [];
    foreach (explode(';', substr($dsn, strpos($dsn, ':') + 1)) as $kv) {
        [$k, $v] = array_pad(explode('=', $kv, 2), 2, '');
        $parts[$k] = $v;
    }
    return ['driver' => $driver, 'host' => $parts['host'] ?? '127.0.0.1', 'port' => $parts['port'] ?? null,
        'database' => $parts['dbname'] ?? '', 'username' => getenv("FXTEST_DB_{$env}_USER") ?: '',
        'password' => getenv("FXTEST_DB_{$env}_PASSWORD") ?: '', 'prefix' => $prefix,
        'charset' => $driver === 'mysql' ? 'utf8mb4' : 'utf8', 'collation' => $driver === 'mysql' ? 'utf8mb4_unicode_ci' : null];
};
$contractConns = ['mig' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
    'mig_pfx' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => 'fx_']];
// The CI db-mysql / db-postgres jobs set these (core's DB tests use the same server).
foreach (['mig_mysql' => $fxServerConn('MYSQL', 'mysql', 'lv_'), 'mig_pgsql' => $fxServerConn('PGSQL', 'pgsql', 'lv_')] as $n => $cfg) {
    if ($cfg !== null) {
        $contractConns[$n] = $cfg;
    }
}
foreach ($contractConns as $connName => $connCfg) {
    $tablePrefix = $connCfg['prefix'];
    if ($connCfg['driver'] === 'pgsql') {
        // PostgreSQL index names are unique per schema, and core's suite uses the same
        // database: give these tables their own schema.
        $capsule->addConnection($connCfg, $connName . '_boot');
        \Illuminate\Support\Facades\DB::connection($connName . '_boot')->statement('CREATE SCHEMA IF NOT EXISTS fxlaravel');
        $connCfg['search_path'] = $connCfg['schema'] = 'fxlaravel';
    }
    $capsule->addConnection($connCfg, $connName);
    // A server database outlives the run: start from no FluxFiles tables at all.
    foreach (['file_metadata', 'directories', 'trash', 'audit_log', 'audit_chain_head', 'legal_holds', 'rate_limits'] as $t) {
        \Illuminate\Support\Facades\DB::connection($connName)->getSchemaBuilder()->dropIfExists('fluxfiles_' . $t);
    }
    $GLOBALS['FX_DB_CONN'] = $connName;
    $migrated = [];
    try {
        foreach (glob(__DIR__ . '/../database/migrations/*.php') as $file) {
            (require $file)->up();
            $migrated[] = basename($file);
        }
        $root = sys_get_temp_dir() . '/ff_laravel_contract_' . $connName . '_' . getmypid();
        @mkdir($root, 0775, true);
        $dm = new DiskManager(['local' => ['driver' => 'local', 'root' => $root, 'url' => '/storage']]);
        echo "\n{$yellow}► the DB metadata contract on the migrations ({$connName}, prefix '{$tablePrefix}'){$reset}\n";
        foreach (fx_db_contract_tests(new LaravelDbMetadataHandler($dm, $connName), 'local', $dm, $root) as $name => $fn) {
            test("[{$connName}] {$name}", $fn);
        }
        exec('rm -rf ' . escapeshellarg($root));
    } catch (\Throwable $e) {
        test("[{$connName}] the migrations run (" . count($migrated) . ' ran)', function () use ($e) { throw $e; });
    } finally {
        $GLOBALS['FX_DB_CONN'] = null;
    }
}
if (isset($contractConns['mig_mysql'])) {
    test('[mig_mysql] the repair migration restores NOT NULL, utf8mb4_bin and the path index on a broken install', function () {
        $GLOBALS['FX_DB_CONN'] = 'mig_mysql';
        try {
            $c = \Illuminate\Support\Facades\DB::connection('mig_mysql');
            $shape = function () use ($c): array {
                $out = [];
                foreach (['lv_fluxfiles_file_metadata', 'lv_fluxfiles_directories'] as $t) {
                    $col = $c->selectOne('SELECT is_nullable AS n, collation_name AS c FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?', [$t, 'path']);
                    $idx = $c->selectOne('SELECT COUNT(*) AS n FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?', [$t, 'path']);
                    $out[$t] = [$col->n, $col->c, (int) $idx->n > 0];
                }
                return $out;
            };
            $good = ['lv_fluxfiles_file_metadata' => ['NO', 'utf8mb4_bin', true], 'lv_fluxfiles_directories' => ['NO', 'utf8mb4_bin', true]];
            assertEqual($good, $shape(), 'fresh install');
            // What 2026_09_01 used to leave on the mariadb driver: nullable, case-insensitive, no index.
            foreach (['lv_fluxfiles_file_metadata', 'lv_fluxfiles_directories'] as $t) {
                $c->statement("DROP INDEX idx_{$t}_disk_path ON {$t}");
                $c->statement("ALTER TABLE {$t} MODIFY path TEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL");
            }
            $repair = require __DIR__ . '/../database/migrations/2026_12_11_000000_repair_fluxfiles_path_columns.php';
            $repair->up();
            assertEqual($good, $shape(), 'repaired');
            $repair->up();
            assertEqual($good, $shape(), 'idempotent');
        } finally {
            $GLOBALS['FX_DB_CONN'] = null;
        }
    });
}
test('the migrations create every table the executor names, behind the prefix', function () {
    $s = \Illuminate\Support\Facades\DB::connection('mig_pfx')->getSchemaBuilder();
    foreach (['file_metadata', 'directories', 'trash', 'audit_log', 'audit_chain_head', 'legal_holds'] as $t) {
        $real = (new \FluxFiles\Laravel\LaravelSqlExecutor('mig_pfx'))->table($t);
        assertEqual('fx_fluxfiles_' . $t, $real, 'prefixed name');
        assertTrue($s->hasTable('fluxfiles_' . $t), "fluxfiles_{$t} exists");
    }
});

test('DB-mode rate limiter: LaravelPdoConnection + RateLimiterFactory::makeDb() count in the app database and 429 over the limit', function () use ($schema) {
    // The shipped migration creates the adapter's own `fluxfiles_rate_limits` table.
    $migration = require __DIR__ . '/../database/migrations/2026_10_30_000000_create_fluxfiles_rate_limits_table.php';
    $migration->up();
    assertTrue($schema->hasTable('fluxfiles_rate_limits'), 'migration created fluxfiles_rate_limits');
    assertTrue(!$schema->hasTable('rate_limits'), 'no generic rate_limits table');
    $migration->up(); // idempotent when the table exists

    $conn = new \FluxFiles\Laravel\LaravelPdoConnection(null);
    assertEqual('sqlite', $conn->driver(), 'driver comes from Laravel\'s PDO');
    $limiter = \FluxFiles\RateLimiterFactory::makeDb($conn, 5, 2, 60, 'fluxfiles_rate_limits');
    $limiter->check('rl-user', 'write');
    $limiter->check('rl-user', 'write');
    $code = null;
    try {
        $limiter->check('rl-user', 'write');
    } catch (\FluxFiles\ApiException $e) {
        $code = $e->getHttpCode();
    }
    assertEqual(429, $code, 'third write in the window is refused');
    $limiter->check('rl-user', 'read'); // separate bucket
    assertEqual(2, Capsule::connection()->table('fluxfiles_rate_limits')->where('identifier', 'rl-user')->where('bucket', 'write')->count(), 'hits are rows in the app DB');
});

test('host app with its own `rate_limits` table: migrate and rollback leave it untouched', function () use ($capsule) {
    $c = Capsule::connection();
    $s = $capsule->schema();
    $s->create('rate_limits', function (Blueprint $t) { $t->id(); $t->string('who'); $t->integer('n'); });
    $c->table('rate_limits')->insert(['who' => 'host', 'n' => 7]);
    $s->dropIfExists('fluxfiles_rate_limits');
    $migration = require __DIR__ . '/../database/migrations/2026_10_30_000000_create_fluxfiles_rate_limits_table.php';
    $migration->up();
    assertTrue($s->hasTable('fluxfiles_rate_limits'), 'own table created even though rate_limits exists');
    // The limiter targets the fluxfiles_ table, never the host's.
    $lim = \FluxFiles\RateLimiterFactory::makeDb(new \FluxFiles\Laravel\LaravelPdoConnection(null), 5, 5, 60, 'fluxfiles_rate_limits');
    $lim->check('h', 'read');
    assertEqual(1, $c->table('rate_limits')->count(), 'host table has no new rows');
    assertEqual(7, (int) $c->table('rate_limits')->value('n'), 'host row intact');
    $migration->down();
    assertTrue(!$s->hasTable('fluxfiles_rate_limits'), 'rollback drops the fluxfiles_ table');
    assertTrue($s->hasTable('rate_limits') && $c->table('rate_limits')->count() === 1, 'rollback never touches the host rate_limits');
    $s->dropIfExists('rate_limits');
    $migration->up(); // restore for later tests
});

test('prefixed connection: DB limiter, audit reads (readAudit/window/verify) and the migration all honour the table prefix', function () use ($capsule) {
    $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => 'pfx_'], 'pfx');
    $s = $capsule->getConnection('pfx')->getSchemaBuilder();
    $s->create('fluxfiles_audit_log', function (Blueprint $t) {
        $t->id(); $t->string('disk', 64); $t->string('owner', 191)->nullable(); $t->string('action', 191);
        $t->text('file_key')->nullable(); $t->string('ip', 64)->nullable(); $t->text('user_agent')->nullable();
        $t->text('detail')->nullable(); $t->bigInteger('created_at');
        $t->string('prev_hash', 64)->nullable(); $t->string('entry_hash', 64)->nullable();
    });
    $s->create('fluxfiles_audit_chain_head', function (Blueprint $t) { $t->string('disk', 64)->primary(); $t->string('head_hash', 64); });

    $GLOBALS['FX_DB_CONN'] = 'pfx';
    try {
        // migration -> pfx_fluxfiles_rate_limits
        $migration = require __DIR__ . '/../database/migrations/2026_10_30_000000_create_fluxfiles_rate_limits_table.php';
        $migration->up();
        assertTrue($s->hasTable('fluxfiles_rate_limits'), 'migration created the (prefixed) table');

        // limiter, named like FluxFilesController::checkRate() does
        $prefix = \Illuminate\Support\Facades\DB::connection('pfx')->getTablePrefix();
        assertEqual('pfx_', $prefix);
        $lim = \FluxFiles\RateLimiterFactory::makeDb(new \FluxFiles\Laravel\LaravelPdoConnection('pfx'), 5, 1, 60, $prefix . 'fluxfiles_rate_limits');
        $lim->check('u1', 'write');
        $code = null;
        try { $lim->check('u1', 'write'); } catch (\FluxFiles\ApiException $e) { $code = $e->getHttpCode(); }
        assertEqual(429, $code, 'limiter works on a prefixed connection');
        assertEqual(1, Capsule::connection('pfx')->table('fluxfiles_rate_limits')->count(), 'hit stored in pfx_fluxfiles_rate_limits');

        // audit read paths (raw SQL) with the chain on
        \FluxFiles\AuditChain::configure(str_repeat('p', 40));
        try {
            $repo = new LaravelDbMetadataHandler(new DiskManager([]), 'pfx');
            $repo->audit('local', 'upload', ['user_id' => 'u1', 'file_key' => 'a.txt']);
            $repo->audit('local', 'delete', ['user_id' => 'u2', 'file_key' => 'b.txt']);
            assertEqual(2, count($repo->readAudit('local')), 'readAudit');
            assertEqual(['b.txt'], array_column($repo->readAuditWindow('local', null, 1), 'file_key'), 'readAuditWindow limit');
            assertEqual(['a.txt'], array_column($repo->readAuditWindow('local', null, null, 'u1'), 'file_key'), 'readAuditWindow user');
            assertEqual(2, count($repo->readAuditWindow('local', time() - 60)), 'readAuditWindow since');
            $v = fxChainVerify($repo->readAudit('local'));
            assertTrue(($v['tampered'] ?? []) === [] && ($v['chained'] ?? 2) >= 0, 'verify path: ' . json_encode($v));
            $repo->insertAuditEntries('local', []); // builder path stays prefixed too
        } finally {
            \FluxFiles\AuditChain::configure('');
        }
    } finally {
        unset($GLOBALS['FX_DB_CONN']);
    }
});

test('the controller names the limiter table with the connection prefix', function () {
    $src = (string) file_get_contents(__DIR__ . '/../src/Http/Controllers/FluxFilesController.php');
    assertTrue(str_contains($src, "getTablePrefix() . 'fluxfiles_rate_limits'"), 'checkRate passes prefix + fluxfiles_rate_limits');
});

exec('rm -rf ' . escapeshellarg($storageRoot));

// ═══════════════════════════════════════════════════════════════
// BYOB rows keyed by storage location (shared scenario, core/tests/support)
// ═══════════════════════════════════════════════════════════════

require_once __DIR__ . '/../../core/tests/support/byob-isolation.php';
foreach (['fluxfiles_file_metadata', 'fluxfiles_directories', 'fluxfiles_trash', 'fluxfiles_audit_log', 'fluxfiles_audit_chain_head', 'fluxfiles_legal_holds'] as $t) {
    $capsule->getConnection()->table($t)->delete(); // a clean slate for the bare-name check
}
$byobTests = fx_byob_isolation_tests(
    function (array $byob) {
        $dm = new DiskManager(['local' => ['driver' => 'local', 'root' => sys_get_temp_dir()]]);
        foreach ($byob as $name => $cfg) {
            $dm->registerByobDisk($name, $cfg);
        }
        return new LaravelDbMetadataHandler($dm, null);
    },
    function () use ($capsule): array {
        $out = [];
        foreach (['fluxfiles_file_metadata', 'fluxfiles_directories', 'fluxfiles_trash', 'fluxfiles_audit_log', 'fluxfiles_audit_chain_head', 'fluxfiles_legal_holds'] as $t) {
            foreach ($capsule->getConnection()->table($t)->distinct()->pluck('disk') as $d) {
                $out[(string) $d] = true;
            }
        }
        return array_keys($out);
    }
);
foreach ($byobTests as $name => $fn) {
    test($name, $fn);
}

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
