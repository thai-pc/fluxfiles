<?php

/**
 * `fluxfiles update` (server reason printed, --all) and `fluxfiles license status`, run as the
 * real CLI against a fake update server on an ephemeral loopback port, with a throwaway
 * licence keypair. Needs curl + proc_open + sodium.
 *
 * Usage: php tests/e2e/test-cli-modules-http.php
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

if (!function_exists('curl_init') || !function_exists('proc_open') || !function_exists('sodium_crypto_sign_keypair')) {
    echo "SKIP: needs curl + proc_open + sodium\n";
    exit(0);
}

$coreDir = (string) realpath(__DIR__ . '/../..');
$tmp = sys_get_temp_dir() . '/ff-climod-' . bin2hex(random_bytes(4));
mkdir($tmp, 0700);

$b64 = static fn (string $s): string => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
$kp = sodium_crypto_sign_keypair();
$PUB = base64_encode(sodium_crypto_sign_publickey($kp));
$mint = static function (array $modules, array $over = []) use ($b64, $kp): string {
    $p = array_merge(['customer' => 'acme', 'edition' => 'studio', 'modules' => $modules, 'issued' => 1000, 'expires' => 4102444800,
        'jti' => bin2hex(random_bytes(12)), 'enforcement' => 'perpetual'], $over);
    $h = $b64((string) json_encode(['alg' => 'Ed25519', 'kid' => 'k1']));
    $pl = $b64((string) json_encode($p));
    return $h . '.' . $pl . '.' . $b64(sodium_crypto_sign_detached($h . '.' . $pl, sodium_crypto_sign_secretkey($kp)));
};

// Fake update server: share → 403 with a (multi-line, control-char) reason, intake → 404 (no
// release), ocr → 503 with an empty body, everything else 404.
file_put_contents("$tmp/update-router.php", <<<'PHP'
<?php
$m = basename(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
$auth = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? '');
// Probe keys the CLI cannot verify locally: the server answers for them.
if ($auth === 'Bearer aaa.bbb.ccc') { http_response_code(402); echo 'license does not entitle this module'; return; }   // invalid key: refuses everything
if ($auth === 'Bearer ggg.hhh.iii') { if ($m === 'ai') { http_response_code(402); echo 'license does not entitle this module'; return; } http_response_code(404); echo 'unknown module'; return; }
if ($m === 'virus') { http_response_code(404); echo 'Not Found'; return; }   // a 404 that is NOT the update server's own
if ($m === 'ai') { http_response_code(402); echo 'license does not entitle this module'; return; }
if ($m === 'share') { http_response_code(402); echo "license does not\nentitle this module\x07"; return; }
if ($m === 'ocr') { http_response_code(503); return; }
http_response_code(404); echo 'unknown module';
PHP);
file_put_contents("$tmp/seam.php", <<<'PHP'
<?php
define('FLUXFILES_TESTING', true);
require getenv('FFTEST_AUTOLOAD');
\FluxFiles\LicenseManager::overridePublicKeys(['k1' => getenv('FFTEST_PUB')]);
PHP);

$s = stream_socket_server('tcp://127.0.0.1:0');
$PORT = (int) substr((string) strrchr((string) stream_socket_get_name($s, false), ':'), 1);
fclose($s);
$srv = proc_open([PHP_BINARY, '-S', "127.0.0.1:$PORT", "$tmp/update-router.php"],
    [0 => ['pipe', 'r'], 1 => ['file', "$tmp/srv.out", 'w'], 2 => ['file', "$tmp/srv.err", 'w']], $pipes, $tmp, ['PATH' => (string) getenv('PATH')]);
register_shutdown_function(static function () use ($srv, $tmp): void {
    @proc_terminate($srv); @proc_close($srv);
    $rm = static function (string $d) use (&$rm): void {
        foreach (array_diff(scandir($d) ?: [], ['.', '..']) as $f) { is_dir("$d/$f") ? $rm("$d/$f") : @unlink("$d/$f"); }
        @rmdir($d);
    };
    $rm($tmp);
});
for ($i = 0; $i < 50; $i++) {
    $c = @fsockopen('127.0.0.1', $PORT, $en, $es, 0.2);
    if ($c) { fclose($c); break; }
    usleep(100000);
}

/** @return array{0:int,1:string,2:string} */
$cli = static function (array $args, array $env) use ($coreDir, $tmp, $PUB, $PORT): array {
    $full = $env + ['PATH' => (string) getenv('PATH'), 'HOME' => $tmp, 'FFTEST_AUTOLOAD' => $coreDir . '/vendor/autoload.php', 'FFTEST_PUB' => $PUB,
        'FLUXFILES_UPDATE_URL' => "http://127.0.0.1:$PORT", 'FLUXFILES_LICENSE_REFRESH' => 'false',
        'FLUXFILES_LICENSE_FILE' => $tmp . '/none.json', 'FLUXFILES_SECRET' => str_repeat('s', 40)];
    $p = proc_open(array_merge([PHP_BINARY, '-d', 'auto_prepend_file=' . $tmp . '/seam.php', $coreDir . '/bin/fluxfiles'], $args),
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $tmp, $full);
    $out = (string) stream_get_contents($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]);
    return [proc_close($p), $out, $err];
};

