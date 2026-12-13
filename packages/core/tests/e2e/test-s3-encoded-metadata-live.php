<?php

/**
 * Live S3 test — non-ASCII metadata survives rewrites.
 *
 * AWS and LocalStack return a non-ASCII header as an RFC 2047 encoded word (of the
 * bytes read as Latin-1). Core does not decode it, so whatever HeadObject answers
 * must be what an editor save and a copy write again: the header value stays
 * byte-identical however often the object is rewritten, and the search index keeps
 * the text the user typed.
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

echo "\n  Live S3 — non-ASCII metadata across rewrites\n\n";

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
function eq($e, $a, string $m = ''): void { if ($e !== $a) throw new \RuntimeException(($m !== '' ? $m . ': ' : '') . 'expected ' . json_encode($e) . ' got ' . json_encode($a)); }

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
$claims = new Claims('alice', ['read', 'write', 'delete'], ['s3a'], $RUN, 50, null, 0, false);
$claims->allowCodeEdit = true;
$fm = new FileManager($dm, $claims, $meta);

$title = "Ti\u{1EBF}ng Vi\u{1EC7}t";
$src = "{$RUN}/a.txt";
$header = static fn (string $k): string => (string) ($raw->headObject(['Bucket' => $bucket, 'Key' => $k])['Metadata']['fm-title'] ?? '');
$indexed = static fn (string $k): string => (string) ($meta->getBulk('s3a', [$k])[$k]['title'] ?? '');

try {
    $dm->disk('s3a')->write($src, 'one');
    $meta->save('s3a', $src, ['title' => $title]);
    $stored = $header($src);
    echo '  header as returned: ' . $stored . "\n";

    test('the title is stored and indexed', function () use ($stored, $indexed, $src, $title) {
        if ($stored === '') {
            throw new \RuntimeException('no fm-title header');
        }
        eq($title, $indexed($src), 'index');
    });
    foreach (['first', 'second'] as $n => $which) {
        test("{$which} editor save leaves the header byte-identical and the index title unchanged", function () use ($fm, $header, $indexed, $src, $stored, $title, $n) {
            $fm->putContent('s3a', 'a.txt', 'edit ' . $n);
            eq($stored, $header($src), 'header');
            eq($title, $indexed($src), 'index');
        });
    }
    test('a partial metadata save does the same', function () use ($meta, $header, $indexed, $src, $stored, $title) {
        $meta->save('s3a', $src, ['caption' => 'only the caption']);
        eq($stored, $header($src), 'header');
        eq($title, $indexed($src), 'index');
    });
    test('a copy carries the same header value and index title', function () use ($fm, $header, $indexed, $RUN, $src, $stored, $title) {
        $fm->copy('s3a', 'a.txt', 'b.txt');
        eq($stored, $header("{$RUN}/b.txt"), 'copy header');
        eq($title, $indexed("{$RUN}/b.txt"), 'copy index');
        eq($stored, $header($src), 'source header');
    });
} finally {
    try { $dm->disk('s3a')->deleteDirectory($RUN); } catch (\Throwable $e) { echo "  note cleanup: {$e->getMessage()}\n"; }
    foreach ([$src, "{$RUN}/b.txt"] as $k) {
        try { $meta->delete('s3a', $k); } catch (\Throwable $e) { /* index entry only */ }
    }
}

echo "\n  {$passed} passed, {$failed} failed\n\n";
exit($failed > 0 ? 1 : 0);
