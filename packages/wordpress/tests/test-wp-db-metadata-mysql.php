<?php

/**
 * Behavioral test suite for FluxFilesDbMetadataHandler over a real MySQL database,
 * driven through a wpdb-shaped shim backed by PDO (no full WordPress runtime).
 * Mirrors packages/laravel/tests/test-laravel-db-metadata.php's scenario list
 * — all three backends (core PDO, Laravel, WordPress) must stay behaviorally
 * interchangeable.
 *
 * Uses the same FXTEST_DB_MYSQL_* env-var convention as
 * packages/core/tests/unit/test-db-metadata-mysql.php, and can safely share
 * that test's `fluxfiles_test` database: its own tables are created under a
 * distinct `wptest_` prefix.
 *
 * Tables here are created via plain CREATE TABLE IF NOT EXISTS rather than a
 * stubbed dbDelta() — dbDelta() is a large WP-core function impractical to
 * fake faithfully; real dbDelta() only gets exercised by the WordPress e2e
 * Playwright suite against actual Docker WP. Column/index shapes match
 * FluxFilesDbSchema exactly (this file is the deliberate substitute).
 *
 * Usage:
 *   FXTEST_DB_MYSQL_DSN="mysql:host=127.0.0.1;dbname=fluxfiles_test;charset=utf8mb4" \
 *   FXTEST_DB_MYSQL_USER=root FXTEST_DB_MYSQL_PASSWORD=root \
 *   php packages/wordpress/tests/test-wp-db-metadata-mysql.php
 */

declare(strict_types=1);

$green = "\033[32m"; $red = "\033[31m"; $yellow = "\033[33m"; $cyan = "\033[36m"; $reset = "\033[0m";

$dsn = getenv('FXTEST_DB_MYSQL_DSN');
if (!$dsn) {
    echo "\n{$cyan}══ FluxFilesDbMetadataHandler (MySQL) Test Suite ══{$reset}\n";
    echo "  {$yellow}SKIP{$reset} — FXTEST_DB_MYSQL_DSN not provided\n\n";
    exit(0);
}

$passed = 0; $failed = 0;

function test(string $name, callable $fn): void
{
    global $passed, $failed, $green, $red, $reset;
    try { $fn(); echo "  {$green}PASS{$reset} {$name}\n"; $passed++; }
    catch (\Throwable $e) { echo "  {$red}FAIL{$reset} {$name}: {$e->getMessage()}\n"; $failed++; }
}
function assertTrue($c, string $m = 'expected true'): void { if (!$c) throw new \RuntimeException($m); }
function assertEqual($e, $a, string $m = ''): void { if ($e !== $a) throw new \RuntimeException($m ?: "Expected " . json_encode($e) . " got " . json_encode($a)); }

if (!defined('ABSPATH')) {
    define('ABSPATH', sys_get_temp_dir() . '/');
}
if (!function_exists('esc_html')) {
    function esc_html($s) { return htmlspecialchars((string) $s, ENT_QUOTES); }
}
if (!defined('ARRAY_A')) {
    define('ARRAY_A', 'ARRAY_A');
}

// See test-wp-smoke.php: CI's floor check overrides FLUXFILES_CORE_AUTOLOAD to
// run against core at this adapter's declared composer floor.
$coreAutoload = getenv('FLUXFILES_CORE_AUTOLOAD') ?: __DIR__ . '/../../core/vendor/autoload.php';
require_once $coreAutoload;
require_once __DIR__ . '/../includes/FluxFilesWpdbDialect.php';
require_once __DIR__ . '/../includes/FluxFilesWpdbExecutor.php';
require_once __DIR__ . '/../includes/FluxFilesDbMetadataHandler.php';
require_once __DIR__ . '/../includes/FluxFilesRateLimiterStorage.php';

use FluxFiles\DiskManager;

/**
 * Minimal wpdb-shaped shim backed by a real PDO MySQL connection.
 * FluxFilesDbMetadataHandler always calls prepare() itself and passes the already-
 * interpolated SQL on to query()/get_row()/get_results()/get_var(), so those
 * four just need to execute plain SQL — no placeholder handling there.
 */
class WpdbPdoShim
{
    public string $prefix;
    public string $charset = 'utf8mb4';
    public string $last_error = '';
    private \PDO $pdo;

