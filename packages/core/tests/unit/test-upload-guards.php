<?php

declare(strict_types=1);

/**
 * Mutation-driven coverage for Files\Uploads (FM-12): security guards that could be
 * deleted without any other test failing. Each test names the line it pins; the PR
 * description lists the mutation that kills it.
 *
 *   N1  upload(): owner_only + legal hold on an overwrite AFTER the auto-optimize rename
 *   N2  presign(): perm, system/hidden paths, hold, TTL clamps (fake S3 client)
 *   N3  validateChunkUpload() hold + folder-exists, chunkInitMetadata() owner header
 *   N4  writeScopedStream() virus/DLP scan, attachDerivedFile()/attachCopiedFile() bookkeeping
 *   N5  STRIP_EXIF_MAX / AUTO_OPTIMIZE_MAX, force_upload dedupe bypass, collision=reject after the
 *       optimize rename, cleanup of a half-written NEW upload
 *
 * Runs on the JSON and the SQLite metadata backends where the guard is backend-agnostic.
 */

require_once __DIR__ . '/../../vendor/autoload.php';

use FluxFiles\{ApiException, Claims, DiskManager, FileManager, QuotaManager, StorageMetadataHandler};
use FluxFiles\Db\{Connection, DbMetadataHandler, MigrationRunner};

$failed = 0;
$passed = 0;
$roots = [];

/** JSON metadata that can be told to fail on save() and to report a hold on chosen keys. */
class GuardJsonMeta extends StorageMetadataHandler
{
    public bool $failSave = false;
    /** @var list<string> */
    public array $heldKeys = [];
    public function save(string $disk, string $key, array $data): void
    {
        if ($this->failSave) { throw new RuntimeException('bookkeeping failed'); }
        parent::save($disk, $key, $data);
    }
    public function holdBlocking(string $disk, string $scopedPath): ?array
    {
        return in_array($scopedPath, $this->heldKeys, true)
            ? ['hold_id' => 'h1', 'reason' => 'r', 'placed_by' => 'admin', 'placed_at' => 1]
            : parent::holdBlocking($disk, $scopedPath);
    }
}
class GuardDbMeta extends DbMetadataHandler
{
    public bool $failSave = false;
    /** @var list<string> */
    public array $heldKeys = [];
    public function save(string $disk, string $key, array $data): void
    {
        if ($this->failSave) { throw new RuntimeException('bookkeeping failed'); }
        parent::save($disk, $key, $data);
    }
    public function holdBlocking(string $disk, string $scopedPath): ?array
    {
        return in_array($scopedPath, $this->heldKeys, true)
            ? ['hold_id' => 'h1', 'reason' => 'r', 'placed_by' => 'admin', 'placed_at' => 1]
            : parent::holdBlocking($disk, $scopedPath);
    }
}

function check(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
function outcome(callable $fn): string {
    try { $fn(); return 'OK'; }
    catch (ApiException $e) { return $e->getErrorCode(); }
}
function expectCode(callable $fn, string $want, string $why = ''): void {
    $got = outcome($fn);
    check($got === $want, "expected $want, got $got" . ($why !== '' ? " ($why)" : ''));
}
function test(string $name, callable $fn): void {
    global $failed, $passed;
    try { $fn(); $passed++; echo "PASS $name\n"; }
    catch (Throwable $e) { $failed++; echo "FAIL $name: {$e->getMessage()}\n"; }
}
function rmTree(string $dir): void {
    if (!is_dir($dir)) return;
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) {
        $f->isDir() && !$f->isLink() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    }
    @rmdir($dir);
}
register_shutdown_function(function () { global $roots; foreach ($roots as $r) rmTree($r); });

/**
 * Shared storage + metadata; build one FileManager per user with fmFor().
 * @return array{dm:DiskManager,meta:object,root:string}
 */
