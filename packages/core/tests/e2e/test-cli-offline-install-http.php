<?php

/**
 * End-to-end test for the offline (air-gapped) module install:
 *   fluxfiles update <module> --download=<dir>   on a connected host
 *   fluxfiles install <zip> --manifest=<file>    on the offline host
 *
 * Runs the real CLI against a fake update server on an ephemeral loopback port. A throwaway
 * licence key and a throwaway RELEASE key (UpdateClient::overridePublicKeys, CLI-only test seam)
 * sign everything; modules install into a temp FLUXFILES_MODULES_PATH. Nothing in the repo is touched.
 *
 * Usage: php tests/e2e/test-cli-offline-install-http.php   (requires curl + sodium + zip)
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
$tmp = sys_get_temp_dir() . '/ff-offline-' . bin2hex(random_bytes(4));
mkdir($tmp, 0700);
mkdir("$tmp/dl", 0700);
mkdir("$tmp/saved", 0700);

$b64 = static fn (string $s): string => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
$licKp = sodium_crypto_sign_keypair();
$relKp = sodium_crypto_sign_keypair();
$otherKp = sodium_crypto_sign_keypair();
$LIC_PUB = base64_encode(sodium_crypto_sign_publickey($licKp));
$REL_PUB = base64_encode(sodium_crypto_sign_publickey($relKp));
$sign = static function (array $payload, string $kid, string $secret) use ($b64): string {
    $h = $b64((string) json_encode(['alg' => 'Ed25519', 'kid' => $kid]));
    $p = $b64((string) json_encode($payload));
    return "$h.$p." . $b64(sodium_crypto_sign_detached("$h.$p", $secret));
};
$now = time();
$licence = static fn (array $over = []): string => $sign(array_merge([
    'customer' => 'acme', 'edition' => 'studio', 'modules' => ['share', 'intake'], 'issued' => $now - 30 * 86400,
    'expires' => $now + 300 * 86400, 'jti' => bin2hex(random_bytes(12)), 'enforcement' => 'perpetual',
], $over), 'k1', sodium_crypto_sign_secretkey($licKp));

$mkZip = static function (string $path, string $version): string {
    $z = new ZipArchive();
    $z->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $z->addFromString('composer.json', (string) json_encode(['name' => 'fluxfiles/share', 'version' => $version]));
    $z->addFromString('src/Marker.php', "<?php // share $version\n");
    $z->close();
    return (string) file_get_contents($path);
};
$zip140 = $mkZip("$tmp/dl/share-1.4.0.zip", '1.4.0');

$s = stream_socket_server('tcp://127.0.0.1:0');
$PORT = (int) substr((string) strrchr((string) stream_socket_get_name($s, false), ':'), 1);
fclose($s);

// The update server's answer for share: a signed manifest whose short download expiry has
// ALREADY passed by the time `install` runs (the offline install must ignore it).
$manifest = static fn (array $over = [], ?string $secret = null): string => $sign(array_merge([
    'module' => 'share', 'version' => '1.4.0', 'url' => "http://127.0.0.1:$PORT/dl/share-1.4.0.zip",
    'sha256' => hash('sha256', $zip140), 'expires' => $now + 2, 'released' => $now - 20 * 86400,
], $over), 'r1', $secret ?? sodium_crypto_sign_secretkey($relKp));
file_put_contents("$tmp/share.manifest.served", $manifest());

file_put_contents("$tmp/router.php", <<<'PHP'
<?php
$path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (str_starts_with($path, '/dl/')) { $f = __DIR__ . '/dl/' . basename($path); if (is_file($f)) { readfile($f); return; } http_response_code(404); return; }
if ($path === '/update/share' && is_file(__DIR__ . '/busy')) {
    // The rate limiter answering a burst: two 503s (one with Retry-After), then the real answer.
    $n = (int) @file_get_contents(__DIR__ . '/busy.n'); file_put_contents(__DIR__ . '/busy.n', (string) ($n + 1));
    if ($n < 2) { http_response_code(503); header('Retry-After: 1'); echo 'slow down'; return; }
}
if ($path === '/update/share') { echo file_get_contents(__DIR__ . '/share.manifest.served'); return; }
http_response_code(404); echo 'unknown module';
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
    $rm = static function (string $d) use (&$rm): void {
        foreach (array_diff(scandir($d) ?: [], ['.', '..']) as $f) { is_dir("$d/$f") && !is_link("$d/$f") ? $rm("$d/$f") : @unlink("$d/$f"); }
        @rmdir($d);
    };
    $rm($tmp);
});
for ($i = 0; $i < 50; $i++) {
    $c = @fsockopen('127.0.0.1', $PORT, $en, $es, 0.2);
    if ($c) { fclose($c); break; }
    usleep(100000);
}

$modules = "$tmp/modules";
/** @return array{0:int,1:string,2:string} */
$cli = static function (array $args, array $env) use ($coreDir, $tmp, $LIC_PUB, $REL_PUB, $PORT, $modules): array {
    $full = $env + ['PATH' => (string) getenv('PATH'), 'HOME' => $tmp, 'FFTEST_AUTOLOAD' => $coreDir . '/vendor/autoload.php',
        'FFTEST_LIC_PUB' => $LIC_PUB, 'FFTEST_REL_PUB' => $REL_PUB,
        'FLUXFILES_UPDATE_URL' => "http://127.0.0.1:$PORT", 'FLUXFILES_LICENSE_REFRESH' => 'false',
        'FLUXFILES_LICENSE_FILE' => $tmp . '/none.json', 'FLUXFILES_SECRET' => str_repeat('s', 40),
        'FLUXFILES_MODULES_PATH' => $modules];
    $p = proc_open(array_merge([PHP_BINARY, '-d', 'auto_prepend_file=' . $tmp . '/seam.php', $coreDir . '/bin/fluxfiles'], $args),
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $tmp, $full);
    $out = (string) stream_get_contents($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]);
    return [proc_close($p), $out, $err];
};
$rmModules = static function () use ($modules): void { exec('rm -rf ' . escapeshellarg($modules)); };

