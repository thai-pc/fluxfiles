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
use FluxFiles\Claims;
use FluxFiles\FileManager;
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
$failHead = 0;      // make only the Nth HeadObject from now fail (400: the SDK does not retry it)
$heads = 0;
$listDenied = false;
$indexReads = 0; // GETs of the disk-wide index
$listResult = null; // set to answer a listing with exactly this
$missingStatus = 404; // what HeadObject answers for a key that does not exist
$s3->s3Client('s3')->getHandlerList()->setHandler(
    function (CommandInterface $cmd, RequestInterface $req) use (&$bucket, &$headStatus, &$failHead, &$heads, &$listDenied, &$missingStatus, &$listResult, &$indexReads) {
        $k = (string) ($cmd['Key'] ?? '');
        $missing = fn () => Create::rejectionFor(new S3Exception('missing', $cmd, ['response' => new Response(404), 'code' => 'NoSuchKey']));
        switch ($cmd->getName()) {
            case 'PutObject':
                $bucket[$k] = ['body' => (string) $cmd['Body'], 'meta' => $cmd['Metadata'] ?? []];
                return Create::promiseFor(new Result([]));
            case 'CopyObject':
                $src = rawurldecode((string) preg_replace('#^/?b/#', '', (string) $cmd['CopySource']));
                if (!isset($bucket[$src])) {
                    return $missing();
                }
                $replace = ($cmd['MetadataDirective'] ?? '') === 'REPLACE';
                $bucket[$k] = ['body' => $bucket[$src]['body'], 'meta' => $replace ? ($cmd['Metadata'] ?? []) : $bucket[$src]['meta']];
                return Create::promiseFor(new Result([]));
            case 'HeadObject':
                if ($failHead > 0 && ++$heads === $failHead) {
                    return Create::rejectionFor(new S3Exception('down', $cmd, ['response' => new Response(400), 'code' => 'BadRequest']));
                }
                if ($headStatus !== null) {
                    return Create::rejectionFor(new S3Exception('down', $cmd, ['response' => new Response($headStatus), 'code' => 'SlowDown']));
                }
                return isset($bucket[$k])
                    ? Create::promiseFor(new Result(['ContentLength' => strlen($bucket[$k]['body']), 'Metadata' => $bucket[$k]['meta']]))
                    : ($missingStatus === 404 ? $missing() : Create::rejectionFor(new S3Exception('denied', $cmd, ['response' => new Response($missingStatus), 'code' => 'Forbidden'])));
            case 'GetObject':
                $indexReads += $k === '_fluxfiles/index.json' ? 1 : 0;
                return isset($bucket[$k])
                    ? Create::promiseFor(new Result(['Body' => \GuzzleHttp\Psr7\Utils::streamFor($bucket[$k]['body'])]))
                    : $missing();
            case 'DeleteObject':
                unset($bucket[$k]);
                return Create::promiseFor(new Result([]));
            case 'DeleteObjects':   // the batch call a folder move ends with
                foreach (($cmd['Delete']['Objects'] ?? []) as $o) {
                    unset($bucket[(string) $o['Key']]);
                }
                return Create::promiseFor(new Result([]));
            case 'ListObjects':
            case 'ListObjectsV2':
                if ($listDenied) {
                    return Create::rejectionFor(new S3Exception('denied', $cmd, ['response' => new Response(403), 'code' => 'AccessDenied']));
                }
                if ($listResult !== null) {
                    return Create::promiseFor(new Result($listResult));
                }
                $found = array_values(array_filter(array_keys($bucket), fn ($key) => str_starts_with((string) $key, (string) ($cmd['Prefix'] ?? ''))));
                // No `Contents` key at all when empty, like S3: flysystem tests for it.
                return Create::promiseFor(new Result($found === [] ? ['KeyCount' => 0] : [
                    'KeyCount' => count($found),
                    'Contents' => array_map(fn ($key) => ['Key' => (string) $key, 'Size' => strlen($bucket[$key]['body']), 'LastModified' => new \DateTimeImmutable()], $found),
                ]));
            default:
                return Create::promiseFor(new Result([]));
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

// What a header value stands for.
$header = static fn (string $v): string => str_starts_with($v, 'fm64:') ? (string) base64_decode(substr($v, 5)) : $v;
$metaBytes = static fn (array $meta): int => array_sum(array_map(fn ($k, $v) => strlen($k) + strlen($v), array_keys($meta), $meta));

test('s3: a long value is cut between characters, flagged and read whole', function () use ($repo, &$bucket, $long, $header, $metaBytes) {
    $meta = $bucket['a.jpg']['meta'];
    assertEqual('title', $meta['fm-cut'] ?? null, 'flag');
    assertEqual(str_repeat("\u{1EA2}", 341), $header($meta['fm-title']), 'header');
    assertEqual(true, $metaBytes($meta) <= 2048, 'size');
    assertEqual($long, $repo->get('s3', 'a.jpg')['title'], 'title');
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

// AWS and LocalStack hand a non-ASCII header back as an RFC 2047 encoded word of
// the bytes read as Latin-1, i.e. double-encoded.
$word = static fn (string $v): string => '=?UTF-8?B?' . base64_encode(mb_convert_encoding($v, 'UTF-8', 'ISO-8859-1')) . '?=';

// The DB of the index is rebuilt from nothing: the header's part is still valid text.
test('s3: a cut value without an index entry reads as the header holds it', function () use ($s3, $repo, &$bucket, $long) {
    $repo->save('s3', 'a.jpg', ['title' => $long]);
    $index = $bucket['_fluxfiles/index.json'];
    unset($bucket['_fluxfiles/index.json']);
    try {
        $got = (new StorageMetadataHandler($s3))->get('s3', 'a.jpg');
        assertEqual(str_repeat("\u{1EA2}", 341), $got['title'], 'title');
    } finally {
        $bucket['_fluxfiles/index.json'] = $index;
    }
});

test('s3: every field is written as plain ASCII and reads back exactly', function () use ($repo, &$bucket, $metaBytes) {
    foreach ([
        "Ti\u{1EBF}ng Vi\u{1EC7}t", "a \u{1F600} b", '=?UTF-8?Q?abc?=', 'x =?UTF-8?B?aGVsbG8=?= y',
        'fm64:aGVsbG8=', 'b64:x', '  padded  ', "line\nbreak", "tab\there", '100% %41 +', 'plain',
    ] as $value) {
        $fields = ['title' => $value, 'alt_text' => $value, 'caption' => $value, 'tags' => $value];
        $repo->save('s3', 'a.jpg', $fields);
        foreach ($bucket['a.jpg']['meta'] as $name => $sent) {
            assertEqual(1, preg_match('/^[\x20-\x7E]*$/D', $sent), "{$name} ASCII for " . json_encode($value));
            assertEqual(false, str_contains($sent, '=?'), "{$name} has no encoded word for " . json_encode($value));
        }
        foreach ([$repo->get('s3', 'a.jpg'), $repo->getBulk('s3', ['a.jpg'])['a.jpg']] as $got) {
            assertEqual($fields, array_intersect_key($got, $fields), json_encode($value));
        }
    }
    assertEqual('plain', $bucket['a.jpg']['meta']['fm-title'], 'printable ASCII travels as it is');
});

test('s3: long fields share the 2 KB, short ones stay whole', function () use ($repo, &$bucket, $header, $metaBytes) {
    $fields = [
        'title' => str_repeat("\u{1EBF}", 1000), 'alt_text' => str_repeat('a', 3000),
        'caption' => str_repeat('word ', 600), 'tags' => "ng\u{1EAF}n",
    ];
    $repo->save('s3', 'a.jpg', $fields + ['uploaded_by' => str_repeat('u', 1000)]);
    $meta = $bucket['a.jpg']['meta'];
    assertEqual(true, $metaBytes($meta) <= 2048, 'size ' . $metaBytes($meta));
    assertEqual('title,alt,caption', $meta['fm-cut'], 'flag');
    assertEqual("ng\u{1EAF}n", $header($meta['fm-tags']), 'short field');
    foreach (['title' => 'fm-title', 'alt_text' => 'fm-alt', 'caption' => 'fm-caption'] as $field => $name) {
        assertEqual(true, str_starts_with($fields[$field], $header($meta[$name])), "{$name} is a prefix");
    }
    foreach ([$repo->get('s3', 'a.jpg'), $repo->getBulk('s3', ['a.jpg'])['a.jpg']] as $got) {
        assertEqual($fields, array_intersect_key($got, $fields), 'read whole');
    }
    $repo->save('s3', 'a.jpg', ['uploaded_by' => 'alice', 'alt_text' => 'A', 'caption' => 'C', 'title' => 'T', 'tags' => 't']);
    assertEqual(false, isset($bucket['a.jpg']['meta']['fm-cut']), 'flag removed');
});

test('s3: an owner that a store would decode is stored as b64', function () {
    assertEqual('b64:' . base64_encode('=?UTF-8?Q?bob?='), StorageMetadataHandler::encodeOwnerHeader('=?UTF-8?Q?bob?='));
    assertEqual('b64:' . base64_encode("bob\n"), StorageMetadataHandler::encodeOwnerHeader("bob\n"));
});

// --- Objects written by older versions ---
// AWS and LocalStack hand a non-ASCII header back as an RFC 2047 encoded word of
// the bytes read as Latin-1, i.e. double-encoded.
$word = static fn (string $v): string => '=?UTF-8?B?' . base64_encode(mb_convert_encoding($v, 'UTF-8', 'ISO-8859-1')) . '?=';
$vi = "Ti\u{1EBF}ng Vi\u{1EC7}t";

test('s3: encoded words from old writes are decoded', function () use ($repo, &$bucket, $word, $vi) {
    foreach ([
        'double B' => [$word($vi), $vi],
        'double Q' => ['=?UTF-8?Q?caf=C3=83=C2=A9?=', "caf\u{E9}"],
        'single (browser POST, R2)' => ['=?UTF-8?Q?Ti=E1=BA=BFng_Vi=E1=BB=87t?=', $vi],
        'single Latin-1' => ['=?utf-8?q?caf=C3=A9?=', "caf\u{E9}"],
        'two words' => [$word("Ti\u{1EBF}ng ") . ' ' . $word("Vi\u{1EC7}t"), $vi],
        'cut at 1024 bytes' => [$word(substr(str_repeat("\u{1EA2}", 400), 0, 1024)), str_repeat("\u{1EA2}", 341)],
        // Never produced by a store: left alone.
        'ASCII word' => ['=?UTF-8?Q?abc?=', '=?UTF-8?Q?abc?='],
        'word in text' => ['x ' . $word($vi), 'x ' . $word($vi)],
        'broken word' => ['=?UTF-8?B?VGn', '=?UTF-8?B?VGn'],
    ] as $case => [$stored, $expected]) {
        $bucket['a.jpg']['meta'] = ['fm-title' => $stored, 'fm-uploaded-by' => 'alice'];
        assertEqual($expected, $repo->get('s3', 'a.jpg')['title'], $case);
    }
});

// An old client saved a long word back: the header holds its first 1024 bytes,
// which is no longer a word, and the index (or a trash snapshot) all of it.
test('s3: an encoded word cut by an old write is completed, then decoded', function () use ($repo, &$bucket, $word, $vi, $header) {
    $long = str_repeat("{$vi} ", 60);
    $broken = ['fm-title' => substr($word($long), 0, 1024), 'fm-uploaded-by' => 'alice'];
    $bucket['a.jpg']['meta'] = $broken;
    $repo->indexFile('s3', 'a.jpg', ['title' => $word($long)], true);
    assertEqual($long, $repo->get('s3', 'a.jpg')['title'], 'get');
    assertEqual($long, $repo->getBulk('s3', ['a.jpg'])['a.jpg']['title'], 'list');
    $repo->save('s3', 'a.jpg', ['caption' => 'c']); // the index now holds text: the header must too
    assertEqual($long, $repo->get('s3', 'a.jpg')['title'], 'after a save');
    $bucket['a.jpg']['meta'] = $broken;
    $repo->delete('s3', 'a.jpg'); // trashed: the entry is gone, the snapshot is saved back
    $repo->save('s3', 'a.jpg', ['title' => $word($long)]);
    assertEqual($long, $repo->get('s3', 'a.jpg')['title'], 'restored');
    assertEqual(true, str_starts_with($long, $header($bucket['a.jpg']['meta']['fm-title'])), 'header');
});

test('s3: a polluted index entry reads as the header text and is fixed by the next save', function () use ($repo, &$bucket, $word, $vi) {
    $bucket['a.jpg']['meta'] = ['fm-title' => $word($vi), 'fm-uploaded-by' => 'alice'];
    $repo->indexFile('s3', 'a.jpg', ['title' => $word($vi)], true);
    assertEqual($vi, $repo->getBulk('s3', ['a.jpg'])['a.jpg']['title'], 'list');
    $hits = $repo->search('s3', $vi);
    assertEqual([$vi], array_column($hits, 'title'), 'search');
    assertEqual($word($vi), json_decode($bucket['_fluxfiles/index.json']['body'], true)['a.jpg']['title'], 'reads write nothing');
    $repo->save('s3', 'a.jpg', ['caption' => 'C2']);
    assertEqual($vi, json_decode($bucket['_fluxfiles/index.json']['body'], true)['a.jpg']['title'], 'index');
});

test('s3: an encoded word saved back by an old client is stored as text', function () use ($repo, &$bucket, $word, $vi, $header) {
    $bucket['a.jpg']['meta'] = ['fm-title' => $word($vi), 'fm-uploaded-by' => 'alice'];
    $repo->save('s3', 'a.jpg', ['title' => $word($vi), 'alt_text' => 'A']);
    assertEqual($vi, $header($bucket['a.jpg']['meta']['fm-title']), 'header');
    assertEqual($vi, $repo->getBulk('s3', ['a.jpg'])['a.jpg']['title'], 'index');
    // Likewise the `fm64:` text an older core hands out after a downgrade.
    $repo->save('s3', 'a.jpg', ['title' => $bucket['a.jpg']['meta']['fm-title']]);
    assertEqual($vi, $repo->get('s3', 'a.jpg')['title'], 'fm64 echo');
});

test('s3: typed text that looks encoded is never taken for a polluted entry', function () use ($repo, $word, $vi) {
    // Over another title: the encoded form of the CURRENT title is what an old client sends back.
    $repo->save('s3', 'a.jpg', ['title' => 'other']);
    $repo->save('s3', 'a.jpg', ['title' => $word($vi)]);
    assertEqual($word($vi), $repo->get('s3', 'a.jpg')['title'], 'get');
    assertEqual($word($vi), $repo->getBulk('s3', ['a.jpg'])['a.jpg']['title'], 'list');
    $repo->save('s3', 'a.jpg', ['title' => $word($vi)]);
    assertEqual($word($vi), $repo->get('s3', 'a.jpg')['title'], 'second save');
});

// --- Edits past the cut, and reads that cannot reach the index ---
// What core 1.14.0 wrote: raw headers, each field up to 1024 bytes, no `fm-cut`.
$oldObject = static function (array $fields) use (&$bucket, $repo): void {
    $meta = ['fm-uploaded-by' => 'alice'];
    foreach (['title' => 'title', 'alt_text' => 'alt', 'caption' => 'caption', 'tags' => 'tags'] as $field => $name) {
        $meta['fm-' . $name] = mb_strcut($fields[$field] ?? '', 0, 1024, 'UTF-8');
    }
    $bucket['a.jpg'] = ['body' => 'x', 'meta' => $meta];
    $repo->indexFile('s3', 'a.jpg', $fields + ['title' => '', 'alt_text' => '', 'caption' => '', 'tags' => '', 'uploaded_by' => 'alice'], true);
};
$editor = static function (string $collision = 'rename') use ($s3, $repo): FileManager {
    $claims = new Claims('alice', ['read', 'write'], ['s3'], 'user', 50, null, 0, false);
    $claims->allowCodeEdit = true;
    $claims->uploadCollision = $collision;
    return new FileManager($s3, $claims, $repo);
};
$alt = str_repeat("\u{E2}", 362);
$caption = str_repeat("\u{E2}", 395);
test('s3: an edit past the cut reaches the headers of an object written before', function () use ($repo, &$bucket, $oldObject, $alt, $caption) {
    $oldObject(['title' => 'T', 'alt_text' => $alt, 'caption' => $caption]);
    $new = mb_substr($caption, 0, -3) . 'new';
    $repo->save('s3', 'a.jpg', ['title' => 'T', 'alt_text' => $alt, 'caption' => $new, 'tags' => '']);
    assertEqual($new, $repo->get('s3', 'a.jpg')['caption'], 'get');
    $repo->save('s3', 'a.jpg', ['title' => 'T2']);
    assertEqual($new, $repo->getBulk('s3', ['a.jpg'])['a.jpg']['caption'], 'index after a title-only save');
    assertEqual($new, $repo->get('s3', 'a.jpg')['caption'], 'get after a title-only save');
});

test('s3: an in-place write keeps text over the budget that only the headers held', function () use ($repo, $editor, &$bucket, $alt, $caption) {
    $meta = ['fm-title' => 'T', 'fm-alt' => $alt, 'fm-caption' => $caption, 'fm-tags' => '', 'fm-uploaded-by' => 'alice'];
    $bucket = ['user/d/a.txt' => ['body' => 'old', 'meta' => $meta]];
    $editor()->putContent('s3', 'd/a.txt', 'new');
    assertEqual(true, isset($bucket['user/d/a.txt']['meta']['fm-cut']), 'flag');
    assertEqual($caption, $repo->get('s3', 'user/d/a.txt')['caption'], 'get');
    assertEqual($caption, $repo->getBulk('s3', ['user/d/a.txt'])['user/d/a.txt']['caption'], 'index');
});

test('s3: a presigned replace puts the whole text in the index first', function () use ($repo, $editor, &$bucket, $alt, $caption) {
    $meta = ['fm-title' => 'T', 'fm-alt' => $alt, 'fm-caption' => $caption, 'fm-tags' => '', 'fm-uploaded-by' => 'alice'];
    $bucket = ['user/d/a.txt' => ['body' => 'old', 'meta' => $meta]];
    $headers = $editor('overwrite')->presign('s3', 'd/a.txt', 'PUT', 300, 3)['headers'];
    assertEqual($caption, json_decode($bucket['_fluxfiles/index.json']['body'], true)['user/d/a.txt']['caption'], 'index before the upload');
    foreach ($headers as $name => $value) {
        if (str_starts_with($name, 'x-amz-meta-')) {
            $sent[substr($name, 11)] = $value;
        }
    }
    $bucket['user/d/a.txt'] = ['body' => 'new', 'meta' => $sent];
    assertEqual(true, isset($sent['fm-cut']), 'flag');
    assertEqual($caption, $repo->get('s3', 'user/d/a.txt')['caption'], 'get');
});

test('s3: an unreadable index shows the header part and cannot overwrite the whole value', function () use ($s3, $repo, &$bucket, $long) {
    $bucket = [];
    $bucket['a.jpg'] = ['body' => 'x', 'meta' => []];
    $repo->save('s3', 'a.jpg', ['title' => $long, 'uploaded_by' => 'alice']);
    $index = $bucket['_fluxfiles/index.json'];
    $bucket['_fluxfiles/index.json'] = ['body' => '{broken', 'meta' => []];
    $shown = (new StorageMetadataHandler($s3))->get('s3', 'a.jpg')['title'];
    $bucket['_fluxfiles/index.json'] = $index;
    assertEqual(str_repeat("\u{1EA2}", 341), $shown, 'shown');
    // The form posts back what it was given.
    $repo->save('s3', 'a.jpg', ['title' => $shown, 'caption' => 'c']);
    assertEqual($long, $repo->get('s3', 'a.jpg')['title'], 'title');
    assertEqual($long, $repo->getBulk('s3', ['a.jpg'])['a.jpg']['title'], 'index');
});

test('s3: ownership never reads the index, and a folder snapshot reads it once', function () use ($repo, &$bucket, &$indexReads, $long) {
    $bucket = [];
    foreach (['user/d/a.txt', 'user/d/b.txt', 'user/d/c.txt'] as $key) {
        $bucket[$key] = ['body' => 'x', 'meta' => []];
        $repo->save('s3', $key, ['title' => $long, 'uploaded_by' => 'alice']);
    }
    $indexReads = 0;
    assertEqual('alice', $repo->getOwnerStrict('s3', 'user/d/a.txt'), 'owner');
    assertEqual(0, $indexReads, 'owner reads');
    $indexReads = 0;
    $repo->withIndexSnapshot('s3', function () use ($repo, $long) {
        foreach (['user/d/a.txt', 'user/d/b.txt', 'user/d/c.txt'] as $key) {
            assertEqual($long, $repo->getStrict('s3', $key)['title'], $key);
        }
    });
    assertEqual(1, $indexReads, 'snapshot reads');
});

test('s3: an owner saved as an encoded word does not lock out the owner of the object', function () use ($repo, &$bucket, $word) {
    $bucket = [];
    $owner = "jos\u{E9}";
    $bucket['a.jpg'] = ['body' => 'x', 'meta' => ['fm-uploaded-by' => $word($owner)]];
    $repo->indexFile('s3', 'a.jpg', ['uploaded_by' => $word($owner)], true);
    $repo->saveHash('s3', 'a.jpg', 'h');
    assertEqual(null, $repo->indexOwners('s3', ['a.jpg'])['a.jpg'], 'the header decides');
    assertEqual($owner, $repo->getOwnerStrict('s3', 'a.jpg'), 'header');
    assertEqual('a.jpg', $repo->findByHash('s3', 'h', '', $owner)['file_key'] ?? null, 'duplicate of the owner');
    assertEqual(null, $repo->findByHash('s3', 'h', '', 'mallory'), 'not of another user');
});

// HeadObject under a prefix-conditioned ListBucket: 403, not 404, for a missing key.
test('s3: a 403 HEAD reads as absent only when a listing shows no such object', function () use ($repo, &$bucket, &$headStatus, &$listDenied) {
    $bucket['dir/child.jpg'] = ['body' => 'x', 'meta' => []];
    $bucket['dir-x'] = ['body' => 'x', 'meta' => []];
    $throws = static function (string $key) use ($repo): bool {
        try {
            $repo->getStrict('s3', $key);
            return false;
        } catch (\Aws\Exception\AwsException $e) {
            return true;
        }
    };
    try {
        $headStatus = 403;
        assertEqual(false, $throws('dir'), 'a folder path');
        assertEqual(false, $throws('new.jpg'), 'a new target');
        assertEqual(true, $throws('a.jpg'), 'the object exists');
        $listDenied = true;
        assertEqual(true, $throws('new.jpg'), 'listing denied too');
        $listDenied = false;
        $headStatus = 503;
        assertEqual(true, $throws('new.jpg'), 'only a 403 is second-guessed');
    } finally {
        [$headStatus, $listDenied] = [null, false];
        unset($bucket['dir/child.jpg'], $bucket['dir-x']);
    }
});

test('s3: bookkeeping without a text field survives a failed HEAD without writing', function () use ($repo, &$bucket, &$headStatus) {
    $before = $bucket;
    $headStatus = 503;
    try {
        $repo->save('s3', 'a.jpg', ['uploaded_by' => 'alice', 'size' => 7, 'modified' => 5]);
    } finally {
        $headStatus = null;
    }
    assertEqual($before['a.jpg'], $bucket['a.jpg'], 'object unchanged');
    assertEqual(7, $repo->getBulk('s3', ['a.jpg'])['a.jpg']['size'], 'index size');
});

test('s3: getStrict() tells a missing object from a failed read', function () use ($repo, &$headStatus) {
    assertEqual(null, $repo->getStrict('s3', 'nope.jpg'), 'missing');
    assertEqual(null, $repo->getStrict('s3', ''), 'root');
    $headStatus = 503;
    try {
        assertEqual(null, $repo->get('s3', 'a.jpg'), 'get() swallows');
        $threw = false;
        try {
            $repo->getStrict('s3', 'a.jpg');
        } catch (\Aws\Exception\AwsException $e) {
            $threw = true;
        }
        assertEqual(true, $threw, 'threw');
    } finally {
        $headStatus = null;
    }
});

// A single failed HEAD anywhere in an operation: nothing may be lost or half done.
echo "\none failed HeadObject at a time\n";
$fm = static function (string $user, bool $ownerOnly) use ($s3, $repo): FileManager {
    $claims = new Claims($user, ['read', 'write', 'delete'], ['s3'], 'user', 50, null, 0, $ownerOnly);
    $claims->allowCodeEdit = true;
    return new FileManager($s3, $claims, $repo);
};
$seed = static function () use (&$bucket): void {
    $bucket = [];
    $bucket['user/d/a.txt'] = ['body' => 'old', 'meta' => ['fm-title' => 'T', 'fm-uploaded-by' => 'alice']];
};
// Runs $op once per HEAD it makes, failing that one; $check sees whether it threw.
$eachHead = static function (callable $op, callable $check, bool $allowed = true) use (&$failHead, &$heads, $seed): void {
    for ($n = 1; ; $n++) {
        $seed();
        $setup = $op();
        [$heads, $failHead] = [0, $n];
        $error = null;
        try {
            $setup();
        } catch (\Throwable $e) {
            $error = $e;
        }
        $hit = $heads >= $n;
        $failHead = 0;
        $check($error, "HEAD #{$n}" . ($error ? ' (' . get_class($error) . ')' : ''));
        if (!$hit) {
            assertEqual($allowed, $error === null, 'run with no failure: ' . ($error ? $error->getMessage() : 'succeeded'));
            return;
        }
    }
};
$object = static function (string $key) use (&$bucket): array {
    $o = $bucket[$key] ?? ['body' => null, 'meta' => []];
    return [$o['body'], $o['meta']['fm-title'] ?? '', $o['meta']['fm-uploaded-by'] ?? ''];
};

test('s3: an editor save keeps the owner and title, or does not touch the file', function () use ($fm, $eachHead, $object) {
    $eachHead(
        fn () => fn () => $fm('alice', false)->putContent('s3', 'd/a.txt', 'new'),
        fn ($error, $at) => assertEqual([$error ? 'old' : 'new', 'T', 'alice'], $object('user/d/a.txt'), $at)
    );
});

test('s3: a rename keeps the owner and title, or does not happen', function () use ($fm, $eachHead, $object) {
    $eachHead(
        fn () => fn () => $fm('alice', false)->rename('s3', 'd/a.txt', 'b.txt'),
        fn ($error, $at) => assertEqual(['old', 'T', 'alice'], $object($error ? 'user/d/a.txt' : 'user/d/b.txt'), $at)
    );
});

test('s3: a listing that cannot prove the key is absent keeps the 403', function () use ($repo, &$headStatus, &$listResult) {
    $throws = static function (string $key) use ($repo): bool {
        try {
            $repo->getStrict('s3', $key);
            return false;
        } catch (\Aws\Exception\AwsException $e) {
            return true;
        }
    };
    try {
        $headStatus = 403;
        // The listing XML hands a CR in a key back as LF: not the key, yet it is the object.
        $listResult = ['Contents' => [['Key' => "a\nb.jpg"]]];
        assertEqual(true, $throws("a\rb.jpg"), 'a CR in the key');
        $listResult = ['IsTruncated' => true];
        assertEqual(true, $throws('a.jpg'), 'an empty page with more to come');
        $listResult = ['IsTruncated' => false];
        assertEqual(false, $throws('a.jpg'), 'an empty listing');
    } finally {
        [$headStatus, $listResult] = [null, null];
    }
});

test('s3: owner_only actions on a folder and a new target work where a missing key answers 403', function () use ($fm, $seed, &$missingStatus) {
    $seed();
    $missingStatus = 403;
    try {
        $fm('alice', true)->assertCanModifyScopedPath('s3', 'user/d');
        $fm('alice', true)->assertCanModifyScopedPath('s3', 'user/d/save-as.jpg');
    } finally {
        $missingStatus = 404;
    }
});

test('s3: owner_only never lets another user through', function () use ($fm, $eachHead, $object) {
    foreach (['putContent', 'delete', 'trashDir'] as $op) {
        $eachHead(
            fn () => fn () => match ($op) {
                'putContent' => $fm('mallory', true)->putContent('s3', 'd/a.txt', 'new'),
                'delete' => $fm('mallory', true)->delete('s3', 'd/a.txt'),
                'trashDir' => $fm('mallory', true)->trash('s3', 'd'),
            },
            function ($error, $at) use ($op, $object) {
                if ($at === 'HEAD #1' || $error !== null) {
                    assertEqual(['old', 'T', 'alice'], $object('user/d/a.txt'), "{$op} {$at}");
                }
                assertEqual(true, $error !== null, "{$op} {$at} was allowed");
            },
            false
        );
    }
});

foreach (['file' => 'd/a.txt', 'folder' => 'd'] as $kind => $target) {
test("s3: a {$kind} restore is never left half done", function () use ($fm, $eachHead, $object, $target) {
    $eachHead(
        function () use ($fm, $target) {
            $id = $fm('alice', false)->trash('s3', $target)['trash_id'];
            return fn () => $fm('alice', false)->restore('s3', $id);
        },
        function ($error, $at) use ($fm, $object) {
            $listed = count($fm('alice', false)->listTrash('s3')['items'] ?? $fm('alice', false)->listTrash('s3'));
            if ($error === null) {
                assertEqual([0, ['old', 'T', 'alice']], [$listed, $object('user/d/a.txt')], $at);
            } else {
                assertEqual([1, [null, '', '']], [$listed, $object('user/d/a.txt')], $at);
            }
        }
    );
});
}

$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
foreach ($it as $file) {
    $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
}
rmdir($root);

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed ? 1 : 0);
