<?php

declare(strict_types=1);

/**
 * Mutation-driven coverage for Files\Edit (FM-13): guards that could be deleted without any
 * other test failing. Each test names the line it pins; the PR description lists the mutation
 * that kills it.
 *
 *   E1  aiTag(): perm, system path, owner_only
 *   E2  cropImage(): perm, owner_only, in-place hold, ext_changed, name rules, hidden destination
 *   E3  applyWatermark(): owner_only, in-place hold, name rules, backup written only after
 *       quota + scan, backup cleaned up after a failed write / a failed sum sidecar
 *   E4  removeWatermark(): hold, system path, `watermarked => false`, S3 write config pass-through
 *   E5  getContent(): system path, read perm; getMode()/setMode(): perm, hidden, mode regex, hold
 *   E6  scanForViruses(): hidden path, SCAN_MAX_BYTES cap
 *
 * Several guards are ALSO enforced later by the write path (writeScopedFile/WriteGuard). Those
 * tests therefore use bytes that cannot be decoded: with the early guard deleted the call dies in
 * the decoder with a non-ApiException, so the guard's own error code is what is pinned and the
 * "refused before the expensive read + decode" promise with it.
 *
 * Runs on the JSON and the SQLite metadata backends where the guard is backend-agnostic.
 */

require_once __DIR__ . '/../../vendor/autoload.php';

use FluxFiles\{AiTagger, ApiException, Claims, DiskManager, FileManager, QuotaManager, StorageMetadataHandler};
use FluxFiles\Db\{Connection, DbMetadataHandler, MigrationRunner};
use League\Flysystem\{Config, Filesystem, UnableToWriteFile};
use League\Flysystem\Local\LocalFilesystemAdapter;

$failed = 0;
$passed = 0;
$roots = [];

/** JSON metadata that can report a hold on chosen keys. */
class EditJsonMeta extends StorageMetadataHandler
{
    /** @var list<string> */
    public array $heldKeys = [];
    /** @var list<array{string,array}> every save(), in order */
    public array $saves = [];
    public function save(string $disk, string $key, array $data): void
    {
        $this->saves[] = [$key, $data];
        parent::save($disk, $key, $data);
    }
    public function holdBlocking(string $disk, string $scopedPath): ?array
    {
        return in_array($scopedPath, $this->heldKeys, true)
            ? ['hold_id' => 'h1', 'reason' => 'r', 'placed_by' => 'admin', 'placed_at' => 1]
            : parent::holdBlocking($disk, $scopedPath);
    }
}
class EditDbMeta extends DbMetadataHandler
{
    /** @var list<string> */
    public array $heldKeys = [];
    /** @var list<array{string,array}> every save(), in order */
    public array $saves = [];
    public function save(string $disk, string $key, array $data): void
    {
        $this->saves[] = [$key, $data];
        parent::save($disk, $key, $data);
    }
    public function holdBlocking(string $disk, string $scopedPath): ?array
    {
        return in_array($scopedPath, $this->heldKeys, true)
            ? ['hold_id' => 'h1', 'reason' => 'r', 'placed_by' => 'admin', 'placed_at' => 1]
            : parent::holdBlocking($disk, $scopedPath);
    }
}

/** Local adapter whose writes to chosen keys fail, to drive the failure branches. */
final class EditAdapter extends LocalFilesystemAdapter
{
    /** @var list<string> exact keys */
    public array $failWrite = [];
    public function write(string $path, string $contents, Config $config): void
    {
        if (in_array($path, $this->failWrite, true)) {
            throw UnableToWriteFile::atLocation($path, 'injected failure');
        }
        parent::write($path, $contents, $config);
    }
}

/** Filesystem that records the config of every write() (the S3 headers a caller passes). */
final class EditFs extends Filesystem
{
    /** @var array<string,array> */
    public array $configs = [];
    public function write(string $location, string $contents, array $config = []): void
    {
        $this->configs[$location] = $config;
        parent::write($location, $contents, $config);
    }
}

