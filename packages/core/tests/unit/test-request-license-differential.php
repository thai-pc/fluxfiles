<?php

/**
 * Differential: the old per-gate path (a fresh ModuleRegistry::license() for every call) and the
 * RequestLicense path (one resolution shared by every call) must give the SAME answer in every
 * licence state: LicenseStatus JSON, every module gate result (class or HTTP code + error code),
 * unavailableFor(), info() and the compliance scorecard. Zero behaviour change is the contract.
 *
 * Usage: php tests/unit/test-request-license-differential.php
 */

declare(strict_types=1);

define('FLUXFILES_TESTING', true);

require_once __DIR__ . '/../../vendor/autoload.php';

use FluxFiles\ApiException;
use FluxFiles\Claims;
use FluxFiles\ComplianceScorecard;
use FluxFiles\LicenseKeyFile;
use FluxFiles\LicenseManager;
use FluxFiles\LicenseStatus;
use FluxFiles\ModuleInterface;
use FluxFiles\ModuleRegistry;
use FluxFiles\RequestLicense;

$green = "\033[32m"; $red = "\033[31m"; $cyan = "\033[36m"; $reset = "\033[0m";
$passed = 0; $failed = 0;
function test(string $n, callable $f): void {
    global $passed, $failed, $green, $red, $reset;
    try { $f(); echo "  {$green}PASS{$reset} {$n}\n"; $passed++; }
    catch (\Throwable $e) { echo "  {$red}FAIL{$reset} {$n}: {$e->getMessage()}\n"; $failed++; }
}
function assertTrue($c, string $m = ''): void { if (!$c) throw new \RuntimeException($m ?: 'expected true'); }
function assertEqual($e, $a, string $m = ''): void { if ($e !== $a) throw new \RuntimeException(($m ? $m . ': ' : '') . 'expected ' . substr(json_encode($e), 0, 300) . ' got ' . substr(json_encode($a), 0, 300)); }

final class DiffModule implements ModuleInterface {
    public static function id(): string { return 'diff'; }
    public static function claim(): string { return ''; }
}

$b64 = static fn (string $s): string => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
$kp = sodium_crypto_sign_keypair();
$other = sodium_crypto_sign_keypair();
LicenseManager::overridePublicKeys(['k1' => base64_encode(sodium_crypto_sign_publickey($kp))]);
$sign = static function (array $over, string $kid = 'k1', ?string $secret = null) use ($b64, $kp): string {
    $p = array_merge(['customer' => 'acme', 'edition' => 'pro', 'modules' => ['share', 'virus', 'ai'], 'issued' => time() - 100, 'expires' => time() + 86400 * 30 + 3600, 'grace' => 0,
        'jti' => bin2hex(random_bytes(12)), 'enforcement' => 'subscription'], $over);
    $h = $b64((string) json_encode(['alg' => 'Ed25519', 'kid' => $kid]));
    $pl = $b64((string) json_encode($p));
    return $h . '.' . $pl . '.' . $b64(sodium_crypto_sign_detached($h . '.' . $pl, $secret ?? sodium_crypto_sign_secretkey($kp)));
};
$all = ['share', 'intake', 'versioning', 'webhooks', 'ai', 'ocr', 'virus', 'backup', 'c2pa', 'audit-export', 'sso', 'dlp', 'legal-hold'];

$dir = sys_get_temp_dir() . '/ff-reqlic-diff-' . bin2hex(random_bytes(4));
mkdir($dir);
$file = $dir . '/license-refresh.json';
$write = static function (string $anchorKey, string $fileKey) use ($file): void {
    file_put_contents($file, json_encode(['v' => 1, 'anchor' => LicenseKeyFile::anchor($anchorKey), 'key' => $fileKey, 'fetched_at' => 1234567890]));
};
$self = static function (string $fileKey) use ($file): void {
    file_put_contents($file, json_encode(['v' => 1, 'anchor' => LicenseKeyFile::SELF_ANCHOR, 'key' => $fileKey, 'fetched_at' => 1]));
};