function world(string $backend): array {
    global $roots;
    $root = sys_get_temp_dir() . '/ff-upload-guards-' . bin2hex(random_bytes(8));
    $roots[] = $root;
    $dm = new DiskManager(['local' => ['driver' => 'local', 'root' => $root . '/a', 'url' => '/s']]);
    if ($backend === 'db') {
        $db = new Connection('sqlite::memory:');
        (new MigrationRunner($db))->migrate(__DIR__ . '/../../db/migrations');
        $meta = new GuardDbMeta($db, $dm);
    } else {
        $meta = new GuardJsonMeta($dm);
    }
    return ['dm' => $dm, 'meta' => $meta, 'root' => $root . '/a'];
}
function fmFor(array $w, string $user, bool $ownerOnly = false, array $perms = ['read', 'write', 'delete']): array {
    $c = new Claims($user, $perms, ['local'], '', 50, null, 0, $ownerOnly);
    $fm = new FileManager($w['dm'], $c, $w['meta']);
    $fm->setQuotaManager(new QuotaManager($w['dm']));
    return [$fm, $c];
}
function up(FileManager $fm, string $name, string $bytes = 'x', ?int $size = null, string $path = ''): array {
    $tmp = tempnam(sys_get_temp_dir(), 'ff-ug');
    file_put_contents($tmp, $bytes);
    try { return $fm->upload('local', $path, ['name' => $name, 'tmp_name' => $tmp, 'size' => $size ?? strlen($bytes)]); }
    finally { @unlink($tmp); }
}
function pngBytes(): string {
    $im = imagecreatetruecolor(40, 30);
    ob_start(); imagepng($im); return (string) ob_get_clean();
}
function seg(int $marker, string $payload): string {
    return "\xFF" . chr($marker) . pack('n', strlen($payload) + 2) . $payload;
}
function exifWithGps(): string {
    $ifd0 = 8;
    $gps = $ifd0 + 2 + 2 * 12 + 4;
    $tiff = "MM\x00\x2A" . pack('N', $ifd0) . pack('n', 2)
        . pack('nnN', 0x0112, 3, 1) . pack('n', 6) . "\0\0"
        . pack('nnN', 0x8825, 4, 1) . pack('N', $gps)
        . pack('N', 0) . pack('n', 1)
        . pack('nnN', 0x0001, 2, 2) . "N\0\0\0" . pack('N', 0);
    return "Exif\0\0" . $tiff;
}
function jpegWithExif(): string {
    $im = imagecreatetruecolor(16, 8);
    ob_start(); imagejpeg($im, null, 90); $jpg = (string) ob_get_clean();
    $pos = 2;
    if (substr($jpg, 2, 2) === "\xFF\xE0") { $pos += 2 + unpack('n', substr($jpg, 4, 2))[1]; }
    return substr($jpg, 0, $pos) . seg(0xE1, exifWithGps()) . substr($jpg, $pos);
}
function stream(string $bytes) {
    $s = fopen('php://memory', 'r+'); fwrite($s, $bytes); rewind($s); return $s;
}

/** Fake S3 whose bucket holds `one.txt` (no owner header). */
function s3World(string $backend, array $perms = ['read', 'write'], string $collision = 'rename', array $held = []): array {
    $dm = new DiskManager(['s3' => ['driver' => 's3', 'bucket' => 'b', 'region' => 'us-east-1', 'key' => 'k', 'secret' => 's']]);
    $handler = function (\Aws\CommandInterface $cmd) {
        if ($cmd->getName() === 'ListObjectsV2') {
            return \GuzzleHttp\Promise\Create::promiseFor(new \Aws\Result([
                'Contents' => [['Key' => 'one.txt', 'Size' => 1, 'LastModified' => new \DateTimeImmutable('2026-01-01')]],
                'CommonPrefixes' => [],
            ]));
        }
        if (in_array($cmd->getName(), ['HeadObject', 'GetObject'], true) && ($cmd['Key'] ?? '') === 'one.txt') {
            return \GuzzleHttp\Promise\Create::promiseFor(new \Aws\Result([
                'Metadata' => [], 'ContentLength' => 1, 'LastModified' => new \DateTimeImmutable('2026-01-01'),
            ]));
        }
        return \GuzzleHttp\Promise\Create::rejectionFor(new \Aws\S3\Exception\S3Exception(
            'Not Found', $cmd, ['code' => 'NotFound', 'response' => new \GuzzleHttp\Psr7\Response(404)]
        ));
    };
    $client = new \Aws\S3\S3Client(['version' => 'latest', 'region' => 'us-east-1',
        'credentials' => ['key' => 'k', 'secret' => 's'], 'handler' => $handler]);
    foreach (['s3Clients' => ['s3' => $client],
              'disks' => ['s3' => new \League\Flysystem\Filesystem(new \League\Flysystem\AwsS3V3\AwsS3V3Adapter($client, 'b'))]] as $prop => $val) {
        $p = new ReflectionProperty($dm, $prop);
        $p->setAccessible(true);
        $p->setValue($dm, $val);
    }
    $c = new Claims('alice', $perms, ['s3'], '', 50, null, 0);
    $c->uploadCollision = $collision;
    $meta = new GuardJsonMeta($dm);
    $meta->heldKeys = $held;
    $fm = new FileManager($dm, $c, $meta);
    $fm->setQuotaManager(new QuotaManager($dm));
    return [$fm, $c, $meta];
}