echo "\n{$cyan}══ fluxfiles update (server reason, --all) ══{$reset}\n\n";

test('update <module>: the server\'s reason is printed on one line, control chars stripped', function () use ($cli, $mint) {
    [$code, , $err] = $cli(['update', 'share'], ['FLUXFILES_LICENSE_KEY' => $mint(['share'])]);
    assertEqual(1, $code);
    assertTrue(str_contains($err, '(HTTP 402): license does not entitle this module'), $err);
    assertTrue(!str_contains($err, "\x07") && substr_count(trim($err), "\n") === 0, 'not one clean line: ' . json_encode($err));
});

test('update <module>: an empty body keeps the generic text', function () use ($cli, $mint) {
    [$code, , $err] = $cli(['update', 'ocr'], ['FLUXFILES_LICENSE_KEY' => $mint(['ocr'])]);
    assertEqual(1, $code);
    assertTrue(str_contains($err, 'update check failed (HTTP 503). License invalid/expired, or server unreachable.'), $err);
});

test('update <module>: a request that never reached a server keeps the generic text', function () use ($cli, $mint) {
    [$code, , $err] = $cli(['update', 'share'], ['FLUXFILES_LICENSE_KEY' => $mint(['share']), 'FLUXFILES_UPDATE_URL' => 'http://127.0.0.1:1']);
    assertEqual(1, $code);
    assertTrue(str_contains($err, 'HTTP 0). License invalid/expired, or server unreachable.'), $err);
});

test('update --all: carries on past a failure, skips a module with no release, exits non-zero', function () use ($cli, $mint) {
    [$code, $out, $err] = $cli(['update', '--all'], ['FLUXFILES_LICENSE_KEY' => $mint(['share', 'intake'])]);
    assertEqual(1, $code);
    assertTrue(str_contains($out, '== share ==') && str_contains($out, '== intake =='), $out);
    assertTrue(str_contains($out, 'intake: no release available - skipped.'), $out);
    assertTrue(str_contains($out, 'Done: 0 ok, 1 skipped, 1 failed (share).'), $out);
    assertTrue(str_contains($err, 'license does not entitle this module'), $err);
});

test('update --all --check: same walk, still non-zero on a failure', function () use ($cli, $mint) {
    [$code, $out] = $cli(['update', '--all', '--check'], ['FLUXFILES_LICENSE_KEY' => $mint(['share'])]);
    assertEqual(1, $code);
    assertTrue(str_contains($out, '1 failed (share)'), $out);
});