$A = $sign(['issued' => 1000, 'expires' => time() + 86400 * 10 + 3600]);
$states = [
    'no key'                          => fn () => [null, null],
    'empty key'                       => fn () => ['', null],
    'garbage key'                     => fn () => ['not-a-key', null],
    'valid, 3 modules'                => fn () => [$sign([]), null],
    'valid, all modules'              => fn () => [$sign(['modules' => $all]), null],
    'valid, no modules'               => fn () => [$sign(['modules' => []]), null],
    'expired, inside grace'           => fn () => [$sign(['expires' => time() - 100, 'grace' => 86400]), null],
    'expired subscription'            => fn () => [$sign(['expires' => time() - 86400 * 40 - 3600, 'grace' => 86400]), null],
    'perpetual past its term'         => fn () => [$sign(['expires' => time() - 86400 * 40 - 3600, 'enforcement' => 'perpetual']), null],
    'not yet valid (issued tomorrow)' => fn () => [$sign(['issued' => time() + 86400]), null],
    'wrong signature (other keypair)' => fn () => [$sign([], 'k1', sodium_crypto_sign_secretkey($other)), null],
    'tampered payload'                => function () use ($sign) {
        $k = explode('.', $sign([]));
        $p = json_decode(base64_decode(strtr($k[1], '-_', '+/')), true);
        $p['modules'] = ['share', 'dlp'];
        $k[1] = rtrim(strtr(base64_encode((string) json_encode($p)), '+/', '-_'), '=');
        return [implode('.', $k), null];
    },
    'unknown key id'                  => fn () => [$sign([], 'zz'), null],
    'overlay: newer, anchored'        => function () use ($A, $sign, $write) { $n = $sign(['issued' => 2000, 'expires' => time() + 86400 * 40 + 3600, 'modules' => ['share', 'virus', 'ai', 'dlp']]); $write($A, $n); return [$A, 'file']; },
    'overlay: older, anchored'        => function () use ($A, $sign, $write) { $o = $sign(['issued' => 500, 'expires' => time() + 86400 * 5 + 3600]); $write($A, $o); return [$A, 'file']; },
    'overlay: anchored to another key' => function () use ($A, $sign, $write) { $n = $sign(['issued' => 3000]); $write('some-other-env-key', $n); return [$A, 'file']; },
    'overlay: newer but earlier expiry' => function () use ($A, $sign, $write) { $n = $sign(['issued' => 3000, 'expires' => time() + 86400 + 3600]); $write($A, $n); return [$A, 'file']; },
    'overlay: corrupt file'           => function () use ($A, $file) { file_put_contents($file, '{not json'); return [$A, 'file']; },
    'overlay: file key does not verify' => function () use ($A, $write) { $write($A, 'a.b.c'); return [$A, 'file']; },
    'overlay: missing file'           => fn () => [$A, null],
    'no env key, activated file'      => function () use ($sign, $self) { $self($sign(['modules' => ['share', 'dlp']])); return [null, 'file']; },
    'no env key, corrupt file'        => function () use ($file) { file_put_contents($file, 'xx'); return [null, 'file']; },
    'no env key, overlay left behind' => function () use ($sign, $write) { $write('gone-env-key', $sign([])); return [null, 'file']; },
];

