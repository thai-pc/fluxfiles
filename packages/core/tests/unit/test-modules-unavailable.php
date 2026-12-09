<?php

/**
 * ModuleRegistry::unavailableFor(): the paid modules whose UI claim the token turns on but
 * that this server cannot serve (code absent, or not covered by the licence). Backs
 * GET /api/fm/modules/unavailable, which lets the UI hide those buttons. Real LicenseManager,
 * throwaway keypair, fake module classes.
 *
 * Usage: php tests/unit/test-modules-unavailable.php
 */

declare(strict_types=1);

define('FLUXFILES_TESTING', true);

require_once __DIR__ . '/../../vendor/autoload.php';

use FluxFiles\Claims;
use FluxFiles\LicenseManager;
use FluxFiles\ModuleInterface;
use FluxFiles\ModuleRegistry;
use FluxFiles\NoLicense;

$green = "\033[32m"; $red = "\033[31m"; $cyan = "\033[36m"; $reset = "\033[0m";
$passed = 0; $failed = 0;
function test(string $n, callable $f): void {
    global $passed, $failed, $green, $red, $reset;
    try { $f(); echo "  {$green}PASS{$reset} {$n}\n"; $passed++; }
    catch (\Throwable $e) { echo "  {$red}FAIL{$reset} {$n}: {$e->getMessage()}\n"; $failed++; }
}
function assertEqual($e, $a, string $m = ''): void { if ($e !== $a) throw new \RuntimeException(($m ? $m . ': ' : '') . 'expected ' . json_encode($e) . ' got ' . json_encode($a)); }

final class FfuShare implements ModuleInterface {
    public static function id(): string { return 'share'; }
    public static function claim(): string { return 'allow_share'; }
}
final class FfuOcr implements ModuleInterface {
    public static function id(): string { return 'ocr'; }
    public static function claim(): string { return 'allow_ocr'; }
}

$kp = sodium_crypto_sign_keypair();
$b64 = static fn (string $s): string => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
$mint = static function (array $modules) use ($kp, $b64): string {
    $p = ['edition' => 'studio', 'modules' => $modules, 'issued' => 1000, 'expires' => 4102444800, 'enforcement' => 'subscription', 'jti' => bin2hex(random_bytes(12))];
    $h = $b64((string) json_encode(['alg' => 'Ed25519', 'kid' => 'k1']));
    $pl = $b64((string) json_encode($p));
    return $h . '.' . $pl . '.' . $b64(sodium_crypto_sign_detached($h . '.' . $pl, sodium_crypto_sign_secretkey($kp)));
};
LicenseManager::overridePublicKeys(['k1' => base64_encode(sodium_crypto_sign_publickey($kp))]);
// share + ocr installed (fake classes); intake deliberately points at a class that does not exist.
ModuleRegistry::register('share', FfuShare::class);
ModuleRegistry::register('ocr', FfuOcr::class);
ModuleRegistry::register('intake', '\\FluxFiles\\NoSuch\\IntakeModule');

$claims = static fn (array $on): Claims => Claims::fromJwtPayload((object) (['sub' => 'u', 'perms' => ['read']] + array_fill_keys($on, true)));

echo "\n{$cyan}══ ModuleRegistry::unavailableFor ══{$reset}\n\n";

test('installed + licensed is available; not installed or not licensed is listed', function () use ($mint, $claims) {
    $lm = new LicenseManager($mint(['share', 'intake']));
    // share: installed + licensed → fine. intake: licensed, not installed. ocr: installed, not licensed.
    assertEqual(['intake', 'ocr'], ModuleRegistry::unavailableFor($lm, $claims(['allow_share', 'allow_intake', 'allow_ocr'])));
});

test('only claims the token turns on are reported (nothing about the rest of the plan)', function () use ($mint, $claims) {
    $lm = new LicenseManager($mint(['share']));
    assertEqual([], ModuleRegistry::unavailableFor($lm, $claims(['allow_share'])));
    assertEqual([], ModuleRegistry::unavailableFor($lm, $claims([])), 'no paid claim on → empty');
});

test('an unlicensed server lists every enabled module', function () use ($claims) {
    assertEqual(['share', 'ocr'], ModuleRegistry::unavailableFor(new NoLicense(), $claims(['allow_share', 'allow_ocr'])));
});

test('engine-only modules (webhooks, c2pa, dlp, sso) are never listed: they have no buttons', function () use ($claims) {
    $list = ModuleRegistry::unavailableFor(new NoLicense(), $claims(['allow_webhooks', 'allow_c2pa', 'allow_dlp_scan']));
    assertEqual([], $list);
});

echo "\n  Total: " . ($passed + $failed) . "  {$green}Passed: {$passed}{$reset}  {$red}Failed: {$failed}{$reset}\n";
exit($failed > 0 ? 1 : 0);