test('update --all: only skips (no release anywhere) exits 0', function () use ($cli, $mint) {
    [$code, $out] = $cli(['update', '--all'], ['FLUXFILES_LICENSE_KEY' => $mint(['intake'])]);
    assertEqual(0, $code, $out);
    assertTrue(str_contains($out, '0 failed'), $out);
});

test('update --all: an installed module the licence does not entitle is skipped with a warning, not a failure', function () use ($cli, $mint, $coreDir) {
    // Plant a module so ModuleRegistry sees it as installed; share is not in this licence.
    $dir = $coreDir . '/vendor/fluxfiles/share/src';
    if (is_dir($coreDir . '/vendor/fluxfiles/share') || class_exists('FluxFiles\\Share\\ShareModule')) { return; }   // never touch a real install
    mkdir($dir, 0777, true);
    file_put_contents($dir . '/ShareModule.php', "<?php\nnamespace FluxFiles\\Share;\nclass ShareModule {}\n");
    try {
        [$code, $out, $err] = $cli(['update', '--all'], ['FLUXFILES_LICENSE_KEY' => $mint(['intake'])]);
        assertEqual(0, $code, $out . $err);
        assertTrue(str_contains($err, 'share: installed but not in your studio licence; skipped'), $err);
        assertTrue(str_contains($out, '0 failed'), $out);
    } finally {
        @unlink($dir . '/ShareModule.php'); @rmdir($dir); @rmdir(dirname($dir)); 
    }
});

test('update --all: a 404 that is not the update server\'s own "unknown module" is a failure', function () use ($cli, $mint) {
    [$code, $out, $err] = $cli(['update', '--all'], ['FLUXFILES_LICENSE_KEY' => $mint(['virus'])]);
    assertEqual(1, $code);
    assertTrue(str_contains($err, 'virus: update check failed (HTTP 404): Not Found'), $err);
    assertTrue(str_contains($out, '1 failed (virus)'), $out);
});

test('update --all with a key that does not verify locally asks the server about every module', function () use ($cli) {
    // ggg: the server entitles all but "ai" (skipped) and has no release of anything: nothing failed
    [$code, $out, $err] = $cli(['update', '--all'], ['FLUXFILES_LICENSE_KEY' => 'ggg.hhh.iii']);
    assertEqual(0, $code, $out . $err);
    assertTrue(str_contains($err, 'does not verify locally'), $err);
    assertTrue(str_contains($out, '== legal-hold ==') && str_contains($out, 'ai: the update server does not entitle this module'), $out);
    // a real failure among them still fails the run
    [$code2, $out2] = $cli(['update', '--all'], ['FLUXFILES_LICENSE_KEY' => 'ddd.eee.fff']);
    assertEqual(1, $code2);
    assertTrue(str_contains($out2, 'share') && str_contains($out2, 'failed'), $out2);
});

test('update --all: a server that refuses EVERY module for an unverifiable key is a failure (invalid licence), not a skip', function () use ($cli) {
    [$code, $out, $err] = $cli(['update', '--all'], ['FLUXFILES_LICENSE_KEY' => 'aaa.bbb.ccc']);
    assertEqual(1, $code, $out . $err);
    assertTrue(str_contains($err, 'entitles none of the modules for this key'), $err);
});

test('update --all with no key at all exits 1 with a clear message', function () use ($cli) {
    [$code, , $err] = $cli(['update', '--all'], []);
    assertEqual(1, $code);
    assertTrue(str_contains($err, 'No licence key') && str_contains($err, 'fluxfiles activate'), $err);
});

test('a relative / root / UNC FLUXFILES_MODULES_PATH is reported on stderr and not used', function () use ($cli, $mint) {
    foreach (['modules', '/', '//host/share'] as $bad) {
        [, , $err] = $cli(['update', '--all'], ['FLUXFILES_LICENSE_KEY' => $mint([]), 'FLUXFILES_MODULES_PATH' => $bad]);
        assertTrue(str_contains($err, 'FLUXFILES_MODULES_PATH is ignored'), $bad . ': ' . $err);
    }
});

