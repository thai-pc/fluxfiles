<?php

/**
 * Where a paid module is installed and where the autoloader looks (ModulePaths +
 * ModuleAutoloader + DataDir): FLUXFILES_MODULES_PATH > <data dir>/modules > host vendor >
 * core's own vendor, and never the monorepo sibling packages/<module>. The data dir keeps
 * modules out of vendor/, so a redeploy does not remove them. Module names are made up (ffmp*).
 *
 * Usage: php tests/unit/test-module-paths.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use FluxFiles\DataDir;
use FluxFiles\ModuleAutoloader;
use FluxFiles\ModulePaths;
use FluxFiles\UpdateClient;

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

$root = (string) realpath(sys_get_temp_dir()) . '/ff-modpaths-' . bin2hex(random_bytes(4));
mkdir($root, 0777, true);
register_shutdown_function(static function () use ($root): void { rrm($root); });

// Layout 1: core as a Composer dependency: <host>/vendor/fluxfiles/fluxfiles
$depCore = "$root/host/vendor/fluxfiles/fluxfiles";
mkdir($depCore, 0777, true);
// Layout 2: Docker / git clone: /app/packages/core, with a packages/ffmpshare sibling that must be ignored
$cloneCore = "$root/app/packages/core";
mkdir($cloneCore, 0777, true);
mkdir("$root/app/packages/ffmpshare/src", 0777, true);

echo "\n{$cyan}══ ModulePaths ══{$reset}\n\n";

test('standalone (Docker / git clone): core\'s storage/modules (the mounted volume), never the monorepo sibling', function () use ($cloneCore, $root) {
    assertEqual($cloneCore . '/storage/modules/ffmpshare', ModulePaths::installDir('ffmpshare', $cloneCore, []));
    assertEqual(null, ModulePaths::hostBase($cloneCore));
    assertEqual([$cloneCore . '/storage/modules', $cloneCore . '/vendor/fluxfiles'], ModulePaths::bases($cloneCore, []), 'the old vendor location is still searched');
    foreach (ModulePaths::bases($cloneCore, []) as $b) {
        assertTrue(!str_contains($b, '/packages/ffmpshare'), 'sibling used: ' . $b);
    }
});

test('Composer dependency without a project storage/: the host vendor/fluxfiles (no data dir)', function () use ($depCore, $root) {
    $host = $root . '/host/vendor/fluxfiles';
    assertEqual($host, ModulePaths::hostBase($depCore));
    assertEqual(null, DataDir::path([], $depCore));
    assertEqual($host . '/ffmpshare', ModulePaths::installDir('ffmpshare', $depCore, []));
    assertEqual([$host, $depCore . '/vendor/fluxfiles'], ModulePaths::bases($depCore, []));
});

test('Composer dependency with a project storage/ (Laravel): <project>/storage/fluxfiles/modules, outside vendor/', function () use ($depCore, $root) {
    mkdir($root . '/host/storage', 0777, true);
    try {
        assertEqual($root . '/host/storage/fluxfiles', DataDir::path([], $depCore));
        assertEqual($root . '/host/storage/fluxfiles/modules/ffmpshare', ModulePaths::installDir('ffmpshare', $depCore, []));
        assertEqual([$root . '/host/storage/fluxfiles/modules', $root . '/host/vendor/fluxfiles', $depCore . '/vendor/fluxfiles'],
            ModulePaths::bases($depCore, []), 'both vendor locations are still searched, after it');
    } finally {
        rmdir($root . '/host/storage');
    }
});

test('FLUXFILES_STORAGE_PATH (absolute) is the data dir for every layout; a relative one is ignored', function () use ($depCore, $cloneCore, $root) {
    $env = ['FLUXFILES_STORAGE_PATH' => $root . '/state/'];
    assertEqual($root . '/state', DataDir::path($env, $cloneCore));
    assertEqual($root . '/state/modules/m', ModulePaths::installDir('m', $cloneCore, $env));
    assertEqual($root . '/state/modules/m', ModulePaths::installDir('m', $depCore, $env));
    assertEqual($cloneCore . '/storage', DataDir::path(['FLUXFILES_STORAGE_PATH' => 'rel/state'], $cloneCore));
});

test('FLUXFILES_MODULES_PATH beats both, trailing slash tolerated', function () use ($depCore, $cloneCore, $root) {
    $env = ['FLUXFILES_MODULES_PATH' => $root . '/data/modules/'];
    assertEqual($root . '/data/modules/ffmpshare', ModulePaths::installDir('ffmpshare', $depCore, $env));
    assertEqual($root . '/data/modules/ffmpshare', ModulePaths::installDir('ffmpshare', $cloneCore, $env));
    assertEqual($root . '/data/modules', ModulePaths::bases($cloneCore, $env)[0]);
    assertEqual(3, count(ModulePaths::bases($cloneCore, $env)), 'env, data dir, core vendor');
});

test('a relative or blank FLUXFILES_MODULES_PATH is ignored', function () use ($cloneCore) {
    foreach (['', '   ', 'modules', './modules', '../x'] as $v) {
        assertEqual($cloneCore . '/storage/modules/m', ModulePaths::installDir('m', $cloneCore, ['FLUXFILES_MODULES_PATH' => $v]), json_encode($v));
    }
});

test('a Windows drive path counts as absolute', function () {
    assertEqual('C:\\ff\\mods/', ModuleAutoloader::envBase(['FLUXFILES_MODULES_PATH' => 'C:\\ff\\mods\\']) );
});

echo "\n{$cyan}══ Autoloader finds what the installer wrote ══{$reset}\n\n";

test('a module installed to FLUXFILES_MODULES_PATH is loadable, and so is the core-vendor layout', function () use ($root, $cloneCore) {
    $zipPath = "$root/m.zip";
    $z = new ZipArchive();
    $z->open($zipPath, ZipArchive::CREATE);
    $z->addFromString('composer.json', '{"name":"fluxfiles/ffmpone"}');
    $z->addFromString('src/Thing.php', "<?php\nnamespace FluxFiles\\Ffmpone;\nclass Thing { const OK = 1; }\n");
    $z->close();
    $bytes = (string) file_get_contents($zipPath);

    $env = ['FLUXFILES_MODULES_PATH' => $root . '/vol'];
    $dest = ModulePaths::installDir('ffmpone', $cloneCore, $env);
    (new UpdateClient([]))->install($bytes, $dest);
    assertTrue(is_file($root . '/vol/ffmpone/src/Thing.php'));

    assertTrue(!class_exists('FluxFiles\\Ffmpone\\Thing', true), 'must not load while the env var is unset');
    $_ENV['FLUXFILES_MODULES_PATH'] = $root . '/vol';
    try {
        assertTrue(class_exists('FluxFiles\\Ffmpone\\Thing', true), 'not loaded from FLUXFILES_MODULES_PATH');
        assertEqual($root . '/vol/', ModuleAutoloader::bases()[0]);
    } finally {
        unset($_ENV['FLUXFILES_MODULES_PATH']);
    }
});

test('the install dir with no env is one the stock autoloader searches (core storage/modules), before vendor', function () {
    $core = (string) realpath(__DIR__ . '/../..');
    $saved = $_ENV['FLUXFILES_STORAGE_PATH'] ?? null;
    unset($_ENV['FLUXFILES_STORAGE_PATH']);
    try {
        $dest = ModulePaths::installDir('ffmptwo', $core, []);
        // This checkout is a monorepo clone: no host vendor, so the data dir is core's storage/.
        assertEqual($core . '/storage/modules/ffmptwo', $dest);
        $bases = ModuleAutoloader::bases();
        $data = array_search($core . '/storage/modules/', $bases, true);
        $vendor = array_search($core . '/vendor/fluxfiles/', $bases, true);
        assertTrue($data !== false, 'stock autoloader does not search ' . $core . '/storage/modules/');
        assertTrue($vendor !== false && $data < $vendor, 'the data dir must be searched before vendor');
    } finally {
        if ($saved !== null) { $_ENV['FLUXFILES_STORAGE_PATH'] = $saved; }
    }
});

test('a module left in the old vendor location still loads; a newer copy in the data dir wins', function () use ($root) {
    $state = $root . '/state2';
    @mkdir($state . '/modules/ffmpsix/src', 0777, true);
    $core = (string) realpath(__DIR__ . '/../..');
    @mkdir($core . '/vendor/fluxfiles/ffmpsix/src', 0777, true);
    @mkdir($core . '/vendor/fluxfiles/ffmpseven/src', 0777, true);
    file_put_contents($core . '/vendor/fluxfiles/ffmpsix/src/Who.php', "<?php\nnamespace FluxFiles\\Ffmpsix;\nclass Who { const FROM = 'vendor'; }\n");
    file_put_contents($state . '/modules/ffmpsix/src/Who.php', "<?php\nnamespace FluxFiles\\Ffmpsix;\nclass Who { const FROM = 'data'; }\n");
    file_put_contents($core . '/vendor/fluxfiles/ffmpseven/src/Old.php', "<?php\nnamespace FluxFiles\\Ffmpseven;\nclass Old { const FROM = 'vendor'; }\n");
    $_ENV['FLUXFILES_STORAGE_PATH'] = $state;
    try {
        assertEqual('data', \FluxFiles\Ffmpsix\Who::FROM, 'the data dir copy must win');
        assertEqual('vendor', \FluxFiles\Ffmpseven\Old::FROM, 'an install from before the data dir must keep working');
    } finally {
        unset($_ENV['FLUXFILES_STORAGE_PATH']);
        rrm($core . '/vendor/fluxfiles/ffmpsix');
        rrm($core . '/vendor/fluxfiles/ffmpseven');
    }
});

test('env base is searched before the stock bases (precedence matches the installer)', function () use ($root) {
    @mkdir($root . '/first/ffmpthree/src', 0777, true);
    file_put_contents($root . '/first/ffmpthree/src/Who.php', "<?php\nnamespace FluxFiles\\Ffmpthree;\nclass Who { const FROM = 'env'; }\n");
    $_ENV['FLUXFILES_MODULES_PATH'] = $root . '/first';
    try {
        assertEqual('env', \FluxFiles\Ffmpthree\Who::FROM);
    } finally {
        unset($_ENV['FLUXFILES_MODULES_PATH']);
    }
});

echo "\n{$cyan}══ Unusable values, installed detection, WordPress ══{$reset}\n\n";

test('a filesystem root, a UNC path and a relative path are refused; the reason is reported', function () use ($root) {
    foreach (['/', '//', '///', '//srv/share', '\\\\srv\\share', 'C:\\', 'C:', 'rel/dir'] as $bad) {
        assertEqual(null, ModuleAutoloader::envBase(['FLUXFILES_MODULES_PATH' => $bad]), $bad);
        assertTrue(str_contains((string) ModulePaths::envProblem(['FLUXFILES_MODULES_PATH' => $bad]), 'is ignored'), $bad);
    }
    assertEqual(null, ModulePaths::envProblem([]), 'unset is not a problem');
    assertTrue(str_contains((string) ModulePaths::envProblem(['FLUXFILES_MODULES_PATH' => $root . '/nope']), 'does not exist'));
    assertEqual(null, ModulePaths::envProblem(['FLUXFILES_MODULES_PATH' => $root]));
});

test('isInstalled looks for the directory under every install base (no class loading)', function () use ($cloneCore, $root) {
    assertTrue(!ModulePaths::isInstalled('ffmpfour', $cloneCore, []));
    mkdir($cloneCore . '/vendor/fluxfiles/ffmpfour', 0777, true);
    assertTrue(ModulePaths::isInstalled('ffmpfour', $cloneCore, []));
    mkdir($root . '/vol2/ffmpfive', 0777, true);
    assertTrue(ModulePaths::isInstalled('ffmpfive', $cloneCore, ['FLUXFILES_MODULES_PATH' => $root . '/vol2']));
    assertTrue(!ModulePaths::isInstalled('ffmpfive', $cloneCore, []));
});

test('inside WordPress (ABSPATH) FLUXFILES_MODULES_PATH is not honoured', function () use ($root) {
    define('ABSPATH', $root . '/');   // last test: a constant cannot be undefined
    assertEqual(null, ModuleAutoloader::envBase(['FLUXFILES_MODULES_PATH' => $root]));
    assertTrue(str_contains((string) ModulePaths::envProblem(['FLUXFILES_MODULES_PATH' => $root]), 'WordPress'));
    assertEqual(null, DataDir::path(['FLUXFILES_STORAGE_PATH' => $root], $root), 'no data dir inside WordPress');
});

echo "\n" . ($failed === 0 ? $green : $red) . "{$passed} passed, {$failed} failed{$reset}\n";
exit($failed === 0 ? 0 : 1);
