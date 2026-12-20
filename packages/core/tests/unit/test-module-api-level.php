<?php

/**
 * Module API level (docs/design/MODULE-CONTRACT-DESIGN.md §1): after the three gate
 * layers, ModuleRegistry refuses a module built for a level this core does not run.
 * A module without VersionedModuleInterface is level 1 (accepted until core 2.0).
 *
 * Usage: php tests/unit/test-module-api-level.php
 */

declare(strict_types=1);

define('FLUXFILES_TESTING', true);

require_once __DIR__ . '/../../vendor/autoload.php';

use FluxFiles\AboutInfo;
use FluxFiles\ApiException;
use FluxFiles\Claims;
use FluxFiles\LicenseCheckInterface;
use FluxFiles\LicenseStatus;
use FluxFiles\ModuleHost;
use FluxFiles\ModuleInterface;
use FluxFiles\ModuleRegistry;
use FluxFiles\VersionedModuleInterface;

$green = "\033[32m"; $red = "\033[31m"; $cyan = "\033[36m"; $reset = "\033[0m";
$passed = 0; $failed = 0;
function test(string $n, callable $f): void {
    global $passed, $failed, $green, $red, $reset;
    try { $f(); echo "  {$green}PASS{$reset} {$n}\n"; $passed++; }
    catch (\Throwable $e) { echo "  {$red}FAIL{$reset} {$n}: {$e->getMessage()}\n"; $failed++; }
}
function assertEqual($e, $a, string $m = ''): void { if ($e !== $a) throw new \RuntimeException(($m ? $m . ': ' : '') . 'expected ' . json_encode($e) . ' got ' . json_encode($a)); }

final class AllLicensed implements LicenseCheckInterface {
    public function licensed(string $module): bool { return true; }
    public function status(): string { return 'active'; }
    public function info(): array { return ['edition' => 'enterprise', 'status' => 'active', 'modules' => ['fflv1', 'fflv2', 'fflv9', 'fflv0']]; }
}
final class LevelOneModule implements ModuleInterface {
    public static function id(): string { return 'fflv1'; }
    public static function claim(): string { return ''; }
}
final class LevelTwoModule implements VersionedModuleInterface {
    public static function id(): string { return 'fflv2'; }
    public static function claim(): string { return ''; }
    public static function coreApi(): int { return ModuleHost::API; }
}
final class FutureModule implements VersionedModuleInterface {
    public static function id(): string { return 'fflv9'; }
    public static function claim(): string { return ''; }
    public static function coreApi(): int { return ModuleHost::API + 1; }
}
final class AncientModule implements VersionedModuleInterface {
    public static function id(): string { return 'fflv0'; }
    public static function claim(): string { return ''; }
    public static function coreApi(): int { return ModuleHost::API_MIN - 1; }
}

ModuleRegistry::register('fflv1', LevelOneModule::class);
ModuleRegistry::register('fflv2', LevelTwoModule::class);
ModuleRegistry::register('fflv9', FutureModule::class);
ModuleRegistry::register('fflv0', AncientModule::class);
$lic = new AllLicensed();
$claims = Claims::fromJwtPayload((object) ['sub' => 'u', 'perms' => ['read']]);

/** Every gate entry point, so none of them skips the level check. */
$gates = static fn (string $id): array => [
    'require'           => static fn () => ModuleRegistry::require($id, $lic, $claims),
    'requireServer'     => static fn () => ModuleRegistry::requireServer($id, $lic),
    'requireCapability' => static fn () => ModuleRegistry::requireCapability($id, ModuleInterface::class, $lic, $claims),
];
$refusal = static function (callable $call): ?ApiException {
    try { $call(); } catch (ApiException $e) { return $e; }
    return null;
};

echo "\n{$cyan}══ Module API level ══{$reset}\n\n";

test('core runs its own level only: level 1 ended in 2.0', function () {
    assertEqual(2, ModuleHost::API, 'current level');
    assertEqual(2, ModuleHost::API_MIN, 'lowest level');
    assertEqual(false, ModuleRegistry::apiSupported(1), 'level 1 no longer runs');
    assertEqual(true, ModuleRegistry::apiSupported(ModuleHost::API));
    assertEqual(false, ModuleRegistry::apiSupported(ModuleHost::API + 1));
});

test('an unversioned module is level 1 and is refused on every gate: 501 module_update_required', function () use ($gates, $refusal) {
    assertEqual(1, ModuleRegistry::apiLevel('fflv1'));
    foreach ($gates('fflv1') as $name => $call) {
        $e = $refusal($call);
        assertEqual(501, $e?->getHttpCode(), $name);
        assertEqual('module_update_required', $e?->getErrorCode(), $name);
    }
});

test('a module built for this level passes every gate', function () use ($gates, $refusal) {
    assertEqual(ModuleHost::API, ModuleRegistry::apiLevel('fflv2'));
    foreach ($gates('fflv2') as $name => $call) {
        assertEqual(null, $refusal($call), $name);
    }
});

test('a module built for a newer core: 501 core_update_required on every gate', function () use ($gates, $refusal) {
    foreach ($gates('fflv9') as $name => $call) {
        $e = $refusal($call);
        assertEqual(501, $e?->getHttpCode(), $name);
        assertEqual('core_update_required', $e?->getErrorCode(), $name);
        assertEqual(['module' => 'fflv9', 'module_api' => ModuleHost::API + 1, 'core_api' => ModuleHost::API], $e?->getErrorParams(), $name);
    }
});

test('a module older than the lowest level this core runs: 501 module_update_required', function () use ($gates, $refusal) {
    foreach ($gates('fflv0') as $name => $call) {
        $e = $refusal($call);
        assertEqual('module_update_required', $e?->getErrorCode(), $name);
    }
});

test('the licence panel names the step: update the module, or update core', function () use ($lic) {
    $next = [];
    foreach (LicenseStatus::build($lic, null, [])['modules'] as $m) {
        $next[$m['id']] = [$m['next'], $m['api_level']];
    }
    assertEqual(['update', 1], $next['fflv1']);
    assertEqual([null, ModuleHost::API], $next['fflv2']);
    assertEqual(['core', ModuleHost::API + 1], $next['fflv9']);
    assertEqual(['update', ModuleHost::API_MIN - 1], $next['fflv0']);
});

test('about reports each module\'s level and whether this core runs it', function () use ($lic) {
    $ref = new \ReflectionMethod(AboutInfo::class, 'module');
    $m = $ref->invoke(null, 'fflv9', $lic, null, []);
    assertEqual(ModuleHost::API + 1, $m['api_level']);
    assertEqual(false, $m['api_supported']);
    $m = $ref->invoke(null, 'fflv2', $lic, null, []);
    assertEqual(true, $m['api_supported']);
});

test('core_update_required has a message in every locale', function () {
    foreach (glob(__DIR__ . '/../../lang/*.json') ?: [] as $f) {
        $d = json_decode((string) file_get_contents($f), true);
        assertEqual(true, is_string($d['error']['core_update_required'] ?? null) && $d['error']['core_update_required'] !== '', basename($f));
        foreach (['update', 'core'] as $k) {
            assertEqual(true, is_string($d['license']['panel']['state'][$k] ?? null), basename($f) . " state.{$k}");
            assertEqual(true, is_string($d['license']['panel']['hint'][$k] ?? null), basename($f) . " hint.{$k}");
        }
    }
});

ModuleRegistry::reset();

echo "\n  Total: " . ($passed + $failed) . "  {$green}Passed: {$passed}{$reset}  {$red}Failed: {$failed}{$reset}\n\n";
exit($failed > 0 ? 1 : 0);
