<?php

/**
 * VendorStorageGuard: a Composer install (core at <project>/vendor/fluxfiles/fluxfiles)
 * must not keep its uploads or runtime state inside vendor/, which `composer update`
 * replaces. Detection of the vendor layout, the default and env-set paths, symlinks and
 * not-yet-existing paths, and that a git clone / Docker layout is never refused. Also
 * checks the three entry points call it (serve, doctor, api/index.php).
 *
 * Usage: php tests/unit/test-vendor-storage-guard.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use FluxFiles\ApiException;
use FluxFiles\VendorStorageGuard;

$green = "\033[32m"; $red = "\033[31m"; $cyan = "\033[36m"; $reset = "\033[0m";
$passed = 0; $failed = 0;
function test(string $n, callable $f): void {
    global $passed, $failed, $green, $red, $reset;
    try { $f(); echo "  {$green}PASS{$reset} {$n}\n"; $passed++; }
    catch (\Throwable $e) { echo "  {$red}FAIL{$reset} {$n}: {$e->getMessage()}\n"; $failed++; }
}
function assertTrue($c, string $m = ''): void { if (!$c) throw new \RuntimeException($m ?: 'expected true'); }
function assertEqual($e, $a, string $m = ''): void { if ($e !== $a) throw new \RuntimeException(($m ? $m . ': ' : '') . 'expected ' . json_encode($e) . ' got ' . json_encode($a)); }
function rrm(string $d): void {
    foreach (array_diff(scandir($d) ?: [], ['.', '..']) as $f) { is_dir("$d/$f") && !is_link("$d/$f") ? rrm("$d/$f") : @unlink("$d/$f"); }
    @rmdir($d);
}
/** The disk set config/disks.php produces for a `local` root. */
function localDisk(string $root): array { return ['local' => ['driver' => 'local', 'root' => $root, 'url' => '/storage/uploads']]; }

$root = (string) realpath(sys_get_temp_dir()) . '/ff-vendorguard-' . bin2hex(random_bytes(4));
mkdir($root, 0777, true);
register_shutdown_function(static function () use ($root): void { rrm($root); });

// Composer dependency: <project>/vendor/{autoload.php,composer/,fluxfiles/fluxfiles}
$project = "$root/project";
$vendor = "$project/vendor";
$depCore = "$vendor/fluxfiles/fluxfiles";
mkdir("$depCore/storage/uploads", 0777, true);
mkdir("$vendor/composer", 0777, true);
file_put_contents("$vendor/autoload.php", "<?php\n");
mkdir("$project/storage/fluxfiles/uploads", 0777, true);
// git clone / Docker: <app>/packages/core (no Composer vendor two levels up)
$cloneCore = "$root/app/packages/core";
mkdir("$cloneCore/storage/uploads", 0777, true);

echo "\n{$cyan}══ VendorStorageGuard ══{$reset}\n\n";

test('vendorDir: a Composer dependency is detected, a git clone / Docker layout is not', function () use ($depCore, $vendor, $cloneCore) {
    assertEqual(realpath($vendor), VendorStorageGuard::vendorDir($depCore));
    assertEqual(null, VendorStorageGuard::vendorDir($cloneCore));
});

test('vendorDir: two levels up without Composer\'s autoload.php + composer/ is not a vendor dir', function () use ($root) {
    $fake = "$root/fake/x/y";
    mkdir($fake, 0777, true);
    file_put_contents("$root/fake/autoload.php", "<?php\n"); // no composer/ dir
    assertEqual(null, VendorStorageGuard::vendorDir($fake));
});

test('the monorepo core itself is not a Composer dependency', function () {
    assertEqual(null, VendorStorageGuard::vendorDir(dirname(__DIR__, 2)));
});

test('Composer defaults (no env): storage/ and storage/uploads inside vendor/ are both refused', function () use ($depCore) {
    $p = VendorStorageGuard::problems(localDisk($depCore . '/storage/uploads'), [], $depCore);
    assertEqual(['FLUXFILES_STORAGE_PATH', 'FLUXFILES_LOCAL_ROOT'], array_keys($p));
    $msg = VendorStorageGuard::message($p);
    assertTrue(str_contains($msg, 'FLUXFILES_STORAGE_PATH') && str_contains($msg, 'FLUXFILES_LOCAL_ROOT') && str_contains($msg, 'outside vendor/'), $msg);
});

test('a local disk with no root falls back to the package storage/uploads (refused)', function () use ($depCore) {
    $p = VendorStorageGuard::problems(['local' => ['driver' => 'local']], ['FLUXFILES_STORAGE_PATH' => '/nonexistent-ff/state'], $depCore);
    assertEqual(['FLUXFILES_LOCAL_ROOT'], array_keys($p));
});

test('both outside vendor/: no problem', function () use ($depCore, $project) {
    $env = ['FLUXFILES_STORAGE_PATH' => "$project/storage/fluxfiles"];
    assertEqual([], VendorStorageGuard::problems(localDisk("$project/storage/fluxfiles/uploads"), $env, $depCore));
});