    public function __construct(\PDO $pdo, string $prefix)
    {
        // Like $wpdb: a failed statement returns false and sets last_error; it never throws.
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_SILENT);
        $this->pdo = $pdo;
        $this->prefix = $prefix;
    }

    /** wpdb::prepare(): %s (quoted), %d, %i (identifier), %% (a literal %). */
    public function prepare(string $sql, ...$args)
    {
        $args = count($args) === 1 && is_array($args[0]) ? $args[0] : $args;
        $i = 0;
        return preg_replace_callback('/%%|%s|%d|%i/', function ($m) use (&$i, $args) {
            if ($m[0] === '%%') {
                return '%';
            }
            $v = $args[$i++] ?? null;
            if ($m[0] === '%i') {
                return '`' . str_replace('`', '``', (string) $v) . '`';
            }
            if ($m[0] === '%d') {
                return (string) (int) $v;
            }
            return $this->pdo->quote((string) $v);
        }, $sql);
    }

    public function esc_like($s)
    {
        return addcslashes((string) $s, '_%\\');
    }

    public function suppress_errors($on = true)
    {
        return false;
    }

    private function run(string $sql)
    {
        $this->last_error = '';
        $stmt = $this->pdo->query($sql);
        if ($stmt === false) {
            $this->last_error = (string) ($this->pdo->errorInfo()[2] ?? 'error');
            return false;
        }
        return $stmt;
    }

    public function query(string $sql)
    {
        $stmt = $this->run($sql);
        return $stmt === false ? false : $stmt->rowCount();
    }

    public function get_row(string $sql, $output = null)
    {
        $stmt = $this->run($sql);
        $row = $stmt === false ? false : $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    public function get_results(string $sql, $output = null)
    {
        $stmt = $this->run($sql);
        return $stmt === false ? null : $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    public function get_var(string $sql)
    {
        $stmt = $this->run($sql);
        $row = $stmt === false ? false : $stmt->fetch(\PDO::FETCH_NUM);
        return $row === false ? null : $row[0];
    }

    public function get_charset_collate(): string
    {
        // A typical site: utf8mb4 with a case-insensitive default collation, which is why
        // the schema adds `_bin` to its key columns.
        return 'DEFAULT CHARSET=utf8mb4 COLLATE utf8mb4_unicode_ci';
    }
}

$user = getenv('FXTEST_DB_MYSQL_USER') ?: 'root';
$pass = getenv('FXTEST_DB_MYSQL_PASSWORD') ?: '';
$pdo = new \PDO($dsn, $user, $pass, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);

$prefix = 'wptest_';
$tFileMeta = $prefix . 'fluxfiles_file_metadata';
$tDirs = $prefix . 'fluxfiles_directories';
$tTrash = $prefix . 'fluxfiles_trash';
$tAudit = $prefix . 'fluxfiles_audit_log';
$tHolds = $prefix . 'fluxfiles_legal_holds';
$tRate = $prefix . 'fluxfiles_rate_limits';

global $wpdb;
$wpdb = new WpdbPdoShim($pdo, $prefix);

// The plugin's REAL schema (FluxFilesDbSchema::install()), not a hand-written copy, so the
// tests run on the columns, collations and indexes a site actually has.
require_once __DIR__ . '/../includes/FluxFilesDbSchema.php';
foreach (['file_metadata', 'directories', 'trash', 'audit_log', 'audit_chain_head', 'legal_holds', 'rate_limits'] as $t) {
    $pdo->exec("DROP TABLE IF EXISTS {$prefix}fluxfiles_{$t}");
}
$GLOBALS['FX_WP_OPTIONS'] = [];
if (!function_exists('get_option')) {
    function get_option($k, $d = false) { return $GLOBALS['FX_WP_OPTIONS'][$k] ?? $d; }
    function update_option($k, $v, $autoload = null) { $GLOBALS['FX_WP_OPTIONS'][$k] = $v; return true; }
    function delete_option($k) { unset($GLOBALS['FX_WP_OPTIONS'][$k]); return true; }
    function set_transient($k, $v, $ttl = 0) { return true; }
    function delete_transient($k) { return true; }
}
if (!function_exists('dbDelta')) {
    /** dbDelta() on fresh tables is one CREATE TABLE per statement. */
    function dbDelta($sql)
    {
        global $wpdb;
        foreach (array_filter(array_map('trim', explode(";\n", (string) $sql))) as $stmt) {
            $wpdb->query(rtrim($stmt, ';'));
        }
        return [];
    }
}
if (!FluxFilesDbSchema::install()) {
    fwrite(STDERR, 'FluxFilesDbSchema::install() failed: ' . ($GLOBALS['FX_WP_OPTIONS']['fluxfiles_db_error'] ?? '?') . "\n");
    exit(1);
}


$storageRoot = sys_get_temp_dir() . '/ff_test_wp_db_metadata_storage_' . getmypid();
if (is_dir($storageRoot)) {
    exec('rm -rf ' . escapeshellarg($storageRoot));
}
mkdir($storageRoot, 0775, true);

$diskManager = new DiskManager([
    'local' => ['driver' => 'local', 'root' => $storageRoot, 'url' => '/storage'],
]);

$repo = new FluxFilesDbMetadataHandler($diskManager);
$disk = 'local';

// The host-neutral contract (core's tests/support/db-metadata-contract.php) first, on the
// real schema through FluxFilesWpdbExecutor; then a clean slate for this file's own tests.
echo "\n{$yellow}► the DB metadata contract (wpdb, MySQL){$reset}\n";
require_once __DIR__ . '/../../core/tests/support/db-metadata-contract.php';
foreach (fx_db_contract_tests($repo, $disk, $diskManager, $storageRoot) as $name => $fn) {
    test($name, $fn);
}
foreach (['file_metadata', 'directories', 'trash', 'audit_log', 'audit_chain_head', 'legal_holds', 'rate_limits'] as $t) {
    $pdo->exec("DELETE FROM {$prefix}fluxfiles_{$t}");
}
exec('rm -rf ' . escapeshellarg($storageRoot));
mkdir($storageRoot, 0775, true);

echo "\n{$cyan}╔══════════════════════════════════════════════════╗{$reset}\n";
echo "{$cyan}║   FluxFilesDbMetadataHandler (PDO-shimmed wpdb) Suite    ║{$reset}\n";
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
    $repo->copyIndexEntry($disk, 'n9/src.jpg', $disk, 'n9/moved.jpg');
    assertEqual(100, (int) $repo->getBulk($disk, ['n9/moved.jpg'])['n9/moved.jpg']['created'], 'move keeps created');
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

test('audit 2026-12-06: prefix delete/search are byte-exact (DOCS vs docs)', function () use ($repo) {
    $d = 'casecheck';
    $repo->save($d, 'docs/report.txt', ['title' => 'Bob report', 'uploaded_by' => 'bob']);
    $repo->save($d, 'DOCS/a.txt', ['title' => 'Alice report', 'uploaded_by' => 'alice']);
    $repo->save($d, 'ảnh/x.txt', ['title' => 'one report']);
    $repo->save($d, 'ẢNH/y.txt', ['title' => 'two report']);
    $repo->deleteChildren($d, 'DOCS');
    assertTrue($repo->get($d, 'docs/report.txt') !== null, 'docs/ rows survive deleting DOCS/');
    assertTrue($repo->get($d, 'DOCS/a.txt') === null, 'DOCS/ rows deleted');
    assertEqual(['ảnh/x.txt'], array_column($repo->search($d, 'report', 50, 'ảnh'), 'file_key'), 'multibyte prefix exact');
    $repo->trackDir($d, 'shared/inner');
    $repo->trackDir($d, 'SHARED/inner');
    $repo->deleteDirPrefix($d, 'SHARED');
    $dirs = $repo->dirsCreated($d);
    assertTrue(isset($dirs['shared/inner']) && !isset($dirs['SHARED/inner']), 'deleteDirPrefix exact');
    assertEqual(['shared/inner'], array_column($repo->searchFolders($d, 'inner', 50, 'shared'), 'dir_key'), 'searchFolders exact');
});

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
    $repo->addHold($disk, 'hold-1', [
        'path' => 'legal/case-a', 'is_dir' => true, 'reason' => 'litigation',
        'placed_by' => 'user-1', 'placed_at' => 1000,
    ]);
    $hold = $repo->getHold($disk, 'hold-1');
    assertTrue($hold !== null);
    assertEqual('legal/case-a', $hold['path']);
    assertEqual(true, $hold['is_dir']);
    assertEqual('litigation', $hold['reason']);
    assertEqual('user-1', $hold['placed_by']);
    assertEqual(null, $hold['released_at']);
});

