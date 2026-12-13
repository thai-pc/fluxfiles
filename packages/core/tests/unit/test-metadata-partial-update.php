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
$listResult = null; // set to answer a listing with exactly this
$missingStatus = 404; // what HeadObject answers for a key that does not exist
$s3->s3Client('s3')->getHandlerList()->setHandler(
    function (CommandInterface $cmd, RequestInterface $req) use (&$bucket, &$headStatus, &$failHead, &$heads, &$listDenied, &$missingStatus, &$listResult) {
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
                return isset($bucket[$k])
                    ? Create::promiseFor(new Result(['Body' => \GuzzleHttp\Psr7\Utils::streamFor($bucket[$k]['body'])]))
                    : $missing();
            case 'DeleteObject':
                unset($bucket[$k]);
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

// AWS and LocalStack hand a non-ASCII header back as an RFC 2047 encoded word of
// the bytes read as Latin-1, i.e. double-encoded.
$word = static fn (string $v): string => '=?UTF-8?B?' . base64_encode(mb_convert_encoding($v, 'UTF-8', 'ISO-8859-1')) . '?=';

test('s3: an encoded word never replaces the indexed text, and is rewritten as it was', function () use ($repo, &$bucket, $word) {
    $title = "Ti\u{1EBF}ng Vi\u{1EC7}t";
    $repo->save('s3', 'a.jpg', ['title' => $title, 'alt_text' => 'A', 'caption' => 'C', 'tags' => 't']);
    $bucket['a.jpg']['meta']['fm-title'] = $word($title);
    assertEqual($word($title), $repo->get('s3', 'a.jpg')['title'], 'read as stored');
    foreach (['C2', 'C3', 'C4'] as $caption) {
        $repo->save('s3', 'a.jpg', ['caption' => $caption]);
        assertEqual($word($title), $bucket['a.jpg']['meta']['fm-title'], "header after {$caption}");
        assertEqual($title, $repo->getBulk('s3', ['a.jpg'])['a.jpg']['title'], "index after {$caption}");
    }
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
