<?php

/**
 * Reserved-namespace rule — ReservedPaths::isReservedKey() is the ONE
 * implementation of "is this path FluxFiles-internal", shared by
 * FileManager (assertNotSystem(), listing, zip), both metadata backends' folder
 * index (StorageMetadataHandler, Db\MetadataRowLogic), QuotaManager and
 * ExistingFileIndexer. The FileManager statics are deprecated delegates.
 *
 * The regression this locks in: the rule used to be written out four separate
 * times, and three of those copies compared case-SENSITIVELY. On a
 * case-insensitive filesystem (APFS by default, Windows, most SMB/NFS mounts)
 * `_FLUXFILES/trash.json` sailed past assertNotSystem() and then landed on the
 * real `_fluxfiles/trash.json` — enough to poison the search index + hash
 * dedup, forge audit lines, hijack a sidecar's `uploaded_by` (which
 * assertOwner trusts) or plant a manifest whose `original_key` becomes an
 * attacker-chosen move() source. The `.meta.json` arm was already folded; the
 * directory arms were not.
 *
 * Usage: php tests/unit/test-reserved-path.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use FluxFiles\ApiException;
use FluxFiles\Claims;
use FluxFiles\DiskManager;
use FluxFiles\FileManager;
use FluxFiles\QuotaManager;
use FluxFiles\ReservedPaths;
use FluxFiles\Db\Connection;
use FluxFiles\Db\DbMetadataHandler;
use FluxFiles\Db\MigrationRunner;
use FluxFiles\StorageMetadataHandler;

$green = "\033[32m"; $red = "\033[31m"; $cyan = "\033[36m"; $reset = "\033[0m";
$passed = 0; $failed = 0;

function test(string $n, callable $f): void {
    global $passed, $failed, $green, $red, $reset;
    try { $f(); echo "  {$green}PASS{$reset} {$n}\n"; $passed++; }
    catch (\Throwable $e) { echo "  {$red}FAIL{$reset} {$n}: {$e->getMessage()}\n"; $failed++; }
}
function assertTrue($c, string $m): void { if (!$c) throw new \RuntimeException($m); }

function rpEnv(): array {
    $root = sys_get_temp_dir() . '/fluxfiles-rp-' . uniqid();
    @mkdir($root, 0777, true);
    $dm = new DiskManager(['local' => ['driver' => 'local', 'root' => $root, 'url' => '/storage']]);
    $meta = new StorageMetadataHandler($dm);
    $claims = new Claims('u', ['read', 'write', 'delete'], ['local'], '', 50, null, 0, false);
    return [new FileManager($dm, $claims, $meta), $meta, $dm, $root];
}

echo "\n{$cyan}══ Reserved-namespace rule (case-insensitive, one implementation) ══{$reset}\n\n";

// The exact spellings that slipped through before the fold.
$hostile = [
    '_FLUXFILES/x',
    '_FluxFiles/x',
    'a/_VARIANTS/x',
    '_FLUXFILES/trash.json',
    '_Fluxfiles/index.json',
    'users/42/_FLUXFILES/audit.jsonl',
    '_VARIANTS',
    '_FLUXFILES',
    'a/_Variants',
];
$benign = [
    'photo.png',
    'a/b/photo.png',
    '_fluxfilesy/x',            // longer segment — not the reserved name
    'my_fluxfiles/x',           // reserved name only as a SUFFIX of the segment
    'variants/x',               // no leading underscore
    '_variantsx/x',
];

test('isReservedKey: every case variant of _fluxfiles/_variants is reserved', function () use ($hostile) {
    foreach ($hostile as $key) {
        assertTrue(ReservedPaths::isReservedKey($key), "must be reserved: {$key}");
    }
});

test('isReservedKey: look-alike segments are NOT reserved (no over-blocking)', function () use ($benign) {
    foreach ($benign as $key) {
        assertTrue(!ReservedPaths::isReservedKey($key), "must be allowed: {$key}");
    }
});

test('isReservedSystemPath agrees, and still folds the .meta.json arm', function () use ($hostile) {
    [$fm] = rpEnv();
    foreach ($hostile as $key) {
        assertTrue($fm->isReservedSystemPath($key), "isReservedSystemPath: {$key}");
    }
    assertTrue($fm->isReservedSystemPath('a.txt.META.JSON'), 'legacy sidecar shape stays case-folded');
});

// The end-to-end consequence: a write to the mixed-case spelling must 403
// rather than resolve onto the real bookkeeping file.
test('uploading into _FLUXFILES/ is refused with 403 system_path', function () {
    [$fm, , , $root] = rpEnv();
    $tmp = tempnam(sys_get_temp_dir(), 'rp');
    file_put_contents($tmp, '{"forged":true}');
    try {
        $fm->upload('local', '_FLUXFILES', ['name' => 'trash.json', 'size' => filesize($tmp), 'tmp_name' => $tmp], true);
        throw new \RuntimeException('expected 403 system_path');
    } catch (ApiException $e) {
        assertTrue($e->getErrorCode() === 'system_path', 'got ' . (string) $e->getErrorCode());
    } finally {
        @unlink($tmp);
    }
    assertTrue(!is_file($root . '/_FLUXFILES/trash.json'), 'nothing written under the mixed-case spelling');
    assertTrue(!is_file($root . '/_fluxfiles/trash.json'), 'and nothing landed on the real bookkeeping file');
});

test('mkdir of a mixed-case reserved folder is refused too', function () {
    [$fm] = rpEnv();
    foreach (['_FLUXFILES', '_Variants', 'a/_VARIANTS'] as $dir) {
        try {
            $fm->mkdir('local', $dir);
            throw new \RuntimeException("expected 403 for mkdir {$dir}");
        } catch (ApiException $e) {
            assertTrue($e->getErrorCode() === 'system_path', "mkdir {$dir}: got " . (string) $e->getErrorCode());
        }
    }
});

// QuotaManager and the folder index call the same helper, so a file that
// somehow pre-exists under the mixed-case spelling is excluded consistently
// instead of counting for one subsystem and not the other.
test('QuotaManager excludes mixed-case reserved paths from usage/count', function () {
    [, , $dm, $root] = rpEnv();
    @mkdir($root . '/_FLUXFILES', 0777, true);
    file_put_contents($root . '/_FLUXFILES/index.json', str_repeat('x', 1000));
    file_put_contents($root . '/real.txt', str_repeat('y', 10));

    $q = new QuotaManager($dm);
    assertTrue($q->getFileCount('local', '') === 1, 'only the real file counts');
    $b = $q->getUsageBreakdown('local', '', 10, 1);
    assertTrue($b['total_size'] === 10, 'reserved bytes excluded from the user-visible total, got ' . $b['total_size']);
    assertTrue($b['raw_total'] >= 1010, 'raw_total still includes internal bytes');
});

// N1: a write-scoped token on an SFTP disk must not be able to overwrite
// `.git/config` — a code-execution vector for anything that later runs git in that
// directory. Scoped to SFTP only;
// `.gitignore`/`.gitattributes` are SIBLING files at the repo root, not a `.git` segment, and
// must stay writable. No real SFTP connection is made: assertNotSystem() throws
// before FileManager ever reaches the Flysystem adapter.
function rpSftpEnv(): array {
    $root = sys_get_temp_dir() . '/fluxfiles-rp-sftp-' . uniqid();
    @mkdir($root, 0777, true);
    $dm = new DiskManager(['sftp' => [
        'driver' => 'sftp', 'host' => '127.0.0.1', 'port' => 22,
        'username' => 'nobody', 'password' => 'nobody', 'root' => $root,
    ]]);
    $meta = new StorageMetadataHandler($dm);
    $claims = new Claims('u', ['read', 'write', 'delete'], ['sftp'], '', 50, null, 0, false);
    return [new FileManager($dm, $claims, $meta), $meta, $dm, $root];
}

test('N1: writing into .git/ on an SFTP disk is refused (403 git_internal_path)', function () {
    [$fm] = rpSftpEnv();
    $tmp = tempnam(sys_get_temp_dir(), 'rp');
    file_put_contents($tmp, 'evil');
    try {
        // assertNotSystem() throws before the upload pipeline ever touches the
        // (unreachable, fake-credentialed) SFTP adapter — so this is safe to
        // call directly without a live server.
        $fm->upload('sftp', '.git', ['name' => 'config', 'size' => filesize($tmp), 'tmp_name' => $tmp], true);
        throw new \RuntimeException('expected 403 git_internal_path');
    } catch (ApiException $e) {
        assertTrue($e->getErrorCode() === 'git_internal_path', 'got ' . (string) $e->getErrorCode());
    } finally {
        @unlink($tmp);
    }
});

test('N1: mkdir of .git/hooks on an SFTP disk is refused too', function () {
    [$fm] = rpSftpEnv();
    try {
        $fm->mkdir('sftp', '.git/hooks');
        throw new \RuntimeException('expected 403 git_internal_path');
    } catch (ApiException $e) {
        assertTrue($e->getErrorCode() === 'git_internal_path', 'got ' . (string) $e->getErrorCode());
    }
});

test('N1: the same .git path on a LOCAL disk is NOT blocked by the git-internal rule (SFTP-scoped, not blanket)', function () {
    [, $meta, $dm] = rpEnv();
    // assertNotSystem()'s git check only fires when the disk's driver is sftp —
    // on local/S3/R2 a `.git` segment is ordinary user content. Confirmed via
    // the generic path-validation helper so no real write is needed either way.
    // show_hidden=true: validateUserPath() also enforces the dotfile rule, which
    // is a separate (token-level) restriction from the reserved-namespace one.
    $claims = new Claims('u', ['read', 'write', 'delete'], ['local'], '', 50, null, 0, false);
    $claims->showHidden = true;
    $fm = new FileManager($dm, $claims, $meta);
    $scoped = $fm->validateUserPath('.git/config');
    assertTrue($scoped === '.git/config', 'local disk: .git/config is not treated as reserved, got ' . $scoped);
});

test('N1: .gitignore / .gitattributes (sibling files, not a .git/ segment) stay writable on SFTP', function () {
    [$fm] = rpSftpEnv();
    foreach (['.gitignore', '.gitattributes', 'project/.gitignore'] as $p) {
        // validateScopedPath($p, $disk) runs the exact same assertNotSystem($path,
        // $disk) guard upload()/putContent()/etc. use, with no fs call at all —
        // so this proves the guard itself lets the path through, without needing
        // a live SFTP server. (assertCanModifyScopedPath() now also consults the
        // legal-hold manifest, which reads the disk.)
        $scoped = $fm->validateScopedPath($p, 'sftp');
        assertTrue($scoped === $p, "{$p} must stay writable, got {$scoped}");
    }
});

test('metadata read: a dotfile path is refused without show_hidden, allowed with it (WordPress.org review round 4)', function () {
    [$fm, $meta, $dm] = rpEnv();
    foreach (['.env', 'a/.secret/x.txt'] as $p) {
        $denied = false;
        try { $fm->assertCanReadScopedPath($p, 'local'); } catch (ApiException $e) { $denied = $e->getHttpCode() === 403; }
        assertTrue($denied, "{$p}: hidden path readable without show_hidden");
    }
    assertTrue($fm->assertCanReadScopedPath('a/b.txt', 'local') === 'a/b.txt', 'plain path refused');
    $claims = new Claims('u', ['read'], ['local'], '', 50, null, 0, false);
    $claims->showHidden = true;
    assertTrue((new FileManager($dm, $claims, $meta))->assertCanReadScopedPath('.env', 'local') === '.env', 'show_hidden must allow it');
    $sys = false;
    try { $fm->assertCanReadScopedPath('_fluxfiles/trash.json', 'local'); } catch (ApiException $e) { $sys = true; }
    assertTrue($sys, 'system path must still be refused');
});

test('WarnThrottle: fires once per window per key', function () {
    $k = 'rp-test-' . uniqid();
    assertTrue(\FluxFiles\WarnThrottle::due($k, 3600) === true, 'first call must fire');
    assertTrue(\FluxFiles\WarnThrottle::due($k, 3600) === false, 'second call inside the window must not');
    assertTrue(\FluxFiles\WarnThrottle::due($k . 'x', 3600) === true, 'another key fires independently');
    assertTrue(\FluxFiles\WarnThrottle::due($k, 0) === true, 'an elapsed window fires again');
});

test('audit 2026-12-06: Windows aliases of _fluxfiles/_variants are reserved too', function () {
    foreach (['_fluxfiles.', '_fluxfiles ', '_fluxfiles. .', '_fluxfiles::$INDEX_ALLOCATION', '_fluxfiles:x', '_FLUXF~1', 't/_variants./a.webp', '_VARIA~2/a'] as $k) {
        assertTrue(ReservedPaths::isReservedKey($k), "{$k} must be reserved");
    }
    foreach (['_fluxfilesx', 'photo~1', 'docs/notes. txt', 'fluxfiles'] as $k) {
        assertTrue(!ReservedPaths::isReservedKey($k), "{$k} is an ordinary name");
    }
});

$aliases = ['_FLUXFILES/x', '_fluxfiles./x', '_FLUXF~1/x', 'a/_Variants/b', '_fluxfiles:s/x'];

test('the deprecated FileManager statics agree with ReservedPaths (modules built on an older core call them)', function () use ($hostile, $benign, $aliases) {
    [$fm] = rpEnv();
    foreach (array_merge($hostile, $benign, $aliases, ['a.txt.meta.json', 'a.txt']) as $k) {
        assertTrue(FileManager::isReservedKey($k) === ReservedPaths::isReservedKey($k), "isReservedKey parity: {$k}");
        assertTrue($fm->isReservedSystemPath($k) === ReservedPaths::isReserved($k), "isReservedSystemPath parity: {$k}");
    }
    $cfg = ['hidden_files' => ['.htaccess']];
    assertTrue(FileManager::isGuardKey($cfg, '.htaccess') && ReservedPaths::isGuardKey($cfg, '.htaccess'), 'isGuardKey parity');
});

test('DB backend: the folder index refuses case and alias spellings of _fluxfiles/_variants (was a case-sensitive copy)', function () use ($aliases) {
    $root = sys_get_temp_dir() . '/fluxfiles-rp-db-' . uniqid();
    @mkdir($root, 0777, true);
    $dm = new DiskManager(['local' => ['driver' => 'local', 'root' => $root, 'url' => '/storage']]);
    $conn = new Connection('sqlite::memory:');
    (new MigrationRunner($conn))->migrate(__DIR__ . '/../../db/migrations');
    $db = new DbMetadataHandler($conn, $dm);
    foreach ($aliases as $k) {
        $db->trackDir('local', $k);
        $db->trackParents('local', $k . '/deeper/file.txt');
    }
    $db->trackParents('local', 'ok/_FLUXFILES/x.txt'); // a key under a reserved segment indexes nothing
    $db->trackParents('local', 'ok/sub/x.txt');        // control: ordinary folders still are
    $dirs = array_keys($db->dirsCreated('local'));
    sort($dirs);
    assertTrue($dirs === ['ok', 'ok/sub'], 'only ordinary folders are indexed, got ' . json_encode($dirs));
    exec('rm -rf ' . escapeshellarg($root));
});

test('JSON backend: listing hides a case-variant _FLUXFILES folder like the real one', function () {
    [$fm, , , $root] = rpEnv();
    @mkdir($root . '/_FLUXFILES', 0777, true);
    @mkdir($root . '/docs', 0777, true);
    $names = array_map(static fn (array $e): string => (string) ($e['name'] ?? $e['basename'] ?? ''), $fm->list('local', '')['items'] ?? $fm->list('local', ''));
    assertTrue(in_array('docs', $names, true), 'docs listed: ' . json_encode($names));
    assertTrue(!in_array('_FLUXFILES', $names, true), '_FLUXFILES hidden');
});

test('reserved names are folded as a case-insensitive filesystem folds them, not only ASCII', function () {
    [$fm] = rpEnv();
    $keys = [
        "_fluxfile\u{017F}/audit.jsonl",       // long s
        "_flux\u{FB01}les/index.json",         // fi ligature
        "_\u{FB02}uxfiles/meta/a.txt.json",    // fl ligature
        "a/_variant\u{017F}/x.webp",
        "_fluxf\u{0131}les",                   // dotless i (NTFS upcase table)
        "_flux\u{200C}files/x",                // HFS+ ignorable
        "\u{FEFF}_variants",
        "a\\_FLUXFILES\\trash.json",
        '_F1A2B~1/x',                          // NTFS hashed short name
        "_flux\u{00AD}files/x",                // default-ignorable (ext4 casefold)
        "_fluxfiles\u{FE0F}",
        "\xFF/_fluxfile\u{017F}",              // a non-UTF-8 byte elsewhere in the key
    ];
    foreach ($keys as $k) {
        assertTrue(ReservedPaths::isReservedKey($k), bin2hex($k) . ' must be reserved');
        assertTrue($fm->isReservedSystemPath($k), bin2hex($k) . ' must be a system path');
    }
    foreach (["a.txt.meta.j\u{017F}on", 'a.txt.META.jsoN', 'a.txt.meta.json.', 'a.txt.meta.json::$DATA', "a.txt.me\u{200D}ta.json"] as $k) {
        assertTrue(ReservedPaths::isReserved($k), bin2hex($k) . ' is the sidecar shape');
    }
});

test('ordinary non-ASCII names stay usable', function () {
    [$fm, , , $root] = rpEnv();
    $names = ['Báo cáo tài chính.txt', 'Ảnh đại diện.png', 'straße.txt', 'ﬁle.txt', 'İstanbul.txt', 'ملف.txt', '写真.jpg', 'o_fluxfiles.txt'];
    $tmp = tempnam(sys_get_temp_dir(), 'rp');
    foreach ($names as $name) {
        assertTrue(!ReservedPaths::isReserved('Tài liệu/' . $name), "{$name} must not be reserved");
        file_put_contents($tmp, 'x');
        $fm->upload('local', 'Tài liệu', ['name' => $name, 'size' => 1, 'tmp_name' => $tmp], true);
        assertTrue(is_file($root . '/Tài liệu/' . $name), "{$name} uploaded");
    }
    @unlink($tmp);
});

test('dangerous names are folded the same way', function () {
    [$fm] = rpEnv();
    $tmp = tempnam(sys_get_temp_dir(), 'rp');
    file_put_contents($tmp, 'x');
    $bad = [
        "a.\u{017F}html", "a.a\u{017F}px", "a.ph\u{200C}p", ".htacce\u{017F}\u{017F}", "web.con\u{FB01}g",
        "a.cg\u{0131}.jpg", ".u\u{017F}er.ini",
        "a\xC3.php.jpg", "a\xFF.\u{017F}html",   // non-UTF-8 byte before the dot
    ];
    foreach ($bad as $name) {
        try {
            $fm->upload('local', '', ['name' => $name, 'size' => 1, 'tmp_name' => $tmp], true);
            throw new \RuntimeException('accepted ' . bin2hex($name));
        } catch (ApiException $e) {
            assertTrue($e->getErrorCode() === 'ext_dangerous', bin2hex($name) . ': got ' . $e->getErrorCode());
        }
    }
    @unlink($tmp);
});

test('show_hidden=false also covers a dotfile behind an ignorable code point', function () {
    [$fm] = rpEnv();
    try {
        $fm->assertCanReadScopedPath("\u{200C}.env", 'local');
        throw new \RuntimeException('allowed');
    } catch (ApiException $e) {
        assertTrue($e->getErrorCode() === 'path_denied', 'got ' . $e->getErrorCode());
    }
});

test('the disk root protection files are matched folded', function () {
    [, $meta] = rpEnv();
    $root = sys_get_temp_dir() . '/fluxfiles-rp-guard-' . uniqid();
    @mkdir($root, 0777, true);
    $dm = new DiskManager(['local' => ['driver' => 'local', 'root' => $root, 'url' => '/storage', 'hidden_files' => ['.htaccess', 'index.php']]]);
    $fm = new FileManager($dm, new Claims('u', ['read', 'write', 'delete'], ['local'], '', 50, null, 0, false), $meta);
    foreach (['.HTACCESS', ".htacce\u{017F}\u{017F}", 'INDEX.php.'] as $p) {
        try {
            $fm->validateScopedPath($p, 'local');
            throw new \RuntimeException('allowed ' . bin2hex($p));
        } catch (ApiException $e) {
            assertTrue($e->getErrorCode() === 'system_path', bin2hex($p) . ': got ' . $e->getErrorCode());
        }
    }
});

test('every isReserved*/isInternal*/isSystem* helper under api/ goes through ReservedPaths', function () {
    $api = realpath(__DIR__ . '/../../api');
    $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($api, \FilesystemIterator::SKIP_DOTS));
    foreach ($it as $file) {
        if ($file->getExtension() !== 'php' || $file->getFilename() === 'ReservedPaths.php') {
            continue;
        }
        $src = (string) file_get_contents($file->getPathname());
        if (!preg_match_all('/function\s+(is(?:Reserved|Internal|System)\w*)\s*\([^)]*\)[^{]*\{/', $src, $m, PREG_OFFSET_CAPTURE)) {
            continue;
        }
        foreach ($m[0] as $i => [$head, $off]) {
            $body = substr($src, $off + strlen($head), 600);
            $body = substr($body, 0, (int) (strpos($body, "\n    }") ?: strlen($body)));
            assertTrue(str_contains($body, 'ReservedPaths::'), basename($file->getPathname()) . '::' . $m[1][$i][0] . '() must delegate to ReservedPaths');
        }
    }
});

echo "\n  Total: " . ($passed + $failed) . "  {$green}Passed: {$passed}{$reset}  {$red}Failed: {$failed}{$reset}\n";
exit($failed > 0 ? 1 : 0);
