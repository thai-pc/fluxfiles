<?php

/**
 * End-to-end test for `fluxfiles activate` (docs/design/ACTIVATION-UX-DESIGN.md §2): a key
 * pasted on stdin is verified offline, stored as the activated key in the data dir, every
 * module it includes is installed into <data dir>/modules, and the token step is printed.
 *
 * Runs the real CLI against a fake update server on an ephemeral loopback port, with a
 * throwaway licence key and a throwaway RELEASE key (CLI-only test seams). The data dir is a
 * temp FLUXFILES_STORAGE_PATH. Nothing in the repo is touched.
 *
 * Usage: php tests/e2e/test-cli-activate-http.php   (requires curl + sodium + zip + proc_open)
 */

declare(strict_types=1);

$green = "\033[32m"; $red = "\033[31m"; $cyan = "\033[36m"; $reset = "\033[0m";
$passed = 0; $failed = 0;
function test(string $name, callable $fn): void {
    global $passed, $failed, $green, $red, $reset;
    try { $fn(); echo "  {$green}PASS{$reset} {$name}\n"; $passed++; }
    catch (\Throwable $e) { echo "  {$red}FAIL{$reset} {$name}: {$e->getMessage()}\n"; $failed++; }
}
function assertEqual($e, $a, string $m = ''): void { if ($e !== $a) throw new \RuntimeException(($m ? $m . ': ' : '') . 'expected ' . json_encode($e) . ' got ' . json_encode($a)); }
function assertTrue($c, string $m = ''): void { if (!$c) throw new \RuntimeException($m ?: 'expected true'); }

if (!function_exists('curl_init') || !function_exists('proc_open') || !function_exists('sodium_crypto_sign_keypair') || !class_exists('ZipArchive')) {
    echo "SKIP: needs curl + proc_open + sodium + zip\n";
    exit(0);
}

$coreDir = (string) realpath(__DIR__ . '/../..');
$tmp = sys_get_temp_dir() . '/ff-activate-' . bin2hex(random_bytes(4));
mkdir($tmp . '/dl', 0700, true);

$b64 = static fn (string $s): string => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
$licKp = sodium_crypto_sign_keypair();
$relKp = sodium_crypto_sign_keypair();
$LIC_PUB = base64_encode(sodium_crypto_sign_publickey($licKp));
$REL_PUB = base64_encode(sodium_crypto_sign_publickey($relKp));
$sign = static function (array $payload, string $kid, string $secret) use ($b64): string {
    $h = $b64((string) json_encode(['alg' => 'Ed25519', 'kid' => $kid]));
    $p = $b64((string) json_encode($payload));
    return "$h.$p." . $b64(sodium_crypto_sign_detached("$h.$p", $secret));
};
$now = time();
$licence = static fn (array $over = []): string => $sign(array_merge([
    'customer' => 'acme', 'edition' => 'studio', 'modules' => ['share', 'intake'], 'issued' => $now - 86400,
    'expires' => $now + 300 * 86400, 'jti' => bin2hex(random_bytes(12)), 'enforcement' => 'perpetual',
], $over), 'k1', sodium_crypto_sign_secretkey($licKp));

$z = new ZipArchive();
$z->open("$tmp/dl/share-1.5.0.zip", ZipArchive::CREATE | ZipArchive::OVERWRITE);
$z->addFromString('composer.json', (string) json_encode(['name' => 'fluxfiles/share', 'version' => '1.5.0']));
$z->addFromString('src/Marker.php', "<?php // share 1.5.0\n");
// The class ModuleRegistry::installed() looks for: a module counts as installed when it loads.
$z->addFromString('src/ShareModule.php', "<?php\nnamespace FluxFiles\\Share;\nfinal class ShareModule implements \\FluxFiles\\VersionedModuleInterface { public static function id(): string { return \"share\"; } public static function claim(): string { return \"allow_share\"; } public static function coreApi(): int { return 2; } }\n");
$z->close();
$zip = (string) file_get_contents("$tmp/dl/share-1.5.0.zip");

