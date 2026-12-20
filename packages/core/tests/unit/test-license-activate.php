<?php

/**
 * `fluxfiles activate` (docs/design/ACTIVATION-UX-DESIGN.md §2): a pasted key is verified
 * offline, stored as the ACTIVATED key ("anchor": "self") and used when FLUXFILES_LICENSE_KEY
 * is empty. Precedence, refusals, replacement, refresh from an activated key, and that the
 * key never appears in what activate() returns. Keys are minted with a throwaway keypair.
 *
 * Usage: php tests/unit/test-license-activate.php
 */

declare(strict_types=1);

define('FLUXFILES_TESTING', true);   // enables LicenseManager::overridePublicKeys()

require_once __DIR__ . '/../../vendor/autoload.php';

use FluxFiles\LicenseKeyFile;
use FluxFiles\LicenseManager;

$passed = 0;
$failed = 0;
function test(string $n, callable $f): void
{
    global $passed, $failed;
    try { $f(); echo "  \033[32mPASS\033[0m {$n}\n"; $passed++; }
    catch (\Throwable $e) { echo "  \033[31mFAIL\033[0m {$n}: {$e->getMessage()}\n"; $failed++; }
}
function ok($c, string $m = ''): void { if (!$c) throw new \RuntimeException($m ?: 'expected true'); }
function eq($e, $a, string $m = ''): void { if ($e !== $a) throw new \RuntimeException(($m ? $m . ': ' : '') . 'expected ' . json_encode($e) . ' got ' . json_encode($a)); }

$b64 = static fn (string $s): string => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
$kp = sodium_crypto_sign_keypair();
$SEC = sodium_crypto_sign_secretkey($kp);
LicenseManager::overridePublicKeys(['k1' => base64_encode(sodium_crypto_sign_publickey($kp))]);
$now = time();
$mint = static function (array $over = []) use ($b64, $SEC, $now): string {
    $p = array_merge(['customer' => 'acme', 'edition' => 'pro', 'modules' => ['share', 'intake'], 'issued' => $now - 100,
        'expires' => $now + 86400 * 30, 'grace' => 0, 'jti' => bin2hex(random_bytes(12)), 'enforcement' => 'subscription'], $over);
    $h = $b64((string) json_encode(['alg' => 'Ed25519', 'kid' => 'k1']));
    $pl = $b64((string) json_encode($p));
    return $h . '.' . $pl . '.' . $b64(sodium_crypto_sign_detached($h . '.' . $pl, $SEC));
};

$dir = sys_get_temp_dir() . '/ff-act-' . bin2hex(random_bytes(4));
mkdir($dir);
$file = $dir . '/license/license-refresh.json';
register_shutdown_function(static function () use ($dir): void { exec('rm -rf ' . escapeshellarg($dir)); });
$noEnv = ['FLUXFILES_LICENSE_FILE' => $file];
$reset = static function () use ($file): void { @unlink($file); };
// Past the 2 s memo guard, and a different mtime every call: the memo is keyed on (inode, mtime,
// size), and Linux reuses a freed inode at once, so two same-size keys written in a row with the
// same back-dated mtime would look like one file. (A real write always gets a fresh mtime.)
$touchOld = static function () use ($file): void {
    static $n = 0;
    @touch($file, time() - 10 - (++$n));
};

$KEY = $mint(['jti' => 'aaaaaaaaaaaaaaaaaaaaaaaa']);

echo "\n\033[36mfluxfiles activate: the activated key\033[0m\n\n";

test('activate stores the key; with no env key the server uses it (source: activated)', function () use ($noEnv, $KEY, $file, $reset, $touchOld) {
    $reset();
    $r = LicenseKeyFile::activate($noEnv, $KEY);
    eq('activated', $r['outcome']);
    eq('pro', $r['edition']);
    eq(['share', 'intake'], $r['modules']);
    $j = json_decode((string) file_get_contents($file), true);
    eq(LicenseKeyFile::SELF_ANCHOR, $j['anchor']);
    $touchOld();
    eq('activated', LicenseKeyFile::resolve($noEnv)['source']);
    eq('pro', LicenseManager::fromEnv($noEnv)->edition(), 'fromEnv() with no env key reads the activated key');
    eq(true, LicenseManager::fromEnv($noEnv)->licensed('share'));
});

