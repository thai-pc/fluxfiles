<?php

declare(strict_types=1);

namespace FluxFiles\Http;

/**
 * Every `/api/fm/*` route core serves, and what each host does with it: one table for core's
 * router, the Laravel and WordPress proxies, the audit policy and the rate limits
 * (design: docs/design/ROUTE-MANIFEST-DESIGN.md).
 *
 * Core's router and both adapters' route registrations are compared with it in CI
 * (tests/unit/test-route-manifest.php and both adapter smoke tests), so a route added,
 * removed or changed in one place without the others fails the build. Since stage 2,
 * AuditPolicy names a write from it and index.php picks the dedicated rate bucket from it;
 * routing itself still lives in index.php (stage 3 moves it here).
 *
 * A row: [method, path, auth, bucket, audit, module, laravel, wordpress]
 *   auth      bearer (the main JWT) | public (no token, or the share/portal token) |
 *             media (a per-file signed query token: /img, /stream) | sso (pre-auth login)
 *   bucket    the dedicated rate-limit bucket on top of the per-token read/write one, or null
 *             (usage_refresh on /usage applies only to ?refresh=true)
 *   audit     the action the success audit log records (AuditPolicy), null for a read
 *   module    the paid module that gates the route, null for core
 *   laravel / wordpress   true when the host serves the route, else the reason it does not
 */
final class RouteManifest
{
    private const R_TUS = 'tus is core-only: it stages partial bytes in core\'s storage/tus and speaks raw tus (no JSON envelope); the embedded UI falls back to a plain upload';
    private const R_SSO = 'SSO is the standalone UI\'s own pre-auth login; a host app authenticates its users itself';
    private const R_METADATA_DB = 'MetadataExporter/Importer run on core\'s own DB connection; an adapter\'s db backend uses the framework\'s connection, with no port yet';
    private const R_LICENSE_ACTIVATE_LARAVEL = 'the Laravel proxy for the licence-key route follows in the next adapter release (it needs this route in the core it requires); the UI offers the field only when the status says so';
    private const R_LICENSE_PANEL_WP = 'the free plugin ships no paid modules and the Pro add-on has its own licence screen (ACTIVATION-UX-DESIGN.md §3)';

    /** Dedicated buckets (besides the per-token read/write limits). */
    public const BUCKETS = ['tus', 'import', 'usage_refresh', 'notify_test', 'ai_test', 'license_activate'];