test('countActiveHolds() counts only non-released holds', function () use ($repo, $disk) {
    $repo->addHold($disk, 'hold-active', ['path' => 'active-path', 'placed_at' => 1]);
    $repo->addHold($disk, 'hold-released', ['path' => 'released-path', 'placed_at' => 1]);
    $repo->releaseHold($disk, 'hold-released', ['released_at' => 2, 'released_by' => 'u', 'release_reason' => 'done']);
    $before = $repo->countActiveHolds($disk);
    assertTrue($before >= 1, 'at least the active hold should count');
    $hold = $repo->getHold($disk, 'hold-released');
    assertTrue($hold['released_at'] !== null, 'released hold has released_at set');
});

test('holdCovering() matches the exact path and an ancestor folder, not a released hold', function () use ($repo, $disk) {
    $repo->addHold($disk, 'hold-cover', ['path' => 'covered/folder', 'is_dir' => true, 'placed_at' => 1]);
    $exact = $repo->holdCovering($disk, 'covered/folder');
    assertTrue($exact !== null, 'exact path match');
    $nested = $repo->holdCovering($disk, 'covered/folder/child.txt');
    assertTrue($nested !== null, 'descendant of held folder is covered');

    $repo->addHold($disk, 'hold-released-2', ['path' => 'released-cover', 'placed_at' => 1]);
    $repo->releaseHold($disk, 'hold-released-2', ['released_at' => 2]);
    $releasedCheck = $repo->holdCovering($disk, 'released-cover');
    assertEqual(null, $releasedCheck, 'a released hold no longer covers');
});

