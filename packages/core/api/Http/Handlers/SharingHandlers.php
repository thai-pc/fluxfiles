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
        $body = json_decode(file_get_contents('php://input') ?: '{}', true) ?: [];
        $res = ModuleDispatch::call($c, 'share', \FluxFiles\Module\ShareProvider::class, 'createShare',
            static fn ($m, $host) => $m->createShareWithHost($host, $body),
            static fn ($m) => $m->createShare($c->fm, $c->diskManager, $c->claims, (string) ($_ENV['FLUXFILES_SECRET'] ?? ''), $body));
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
        $disk = ff_str_param($_GET, 'disk', 'local');
        return ModuleDispatch::call($c, 'share', \FluxFiles\Module\ShareProvider::class, 'listShares',
            static fn ($m, $host) => $m->listSharesWithHost($host, $disk),
            static fn ($m) => $m->listShares($c->diskManager, $c->claims, $disk));
    }

    // POST /api/fm/share/revoke
    public static function shareRevoke(RouteContext $c): mixed
    {
        $body = json_decode(file_get_contents('php://input') ?: '{}', true) ?: [];
        $disk = (string) ($body['disk'] ?? 'local');
        $jti = (string) ($body['jti'] ?? '');
        return ModuleDispatch::call($c, 'share', \FluxFiles\Module\ShareProvider::class, 'revokeShare',
            static fn ($m, $host) => $m->revokeShareWithHost($host, $disk, $jti),
            static fn ($m) => $m->revokeShare($c->diskManager, $c->claims, $disk, $jti));
    }

    /**
     * Share analytics — per-event view/download/unlock_fail log, opt-in via
     * share_analytics (baked into the share record at create time). Same 3-layer
     * gate; owner_only enforced inside analytics() like revokeShare().
     */
    // GET /api/fm/share/analytics
    public static function shareAnalytics(RouteContext $c): mixed
    {
        $disk = ff_str_param($_GET, 'disk', 'local');
        $jti = ff_str_param($_GET, 'jti');
        $limit = max(1, min(500, (int) ($_GET['limit'] ?? 100)));
        $offset = max(0, (int) ($_GET['offset'] ?? 0));
        $event = isset($_GET['event']) && $_GET['event'] !== '' ? ff_str_param($_GET, 'event') : null;
        return ModuleDispatch::call($c, 'share', \FluxFiles\Module\ShareProvider::class, 'analytics',
            static fn ($m, $host) => $m->analyticsWithHost($host, $disk, $jti, $limit, $offset, $event),
            static fn ($m) => $m->analytics($c->diskManager, $c->claims, $disk, $jti, $limit, $offset, $event));
    }

    /**
     * Intake / Upload Portals — operator create + manage (public info/upload are
     * handled before auth). Same 3-layer gate (501/402/403).
     */
    // POST /api/fm/intake
    public static function intake(RouteContext $c): mixed
    {
        $claims = $c->claims;
        $auditLog = $c->auditLog;
        $body = json_decode(file_get_contents('php://input') ?: '{}', true) ?: [];
        // `request.send_now` mails the portal link to the client from inside the create, so it
        // needs the transport + an audit line; an installed pre-requests module ignores both.
        $intakeAudit = static function (string $disk, string $key, string $detail) use ($auditLog, $claims): void {
            try {
                $auditLog->log($claims->userId, 'notify_sent', $disk, $key, null, null, $detail);
            } catch (\Throwable $ignored) {
            }
        };
        // Built lazily: nothing may run before the module gate (fromEnv() can log).
        $mailer = is_array($body['request'] ?? null) && !empty($body['request']['send_now']) ? static fn () => \FluxFiles\Mail\MailTransportFactory::fromEnv() : null;
        $res = ModuleDispatch::call($c, 'intake', \FluxFiles\Module\IntakeProvider::class, 'createPortal',
            static fn ($m, $host) => $m->createPortalWithHost($host, $body),
            static fn ($m, $transport) => $m->createPortal($c->fm, $c->diskManager, $claims, (string) ($_ENV['FLUXFILES_SECRET'] ?? ''), $body, $transport, $intakeAudit),
            $mailer);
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
        $disk = ff_str_param($_GET, 'disk', 'local');
        return ModuleDispatch::call($c, 'intake', \FluxFiles\Module\IntakeProvider::class, 'listPortals',
            static fn ($m, $host) => $m->listPortalsWithHost($host, $disk),
            static fn ($m) => $m->listPortals($c->diskManager, $c->claims, $disk));
    }

    // POST /api/fm/intake/revoke
    public static function intakeRevoke(RouteContext $c): mixed
    {
        $body = json_decode(file_get_contents('php://input') ?: '{}', true) ?: [];
        $disk = (string) ($body['disk'] ?? 'local');
        $jti = (string) ($body['jti'] ?? '');
        return ModuleDispatch::call($c, 'intake', \FluxFiles\Module\IntakeProvider::class, 'revokePortal',
            static fn ($m, $host) => $m->revokePortalWithHost($host, $disk, $jti),
            static fn ($m) => $m->revokePortal($c->diskManager, $c->claims, $disk, $jti));
    }

    /**
     * Intake analytics — per-event received/rejected log, opt-in via intake_analytics
     * (baked into the portal record at create time). Same 3-layer gate; owner_only
     * enforced inside analytics() like revokePortal().
     */
    // GET /api/fm/intake/analytics
    public static function intakeAnalytics(RouteContext $c): mixed
    {
        $disk = ff_str_param($_GET, 'disk', 'local');
        $jti = ff_str_param($_GET, 'jti');
        $limit = max(1, min(500, (int) ($_GET['limit'] ?? 100)));
        $offset = max(0, (int) ($_GET['offset'] ?? 0));
        $event = isset($_GET['event']) && $_GET['event'] !== '' ? ff_str_param($_GET, 'event') : null;
        return ModuleDispatch::call($c, 'intake', \FluxFiles\Module\IntakeProvider::class, 'analytics',
            static fn ($m, $host) => $m->analyticsWithHost($host, $disk, $jti, $limit, $offset, $event),
            static fn ($m) => $m->analytics($c->diskManager, $c->claims, $disk, $jti, $limit, $offset, $event));
    }
}
