<?php

/**
 * MetadataRepositoryInterface::save() is a partial update on every backend: a
 * field that is absent or null keeps its stored value, '' clears it. The JSON
 * sidecar and S3 header paths used to blank whatever a PUT /metadata omitted.
 *
 * Usage:
 *   php tests/unit/test-metadata-partial-update.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../../embed.php';

use Aws\CommandInterface;
use Aws\Result;
use Aws\S3\Exception\S3Exception;
use FluxFiles\Db\Connection;
use FluxFiles\Db\DbMetadataHandler;
use FluxFiles\Db\MigrationRunner;
use FluxFiles\DiskManager;
use FluxFiles\MetadataFields;
use FluxFiles\StorageMetadataHandler;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;

$passed = 0;
$failed = 0;

function test(string $name, callable $fn): void
{
    global $passed, $failed;
    try {
        $fn();
        echo "  PASS {$name}\n";
        $passed++;
    } catch (\Throwable $e) {
        echo "  FAIL {$name}: {$e->getMessage()}\n";
        $failed++;
    }
}

function assertEqual($expected, $actual, string $msg = ''): void
{
    if ($expected !== $actual) {
        throw new \RuntimeException($msg . ' expected ' . json_encode($expected) . ' but got ' . json_encode($actual));
    }
}

$root = sys_get_temp_dir() . '/ff-meta-partial-' . bin2hex(random_bytes(6));
mkdir($root . '/local', 0775, true);

$local = new DiskManager(['local' => ['driver' => 'local', 'root' => $root . '/local', 'url' => '/storage']]);
$conn = new Connection('sqlite:' . $root . '/meta.sqlite3');
(new MigrationRunner($conn))->migrate(__DIR__ . '/../../db/migrations');

// An in-memory bucket: user metadata lives in the object's headers.
$s3 = new DiskManager(['s3' => ['driver' => 's3', 'bucket' => 'b', 'region' => 'us-east-1', 'key' => 'k', 'secret' => 's']]);
$bucket = [];
$headStatus = null; // set to make HeadObject fail with that status
$s3->s3Client('s3')->getHandlerList()->setHandler(
    function (CommandInterface $cmd, RequestInterface $req) use (&$bucket, &$headStatus) {
        $k = (string) ($cmd['Key'] ?? '');
        $missing = fn () => Create::rejectionFor(new S3Exception('missing', $cmd, ['response' => new Response(404), 'code' => 'NoSuchKey']));
        switch ($cmd->getName()) {
            case 'PutObject':
                $bucket[$k] = ['body' => (string) $cmd['Body'], 'meta' => $cmd['Metadata'] ?? []];
                return Create::promiseFor(new Result([]));
            case 'CopyObject':
                $src = rawurldecode(substr((string) $cmd['CopySource'], strlen('b/')));
                $bucket[$k] = ['body' => $bucket[$src]['body'], 'meta' => $cmd['Metadata'] ?? $bucket[$src]['meta']];
                return Create::promiseFor(new Result([]));
            case 'HeadObject':
                if ($headStatus !== null) {
                    return Create::rejectionFor(new S3Exception('down', $cmd, ['response' => new Response($headStatus), 'code' => 'SlowDown']));
                }
                return isset($bucket[$k])
                    ? Create::promiseFor(new Result(['ContentLength' => strlen($bucket[$k]['body']), 'Metadata' => $bucket[$k]['meta']]))
                    : $missing();
            case 'GetObject':
                return isset($bucket[$k])
                    ? Create::promiseFor(new Result(['Body' => \GuzzleHttp\Psr7\Utils::streamFor($bucket[$k]['body'])]))
                    : $missing();
            default:
                return Create::promiseFor(new Result(['KeyCount' => 0]));
        }
    }
);
$bucket['a.jpg'] = ['body' => 'x', 'meta' => []];

$backends = [
    'json' => [new StorageMetadataHandler($local), 'local'],
    'db'   => [new DbMetadataHandler($conn, $local), 'local'],
    's3'   => [new StorageMetadataHandler($s3), 's3'],
];

$all = ['title' => 'T', 'alt_text' => 'A', 'caption' => 'C', 'tags' => 'x, y'];
// What the listing/search index holds and what GET /metadata reads must agree.
$check = static function ($repo, string $disk, array $expected, string $label): void {
    $sources = ['get' => $repo->get($disk, 'a.jpg'), 'index' => $repo->getBulk($disk, ['a.jpg'])['a.jpg']];
    foreach ($sources as $source => $row) {
        foreach ($expected as $field => $value) {
            assertEqual($value, $row[$field] ?? null, "{$label} {$source}.{$field}");
        }
    }
};

foreach ($backends as $name => [$repo, $disk]) {
    echo "\n{$name}\n";
    $repo->save($disk, 'a.jpg', ['uploaded_by' => 'alice', 'size' => 1, 'modified' => 100, 'created' => 100, 'mime' => 'image/jpeg']);
    $repo->saveHash($disk, 'a.jpg', 'h1');

    test("{$name}: each single-field save keeps the other three", function () use ($repo, $disk, $all, $check) {
        $expected = $all;
        $repo->save($disk, 'a.jpg', $all);
        foreach (MetadataFields::TEXT as $field) {
            $expected[$field] = "new {$field}";
            $repo->save($disk, 'a.jpg', [$field => $expected[$field]]);
            $check($repo, $disk, $expected, "after {$field}");
        }
    });

    test("{$name}: null (what fromInput() gives for an omitted field) keeps", function () use ($repo, $disk, $all, $check) {
        $repo->save($disk, 'a.jpg', $all);
        $repo->save($disk, 'a.jpg', MetadataFields::fromInput(['title' => 'T2']));
        $check($repo, $disk, ['title' => 'T2'] + $all, 'partial');
        $repo->save($disk, 'a.jpg', MetadataFields::fromInput([]) + ['uploaded_by' => null]);
        $check($repo, $disk, ['title' => 'T2', 'uploaded_by' => 'alice'] + $all, 'all null');
    });

    test("{$name}: '' and an empty tag list clear, and only that field", function () use ($repo, $disk, $all, $check) {
        foreach (MetadataFields::TEXT as $field) {
            $repo->save($disk, 'a.jpg', $all);
            $repo->save($disk, 'a.jpg', [$field => '']);
            $check($repo, $disk, array_merge($all, [$field => '']), "clear {$field}");
        }
        $repo->save($disk, 'a.jpg', $all);
        $repo->save($disk, 'a.jpg', MetadataFields::fromInput(['tags' => []]));
        $check($repo, $disk, array_merge($all, ['tags' => '']), 'empty list');
    });

    test("{$name}: clearing the title alone leaves the rest", function () use ($repo, $disk, $all, $check) {
        $repo->save($disk, 'a.jpg', $all);
        $repo->save($disk, 'a.jpg', MetadataFields::fromInput(['title' => '']));
        $check($repo, $disk, array_merge($all, ['title' => '']), 'title only');
    });

    test("{$name}: owner and file facts survive a text edit", function () use ($repo, $disk) {
        $repo->save($disk, 'a.jpg', MetadataFields::fromInput(['caption' => 'z']));
        $row = $repo->getBulk($disk, ['a.jpg'])['a.jpg'];
        assertEqual('alice', $row['uploaded_by'] ?? null, 'owner');
        assertEqual('image/jpeg', $row['mime'] ?? null, 'mime');
        assertEqual(1, (int) ($row['size'] ?? 0), 'size');
        assertEqual(true, $repo->findByHash($disk, 'h1') !== null, 'hash');
    });
}

echo "\ns3 headers\n";
[$repo] = $backends['s3'];
$long = str_repeat("\u{1EA2}", 600); // 3 bytes each: 1024 falls inside a character
$cut = str_repeat("\u{1EA2}", 341);
$repo->save('s3', 'a.jpg', ['title' => $long, 'alt_text' => 'A', 'caption' => 'C', 'tags' => 't', 'uploaded_by' => 'alice']);

test('s3: a long value is cut between characters and GET stays valid JSON', function () use ($repo, $cut) {
    $got = $repo->get('s3', 'a.jpg');
    assertEqual($cut, $got['title'], 'title');
    assertEqual(true, json_encode($got) !== false, 'encodes');
});

test('s3: a partial save keeps the full value in the index', function () use ($repo, $long) {
    $repo->save('s3', 'a.jpg', MetadataFields::fromInput(['caption' => 'C2']));
    $row = $repo->getBulk('s3', ['a.jpg'])['a.jpg'];
    assertEqual($long, $row['title'], 'index title');
    assertEqual('C2', $row['caption'], 'index caption');
});

test('s3: the header wins over an index value it was not cut from', function () use ($repo, &$bucket) {
    $bucket['a.jpg']['meta']['fm-title'] = 'changed outside';
    $repo->save('s3', 'a.jpg', ['caption' => 'C3']);
    assertEqual('changed outside', $repo->getBulk('s3', ['a.jpg'])['a.jpg']['title'], 'index title');
});

test('s3: a header already cut inside a character reads without it', function () use ($repo, &$bucket, $long, $cut) {
    $bucket['a.jpg']['meta']['fm-title'] = substr($long, 0, 1024);
    $bucket['a.jpg']['meta']['fm-caption'] = "bad \xff byte";
    $got = $repo->get('s3', 'a.jpg');
    assertEqual($cut, $got['title'], 'title');
    assertEqual('bad ? byte', $got['caption'], 'caption');
    assertEqual(true, json_encode($got) !== false, 'encodes');
});

test('s3: a failed HEAD (not 404) fails the save and writes nothing', function () use ($repo, &$bucket, &$headStatus) {
    $before = $bucket;
    $headStatus = 503;
    $threw = false;
    try {
        $repo->save('s3', 'a.jpg', ['title' => 'new']);
    } catch (\Aws\Exception\AwsException $e) {
        $threw = true;
    } finally {
        $headStatus = null;
    }
    assertEqual(true, $threw, 'threw');
    assertEqual($before, $bucket, 'bucket unchanged');
});

$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($it as $file) {
    $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
}
rmdir($root);

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed ? 1 : 0);
