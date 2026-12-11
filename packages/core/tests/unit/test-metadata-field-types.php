<?php

/**
 * Metadata text fields (title, alt_text, caption, tags) are text.
 *
 * PUT /metadata used to store whatever JSON type it got, so `"tags": ["a","b"]`
 * landed as an array and every later search on that disk hit "Array to string
 * conversion" (a warning in the response, a 500 on Laravel, a 400 on WordPress).
 * Covers the write check (MetadataFields::fromInput, the DB import) and the read
 * side over values stored before it: the JSON and SQLite backends must search a
 * bad row without a warning.
 *
 * Usage:
 *   php tests/unit/test-metadata-field-types.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use FluxFiles\ApiException;
use FluxFiles\Db\Connection;
use FluxFiles\Db\DbMetadataHandler;
use FluxFiles\Db\MetadataImporter;
use FluxFiles\Db\MigrationRunner;
use FluxFiles\DiskManager;
use FluxFiles\MetadataFields;
use FluxFiles\StorageMetadataHandler;

$passed = 0;
$failed = 0;

function test(string $name, callable $fn): void
{
    global $passed, $failed;
    // Any warning/notice (e.g. "Array to string conversion") fails the test.
    set_error_handler(static function (int $no, string $msg, string $file, int $line): bool {
        throw new \ErrorException($msg, 0, $no, $file, $line);
    });
    try {
        $fn();
        echo "  \033[32mPASS\033[0m {$name}\n";
        $passed++;
    } catch (\Throwable $e) {
        echo "  \033[31mFAIL\033[0m {$name}: " . get_class($e) . ': ' . $e->getMessage() . "\n";
        $failed++;
    } finally {
        restore_error_handler();
    }
}

function check(bool $cond, string $msg): void
{
    if (!$cond) {
        throw new \RuntimeException($msg);
    }
}

function expect422(array $body, string $field): void
{
    try {
        MetadataFields::fromInput($body);
    } catch (ApiException $e) {
        check($e->getHttpCode() === 422, 'expected 422, got ' . $e->getHttpCode());
        check($e->getErrorCode() === 'invalid_metadata', 'expected invalid_metadata, got ' . $e->getErrorCode());
        check(($e->getErrorParams()['field'] ?? null) === $field, 'expected field ' . $field);
        return;
    }
    throw new \RuntimeException('accepted ' . json_encode($body));
}

function rrmdir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) {
        $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
    }
    rmdir($dir);
}

echo "\nMetadata field types\n\n";

// --- write side -----------------------------------------------------------

test('strings and null pass through; absent fields are null', function () {
    $out = MetadataFields::fromInput(['title' => 'T', 'alt_text' => '', 'caption' => null]);
    check($out === ['title' => 'T', 'alt_text' => '', 'caption' => null, 'tags' => null], json_encode($out));
});

test('tags as a list of strings is joined like the UI (", ")', function () {
    $out = MetadataFields::fromInput(['tags' => ['a', ' b ', '', 'c d']]);
    check($out['tags'] === 'a, b, c d', 'got ' . json_encode($out['tags']));
    check(MetadataFields::fromInput(['tags' => []])['tags'] === '', 'empty list should clear tags');
});

test('a number, bool, object or list in a text field is 422 invalid_metadata', function () {
    expect422(['title' => 5], 'title');
    expect422(['alt_text' => true], 'alt_text');
    expect422(['caption' => ['x']], 'caption');
    expect422(['tags' => ['k' => 'v']], 'tags');
    expect422(['tags' => ['a', 1]], 'tags');
    expect422(['tags' => [['nested']]], 'tags');
    expect422(['tags' => 1.5], 'tags');
});

// --- JSON backend over a pre-seeded bad index + sidecar ---------------------

$root = sys_get_temp_dir() . '/ff_test_meta_types_' . bin2hex(random_bytes(4));
mkdir($root . '/_fluxfiles/meta/docs', 0755, true);
mkdir($root . '/docs', 0755, true);
file_put_contents($root . '/docs/bad.txt', 'x');
file_put_contents($root . '/docs/good.txt', 'x');
$bad = ['title' => 42, 'alt_text' => ['nested' => ['deep']], 'caption' => false, 'tags' => ['alpha', 'beta']];
file_put_contents($root . '/_fluxfiles/index.json', json_encode([
    'docs/bad.txt' => $bad,
    'docs/good.txt' => ['title' => 'alpha good', 'tags' => 'alpha'],
]));
file_put_contents($root . '/_fluxfiles/meta/docs/bad.txt.json', json_encode($bad));

$dm = new DiskManager(['local' => ['driver' => 'local', 'root' => $root]]);
$json = new StorageMetadataHandler($dm);

test('json: search over a stored tags array returns hits, no warning', function () use ($json) {
    $rows = $json->search('local', 'alpha');
    $keys = array_column($rows, 'file_key');
    sort($keys);
    check($keys === ['docs/bad.txt', 'docs/good.txt'], 'hits: ' . json_encode($keys));
    foreach ($rows as $row) {
        check(is_string($row['tags']), 'tags not text in ' . $row['file_key']);
    }
    $badRow = array_values(array_filter($rows, fn ($r) => $r['file_key'] === 'docs/bad.txt'))[0];
    check($badRow['tags'] === 'alpha, beta', 'tags: ' . json_encode($badRow['tags']));
    check($badRow['tags_hl'] === '<mark>alpha</mark>, beta', 'tags_hl: ' . json_encode($badRow['tags_hl']));
    check($badRow['title'] === '42', 'number cast to text');
});

test('json: a number stored in title is searchable', function () use ($json) {
    check(array_column($json->search('local', '42'), 'file_key') === ['docs/bad.txt'], 'number title not found');
});

test('json: get() and getBulk() hand back text', function () use ($json) {
    $one = $json->get('local', 'docs/bad.txt');
    check($one['tags'] === 'alpha, beta' && $one['alt_text'] === '' && $one['caption'] === '', 'get: ' . json_encode($one));
    $bulk = $json->getBulk('local', ['docs/bad.txt']);
    check($bulk['docs/bad.txt']['tags'] === 'alpha, beta', 'getBulk: ' . json_encode($bulk));
});

test('json: save() with an array from another caller stores text', function () use ($json) {
    $json->save('local', 'docs/good.txt', ['tags' => ['x', 'y']]);
    check($json->get('local', 'docs/good.txt')['tags'] === 'x, y', 'save did not coerce');
    check(array_column($json->search('local', 'x, y'), 'file_key') === ['docs/good.txt'], 'index did not coerce');
});

rrmdir($root);

// --- SQLite backend --------------------------------------------------------

if (!extension_loaded('pdo_sqlite')) {
    echo "  SKIP sqlite: pdo_sqlite not loaded\n";
} else {
    $dbRoot = sys_get_temp_dir() . '/ff_test_meta_types_db_' . bin2hex(random_bytes(4));
    mkdir($dbRoot, 0755, true);
    $conn = new Connection('sqlite::memory:');
    (new MigrationRunner($conn))->migrate(__DIR__ . '/../../db/migrations');
    $dbDm = new DiskManager(['local' => ['driver' => 'local', 'root' => $dbRoot]]);
    $db = new DbMetadataHandler($conn, $dbDm);

    test('sqlite: save() with a tags array stores text, not "Array"', function () use ($db) {
        $db->save('local', 'a.txt', ['title' => 'gamma', 'tags' => ['alpha', 'beta']]);
        check($db->get('local', 'a.txt')['tags'] === 'alpha, beta', json_encode($db->get('local', 'a.txt')));
    });

    test('sqlite: a pre-seeded numeric row is searchable, no TypeError', function () use ($db, $conn) {
        // SQLite keeps an integer's type, so the column comes back as int.
        $conn->pdo()->exec("INSERT INTO file_metadata (disk, path, path_hash, title, tags) VALUES ('local', 'n.txt', '"
            . hash('sha256', 'n.txt') . "', 777, 777)");
        $rows = $db->search('local', '777');
        check(array_column($rows, 'file_key') === ['n.txt'], 'hits: ' . json_encode($rows));
        check($rows[0]['title_hl'] === '<mark>777</mark>', 'title_hl: ' . json_encode($rows[0]['title_hl']));
    });

    test('sqlite: import normalises a tags list and refuses an object', function () use ($conn, $db) {
        $importer = new MetadataImporter($conn);
        $allow = fn (string $p): bool => true;
        $ok = $importer->import('local', [['path' => 'i.txt', 'title' => 'i', 'tags' => ['one', 'two']]], $allow);
        check($ok['imported'] === 1 && $db->get('local', 'i.txt')['tags'] === 'one, two', json_encode($ok));
        $bad = $importer->import('local', [['path' => 'j.txt', 'title' => 'fine'], ['path' => 'k.txt', 'tags' => ['k' => 'v']]], $allow);
        check($bad['imported'] === 0, 'bad batch imported');
        check($bad['errors'] === [['row' => 1, 'error' => 'invalid_metadata', 'field' => 'tags']], json_encode($bad['errors']));
        check($db->get('local', 'j.txt') === null, 'rejected batch wrote a row');
        $bad = $importer->import('local', [['path' => 'l.txt', 'size' => [1]]], $allow);
        check(($bad['errors'][0]['field'] ?? null) === 'size', 'non-scalar size accepted');
    });

    rrmdir($dbRoot);
}

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