test('holdCovering() is NOT bidirectional', function () use ($repo, $disk) {
    $repo->addHold($disk, 'hold-child', ['path' => 'parent-x/child-y', 'placed_at' => 1]);
    $result = $repo->holdCovering($disk, 'parent-x');
    assertEqual(null, $result, 'holdCovering() must not see a hold on a descendant as covering an ancestor path');
});

test('holdBlocking() IS bidirectional', function () use ($repo, $disk) {
    $repo->addHold($disk, 'hold-child-2', ['path' => 'parent-a/child-b', 'placed_at' => 1]);
    $result = $repo->holdBlocking($disk, 'parent-a');
    assertTrue($result !== null, 'holdBlocking() must see a hold on a descendant as blocking an ancestor operation');
});

test('holdBlocking() matches case-insensitively', function () use ($repo, $disk) {
    $repo->addHold($disk, 'hold-case', ['path' => 'Legal/Contract.PDF', 'placed_at' => 1]);
    assertTrue($repo->holdBlocking($disk, 'legal/contract.pdf') !== null, 'different letter case is still the held file');
    assertTrue($repo->holdBlocking($disk, 'LEGAL') !== null, 'its parent folder in another case is blocked too');
});

test('addHold() round-trips placed_by_scope (schema 1.4.0)', function () use ($repo, $disk) {
    $repo->addHold($disk, 'hold-scope', ['path' => 'scoped/a.txt', 'placed_by_scope' => 'tenant1', 'placed_at' => 1]);
    assertEqual('tenant1', $repo->getHold($disk, 'hold-scope')['placed_by_scope'] ?? null);
});

test('allHolds() returns every hold on the disk, keyed by id', function () use ($repo, $disk) {
    $repo->addHold($disk, 'hold-all-1', ['path' => 'all-1', 'placed_at' => 1]);
    $repo->addHold($disk, 'hold-all-2', ['path' => 'all-2', 'placed_at' => 1]);
    $all = $repo->allHolds($disk);
    assertTrue(array_key_exists('hold-all-1', $all));
    assertTrue(array_key_exists('hold-all-2', $all));
});

// ═══════════════════════════════════════════════════════════════
echo "{$yellow}► readAuditWindow() (MetadataRowLogic::auditWindowSql){$reset}\n";
// ═══════════════════════════════════════════════════════════════

test('readAuditWindow() narrows by actor, since and limit — and returns chronological order', function () use ($repo, $pdo, $tAudit) {
    $d = 'win-disk';
    $now = time();
    foreach ([[$now - 300, 'a1', 'w-alice'], [$now - 200, 'b1', 'w-bob'], [$now - 100, 'a2', 'w-alice'], [$now - 10, 'a3', 'w-alice']] as [$ts, $act, $who]) {
        $pdo->exec("INSERT INTO {$tAudit} (disk, owner, action, file_key, created_at) VALUES ('{$d}', '{$who}', '{$act}', 'k', {$ts})");
    }
    assertEqual(['a1', 'b1', 'a2', 'a3'], array_column($repo->readAuditWindow($d), 'action'), 'whole window, oldest first');
    assertEqual(['a1', 'a2', 'a3'], array_column($repo->readAuditWindow($d, null, null, 'w-alice'), 'action'), 'actor filter');
    assertEqual(['a2', 'a3'], array_column($repo->readAuditWindow($d, $now - 150), 'action'), 'since filter');
    assertEqual(['a2', 'a3'], array_column($repo->readAuditWindow($d, null, 2), 'action'), 'newest 2, still oldest-first');
    assertEqual($repo->readAudit($d, 'w-alice'), $repo->readAuditWindow($d, null, null, 'w-alice'), 'readAudit() is the unbounded window');
    assertTrue(is_int($repo->readAuditWindow($d)[0]['created_at']), 'created_at is an int');
});