test('the key is never in what activate() returns', function () use ($noEnv, $KEY, $reset) {
    $reset();
    $r = LicenseKeyFile::activate($noEnv, $KEY);
    ok(!str_contains((string) json_encode($r), $KEY), 'key leaked in the result');
    ok(!str_contains((string) json_encode($r), substr($KEY, -20)), 'signature leaked');
});

test('a pasted key with line breaks and spaces is cleaned', function () use ($noEnv, $KEY, $reset) {
    $reset();
    eq('activated', LicenseKeyFile::activate($noEnv, "  " . substr($KEY, 0, 40) . "\n" . substr($KEY, 40) . "\r\n")['outcome']);
});

test('an env key always wins; activate warns when it differs', function () use ($noEnv, $file, $KEY, $mint, $reset, $touchOld) {
    $reset();
    $ENV = $mint(['edition' => 'studio', 'jti' => 'bbbbbbbbbbbbbbbbbbbbbbbb']);
    $env = $noEnv + ['FLUXFILES_LICENSE_KEY' => $ENV];
    $r = LicenseKeyFile::activate($env, $KEY);
    eq('activated', $r['outcome']);
    ok(count($r['warnings']) === 1 && str_contains($r['warnings'][0], 'FLUXFILES_LICENSE_KEY'), 'no env-wins warning');
    $touchOld();
    eq('studio', LicenseManager::fromEnv($env)->edition(), 'env key used');
    eq('env', LicenseKeyFile::resolve($env)['source']);
    eq([], LicenseKeyFile::activate($noEnv + ['FLUXFILES_LICENSE_KEY' => $KEY], $KEY)['warnings'], 'same key: no warning');
});

test('refusals write nothing: unverifiable, free edition, no modules, expired subscription', function () use ($noEnv, $file, $mint, $reset, $now) {
    $cases = [
        'garbage'      => ['not.a.key', 'invalid'],
        'tampered'     => [(function () use ($mint): string { [$h, $p, $g] = explode('.', $mint()); 
        // Change a payload character (never the last signature char: its low bits are padding and a flip can decode to the same bytes).
        $p[10] = $p[10] === 'A' ? 'B' : 'A'; return "$h.$p.$g"; })(), 'invalid'],
        'free'         => [$mint(['edition' => 'free', 'modules' => []]), 'invalid'],
        'no modules'   => [$mint(['modules' => []]), 'invalid'],
        'expired sub'  => [$mint(['issued' => $now - 900000, 'expires' => $now - 86400 * 40, 'grace' => 86400]), 'invalid'],
        'empty'        => ['   ', 'config'],
    ];
    foreach ($cases as $name => [$key, $outcome]) {
        $reset();
        $r = LicenseKeyFile::activate($noEnv, $key);
        eq($outcome, $r['outcome'], $name);
        ok(!is_file($file), "$name wrote the file");
    }
});

test('a perpetual key past its term is accepted with a warning (its modules keep running)', function () use ($noEnv, $mint, $reset, $now) {
    $reset();
    $r = LicenseKeyFile::activate($noEnv, $mint(['enforcement' => 'perpetual', 'issued' => $now - 900000, 'expires' => $now - 86400 * 40, 'grace' => 86400]));
    eq('activated', $r['outcome']);
    eq('perpetual', $r['status']);
    ok(str_contains(implode(' ', $r['warnings']), 'update window'), 'no update-window warning');
});