test('update --all with nothing entitled or installed says so and exits 0', function () use ($cli, $mint) {
    [$code, $out] = $cli(['update', '--all'], ['FLUXFILES_LICENSE_KEY' => $mint([])]);
    assertEqual(0, $code);
    assertTrue(str_contains($out, 'No modules to update'), $out);
});

test('update --all <module> and update with no module are usage errors; help lists both new commands', function () use ($cli, $mint) {
    $env = ['FLUXFILES_LICENSE_KEY' => $mint(['share'])];
    [$c1, , $e1] = $cli(['update', '--all', 'share'], $env);
    [$c2] = $cli(['update'], $env);
    [$c3, , $e3] = $cli(['bogus'], $env);
    assertEqual(1, $c1); assertEqual(1, $c2); assertEqual(1, $c3);
    assertTrue(str_contains($e1, 'fluxfiles update --all'));
    assertTrue(str_contains($e3, 'fluxfiles update --all') && str_contains($e3, 'fluxfiles license status'), $e3);
});

echo "\n{$cyan}══ fluxfiles license status ══{$reset}\n\n";

test('status: edition, modules, enforcement, expiry, updates, status, source; never the key', function () use ($cli, $mint) {
    $key = $mint(['share', 'intake']);
    [$code, $out, $err] = $cli(['license', 'status'], ['FLUXFILES_LICENSE_KEY' => $key]);
    assertEqual(0, $code, $err);
    foreach (['Edition          studio', 'Modules          share, intake', 'Enforcement      perpetual', 'Expires          2100-01-01',
        'Updates allowed  yes', 'Status           active', 'Source           env (FLUXFILES_LICENSE_KEY)', 'ext-sodium       loaded'] as $needle) {
        assertTrue(str_contains($out, $needle), "missing '{$needle}' in:\n{$out}");
    }
    assertTrue(!str_contains($out . $err, $key) && !str_contains($out . $err, explode('.', $key)[1]), 'key material leaked');
    assertEqual('', trim($err));
});

test('status --json is machine-readable', function () use ($cli, $mint) {
    [$code, $out] = $cli(['license', 'status', '--json'], ['FLUXFILES_LICENSE_KEY' => $mint(['share'], ['expires' => 2000])]);
    assertEqual(0, $code);
    $j = json_decode($out, true);
    assertEqual('studio', $j['edition']);
    assertEqual(['share'], $j['modules']);
    assertEqual('perpetual', $j['status'], 'a perpetual key past its term');
    assertEqual(false, $j['updates_allowed']);
    assertEqual(true, $j['sodium']);
    assertEqual('env', $j['source']);
});

test('status with no key / a key that does not verify warns on stderr', function () use ($cli) {
    [$c1, $o1, $e1] = $cli(['license', 'status'], []);
    assertEqual(0, $c1);
    assertTrue(str_contains($o1, 'Edition          free') && str_contains($e1, 'No licence key'), $o1 . $e1);
    [$c2, , $e2] = $cli(['license', 'status'], ['FLUXFILES_LICENSE_KEY' => 'aaa.bbb.ccc']);
    assertTrue(str_contains($e2, 'did not verify'), $e2);
    assertEqual(1, $c2, 'a key that does not verify exits 1');
});

test('license with a bad subcommand prints both usages', function () use ($cli) {
    [$code, , $err] = $cli(['license', 'nope'], []);
    assertEqual(1, $code);
    assertTrue(str_contains($err, 'license status') && str_contains($err, 'license refresh'), $err);
});

echo "\n" . ($failed === 0 ? $green : $red) . "{$passed} passed, {$failed} failed{$reset}\n";
exit($failed === 0 ? 0 : 1);
