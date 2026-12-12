<?php

/**
 * UploadRootGuard (Apache .htaccess at a local disk root), FrameAncestors' safe
 * default, and the generic (no raw storage text) delete/trash error messages.
 *
 * Usage: php tests/unit/test-upload-root-guard.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use FluxFiles\ApiException;
use FluxFiles\Claims;
use FluxFiles\DiskManager;
use FluxFiles\FileManager;
use FluxFiles\FrameAncestors;
use FluxFiles\StorageMetadataHandler;
use FluxFiles\UploadRootGuard;
use League\Flysystem\Config;
use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;

$green = "\033[32m"; $red = "\033[31m"; $cyan = "\033[36m"; $reset = "\033[0m";
$passed = 0; $failed = 0;
function test(string $n, callable $f): void {
    global $passed, $failed, $green, $red, $reset;
    try { $f(); echo "  {$green}PASS{$reset} {$n}\n"; $passed++; }
    catch (\Throwable $e) { echo "  {$red}FAIL{$reset} {$n}: {$e->getMessage()}\n"; $failed++; }
}
function assertTrue($c, string $m): void { if (!$c) throw new \RuntimeException($m); }
function tmpRoot(): string {
    $d = sys_get_temp_dir() . '/ff-urg-' . bin2hex(random_bytes(4));
    mkdir($d, 0755, true);
    return $d;
}
function rmrf(string $d): void {
    foreach (glob($d . '/{,.}*', GLOB_BRACE) ?: [] as $f) {
        if (in_array(basename($f), ['.', '..'], true)) continue;
        is_dir($f) ? rmrf($f) : @unlink($f);
    }
    @rmdir($d);
}
function localFs(string $root): Filesystem {
    $dm = new DiskManager(['local' => ['driver' => 'local', 'root' => $root]]);
    return $dm->disk('local');
}

echo "\n{$cyan}══ Upload-root guard ══{$reset}\n\n";

test('first write into a local disk root drops the guard .htaccess', function () {
    UploadRootGuard::reset();
    $root = tmpRoot();
    localFs($root)->write('tenant/a.txt', 'x');
    $h = @file_get_contents($root . '/.htaccess');
    assertTrue($h !== false, 'guard missing');
    assertTrue(str_contains($h, 'X-Content-Type-Options "nosniff"'), 'nosniff');
    assertTrue(str_contains($h, 'Content-Security-Policy "sandbox"'), 'CSP sandbox');
    assertTrue(str_contains($h, 'Content-Disposition "attachment"'), 'attachment');
    assertTrue(str_contains($h, 'svgz?') && str_contains($h, 'xht(ml)?') && str_contains($h, 'html?') && str_contains($h, 'xml'), 'types');
    assertTrue(str_contains($h, 'Require all denied') && str_contains($h, 'phtml'), 'no php');
    rmrf($root);
});

test('an existing .htaccess is never overwritten', function () {
    UploadRootGuard::reset();
    $root = tmpRoot();
    file_put_contents($root . '/.htaccess', "# mine\n");
    localFs($root)->write('a.txt', 'x');
    assertTrue(file_get_contents($root . '/.htaccess') === "# mine\n", 'overwritten');
    rmrf($root);
});

test('guard v2: CSP sandbox on every file; multi-extension and xht/xsl names match', function () {
    $h = UploadRootGuard::HTACCESS;
    // The sandbox header must not sit inside a FilesMatch (it applies to all files).
    $headers = substr($h, strpos($h, '<IfModule mod_headers.c>'));
    $headers = substr($headers, 0, strpos($headers, '</IfModule>'));
    $beforeFiles = substr($headers, 0, (int) strpos($headers, '<FilesMatch'));
    assertTrue(str_contains($beforeFiles, 'Content-Security-Policy "sandbox"'), 'sandbox is not global');
    preg_match_all('/<FilesMatch "([^"]+)">/', $h, $m);
    $active = '/' . str_replace('/', '\/', $m[1][0]) . '/';
    foreach (['a.html', 'a.HTM', 'b.html.zz', 'c.xht', 'c.xhtml', 'd.svg.zz', 'e.xsl', 'e.xslt', 'f.xml', 'g.svgz', 'h.shtm'] as $n) {
        assertTrue(preg_match($active, $n) === 1, "attachment misses $n");
    }
    foreach (['photo.jpg', 'report.pdf', 'htmlnotes.txt', 'x.svgfoo'] as $n) {
        assertTrue(preg_match($active, $n) !== 1, "attachment over-matches $n");
    }
    $php = '/' . end($m[1]) . '/';
    assertTrue(preg_match($php, 'a.php.zz') === 1 && preg_match($php, 'a.phtml') === 1, 'php family');
    assertTrue(str_contains($h, 'ForceType application/octet-stream'), 'ForceType fallback');
});

test('an unmodified v1 guard is refreshed; an edited copy and an operator file are not', function () {
    UploadRootGuard::reset();
    $root = tmpRoot();
    $v1 = <<<'V1'
# FluxFiles upload-root guard: uploaded files are data, never code.
# (Only FileInfo/AuthConfig-level directives: no php_flag/Options, which a stricter
# AllowOverride would turn into a 500 for every upload.)
<IfModule mod_headers.c>
    Header always set X-Content-Type-Options "nosniff"
    <FilesMatch "\.(?i:html?|xhtml|shtml|xml|svgz?)$">
        Header always set Content-Security-Policy "sandbox"
        Header always set Content-Disposition "attachment"
    </FilesMatch>
</IfModule>
<FilesMatch "\.(?i:php[0-9]?|phtml|phar|pht|phps)$">
    <IfModule mod_authz_core.c>
        Require all denied
    </IfModule>
    <IfModule !mod_authz_core.c>
        Order deny,allow
        Deny from all
    </IfModule>
</FilesMatch>

V1;
    {
        assertTrue(hash('sha256', $v1) === 'da0c4af8bff16029e6b1931bd286fb0d1a2d628859084a472cb51e3a88bb5823', 'v1 hash pinned');
        file_put_contents($root . '/.htaccess', $v1);
        localFs($root)->write('a.txt', 'x');
        assertTrue(file_get_contents($root . '/.htaccess') === UploadRootGuard::HTACCESS, 'v1 not refreshed');
    }
    UploadRootGuard::reset();
    $edited = "# FluxFiles upload-root guard: uploaded files are data, never code.\n# my own rule\n";
    file_put_contents($root . '/.htaccess', $edited);
    localFs($root)->write('b.txt', 'x');
    assertTrue(file_get_contents($root . '/.htaccess') === $edited, 'an edited copy was overwritten');
    rmrf($root);
});

test('without mod_headers every upload is served as plain bytes', function () {
    $h = UploadRootGuard::HTACCESS;
    $p = strpos($h, '<IfModule !mod_headers.c>');
    assertTrue($p !== false, 'no-mod_headers block');
    $block = substr($h, $p, strpos($h, '</IfModule>', $p) - $p);
    assertTrue(str_contains($block, 'ForceType application/octet-stream') && !str_contains($block, 'FilesMatch'), 'applies to every file');
});

test('a root with index.php (a site docroot) is left alone', function () {
    UploadRootGuard::reset();
    $root = tmpRoot();
    file_put_contents($root . '/index.php', '<?php');
    localFs($root)->write('a.txt', 'x');
    assertTrue(!file_exists($root . '/.htaccess'), 'guard written into a docroot');
    rmrf($root);
});

test('the root guard is hidden from listings (isGuardKey) but a subfolder .htaccess is not', function () {
    UploadRootGuard::reset();
    $root = tmpRoot();
    $cfg = ['driver' => 'local', 'root' => $root];
    localFs($root)->write('a.txt', 'x');
    assertTrue(FileManager::isGuardKey($cfg, '.htaccess'), 'root guard hidden');
    assertTrue(!FileManager::isGuardKey($cfg, 'tenant/.htaccess'), 'nested is a normal key');
    assertTrue(!FileManager::isGuardKey(['driver' => 's3', 'root' => $root], '.htaccess'), 's3 unaffected');
    rmrf($root);
    // An operator's own root .htaccess is not ours: stays visible.
    UploadRootGuard::reset();
    $root = tmpRoot();
    file_put_contents($root . '/.htaccess', "# mine\n");
    assertTrue(!FileManager::isGuardKey(['driver' => 'local', 'root' => $root], '.htaccess'), 'foreign file stays visible');
    rmrf($root);
});

echo "\n{$cyan}══ frame-ancestors safe default ══{$reset}\n\n";

test('selfWhenUnset only applies when nothing is configured', function () {
    unset($_ENV['FLUXFILES_FRAME_ANCESTORS']);
    assertTrue(FrameAncestors::policy([]) === null, 'default unchanged');
    assertTrue(FrameAncestors::policy([], true) === "frame-ancestors 'self'", 'self default');
    assertTrue(FrameAncestors::policy(['https://a.example'], true) === "frame-ancestors 'self' https://a.example", 'allowed origins win');
    $_ENV['FLUXFILES_FRAME_ANCESTORS'] = 'https://b.example';
    assertTrue(FrameAncestors::policy([], true) === 'frame-ancestors https://b.example', 'explicit wins');
    unset($_ENV['FLUXFILES_FRAME_ANCESTORS']);
});

echo "\n{$cyan}══ Generic storage errors ══{$reset}\n\n";

test('delete failure: detail is logged, the client gets a generic message', function () {
    $root = tmpRoot();
    $dm = new DiskManager(['local' => ['driver' => 'local', 'root' => $root]]);
    $real = new LocalFilesystemAdapter($root);
    $boom = new class($real) implements \League\Flysystem\FilesystemAdapter {
        public function __construct(private $i) {}
        public function fileExists(string $p): bool { return $this->i->fileExists($p); }
        public function directoryExists(string $p): bool { return $this->i->directoryExists($p); }
        public function write(string $p, string $c, Config $cfg): void { $this->i->write($p, $c, $cfg); }
        public function writeStream(string $p, $c, Config $cfg): void { $this->i->writeStream($p, $c, $cfg); }
        public function read(string $p): string { return $this->i->read($p); }
        public function readStream(string $p) { return $this->i->readStream($p); }
        public function delete(string $p): void { throw new \RuntimeException('SECRET-BUCKET-DETAIL /srv/data/' . $p); }
        public function deleteDirectory(string $p): void { $this->i->deleteDirectory($p); }
        public function createDirectory(string $p, Config $cfg): void { $this->i->createDirectory($p, $cfg); }
        public function setVisibility(string $p, string $v): void { $this->i->setVisibility($p, $v); }
        public function visibility(string $p): \League\Flysystem\FileAttributes { return $this->i->visibility($p); }
        public function mimeType(string $p): \League\Flysystem\FileAttributes { return $this->i->mimeType($p); }
        public function lastModified(string $p): \League\Flysystem\FileAttributes { return $this->i->lastModified($p); }
        public function fileSize(string $p): \League\Flysystem\FileAttributes { return $this->i->fileSize($p); }
        public function listContents(string $p, bool $d): iterable { return $this->i->listContents($p, $d); }
        public function move(string $s, string $d, Config $cfg): void { $this->i->move($s, $d, $cfg); }
        public function copy(string $s, string $d, Config $cfg): void { $this->i->copy($s, $d, $cfg); }
    };
    $fs = new Filesystem($boom);
    $fs->write('tenant/a.txt', 'x');
    $p = new \ReflectionProperty($dm, 'disks'); $p->setAccessible(true); $p->setValue($dm, ['local' => $fs]);
    $c = new Claims('u', ['read', 'write', 'delete'], ['local'], 'tenant', 5, [], 0, false);
    $fm = new FileManager($dm, $c, new StorageMetadataHandler($dm));
    try {
        $fm->delete('local', 'a.txt');
        throw new \RuntimeException('expected failure');
    } catch (ApiException $e) {
        assertTrue($e->getErrorCode() === 'delete_failed', 'code ' . (string) $e->getErrorCode());
        assertTrue(!str_contains($e->getMessage(), 'SECRET') && !str_contains($e->getMessage(), '/srv/'), 'leaked: ' . $e->getMessage());
        assertTrue($e->getMessage() === 'Delete failed', 'msg ' . $e->getMessage());
    }
    rmrf($root);
});

test('no thrown ApiException in FileManager concatenates a raw exception message', function () {
    $src = (string) file_get_contents(__DIR__ . '/../../api/FileManager.php');
    foreach (glob(__DIR__ . '/../../api/Files/*.php') ?: [] as $part) {
        $src .= (string) file_get_contents($part);
    }
    assertTrue(preg_match("/new ApiException\\([^;]*\\.\\s*\\\$e2?->getMessage\\(\\)/", $src) !== 1, 'raw getMessage() still returned to the client');
});

test('audit 2026-12-06: no token (show_hidden or not) can replace or delete the root guard', function () {
    UploadRootGuard::reset();
    $root = tmpRoot();
    $dm = new DiskManager(['local' => ['driver' => 'local', 'root' => $root]]);
    $dm->disk('local')->write('a.txt', 'x');
    $claims = new \FluxFiles\Claims('admin', ['read', 'write', 'delete'], ['local'], '', 50, null, 0);
    $claims->showHidden = true;
    $fm = new \FluxFiles\FileManager($dm, $claims, new \FluxFiles\StorageMetadataHandler($dm));
    foreach (['.htaccess', '.HTACCESS'] as $k) {
        foreach ([fn () => $fm->delete('local', $k), fn () => $fm->trash('local', $k), fn () => $fm->rename('local', $k, 'x.txt')] as $op) {
            $code = 'allowed';
            try { $op(); } catch (\FluxFiles\ApiException $e) { $code = (string) $e->getErrorCode(); }
            assertTrue($code === 'system_path', "{$k}: {$code}");
        }
    }
    assertTrue(str_starts_with((string) file_get_contents($root . '/.htaccess'), '# FluxFiles upload-root guard'), 'guard intact');
    rmrf($root);
});

echo "\n  Total: " . ($passed + $failed) . "  {$green}Passed: {$passed}{$reset}  {$red}Failed: {$failed}{$reset}\n";
exit($failed > 0 ? 1 : 0);