echo "\n{$cyan}══ fluxfiles update --download / fluxfiles install (offline) ══{$reset}\n\n";

test('update <module> --download saves the zip + its signed manifest and installs nothing', function () use ($cli, $licence, $tmp, $modules, $zip140) {
    [$c, $out, $err] = $cli(['update', 'share', "--download=$tmp/saved"], ['FLUXFILES_LICENSE_KEY' => $licence()]);
    assertEqual(0, $c, $out . $err);
    assertEqual($zip140, (string) @file_get_contents("$tmp/saved/share-1.4.0.zip"));
    assertTrue(is_file("$tmp/saved/share-1.4.0.manifest"), 'manifest saved');
    assertTrue(str_contains($out, 'fluxfiles install'), 'prints the offline command: ' . $out);
    assertTrue(!is_dir("$modules/share"), 'not installed');
});

// From here on the served manifest has expired (expires = now + 2).
sleep(3);

test('install <zip> --manifest installs offline, ignoring the expired download window', function () use ($cli, $licence, $tmp, $modules) {
    [$c, $out, $err] = $cli(['install', "$tmp/saved/share-1.4.0.zip", "--manifest=$tmp/saved/share-1.4.0.manifest"],
        ['FLUXFILES_LICENSE_KEY' => $licence(), 'FLUXFILES_UPDATE_URL' => 'http://127.0.0.1:9']);
    assertEqual(0, $c, $out . $err);
    assertEqual("1.4.0\n", (string) @file_get_contents("$modules/share/.fluxfiles-version"));
    assertTrue(is_file("$modules/share/src/Marker.php"), 'extracted');
    assertTrue(str_contains($out, 'Installed share 1.4.0'), $out);
});

test('a zip that does not match the manifest sha256 is refused', function () use ($cli, $licence, $tmp, $mkZip, $rmModules, $modules) {
    $rmModules();
    $mkZip("$tmp/saved/tampered.zip", '9.9.9');
    [$c, , $err] = $cli(['install', "$tmp/saved/tampered.zip", "--manifest=$tmp/saved/share-1.4.0.manifest"], ['FLUXFILES_LICENSE_KEY' => $licence()]);
    assertEqual(1, $c);
    assertTrue(str_contains($err, 'sha256'), $err);
    assertTrue(!is_dir("$modules/share"), 'nothing installed');
});

