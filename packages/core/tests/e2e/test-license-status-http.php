<?php

/**
 * GET /api/fm/license/status (operator licence panel, ACTIVATION-UX-DESIGN.md §3) through
 * the real router: only the `audit` permission with an unscoped token gets an answer; a
 * scoped token or one without `audit` gets 403. The answer names a missing step per module
 * and carries no key. Self-booting (ephemeral port); the server has no licence (free edition).
 */

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use FluxFiles\JwtCompat;

if (!extension_loaded('curl')) {
    echo "SKIP: curl required\n";
    exit(0);
}
$core = realpath(__DIR__ . '/../..');
$secret = str_repeat('licstatus-http-secret-', 3);
$probe = stream_socket_server('tcp://127.0.0.1:0');
$address = stream_socket_get_name($probe, false);
fclose($probe);
$base = 'http://' . $address;
$state = sys_get_temp_dir() . '/ff-licstatus-' . bin2hex(random_bytes(4));
mkdir($state, 0700, true);
$env = array_merge(getenv(), [
    'FLUXFILES_SECRET' => $secret,
    'FLUXFILES_RATE_LIMIT_READ' => '100000',
    'FLUXFILES_RATE_LIMIT_WRITE' => '100000',
    'FLUXFILES_STORAGE_PATH' => $state,
    'FLUXFILES_LICENSE_KEY' => '',
]);
$proc = proc_open([PHP_BINARY, '-d', 'variables_order=EGPCS', '-S', $address, 'router.php'],
    [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, $core, $env);
if (!is_resource($proc)) {
    throw new RuntimeException('Could not start test server');
}
function tok(array $perms, string $prefix): string
{
    global $secret;
    return JwtCompat::encode(['sub' => 'op', 'iat' => time(), 'exp' => time() + 300,
        'perms' => $perms, 'disks' => ['local'], 'prefix' => $prefix], $secret);
}
function get(string $token): array
{
    global $base;
    $ch = curl_init($base . '/api/fm/license/status');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token]]);
    $raw = (string) curl_exec($ch);
    return [curl_getinfo($ch, CURLINFO_RESPONSE_CODE), json_decode($raw, true) ?? ['raw' => $raw], $raw];
}
$passed = 0;
$failed = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $passed, $failed;
    $ok ? $passed++ : $failed++;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . ($ok ? '' : " — $detail") . "\n";
}
try {
    for ($i = 0; $i < 50; $i++) {
        $s = @stream_socket_client('tcp://' . $address, $errno, $errstr, .2);
        if ($s) {
            fclose($s);
            break;
        }
        usleep(100000);
    }
    [$st, $json, $raw] = get(tok(['read', 'audit'], ''));
    check('operator (audit + unscoped) gets the panel', $st === 200 && is_array($json['data']['modules'] ?? null), "$st $raw");
    $mods = $json['data']['modules'] ?? [];
    check('one row per paid module', count($mods) === 13, (string) count($mods));
    check('free server: every module needs a key', $mods !== [] && array_unique(array_column($mods, 'next')) === ['key'], $raw);
    check('the data dir is where modules go', ($json['data']['modules_location'] ?? null) === 'data_dir', $raw);
    check('no absolute path in the answer', !str_contains($raw, $state), $raw);

    [$st, $json] = get(tok(['read', 'audit'], 'tenant-a'));
    check('a scoped token is refused (403 forbidden)', $st === 403 && ($json['error_code'] ?? null) === 'forbidden', "$st " . json_encode($json));
    [$st, $json] = get(tok(['read', 'write', 'delete'], ''));
    check('an unscoped token without audit is refused (403)', $st === 403 && ($json['error_code'] ?? null) === 'forbidden', "$st " . json_encode($json));
} finally {
    proc_terminate($proc);
    proc_close($proc);
    exec('rm -rf ' . escapeshellarg($state));
}
echo "$passed passed, $failed failed\n";
exit($failed ? 1 : 0);
