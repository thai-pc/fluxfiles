<?php

declare(strict_types=1);

/**
 * PR FM-0 (PLAN-3.6-FILEMANAGER): pins TODAY's error precedence of the FileManager
 * write paths, so the WriteGuard refactor (FM-3..FM-5) changes it only on purpose.
 *
 * Intended order: disk > perm > feature claim > scope > root > system > hidden >
 * name rules > target > owner > hold > quota > scan > version > write.
 *
 * Two kinds of case:
 *   - "pin"        the current order is also the intended one; it must not move.
 *   - "KNOWN GAP"  the current order is a bug (none left: P1..P12 are fixed). The
 *                  expectation documents the CURRENT behaviour and carries a
 *                  `// FLIP:` comment naming the PR that fixes it. When that PR
 *                  lands, flip the assertion to the intended outcome.
 */

require_once __DIR__ . '/../../vendor/autoload.php';

use FluxFiles\{ApiException, Claims, DiskManager, FileManager, QuotaManager, StorageMetadataHandler};
use FluxFiles\Db\{Connection, DbMetadataHandler, MigrationRunner};

$failed = 0;
$passed = 0;
$roots = [];

function check(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }

/** Error code of the ApiException $fn throws, or 'OK' when it completes. */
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

/** @return array{0:FileManager,1:DiskManager,2:Claims,3:object,4:string} fm, dm, claims, meta, root of disk "local" */
function fixture(string $backend, array $perms = ['read', 'write', 'delete']): array {
    global $roots;
    $root = sys_get_temp_dir() . '/ff-guard-order-' . bin2hex(random_bytes(8));
    $roots[] = $root;
    $dm = new DiskManager([
        'local' => ['driver' => 'local', 'root' => $root . '/a', 'url' => '/s'],
        'other' => ['driver' => 'local', 'root' => $root . '/b', 'url' => '/s'],
    ]);
    if ($backend === 'db') {
        $db = new Connection('sqlite::memory:');
        (new MigrationRunner($db))->migrate(__DIR__ . '/../../db/migrations');
        $meta = new DbMetadataHandler($db, $dm);
    } else {
        $meta = new StorageMetadataHandler($dm);
    }
    $claims = new Claims('alice', $perms, ['local', 'other'], '', 50, null, 0);
    $claims->allowCodeEdit = true;
    $fm = new FileManager($dm, $claims, $meta);
    $fm->setQuotaManager(new QuotaManager($dm));
    return [$fm, $dm, $claims, $meta, $root . '/a'];
}
function up(FileManager $fm, string $path, string $name, string $text = 'x', ?int $size = null): array {
    $tmp = tempnam(sys_get_temp_dir(), 'ff-go');
    file_put_contents($tmp, $text);
    try { return $fm->upload('local', $path, ['name' => $name, 'tmp_name' => $tmp, 'size' => $size ?? strlen($text)]); }
    finally { @unlink($tmp); }
}
function pngBytes(): string {
    $im = imagecreatetruecolor(40, 30);
    ob_start(); imagepng($im); return (string) ob_get_clean();
}
/** @return list<string> every regular file under $dir, relative. */
function filesUnder(string $dir): array {
    $out = [];
    if (!is_dir($dir)) return $out;
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $f) {
        if ($f->isFile()) $out[] = substr($f->getPathname(), strlen($dir) + 1);
    }
    return $out;
}

