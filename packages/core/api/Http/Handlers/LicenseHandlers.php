<?php

declare(strict_types=1);

namespace FluxFiles\Http\Handlers;

use FluxFiles\ApiException;

/** The server's licence: the edition summary, the operator panel's per-module status, and the modules this server cannot serve. */
final class LicenseHandlers
{
    /**
     * License — the server's commercial edition/status (non-sensitive summary),
     * so a dashboard can show edition + expiry. Free core → {edition:'free'}.
     */
    // GET /api/fm/license
    public static function license(RouteContext $c): mixed
    {
        return $c->license->get()->info();
    }

    /**
     * The operator's licence panel: per paid module, the one step still missing (key, plan,
     * install, token). Operator-only, like /audit/verify: the `audit` permission AND an
     * unscoped token, so a tenant or an embedded end user never sees the operator's licence.
     */
    // GET /api/fm/license/status
    public static function status(RouteContext $c): mixed
    {
        $claims = $c->claims;
        if (!$claims->hasPerm('audit') || trim($claims->pathPrefix, '/') !== '') {
            throw new ApiException('Permission denied', 403, 'forbidden');
        }
        // `ui_activate` tells the UI whether to offer the key field: a host that proxies the status
        // but not the activate route (an older adapter) simply does not send it.
        return \FluxFiles\LicenseStatus::build($c->license->get(), $claims) + ['ui_activate' => self::activateAllowed($_ENV)];
    }

    /**
     * Paste a licence key in the operator panel: the web counterpart of `fluxfiles activate`
     * (without the module install, which stays a CLI step). Same gate as status(), the same
     * offline verification and store as the CLI (LicenseKeyFile::activate); the answer is the
     * edition and warnings, never the key. FLUXFILES_LICENSE_UI_ACTIVATE=false turns it off.
     */
    // POST /api/fm/license/activate
    public static function activate(RouteContext $c): mixed
    {
        $body = json_decode(file_get_contents('php://input') ?: '{}', true);
        $key = is_array($body) && is_string($body['license_key'] ?? null) ? $body['license_key'] : '';
        unset($body);
        return self::activateKey($c->claims, $_ENV, $key);
    }

    /** On unless FLUXFILES_LICENSE_UI_ACTIVATE is false (or 0/no/off). */
    public static function activateAllowed(array $env): bool
    {
        return !in_array(strtolower(trim((string) ($env['FLUXFILES_LICENSE_UI_ACTIVATE'] ?? ''))), ['0', 'false', 'no', 'off'], true);
    }

    /**
     * The gate, the opt-out, the offline verify + store, and the answer, apart from reading the
     * request so the rules are testable. The answer never contains the key. It carries no panel: this request's licence was resolved before
     * the key existed (RequestLicense is per request on purpose), so the UI asks for the status again.
     *
     * @param array<string,mixed> $env
     * @return array{edition:mixed,warnings:array<int,string>}
     */
    public static function activateKey(\FluxFiles\Claims $claims, array $env, #[\SensitiveParameter] string $key): array
    {
        if (!$claims->hasPerm('audit') || trim($claims->pathPrefix, '/') !== '') {
            throw new ApiException('Permission denied', 403, 'forbidden');
        }
        if (!self::activateAllowed($env)) {
            throw new ApiException('Licence activation from the UI is turned off on this server', 403, 'license_ui_disabled');
        }
        $res = \FluxFiles\LicenseKeyFile::activate($env, $key);
        if ($res['outcome'] !== 'activated') {
            throw new ApiException((string) $res['message'], $res['outcome'] === 'error' ? 500 : 422, 'license_' . $res['outcome']);
        }
        return [
            'edition'  => $res['edition'],
            'warnings' => $res['warnings'],
        ];
    }

    /**
     * Paid modules this token enables but this server cannot serve (not installed / not
     * licensed), so the UI hides their buttons. Embedded-safe: only claims the token
     * already carries, no edition/status/expiry (see ModuleRegistry::unavailableFor()).
     */
    // GET /api/fm/modules/unavailable
    public static function unavailableModules(RouteContext $c): mixed
    {
        $claims = $c->claims;
        return ['unavailable' => \FluxFiles\ModuleRegistry::unavailableFor($c->license->get(), $claims)];
    }
}
