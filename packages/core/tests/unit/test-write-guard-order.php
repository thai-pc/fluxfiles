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
 *   - "KNOWN GAP"  the current order is a bug (P1, P4..P9 in the plan). The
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

    // KNOWN GAP P1: the scan runs before Y/FL/H/O/L, so a write that is refused anyway
    // still costs a full clamd/DLP pass; the index write (trackParents) runs before O/L.
    test("$backend: KNOWN GAP P1: upload scans before system/owner checks", function () use ($backend) {
        [$fm, $dm, $c, $meta] = fixture($backend);
        $scans = 0;
        $fm->setVirusScanner(function () use (&$scans) { $scans++; return ['clean' => false, 'threat' => 'T']; });
        // FLIP (FM-4): expect 'system_path' and $scans === 0.
        expectCode(fn() => up($fm, '_fluxfiles', 'a.txt'), 'virus_detected', 'scan runs before the system-path check');
        check($scans === 1, 'P1: scanner currently runs once for an upload that is refused anyway');

        $scans = 0;
        $dm->disk('local')->write('a.txt', 'bob');
        $meta->save('local', 'a.txt', ['uploaded_by' => 'bob']);
        $c->ownerOnly = true; $c->uploadCollision = 'overwrite';
        // FLIP (FM-4): expect 'owner_only' and $scans === 0.
        expectCode(fn() => up($fm, '', 'a.txt'), 'virus_detected', 'scan runs before the owner check');
        check($scans === 1, 'P1: scanner currently runs before owner_only');
    });
    test("$backend: KNOWN GAP P1: upload indexes parent folders before the owner check", function () use ($backend) {
        [$fm, $dm, $c, $meta] = fixture($backend);
        if (!method_exists($meta, 'dirsCreated')) { echo "SKIP no dirsCreated()\n"; return; }
        $dm->disk('local')->write('newdir/a.txt', 'bob');
        $meta->save('local', 'newdir/a.txt', ['uploaded_by' => 'bob']);
        $c->ownerOnly = true; $c->uploadCollision = 'overwrite';
        expectCode(fn() => up($fm, 'newdir', 'a.txt'), 'owner_only');
        // FLIP (FM-4): bookkeeping runs only after the write, so a refused upload leaves no entry.
        check(in_array('newdir', array_map('strval', array_keys($meta->dirsCreated('local'))), true), 'P1: refused upload currently leaves a folder-index entry');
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

    // KNOWN GAP P5: a chunk upload with collision=overwrite replaces a versioned file with
    // neither a snapshot nor a refusal; presign refuses the same case (presign_overwrite_versioned).
    test("$backend: KNOWN GAP P5: chunk overwrite of a versioned file is not refused", function () use ($backend) {
        [$fm, $dm, $c] = fixture($backend);
        $dm->disk('local')->write('a.txt', 'old');
        $c->uploadCollision = 'overwrite';
        $snapshots = 0;
        $fm->setVersionKeeper(function () use (&$snapshots) { $snapshots++; return null; });
        // FLIP (FM-4): expect throw 'chunk_overwrite_versioned' (mirrors presign).
        expectCode(fn() => $fm->validateChunkUpload('local', 'a.txt', 3), 'OK', 'P5: no refusal today');
        check($snapshots === 0, 'P5: no snapshot is taken either');
    });

    // ───────────────────────── presign: P4 ─────────────────────────

    // KNOWN GAP P4: presign counts quotaCheck(bytes, files=0) and only when max_storage > 0,
    // so a tenant limited only by max_files can exceed it. The chunk preflight counts the new file.
    test("$backend: KNOWN GAP P4: presign ignores max_files, chunk preflight enforces it", function () use ($backend) {
        [$fm, $dm, $c] = fixture($backend);
        $dm->disk('local')->write('one.txt', '1');
        $c->maxFiles = 1;
        expectCode(fn() => $fm->validateChunkUpload('local', 'two.txt', 1), 'too_many_files', 'chunk path counts the new file');
        $dm2 = new DiskManager(['s3' => [
            'driver' => 's3', 'bucket' => 'b', 'region' => 'us-east-1', 'key' => 'k', 'secret' => 's',
            'endpoint' => 'http://127.0.0.1:1', 'use_path_style_endpoint' => true,
        ]]);
        $c2 = new Claims('alice', ['read', 'write'], ['s3'], '', 50, null, 0);
        $c2->maxFiles = 1;
        $fm2 = new FileManager($dm2, $c2, new StorageMetadataHandler($dm2));
        $fm2->setQuotaManager(new QuotaManager($dm2));
        // FLIP (FM-4): expect 'too_many_files' once presign counts files+1 (needs a listing, so
        // the S3 fake must then serve one; keep this case as the "no quota walk at all" pin until then).
        $res = null;
        $code = outcome(function () use ($fm2, &$res) { $res = $fm2->presign('s3', 'two.txt', 'PUT', 300, 1); });
        check($code === 'OK' && is_array($res) && isset($res['url']), "P4: presign mints a URL without any file-count check (got $code)");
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
    // P11: copy checks target-exists before the extension; crossCopy/crossMove check the extension first.
    test("$backend: P11 pin: copy vs crossCopy order target/extension differs", function () use ($backend) {
        [$fm, $dm] = fixture($backend);
        $dm->disk('local')->write('a.txt', 'a'); $dm->disk('local')->write('taken.png', 't');
        $dm->disk('other')->write('taken.png', 't');
        expectCode(fn() => $fm->copy('local', 'a.txt', 'taken.png'), 'name_exists');
        expectCode(fn() => $fm->crossCopy('local', 'a.txt', 'other', 'taken.png'), 'ext_changed');
        expectCode(fn() => $fm->crossMove('local', 'a.txt', 'other', 'taken.png'), 'ext_changed');
    });
    // KNOWN GAP P6: the destination leaf never gets the name-character/length check.
    test("$backend: KNOWN GAP P6: relocation destination skips name rules", function () use ($backend) {
        [$fm, $dm] = fixture($backend);
        $fs = $dm->disk('local');
        $fs->write('a.txt', 'a');
        expectCode(fn() => $fm->rename('local', 'a.txt', 'a<b.txt'), 'name_invalid', 'rename checks V');
        $long = str_repeat('n', 241) . '.txt';
        expectCode(fn() => $fm->rename('local', 'a.txt', $long), 'name_too_long', 'rename checks V');
        // FLIP (FM-5): each of the four expects 'name_invalid' (and 'name_too_long' for $long).
        expectCode(fn() => $fm->copy('local', 'a.txt', 'c<d.txt'), 'OK', 'P6 copy');
        expectCode(fn() => $fm->copy('local', 'a.txt', $long), 'OK', 'P6 copy, too long');
        expectCode(fn() => $fm->crossCopy('local', 'a.txt', 'other', 'c<d.txt'), 'OK', 'P6 crossCopy');
        expectCode(fn() => $fm->crossMove('local', 'a.txt', 'other', 'e<f.txt'), 'OK', 'P6 crossMove');
        $fs->write('m.txt', 'm');
        expectCode(fn() => $fm->move('local', 'm.txt', 'g<h.txt'), 'OK', 'P6 move');
    });

    test("$backend: mkdir: name rules before system path", function () use ($backend) {
        [$fm] = fixture($backend, ['read']);
        expectCode(fn() => $fm->mkdir('local', 'a<b'), 'permission_denied');
        [$fm] = fixture($backend);
        expectCode(fn() => $fm->mkdir('local', 'x/a<b'), 'name_invalid');
        expectCode(fn() => $fm->mkdir('local', '_fluxfiles/ok'), 'system_path');
    });

    // ───────────────────────── watermark: P9 ─────────────────────────

    // KNOWN GAP P9: an in-place burn writes its backup to _fluxfiles/originals/ BEFORE
    // writeScopedFile()'s quota/scan, so a refused burn leaves an orphan backup no quota counts.
    test("$backend: KNOWN GAP P9: refused watermark burn leaves an orphan backup", function () use ($backend) {
        if (!extension_loaded('gd')) { echo "SKIP GD unavailable\n"; return; }
        [$fm, $dm, $c, , $root] = fixture($backend);
        $dm->disk('local')->write('photo.png', pngBytes());
        $fm->setVirusScanner(fn() => ['clean' => false, 'threat' => 'T']);
        $wm = ['type' => 'text', 'text' => 'X', 'x' => 0.1, 'y' => 0.1, 'font_size' => 12, 'opacity' => 0.8, 'color' => '#ffffff'];
        expectCode(fn() => $fm->applyWatermark('local', 'photo.png', $wm), 'virus_detected');
        $orphans = array_filter(filesUnder($root . '/_fluxfiles/originals'), fn($f) => !str_ends_with($f, 'index.html') && !str_ends_with($f, '.htaccess'));
        // FLIP (FM-5): expect no backup after a refused burn (count === 0).
        check(count($orphans) === 1, 'P9: refused burn currently leaves ' . count($orphans) . ' backup file(s)');
    });
}

echo "\n$passed passed, $failed failed\n";
exit($failed > 0 ? 1 : 0);