foreach (['json', 'db'] as $backend) {
    if ($backend === 'db' && !extension_loaded('pdo_sqlite')) { echo "SKIP SQLite unavailable\n"; continue; }

    // ───────────────────────── upload: D P E SF V Z Q SC Y FL H T O L ─────────────────────────

    test("$backend: upload: disk before perm", function () use ($backend) {
        [$fm] = fixture($backend, ['read']);
        expectCode(fn() => $fm->upload('nope', '', ['name' => 'a.txt', 'tmp_name' => '/x', 'size' => 1]), 'disk_denied');
    });
    test("$backend: upload: perm before name rules", function () use ($backend) {
        [$fm] = fixture($backend, ['read']);
        expectCode(fn() => up($fm, '', 'a<b.php'), 'permission_denied');
    });
    test("$backend: upload: allowed_ext before dangerous ext before name chars", function () use ($backend) {
        [$fm, , $c] = fixture($backend);
        $c->allowedExt = ['txt'];
        expectCode(fn() => up($fm, '', 'a<b.php'), 'ext_not_allowed', 'E before SF/V');
        $c->allowedExt = null;
        expectCode(fn() => up($fm, '', 'a<b.php'), 'ext_dangerous', 'SF before V');
    });
    test("$backend: upload: name chars before size before quota", function () use ($backend) {
        [$fm, , $c] = fixture($backend);
        expectCode(fn() => up($fm, '', 'a<b.txt', 'x', 51 * 1048576), 'name_invalid', 'V before Z');
        $c->maxFiles = 1;
        expectCode(fn() => up($fm, '', 'ok.txt', 'x', 51 * 1048576), 'upload_too_large', 'Z before Q');
    });
    test("$backend: upload: quota before scan", function () use ($backend) {
        [$fm, $dm, $c] = fixture($backend);
        $dm->disk('local')->write('one.txt', '1');
        $c->maxFiles = 1;
        $scans = 0;
        $fm->setVirusScanner(function () use (&$scans) { $scans++; return ['clean' => false, 'threat' => 'T']; });
        expectCode(fn() => up($fm, '', 'two.txt'), 'too_many_files');
        check($scans === 0, 'a quota-refused upload must not be scanned');
    });
    test("$backend: upload: virus scan before DLP scan", function () use ($backend) {
        [$fm] = fixture($backend);
        $fm->setVirusScanner(fn() => ['clean' => false, 'threat' => 'T']);
        $fm->setDlpScanner(fn() => ['clean' => false, 'entities' => ['x']]);
        expectCode(fn() => up($fm, '', 'a.txt'), 'virus_detected');
    });
    test("$backend: upload: system path refused", function () use ($backend) {
        [$fm] = fixture($backend);
        expectCode(fn() => up($fm, '_fluxfiles', 'a.txt'), 'system_path');
    });
    test("$backend: upload: collision=reject before owner", function () use ($backend) {
        [$fm, $dm, $c, $meta] = fixture($backend);
        $dm->disk('local')->write('a.txt', 'bob');
        $meta->save('local', 'a.txt', ['uploaded_by' => 'bob']);
        $c->ownerOnly = true; $c->uploadCollision = 'reject';
        expectCode(fn() => up($fm, '', 'a.txt'), 'name_conflict', 'T before O');
        $c->uploadCollision = 'overwrite';
        expectCode(fn() => up($fm, '', 'a.txt'), 'owner_only');
    });

    // P1 (fixed in FM-4): the scan runs after Y/FL/H/T/O/L, so a write that is refused anyway
    // no longer costs a clamd/DLP pass; the index write (trackParents) runs after the write.
    test("$backend: P1: upload scans only after the system/owner checks", function () use ($backend) {
        [$fm, $dm, $c, $meta] = fixture($backend);
        $scans = 0;
        $fm->setVirusScanner(function () use (&$scans) { $scans++; return ['clean' => false, 'threat' => 'T']; });
        expectCode(fn() => up($fm, '_fluxfiles', 'a.txt'), 'system_path', 'Y before SC');
        check($scans === 0, 'P1: a system-path upload is not scanned');

        $scans = 0;
        $dm->disk('local')->write('a.txt', 'bob');
        $meta->save('local', 'a.txt', ['uploaded_by' => 'bob']);
        $c->ownerOnly = true; $c->uploadCollision = 'overwrite';
        expectCode(fn() => up($fm, '', 'a.txt'), 'owner_only', 'O before SC');
        check($scans === 0, 'P1: an owner_only refusal is not scanned');
        $c->ownerOnly = false;
        expectCode(fn() => up($fm, '', 'fresh.txt'), 'virus_detected', 'a permitted upload is still scanned');
        check($scans === 1, 'P1: scanner runs once for an upload that passed every check');
    });
    test("$backend: P1: a refused upload leaves no folder-index entry", function () use ($backend) {
        [$fm, $dm, $c, $meta] = fixture($backend);
        if (!method_exists($meta, 'dirsCreated')) { echo "SKIP no dirsCreated()\n"; return; }
        $dm->disk('local')->write('newdir/a.txt', 'bob');
        $meta->save('local', 'newdir/a.txt', ['uploaded_by' => 'bob']);
        $c->ownerOnly = true; $c->uploadCollision = 'overwrite';
        expectCode(fn() => up($fm, 'newdir', 'a.txt'), 'owner_only');
        check(!in_array('newdir', array_map('strval', array_keys($meta->dirsCreated('local'))), true), 'P1: bookkeeping runs only after the write, so a refused upload leaves no entry');
        $c->ownerOnly = false;
        up($fm, 'newdir', 'b.txt');
        check(in_array('newdir', array_map('strval', array_keys($meta->dirsCreated('local'))), true), 'P1: a successful upload still indexes its folder');
    });

    // ───────────────────────── putContent: D F P Y H O L E Z Q SC K W ─────────────────────────

    test("$backend: putContent: feature claim before perm before system path", function () use ($backend) {
        [$fm, , $c] = fixture($backend, ['read']);
        $c->allowCodeEdit = false;
        expectCode(fn() => $fm->putContent('local', 'a.txt', 'x'), 'edit_forbidden', 'F before P');
        $c->allowCodeEdit = true;
        expectCode(fn() => $fm->putContent('local', '_fluxfiles/a.txt', 'x'), 'permission_denied', 'P before Y');
    });
    test("$backend: putContent: system before owner before quota before scan", function () use ($backend) {
        [$fm, $dm, $c, $meta] = fixture($backend);
        expectCode(fn() => $fm->putContent('local', '_fluxfiles/a.txt', 'x'), 'system_path');
        $dm->disk('local')->write('b.txt', 'bob');
        $meta->save('local', 'b.txt', ['uploaded_by' => 'bob']);
        $c->ownerOnly = true;
        $scans = 0;
        $fm->setVirusScanner(function () use (&$scans) { $scans++; return ['clean' => false, 'threat' => 'T']; });
        expectCode(fn() => $fm->putContent('local', 'b.txt', 'x'), 'owner_only', 'O before SC');
        $c->ownerOnly = false; $c->maxStorageMb = 1;
        $dm->disk('local')->write('c.txt', 'c');
        expectCode(fn() => $fm->putContent('local', 'c.txt', str_repeat('a', 2 * 1048576)), 'quota_exceeded', 'Q before SC');
        check($scans === 0, 'refused edits must not be scanned');
        expectCode(fn() => $fm->putContent('local', 'c.txt', 'x'), 'virus_detected');
        check($dm->disk('local')->read('c.txt') === 'c', 'scan refusal must not write');
    });

    // ───────────────────────── chunk preflight: D P S Y V E SF Z T O L Q ─────────────────────────

    test("$backend: validateChunkUpload: name rules before collision before owner before quota", function () use ($backend) {
        [$fm, $dm, $c, $meta] = fixture($backend);
        expectCode(fn() => $fm->validateChunkUpload('local', '_fluxfiles/a.txt', 1), 'system_path', 'Y');
        expectCode(fn() => $fm->validateChunkUpload('local', 'a<b.txt', 1), 'name_invalid', 'V');
        $dm->disk('local')->write('a.txt', 'bob');
        $meta->save('local', 'a.txt', ['uploaded_by' => 'bob']);
        $c->ownerOnly = true;
        expectCode(fn() => $fm->validateChunkUpload('local', 'a.txt', 1), 'name_conflict', 'T before O (rename policy, no resolve)');
        $c->uploadCollision = 'overwrite';
        expectCode(fn() => $fm->validateChunkUpload('local', 'a.txt', 1), 'owner_only', 'O before Q');
    });

    // P5 (fixed in FM-4): a chunk upload with collision=overwrite used to replace a versioned file with
    // neither a snapshot nor a refusal; it now refuses like presign (chunk_overwrite_versioned).
    test("$backend: P5: chunk overwrite of a versioned file is refused", function () use ($backend) {
        [$fm, $dm, $c] = fixture($backend);
        $dm->disk('local')->write('a.txt', 'old');
        $c->uploadCollision = 'overwrite';
        $snapshots = 0;
        $fm->setVersionKeeper(function () use (&$snapshots) { $snapshots++; return null; });
        expectCode(fn() => $fm->validateChunkUpload('local', 'a.txt', 3), 'chunk_overwrite_versioned', 'P5');
        expectCode(fn() => $fm->validateChunkUpload('local', 'new.txt', 3), 'OK', 'a new key is fine');
        // The tus finish writes through upload(), which snapshots itself: not refused.
        expectCode(fn() => $fm->validateChunkUpload('local', 'a.txt', 3, false, true), 'OK', 'tus preflight');
        check($snapshots === 0, 'P5: the preflight itself takes no snapshot');
    });

    // FM-4 review follow-up: the tus finish (and url import) write through upload(); an
    // overwrite of a versioned file is snapshotted there and scanned exactly once, with
    // dedupe_uploads on as well.
    test("$backend: upload overwrite of a versioned file snapshots and scans once (tus finish)", function () use ($backend) {
        [$fm, $dm, $c] = fixture($backend);
        $dm->disk('local')->write('a.txt', 'old');
        $c->uploadCollision = 'overwrite';
        $c->dedupeUploads = true;
        $snapshots = 0; $scans = 0;
        $fm->setVersionKeeper(function () use (&$snapshots) { $snapshots++; return null; });
        $fm->setVirusScanner(function () use (&$scans) { $scans++; return ['clean' => true]; });
        up($fm, '', 'a.txt', 'new');
        check($snapshots === 1, "snapshot taken once, got $snapshots");
        check($scans === 1, "scanned once, got $scans");
        check($dm->disk('local')->read('a.txt') === 'new', 'bytes replaced');
    });

    // ───────────────────────── presign: P4 ─────────────────────────

    // P4 (fixed in FM-4): presign used to count quotaCheck(bytes, files=0) and only when max_storage > 0,
    // so a tenant limited only by max_files could exceed it. It now counts the new file like the chunk preflight.
    test("$backend: P4: presign enforces max_files like the chunk preflight", function () use ($backend) {
        [$fm, $dm, $c] = fixture($backend);
        $dm->disk('local')->write('one.txt', '1');
        $c->maxFiles = 1;
        expectCode(fn() => $fm->validateChunkUpload('local', 'two.txt', 1), 'too_many_files', 'chunk path counts the new file');
        // Fake S3 whose bucket already holds one object under the tenant prefix.
        $mk = function (int $maxFiles, string $collision = 'rename') {
            $dm2 = new DiskManager(['s3' => ['driver' => 's3', 'bucket' => 'b', 'region' => 'us-east-1', 'key' => 'k', 'secret' => 's']]);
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
                $p = new ReflectionProperty($dm2, $prop);
                $p->setAccessible(true);
                $p->setValue($dm2, $val);
            }
            $c2 = new Claims('alice', ['read', 'write'], ['s3'], '', 50, null, 0);
            $c2->maxFiles = $maxFiles;
            $c2->uploadCollision = $collision;
            $fm2 = new FileManager($dm2, $c2, new StorageMetadataHandler($dm2));
            $fm2->setQuotaManager(new QuotaManager($dm2));
            return $fm2;
        };
        expectCode(fn() => $mk(1)->presign('s3', 'two.txt', 'PUT', 300, 1), 'too_many_files', 'P4: PUT counts the new file');
        expectCode(fn() => $mk(1)->presign('s3', 'two.txt', 'POST', 300, 1), 'too_many_files', 'P4: POST counts the new file');
        expectCode(fn() => $mk(2)->presign('s3', 'two.txt', 'PUT', 300, 1), 'OK', 'room for one more');
        expectCode(fn() => $mk(1, 'overwrite')->presign('s3', 'one.txt', 'PUT', 300, 1), 'OK', 'an overwrite adds no file');
    });
    // P2 (fixed in FM-4): the auto-optimize rename (.jpg -> .webp is one byte longer) is judged by
    // the name character/length rules too, not only by allowed_ext / dangerous-ext.
    test("$backend: P2: auto-optimize rename is judged by the name rules", function () use ($backend) {
        [$fm, $dm, $c] = fixture($backend);
        $c->autoOptimize = true;
        $fm->setUploadOptimizer(fn(string $bytes, int $q) => ['data' => 'w', 'ext' => 'webp']);
        $long = str_repeat('n', 236) . '.jpg'; // 240 bytes -> 241 once renamed to .webp
        expectCode(fn() => up($fm, '', $long, pngBytes()), 'name_too_long', 'P2');
        check(!$dm->disk('local')->fileExists($long) && !$dm->disk('local')->fileExists(substr($long, 0, -4) . '.webp'), 'P2: nothing written');
        $res = up($fm, '', 'ok.jpg', pngBytes());
        check($res['name'] === 'ok.webp', 'a legal rename still works');
    });
    // P3 (hardened in FM-4): uniqueName() already cuts the base to stay inside the length limit, so the
    // plan's overflow could not actually happen; the renamed key now also goes through every name rule
    // (WriteGuard::uploadTarget) as a safety net. A 240-byte name that collides still gets a legal name.
    test("$backend: P3: collision rename of a 240-byte name stays inside the limit", function () use ($backend) {
        [$fm, $dm] = fixture($backend);
        $long = str_repeat('n', 236) . '.txt'; // 240 bytes: valid on its own
        $dm->disk('local')->write($long, 'x');
        $res = up($fm, '', $long);
        check($res['name'] !== $long && strlen($res['name']) <= 240, 'renamed to a legal name: ' . strlen($res['name']));
    });

    // ───────────────────────── writeScopedFile / Stream: P7 P8 ─────────────────────────

    test("$backend: writeScopedFile: perm, then scope/system, then scan, then write", function () use ($backend) {
        [$fm, $dm, $c] = fixture($backend, ['read']);
        expectCode(fn() => $fm->writeScopedFile('local', '_fluxfiles/a.txt', 'x'), 'permission_denied');
        [$fm, $dm, $c] = fixture($backend);
        expectCode(fn() => $fm->writeScopedFile('local', '_fluxfiles/a.txt', 'x'), 'system_path');
        $c->maxStorageMb = 1;
        $fm->setVirusScanner(fn() => ['clean' => false, 'threat' => 'T']);
        expectCode(fn() => $fm->writeScopedFile('local', 'a.txt', str_repeat('a', 2 * 1048576)), 'quota_exceeded', 'Q before SC');
        expectCode(fn() => $fm->writeScopedFile('local', 'a.txt', 'x'), 'virus_detected');
        check(!$dm->disk('local')->fileExists('a.txt'), 'scan refusal must not write');
    });
    // P7 (fixed in FM-3): WriteGuard::check() adds the show_hidden check and the name-character /
    // length rules that writeScopedFile used to leave to the module's validateUserPath().
    test("$backend: P7: writeScopedFile enforces show_hidden and name rules", function () use ($backend) {
        [$fm, $dm] = fixture($backend);
        expectCode(fn() => $fm->writeScopedFile('local', '.secret/a.txt', 'x'), 'path_denied', 'P7: hidden path');
        expectCode(fn() => $fm->writeScopedFile('local', 'a<b.txt', 'x'), 'name_invalid', 'P7: invalid chars');
        expectCode(fn() => $fm->writeScopedFile('local', str_repeat('n', 300) . '.txt', 'x'), 'name_too_long', 'P7: length');
        $stream = fopen('php://memory', 'r+'); fwrite($stream, 'x'); rewind($stream);
        expectCode(fn() => $fm->writeScopedStream('local', '.secret/a.txt', $stream), 'path_denied', 'P7: stream, hidden path');
        check(!$dm->disk('local')->fileExists('a<b.txt') && !$dm->disk('local')->fileExists('.secret/a.txt'), 'P7: nothing written');
        // writeScopedStream copies existing objects (Backup): legacy names must keep working.
        $s2 = fopen('php://memory', 'r+'); fwrite($s2, 'x'); rewind($s2);
        $fm->writeScopedStream('local', 'legacy:name?.txt', $s2);
        check($dm->disk('local')->fileExists('legacy:name?.txt'), 'stream with a legacy name is written');
        expectCode(fn() => $fm->writeScopedFile('local', 'legacy:name2.txt', 'x'), 'name_invalid', 'file with ":" is refused');
        expectCode(fn() => $fm->mkdir('local', 'a<b'), 'name_invalid');
    });
    // P8 (fixed in FM-3): WriteGuard::check() always runs owner_only, so a module that
    // forgot assertCanModifyScopedPath() can no longer overwrite another user's file.
    test("$backend: P8: writeScopedFile enforces owner_only", function () use ($backend) {
        [$fm, $dm, $c, $meta] = fixture($backend);
        $dm->disk('local')->write('b.txt', 'bob');
        $meta->save('local', 'b.txt', ['uploaded_by' => 'bob']);
        $c->ownerOnly = true;
        expectCode(fn() => $fm->putContent('local', 'b.txt', 'mine'), 'owner_only', 'putContent enforces it');
        expectCode(fn() => $fm->writeScopedFile('local', 'b.txt', 'mine'), 'owner_only', 'P8');
        check($dm->disk('local')->read('b.txt') === 'bob', 'P8: bytes were not replaced');
        $stream = fopen('php://memory', 'r+'); fwrite($stream, 'mine'); rewind($stream);
        expectCode(fn() => $fm->writeScopedStream('local', 'b.txt', $stream), 'owner_only', 'P8: stream');
        check($dm->disk('local')->read('b.txt') === 'bob', 'P8: stream did not replace the bytes');
        // A new file, and the user's own file, are still writable.
        $fm->writeScopedFile('local', 'new.txt', 'ok');
        $meta->save('local', 'new.txt', ['uploaded_by' => 'alice']);
        $fm->writeScopedFile('local', 'new.txt', 'ok2');
        check($dm->disk('local')->read('new.txt') === 'ok2', 'own file overwritten');
    });

    // ───────────────────────── relocations: P6, P11, order ─────────────────────────

    test("$backend: move/copy: system before owner before target before extension", function () use ($backend) {
        [$fm, $dm, $c, $meta] = fixture($backend);
        $fs = $dm->disk('local');
        $fs->write('a.txt', 'a'); $fs->write('taken.png', 't');
        expectCode(fn() => $fm->move('local', '_fluxfiles/x', 'b.txt'), 'system_path', 'Y');
        expectCode(fn() => $fm->move('local', 'a.txt', '_fluxfiles/b.txt'), 'system_path', 'Y on destination');
        expectCode(fn() => $fm->move('local', 'a.txt', 'taken.png'), 'name_exists', 'T before RX (move)');
        $meta->save('local', 'a.txt', ['uploaded_by' => 'bob']);
        $c->ownerOnly = true;
        expectCode(fn() => $fm->move('local', 'a.txt', '_fluxfiles/b.txt'), 'owner_only', 'O before the destination checks');
    });
    // P11 (fixed in FM-5): copy now checks the extension before target-exists, like crossCopy/crossMove.
    test("$backend: P11: copy and crossCopy answer a double violation alike", function () use ($backend) {
        [$fm, $dm] = fixture($backend);
        $dm->disk('local')->write('a.txt', 'a'); $dm->disk('local')->write('taken.png', 't');
        $dm->disk('other')->write('taken.png', 't');
        expectCode(fn() => $fm->copy('local', 'a.txt', 'taken.png'), 'ext_changed');
        expectCode(fn() => $fm->crossCopy('local', 'a.txt', 'other', 'taken.png'), 'ext_changed');
        expectCode(fn() => $fm->crossMove('local', 'a.txt', 'other', 'taken.png'), 'ext_changed');
    });
    // P6 (fixed in FM-5): the destination leaf gets the name-character/length check.
    test("$backend: P6: relocation destination gets the name rules", function () use ($backend) {
        [$fm, $dm] = fixture($backend);
        $fs = $dm->disk('local');
        $fs->write('a.txt', 'a');
        expectCode(fn() => $fm->rename('local', 'a.txt', 'a<b.txt'), 'name_invalid', 'rename checks V');
        $long = str_repeat('n', 241) . '.txt';
        expectCode(fn() => $fm->rename('local', 'a.txt', $long), 'name_too_long', 'rename checks V');
        expectCode(fn() => $fm->copy('local', 'a.txt', 'c<d.txt'), 'name_invalid', 'P6 copy');
        expectCode(fn() => $fm->copy('local', 'a.txt', $long), 'name_too_long', 'P6 copy, too long');
        expectCode(fn() => $fm->crossCopy('local', 'a.txt', 'other', 'c<d.txt'), 'name_invalid', 'P6 crossCopy');
        expectCode(fn() => $fm->crossMove('local', 'a.txt', 'other', 'e<f.txt'), 'name_invalid', 'P6 crossMove');
        $fs->write('m.txt', 'm');
        expectCode(fn() => $fm->move('local', 'm.txt', 'g<h.txt'), 'name_invalid', 'P6 move');
        check($fs->fileExists('m.txt') && !$fs->fileExists('g<h.txt'), 'P6: nothing was moved');
    });

    // A legacy name (written out-of-band) must stay relocatable when the leaf is kept; a NEW bad leaf is refused.
    test("$backend: P6: legacy leaf survives a relocation that keeps it", function () use ($backend) {
        [$fm, $dm] = fixture($backend);
        $fs = $dm->disk('local');
        foreach (['a:b.txt', 'dir:x/f.txt'] as $k) { $fs->write($k, 'x'); }
        $fs->createDirectory('dest'); $fs->createDirectory('dest2');
        expectCode(fn() => $fm->copy('local', 'a:b.txt', 'dest/a:b.txt'), 'OK', 'copy keeps leaf');
        expectCode(fn() => $fm->crossCopy('local', 'a:b.txt', 'other', 'dest/a:b.txt'), 'OK', 'crossCopy keeps leaf');
        expectCode(fn() => $fm->copy('local', 'a:b.txt', 'dest/c:d.txt'), 'name_invalid', 'copy new bad leaf');
        expectCode(fn() => $fm->crossCopy('local', 'a:b.txt', 'other', 'dest/c:d.txt'), 'name_invalid', 'crossCopy new bad leaf');
        expectCode(fn() => $fm->crossMove('local', 'a:b.txt', 'other', 'dest2/c:d.txt'), 'name_invalid', 'crossMove new bad leaf');
        expectCode(fn() => $fm->move('local', 'a:b.txt', 'dest/c:d.txt'), 'name_invalid', 'move new bad leaf');
        expectCode(fn() => $fm->rename('local', 'a:b.txt', 'c:d.txt'), 'name_invalid', 'rename new bad leaf');
        expectCode(fn() => $fm->crossMove('local', 'a:b.txt', 'other', 'dest2/a:b.txt'), 'OK', 'crossMove keeps leaf');
        $fs->write('m:n.txt', 'x');
        expectCode(fn() => $fm->move('local', 'm:n.txt', 'dest2/m:n.txt'), 'OK', 'move keeps leaf');
        expectCode(fn() => $fm->move('local', 'dir:x', 'dest2/dir:x'), 'OK', 'legacy folder keeps leaf');
        $fs->write('dir:y/f.txt', 'x');
        expectCode(fn() => $fm->move('local', 'dir:y', 'dest2/dir:z'), 'name_invalid', 'folder new bad leaf');
        expectCode(fn() => $fm->move('local', 'dest2/m:n.txt', 'dest/' . str_repeat('n', 241) . '.txt'), 'name_too_long', 'length always applies');
    });

    // P12 (fixed in FM-5): move() refuses a tenant root as source, like rename().
    test("$backend: P12: move refuses the tenant root", function () use ($backend) {
        [$fm, $dm, $c] = fixture($backend);
        $c->pathPrefix = 'tenant/';
        $dm->disk('local')->write('tenant/a.txt', 'a');
        expectCode(fn() => $fm->rename('local', '', 'x'), 'root_forbidden', 'rename');
        expectCode(fn() => $fm->move('local', '', 'x'), 'root_forbidden', 'P12 move');
    });

    // P16 (decided in FM-5): editing an EXISTING dangerous-extension file stays possible,
    // but only behind allow_code_edit; the edit never creates a file; allowed_ext applies.
    test("$backend: P16: editing an existing .php needs allow_code_edit", function () use ($backend) {
        [$fm, $dm, $c] = fixture($backend);
        $dm->disk('local')->write('x.php', '<?php // v1');
        $c->allowCodeEdit = false;
        expectCode(fn() => $fm->putContent('local', 'x.php', '<?php // v2'), 'edit_forbidden', 'flag off');
        $c->allowCodeEdit = true;
        expectCode(fn() => $fm->putContent('local', 'x.php', '<?php // v2'), 'OK', 'flag on');
        check($dm->disk('local')->read('x.php') === '<?php // v2', 'P16: edit applied');
        expectCode(fn() => $fm->putContent('local', 'new.php', 'x'), 'not_found', 'never creates a file');
        $c->allowedExt = ['txt'];
        expectCode(fn() => $fm->putContent('local', 'x.php', 'x'), 'ext_not_allowed', 'allowed_ext still applies');
    });

    test("$backend: mkdir: name rules before system path", function () use ($backend) {
        [$fm] = fixture($backend, ['read']);
        expectCode(fn() => $fm->mkdir('local', 'a<b'), 'permission_denied');
        [$fm] = fixture($backend);
        expectCode(fn() => $fm->mkdir('local', 'x/a<b'), 'name_invalid');
        expectCode(fn() => $fm->mkdir('local', '_fluxfiles/ok'), 'system_path');
    });

    // P10 (fixed in FM-5): crop judges the destination before it decodes the image.
    test("$backend: P10: crop refuses a taken save-as target before decoding", function () use ($backend) {
        [$fm, $dm] = fixture($backend);
        $dm->disk('local')->write('bad.png', 'not an image');   // would fail to decode
        $dm->disk('local')->write('taken.png', 't');
        expectCode(fn() => $fm->cropImage('local', 'bad.png', 0, 0, 1, 1, 'taken.png'), 'name_exists', 'P10');
        expectCode(fn() => $fm->cropImage('local', 'bad.png', 0, 0, 1, 1, '_fluxfiles/x.png'), 'system_path', 'P10 Y');
    });

    // ───────────────────────── watermark: P9 ─────────────────────────

    // P9 (fixed in FM-5): the in-place burn's backup is written only after the quota and
    // scan checks, so a refused burn leaves no orphan backup.
    test("$backend: P9: refused watermark burn leaves no backup", function () use ($backend) {
        if (!extension_loaded('gd')) { echo "SKIP GD unavailable\n"; return; }
        [$fm, $dm, $c, , $root] = fixture($backend);
        $dm->disk('local')->write('photo.png', pngBytes());
        $fm->setVirusScanner(fn() => ['clean' => false, 'threat' => 'T']);
        $wm = ['type' => 'text', 'text' => 'X', 'x' => 0.1, 'y' => 0.1, 'font_size' => 12, 'opacity' => 0.8, 'color' => '#ffffff'];
        expectCode(fn() => $fm->applyWatermark('local', 'photo.png', $wm), 'virus_detected');
        $orphans = array_filter(filesUnder($root . '/_fluxfiles/originals'), fn($f) => !str_ends_with($f, 'index.html') && !str_ends_with($f, '.htaccess'));
        check(count($orphans) === 0, 'P9: refused burn left ' . count($orphans) . ' backup file(s)');
    });
}

echo "\n$passed passed, $failed failed\n";
exit($failed > 0 ? 1 : 0);
