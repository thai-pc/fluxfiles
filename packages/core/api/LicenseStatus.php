<?php

declare(strict_types=1);

namespace FluxFiles;

/**
 * The operator's licence picture: the licence, and for every paid module the one step that is
 * still missing. Shared by `GET /api/fm/license/status` (the UI's licence panel) and the CLI's
 * `license status --json` (design: docs/design/ACTIVATION-UX-DESIGN.md §3).
 *
 * Per module, `next` is:
 *   key      no licence is in effect on this server (free edition)
 *   plan     the licence is valid but does not include the module
 *   install  licensed, but the module is not installed here
 *   token    installed and licensed, but the token (when one is given) does not turn it on
 *   null     ready
 *
 * Never contains the key, a key fingerprint or an absolute path.
 */
final class LicenseStatus
{
    /**
     * Each module's token claim; null when it is switched on server-side (SSO: FLUXFILES_SSO_ENABLED).
     *
     * @deprecated Derived from the ClaimRegistry table, which build() now reads (ClaimRegistry::moduleGate()).
     *             Kept through 1.x for callers outside core; removed in 2.0.
     */
    public const MODULE_CLAIMS = [
        'share'        => 'allow_share',
        'intake'       => 'allow_intake',
        'versioning'   => 'allow_versioning',
        'webhooks'     => 'allow_webhooks',
        'ai'           => 'allow_ai_vision',
        'ocr'          => 'allow_ocr',
        'virus'        => 'allow_virus_scan',
        'backup'       => 'allow_backup',
        'c2pa'         => 'allow_c2pa',
        'audit-export' => 'allow_audit_export',
        'sso'          => null,
        'dlp'          => 'allow_dlp_scan',
        'legal-hold'   => 'allow_legal_hold',
    ];

    /**
     * @param array<string,mixed>|null $env defaults to $_ENV
     * @return array<string,mixed>
     */
    public static function build(LicenseCheckInterface $license, ?Claims $claims = null, ?array $env = null): array
    {
        $env = $env ?? $_ENV;
        $info = $license->info();
        $edition = (string) ($info['edition'] ?? 'free');
        $planModules = is_array($info['modules'] ?? null) ? $info['modules'] : [];
        $haveKey = $edition !== 'free';

        $modules = [];
        foreach (ModuleRegistry::ids() as $id) {
            $claim = ClaimRegistry::moduleGate($id);
            $licensed = $license->licensed($id);
            $installed = ModuleRegistry::installed($id);
            $apiLevel = ModuleRegistry::apiLevel($id);
            $tokenAllows = null;
            if ($claims !== null) {
                $tokenAllows = $claim === null
                    ? in_array(strtolower(trim((string) ($env['FLUXFILES_SSO_ENABLED'] ?? ''))), ['1', 'true', 'yes', 'on'], true)
                    : $claims->isAllowed($claim);
            }
            if (!$haveKey) {
                $next = 'key';
            } elseif (!in_array($id, $planModules, true)) {
                $next = 'plan';
            } elseif (!$installed) {
                $next = 'install';
            } elseif ($apiLevel !== null && !ModuleRegistry::apiSupported($apiLevel)) {
                // Built for a module API level this core does not run: `update` the module
                // (too old) or update core (module built for a newer one).
                $next = $apiLevel < ModuleHost::API_MIN ? 'update' : 'core';
            } elseif ($tokenAllows === false) {
                $next = 'token';
            } else {
                $next = null;
            }
            $modules[] = [
                'id'           => $id,
                'in_plan'      => in_array($id, $planModules, true),
                'licensed'     => $licensed,
                'installed'    => $installed,
                'api_level'    => $apiLevel,
                'claim'        => $claim,
                'token_allows' => $tokenAllows,
                'next'         => $next,
            ];
        }

        return [
            'edition'         => $edition,
            'status'          => (string) ($info['status'] ?? $license->status()),
            'enforcement'     => $info['enforcement'] ?? null,
            'expires'         => $info['expires'] ?? null,
            'days_left'       => $info['days_left'] ?? null,
            'updates_allowed' => $info['updates_allowed'] ?? null,
            'source'          => self::source($env),
            'sodium'          => class_exists(LicenseManager::class) ? LicenseManager::sodiumAvailable() : function_exists('sodium_crypto_sign_verify_detached'),
            'modules_location' => self::modulesLocation($env),
            'refresh'         => self::refresh($info, $env),
            'modules'         => $modules,
        ];
    }

    /**
     * Does a monthly key renew itself on this install? `subscription` marks a monthly key (the
     * only kind that lapses when nobody pastes the next one); `auto` says the in-process
     * refresh is on; `off` is the FLUXFILES_LICENSE_REFRESH=false kill switch. The panel uses
     * it to tell an operator who has neither the cron nor the opt-in what to set.
     *
     * @param array<string,mixed> $info
     * @param array<string,mixed> $env
     * @return array{subscription:bool,auto:bool,off:bool}
     */
    private static function refresh(array $info, array $env): array
    {
        $off = in_array(strtolower(trim((string) ($env['FLUXFILES_LICENSE_REFRESH'] ?? ''))), ['false', '0', 'off', 'no'], true);

        return [
            'subscription' => ($info['enforcement'] ?? null) === 'subscription',
            'auto'         => class_exists(LicenseAutoRefresh::class) && LicenseAutoRefresh::enabled($env),
            'off'          => $off,
        ];
    }

    /** env | refreshed | activated | none | unreadable | host (a host-supplied licence, e.g. WordPress Pro). */
    private static function source(array $env): string
    {
        if (!class_exists(LicenseKeyFile::class)) {
            return 'host';
        }
        return LicenseKeyFile::resolve($env)['source'];
    }

    /** Where `fluxfiles update` installs: modules_path | data_dir | vendor (lost on the next composer install). */
    private static function modulesLocation(array $env): string
    {
        if (ModulePaths::envDir($env) !== null) {
            return 'modules_path';
        }
        return DataDir::modulesDir($env) !== null ? 'data_dir' : 'vendor';
    }
}
