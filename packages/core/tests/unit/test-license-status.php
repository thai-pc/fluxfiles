<?php

/**
 * LicenseStatus (docs/design/ACTIVATION-UX-DESIGN.md §3): the operator licence panel's data.
 * For each paid module, `next` names the one missing step (key, plan, install, token) or null.
 * Uses a stub licence (no keys needed) and real Claims.
 *
 * Usage: php tests/unit/test-license-status.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use FluxFiles\Claims;
use FluxFiles\LicenseCheckInterface;
use FluxFiles\LicenseStatus;
use FluxFiles\ModuleRegistry;

$passed = 0;
$failed = 0;
function test(string $n, callable $f): void
{
    global $passed, $failed;
    try { $f(); echo "  \033[32mPASS\033[0m {$n}\n"; $passed++; }
    catch (\Throwable $e) { echo "  \033[31mFAIL\033[0m {$n}: {$e->getMessage()}\n"; $failed++; }
}
function eq($e, $a, string $m = ''): void { if ($e !== $a) throw new \RuntimeException(($m ? $m . ': ' : '') . 'expected ' . json_encode($e) . ' got ' . json_encode($a)); }
function ok($c, string $m): void { if (!$c) throw new \RuntimeException($m); }

/** @param list<string> $modules */
function lic(string $edition, array $modules): LicenseCheckInterface
{
    return new class ($edition, $modules) implements LicenseCheckInterface {
        public function __construct(private string $edition, private array $modules) {}
        public function licensed(string $module): bool { return in_array($module, $this->modules, true); }
        public function status(): string { return $this->edition === 'free' ? 'free' : 'active'; }
        public function info(): array
        {
            return ['edition' => $this->edition, 'status' => $this->status(), 'enforcement' => 'subscription',
                'modules' => $this->modules, 'expires' => 1900000000, 'days_left' => 30, 'updates_allowed' => true];
        }
    };
}
function claims(array $allow): Claims
{
    $c = new Claims('admin', ['read', 'audit'], ['local'], '', 10, null, 0);
    foreach ($allow as $prop) { $c->{$prop} = true; }
    return $c;
}
function byId(array $status): array
{
    $out = [];
    foreach ($status['modules'] as $m) { $out[$m['id']] = $m; }
    return $out;
}

// Pretend the share module is installed: any class at ModuleRegistry's map entry works.
if (!class_exists('\\FluxFiles\\Share\\ShareModule')) {
    eval('namespace FluxFiles\\Share; final class ShareModule implements \\FluxFiles\\VersionedModuleInterface { public static function id(): string { return "share"; } public static function claim(): string { return "allow_share"; } public static function coreApi(): int { return 2; } }');
}

echo "\n\033[36mLicenseStatus\033[0m\n\n";

test('every registered module has a claim entry (null only for the server-side SSO switch)', function () {
    $gates = [];
    foreach (ModuleRegistry::ids() as $id) { $gates[$id] = \FluxFiles\ClaimRegistry::moduleGate($id); }
    eq(['sso'], array_keys(array_filter($gates, static fn ($c) => $c === null)));
});

test('free edition: every module needs a key first', function () {
    $s = LicenseStatus::build(lic('free', []), claims([]), []);
    eq('free', $s['edition']);
    foreach ($s['modules'] as $m) { eq('key', $m['next'], $m['id']); }
});

test('a paid licence: plan / install / token / ready, in that order of precedence', function () {
    $m = byId(LicenseStatus::build(lic('pro', ['share', 'intake']), claims([]), []));
    eq('plan', $m['ocr']['next'], 'not in the plan');
    eq('install', $m['intake']['next'], 'in the plan, not installed');
    eq('token', $m['share']['next'], 'installed, the token does not allow it');
    eq(false, $m['share']['token_allows']);
    $m = byId(LicenseStatus::build(lic('pro', ['share']), claims(['allowShare']), []));
    eq(null, $m['share']['next'], 'ready');
    eq(true, $m['share']['installed']);
    eq('allow_share', $m['share']['claim']);
});

test('without a token (the CLI), the token step is not judged', function () {
    $m = byId(LicenseStatus::build(lic('pro', ['share']), null, []));
    eq(null, $m['share']['token_allows']);
    eq(null, $m['share']['next']);
});

test('SSO follows FLUXFILES_SSO_ENABLED, not a claim', function () {
    eval('namespace FluxFiles\\Sso; if (!class_exists(SsoModule::class)) { final class SsoModule implements \\FluxFiles\\VersionedModuleInterface { public static function id(): string { return "sso"; } public static function claim(): string { return ""; } public static function coreApi(): int { return 2; } } }');
    $off = byId(LicenseStatus::build(lic('enterprise', ['sso']), claims([]), []));
    eq('token', $off['sso']['next']);
    $on = byId(LicenseStatus::build(lic('enterprise', ['sso']), claims([]), ['FLUXFILES_SSO_ENABLED' => 'true']));
    eq(null, $on['sso']['next']);
});

test('no key, fingerprint or absolute path in the answer', function () {
    $s = LicenseStatus::build(lic('pro', ['share']), claims([]), ['FLUXFILES_LICENSE_KEY' => 'eyJ.secret.key', 'FLUXFILES_STORAGE_PATH' => '/srv/private/state']);
    $json = (string) json_encode($s);
    ok(!str_contains($json, 'secret'), 'key material in the answer');
    ok(!str_contains($json, '/srv/private'), 'an absolute path in the answer');
    ok(in_array($s['modules_location'], ['modules_path', 'data_dir', 'vendor'], true), 'modules_location');
    eq('data_dir', $s['modules_location']);
});

test('refresh: monthly key, opt-in and kill switch are reported', function () {
    $s = LicenseStatus::build(lic('pro', ['share']), claims([]), []);
    eq(['subscription' => true, 'auto' => false, 'off' => false], $s['refresh']);
    $s = LicenseStatus::build(lic('pro', ['share']), claims([]), ['FLUXFILES_LICENSE_AUTO_REFRESH' => 'true']);
    eq(true, $s['refresh']['auto']);
    $s = LicenseStatus::build(lic('pro', ['share']), claims([]), ['FLUXFILES_LICENSE_AUTO_REFRESH' => 'true', 'FLUXFILES_LICENSE_REFRESH' => 'false']);
    eq(['subscription' => true, 'auto' => false, 'off' => true], $s['refresh']);
});

echo "\n  {$passed} passed, {$failed} failed\n\n";
exit($failed > 0 ? 1 : 0);