test('a manifest not signed by the release key is refused', function () use ($cli, $licence, $tmp, $manifest, $otherKp) {
    file_put_contents("$tmp/saved/forged.manifest", $manifest([], sodium_crypto_sign_secretkey($otherKp)));
    [$c, , $err] = $cli(['install', "$tmp/saved/share-1.4.0.zip", "--manifest=$tmp/saved/forged.manifest"], ['FLUXFILES_LICENSE_KEY' => $licence()]);
    assertEqual(1, $c);
    assertTrue(str_contains($err, 'signature'), $err);
});

test('a licence that does not include the module, or no key at all, is refused', function () use ($cli, $licence, $tmp) {
    [$c, , $err] = $cli(['install', "$tmp/saved/share-1.4.0.zip", "--manifest=$tmp/saved/share-1.4.0.manifest"], ['FLUXFILES_LICENSE_KEY' => $licence(['modules' => ['intake']])]);
    assertEqual(1, $c);
    assertTrue(str_contains($err, 'does not include share'), $err);
    [$c2, , $err2] = $cli(['install', "$tmp/saved/share-1.4.0.zip", "--manifest=$tmp/saved/share-1.4.0.manifest"], []);
    assertEqual(1, $c2);
    assertTrue(str_contains($err2, 'does not verify'), $err2);
});

test('a lapsed annual key installs a build released inside its window, never a later or undated one', function () use ($cli, $licence, $tmp, $manifest, $now, $rmModules) {
    $lapsed = $licence(['expires' => $now - 10 * 86400]);
    $rmModules();
    [$c, $out, $err] = $cli(['install', "$tmp/saved/share-1.4.0.zip", "--manifest=$tmp/saved/share-1.4.0.manifest"], ['FLUXFILES_LICENSE_KEY' => $lapsed]);
    assertEqual(0, $c, 'released 20 days ago, window ended 10 days ago: ' . $out . $err);
    file_put_contents("$tmp/saved/late.manifest", $manifest(['released' => $now - 86400]));
    [$c2, , $err2] = $cli(['install', "$tmp/saved/share-1.4.0.zip", "--manifest=$tmp/saved/late.manifest"], ['FLUXFILES_LICENSE_KEY' => $lapsed]);
    assertEqual(1, $c2);
    assertTrue(str_contains($err2, 'after your update window'), $err2);
    file_put_contents("$tmp/saved/undated.manifest", $manifest(['released' => null]));
    [$c3, , $err3] = $cli(['install', "$tmp/saved/share-1.4.0.zip", "--manifest=$tmp/saved/undated.manifest"], ['FLUXFILES_LICENSE_KEY' => $lapsed]);
    assertEqual(1, $c3);
    assertTrue(str_contains($err3, 'not dated'), $err3);
});

test('a subscription key in its term installs (the annual window rule is for perpetual keys only)', function () use ($cli, $licence, $tmp, $now) {
    $sub = $licence(['enforcement' => 'subscription', 'expires' => $now + 20 * 86400]);
    [$c, $out, $err] = $cli(['install', "$tmp/saved/share-1.4.0.zip", "--manifest=$tmp/saved/share-1.4.0.manifest"], ['FLUXFILES_LICENSE_KEY' => $sub]);
    assertEqual(0, $c, $out . $err);
});

test('a manifest for a module this core does not know is refused', function () use ($cli, $licence, $tmp, $manifest) {
    file_put_contents("$tmp/saved/unknown.manifest", $manifest(['module' => 'no-such-module']));
    [$c, , $err] = $cli(['install', "$tmp/saved/share-1.4.0.zip", "--manifest=$tmp/saved/unknown.manifest"], ['FLUXFILES_LICENSE_KEY' => $licence()]);
    assertEqual(1, $c);
    assertTrue(str_contains($err, 'does not know'), $err);
});