$s = stream_socket_server('tcp://127.0.0.1:0');
$PORT = (int) substr((string) strrchr((string) stream_socket_get_name($s, false), ':'), 1);
fclose($s);

file_put_contents("$tmp/share.manifest", $sign([
    'module' => 'share', 'version' => '1.5.0', 'url' => "http://127.0.0.1:$PORT/dl/share-1.5.0.zip",
    'sha256' => hash('sha256', $zip), 'expires' => $now + 3600, 'released' => $now - 86400,
], 'r1', sodium_crypto_sign_secretkey($relKp)));
file_put_contents("$tmp/router.php", <<<'PHP'
<?php
$path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (str_starts_with($path, '/dl/')) { $f = __DIR__ . '/dl/' . basename($path); if (is_file($f)) { readfile($f); return; } http_response_code(404); return; }
if ($path === '/update/share') { echo file_get_contents(__DIR__ . '/share.manifest'); return; }
http_response_code(404); echo 'unknown module';   // intake has no release yet: --all skips it
PHP);
file_put_contents("$tmp/seam.php", <<<'PHP'
<?php
define('FLUXFILES_TESTING', true);
require getenv('FFTEST_AUTOLOAD');
\FluxFiles\LicenseManager::overridePublicKeys(['k1' => getenv('FFTEST_LIC_PUB')]);
\FluxFiles\UpdateClient::overridePublicKeys(['r1' => getenv('FFTEST_REL_PUB')]);
PHP);

$srv = proc_open([PHP_BINARY, '-S', "127.0.0.1:$PORT", "$tmp/router.php"],
    [0 => ['pipe', 'r'], 1 => ['file', "$tmp/srv.out", 'w'], 2 => ['file', "$tmp/srv.err", 'w']], $pipes, $tmp, ['PATH' => (string) getenv('PATH')]);
register_shutdown_function(static function () use ($srv, $tmp): void {
    @proc_terminate($srv); @proc_close($srv);
    if (getenv('FXT_KEEP')) { return; }
    exec('rm -rf ' . escapeshellarg($tmp));
});
for ($i = 0; $i < 50; $i++) {
    $c = @fsockopen('127.0.0.1', $PORT, $en, $es, 0.2);
    if ($c) { fclose($c); break; }
    usleep(100000);
}

$state = "$tmp/state";
/** @return array{0:int,1:string,2:string} exit code, stdout, stderr */
$cli = static function (array $args, array $env = [], string $stdin = '') use ($coreDir, $tmp, $LIC_PUB, $REL_PUB, $PORT, $state): array {
    $full = $env + ['PATH' => (string) getenv('PATH'), 'HOME' => $tmp, 'FFTEST_AUTOLOAD' => $coreDir . '/vendor/autoload.php',
        'FFTEST_LIC_PUB' => $LIC_PUB, 'FFTEST_REL_PUB' => $REL_PUB,
        'FLUXFILES_UPDATE_URL' => "http://127.0.0.1:$PORT", 'FLUXFILES_LICENSE_REFRESH' => 'false',
        'FLUXFILES_SECRET' => str_repeat('s', 40), 'FLUXFILES_STORAGE_PATH' => $state];
    $p = proc_open(array_merge([PHP_BINARY, '-d', 'auto_prepend_file=' . $tmp . '/seam.php', $coreDir . '/bin/fluxfiles'], $args),
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $tmp, $full);
    fwrite($pipes[0], $stdin);
    fclose($pipes[0]);
    $out = (string) stream_get_contents($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]);
    return [proc_close($p), $out, $err];
};
$clean = static function () use ($state): void { exec('rm -rf ' . escapeshellarg($state)); };

echo "\n{$cyan}══ fluxfiles activate ══{$reset}\n\n";

test('a key passed as an argument is refused and nothing is stored', function () use ($cli, $licence, $state, $clean) {
    $clean();
    $key = $licence();
    [$c, $out, $err] = $cli(['activate', $key]);
    assertEqual(1, $c);
    assertTrue(str_contains($err, 'shell history'), $err);
    assertTrue(!str_contains($out . $err, $key), 'the key was echoed');
    assertTrue(!is_dir("$state/license"), 'stored anyway');
});