/** Stands in for phpseclib's SFTP: stat() reads the local tree, chmod() records the call. */
final class EditSftp
{
    /** @var array<int,array{int,string}> */
    public array $chmods = [];
    public function __construct(private string $root) {}
    public function stat(string $path)
    {
        $abs = $this->root . '/' . ltrim($path, '/');
        if (is_dir($abs)) { return ['type' => 2, 'mode' => 040755]; }
        if (is_file($abs)) { return ['type' => 1, 'mode' => 0100644]; }
        return false;
    }
    public function chmod(int $mode, string $path, bool $recursive): bool { $this->chmods[] = [$mode, $path]; return true; }
}

final class EditDisks extends DiskManager
{
    public EditFs $fs;
    public EditAdapter $adapter;
    public EditSftp $sftp;
    public function __construct(string $root, private string $driver = 'local')
    {
        parent::__construct(['local' => ['driver' => 'local', 'root' => $root, 'url' => '/s']]);
        $this->adapter = new EditAdapter($root);
        $this->fs = new EditFs($this->adapter);
        $this->sftp = new EditSftp($root);
    }
    public function disk(string $name): Filesystem { return $this->fs; }
    public function config(string $name): array
    {
        return $this->driver === 's3' ? ['driver' => 's3'] : parent::config($name);
    }
    public function sftpConnection(string $name): array { return [$this->sftp, '']; }
}

