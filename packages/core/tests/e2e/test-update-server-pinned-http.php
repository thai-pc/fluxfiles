<?php

/**
 * End-to-end test for docs/update-server.example.php: a lapsed ANNUAL ("perpetual")
 * key may re-download the newest build released on or before its update-window end, and
 * never a later one.
 *
 * Runs the real example script (one CLI process per request, see the prepend below) with a
 * throwaway licence key, a throwaway release key, a stub licence-status server under
 * `php -S` and a temp catalogue. Everything is on an ephemeral port and in a temp dir; nothing in the repo is touched.
 *
 * Usage: php tests/e2e/test-update-server-pinned-http.php   (requires curl + sodium)
 */

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use FluxFiles\UpdateClient;

$green = "\033[32m"; $red = "\033[31m"; $cyan = "\033[36m"; $reset = "\033[0m";
$passed = 0; $failed = 0;
function test(string $name, callable $fn): void {
    global $passed, $failed, $green, $red, $reset;
    try { $fn(); echo "  {$green}PASS{$reset} {$name}\n"; $passed++; }
    catch (\Throwable $e) { echo "  {$red}FAIL{$reset} {$name}: {$e->getMessage()}\n"; $failed++; }
}
function assertEqual($e, $a, string $m = ''): void { if ($e !== $a) throw new \RuntimeException(($m ? $m . ': ' : '') . 'expected ' . json_encode($e) . ' got ' . json_encode($a)); }
function assertTrue($c, string $m = ''): void { if (!$c) throw new \RuntimeException($m ?: 'expected true'); }

if (!function_exists('sodium_crypto_sign_keypair') || !function_exists('curl_init')) {
    fwrite(STDERR, "skip: needs sodium + curl\n");
    exit(0);
}

$repo = realpath(__DIR__ . '/../../../..');
$dir = sys_get_temp_dir() . '/fx-upd-pinned-' . bin2hex(random_bytes(4));
mkdir($dir);
if (!getenv('FXT_KEEP')) { register_shutdown_function(static function () use ($dir) { exec('rm -rf ' . escapeshellarg($dir)); }); }

$b64 = static fn (string $x): string => rtrim(strtr(base64_encode($x), '+/', '-_'), '=');
$freePort = static function (): int {
    $s = stream_socket_server('tcp://127.0.0.1:0');
    $n = (int) substr(strrchr((string) stream_socket_get_name($s, false), ':'), 1);
    fclose($s);
    return $n;
};

$licKp = sodium_crypto_sign_keypair();
$relKp = sodium_crypto_sign_keypair();
$licSec = sodium_crypto_sign_secretkey($licKp);
$mint = static function (array $p) use ($licSec, $b64): string {
    $h = $b64((string) json_encode(['alg' => 'Ed25519', 'kid' => 'test']));
    $q = $b64((string) json_encode($p));
    return "$h.$q." . $b64(sodium_crypto_sign_detached("$h.$q", $licSec));
};

// Catalogue: 1.4.0 is after the window, 1.3.0 inside, 1.2.0 has no date.
$now = time();
$exp = $now - 10 * 86400;                                   // window ended 10 days ago
$rel = static fn (string $v, ?int $at) => array_filter([
    'version' => $v, 'zip' => "share-$v.zip", 'sha256' => str_repeat('c', 64), 'requires_core' => '^1.0.3', 'released' => $at,
], static fn ($x) => $x !== null);
$catalogue = [
    'share' => $rel('1.4.0', $exp + 86400) + ['releases' => [$rel('1.3.0', $exp - 86400), $rel('1.2.0', null)]],
    'intake' => $rel('2.0.0', $exp + 86400),                // only a post-window build exists
    'versioning' => $rel('1.0.0', null),                    // undated only
];
file_put_contents("$dir/catalogue.json", json_encode($catalogue));
// LicenseManager::overridePublicKeys() only works in the CLI with FLUXFILES_TESTING (so web code can
// never swap the trust anchor), so the example runs as a CLI process per request: this prepend
// injects the throwaway key + the request, and prints the status code after the script exits.
file_put_contents("$dir/prepend.php", '<?php define("FLUXFILES_TESTING", true); require ' . var_export($repo . '/packages/core/vendor/autoload.php', true) . ';'
    . ' \FluxFiles\LicenseManager::overridePublicKeys(["test" => getenv("FXT_LIC_PUB")]);'
    . ' parse_str((string) getenv("FXT_QS"), $_GET); $_SERVER["HTTP_AUTHORIZATION"] = "Bearer " . getenv("FXT_LICENCE");'
    . ' register_shutdown_function(static function () { echo "\n@@" . (http_response_code() ?: 200); });');
file_put_contents("$dir/status.php", '<?php header("Content-Type: application/json"); echo json_encode(["active" => true]);');

