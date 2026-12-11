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

$_ENV['FLUXFILES_DB_S3_BREADCRUMB'] = 'false'; // no S3 calls: these buckets don't exist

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

function bucket(string $name): array
{
    return ['driver' => 's3', 'bucket' => $name, 'region' => 'us-east-1', 'endpoint' => 'https://s3.example.test',
        'key' => 'AKIA' . $name, 'secret' => 'secret-' . $name];
}

/** One request: an operator disk plus the token's BYOB disks, and its own handler. */
function request(Connection $conn, array $byob): DbMetadataHandler
{
    $dm = new DiskManager(['local' => ['driver' => 'local', 'root' => sys_get_temp_dir()]]);
    foreach ($byob as $name => $cfg) {
        $dm->registerByobDisk($name, $cfg);
    }
    return new DbMetadataHandler($conn, $dm);
}

/** @return list<string> every `disk` value stored in any metadata table */
function storedDisks(Connection $conn): array
{
    $out = [];
    foreach (['file_metadata', 'directories', 'trash', 'audit_log', 'audit_chain_head', 'legal_holds'] as $t) {
        foreach ($conn->pdo()->query("SELECT DISTINCT disk FROM {$t}")->fetchAll(\PDO::FETCH_COLUMN) as $d) {
            $out[$d] = true;
        }
    }
    return array_keys($out);
}

/** Exercise every write path of the handler on one disk. */
function populate(DbMetadataHandler $h, string $disk, string $tag): void
{
    $h->save($disk, 'docs/photo.jpg', ['title' => "secret {$tag}", 'uploaded_by' => "owner-{$tag}", 'size' => 10]);
    $h->indexFile($disk, 'docs/other.txt', ['size' => 3, 'uploaded_by' => "owner-{$tag}"]);
    $h->saveHash($disk, 'docs/photo.jpg', str_repeat($tag === 'A' ? 'a' : 'b', 64));
    $h->trackParents($disk, 'docs/deep/file.txt');
    $h->addTrash($disk, "trash-{$tag}", ['original_key' => "gone-{$tag}.txt", 'disk' => $disk, 'basename' => "gone-{$tag}.txt",
        'size' => 1, 'deleted_at' => 1, 'deleted_by' => "owner-{$tag}"]);
    $h->addHold($disk, "hold-{$tag}", ['path' => 'docs/photo.jpg', 'placed_by' => 'admin', 'placed_at' => 1]);
    $h->audit($disk, 'upload', ['user_id' => "owner-{$tag}", 'file_key' => 'docs/photo.jpg']);
}

echo "\n\033[36mDB backend: BYOB rows keyed by storage location\033[0m\n\n";

$a = request($conn, ['tenant' => bucket('bucket-a')]);
$b = request($conn, ['tenant' => bucket('bucket-b')]);
populate($a, 'tenant', 'A');

test('same disk name, different bucket: B sees none of A\'s metadata', function () use ($b) {
    eq(null, $b->get('tenant', 'docs/photo.jpg'), 'get');
    eq([], array_filter($b->getBulk('tenant', ['docs/photo.jpg', 'docs/other.txt'])), 'getBulk');
    eq([], $b->search('tenant', 'secret'), 'search');
    eq([], $b->searchFolders('tenant', 'deep'), 'searchFolders');
    eq(null, $b->findByHash('tenant', str_repeat('a', 64)), 'findByHash');
    eq([], $b->dirsCreated('tenant'), 'dirsCreated');
});

test('… nor A\'s trash, legal holds or audit log', function () use ($b) {
    eq([], $b->allTrash('tenant'), 'allTrash');
    eq(null, $b->getTrash('tenant', 'trash-A'), 'getTrash');
    eq([], $b->allHolds('tenant'), 'allHolds');
    eq(0, $b->countActiveHolds('tenant'), 'countActiveHolds');
    eq(null, $b->holdBlocking('tenant', 'docs/photo.jpg'), 'A\'s hold must not block B\'s file of the same path');
    eq([], $b->readAudit('tenant'), 'readAudit');
});