test('only the storage path moved: the local root is still refused (and vice versa)', function () use ($depCore, $project) {
    $p = VendorStorageGuard::problems(localDisk("$depCore/storage/uploads"), ['FLUXFILES_STORAGE_PATH' => "$project/storage/fluxfiles"], $depCore);
    assertEqual(['FLUXFILES_LOCAL_ROOT'], array_keys($p));
    $p = VendorStorageGuard::problems(localDisk("$project/storage/fluxfiles/uploads"), [], $depCore);
    assertEqual(['FLUXFILES_STORAGE_PATH'], array_keys($p));
});

test('an empty FLUXFILES_STORAGE_PATH counts as unset (the package default)', function () use ($depCore, $project) {
    $p = VendorStorageGuard::problems(localDisk("$project/storage/fluxfiles/uploads"), ['FLUXFILES_STORAGE_PATH' => '  '], $depCore);
    assertEqual(['FLUXFILES_STORAGE_PATH'], array_keys($p));
});

test('anywhere under vendor/ is refused, even outside the fluxfiles package; a not-yet-created dir too', function () use ($depCore, $vendor) {
    $p = VendorStorageGuard::problems(localDisk("$vendor/my-uploads/not/created"), ['FLUXFILES_STORAGE_PATH' => "$vendor/state-new"], $depCore);
    assertEqual(['FLUXFILES_STORAGE_PATH', 'FLUXFILES_LOCAL_ROOT'], array_keys($p));
});

test('`..` and symlinks are resolved: a path that only looks outside vendor/ is refused', function () use ($depCore, $project, $root) {
    $p = VendorStorageGuard::problems(localDisk("$project/storage/../vendor/fluxfiles/fluxfiles/storage/uploads"), ['FLUXFILES_STORAGE_PATH' => "$project/storage/fluxfiles"], $depCore);
    assertEqual(['FLUXFILES_LOCAL_ROOT'], array_keys($p), 'dot-dot');
    if (@symlink("$depCore/storage", "$root/link-into-vendor")) {
        $p = VendorStorageGuard::problems(localDisk("$root/link-into-vendor/uploads"), ['FLUXFILES_STORAGE_PATH' => "$root/link-into-vendor/new"], $depCore);
        assertEqual(['FLUXFILES_STORAGE_PATH', 'FLUXFILES_LOCAL_ROOT'], array_keys($p), 'symlink');
    }
});

test('a sibling dir sharing the vendor prefix (vendor-data/) is not inside vendor/', function () use ($depCore, $project) {
    mkdir("$project/vendor-data", 0777, true);
    $env = ['FLUXFILES_STORAGE_PATH' => "$project/vendor-data"];
    assertEqual([], VendorStorageGuard::problems(localDisk("$project/vendor-data/uploads"), $env, $depCore));
});

test('other local disks are checked by name; s3/sftp disks are ignored', function () use ($depCore, $project) {
    $disks = localDisk("$project/storage/fluxfiles/uploads") + [
        'archive' => ['driver' => 'local', 'root' => "$depCore/storage/archive"],
        's3' => ['driver' => 's3', 'root' => "$depCore/storage/x"],
    ];
    $p = VendorStorageGuard::problems($disks, ['FLUXFILES_STORAGE_PATH' => "$project/storage/fluxfiles"], $depCore);
    assertEqual(["disk 'archive' root"], array_keys($p));
});

test('git clone / Docker: the bundled storage/ is never refused', function () use ($cloneCore) {
    assertEqual([], VendorStorageGuard::problems(localDisk("$cloneCore/storage/uploads"), [], $cloneCore));
});

test('assertSafe: 500 storage_inside_vendor, and the HTTP message names no path', function () use ($depCore) {
    \FluxFiles\Log::setSink(static function (string $m): void {}); // keep the test output clean
    try {
        VendorStorageGuard::assertSafe(localDisk("$depCore/storage/uploads"), [], $depCore);
        throw new \RuntimeException('no exception');
    } catch (ApiException $e) {
        assertEqual(500, $e->getHttpCode());
        assertEqual('storage_inside_vendor', $e->getErrorCode());
        assertTrue(!str_contains($e->getMessage(), $depCore), 'path leaked: ' . $e->getMessage());
    } finally {
        \FluxFiles\Log::setSink(null);
    }
});

test('the entry points call the guard (serve, doctor, api/index.php) and the error code is translated', function () {
    $core = dirname(__DIR__, 2);
    $cli = (string) file_get_contents("$core/bin/fluxfiles");
    assertTrue(substr_count($cli, 'VendorStorageGuard::problems(') >= 2, 'bin/fluxfiles: serve + doctor');
    $index = (string) file_get_contents("$core/api/index.php");
    assertTrue(str_contains($index, 'VendorStorageGuard::assertSafe('), 'api/index.php');
    // Before the first data route (the public /stream + /img included).
    assertTrue(strpos($index, 'VendorStorageGuard::assertSafe(') < strpos($index, "\$uri === '/api/fm/stream'"), 'guard after /api/fm/stream');
    $en = json_decode((string) file_get_contents("$core/lang/en.json"), true);
    assertTrue(isset($en['error']['storage_inside_vendor']), 'en.json error.storage_inside_vendor');
});

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
