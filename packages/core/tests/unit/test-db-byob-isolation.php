<?php

/**
 * The `db` storage backend keys a BYOB disk's rows by its storage location, not its
 * name. Before, every table was keyed by the disk NAME alone, so two tokens that gave
 * the same name (e.g. "tenant") to different buckets shared metadata, the search index,
 * trash, legal holds and the audit log. Runs on in-memory SQLite (ungated).
 *
 * Also guards the rule that keeps it that way: every public method of a handler that
 * opts in (storageKeyedRows() === true) converts its disk with rowDisk() first.
 *
 * Usage:
 *   php tests/unit/test-db-byob-isolation.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use FluxFiles\ApiException;
use FluxFiles\Db\Connection;
use FluxFiles\Db\DbMetadataHandler;
use FluxFiles\Db\MetadataRowLogic;
use FluxFiles\Db\MigrationRunner;
use FluxFiles\DiskManager;

$passed = 0;
$failed = 0;

function test(string $name, callable $fn): void
{
    global $passed, $failed;
    try {
        $fn();
        echo "  \033[32mPASS\033[0m {$name}\n";
        $passed++;
    } catch (\Throwable $e) {
        echo "  \033[31mFAIL\033[0m {$name}: {$e->getMessage()}\n";
        $failed++;
    }
}

function eq($expected, $actual, string $msg = ''): void
{
    if ($expected !== $actual) {
        throw new \RuntimeException(($msg !== '' ? $msg . ': ' : '') . 'expected ' . json_encode($expected) . ' got ' . json_encode($actual));
    }
}

function ok(bool $cond, string $msg): void
{
    if (!$cond) {
        throw new \RuntimeException($msg);
    }
}

$conn = new Connection('sqlite::memory:');
(new MigrationRunner($conn))->migrate(__DIR__ . '/../../db/migrations');

require_once __DIR__ . '/../support/byob-isolation.php';

/** @return list<string> every `disk` value stored in any metadata table */
$storedDisks = function () use ($conn): array {
    $out = [];
    foreach (['file_metadata', 'directories', 'trash', 'audit_log', 'audit_chain_head', 'legal_holds'] as $t) {
        foreach ($conn->pdo()->query("SELECT DISTINCT disk FROM {$t}")->fetchAll(\PDO::FETCH_COLUMN) as $d) {
            $out[$d] = true;
        }
    }
    return array_keys($out);
};

echo "\n\033[36mDB backend: BYOB rows keyed by storage location\033[0m\n\n";

// One request = one DiskManager (an operator disk + the token's BYOB disks) and its handler.
$scenario = fx_byob_isolation_tests(function (array $byob) use ($conn) {
    $dm = new DiskManager(['local' => ['driver' => 'local', 'root' => sys_get_temp_dir()]]);
    foreach ($byob as $name => $cfg) {
        $dm->registerByobDisk($name, $cfg);
    }
    return new DbMetadataHandler($conn, $dm);
}, $storedDisks);
foreach ($scenario as $name => $fn) {
    test($name, $fn);
}

test('every BYOB key fits the disk column; one key per bucket', function () use ($storedDisks) {
    $disks = $storedDisks();
    foreach ($disks as $d) {
        ok(strlen($d) <= 64, "{$d} exceeds the disk column");
    }
    eq(3, count($disks), 'local + bucket-a + bucket-b');
});

test('a BYOB disk name in the byob: namespace is refused', function () {
    $dm = new DiskManager([]);
    try {
        $dm->registerByobDisk('byob:' . str_repeat('0', 40), fx_byob_bucket('x'));
        throw new \RuntimeException('accepted');
    } catch (ApiException $e) {
        eq('byob_disk_name_reserved', $e->getErrorCode());
    }
});

test('storageKey is idempotent and long names still fit the column', function () {
    $dm = new DiskManager([]);
    $long = str_repeat('n', 200);
    $dm->registerByobDisk($long, fx_byob_bucket('long'));
    $k = $dm->storageKey($long);
    eq(45, strlen($k));
    eq($k, $dm->storageKey($k));
    eq('local', $dm->storageKey('local'), 'a name that is not BYOB maps to itself');
});

test('a handler that has not opted in keeps names (no split keying on a newer core)', function () {
    $dm = new DiskManager([]);
    $dm->registerByobDisk('tenant', fx_byob_bucket('legacy'));
    $legacy = new class ($dm) {
        use MetadataRowLogic;
        private DiskManager $diskManager;
        public function __construct(DiskManager $dm) { $this->diskManager = $dm; }
        public function key(string $d): string { return $this->rowDisk($d); }
    };
    eq('tenant', $legacy->key('tenant'));
});

// --- the rule that keeps it this way ------------------------------------------------
test('every public disk method of an opted-in handler converts with rowDisk() first', function () {
    $root = dirname(__DIR__, 4) . '/packages';
    $files = [
        $root . '/core/api/Db/DbMetadataHandler.php',
        $root . '/core/api/Db/MetadataRowLogic.php',
        $root . '/laravel/src/LaravelDbMetadataHandler.php',
        $root . '/wordpress/includes/FluxFilesDbMetadataHandler.php',
    ];
    $skip = ['countChildren', 'syncToS3Tags', 'readAuditArchive']; // filesystem-only / no-op
    $optedIn = 0;
    foreach ($files as $f) {
        if (!is_file($f)) {
            continue; // a split checkout without the adapters
        }
        $src = file_get_contents($f);
        $isTrait = str_ends_with($f, 'MetadataRowLogic.php');
        if (!$isTrait && !preg_match('/function storageKeyedRows\(\): bool\s*\{\s*return true;/', $src)) {
            continue; // not converted yet: the trait keeps it on names (test above)
        }
        $optedIn += $isTrait ? 0 : 1;
        preg_match_all('/    public function (\w+)\(string \$(disk|srcDisk)\b[^)]*\)[^{;]*\{\n\s*([^\n]*)/', $src, $m, PREG_SET_ORDER);
        ok($m !== [], basename($f) . ': no disk methods found');
        foreach ($m as [$all, $name, $param, $first]) {
            if (in_array($name, $skip, true)) {
                continue;
            }
            ok(str_starts_with($first, "\${$param} = \$this->rowDisk(\${$param});"), basename($f) . "::{$name}() must start with \${$param} = \$this->rowDisk(\${$param});");
        }
        ok(preg_match('/\$this->diskManager->(?!storageKey\()\w+\(\$(disk|srcDisk|dstDisk)\b/', $src) !== 1, basename($f) . ': a DiskManager call takes a row key; wrap it in publicDisk()');
    }
    ok($optedIn >= 1, 'the core handler must opt in');
});

echo "\n  {$passed} passed, {$failed} failed\n\n";
exit($failed > 0 ? 1 : 0);