test('activate replaces a stored key, even a newer one from another licence (changing plan works)', function () use ($noEnv, $file, $mint, $reset, $touchOld, $now) {
    $reset();
    $NEWER = $mint(['edition' => 'studio', 'issued' => $now - 10, 'jti' => 'cccccccccccccccccccccccc']);
    $OLDER = $mint(['edition' => 'pro', 'issued' => $now - 5000, 'jti' => 'dddddddddddddddddddddddd']);
    LicenseKeyFile::activate($noEnv, $NEWER);
    eq('activated', LicenseKeyFile::activate($noEnv, $OLDER)['outcome']);
    $touchOld();
    eq('pro', LicenseManager::fromEnv($noEnv)->edition(), 'the explicitly activated key must win');
});

test('no env key and a refresh overlay of a removed env key: free edition (an overlay is not a licence)', function () use ($noEnv, $file, $mint, $reset, $touchOld) {
    $reset();
    @mkdir(dirname($file), 0777, true);
    $GONE = $mint(['jti' => 'eeeeeeeeeeeeeeeeeeeeeeee']);
    file_put_contents($file, json_encode(['v' => 1, 'anchor' => LicenseKeyFile::anchor($GONE), 'key' => $mint(), 'fetched_at' => 1]));
    $touchOld();
    eq('none', LicenseKeyFile::resolve($noEnv)['source']);
    eq('free', LicenseManager::fromEnv($noEnv)->edition());
});

test('a corrupt activated file: unreadable, free edition, no crash', function () use ($noEnv, $file, $reset, $touchOld) {
    $reset();
    @mkdir(dirname($file), 0777, true);
    file_put_contents($file, '{"v":1,"anchor":"self","key":"not.a.key"}');
    $touchOld();
    eq('unreadable', LicenseKeyFile::resolve($noEnv)['source']);
    eq('free', LicenseManager::fromEnv($noEnv)->edition());
    file_put_contents($file, '{nonsense');
    $touchOld();
    eq('unreadable', LicenseKeyFile::resolve($noEnv)['source']);
});

test('refresh works from an activated key and stores the newer key as activated', function () use ($noEnv, $file, $mint, $reset, $touchOld, $now, $KEY) {
    $reset();
    $CUR = $mint(['issued' => $now - 1000, 'expires' => $now + 86400 * 5, 'jti' => 'ffffffffffffffffffffffff']);
    $NEW = $mint(['issued' => $now - 5, 'expires' => $now + 86400 * 35, 'jti' => 'gggggggggggggggggggggggg']);
    LicenseKeyFile::activate($noEnv, $CUR);
    $touchOld();
    $sent = [];
    $http = function (string $m, string $url, array $h, ?string $b, int $t) use ($NEW, &$sent): array {
        $sent[] = (string) ($h['Authorization'] ?? '');
        return ['status' => 200, 'headers' => [], 'body' => (string) json_encode(['status' => 'refreshed', 'license_key' => $NEW])];
    };
    $r = LicenseKeyFile::refresh($noEnv + ['FLUXFILES_LICENSE_SERVER_URL' => 'https://l.example'], $http);
    eq('refreshed', $r['outcome'], $r['message'] ?? '');
    eq('Bearer ' . $CUR, $sent[0] ?? '', 'the activated key is what was sent to refresh');
    $j = json_decode((string) file_get_contents($file), true);
    eq(LicenseKeyFile::SELF_ANCHOR, $j['anchor'], 'stored as activated');
    $touchOld();
    eq($now + 86400 * 35, LicenseManager::fromEnv($noEnv)->expiresAt());
});

test('refresh with neither an env key nor an activated key is a config error', function () use ($noEnv, $reset) {
    $reset();
    $r = LicenseKeyFile::refresh($noEnv + ['FLUXFILES_LICENSE_SERVER_URL' => 'https://l.example'], static fn () => []);
    eq('config', $r['outcome']);
    ok(str_contains($r['message'], 'fluxfiles activate'));
});

test('the default key path follows the data dir (FLUXFILES_STORAGE_PATH)', function () use ($dir) {
    eq($dir . '/state/license/license-refresh.json', LicenseKeyFile::path(['FLUXFILES_STORAGE_PATH' => $dir . '/state']));
});