    private const ROWS = [
        // method, path, auth, bucket, audit, module, laravel, wordpress
        ['POST', '/api/fm/ai-tag', 'bearer', null, 'ai_tag', null, true, true],
        ['POST', '/api/fm/ai-vision', 'bearer', null, 'ai_vision', 'ai', true, true],
        ['POST', '/api/fm/ai/test', 'bearer', 'ai_test', 'ai_test', null, true, true],
        ['GET', '/api/fm/audit', 'bearer', null, null, null, true, true],
        ['GET', '/api/fm/audit/export', 'bearer', null, null, 'audit-export', true, true],
        ['POST', '/api/fm/audit/purge', 'bearer', null, 'audit_purge', 'audit-export', true, true],
        ['GET', '/api/fm/audit/verify', 'bearer', null, null, 'audit-export', true, true],
        ['POST', '/api/fm/backup', 'bearer', null, 'backup', 'backup', true, true],
        ['POST', '/api/fm/c2pa', 'bearer', null, 'c2pa_verify', 'c2pa', true, true],
        ['POST', '/api/fm/c2pa/sign', 'bearer', null, 'c2pa_sign', 'c2pa', true, true],
        ['GET', '/api/fm/chmod', 'bearer', null, null, null, true, true],
        ['POST', '/api/fm/chmod', 'bearer', null, 'chmod', null, true, true],
        ['POST', '/api/fm/chunk/abort', 'bearer', null, 'chunk_upload', null, true, true],
        ['POST', '/api/fm/chunk/complete', 'bearer', null, 'chunk_upload', null, true, true],
        ['POST', '/api/fm/chunk/init', 'bearer', null, 'chunk_upload', null, true, true],
        ['POST', '/api/fm/chunk/presign', 'bearer', null, 'chunk_upload', null, true, true],
        ['GET', '/api/fm/compliance/scorecard', 'bearer', null, null, null, true, true],
        ['GET', '/api/fm/content', 'bearer', null, null, null, true, true],
        ['PUT', '/api/fm/content', 'bearer', null, 'content_update', null, true, true],
        ['POST', '/api/fm/copy', 'bearer', null, 'copy', null, true, true],
        ['POST', '/api/fm/crop', 'bearer', null, 'crop', null, true, true],
        ['POST', '/api/fm/cross-copy', 'bearer', null, 'cross_copy', null, true, true],
        ['POST', '/api/fm/cross-move', 'bearer', null, 'cross_move', null, true, true],
        ['DELETE', '/api/fm/delete', 'bearer', null, 'delete', null, true, true],
        ['GET', '/api/fm/disk/doctor', 'bearer', null, null, null, true, true],
        ['GET', '/api/fm/duplicates', 'bearer', 'usage_refresh', null, null, true, true],
        ['POST', '/api/fm/extract', 'bearer', null, 'extract', null, true, true],
        ['POST', '/api/fm/fixity/check', 'bearer', null, 'fixity_check', 'audit-export', true, true],
        ['POST', '/api/fm/hold', 'bearer', null, 'legal_hold_place', 'legal-hold', true, true],
        ['GET', '/api/fm/hold/list', 'bearer', null, null, 'legal-hold', true, true],
        ['POST', '/api/fm/hold/release', 'bearer', null, 'legal_hold_release', 'legal-hold', true, true],
        ['GET', '/api/fm/hold/status', 'bearer', null, null, null, true, true],
        ['GET', '/api/fm/img', 'media', null, null, null, true, true],
        ['POST', '/api/fm/import-url', 'bearer', 'import', 'url_import', null, true, true],
        ['POST', '/api/fm/intake', 'bearer', null, 'intake_create', 'intake', true, true],
        ['GET', '/api/fm/intake/analytics', 'bearer', null, null, 'intake', true, true],
        ['GET', '/api/fm/intake/info', 'public', null, null, 'intake', true, true],
        ['GET', '/api/fm/intake/list', 'bearer', null, null, 'intake', true, true],
        ['GET', '/api/fm/intake/page', 'public', null, null, 'intake', true, true],
        ['POST', '/api/fm/intake/revoke', 'bearer', null, 'intake_revoke', 'intake', true, true],
        ['POST', '/api/fm/intake/upload', 'public', null, null, 'intake', true, true],
        ['GET', '/api/fm/lang', 'public', null, null, null, true, true],
        ['GET', '/api/fm/lang/{locale}', 'public', null, null, null, true, true],
        ['GET', '/api/fm/license', 'bearer', null, null, null, true, true],
        ['POST', '/api/fm/license/activate', 'bearer', 'license_activate', 'license_activate', null, self::R_LICENSE_ACTIVATE_LARAVEL, self::R_LICENSE_PANEL_WP],
        ['GET', '/api/fm/license/status', 'bearer', null, null, null, true, self::R_LICENSE_PANEL_WP],
        ['GET', '/api/fm/list', 'bearer', null, null, null, true, true],
        ['GET', '/api/fm/meta', 'bearer', null, null, null, true, true],
        ['GET', '/api/fm/metadata', 'bearer', null, null, null, true, true],
        ['PUT', '/api/fm/metadata', 'bearer', null, 'metadata_update', null, true, true],
        ['DELETE', '/api/fm/metadata', 'bearer', null, 'metadata_update', null, true, true],
        ['GET', '/api/fm/metadata/export', 'bearer', null, null, null, self::R_METADATA_DB, self::R_METADATA_DB],
        ['POST', '/api/fm/metadata/import', 'bearer', null, 'metadata_import', null, self::R_METADATA_DB, self::R_METADATA_DB],
        ['POST', '/api/fm/mkdir', 'bearer', null, 'mkdir', null, true, true],
        ['GET', '/api/fm/modules/unavailable', 'bearer', null, null, null, true, true],
        ['POST', '/api/fm/move', 'bearer', null, 'move', null, true, true],
        ['POST', '/api/fm/notify/mute', 'bearer', null, 'notify_mute', null, true, true],
        ['POST', '/api/fm/notify/run', 'bearer', null, 'notify_run', null, true, true],
        ['POST', '/api/fm/notify/test', 'bearer', 'notify_test', 'notify_test', null, true, true],
        ['POST', '/api/fm/ocr', 'bearer', null, 'ocr', 'ocr', true, true],
        ['POST', '/api/fm/optimize', 'bearer', null, 'optimize', null, true, true],
        ['POST', '/api/fm/presign', 'bearer', null, 'presign', null, true, true],
        ['GET', '/api/fm/quota', 'bearer', null, null, null, true, true],
        ['POST', '/api/fm/rename', 'bearer', null, 'rename', null, true, true],
        ['POST', '/api/fm/retention/run', 'bearer', null, 'retention_run', 'legal-hold', true, true],
        ['GET', '/api/fm/search', 'bearer', null, null, null, true, true],
        ['GET', '/api/fm/search-folders', 'bearer', null, null, null, true, true],
        ['POST', '/api/fm/share', 'bearer', null, 'share_create', 'share', true, true],
        ['GET', '/api/fm/share/analytics', 'bearer', null, null, 'share', true, true],
        ['GET', '/api/fm/share/file', 'public', null, null, 'share', true, true],
        ['GET', '/api/fm/share/info', 'public', null, null, 'share', true, true],
        ['GET', '/api/fm/share/list', 'bearer', null, null, 'share', true, true],
        ['GET', '/api/fm/share/page', 'public', null, null, 'share', true, true],
        ['POST', '/api/fm/share/revoke', 'bearer', null, 'share_revoke', 'share', true, true],
        ['POST', '/api/fm/share/unlock', 'public', null, null, 'share', true, true],
        ['GET', '/api/fm/sso/callback', 'sso', null, null, 'sso', self::R_SSO, self::R_SSO],
        ['POST', '/api/fm/sso/exchange', 'sso', null, null, 'sso', self::R_SSO, self::R_SSO],
        ['GET', '/api/fm/sso/login', 'sso', null, null, 'sso', self::R_SSO, self::R_SSO],
        ['GET', '/api/fm/stream', 'media', null, null, null, true, true],
        ['POST', '/api/fm/trash', 'bearer', null, 'trash', null, true, true],
        ['POST', '/api/fm/trash/empty', 'bearer', null, 'empty_trash', null, true, true],
        ['GET', '/api/fm/trash/list', 'bearer', null, null, null, true, true],
        ['POST', '/api/fm/trash/purge', 'bearer', null, 'purge', null, true, true],
        ['POST', '/api/fm/trash/restore', 'bearer', null, 'restore', null, true, true],
        ['POST', '/api/fm/tus', 'bearer', null, null, null, self::R_TUS, self::R_TUS],
        ['HEAD', '/api/fm/tus/{id}', 'bearer', 'tus', null, null, self::R_TUS, self::R_TUS],
        ['PATCH', '/api/fm/tus/{id}', 'bearer', 'tus', 'upload', null, self::R_TUS, self::R_TUS],
        ['DELETE', '/api/fm/tus/{id}', 'bearer', null, null, null, self::R_TUS, self::R_TUS],
        ['POST', '/api/fm/upload', 'bearer', null, 'upload', null, true, true],
        ['GET', '/api/fm/usage', 'bearer', 'usage_refresh', null, null, true, true],
        ['GET', '/api/fm/versions', 'bearer', null, null, 'versioning', true, true],
        ['POST', '/api/fm/versions/restore', 'bearer', null, 'version_restore', 'versioning', true, true],
        ['POST', '/api/fm/virus/scan', 'bearer', null, 'virus_scan', 'virus', true, true],
        ['POST', '/api/fm/watermark', 'bearer', null, 'watermark', null, true, true],
        ['POST', '/api/fm/watermark/remove', 'bearer', null, 'watermark_remove', null, true, true],
        ['POST', '/api/fm/webhooks/test', 'bearer', null, 'webhook_test', 'webhooks', true, true],
        ['POST', '/api/fm/zip', 'bearer', null, 'zip_download', null, true, true],
    ];