test('B\'s writes land in its own rows; A\'s are untouched', function () use ($a, $b) {
    populate($b, 'tenant', 'B');
    eq('secret A', $a->get('tenant', 'docs/photo.jpg')['title'] ?? null, 'A keeps its title');
    eq('secret B', $b->get('tenant', 'docs/photo.jpg')['title'] ?? null, 'B has its own');
    eq(['trash-A'], array_keys($a->allTrash('tenant')), 'A trash');
    eq(['trash-B'], array_keys($b->allTrash('tenant')), 'B trash');
    eq(1, count($a->readAudit('tenant')), 'A audit');
    $b->deleteChildren('tenant', 'docs');
    $b->deleteDirPrefix('tenant', 'docs');
    eq('secret A', $a->get('tenant', 'docs/photo.jpg')['title'] ?? null, 'B deleting its tree leaves A\'s rows');
});

test('the same bucket under another name shares the rows (metadata lives with the bytes)', function () use ($conn) {
    $c = request($conn, ['renamed' => bucket('bucket-a')]);
    eq('secret A', $c->get('renamed', 'docs/photo.jpg')['title'] ?? null);
});

test('credentials are not part of the key (a rotated secret keeps the rows)', function () use ($conn) {
    $rotated = bucket('bucket-a');
    $rotated['secret'] = 'rotated';
    $rotated['key'] = 'AKIArotated';
    $d = request($conn, ['tenant' => $rotated]);
    eq('secret A', $d->get('tenant', 'docs/photo.jpg')['title'] ?? null);
});

test('no row is stored under the bare BYOB name; keys are byob:<40 hex>', function () use ($conn) {
    $disks = storedDisks($conn);
    ok(!in_array('tenant', $disks, true), 'a row keyed by the bare name "tenant"');
    foreach ($disks as $d) {
        ok($d === 'local' || preg_match('/^byob:[0-9a-f]{40}$/', $d) === 1, "unexpected disk key {$d}");
        ok(strlen($d) <= 64, "{$d} exceeds the disk column");
    }
    eq(2, count($disks), 'one key per bucket');
});

test('a caller still sees its own disk name in trash, hold and audit entries', function () use ($a) {
    eq('tenant', $a->getTrash('tenant', 'trash-A')['disk'] ?? null, 'trash');
    eq('tenant', $a->getHold('tenant', 'hold-A')['disk'] ?? null, 'hold');
    eq('tenant', $a->readAudit('tenant')[0]['disk'] ?? null, 'audit');
});

test('an operator disk keeps its name as the key (existing rows stay valid)', function () use ($conn, $a) {
    $a->save('local', 'x.txt', ['title' => 'op']);
    eq(1, (int) $conn->pdo()->query("SELECT COUNT(*) FROM file_metadata WHERE disk = 'local'")->fetchColumn());
    eq('op', $a->get('local', 'x.txt')['title'] ?? null);
});

test('copyIndexEntry converts both sides', function () use ($a, $conn) {
    $a->copyIndexEntry('tenant', 'docs/photo.jpg', 'local', 'copied.jpg');
    eq('secret A', $a->get('local', 'copied.jpg')['title'] ?? null);
    $a->copyIndexEntry('local', 'x.txt', 'tenant', 'from-local.txt');
    eq('op', $a->get('tenant', 'from-local.txt')['title'] ?? null);
    ok(!in_array('tenant', storedDisks($conn), true), 'no bare-name row after the copies');
});

test('a BYOB disk name in the byob: namespace is refused', function () {
    $dm = new DiskManager([]);
    try {
        $dm->registerByobDisk('byob:' . str_repeat('0', 40), bucket('x'));
        throw new \RuntimeException('accepted');
    } catch (ApiException $e) {
        eq('byob_disk_name_reserved', $e->getErrorCode());
    }
});

test('storageKey is idempotent and long names still fit the column', function () {
    $dm = new DiskManager([]);
    $long = str_repeat('n', 200);
    $dm->registerByobDisk($long, bucket('long'));
    $k = $dm->storageKey($long);
    eq(45, strlen($k));
    eq($k, $dm->storageKey($k));
    eq('local', $dm->storageKey('local'), 'a name that is not BYOB maps to itself');
});

test('a handler that has not opted in keeps names (no split keying on a newer core)', function () {
    $dm = new DiskManager([]);
    $dm->registerByobDisk('tenant', bucket('legacy'));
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
