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
        return \FluxFiles\ModuleRegistry::license()->info();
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
        return \FluxFiles\LicenseStatus::build(\FluxFiles\ModuleRegistry::license(), $claims);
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
        return ['unavailable' => \FluxFiles\ModuleRegistry::unavailableFor(\FluxFiles\ModuleRegistry::license(), $claims)];
    }
}
