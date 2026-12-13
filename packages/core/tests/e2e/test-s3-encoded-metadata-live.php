<?php

/**
 * Live S3 test — non-ASCII metadata round-trips through object headers.
 *
 * S3 stores decode an RFC 2047 encoded word on write and answer a non-ASCII
 * header as one (AWS and LocalStack of the bytes read as Latin-1). Core writes
 * printable ASCII only (`fm64:` + base64 for anything else), so whatever a user
 * typed comes back from every read path, and it still reads the objects and the
 * polluted index entries older versions left behind.
 *
 * Same env contract as test-s3-live.php (skips cleanly without a bucket):
 *   FXTEST_S3_BUCKET / FXTEST_S3_KEY / FXTEST_S3_SECRET / FXTEST_S3_ENDPOINT
 *   FXTEST_S3_CREATE_BUCKET=1 (LocalStack).
 *
 * Usage (LocalStack from docker-compose.yml):
 *   FXTEST_S3_BUCKET=fxtest-bucket FXTEST_S3_KEY=test FXTEST_S3_SECRET=test \
 *   FXTEST_S3_ENDPOINT=http://localhost:4566 FXTEST_S3_CREATE_BUCKET=1 \
 *   php tests/e2e/test-s3-encoded-metadata-live.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use Aws\S3\S3Client;
use FluxFiles\Claims;
use FluxFiles\DiskManager;
use FluxFiles\FileManager;
use FluxFiles\StorageMetadataHandler;

$bucket   = getenv('FXTEST_S3_BUCKET') ?: '';
$key      = getenv('FXTEST_S3_KEY') ?: '';
$secret   = getenv('FXTEST_S3_SECRET') ?: '';
$region   = getenv('FXTEST_S3_REGION') ?: 'us-east-1';
$endpoint = getenv('FXTEST_S3_ENDPOINT') ?: '';

echo "\n  Live S3 — non-ASCII metadata\n\n";

if ($bucket === '' || $key === '' || $secret === '') {
    echo "  SKIP — bucket/key/secret not provided\n\n";
    exit(0);
}
if (!preg_match('/(test|dev|scratch|sandbox|staging|livetest)/i', $bucket)
    && getenv('FXTEST_S3_I_KNOW_THIS_BUCKET_HAS_REAL_DATA') !== '1') {
    echo "  REFUSED — bucket '{$bucket}' does not look like a test bucket.\n\n";
    exit(1);
}

$RUN = 'fluxfiles-livetest/enc-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(4));

$passed = 0; $failed = 0;
function test(string $name, callable $fn): void
{
    global $passed, $failed;
    try { $fn(); echo "  PASS {$name}\n"; $passed++; }
    catch (\Throwable $e) { echo "  FAIL {$name}: {$e->getMessage()}\n"; $failed++; }
}
function eq($e, $a, string $m = ''): void { if ($e !== $a) throw new \RuntimeException(($m !== '' ? $m . ': ' : '') . 'expected ' . json_encode($e, JSON_UNESCAPED_UNICODE) . ' got ' . json_encode($a, JSON_UNESCAPED_UNICODE)); }

$s3cfg = [
    'driver' => 's3', 'region' => $region, 'bucket' => $bucket,
    'key' => $key, 'secret' => $secret, 'visibility' => 'private',
];
if ($endpoint !== '') { $s3cfg['endpoint'] = $endpoint; }

if (getenv('FXTEST_S3_CREATE_BUCKET') === '1') {
    $p = ['credentials' => ['key' => $key, 'secret' => $secret], 'region' => $region, 'version' => 'latest'];
    if ($endpoint !== '') { $p['endpoint'] = $endpoint; $p['use_path_style_endpoint'] = true; }
    try { $c = new S3Client($p); if (!$c->doesBucketExist($bucket)) { $c->createBucket(['Bucket' => $bucket]); } }
    catch (\Throwable $e) { echo "  note createBucket: {$e->getMessage()}\n"; }
}

$dm = new DiskManager(['s3a' => $s3cfg]);
$raw = $dm->s3Client('s3a');
$meta = new StorageMetadataHandler($dm);
$claims = new Claims('alice', ['read', 'write', 'delete'], ['s3a'], $RUN, 50, null, 0, true);
$claims->allowCodeEdit = true;
$fm = new FileManager($dm, $claims, $meta);

$headers = static fn (string $k): array => $raw->headObject(['Bucket' => $bucket, 'Key' => "{$RUN}/{$k}"])['Metadata'];
$get = static fn (string $k): array => (array) $meta->get('s3a', "{$RUN}/{$k}");
$bulk = static fn (string $k): array => (array) $meta->getBulk('s3a', ["{$RUN}/{$k}"])["{$RUN}/{$k}"];
$text = static fn (array $m): array => array_intersect_key($m, array_flip(['title', 'alt_text', 'caption', 'tags']));
$put = static function (string $k, array $metadata = []) use ($raw, $bucket, $RUN): void {
    $raw->putObject(['Bucket' => $bucket, 'Key' => "{$RUN}/{$k}", 'Body' => 'x', 'Metadata' => $metadata]);
};
$found = static function (string $q) use ($meta, $RUN): array {
    $out = [];
    foreach ($meta->search('s3a', $q, 50, $RUN) as $row) {
        $out[substr($row['file_key'], strlen($RUN) + 1)] = $row['title'];
    }
    ksort($out);
    return $out;
};
$assertAscii = static function (array $h): void {
    $size = 0;
    foreach ($h as $name => $value) {
        if (preg_match('/^[\x20-\x7E]*$/D', (string) $value) !== 1 || str_contains((string) $value, '=?')) {
            throw new \RuntimeException("header {$name} is not plain ASCII: " . $value);
        }
        $size += strlen($name) + strlen((string) $value);
    }
    if ($size > 2048) {
        throw new \RuntimeException("user metadata is {$size} bytes");
    }
};

$vi = "Ti\u{1EBF}ng Vi\u{1EC7}t";

try {
    // --- Written by this version ---
    $typed = [
        'vietnamese' => ['title' => $vi, 'alt_text' => "caf\u{E9}", 'caption' => "a \u{1F600} b", 'tags' => "b\u{E1}o c\u{E1}o, 2026"],
        'lookalike'  => ['title' => '=?UTF-8?Q?abc?=', 'alt_text' => 'x =?UTF-8?B?aGVsbG8=?= y', 'caption' => 'fm64:aGVsbG8=', 'tags' => '=?UTF-8?B?VGnDqg==?='],
        'spacing'    => ['title' => '  padded  ', 'alt_text' => "line one\nline two", 'caption' => "tab\there", 'tags' => '100% %41 +'],
        'ascii'      => ['title' => 'Plain report (v2)', 'alt_text' => '', 'caption' => 'b64:not-special', 'tags' => 'a, b'],
    ];
    foreach ($typed as $name => $fields) {
        $file = "{$name}.txt";
        $put($file);
        test("{$name}: saved as ASCII headers and read back exactly", function () use ($meta, $headers, $get, $bulk, $text, $assertAscii, $RUN, $file, $fields) {
            $meta->save('s3a', "{$RUN}/{$file}", $fields + ['uploaded_by' => 'alice']);
            $assertAscii($headers($file));
            eq($fields, $text($get($file)), 'get');
            eq($fields, $text((array) $meta->getStrict('s3a', "{$RUN}/{$file}")), 'getStrict');
            eq($fields, $text($bulk($file)), 'list');
        });
        test("{$name}: unchanged by an edit, a partial save, copy, rename, move and trash restore", function () use ($fm, $meta, $headers, $get, $bulk, $text, $RUN, $file, $fields, $name) {
            $before = $headers($file);
            $fm->putContent('s3a', $file, 'edit');
            $meta->save('s3a', "{$RUN}/{$file}", ['tags' => $fields['tags']]);
            eq($before, $headers($file), 'headers after rewrites');
            $fm->copy('s3a', $file, "copy-{$name}.txt");
            $fm->rename('s3a', "copy-{$name}.txt", "renamed-{$name}.txt");
            $fm->move('s3a', "renamed-{$name}.txt", "moved/{$name}.txt");
            eq($fields, $text($get("moved/{$name}.txt")), 'moved copy');
            eq($fields, $text($bulk("moved/{$name}.txt")), 'moved copy index');
            $trashed = $fm->trash('s3a', $file);
            $fm->restore('s3a', $trashed['trash_id']);
            eq($fields, $text($get($file)), 'restored');
            eq($fields, $text($bulk($file)), 'restored index');
        });
    }

    test('a trashed folder comes back with its metadata', function () use ($fm, $get, $bulk, $text, $typed) {
        $trashed = $fm->trash('s3a', 'moved');
        $fm->restore('s3a', $trashed['trash_id']);
        foreach ($typed as $name => $fields) {
            eq($fields, $text($get("moved/{$name}.txt")), $name);
            eq($fields, $text($bulk("moved/{$name}.txt")), "{$name} index");
        }
    });

    test('long text stays within 2 KB and reads back whole', function () use ($meta, $fm, $headers, $get, $put, $text, $assertAscii, $RUN, $vi) {
        $long = [
            'title' => str_repeat("{$vi} ", 80), 'alt_text' => str_repeat('alt ', 600),
            'caption' => str_repeat("c\u{F3} d\u{1EA5}u ", 200), 'tags' => 'short',
        ];
        $put('long.txt');
        $meta->save('s3a', "{$RUN}/long.txt", $long);
        $h = $headers('long.txt');
        $assertAscii($h);
        eq('title,alt,caption', $h['fm-cut'] ?? null, 'fm-cut');
        eq($long, $text($get('long.txt')), 'get');
        $meta->save('s3a', "{$RUN}/long.txt", ['tags' => 'other']);
        eq(['tags' => 'other'] + $long, ['tags' => 'other'] + $text($get('long.txt')), 'after a partial save');
        $fm->copy('s3a', 'long.txt', 'long-copy.txt');
        eq($long['caption'], $get('long-copy.txt')['caption'], 'copy');
        $trashed = $fm->trash('s3a', 'long.txt');
        $fm->restore('s3a', $trashed['trash_id']);
        eq($long['alt_text'], $get('long.txt')['alt_text'], 'restored');
    });

    test('a non-ASCII title is found by search', function () use ($found, $vi) {
        eq($vi, $found($vi)['vietnamese.txt'] ?? null);
    });

    // --- Left by an older version: raw UTF-8 headers, encoded words in the index ---
    $legacy = static function (string $file, string $title, bool $pollute) use ($put, $meta, $headers, $RUN): string {
        $put($file, ['fm-title' => mb_strcut($title, 0, 1024, 'UTF-8'), 'fm-uploaded-by' => 'alice']);
        $returned = $headers($file)['fm-title'];
        $meta->indexFile('s3a', "{$RUN}/{$file}", ['title' => $pollute ? $returned : $title, 'uploaded_by' => 'alice'], true);
        return $returned;
    };

    $old = $legacy('old.txt', $vi, false);
    echo "  header of an old write as returned: {$old}\n";
    test('an old header is read as the text that was typed', function () use ($get, $bulk, $vi) {
        eq($vi, $get('old.txt')['title'], 'get');
        eq($vi, $bulk('old.txt')['title'], 'list');
    });
    test('saving the whole form on an old object keeps the text', function () use ($meta, $get, $bulk, $headers, $assertAscii, $RUN, $vi) {
        $meta->save('s3a', "{$RUN}/old.txt", array_merge($get('old.txt'), ['caption' => 'new']));
        $assertAscii($headers('old.txt'));
        eq($vi, $get('old.txt')['title'], 'get');
        eq($vi, $bulk('old.txt')['title'], 'index');
    });

    $word = $legacy('polluted.txt', $vi, true);
    test('a polluted index entry is shown and searched as the real text', function () use ($bulk, $found, $vi) {
        eq($vi, $bulk('polluted.txt')['title'], 'list');
        eq($vi, $found($vi)['polluted.txt'] ?? null, 'search');
    });
    test('an old client saving the encoded word back stores the real text', function () use ($meta, $get, $bulk, $headers, $RUN, $vi, $word) {
        $meta->save('s3a', "{$RUN}/polluted.txt", ['title' => $word]);
        eq($vi, $get('polluted.txt')['title'], 'get');
        eq($vi, $bulk('polluted.txt')['title'], 'index');
    });

    foreach (['copy', 'rename', 'move', 'trash'] as $op) {
        $legacy("p-{$op}.txt", $vi, true);
        test("{$op} of a polluted object ends up with the real text", function () use ($fm, $get, $bulk, $vi, $op) {
            $dst = "p-{$op}.txt";
            if ($op === 'copy') {
                $fm->copy('s3a', $dst, 'p-copied.txt');
                $dst = 'p-copied.txt';
            } elseif ($op === 'rename') {
                $fm->rename('s3a', $dst, 'p-renamed.txt');
                $dst = 'p-renamed.txt';
            } elseif ($op === 'move') {
                $fm->move('s3a', $dst, 'moved/p-moved.txt');
                $dst = 'moved/p-moved.txt';
            } else {
                $fm->restore('s3a', $fm->trash('s3a', $dst)['trash_id']);
            }
            eq($vi, $get($dst)['title'], 'get');
            eq($vi, $bulk($dst)['title'], 'list');
        });
    }

    $longVi = str_repeat("{$vi} ", 70);
    $legacy('old-long.txt', $longVi, false);
    test('an old long title is completed from the index', function () use ($get, $longVi) {
        eq($longVi, $get('old-long.txt')['title']);
    });

    test('an edit past the cut of a long old value is kept', function () use ($put, $meta, $get, $bulk, $headers, $assertAscii, $RUN) {
        $old = ['title' => 'T', 'alt_text' => str_repeat("\u{E2}", 362), 'caption' => str_repeat("\u{E2}", 395)];
        $put('tail.txt', ['fm-title' => 'T', 'fm-alt' => $old['alt_text'], 'fm-caption' => $old['caption']]);
        $meta->indexFile('s3a', "{$RUN}/tail.txt", $old, true);
        $new = mb_substr($old['caption'], 0, -3) . 'new';
        $meta->save('s3a', "{$RUN}/tail.txt", ['caption' => $new] + $old);
        $assertAscii($headers('tail.txt'));
        eq($new, $get('tail.txt')['caption'], 'get');
        $meta->save('s3a', "{$RUN}/tail.txt", ['title' => 'T2']);
        eq($new, $get('tail.txt')['caption'], 'get after a title-only save');
        eq($new, $bulk('tail.txt')['caption'], 'index');
    });

    test('an old non-ASCII owner still owns the file', function () use ($put, $get) {
        $put('owner.txt', ['fm-uploaded-by' => "jos\u{E9}"]);
        eq("jos\u{E9}", $get('owner.txt')['uploaded_by']);
    });
    test('an owner id that looks like an encoded word is not decoded', function () use ($meta, $put, $get, $RUN) {
        $put('owner2.txt');
        $meta->save('s3a', "{$RUN}/owner2.txt", ['uploaded_by' => '=?UTF-8?Q?bob?=']);
        eq('=?UTF-8?Q?bob?=', $get('owner2.txt')['uploaded_by']);
    });
} finally {
    try {
        $dm->disk('s3a')->deleteDirectory($RUN);
    } catch (\Throwable $e) {
        echo "  note cleanup: {$e->getMessage()}\n";
    }
    try { $meta->deleteChildren('s3a', $RUN); $meta->deleteDirPrefix('s3a', $RUN); } catch (\Throwable $e) { /* index entries only */ }
}

echo "\n  {$passed} passed, {$failed} failed\n\n";
exit($failed > 0 ? 1 : 0);
