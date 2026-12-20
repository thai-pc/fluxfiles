<?php

/**
 * The licence gate's 402 split: a valid licence whose plan lacks the module answers
 * `module_not_in_plan` (naming module + edition); no key stays `license_required`, a
 * shut-off subscription stays `license_expired`. Real LicenseManager, throwaway keypair.
 *
 * Usage: php tests/unit/test-module-not-in-plan.php
 */

declare(strict_types=1);

define('FLUXFILES_TESTING', true);

require_once __DIR__ . '/../../vendor/autoload.php';

use FluxFiles\ApiException;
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
function assertTrue($c, string $m = ''): void { if (!$c) throw new \RuntimeException($m ?: 'expected true'); }
function assertEqual($e, $a, string $m = ''): void { if ($e !== $a) throw new \RuntimeException(($m ? $m . ': ' : '') . 'expected ' . json_encode($e) . ' got ' . json_encode($a)); }

final class FfnpModule implements \FluxFiles\VersionedModuleInterface
{
    public static function coreApi(): int { return 2; }
    public static function id(): string { return 'ffnp'; }
    public static function claim(): string { return ''; }  // no claim layer: this test is about the licence layer
}

$kp = sodium_crypto_sign_keypair();
$b64 = static fn (string $s): string => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
$mint = static function (array $over) use ($kp, $b64): string {
    $p = array_merge(['edition' => 'studio', 'modules' => ['share'], 'issued' => 1000, 'expires' => 4102444800, 'enforcement' => 'subscription', 'jti' => bin2hex(random_bytes(12))], $over);
    $h = $b64((string) json_encode(['alg' => 'Ed25519', 'kid' => 'k1']));
    $pl = $b64((string) json_encode($p));
    return $h . '.' . $pl . '.' . $b64(sodium_crypto_sign_detached($h . '.' . $pl, sodium_crypto_sign_secretkey($kp)));
};
LicenseManager::overridePublicKeys(['k1' => base64_encode(sodium_crypto_sign_publickey($kp))]);
ModuleRegistry::register('ffnp', FfnpModule::class);
$claims = Claims::fromJwtPayload((object) ['sub' => 'u', 'perms' => ['read']]);

$gate = static function (callable $call): ApiException {
    try { $call(); } catch (ApiException $e) { return $e; }
    throw new \RuntimeException('no exception');
};

echo "\n{$cyan}══ 402 split ══{$reset}\n\n";

test('valid licence without the module: module_not_in_plan names module and edition', function () use ($mint, $claims, $gate) {
    $lm = new LicenseManager($mint(['modules' => ['share']]));
    foreach ([fn () => ModuleRegistry::require('ffnp', $lm, $claims), fn () => ModuleRegistry::requireServer('ffnp', $lm)] as $call) {
        $e = $gate($call);
        assertEqual(402, $e->getHttpCode());
        assertEqual('module_not_in_plan', $e->getErrorCode());
        assertTrue(str_contains($e->getMessage(), "Your studio licence does not include the 'ffnp' module."), $e->getMessage());
        assertEqual('studio', $e->getErrorParams()['edition']);
        assertEqual('ffnp', $e->getErrorParams()['module']);
    }
});

test('perpetual key past its term (modules still run) but lacking the module: module_not_in_plan', function () use ($mint, $claims, $gate) {
    $lm = new LicenseManager($mint(['enforcement' => 'perpetual', 'expires' => 2000]), null, 99999999);
    assertEqual('module_not_in_plan', $gate(fn () => ModuleRegistry::require('ffnp', $lm, $claims))->getErrorCode());
});

test('no key / unverifiable key stays license_required', function () use ($claims, $gate) {
    foreach ([new NoLicense(), new LicenseManager(null), new LicenseManager('garbage.key.here')] as $lm) {
        assertEqual('license_required', $gate(fn () => ModuleRegistry::require('ffnp', $lm, $claims))->getErrorCode());
    }
});

test('a shut-off subscription stays license_expired', function () use ($mint, $claims, $gate) {
    $lm = new LicenseManager($mint(['modules' => ['ffnp'], 'expires' => 2000, 'grace' => 0]), null, 99999999);
    assertEqual('license_expired', $gate(fn () => ModuleRegistry::require('ffnp', $lm, $claims))->getErrorCode());
});

test('an entitled module passes the licence layer', function () use ($mint, $claims) {
    $lm = new LicenseManager($mint(['modules' => ['ffnp']]));
    assertTrue(ModuleRegistry::require('ffnp', $lm, $claims) instanceof FfnpModule);
});

ModuleRegistry::reset();
echo "\n" . ($failed === 0 ? $green : $red) . "{$passed} passed, {$failed} failed{$reset}\n";
exit($failed === 0 ? 0 : 1);