foreach (['json', 'db'] as $backend) {
    if ($backend === 'db' && !extension_loaded('pdo_sqlite')) { echo "SKIP SQLite unavailable\n"; continue; }

    // ───────────────────────── N1: overwrite after the auto-optimize rename ─────────────────────────

    $optimize = fn() => fn(string $bytes, int $q) => ['data' => 'w', 'ext' => 'webp'];

    test("$backend: N1: owner_only refuses overwriting another user's file reached via the optimize rename", function () use ($backend, $optimize) {
        $w = world($backend);
        [$alice] = fmFor($w, 'alice', true);
        up($alice, 'pic.webp', 'alice-bytes');
        [$bob, $bc] = fmFor($w, 'bob', true);
        $bc->autoOptimize = true;
        $bc->uploadCollision = 'overwrite';
        $bob->setUploadOptimizer($optimize());
        // pic.jpg does not exist, so the pre-optimize guards pass; only the renamed target collides.
        expectCode(fn() => up($bob, 'pic.jpg', pngBytes()), 'owner_only', 'N1');
        check($w['dm']->disk('local')->read('pic.webp') === 'alice-bytes', 'alice\'s bytes must be untouched');
        // Control: alice herself may replace her own file through the same rename.
        [$alice2, $ac] = fmFor($w, 'alice', true);
        $ac->autoOptimize = true;
        $ac->uploadCollision = 'overwrite';
        $alice2->setUploadOptimizer($optimize());
        $res = up($alice2, 'pic.jpg', pngBytes());
        check($res['name'] === 'pic.webp' && $w['dm']->disk('local')->read('pic.webp') === 'w', 'own overwrite still works');
    });
    test("$backend: N1: a legal hold refuses overwriting a held file reached via the optimize rename", function () use ($backend, $optimize) {
        $w = world($backend);
        [$alice, $ac] = fmFor($w, 'alice');
        up($alice, 'pic.webp', 'held-bytes');
        $w['meta']->heldKeys = ['pic.webp'];
        $ac->autoOptimize = true;
        $ac->uploadCollision = 'overwrite';
        $alice->setUploadOptimizer($optimize());
        expectCode(fn() => up($alice, 'pic.jpg', pngBytes()), 'legal_hold_active', 'N1');
        check($w['dm']->disk('local')->read('pic.webp') === 'held-bytes', 'held bytes must be untouched');
    });

    // ───────────────────────── N3: chunk preflight ─────────────────────────

    test("$backend: N3: validateChunkUpload refuses to overwrite a held file", function () use ($backend) {
        $w = world($backend);
        [$fm, $c] = fmFor($w, 'alice');
        up($fm, 'held.txt', 'v1');
        $w['meta']->heldKeys = ['held.txt'];
        $c->uploadCollision = 'overwrite';
        expectCode(fn() => $fm->validateChunkUpload('local', 'held.txt', 2), 'legal_hold_active', 'N3 hold');
    });
    test("$backend: N3: validateChunkUpload refuses a key that is an existing folder", function () use ($backend) {
        $w = world($backend);
        [$fm, $c] = fmFor($w, 'alice');
        $w['dm']->disk('local')->createDirectory('docs.txt');
        $c->uploadCollision = 'overwrite';
        expectCode(fn() => $fm->validateChunkUpload('local', 'docs.txt', 2), 'name_conflict', 'N3 folder');
    });

    // ───────────────────────── N4: module stream writes ─────────────────────────

    test("$backend: N4: writeScopedStream refuses an infected or unscannable payload", function () use ($backend) {
        $w = world($backend);
        [$fm] = fmFor($w, 'alice');
        $fm->setVirusScanner(fn() => ['clean' => false, 'threat' => 'EICAR']);
        expectCode(fn() => $fm->writeScopedStream('local', 'bad.txt', stream('X5O')), 'virus_detected', 'infected');
        $fm->setVirusScanner(fn() => ['error' => 'scanner down']); // no clean=true: fail closed
        expectCode(fn() => $fm->writeScopedStream('local', 'bad.txt', stream('X5O')), 'virus_detected', 'unscannable');
        check(!$w['dm']->disk('local')->fileExists('bad.txt'), 'nothing written');
        $fm->setVirusScanner(fn() => ['clean' => true]);
        $fm->writeScopedStream('local', 'good.txt', stream('fine'));
        check($w['dm']->disk('local')->read('good.txt') === 'fine', 'a clean stream is written');
    });
    test("$backend: N4: writeScopedStream refuses a payload the DLP scanner flags", function () use ($backend) {
        $w = world($backend);
        [$fm, $c] = fmFor($w, 'alice');
        $c->dlpScanExtensions = ['txt'];
        $fm->setDlpScanner(fn() => ['clean' => false, 'entities' => ['credit_card']]);
        expectCode(fn() => $fm->writeScopedStream('local', 'pii.txt', stream('4111 1111 1111 1111')), 'pii_detected');
        check(!$w['dm']->disk('local')->fileExists('pii.txt'), 'nothing written');
    });
    test("$backend: N4: attachDerivedFile indexes the derived file's folders", function () use ($backend) {
        $w = world($backend);
        [$fm] = fmFor($w, 'alice');
        $w['dm']->disk('local')->write('src/a.txt', 'x');
        $w['dm']->disk('local')->write('out/deep/b.txt', 'y'); // written behind the index's back
        check(!isset($w['meta']->dirsCreated('local')['out/deep']), 'precondition: not indexed');
        $fm->attachDerivedFile('local', 'src/a.txt', 'out/deep/b.txt');
        $dirs = $w['meta']->dirsCreated('local');
        check(isset($dirs['out']) && isset($dirs['out/deep']), 'derived file folders are tracked');
    });
    test("$backend: N4: attachDerivedFile is a no-op when src === dst", function () use ($backend) {
        $w = world($backend);
        [$fm] = fmFor($w, 'alice');
        $w['dm']->disk('local')->write('out/c.txt', 'x');
        $fm->attachDerivedFile('local', 'out/c.txt', 'out/c.txt');
        check(!isset($w['meta']->dirsCreated('local')['out']), 'an in-place write derives nothing, so nothing is indexed');
    });
    test("$backend: N4: attachCopiedFile indexes the destination's folders", function () use ($backend) {
        $w = world($backend);
        [$fm] = fmFor($w, 'alice');
        $w['dm']->disk('local')->write('s.txt', 'x');
        $w['dm']->disk('local')->write('bk/2026/s.txt', 'x');
        $fm->attachCopiedFile('local', 's.txt', 'local', 'bk/2026/s.txt');
        $dirs = $w['meta']->dirsCreated('local');
        check(isset($dirs['bk']) && isset($dirs['bk/2026']), 'copied file folders are tracked');
    });

    // ───────────────────────── N5: upload() limits, dedupe, collision, cleanup ─────────────────────────

    test("$backend: N5: strip_exif is skipped above STRIP_EXIF_MAX and applied below it", function () use ($backend) {
        $w = world($backend);
        [$fm, $c] = fmFor($w, 'alice');
        $c->stripExif = true;
        $c->maxUploadMb = 200;
        $jpg = jpegWithExif();
        $big = up($fm, 'big.jpg', $jpg, 65 * 1048576); // declared size over the 64 MB cap
        check(!isset($big['exif_stripped']), 'over the cap: not stripped');
        check($w['dm']->disk('local')->read('big.jpg') === $jpg, 'over the cap: bytes untouched');
        $small = up($fm, 'small.jpg', $jpg);
        check(($small['exif_stripped'] ?? false) === true, 'under the cap: stripped');
        $after = $w['dm']->disk('local')->read('small.jpg');
        check(strlen($after) < strlen($jpg) && !str_contains($after, "N\0\0\0"), 'GPS data is gone');
    });
    test("$backend: N5: auto_optimize is skipped above AUTO_OPTIMIZE_MAX and applied below it", function () use ($backend, $optimize) {
        $w = world($backend);
        [$fm, $c] = fmFor($w, 'alice');
        $c->autoOptimize = true;
        $c->maxUploadMb = 200;
        $calls = 0;
        $fm->setUploadOptimizer(function (string $b, int $q) use (&$calls) { $calls++; return ['data' => 'w', 'ext' => 'webp']; });
        $big = up($fm, 'big.jpg', pngBytes(), 41 * 1048576); // declared size over the 40 MB cap
        check($calls === 0 && $big['name'] === 'big.jpg', 'over the cap: optimizer not called');
        $small = up($fm, 'small.jpg', pngBytes());
        check($calls === 1 && $small['name'] === 'small.webp', 'under the cap: optimized');
    });
    test("$backend: N5: force_upload bypasses the dedupe refusal, a plain re-upload does not", function () use ($backend) {
        $w = world($backend);
        [$fm, $c] = fmFor($w, 'alice');
        $c->dedupeUploads = true;
        up($fm, 'orig.txt', 'same bytes');
        $dup = up($fm, 'copy.txt', 'same bytes');
        check(($dup['duplicate'] ?? false) === true, 'dedupe reports the duplicate');
        check(!$w['dm']->disk('local')->fileExists('copy.txt'), 'and writes nothing');
        $tmp = tempnam(sys_get_temp_dir(), 'ff-ug');
        file_put_contents($tmp, 'same bytes');
        $res = $fm->upload('local', '', ['name' => 'copy.txt', 'tmp_name' => $tmp, 'size' => 10], true);
        @unlink($tmp);
        check(empty($res['duplicate']) && $w['dm']->disk('local')->fileExists('copy.txt'), 'force_upload writes the copy');
    });
    test("$backend: N5: collision=reject judges the target AFTER the optimize rename", function () use ($backend, $optimize) {
        $w = world($backend);
        [$fm, $c] = fmFor($w, 'alice');
        up($fm, 'pic.webp', 'existing');
        $c->autoOptimize = true;
        $c->uploadCollision = 'reject';
        $fm->setUploadOptimizer($optimize());
        expectCode(fn() => up($fm, 'pic.jpg', pngBytes()), 'name_conflict');
        check($w['dm']->disk('local')->read('pic.webp') === 'existing', 'existing file untouched');
    });
    test("$backend: N5: collision=rename picks a free name after the optimize rename", function () use ($backend, $optimize) {
        $w = world($backend);
        [$fm, $c] = fmFor($w, 'alice');
        up($fm, 'pic.webp', 'existing');
        $c->autoOptimize = true;
        $fm->setUploadOptimizer($optimize());
        $res = up($fm, 'pic.jpg', pngBytes());
        check($res['name'] === 'pic (1).webp', 'got ' . $res['name']);
        check($w['dm']->disk('local')->read('pic.webp') === 'existing', 'existing file untouched');
    });
    test("$backend: N5: a failed bookkeeping step removes the NEW upload (no ownerless orphan)", function () use ($backend) {
        $w = world($backend);
        [$fm] = fmFor($w, 'alice');
        $w['meta']->failSave = true;
        try { up($fm, 'new.txt', 'bytes'); throw new RuntimeException('expected the upload to fail'); }
        catch (RuntimeException $e) { check($e->getMessage() === 'bookkeeping failed', 'unexpected: ' . $e->getMessage()); }
        check(!$w['dm']->disk('local')->fileExists('new.txt'), 'the half-written new file is deleted');
    });
    test("$backend: N5: a failed bookkeeping step keeps the file an OVERWRITE replaced", function () use ($backend) {
        $w = world($backend);
        [$fm, $c] = fmFor($w, 'alice');
        up($fm, 'old.txt', 'v1');
        $c->uploadCollision = 'overwrite';
        $w['meta']->failSave = true;
        try { up($fm, 'old.txt', 'v2'); throw new RuntimeException('expected the upload to fail'); }
        catch (RuntimeException $e) { check($e->getMessage() === 'bookkeeping failed', 'unexpected: ' . $e->getMessage()); }
        check($w['dm']->disk('local')->fileExists('old.txt'), 'a pre-existing file is never deleted by the cleanup');
    });
}

