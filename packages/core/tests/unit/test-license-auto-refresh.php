<?php

/**
 * LicenseAutoRefresh: the opt-in in-process refresh of a monthly key (stub transport).
 * Covers the gate (opt-in, kill switch, monthly + near expiry only), the post-response
 * registration, the once-per-6-hours marker, the lock, error swallowing/logging, that the
 * CLI's verify-then-store rules apply, and that the WordPress build leaves the class out.
 *
 * Usage: php tests/unit/test-license-auto-refresh.php
 */

declare(strict_types=1);

define('FLUXFILES_TESTING', true);   // enables LicenseManager::overridePublicKeys()

require_once __DIR__ . '/../../vendor/autoload.php';

use FluxFiles\LicenseAutoRefresh;
use FluxFiles\LicenseKeyFile;
use FluxFiles\LicenseManager;
use FluxFiles\TempDir;

$green = "\033[32m"; $red = "\033[31m"; $cyan = "\033[36m"; $reset = "\033[0m";
$passed = 0; $failed = 0;
function test(string $n, callable $f): void {
    global $passed, $failed, $green, $red, $reset;
    try { $f(); echo "  {$green}PASS{$reset} {$n}\n"; $passed++; }
    catch (\Throwable $e) { echo "  {$red}FAIL{$reset} {$n}: {$e->getMessage()}\n"; $failed++; }
}
function assertTrue($c, string $m = ''): void { if (!$c) throw new \RuntimeException($m ?: 'expected true'); }
function assertEqual($e, $a, string $m = ''): void { if ($e !== $a) throw new \RuntimeException(($m ? $m . ': ' : '') . 'expected ' . json_encode($e) . ' got ' . json_encode($a)); }

$root = sys_get_temp_dir() . '/fx-autorefresh-' . bin2hex(random_bytes(4));
mkdir($root);
register_shutdown_function(static function () use ($root) { exec('rm -rf ' . escapeshellarg($root)); });
$logFile = "$root/php-error.log";
ini_set('log_errors', '1');
ini_set('error_log', $logFile);

$b64 = static fn (string $s): string => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
$kp = sodium_crypto_sign_keypair();
$SEC = sodium_crypto_sign_secretkey($kp);
LicenseManager::overridePublicKeys(['k1' => base64_encode(sodium_crypto_sign_publickey($kp))]);
$mint = static function (array $over = []) use ($b64, $SEC): string {
    $p = array_merge(['customer' => 'acme', 'edition' => 'pro', 'modules' => ['share'], 'issued' => time() - 86400 * 20, 'expires' => time() + 2 * 86400,
        'grace' => 7 * 86400, 'jti' => bin2hex(random_bytes(12)), 'enforcement' => 'subscription'], $over);
    $h = $b64((string) json_encode(['alg' => 'Ed25519', 'kid' => 'k1']));
    $pl = $b64((string) json_encode($p));
    return $h . '.' . $pl . '.' . $b64(sodium_crypto_sign_detached($h . '.' . $pl, $SEC));
};

/** A fresh isolated installation: own temp + lock dirs (so the 6 h marker starts clean) and key file. */
$n = 0;
$fresh = static function () use ($root, &$n): array {
    $n++;
    $d = "$root/i$n";
    mkdir("$d/tmp", 0700, true);
    mkdir("$d/locks", 0700, true);
    TempDir::useHost(static fn () => "$d/tmp");
    TempDir::useLockHost(static fn () => "$d/locks");
    return ['dir' => $d, 'file' => "$d/license.json"];
};
$envFor = static fn (array $i, string $key, array $extra = []): array => $extra + [
    'FLUXFILES_LICENSE_KEY' => $key, 'FLUXFILES_LICENSE_FILE' => $i['file'], 'FLUXFILES_LICENSE_AUTO_REFRESH' => '1',
];
$ok = static fn (array $json): array => ['status' => 200, 'headers' => [], 'body' => json_encode($json)];
$stub = static function ($answer, ?array &$calls = null) {
    $calls = [];
    return function (string $m, string $url, array $h, ?string $b, int $t) use ($answer, &$calls): array {
        $calls[] = compact('m', 'url', 'h', 'b', 't');
        return is_callable($answer) ? $answer() : $answer;
    };
};