    /** @return list<Route> */
    public static function all(): array
    {
        $multi = [];
        foreach (self::ROWS as $r) {
            $multi[$r[1]] = ($multi[$r[1]] ?? 0) + 1;
        }
        $out = [];
        foreach (self::ROWS as [$method, $path, $auth, $bucket, $audit, $module, $laravel, $wordpress]) {
            $out[] = new Route($method, $path, self::op($method, $path, $multi[$path] > 1), $auth, $bucket, $audit, $module,
                ['core' => true, 'laravel' => $laravel, 'wordpress' => $wordpress]);
        }
        return $out;
    }

    public static function find(string $method, string $path): ?Route
    {
        foreach (self::all() as $route) {
            if ($route->method === $method && $route->path === $path) {
                return $route;
            }
        }
        return null;
    }

    /**
     * The audit action of a route, by exact path (and method when given); null when the path
     * is not a route or the route records nothing. Without a method, the path's mutating rows
     * must agree (they do: PUT and DELETE /metadata are both metadata_update).
     */
    public static function auditAction(string $path, ?string $method = null): ?string
    {
        foreach (self::ROWS as $r) {
            if ($r[1] === $path && $r[4] !== null && ($method === null || $r[0] === $method)) {
                return $r[4];
            }
        }
        return null;
    }

    /**
     * The dedicated rate bucket of a request, or null. `usage_refresh` on GET /usage applies
     * only to a forced recompute (?refresh=true); a plain /usage read is served from the cache.
     *
     * @param array<string,mixed> $query the query string
     */
    public static function bucket(string $method, string $path, array $query = []): ?string
    {
        if (str_starts_with($path, '/api/fm/tus/')) {
            $path = '/api/fm/tus/{id}';
        }
        foreach (self::ROWS as $r) {
            if ($r[0] === $method && $r[1] === $path) {
                if ($r[3] === 'usage_refresh' && $path === '/api/fm/usage' && ($query['refresh'] ?? '') !== 'true') {
                    return null;
                }
                return $r[3];
            }
        }
        return null;
    }

    /** A stable handler id: the path after /api/fm/ in dots ('trash.restore', 'lang.locale'), plus the method when a path has several. */
    private static function op(string $method, string $path, bool $multi): string
    {
        // '/lang/{locale}' → 'lang.locale': a parameter keeps its name, so it never collides with the bare path.
        $op = str_replace(['/', '-'], ['.', '_'], (string) preg_replace('#/\{([a-z_]+)\}#', '/$1', substr($path, strlen('/api/fm/'))));
        return $multi ? $op . '.' . strtolower($method) : $op;
    }
}
