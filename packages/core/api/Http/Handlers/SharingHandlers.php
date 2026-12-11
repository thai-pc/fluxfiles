<?php

declare(strict_types=1);

namespace FluxFiles\Http\Handlers;

/** Share links and intake portals, operator side: create, list, revoke, analytics. Gated by the share / intake modules. */
final class SharingHandlers
{
    /**
     * ── Other paid modules — same 3-layer gate (501/402/403). Free core ships none
     * of these packages → class_exists false → 501 module_not_installed. ───────────
     */
    // POST /api/fm/share
    public static function share(RouteContext $c): mixed
    {
        $fm = $c->fm;
        $diskManager = $c->diskManager;
        $claims = $c->claims;
        $module = \FluxFiles\ModuleRegistry::require('share', \FluxFiles\ModuleRegistry::license(), $claims);
        $body = json_decode(file_get_contents('php://input') ?: '{}', true) ?: [];
        $res = $module->createShare($fm, $diskManager, $claims, (string) ($_ENV['FLUXFILES_SECRET'] ?? ''), $body);
        // The recipient URL. The module builds it from `share_base_url` when the
        // token carries one; otherwise fall back to this request's origin + the
        // core landing page. The token is returned ONCE and never stored — a listed
        // share can only be revoked, not re-linked (same posture as an API key).
        if (empty($res['url']) && !empty($res['token'])) {
            $res['url'] = ff_public_link_url('share.html', (string) $res['token']);
        }
        return $res;
    }

    /**
     * Share list/revoke — revocation is the only kill switch for a link that is
     * genuinely public, so it ships with the landing. Same 3-layer gate.
     */
    // GET /api/fm/share/list
    public static function shareList(RouteContext $c): mixed
    {
        $diskManager = $c->diskManager;
        $claims = $c->claims;
        $module = \FluxFiles\ModuleRegistry::require('share', \FluxFiles\ModuleRegistry::license(), $claims);
        return $module->listShares($diskManager, $claims, ff_str_param($_GET, 'disk', 'local'));
    }

    // POST /api/fm/share/revoke
    public static function shareRevoke(RouteContext $c): mixed
    {
        $diskManager = $c->diskManager;
        $claims = $c->claims;
        $module = \FluxFiles\ModuleRegistry::require('share', \FluxFiles\ModuleRegistry::license(), $claims);
        $body = json_decode(file_get_contents('php://input') ?: '{}', true) ?: [];
        return $module->revokeShare($diskManager, $claims, (string) ($body['disk'] ?? 'local'), (string) ($body['jti'] ?? ''));
    }

    /**
     * Share analytics — per-event view/download/unlock_fail log, opt-in via
     * share_analytics (baked into the share record at create time). Same 3-layer
     * gate; owner_only enforced inside analytics() like revokeShare().
     */
    // GET /api/fm/share/analytics
    public static function shareAnalytics(RouteContext $c): mixed
    {
        $diskManager = $c->diskManager;
        $claims = $c->claims;
        $module = \FluxFiles\ModuleRegistry::require('share', \FluxFiles\ModuleRegistry::license(), $claims);
        return $module->analytics(
            $diskManager,
            $claims,
            ff_str_param($_GET, 'disk', 'local'),
            ff_str_param($_GET, 'jti'),
            max(1, min(500, (int) ($_GET['limit'] ?? 100))),
            max(0, (int) ($_GET['offset'] ?? 0)),
            isset($_GET['event']) && $_GET['event'] !== '' ? ff_str_param($_GET, 'event') : null
        );
    }

    /**
     * Intake / Upload Portals — operator create + manage (public info/upload are
     * handled before auth). Same 3-layer gate (501/402/403).
     */
    // POST /api/fm/intake
    public static function intake(RouteContext $c): mixed
    {
        $fm = $c->fm;
        $diskManager = $c->diskManager;
        $claims = $c->claims;
        $auditLog = $c->auditLog;
        $module = \FluxFiles\ModuleRegistry::require('intake', \FluxFiles\ModuleRegistry::license(), $claims);
        $body = json_decode(file_get_contents('php://input') ?: '{}', true) ?: [];
        // `request.send_now` mails the portal link to the client from inside the create, so it
        // needs the transport + an audit line; an installed pre-requests module ignores both.
        $intakeAudit = static function (string $disk, string $key, string $detail) use ($auditLog, $claims): void {
            try {
                $auditLog->log($claims->userId, 'notify_sent', $disk, $key, null, null, $detail);
            } catch (\Throwable $ignored) {
            }
        };
        $res = $module->createPortal($fm, $diskManager, $claims, (string) ($_ENV['FLUXFILES_SECRET'] ?? ''), $body,
            is_array($body['request'] ?? null) && !empty($body['request']['send_now']) ? \FluxFiles\Mail\MailTransportFactory::fromEnv() : null, $intakeAudit);
        // The recipient URL, exactly like Share above: the module builds it from
        // `intake_base_url` when the token carries one; otherwise fall back to this
        // request's origin + the core landing page. The token is returned ONCE and
        // never stored — a listed portal can only be revoked, not re-linked.
        if (empty($res['url']) && !empty($res['token'])) {
            $res['url'] = ff_public_link_url('intake.html', (string) $res['token']);
        }
        return $res;
    }

    // GET /api/fm/intake/list
    public static function intakeList(RouteContext $c): mixed
    {
        $diskManager = $c->diskManager;
        $claims = $c->claims;
        $module = \FluxFiles\ModuleRegistry::require('intake', \FluxFiles\ModuleRegistry::license(), $claims);
        return $module->listPortals($diskManager, $claims, ff_str_param($_GET, 'disk', 'local'));
    }

    // POST /api/fm/intake/revoke
    public static function intakeRevoke(RouteContext $c): mixed
    {
        $diskManager = $c->diskManager;
        $claims = $c->claims;
        $module = \FluxFiles\ModuleRegistry::require('intake', \FluxFiles\ModuleRegistry::license(), $claims);
        $body = json_decode(file_get_contents('php://input') ?: '{}', true) ?: [];
        return $module->revokePortal($diskManager, $claims, (string) ($body['disk'] ?? 'local'), (string) ($body['jti'] ?? ''));
    }

    /**
     * Intake analytics — per-event received/rejected log, opt-in via intake_analytics
     * (baked into the portal record at create time). Same 3-layer gate; owner_only
     * enforced inside analytics() like revokePortal().
     */
    // GET /api/fm/intake/analytics
    public static function intakeAnalytics(RouteContext $c): mixed
    {
        $diskManager = $c->diskManager;
        $claims = $c->claims;
        $module = \FluxFiles\ModuleRegistry::require('intake', \FluxFiles\ModuleRegistry::license(), $claims);
        return $module->analytics(
            $diskManager,
            $claims,
            ff_str_param($_GET, 'disk', 'local'),
            ff_str_param($_GET, 'jti'),
            max(1, min(500, (int) ($_GET['limit'] ?? 100))),
            max(0, (int) ($_GET['offset'] ?? 0)),
            isset($_GET['event']) && $_GET['event'] !== '' ? ff_str_param($_GET, 'event') : null
        );
    }
}