test('activate (stdin): stores the key, installs the licensed modules into <data dir>/modules, prints the token step', function () use ($cli, $licence, $state, $clean, $zip) {
    $clean();
    $key = $licence();
    [$c, $out, $err] = $cli(['activate'], [], "  " . substr($key, 0, 50) . "\n" . substr($key, 50) . "\n");
    assertEqual(0, $c, $out . $err);
    assertTrue(str_contains($out, 'Licence activated: studio'), $out);
    assertTrue(is_file("$state/license/license-refresh.json"), 'activated key file');
    assertEqual('self', json_decode((string) file_get_contents("$state/license/license-refresh.json"), true)['anchor'] ?? null);
    assertTrue(is_file("$state/modules/share/src/Marker.php"), 'share installed into the data dir: ' . $out . $err);
    assertTrue(str_contains($out, "'edition' => 'studio'") && str_contains($out, 'create_token('), 'token step: ' . $out);
    assertTrue(!str_contains($out . $err, $key) && !str_contains($out . $err, substr($key, -30)), 'the key was printed');
});

test('license status then reports the activated key, with no env key at all', function () use ($cli) {
    [$c, $out, $err] = $cli(['license', 'status', '--json']);
    assertEqual(0, $c, $out . $err);
    $j = json_decode($out, true);
    assertEqual('activated', $j['source'] ?? null);
    assertEqual('studio', $j['edition'] ?? null);
    assertEqual(true, $j['configured'] ?? null);
    $ms = array_column($j['module_status'] ?? [], 'next', 'id');
    assertTrue(array_key_exists('share', $ms) && $ms['share'] === null, 'share installed and ready: ' . json_encode($ms));
    assertEqual('install', $ms['intake'] ?? null, 'intake (no release yet) still needs installing');
    assertEqual('plan', $ms['ocr'] ?? null, 'ocr is not in the plan');
});

test('update --all works from the activated key (no FLUXFILES_LICENSE_KEY)', function () use ($cli, $state) {
    exec('rm -rf ' . escapeshellarg("$state/modules"));
    [$c, $out, $err] = $cli(['update', '--all']);
    assertEqual(0, $c, $out . $err);
    assertTrue(is_file("$state/modules/share/src/Marker.php"), $out . $err);
});

test('a key that does not verify is refused, and an existing activation is kept', function () use ($cli, $licence, $state) {
    $before = (string) file_get_contents("$state/license/license-refresh.json");
    [$c, $out, $err] = $cli(['activate'], [], substr($licence(), 0, -6) . "AAAAAA\n");
    assertEqual(1, $c);
    assertTrue(str_contains($err, 'does not verify'), $err);
    assertEqual($before, (string) file_get_contents("$state/license/license-refresh.json"), 'the stored key changed');
});

test('--no-install stores the key only; an env key that differs is warned about', function () use ($cli, $licence, $state, $clean) {
    $clean();
    [$c, $out, $err] = $cli(['activate', '--no-install'], ['FLUXFILES_LICENSE_KEY' => $licence(['edition' => 'pro', 'modules' => ['share']])], $licence() . "\n");
    assertEqual(0, $c, $out . $err);
    assertTrue(!is_dir("$state/modules"), 'installed despite --no-install');
    assertTrue(str_contains($err, 'FLUXFILES_LICENSE_KEY is set to a different key'), $err);
});

test('update with no key at all points at fluxfiles activate', function () use ($cli, $clean) {
    $clean();
    [$c, $out, $err] = $cli(['update', '--all']);
    assertEqual(1, $c);
    assertTrue(str_contains($err, 'fluxfiles activate'), $err);
});

echo "\n  Total: " . ($passed + $failed) . "  {$green}Passed: {$passed}{$reset}  {$red}Failed: {$failed}{$reset}\n";
exit($failed > 0 ? 1 : 0);