// ═══════════════════════════════════════════════════════════════
echo "{$yellow}► FluxFilesRateLimiterStorage (db-mode rate limiter){$reset}\n";
// ═══════════════════════════════════════════════════════════════

test('FluxFilesRateLimiterStorage allows up to the limit, then 429s; buckets and identifiers are independent', function () use ($pdo, $tRate) {
    $lim = new FluxFilesRateLimiterStorage(3, 2, 60);
    $lim->check('rl-u', 'write');
    $lim->check('rl-u', 'write');
    try { $lim->check('rl-u', 'write'); $code = null; }
    catch (\FluxFiles\ApiException $e) { $code = [$e->getHttpCode(), $e->getErrorCode()]; }
    assertEqual([429, 'rate_limited'], $code, 'third write refused');
    $lim->check('rl-u', 'read');          // reads have their own limit (3)
    $lim->check('rl-other', 'write');     // another identifier is untouched
    assertEqual(2, (int) $pdo->query("SELECT COUNT(*) FROM {$tRate} WHERE identifier = 'rl-u' AND bucket = 'write'")->fetchColumn(), 'the refused hit is not recorded');
});

test('FluxFilesRateLimiterStorage forgets hits older than the window', function () use ($pdo, $tRate) {
    $old = time() - 120;
    $pdo->exec("INSERT INTO {$tRate} (identifier, bucket, ts) VALUES ('rl-old', 'write', {$old}), ('rl-old', 'write', {$old})");
    (new FluxFilesRateLimiterStorage(5, 2, 60))->check('rl-old', 'write');   // would 429 if the stale hits counted
    assertEqual(1, (int) $pdo->query("SELECT COUNT(*) FROM {$tRate} WHERE identifier = 'rl-old'")->fetchColumn(), 'stale rows swept, one fresh hit');
});

/**
 * Fire $workers processes at once at FluxFilesRateLimiterStorage::check() on COLD keys
 * (no pre-seeded row). Each worker is its own PHP process with its own PDO
 * connection and a minimal wpdb stand-in. Returns [ok, limited, errors[]].
 */
function wpRaceColdKey(string $dsn, string $user, string $pass, string $prefix, int $workers, int $limit, bool $distinct): array
{
    $script = tempnam(sys_get_temp_dir(), 'ff_wprl_worker_') . '.php';
    file_put_contents($script, '<?php
define("ABSPATH", sys_get_temp_dir() . "/");
define("ARRAY_A", "ARRAY_A");
require ' . var_export(realpath(__DIR__ . '/../../core/vendor/autoload.php'), true) . ';
require ' . var_export(realpath(__DIR__ . '/../includes/FluxFilesRateLimiterStorage.php'), true) . ';
class FluxFilesPlugin { public static function debugLog($m) { fwrite(STDERR, $m); } }
class RaceWpdb {
    public string $prefix; public string $last_error = ""; private PDO $pdo;
    function __construct(PDO $p, string $prefix) { $this->pdo = $p; $this->prefix = $prefix; }
    function prepare($sql, ...$args) { if (count($args) === 1 && is_array($args[0])) $args = $args[0]; $i = 0;
        return preg_replace_callback("/%s|%d|%i/", function ($m) use (&$i, $args) { $v = $args[$i++] ?? null;
            return $m[0] === "%i" ? "`" . $v . "`" : ($m[0] === "%d" ? (string) (int) $v : $this->pdo->quote((string) $v)); }, $sql); }
    function query($sql) { $this->last_error = ""; try { return $this->pdo->exec($sql); } catch (Throwable $e) { $this->last_error = $e->getMessage(); return false; } }
    function get_var($sql) { $this->last_error = ""; try { $r = $this->pdo->query($sql)->fetch(PDO::FETCH_NUM); return $r ? $r[0] : null; } catch (Throwable $e) { $this->last_error = $e->getMessage(); return null; } }
    function get_results($sql, $o = null) { $this->last_error = ""; try { return $this->pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC); } catch (Throwable $e) { $this->last_error = $e->getMessage(); return []; } }
}
[$_, $dsn, $user, $pass, $prefix, $key, $limit, $start] = $argv;
$GLOBALS["wpdb"] = new RaceWpdb(new PDO($dsn, $user, $pass), $prefix);
$l = new FluxFilesRateLimiterStorage((int) $limit, (int) $limit, 60, null);
while (microtime(true) < (float) $start) {}
try { $l->check($key, "read"); echo "OK"; }
catch (\FluxFiles\ApiException $e) { echo $e->getHttpCode() === 429 ? "LIMITED" : "ERR:" . $e->getMessage(); }
catch (Throwable $e) { echo "ERR:" . substr($e->getMessage(), 0, 160); }');
    $base = 'wpcold-' . bin2hex(random_bytes(4));
    $start = microtime(true) + 1.0;
    $procs = [];
    $pipes = [];
    for ($i = 0; $i < $workers; $i++) {
        $key = $distinct ? "{$base}-u{$i}" : $base;
        $procs[$i] = proc_open(['php', $script, $dsn, $user, $pass, $prefix, $key, (string) $limit, (string) $start], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$i]);
    }
    $res = [0, 0, []];
    foreach ($pipes as $i => $p) {
        $out = stream_get_contents($p[1]);
        stream_get_contents($p[2]);
        proc_close($procs[$i]);
        if ($out === 'OK') {
            $res[0]++;
        } elseif ($out === 'LIMITED') {
            $res[1]++;
        } else {
            $res[2][] = $out;
        }
    }
    @unlink($script);
    return $res;
}