$pSt = $freePort();
$procs = [];
$proc = proc_open([PHP_BINARY, '-S', "127.0.0.1:$pSt", "$dir/status.php"], [1 => ['file', "$dir/status.out", 'a'], 2 => ['file', "$dir/status.err", 'a']], $pp, $dir, ['PATH' => (string) getenv('PATH')]);
register_shutdown_function(static function () use ($proc) { proc_terminate($proc); });
for ($i = 0; $i < 60 && !@fsockopen('127.0.0.1', $pSt); $i++) { usleep(100000); }

$client = new UpdateClient(['r1' => base64_encode(sodium_crypto_sign_publickey($relKp))]);
/** @return array{0:int,1:?array<string,mixed>,2:string} */
$ask = static function (string $module, string $licence, string $qs = '') use ($repo, $dir, $pSt, $licKp, $relKp, $client): array {
    $env = [
        'PATH' => (string) getenv('PATH'),
        'FXT_LIC_PUB' => base64_encode(sodium_crypto_sign_publickey($licKp)),
        'FXT_QS' => "module=$module$qs", 'FXT_LICENCE' => $licence,
        'FLUXFILES_RELEASE_PRIVATE_KEY' => base64_encode(sodium_crypto_sign_secretkey($relKp)),
        'FLUXFILES_CATALOGUE' => "$dir/catalogue.json",
        'FLUXFILES_CDN_BASE' => 'https://cdn.example.test/modules',
        'FLUXFILES_LICENSE_STATUS_URL' => "http://127.0.0.1:$pSt",
        'FLUXFILES_UPDATE_STATUS_TOKEN' => 'status-token',
    ];
    $p = proc_open([PHP_BINARY, '-d', "auto_prepend_file=$dir/prepend.php", $repo . '/docs/update-server.example.php'],
        [1 => ['pipe', 'w'], 2 => ['file', "$dir/ask.err", 'a']], $pipes, $dir, $env);
    $out = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($p);
    assertTrue((bool) preg_match('/^(.*)\n@@(\d+)$/s', $out, $m), 'no status trailer: ' . $out);
    $code = (int) $m[2];
    return [$code, $code === 200 ? $client->verifyManifest($m[1], null, $module) : null, $m[1]];
};
$licence = static fn (array $extra = []): string => $mint($extra + ['edition' => 'pro', 'modules' => ['share', 'intake', 'versioning'], 'jti' => str_repeat('a1', 12), 'issued' => $now - 400 * 86400, 'expires' => $exp]);

echo "\n{$cyan}══ update server: lapsed annual key ══{$reset}\n\n";

test('lapsed annual key gets the newest in-term build, marked pinned (signed manifest, same shape)', function () use ($ask, $licence, $exp) {
    [$c, $m, $raw] = $ask('share', $licence(), '&core_version=1.5.0');
    assertEqual(200, $c, $raw);
    assertEqual('1.3.0', $m['version'] ?? null, 'not 1.4.0, released after the window');
    assertEqual(true, $m['pinned'] ?? null);
    assertEqual($exp, $m['window_ends'] ?? null);
    assertEqual('https://cdn.example.test/modules/share-1.3.0.zip', $m['url'] ?? null);
    assertTrue(isset($m['sha256'], $m['expires']), 'same manifest fields');
    assertEqual($exp - 86400, $m['released'] ?? null, 'signed release date, for the offline install check');
});

test('an open window still gets the newest build, not pinned', function () use ($ask, $licence, $now) {
    [$c, $m] = $ask('share', $licence(['expires' => $now + 86400]), '&core_version=1.5.0');
    assertEqual(200, $c);
    assertEqual('1.4.0', $m['version'] ?? null);
    assertTrue(!isset($m['pinned']), 'not pinned');
});

test('lapsed key with only post-window builds, or only undated builds, is refused with the renew message', function () use ($ask, $licence) {
    [$c, , $raw] = $ask('intake', $licence());
    assertEqual(402, $c);
    assertTrue(str_contains($raw, 'renew'), $raw);
    [$c2] = $ask('versioning', $licence());
    assertEqual(402, $c2, 'an undated release is never served to a lapsed key');
});

test('a lapsed SUBSCRIPTION key is still refused (it stops working at expiry + grace)', function () use ($ask, $licence) {
    [$c] = $ask('share', $licence(['enforcement' => 'subscription', 'grace' => 100 * 86400]));
    assertEqual(402, $c);
});

test('entitlement is still enforced for a lapsed key', function () use ($ask, $licence) {
    [$c] = $ask('share', $licence(['modules' => ['intake']]));
    assertEqual(402, $c, 'module not in the key');
    [$c2] = $ask('share', 'not-a-licence');
    assertEqual(402, $c2, 'unverifiable key');
});

echo "\n  Total: " . ($passed + $failed) . "  {$green}Passed: {$passed}{$reset}  {$red}Failed: {$failed}{$reset}\n";
exit($failed > 0 ? 1 : 0);