test('usage errors: install without --manifest, --download with --check, --download to a missing dir', function () use ($cli, $licence, $tmp) {
    [$c] = $cli(['install', "$tmp/saved/share-1.4.0.zip"], []);
    assertEqual(1, $c);
    [$c2, , $err2] = $cli(['update', 'share', '--check', "--download=$tmp/saved"], ['FLUXFILES_LICENSE_KEY' => $licence()]);
    assertEqual(1, $c2);
    assertTrue(str_contains($err2, 'Usage'), $err2);
    [$c3, , $err3] = $cli(['update', 'share', "--download=$tmp/nope"], ['FLUXFILES_LICENSE_KEY' => $licence()]);
    assertEqual(1, $c3);
    assertTrue(str_contains($err3, 'not a writable directory'), $err3);
    [, , $help] = $cli(['nope'], []);
    assertTrue(str_contains($help, 'fluxfiles install'), 'help lists install');
});

test('an older release is not installed over a newer one unless --force', function () use ($cli, $licence, $tmp, $mkZip, $manifest, $modules, $rmModules) {
    $rmModules();
    [$c0, $o0, $e0] = $cli(['install', "$tmp/saved/share-1.4.0.zip", "--manifest=$tmp/saved/share-1.4.0.manifest"], ['FLUXFILES_LICENSE_KEY' => $licence()]);
    assertEqual(0, $c0, $o0 . $e0);
    $z = $mkZip("$tmp/saved/share-1.3.0.zip", '1.3.0');
    file_put_contents("$tmp/saved/old.manifest", $manifest(['version' => '1.3.0', 'sha256' => hash('sha256', $z)]));
    [$c, , $err] = $cli(['install', "$tmp/saved/share-1.3.0.zip", "--manifest=$tmp/saved/old.manifest"], ['FLUXFILES_LICENSE_KEY' => $licence()]);
    assertEqual(1, $c);
    assertTrue(str_contains($err, 'downgrade'), $err);
    assertEqual("1.4.0\n", (string) @file_get_contents("$modules/share/.fluxfiles-version"), 'still 1.4.0');
    [$c2, $o2, $e2] = $cli(['install', "$tmp/saved/share-1.3.0.zip", "--manifest=$tmp/saved/old.manifest", '--force'], ['FLUXFILES_LICENSE_KEY' => $licence()]);
    assertEqual(0, $c2, $o2 . $e2);
});

test('a plain-http update URL on a public host is refused (the key is a Bearer), loopback and the opt-in are not', function () use ($cli, $licence) {
    [$c, , $err] = $cli(['update', 'share', '--check'], ['FLUXFILES_LICENSE_KEY' => $licence(), 'FLUXFILES_UPDATE_URL' => 'http://updates.example.com']);
    assertEqual(1, $c);
    assertTrue(str_contains($err, 'https'), $err);
    [$c2, , $err2] = $cli(['update', 'share', '--check'], ['FLUXFILES_LICENSE_KEY' => $licence(), 'FLUXFILES_UPDATE_URL' => 'ftp://127.0.0.1']);
    assertEqual(1, $c2);
    assertTrue(str_contains($err2, 'https'), $err2);
    // The opt-in gets past the URL check (and then fails on the unreachable host, which is a different message).
    [, , $err3] = $cli(['update', 'share', '--check'], ['FLUXFILES_LICENSE_KEY' => $licence(), 'FLUXFILES_UPDATE_URL' => 'http://127.0.0.1:9', 'FLUXFILES_UPDATE_ALLOW_HTTP' => 'true']);
    assertTrue(!str_contains($err3, 'must be an https'), $err3);
});

test('a 503 from the update server (burst limit) is retried, not reported as a failure', function () use ($cli, $licence, $tmp, $manifest) {
    file_put_contents("$tmp/share.manifest.served", $manifest(['expires' => time() + 600]));
    file_put_contents("$tmp/busy", '1');
    @unlink("$tmp/busy.n");
    $t = microtime(true);
    [$c, $out, $err] = $cli(['update', 'share', '--check'], ['FLUXFILES_LICENSE_KEY' => $licence()]);
    unlink("$tmp/busy");
    assertEqual(0, $c, $out . $err);
    assertTrue(str_contains($out, 'Latest share'), $out);
    assertEqual(3, (int) file_get_contents("$tmp/busy.n"), 'two 503s then the answer');
    assertTrue(microtime(true) - $t >= 1.5, 'it waited for Retry-After between tries');
});

echo "\n  Total: " . ($passed + $failed) . "  {$green}Passed: {$passed}{$reset}  {$red}Failed: {$failed}{$reset}\n";
exit($failed > 0 ? 1 : 0);