// ── The UI route's rules (LicenseHandlers::activateKey) ─────────────────────
echo "\n\033[36mPOST /license/activate: the operator gate\033[0m\n\n";

$adminClaims = static fn (array $perms = ['read', 'audit'], string $prefix = ''): \FluxFiles\Claims =>
    new \FluxFiles\Claims('admin', $perms, ['local'], $prefix, 10, null, 0);

test('activateKey: an operator token activates; the answer never contains the key', function () use ($noEnv, $KEY, $reset, $adminClaims) {
    $reset();
    $r = \FluxFiles\Http\Handlers\LicenseHandlers::activateKey($adminClaims(), $noEnv, $KEY);
    eq('pro', $r['edition']);
    eq('pro', LicenseManager::fromEnv($noEnv)->edition(), 'the next request reads the stored key');
    ok(!str_contains((string) json_encode($r), substr($KEY, -20)), 'the key must not come back');
});

test('activateKey: no audit permission or a scoped token is 403 and writes nothing', function () use ($noEnv, $KEY, $file, $reset, $adminClaims) {
    foreach ([['read', 'write'], ['read', 'audit']] as $i => $perms) {
        $reset();
        try {
            \FluxFiles\Http\Handlers\LicenseHandlers::activateKey($adminClaims($perms, $i === 1 ? 'tenant-a' : ''), $noEnv, $KEY);
            throw new \RuntimeException('expected 403');
        } catch (\FluxFiles\ApiException $e) {
            eq(403, $e->getHttpCode());
        }
        ok(!is_file($file), 'a refused call must not store a key');
    }
});

test('activateKey: FLUXFILES_LICENSE_UI_ACTIVATE=false turns it off (403 license_ui_disabled)', function () use ($noEnv, $KEY, $file, $reset, $adminClaims) {
    foreach (['false', '0', 'off', 'No'] as $off) {
        $reset();
        try {
            \FluxFiles\Http\Handlers\LicenseHandlers::activateKey($adminClaims(), $noEnv + ['FLUXFILES_LICENSE_UI_ACTIVATE' => $off], $KEY);
            throw new \RuntimeException('expected 403');
        } catch (\FluxFiles\ApiException $e) {
            eq([403, 'license_ui_disabled'], [$e->getHttpCode(), $e->getErrorCode()]);
        }
        ok(!is_file($file));
    }
});

test('activateKey: a bad key is 422 license_invalid and the message names the reason, never the key', function () use ($noEnv, $reset, $adminClaims) {
    $reset();
    try {
        \FluxFiles\Http\Handlers\LicenseHandlers::activateKey($adminClaims(), $noEnv, 'not.a.key');
        throw new \RuntimeException('expected 422');
    } catch (\FluxFiles\ApiException $e) {
        eq([422, 'license_invalid'], [$e->getHttpCode(), $e->getErrorCode()]);
        ok(!str_contains($e->getMessage(), 'not.a.key'));
    }
});

test('activateAllowed: on by default, off for false/0/no/off in any case', function () {
    $f = [\FluxFiles\Http\Handlers\LicenseHandlers::class, 'activateAllowed'];
    eq(true, $f([]));
    eq(true, $f(['FLUXFILES_LICENSE_UI_ACTIVATE' => 'true']));
    foreach (['false', 'FALSE', '0', ' no ', 'Off'] as $v) { eq(false, $f(['FLUXFILES_LICENSE_UI_ACTIVATE' => $v]), $v); }
});

test('the audit entry for license_activate has no path and no key', function () use ($KEY, $adminClaims) {
    $e = \FluxFiles\AuditPolicy::successEntry('/api/fm/license/activate', ['license_key' => $KEY, 'key' => $KEY], [], $adminClaims(), ['edition' => 'pro']);
    eq('license_activate', $e['action']);
    eq('', $e['key']);
    eq('edition=pro', $e['detail']);
    ok(!str_contains((string) json_encode($e), substr($KEY, -20)));
});

echo "\n  {$passed} passed, {$failed} failed\n\n";
exit($failed > 0 ? 1 : 0);