/** Records whether analyze() ran, without touching a provider. */
final class EditAi extends AiTagger
{
    public int $calls = 0;
    public function __construct() { /* skip provider validation */ }
    public function analyze(string $imageData, string $mimeType): array
    {
        $this->calls++;
        return ['tags' => ['cat'], 'title' => 'T', 'alt_text' => 'A', 'caption' => 'C'];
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

/** @return array{dm:EditDisks,meta:object,root:string} shared storage; build one FileManager per user with fmFor(). */
function world(string $backend, string $driver = 'local'): array {
    global $roots;
    $root = sys_get_temp_dir() . '/ff-edit-guards-' . bin2hex(random_bytes(8));
    $roots[] = $root;
    @mkdir($root . '/a', 0777, true);
    $dm = new EditDisks($root . '/a', $driver);
    if ($backend === 'db') {
        $db = new Connection('sqlite::memory:');
        (new MigrationRunner($db))->migrate(__DIR__ . '/../../db/migrations');
        $meta = new EditDbMeta($db, $dm);
    } else {
        $meta = new EditJsonMeta($dm);
    }
    return ['dm' => $dm, 'meta' => $meta, 'root' => $root . '/a'];
}
/** @return array{0:FileManager,1:Claims} */
function fmFor(array $w, string $user, bool $ownerOnly = false, array $perms = ['read', 'write', 'delete']): array {
    $c = new Claims($user, $perms, ['local'], '', 50, null, 0, $ownerOnly);
    $fm = new FileManager($w['dm'], $c, $w['meta']);
    $fm->setQuotaManager(new QuotaManager($w['dm']));
    return [$fm, $c];
}
function pngBytes(): string {
    $im = imagecreatetruecolor(40, 30);
    ob_start(); imagepng($im); return (string) ob_get_clean();
}
function wm(): array {
    return ['type' => 'text', 'text' => 'X', 'x' => 0.1, 'y' => 0.1, 'font_size' => 12, 'opacity' => 0.8, 'color' => '#ffffff'];
}
/** Stored by bob, so alice under owner_only must be refused. */
function bobsFile(array $w, string $key, string $bytes): void {
    $w['dm']->fs->write($key, $bytes);
    $w['meta']->save('local', $key, ['uploaded_by' => 'bob']);
}
function backupFiles(array $w): array {
    $dir = $w['root'] . '/_fluxfiles/originals';
    $out = [];
    if (!is_dir($dir)) return $out;
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $f) {
        $n = $f->getFilename();
        if ($f->isFile() && $n !== 'index.html' && $n !== '.htaccess') $out[] = $n;
    }
    return $out;
}

if (!extension_loaded('gd')) { echo "SKIP GD unavailable\n"; exit(0); }

foreach (['json', 'db'] as $backend) {

    // ───────────────────────── E1: aiTag ─────────────────────────

    test("$backend: E1 aiTag: write perm is required (aiTag assertPerm('write'))", function () use ($backend) {
        $w = world($backend);
        $w['dm']->fs->write('pic.png', pngBytes());
        [$fm] = fmFor($w, 'alice', false, ['read']);
        $ai = new EditAi(); $fm->setAiTagger($ai);
        expectCode(fn() => $fm->aiTag('local', 'pic.png'), 'permission_denied');
        check($ai->calls === 0, 'the provider must not be called for a read-only token');
    });
    test("$backend: E1 aiTag: system path is refused (aiTag assertNotSystem)", function () use ($backend) {
        $w = world($backend);
        $w['dm']->fs->write('_fluxfiles/pic.png', pngBytes());
        [$fm] = fmFor($w, 'alice');
        $ai = new EditAi(); $fm->setAiTagger($ai);
        expectCode(fn() => $fm->aiTag('local', '_fluxfiles/pic.png'), 'system_path');
        check($ai->calls === 0, 'no provider call, no metadata written under _fluxfiles');
    });
    test("$backend: E1 aiTag: owner_only refuses another user's file (aiTag assertOwner)", function () use ($backend) {
        $w = world($backend);
        bobsFile($w, 'pic.png', pngBytes());
        [$fm] = fmFor($w, 'alice', true);
        $ai = new EditAi(); $fm->setAiTagger($ai);
        expectCode(fn() => $fm->aiTag('local', 'pic.png'), 'owner_only');
        check($ai->calls === 0, 'provider not called');
        check(($w['meta']->get('local', 'pic.png')['tags'] ?? '') === '', "bob's tags untouched");
        [$bob] = fmFor($w, 'bob', true); $bob->setAiTagger(new EditAi());
        expectCode(fn() => $bob->aiTag('local', 'pic.png'), 'OK', 'control: the owner may tag');
    });

    // ───────────────────────── E2: cropImage ─────────────────────────

    test("$backend: E2 crop: write perm refused before the read + decode (crop assertPerm)", function () use ($backend) {
        $w = world($backend);
        $w['dm']->fs->write('p.png', 'not an image');
        [$fm] = fmFor($w, 'alice', false, ['read']);
        expectCode(fn() => $fm->cropImage('local', 'p.png', 0, 0, 1, 1), 'permission_denied');
    });
    test("$backend: E2 crop: owner_only refused before the decode (crop assertOwner)", function () use ($backend) {
        $w = world($backend);
        bobsFile($w, 'p.png', 'not an image');
        [$fm] = fmFor($w, 'alice', true);
        expectCode(fn() => $fm->cropImage('local', 'p.png', 0, 0, 1, 1), 'owner_only', 'in place');
        expectCode(fn() => $fm->cropImage('local', 'p.png', 0, 0, 1, 1, 'copy.png'), 'owner_only', 'save as');
    });
    test("$backend: E2 crop: an in-place crop of a held file is refused before the decode (crop assertNoActiveHold)", function () use ($backend) {
        $w = world($backend);
        $w['dm']->fs->write('p.png', 'not an image');
        $w['meta']->heldKeys = ['p.png'];
        [$fm] = fmFor($w, 'alice');
        expectCode(fn() => $fm->cropImage('local', 'p.png', 0, 0, 1, 1), 'legal_hold_active');
    });
    test("$backend: E2 crop: a held SOURCE may still be cropped to a copy", function () use ($backend) {
        $w = world($backend);
        $w['dm']->fs->write('p.png', pngBytes());
        $w['meta']->heldKeys = ['p.png'];
        [$fm] = fmFor($w, 'alice');
        expectCode(fn() => $fm->cropImage('local', 'p.png', 0, 0, 10, 10, 'copy.png'), 'OK', 'only the held record is protected');
        check($w['dm']->fs->read('p.png') === pngBytes(), 'the held original is untouched');
    });
    test("$backend: E2 crop: save-as keeps the extension (crop ext_changed)", function () use ($backend) {
        $w = world($backend);
        $w['dm']->fs->write('p.png', pngBytes());
        [$fm] = fmFor($w, 'alice');
        expectCode(fn() => $fm->cropImage('local', 'p.png', 0, 0, 10, 10, 'p.jpg'), 'ext_changed');
        check(!$w['dm']->fs->fileExists('p.jpg'), 'nothing written');
    });
    test("$backend: E2 crop: save-as name goes through the upload name rules (crop validateUploadName)", function () use ($backend) {
        $w = world($backend);
        $w['dm']->fs->write('p.png', 'not an image');
        [$fm] = fmFor($w, 'alice');
        expectCode(fn() => $fm->cropImage('local', 'p.png', 0, 0, 1, 1, str_repeat('n', 252) . '.png'), 'name_too_long', 'refused before the decode');
    });
    test("$backend: E2 crop: a hidden destination is refused (crop destination assertNotHidden)", function () use ($backend) {
        $w = world($backend);
        $w['dm']->fs->write('p.png', 'not an image');
        [$fm] = fmFor($w, 'alice');
        expectCode(fn() => $fm->cropImage('local', 'p.png', 0, 0, 1, 1, '.hid/p.png'), 'path_denied', 'refused before the decode');
    });

    // ───────────────────────── E3: applyWatermark ─────────────────────────

    test("$backend: E3 watermark: owner_only refused before the burn (watermark assertOwner)", function () use ($backend) {
        $w = world($backend);
        bobsFile($w, 'p.png', 'not an image');
        [$fm] = fmFor($w, 'alice', true);
        expectCode(fn() => $fm->applyWatermark('local', 'p.png', wm()), 'owner_only');
        check(backupFiles($w) === [], 'no backup');
    });
    test("$backend: E3 watermark: an in-place burn of a held file is refused before the burn (watermark assertNoActiveHold)", function () use ($backend) {
        $w = world($backend);
        $w['dm']->fs->write('p.png', 'not an image');
        $w['meta']->heldKeys = ['p.png'];
        [$fm] = fmFor($w, 'alice');
        expectCode(fn() => $fm->applyWatermark('local', 'p.png', wm()), 'legal_hold_active');
        $w['dm']->fs->write('q.png', pngBytes());
        $w['meta']->heldKeys = ['q.png'];
        expectCode(fn() => $fm->applyWatermark('local', 'q.png', wm(), 'q-wm.png'), 'OK', 'a held source may still be burned into a copy');
        check($w['dm']->fs->read('q.png') === pngBytes() && backupFiles($w) === [], 'held original untouched, no backup');
    });
    test("$backend: E3 watermark: save-as name goes through the upload name rules (watermark validateUploadName)", function () use ($backend) {
        $w = world($backend);
        $w['dm']->fs->write('p.png', 'not an image');
        [$fm] = fmFor($w, 'alice');
        expectCode(fn() => $fm->applyWatermark('local', 'p.png', wm(), str_repeat('n', 252) . '.png'), 'name_too_long', 'refused before the burn');
    });
    test("$backend: E3 watermark: a successful in-place burn keeps the original, the sum sidecar and the flag", function () use ($backend) {
        $w = world($backend);
        $w['dm']->fs->write('p.png', pngBytes());
        [$fm] = fmFor($w, 'alice');
        $r = $fm->applyWatermark('local', 'p.png', wm());
        check(($r['watermarked'] ?? null) === true, 'reported as watermarked');
        check($w['dm']->fs->read('_fluxfiles/originals/p.png') === pngBytes(), 'backup holds the clean original');
        $burned = $w['dm']->fs->read('p.png');
        check($burned !== pngBytes(), 'file is burned');
        check($w['dm']->fs->read('_fluxfiles/originals.sum/p.png') === hash('sha256', $burned), 'sidecar binds the backup to the burned bytes');
    });
    test("$backend: E3 watermark: a scan-refused burn leaves no backup, and the file is untouched (backup only AFTER the scan)", function () use ($backend) {
        $w = world($backend);
        $w['dm']->fs->write('p.png', pngBytes());
        [$fm] = fmFor($w, 'alice');
        // The end state alone cannot tell "never written" from "written, then cleaned up on
        // refusal", so the scanner itself looks: at scan time (after quota) no backup exists yet.
        $backupAtScan = null;
        $fm->setVirusScanner(function () use ($w, &$backupAtScan) {
            $backupAtScan = backupFiles($w) !== [];
            return ['clean' => false, 'threat' => 'T'];
        });
        expectCode(fn() => $fm->applyWatermark('local', 'p.png', wm()), 'virus_detected');
        check($backupAtScan === false, 'the backup must not exist while quota/scan still run (scanner ran: ' . json_encode($backupAtScan) . ')');
        check(backupFiles($w) === [], 'no backup after a virus refusal');
        check(!$w['dm']->fs->fileExists('_fluxfiles/originals.sum/p.png'), 'no sidecar');
        check($w['dm']->fs->read('p.png') === pngBytes(), 'file untouched');
    });
    test("$backend: E3 watermark: a quota-refused burn leaves no backup (backup only AFTER the quota check)", function () use ($backend) {
        $w = world($backend);
        $w['dm']->fs->write('p.png', pngBytes());
        $w['dm']->fs->write('filler.bin', str_repeat('f', 1048576 + 4096));
        [$fm, $c] = fmFor($w, 'alice');
        $c->maxStorageMb = 1;
        expectCode(fn() => $fm->applyWatermark('local', 'p.png', wm()), 'quota_exceeded');
        check(backupFiles($w) === [], 'no backup after a quota refusal');
        check($w['dm']->fs->read('p.png') === pngBytes(), 'file untouched');
    });
    test("$backend: E3 watermark: a write that fails after the backup was taken deletes that backup", function () use ($backend) {
        $w = world($backend);
        $w['dm']->fs->write('p.png', pngBytes());
        $w['dm']->adapter->failWrite = ['p.png'];
        [$fm] = fmFor($w, 'alice');
        $threw = false;
        try { $fm->applyWatermark('local', 'p.png', wm()); } catch (Throwable $e) { $threw = true; }
        check($threw, 'the failed write surfaces');
        check(backupFiles($w) === [], 'the snapshot taken for the failed burn is not stranded');
        check(!$w['dm']->fs->fileExists('_fluxfiles/originals.sum/p.png'), 'no sidecar either');
    });
    test("$backend: E3 watermark: a failed sum sidecar drops the backup but keeps the burn", function () use ($backend) {
        $w = world($backend);
        $w['dm']->fs->write('p.png', pngBytes());
        $w['dm']->adapter->failWrite = ['_fluxfiles/originals.sum/p.png'];
        [$fm] = fmFor($w, 'alice');
        $r = $fm->applyWatermark('local', 'p.png', wm());
        check($r['watermarked'] === true, 'burn succeeded');
        check($w['dm']->fs->read('p.png') !== pngBytes(), 'file is burned');
        check(backupFiles($w) === [], 'an unbound backup is never left behind');
        expectCode(fn() => $fm->removeWatermark('local', 'p.png'), 'no_watermark_backup', 'and so it cannot be restored');
    });

    // ───────────────────────── E4: removeWatermark ─────────────────────────

    test("$backend: E4 removeWatermark: a held file is not restored (remove assertNoActiveHold)", function () use ($backend) {
        $w = world($backend);
        $w['dm']->fs->write('p.png', pngBytes());
        [$fm] = fmFor($w, 'alice');
        $fm->applyWatermark('local', 'p.png', wm());
        $burned = $w['dm']->fs->read('p.png');
        $w['meta']->heldKeys = ['p.png'];
        expectCode(fn() => $fm->removeWatermark('local', 'p.png'), 'legal_hold_active');
        check($w['dm']->fs->read('p.png') === $burned, 'held bytes unchanged');
        $w['meta']->heldKeys = [];
        expectCode(fn() => $fm->removeWatermark('local', 'p.png'), 'OK', 'control: restorable once the hold is lifted');
    });
    test("$backend: E4 removeWatermark: a system path is refused (remove assertNotSystem)", function () use ($backend) {
        $w = world($backend);
        $w['dm']->fs->write('_fluxfiles/s.png', 'burned');
        $w['dm']->fs->write('_fluxfiles/originals/_fluxfiles/s.png', 'original');
        $w['dm']->fs->write('_fluxfiles/originals.sum/_fluxfiles/s.png', hash('sha256', 'burned'));
        [$fm] = fmFor($w, 'alice');
        expectCode(fn() => $fm->removeWatermark('local', '_fluxfiles/s.png'), 'system_path');
        check($w['dm']->fs->read('_fluxfiles/s.png') === 'burned', 'system file not overwritten');
    });
    test("$backend: E4 removeWatermark: restores, drops backup + sidecar, clears the watermarked flag", function () use ($backend) {
        $w = world($backend);
        $w['dm']->fs->write('p.png', pngBytes());
        [$fm] = fmFor($w, 'alice');
        $fm->applyWatermark('local', 'p.png', wm());
        // get() does not surface the flag (and the DB backend has no column for it), so
        // the save() call itself is what is pinned.
        $flags = fn() => array_values(array_map(fn($s) => $s[1]['watermarked'], array_filter($w['meta']->saves, fn($s) => $s[0] === 'p.png' && array_key_exists('watermarked', $s[1]))));
        check($flags() === [true], 'precondition: flagged after the burn (' . json_encode($flags()) . ')');
        $r = $fm->removeWatermark('local', 'p.png');
        check($r['watermarked'] === false, 'reported');
        check($w['dm']->fs->read('p.png') === pngBytes(), 'original restored');
        check(!$w['dm']->fs->fileExists('_fluxfiles/originals/p.png') && !$w['dm']->fs->fileExists('_fluxfiles/originals.sum/p.png'), 'backup + sidecar gone');
        check($flags() === [true, false], 'the flag is cleared, so the UI stops offering "Remove watermark" (got ' . json_encode($flags()) . ')');
    });
    test("$backend: E4 removeWatermark: the restore write carries the S3 write config (s3WriteConfigFor pass-through)", function () use ($backend) {
        // The FileManager sees an S3-reporting disk manager over the same bytes; the metadata
        // handler keeps the local one, so only the write config (not real S3 I/O) changes.
        $w = world($backend);
        $w['dm']->fs->write('p.png', pngBytes());
        [$fm] = fmFor($w, 'alice');
        $fm->applyWatermark('local', 'p.png', wm());
        $s3dm = new EditDisks($w['root'], 's3');
        $s3dm->fs = $w['dm']->fs;
        $w['dm']->fs->configs = [];
        $s3fm = new FileManager($s3dm, new Claims('alice', ['read', 'write', 'delete'], ['local'], '', 50, null, 0, false), $w['meta']);
        $s3fm->setQuotaManager(new QuotaManager($s3dm));
        $s3fm->removeWatermark('local', 'p.png');
        $cfg = $w['dm']->fs->configs['p.png'] ?? null;
        check(is_array($cfg) && ($cfg['ContentType'] ?? '') === 'image/png', 'restore write carries the extension-derived Content-Type: ' . json_encode($cfg));
    });

    // ───────────────────────── E5: getContent / getMode / setMode ─────────────────────────

    test("$backend: E5 getContent: system path refused (getContent assertNotSystem)", function () use ($backend) {
        $w = world($backend);
        $w['dm']->fs->write('_fluxfiles/c.txt', 'secret');
        [$fm] = fmFor($w, 'alice');
        expectCode(fn() => $fm->getContent('local', '_fluxfiles/c.txt'), 'system_path');
    });
    test("$backend: E5 getContent: read perm required (getContent assertPerm('read'))", function () use ($backend) {
        $w = world($backend);
        $w['dm']->fs->write('c.txt', 'hello');
        [$fm] = fmFor($w, 'alice', false, ['write']);
        expectCode(fn() => $fm->getContent('local', 'c.txt'), 'permission_denied');
        [$ok] = fmFor($w, 'alice');
        check($ok->getContent('local', 'c.txt')['content'] === 'hello', 'control: a reader gets the text');
    });
    test("$backend: E5 getMode: read perm required, hidden path refused", function () use ($backend) {
        $w = world($backend);
        $w['dm']->fs->write('a.txt', 'a');
        $w['dm']->fs->write('.hid/a.txt', 'a');
        [$ok] = fmFor($w, 'alice');
        check($ok->getMode('local', 'a.txt')['mode'] === '644', 'control');
        [$noRead] = fmFor($w, 'alice', false, ['write']);
        expectCode(fn() => $noRead->getMode('local', 'a.txt'), 'permission_denied', "getMode assertPerm('read')");
        expectCode(fn() => $ok->getMode('local', '.hid/a.txt'), 'path_denied', 'getMode assertNotHidden');
    });
    test("$backend: E5 setMode: write perm, hidden path, mode regex and hold are enforced before any chmod", function () use ($backend) {
        $w = world($backend);
        $w['dm']->fs->write('a.txt', 'a');
        $w['dm']->fs->write('.hid/a.txt', 'a');
        [$fm] = fmFor($w, 'alice');
        [$ro] = fmFor($w, 'alice', false, ['read']);
        expectCode(fn() => $ro->setMode('local', 'a.txt', '600'), 'permission_denied', "setMode assertPerm('write')");
        expectCode(fn() => $fm->setMode('local', '.hid/a.txt', '600'), 'path_denied', 'setMode assertNotHidden');
        foreach (['abc', '8', '64', '6444', '0o644', '-644', ''] as $bad) {
            expectCode(fn() => $fm->setMode('local', 'a.txt', $bad), 'invalid_mode', "mode regex: '$bad'");
        }
        $w['meta']->heldKeys = ['a.txt'];
        expectCode(fn() => $fm->setMode('local', 'a.txt', '600'), 'legal_hold_active', 'setMode assertNoActiveHold');
        check($w['dm']->sftp->chmods === [], 'no chmod reached the server');
        $w['meta']->heldKeys = [];
        check($fm->setMode('local', 'a.txt', '0600')['mode'] === '600', 'control: a valid mode is applied');
        check(count($w['dm']->sftp->chmods) === 1 && $w['dm']->sftp->chmods[0][0] === 0600, 'exactly one chmod, 0600');
    });

    // ───────────────────────── E6: scanForViruses ─────────────────────────

    test("$backend: E6 scanForViruses: hidden path refused (scan assertNotHidden)", function () use ($backend) {
        $w = world($backend);
        $w['dm']->fs->write('.hid/a.txt', 'a');
        [$fm] = fmFor($w, 'alice');
        $calls = 0;
        expectCode(fn() => $fm->scanForViruses('local', '.hid/a.txt', function () use (&$calls) { $calls++; return ['clean' => true]; }), 'path_denied');
        check($calls === 0, 'scanner not called');
    });
    test("$backend: E6 scanForViruses: a file over SCAN_MAX_BYTES is refused unstaged (sparse 513 MB fixture)", function () use ($backend) {
        $w = world($backend);
        $big = $w['root'] . '/big.bin';
        $h = fopen($big, 'wb'); ftruncate($h, 513 * 1024 * 1024); fclose($h);
        $w['dm']->fs->write('small.txt', 'ok');
        [$fm] = fmFor($w, 'alice');
        $calls = 0;
        $scanner = function () use (&$calls) { $calls++; return ['clean' => true]; };
        expectCode(fn() => $fm->scanForViruses('local', 'big.bin', $scanner), 'upload_too_large');
        check($calls === 0, 'the oversized file was never staged or scanned');
        check($fm->scanForViruses('local', 'small.txt', $scanner)['clean'] === true && $calls === 1, 'control: a small file is scanned');
        @unlink($big);
    });
}

echo "\nTotal: " . ($passed + $failed) . "  Passed: $passed  Failed: $failed\n";
exit($failed > 0 ? 1 : 0);