// ───────────────────────── N2: presign() facade guards (fake S3, JSON metadata) ─────────────────────────

test('N2: presign PUT needs write, GET needs read', function () {
    [$ro] = s3World('json', ['read']);
    expectCode(fn() => $ro->presign('s3', 'new.txt', 'PUT', 300, 1), 'permission_denied', 'read-only token mints no PUT URL');
    expectCode(fn() => $ro->presign('s3', 'new.txt', 'POST', 300, 1), 'permission_denied', 'nor a POST policy');
    [$wo] = s3World('json', ['write']);
    expectCode(fn() => $wo->presign('s3', 'one.txt', 'GET', 300), 'permission_denied', 'write-only token mints no GET URL');
    [$ok] = s3World('json', ['read', 'write']);
    expectCode(fn() => $ok->presign('s3', 'new.txt', 'PUT', 300, 1), 'OK');
    expectCode(fn() => $ok->presign('s3', 'one.txt', 'GET', 300), 'OK');
});
test('N2: presign refuses system and hidden paths for PUT, POST and GET', function () {
    [$fm] = s3World('json');
    foreach (['PUT', 'POST', 'GET'] as $m) {
        expectCode(fn() => $fm->presign('s3', '_fluxfiles/audit.jsonl', $m, 300, 1), 'system_path', "$m system path");
        expectCode(fn() => $fm->presign('s3', '.secret/a.txt', $m, 300, 1), 'path_denied', "$m hidden path");
    }
});
test('N2: presign PUT onto a held object is refused', function () {
    [$fm, $c] = s3World('json', ['read', 'write'], 'overwrite', ['one.txt']);
    expectCode(fn() => $fm->presign('s3', 'one.txt', 'PUT', 300, 1), 'legal_hold_active', 'PUT');
    expectCode(fn() => $fm->presign('s3', 'one.txt', 'POST', 300, 1), 'legal_hold_active', 'POST');
    [$free] = s3World('json', ['read', 'write'], 'overwrite');
    expectCode(fn() => $free->presign('s3', 'one.txt', 'PUT', 300, 1), 'OK', 'control: unheld overwrite is fine');
});
test('N2: presign clamps the TTL (GET 24 h, PUT 15 min)', function () {
    [$fm] = s3World('json');
    $get = $fm->presign('s3', 'one.txt', 'GET', 10 ** 9);
    check($get['expires_at'] - time() <= 86400 + 2, 'GET TTL is capped at 24 h, got ' . ($get['expires_at'] - time()));
    check($get['expires_at'] - time() >= 86400 - 5, 'GET TTL is capped, not zeroed');
    $put = $fm->presign('s3', 'new.txt', 'PUT', 10 ** 9, 1);
    check($put['expires_at'] - time() <= 900 + 2, 'PUT TTL is capped at 15 min, got ' . ($put['expires_at'] - time()));
    $def = $fm->presign('s3', 'one.txt', 'GET', 0);
    check($def['expires_at'] - time() > 3000 && $def['expires_at'] - time() <= 3602, 'ttl < 1 falls back to 1 h');
});

// ───────────────────────── N3: chunk-init owner header (S3 + JSON metadata) ─────────────────────────

test('N3: chunkInitMetadata carries the uploader as the multipart owner header', function () {
    [$fm] = s3World('json');
    $m = $fm->chunkInitMetadata('s3', 'a.txt');
    check($m !== [] && in_array('alice', array_values($m), true), 'owner header present: ' . json_encode($m));
});
test('N3: chunkInitMetadata is empty on a local disk', function () {
    $w = world('json');
    [$fm] = fmFor($w, 'alice');
    check($fm->chunkInitMetadata('local', 'a.txt') === [], 'no object headers off S3');
});

echo "\nTotal: " . ($passed + $failed) . "  Passed: $passed  Failed: $failed\n";
exit($failed > 0 ? 1 : 0);