echo "\n{$cyan}══ LicenseAutoRefresh: gate ══{$reset}\n\n";

test('off by default; on for 1/true/yes/on; the general kill switch wins', function () {
    assertTrue(!LicenseAutoRefresh::enabled([]));
    assertTrue(!LicenseAutoRefresh::enabled(['FLUXFILES_LICENSE_AUTO_REFRESH' => '0']));
    foreach (['1', 'true', 'YES', ' on '] as $v) {
        assertTrue(LicenseAutoRefresh::enabled(['FLUXFILES_LICENSE_AUTO_REFRESH' => $v]), $v);
    }
    assertTrue(!LicenseAutoRefresh::enabled(['FLUXFILES_LICENSE_AUTO_REFRESH' => '1', 'FLUXFILES_LICENSE_REFRESH' => 'false']));
});

test('needed: monthly key inside 7 days of expiry, or already expired, only', function () use ($fresh, $envFor, $mint) {
    $i = $fresh();
    $near = $mint(['expires' => time() + 6 * 86400]);
    assertTrue(LicenseAutoRefresh::needed($envFor($i, $near)), 'near');
    assertTrue(LicenseAutoRefresh::needed($envFor($i, $mint(['expires' => time() - 3 * 86400]))), 'past expiry, inside grace');
    assertTrue(!LicenseAutoRefresh::needed($envFor($i, $mint(['expires' => time() + 20 * 86400]))), 'far from expiry');
    assertTrue(!LicenseAutoRefresh::needed($envFor($i, $mint(['enforcement' => 'perpetual']))), 'annual keys keep running: nothing to refresh');
    assertTrue(!LicenseAutoRefresh::needed($envFor($i, $mint(['expires' => null]))), 'no expiry');
    assertTrue(!LicenseAutoRefresh::needed($envFor($i, 'not-a-key')), 'garbage key');
    assertTrue(!LicenseAutoRefresh::needed($envFor($i, '')), 'no key');
});

test('schedule registers a shutdown callback only when opted in AND needed; never throws', function () use ($fresh, $envFor, $mint) {
    $i = $fresh();
    $near = $mint();
    $reg = [];
    $register = static function (callable $cb) use (&$reg): void { $reg[] = $cb; };
    assertEqual(false, LicenseAutoRefresh::schedule(['FLUXFILES_LICENSE_KEY' => $near], null, null, $register), 'opt-in missing');
    assertEqual(false, LicenseAutoRefresh::schedule($envFor($i, $mint(['expires' => time() + 30 * 86400])), null, null, $register), 'not near expiry');
    assertEqual([], $reg);
    foreach (['cli', 'cli-server', 'phpdbg'] as $sapi) {
        assertEqual(false, LicenseAutoRefresh::schedule($envFor($i, $near), null, null, $register, false, $sapi), "never on {$sapi}");
    }
    assertEqual([], $reg);
    // mod_php / CGI cannot flush first: the attempt is still scheduled, with the short inline timeout.
    assertEqual(true, LicenseAutoRefresh::schedule($envFor($i, $near), null, null, $register, false, 'apache2handler'), 'mod_php schedules a bounded attempt');
    assertEqual(1, count($reg));
    $reg = [];
    assertEqual(true, LicenseAutoRefresh::schedule($envFor($i, $near), null, null, $register, true));
    assertEqual(1, count($reg), 'exactly one callback, nothing ran yet');
    assertTrue(!is_file($i['file']), 'registering does no work on the request path');
    // the real work is queued only when the outer callback runs, i.e. after everything registered before it
    $reg[0]();
    assertEqual(2, count($reg), 'the attempt is registered from inside the shutdown phase');
});