/** Run every consumer of the licence, pulling it through $lic() (fresh per call = old path). */
$observe = static function (callable $lic) use ($all): array {
    $claimsAll = Claims::fromJwtPayload((object) ['sub' => 'u', 'allow_share' => true, 'allow_intake' => true, 'allow_versioning' => true, 'allow_webhooks' => true,
        'allow_ai_vision' => true, 'allow_ocr' => true, 'allow_virus_scan' => true, 'allow_backup' => true, 'allow_c2pa' => true, 'allow_audit_export' => true,
        'allow_dlp_scan' => true, 'allow_legal_hold' => true], 'secret');
    $claimsNone = Claims::fromJwtPayload((object) ['sub' => 'u'], 'secret');
    $out = [];
    foreach ([['all', $claimsAll], ['none', $claimsNone], [null, null]] as [$tag, $cl]) {
        $out["status:$tag"] = json_encode(LicenseStatus::build($lic(), $cl, ['FLUXFILES_SSO_ENABLED' => 'true']));
        if ($cl !== null) {
            $out["unavailable:$tag"] = json_encode(ModuleRegistry::unavailableFor($lic(), $cl));
            $out["score:$tag"] = json_encode(array_diff_key(ComplianceScorecard::build($cl, $lic()), ['generated_at' => 1]));
        }
    }
    $out['info'] = json_encode($lic()->info());
    $out['status'] = $lic()->status();
    foreach ($all as $id) {
        $out["licensed:$id"] = $lic()->licensed($id);
        foreach (['require' => $claimsAll, 'server' => null] as $how => $cl) {
            try {
                $how === 'require' ? ModuleRegistry::require($id, $lic(), $cl) : ModuleRegistry::requireServer($id, $lic());
                $out["$how:$id"] = 'ok';
            } catch (ApiException $e) {
                $out["$how:$id"] = $e->getHttpCode() . ' ' . $e->getErrorCode() . ' ' . $e->getMessage() . ' ' . json_encode($e->getErrorParams());
            }
        }
    }
    return $out;
};

echo "\n{$cyan}══ RequestLicense differential (old per-gate path vs one shared licence) ══{$reset}\n\n";

foreach ($states as $name => $setup) {
    test($name, function () use ($setup, $observe, $file) {
        @unlink($file);
        ModuleRegistry::reset();
        // every id resolves to an installed fake, so the 402 / 403 / ok branches are all reachable
        foreach (ModuleRegistry::ids() as $id) { ModuleRegistry::register($id, DiffModule::class); }
        [$key, $fileMode] = $setup();
        unset($_ENV['FLUXFILES_LICENSE_KEY']);
        if ($key !== null) { $_ENV['FLUXFILES_LICENSE_KEY'] = $key; }
        $_ENV['FLUXFILES_LICENSE_FILE'] = $file;

        $old = $observe(static fn () => ModuleRegistry::license());          // a fresh resolution per call
        $rl = new RequestLicense();
        $new = $observe(static fn () => $rl->get());                         // one resolution for all of it
        assertEqual(array_keys($old), array_keys($new), 'same observations');
        foreach ($old as $k => $v) {
            assertEqual($v, $new[$k], "$k");
        }
        assertTrue(count($old) > 40, 'a real number of observations');
    });
}

test('the matrix is not vacuous: the states really differ (active, grace, expired, perpetual, free, overlay)', function () {
    // re-derive statuses straight from the states above, so a broken minting helper cannot pass everything as "free"
    global $states, $file;
    $seen = [];
    foreach ($states as $name => $setup) {
        @unlink($file);
        [$key] = $setup();
        unset($_ENV['FLUXFILES_LICENSE_KEY']);
        if ($key !== null) { $_ENV['FLUXFILES_LICENSE_KEY'] = $key; }
        $_ENV['FLUXFILES_LICENSE_FILE'] = $file;
        $seen[ModuleRegistry::license()->status()] = true;
    }
    foreach (['free', 'active', 'grace', 'expired', 'perpetual'] as $s) {
        assertTrue(isset($seen[$s]), "no state yields '$s'");
    }
});

ModuleRegistry::reset();
unset($_ENV['FLUXFILES_LICENSE_KEY'], $_ENV['FLUXFILES_LICENSE_FILE']);
exec('rm -rf ' . escapeshellarg($dir));
echo "\n{$passed} passed, {$failed} failed\n";
exit($failed ? 1 : 0);
