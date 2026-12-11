<?php

declare(strict_types=1);

namespace FluxFiles;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- JSON API exceptions: the message travels in the JSON error envelope and is never rendered as HTML

/**
 * Resolves + gates the commercial (paid) modules. Lives in the MIT core and knows
 * only the canonical class name of each first-party module — the module's code
 * ships separately in a proprietary package. This is where the **three-layer gate**
 * is enforced:
 *
 *   (1) Capability — is the module's code installed?   `class_exists`
 *   (2) License    — does the license entitle it?      `LicenseManager::licensed`
 *   (3) Claim      — does the tenant's token allow it?  `Claims::isAllowed`
 *
 * Free MIT core ships none of the module packages, so every paid endpoint 501s
 * cleanly. Each layer returns a distinct, actionable error:
 *   501 module_not_installed · 402 license_required/license_expired/module_not_in_plan · 403 <claim>_forbidden
 *
 * After the three layers, the module's API level must be one this core runs
 * (ModuleHost::API_MIN..API): 501 module_update_required (too old) or
 * core_update_required (built for a newer core). See docs/design/MODULE-CONTRACT-DESIGN.md.
 */
final class ModuleRegistry
{
    /**
     * Canonical first-party paid modules: id → fully-qualified class name. The
     * class is autoloadable only when its package (e.g. `fluxfiles/optimize`) is
     * installed; absent → class_exists is false → 501.
     *
     * @var array<string,string>
     */
    private static array $map = [
        // NOTE: 'optimize' was a paid module but is now FREE/core (\FluxFiles\OptimizeModule),
        // invoked directly by the /api/fm/optimize route — no longer gated here.
        'share'      => '\\FluxFiles\\Share\\ShareModule',
        'intake'     => '\\FluxFiles\\Intake\\IntakeModule',
        'versioning' => '\\FluxFiles\\Versioning\\VersioningModule',
        'webhooks'   => '\\FluxFiles\\Webhooks\\WebhooksModule',
        'ai'       => '\\FluxFiles\\Ai\\AiVisionModule',
        'ocr'      => '\\FluxFiles\\Ocr\\OcrModule',
        'virus'    => '\\FluxFiles\\Virus\\VirusScanModule',
        'backup'   => '\\FluxFiles\\Backup\\BackupModule',
        'c2pa'     => '\\FluxFiles\\C2pa\\C2paModule',
        'audit-export' => '\\FluxFiles\\AuditExport\\AuditExportModule',
        'sso'          => '\\FluxFiles\\Sso\\SsoModule',
        'dlp'          => '\\FluxFiles\\Dlp\\DlpModule',
        'legal-hold'   => '\\FluxFiles\\LegalHold\\LegalHoldModule',
    ];

    /** Snapshot of the built-in map, for reset() in tests. @var array<string,string> */
    private static array $builtin = [];

    /** @var (callable():?LicenseCheckInterface)|null */
    private static $licenseResolver = null;

    /**
     * The licence every gate consults. Default: the offline verifier reading
     * `FLUXFILES_LICENSE_KEY` from the environment (`LicenseManager::fromEnv()`), or
     * {@see NoLicense} when that class isn't shipped (the WordPress.org build). Resolved
     * per call, never cached: the env can change between requests in a long-lived host.
     */
    public static function license(): LicenseCheckInterface
    {
        if (self::$licenseResolver !== null) {
            try {
                $resolved = (self::$licenseResolver)();
            } catch (\Throwable $e) {
                // Fail closed: a resolver that breaks must not take the app down (500) and
                // must not hand out a licence. Nothing is entitled until it works again.
                Log::warn('FluxFiles: licence resolver failed, treating the server as unlicensed: ' . $e->getMessage());
                return new NoLicense();
            }
            if ($resolved instanceof LicenseCheckInterface) {
                return $resolved;
            }
            // null (or garbage) from a resolver means "no opinion": fall through to the default.
        }
        return class_exists(LicenseManager::class) ? LicenseManager::fromEnv() : new NoLicense();
    }