test('needed: gives up once the key is 21 days past expiry', function () use ($fresh, $envFor, $mint) {
    $i = $fresh();
    $k = $mint(['expires' => 1000000]);
    assertTrue(LicenseAutoRefresh::needed($envFor($i, $k), 1000000 + 20 * 86400), 'still inside grace + 14 days');
    assertTrue(!LicenseAutoRefresh::needed($envFor($i, $k), 1000000 + 22 * 86400), 'given up');
});

test('after an invalid / unavailable / rejected answer the next attempt waits 24 hours', function () use ($fresh, $envFor, $mint, $stub) {
    $i = $fresh();
    $env = $envFor($i, $mint());
    $http = $stub(['status' => 401, 'headers' => [], 'body' => ''], $calls);
    assertEqual('invalid', LicenseAutoRefresh::attempt($env, $http));
    // the 6 h window is gone in this simulated future (marker removed), but the 24 h back-off holds
    foreach (glob($i['dir'] . '/tmp/fluxfiles-warn-*') ?: [] as $f) { touch($f, time() - 2 * 86400); }
    assertEqual('skipped', LicenseAutoRefresh::attempt($env, $http), 'backed off');
    assertEqual(1, count($calls));
    // a day later it asks again
    foreach (glob($i['dir'] . '/locks/*/auto-*.next') ?: [] as $f) { file_put_contents($f, (string) (time() - 5)); }
    assertEqual('invalid', LicenseAutoRefresh::attempt($env, $http), 'asks again after the back-off');
    assertEqual(2, count($calls));
});

echo "\n{$cyan}══ LicenseAutoRefresh: attempt ══{$reset}\n\n";

test('refreshed: the new key lands in the key file and becomes the effective key (same rules as the CLI)', function () use ($fresh, $envFor, $mint, $stub, $ok) {
    $i = $fresh();
    $cur = $mint();
    $new = $mint(['issued' => time() - 60, 'expires' => time() + 33 * 86400]);
    $http = $stub($ok(['status' => 'refreshed', 'license_key' => $new]), $calls);
    $env = $envFor($i, $cur);
    assertEqual('refreshed', LicenseAutoRefresh::attempt($env, $http));
    assertEqual(1, count($calls));
    assertEqual('POST', $calls[0]['m']);
    assertTrue(str_ends_with($calls[0]['url'], '/refresh'));
    assertTrue(!str_contains($calls[0]['url'] . (string) $calls[0]['b'], $cur), 'key is only in the Authorization header');
    assertEqual($new, LicenseKeyFile::effectiveKey($env));
    assertTrue(!LicenseAutoRefresh::needed($env), 'no longer near expiry');
});

test('at most one attempt per 6 hours per installation, even after a failure', function () use ($fresh, $envFor, $mint, $stub) {
    $i = $fresh();
    $env = $envFor($i, $mint());
    $http = $stub(['status' => 500, 'headers' => [], 'body' => ''], $calls);
    assertEqual('error', LicenseAutoRefresh::attempt($env, $http));
    assertEqual('skipped', LicenseAutoRefresh::attempt($env, $http), 'second request inside the window');
    assertEqual('skipped', LicenseAutoRefresh::attempt($env, $http));
    assertEqual(1, count($calls), 'one call to the licence server');
    // another installation (another key file) has its own window
    $j = $fresh();
    assertEqual('error', LicenseAutoRefresh::attempt($envFor($j, $mint()), $http));
    assertEqual(2, count($calls));
});