test('FluxFilesRateLimiterStorage: concurrent FIRST hits on one cold key never overshoot, error or deadlock', function () use ($pdo, $tRate, $dsn, $user, $pass, $prefix) {
    $pdo->exec("DELETE FROM {$tRate}");
    for ($round = 0; $round < 3; $round++) {
        [$ok, $limited, $errs] = wpRaceColdKey($dsn, $user, $pass, $prefix, 16, 5, false);
        assertEqual([], $errs, 'no worker may error: ' . json_encode($errs));
        assertEqual(5, $ok, "round {$round}: exactly the limit must be accepted");
        assertEqual(11, $limited);
    }
});

test('FluxFilesRateLimiterStorage: concurrent FIRST hits on distinct cold keys all succeed', function () use ($pdo, $tRate, $dsn, $user, $pass, $prefix) {
    $pdo->exec("DELETE FROM {$tRate}");
    for ($round = 0; $round < 3; $round++) {
        [$ok, , $errs] = wpRaceColdKey($dsn, $user, $pass, $prefix, 16, 5, true);
        assertEqual([], $errs, 'no worker may error: ' . json_encode($errs));
        assertEqual(16, $ok, "round {$round}: every distinct key is below its own limit");
    }
});

// ═══════════════════════════════════════════════════════════════
// BYOB rows keyed by storage location (shared scenario, core/tests/support)
// ═══════════════════════════════════════════════════════════════

require_once __DIR__ . '/../../core/tests/support/byob-isolation.php';
foreach ([$tFileMeta, $tDirs, $tTrash, $tAudit, $tHolds] as $t) {
    $pdo->exec("DELETE FROM {$t}"); // a clean slate for the bare-name check
}
$byobTests = fx_byob_isolation_tests(
    function (array $byob) {
        $dm = new DiskManager(['local' => ['driver' => 'local', 'root' => sys_get_temp_dir()]]);
        foreach ($byob as $name => $cfg) {
            $dm->registerByobDisk($name, $cfg);
        }
        return new FluxFilesDbMetadataHandler($dm);
    },
    function () use ($pdo, $tFileMeta, $tDirs, $tTrash, $tAudit, $tHolds): array {
        $out = [];
        foreach ([$tFileMeta, $tDirs, $tTrash, $tAudit, $tHolds] as $t) {
            foreach ($pdo->query("SELECT DISTINCT disk FROM {$t}")->fetchAll(\PDO::FETCH_COLUMN) as $d) {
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
// Cleanup
// ═══════════════════════════════════════════════════════════════

exec('rm -rf ' . escapeshellarg($storageRoot));
foreach ([$tFileMeta, $tDirs, $tTrash, $tAudit, $tHolds, $tRate] as $t) {
    $pdo->exec("DROP TABLE IF EXISTS {$t}");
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