    /**
     * Install a licence resolver (an add-on that holds the key elsewhere, e.g. a WP option).
     * Return null from it to fall back to the default. Pass null to remove it (tests).
     *
     * @param (callable():?LicenseCheckInterface)|null $resolver
     */
    public static function setLicenseResolver(?callable $resolver): void
    {
        self::$licenseResolver = $resolver;
    }

    /**
     * Register or override a module id → class mapping. Used by a proprietary
     * package that wants to self-register a non-canonical class, and by tests.
     */
    public static function register(string $id, string $class): void
    {
        if (self::$builtin === []) {
            self::$builtin = self::$map;
        }
        self::$map[$id] = $class;
    }

    /** Restore the built-in map and drop any licence resolver (tests). */
    public static function reset(): void
    {
        self::$licenseResolver = null;
        if (self::$builtin !== []) {
            self::$map = self::$builtin;
            self::$builtin = [];
        }
    }

    /** Every known module id, installed or not (the operator About report). @return list<string> */
    public static function ids(): array
    {
        return array_keys(self::$map);
    }

    /** The module's class name when it is known AND installed, else null (no instance, no gate). */
    public static function classFor(string $id): ?string
    {
        $class = self::$map[$id] ?? null;
        return $class !== null && class_exists($class) ? ltrim($class, '\\') : null;
    }

    /**
     * Module → the claim that shows its UI (fm.js proGate pairs). Only modules with operator
     * UI are listed; engine-only modules (webhooks, c2pa, dlp, sso) have nothing to hide.
     */
    private const UI_CLAIMS = [
        'share' => 'allow_share',
        'intake' => 'allow_intake',
        'versioning' => 'allow_versioning',
        'ai' => 'allow_ai_vision',
        'ocr' => 'allow_ocr',
        'virus' => 'allow_virus_scan',
        'backup' => 'allow_backup',
        'audit-export' => 'allow_audit_export',
        'legal-hold' => 'allow_legal_hold',
    ];

    /**
     * Modules whose UI claim this token turns ON but that this server cannot serve (code
     * absent, or the licence does not cover it), so the UI can hide their buttons instead
     * of showing a licence error to an end user. Says nothing about modules the token does
     * not enable, and never the edition, status or expiry: only what a click would reveal.
     *
     * @return list<string>
     */
    public static function unavailableFor(LicenseCheckInterface $license, Claims $claims): array
    {
        $out = [];
        foreach (self::UI_CLAIMS as $id => $claim) {
            if ($claims->isAllowed($claim) && (!self::installed($id) || !$license->licensed($id))) {
                $out[] = $id;
            }
        }
        return $out;
    }

    /** Is a module known AND its code installed (its package present)? */
    public static function installed(string $id): bool
    {
        $class = self::$map[$id] ?? null;
        return $class !== null && class_exists($class);
    }

    /**
     * Resolve a gated module instance, or throw the matching error:
     *   - 501 module_not_installed   (code absent)
     *   - 402 license_required       (no/invalid license) / license_expired (past grace) /
     *         module_not_in_plan     (valid licence whose plan lacks the module)
     *   - 403 <claim>_forbidden      (token lacks the module's claim)
     *
     * @return ModuleInterface
     */
    public static function require(string $id, LicenseCheckInterface $license, Claims $claims): ModuleInterface
    {
        $class = self::$map[$id] ?? null;
        if ($class === null || !class_exists($class)) {
            throw new ApiException("The '{$id}' module is not installed on this server", 501, 'module_not_installed', ['module' => $id]);
        }

        if (!$license->licensed($id)) {
            throw self::notLicensed($id, $license);
        }

        /** @var class-string<ModuleInterface> $class */
        $claim = (string) $class::claim();
        if ($claim !== '' && !$claims->isAllowed($claim)) {
            throw new ApiException("This token may not use the '{$id}' module", 403, $claim . '_forbidden', ['module' => $id]);
        }

        self::assertApiLevel($id, $class);
        return new $class();
    }