test('a failure is logged once, with the outcome and never the key', function () use ($fresh, $envFor, $mint, $stub, $logFile) {
    $i = $fresh();
    $cur = $mint();
    file_put_contents($logFile, '');
    LicenseAutoRefresh::attempt($envFor($i, $cur), $stub(['status' => 401, 'headers' => [], 'body' => '']));
    LicenseAutoRefresh::attempt($envFor($i, $cur), $stub(['status' => 401, 'headers' => [], 'body' => '']));
    $log = (string) file_get_contents($logFile);
    assertEqual(1, substr_count($log, 'automatic licence refresh'), $log);
    assertTrue(str_contains($log, 'invalid'), $log);
    assertTrue(!str_contains($log, $cur) && !str_contains($log, explode('.', $cur)[1]), 'no key material in the log');
});

test('a server answer that would downgrade the key is rejected and stores nothing', function () use ($fresh, $envFor, $mint, $stub, $ok) {
    $i = $fresh();
    $env = $envFor($i, $mint());
    $older = $mint(['issued' => time() - 86400 * 40, 'expires' => time() + 40 * 86400]);
    assertEqual('rejected', LicenseAutoRefresh::attempt($env, $stub($ok(['status' => 'refreshed', 'license_key' => $older]))));
    assertTrue(!is_file($i['file']));
    $i2 = $fresh();
    $env2 = $envFor($i2, $mint());
    assertEqual('rejected', LicenseAutoRefresh::attempt($env2, $stub($ok(['status' => 'refreshed', 'license_key' => 'x.y.z']))), 'garbage');
});

test('errors never escape: a throwing transport is an outcome, not an exception', function () use ($fresh, $envFor, $mint) {
    $i = $fresh();
    $res = LicenseAutoRefresh::attempt($envFor($i, $mint()), static function (): array { throw new \RuntimeException('boom'); });
    assertEqual('error', $res);
});

test('never two at once: a held lock makes the attempt a no-op', function () use ($fresh, $envFor, $mint, $stub) {
    $i = $fresh();
    $held = fopen(TempDir::lockDir('license-refresh') . '/auto.lock', 'c');
    assertTrue($held !== false && flock($held, LOCK_EX | LOCK_NB));
    $http = $stub(['status' => 500, 'headers' => [], 'body' => ''], $calls);
    assertEqual('skipped', LicenseAutoRefresh::attempt($envFor($i, $mint()), $http));
    assertEqual(0, count($calls));
    flock($held, LOCK_UN);
    fclose($held);
    assertEqual('error', LicenseAutoRefresh::attempt($envFor($i, $mint()), $http), 'lock released: it may run');
});

test('no usable lock directory: skipped, nothing fetched', function () use ($fresh, $envFor, $mint, $stub) {
    $i = $fresh();
    TempDir::useLockHost(static fn () => null);
    $http = $stub(['status' => 500, 'headers' => [], 'body' => ''], $calls);
    assertEqual('skipped', LicenseAutoRefresh::attempt($envFor($i, $mint()), $http));
    assertEqual(0, count($calls));
});

echo "\n{$cyan}══ wiring ══{$reset}\n\n";

test('api/index.php schedules it once at boot; the WordPress build leaves the class out', function () {
    $idx = (string) file_get_contents(__DIR__ . '/../../api/index.php');
    assertEqual(1, substr_count($idx, 'LicenseAutoRefresh::schedule('));
    $build = (string) file_get_contents(__DIR__ . '/../../../../scripts/build-wordpress.sh');
    assertTrue((bool) preg_match('/for f in [^\n]*\bLicenseAutoRefresh\b[^\n]*; do/', $build), 'removed from the WordPress zip');
    $cls = (string) file_get_contents(__DIR__ . '/../../api/LicenseAutoRefresh.php');
    assertTrue(!preg_match('/\btouch\s*\(/', $cls), 'markers go through WarnThrottle, never touch() here');
});

echo "\n  Total: " . ($passed + $failed) . "  {$green}Passed: {$passed}{$reset}  {$red}Failed: {$failed}{$reset}\n";
exit($failed > 0 ? 1 : 0);