    /**
     * The 402 for a module the licence does not serve. A valid licence (active / grace /
     * perpetual) that simply lacks the module is `module_not_in_plan`, naming the edition, so
     * the operator is told to upgrade rather than to "get a valid licence" they already have.
     */
    private static function notLicensed(string $id, LicenseCheckInterface $license): ApiException
    {
        $status = $license->status(); // free | active | grace | perpetual | expired
        if ($status === 'free' || $status === 'expired') {
            $code = $status === 'expired' ? 'license_expired' : 'license_required';
            return new ApiException("The '{$id}' module requires a valid license ({$status})", 402, $code, ['module' => $id, 'status' => $status]);
        }
        $edition = (string) ($license->info()['edition'] ?? '');
        $edition = $edition !== '' ? $edition : 'current';
        return new ApiException(
            "Your {$edition} licence does not include the '{$id}' module. Upgrade your plan or turn off the claim that enables it.",
            402,
            'module_not_in_plan',
            ['module' => $id, 'status' => $status, 'edition' => $edition]
        );
    }

    /**
     * {@see require()} (501/402/403 in that order), then 501 `module_update_required` when the
     * installed module predates the capability interface the route needs. Core carries no
     * fallback implementation, so an old module has to be updated.
     *
     * @param class-string $interface
     */
    public static function requireCapability(string $id, string $interface, LicenseCheckInterface $license, Claims $claims): object
    {
        $module = self::require($id, $license, $claims);
        if (!$module instanceof $interface) {
            throw new ApiException("The '{$id}' module is too old for this FluxFiles core; update it", 501, 'module_update_required', ['module' => $id]);
        }
        return $module;
    }

    /**
     * Layers 1+2 only (installed + licensed) — for routes that run before a
     * request-scoped Claims object exists (the SSO login/callback/exchange routes
     * are pre-auth: there is no JWT yet to build Claims from). Layer 3 for those
     * routes is an explicit server env-flag check done by the caller, not here.
     */
    public static function requireServer(string $id, LicenseCheckInterface $license): ModuleInterface
    {
        $class = self::$map[$id] ?? null;
        if ($class === null || !class_exists($class)) {
            throw new ApiException("The '{$id}' module is not installed on this server", 501, 'module_not_installed', ['module' => $id]);
        }

        if (!$license->licensed($id)) {
            throw self::notLicensed($id, $license);
        }

        self::assertApiLevel($id, $class);
        /** @var class-string<ModuleInterface> $class */
        return new $class();
    }

    /**
     * The module's API level, or null when the module is not installed. Reported by
     * `about`, `license status` and the licence panel next to `requires_core`.
     */
    public static function apiLevel(string $id): ?int
    {
        $class = self::classFor($id);
        return $class === null ? null : ModuleHost::levelOf($class);
    }

    /** True when this core runs a module of that level. */
    public static function apiSupported(int $level): bool
    {
        return $level >= ModuleHost::API_MIN && $level <= ModuleHost::API;
    }

    /** 501 when the installed module targets a module API level this core does not run. */
    private static function assertApiLevel(string $id, string $class): void
    {
        $level = ModuleHost::levelOf($class);
        if ($level < ModuleHost::API_MIN) {
            throw new ApiException("The '{$id}' module is too old for this FluxFiles core; update it", 501, 'module_update_required', ['module' => $id]);
        }
        if ($level > ModuleHost::API) {
            throw new ApiException("The '{$id}' module needs a newer FluxFiles core; update FluxFiles", 501, 'core_update_required', ['module' => $id, 'module_api' => $level, 'core_api' => ModuleHost::API]);
        }
    }
}
