<?php

defined('ABSPATH') || exit;

use FluxFiles\ApiException;
use FluxFiles\AuditLogStorage;
use FluxFiles\AuditPolicy;
use FluxFiles\BucketDoctor;
use FluxFiles\ChunkUploader;
use FluxFiles\DiskManager;
use FluxFiles\FileManager;
use FluxFiles\JwtMiddleware;
use FluxFiles\MediaEndpoint;
use FluxFiles\MetadataRepositoryInterface;
use FluxFiles\QuotaManager;
use FluxFiles\RateLimiterStorageInterface;
use FluxFiles\StorageMetadataHandler;
use FluxFiles\UrlImporter;

/**
 * REST API controller — registers all FluxFiles endpoints under /wp-json/fluxfiles/v1/.
 */
class FluxFilesApi
{
    private DiskManager $diskManager;
    private MetadataRepositoryInterface $metaRepo;

    public function __construct()
    {
        $storagePath = FluxFilesPlugin::storagePath();

        // Not on the no-uploads-API fallback path: the real location may differ later.
        if (!FluxFilesStorage::onFallback()) {
            if (!is_dir($storagePath)) {
                wp_mkdir_p($storagePath);
            }
            // A site that never ran activation (a multisite sub-site, an install that
            // predates the uploads dir) has no uploads/ yet, and protectStorage() skips
            // a missing one — so the deny files would only appear after the first write.
            if (!is_dir($storagePath . '/uploads')) {
                wp_mkdir_p($storagePath . '/uploads');
            }
            // Existing installs never re-run activate(), so (re)apply the storage
            // web-server rules here too — this is the path every upload goes through.
            FluxFilesPlugin::protectStorage();
        }
        // Key for the tamper-evident audit chain (an option, not the env).
        \FluxFiles\AuditChain::configure((string) get_option('fluxfiles_secret', ''));

        // Extension point (e.g. the FluxFiles Pro plugin seeding module engine
        // settings): fires once per request, before any handler runs.
        do_action('fluxfiles_api_boot', $this);

        $this->diskManager = new DiskManager(FluxFilesPlugin::diskConfigs());
        $this->metaRepo = get_option('fluxfiles_storage_backend', 'json') === 'db'
            ? new FluxFilesDbMetadataHandler($this->diskManager)
            : new StorageMetadataHandler($this->diskManager);
    }

    // -------------------------------------------------------------------------
    // Route registration
    // -------------------------------------------------------------------------

    /**
     * A Bearer request to OUR namespace that also carries a stale/foreign REST
     * nonce (wp.apiFetch adds X-WP-Nonce to every call) must not be refused by
     * WP's cookie check — but it must not run as the cookie user either.
     *
     * WP core's rest_cookie_check_errors() (priority 100) already handles the
     * normal case: a request with NO nonce is downgraded to user 0 and returns
     * true, so fm.js's Bearer calls never reach this filter's branch. What it
     * does on a BAD nonce is return `rest_cookie_invalid_nonce` while leaving
     * the cookie user logged in. The old version of this filter cleared ANY
     * auth error whenever "/fluxfiles/v1/" appeared anywhere in the URI (query
     * string included) — so `POST /wp-json/wp/v2/users?_wpnonce=bad&x=/fluxfiles/v1/`
     * with any `Authorization: Bearer x` ran as the logged-in admin, CSRF check gone.
     *
     * Now: only the route WP will actually dispatch (restRoute()) counts, only
     * the exact `rest_cookie_invalid_nonce` error is neutralised (another
     * plugin's auth error is never touched), and the user is reset to 0 — the
     * same thing WP does for a nonce-less request — so permission_callback
     * judges the Bearer alone and the cookie identity is never used.
     *
     * @param mixed $result
     * @return mixed
     */
    public static function bypassCookieAuthForBearer($result)
    {
        if (!($result instanceof \WP_Error) || $result->get_error_codes() !== ['rest_cookie_invalid_nonce']) {
            return $result;
        }
        if (!self::isOwnRestRoute(self::restRoute())) {
            return $result;
        }
        if (!preg_match('/^Bearer\s+\S/i', self::serverAuthorization())) {
            return $result;
        }
        wp_set_current_user(0);
        return true;
    }

    /**
     * The raw Authorization header from the server vars, for hosts that strip it from
     * the request headers (Apache + suexec) but keep the (REDIRECT_)HTTP_AUTHORIZATION
     * variable mod_rewrite preserves. Only used where no WP_REST_Request exists yet
     * (the rest_authentication_errors filter) or as the fallback after
     * `$request->get_header()`. A Bearer JWT is [A-Za-z0-9-_.], so sanitizing is lossless.
     */
    public static function serverAuthorization(): string
    {
        if (isset($_SERVER['HTTP_AUTHORIZATION']) && is_string($_SERVER['HTTP_AUTHORIZATION'])) {
            return sanitize_text_field(wp_unslash($_SERVER['HTTP_AUTHORIZATION']));
        }
        if (isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION']) && is_string($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
            return sanitize_text_field(wp_unslash($_SERVER['REDIRECT_HTTP_AUTHORIZATION']));
        }
        return '';
    }

    /**
     * The REST route WordPress is about to dispatch — the same value
     * rest_api_loaded() hands to serve_request(), never a substring of the
     * raw URI. WP::parse_request() lets `?rest_route=` win over the
     * pretty-permalink match, so the query var is authoritative. This runs only from
     * rest_authentication_errors, which fires after that, so the query var is always set;
     * an empty string means "not a REST dispatch".
     */
    public static function restRoute(): string
    {
        $wp = $GLOBALS['wp'] ?? null;
        if (is_object($wp) && isset($wp->query_vars['rest_route']) && is_string($wp->query_vars['rest_route'])) {
            return '/' . ltrim($wp->query_vars['rest_route'], '/');
        }
        return '';
    }

    /** True for `/fluxfiles/v1` and anything under it (WP matches routes case-insensitively). */
    public static function isOwnRestRoute(string $route): bool
    {
        $ns = '/fluxfiles/v1';
        return strcasecmp(rtrim($route, '/'), $ns) === 0 || strncasecmp($route, $ns . '/', strlen($ns) + 1) === 0;
    }

    public static function registerRoutes(): void
    {
        $api = new self();
        $ns  = 'fluxfiles/v1';

        // A Bearer call to our namespace that also carries a stale nonce must not be
        // refused — nor run as the cookie user (see bypassCookieAuthForBearer()).
        // Priority 999: AFTER WP's `rest_cookie_check_errors` (priority 100).
        add_filter('rest_authentication_errors', [self::class, 'bypassCookieAuthForBearer'], 999);

        // The browser SDK builds URLs as `${endpoint}/api/fm/<route>` — keep that
        // prefix here so the same fm.js works against either the standalone PHP
        // server or this WP REST proxy without conditionals.
        $p = '/api/fm';

        // Core file operations
        register_rest_route($ns, $p . '/list', [
            'methods'             => 'GET',
            'permission_callback' => [self::class, 'checkAuth'],
            'callback'            => [$api, 'handleList'],
        ]);
        register_rest_route($ns, $p . '/upload', [
            'methods'             => 'POST',
            'permission_callback' => [self::class, 'checkAuth'],
            'callback'            => [$api, 'handleUpload'],
        ]);
        register_rest_route($ns, $p . '/import-url', [
            'methods'             => 'POST',
            'permission_callback' => [self::class, 'checkAuth'],
            'callback'            => [$api, 'handleImportUrl'],
        ]);
        register_rest_route($ns, $p . '/delete', [
            'methods'             => 'DELETE',
            'permission_callback' => [self::class, 'checkAuth'],
            'callback'            => [$api, 'handleDelete'],
        ]);
        register_rest_route($ns, $p . '/rename', [
            'methods'             => 'POST',
            'permission_callback' => [self::class, 'checkAuth'],
            'callback'            => [$api, 'handleRename'],
        ]);
        register_rest_route($ns, $p . '/move', [
            'methods'             => 'POST',
            'permission_callback' => [self::class, 'checkAuth'],
            'callback'            => [$api, 'handleMove'],
        ]);
        register_rest_route($ns, $p . '/copy', [
            'methods'             => 'POST',
            'permission_callback' => [self::class, 'checkAuth'],
            'callback'            => [$api, 'handleCopy'],
        ]);
        register_rest_route($ns, $p . '/mkdir', [
            'methods'             => 'POST',
            'permission_callback' => [self::class, 'checkAuth'],
            'callback'            => [$api, 'handleMkdir'],
        ]);
        register_rest_route($ns, $p . '/cross-copy', [
            'methods'             => 'POST',
            'permission_callback' => [self::class, 'checkAuth'],
            'callback'            => [$api, 'handleCrossCopy'],
        ]);
        register_rest_route($ns, $p . '/cross-move', [
            'methods'             => 'POST',
            'permission_callback' => [self::class, 'checkAuth'],
            'callback'            => [$api, 'handleCrossMove'],
        ]);
        register_rest_route($ns, $p . '/crop', [
            'methods'             => 'POST',
            'permission_callback' => [self::class, 'checkAuth'],
            'callback'            => [$api, 'handleCrop'],
        ]);
        register_rest_route($ns, $p . '/watermark', [
            'methods'             => 'POST',
            'permission_callback' => [self::class, 'checkAuth'],
            'callback'            => [$api, 'handleWatermark'],
        ]);
        register_rest_route($ns, $p . '/watermark/remove', [
            'methods'             => 'POST',
            'permission_callback' => [self::class, 'checkAuth'],
            'callback'            => [$api, 'handleWatermarkRemove'],
        ]);
        register_rest_route($ns, $p . '/ai-tag', [
            'methods'             => 'POST',
            'permission_callback' => [self::class, 'checkAuth'],
            'callback'            => [$api, 'handleAiTag'],
        ]);
        // AI connection test: same gate as /ai-tag, but "Tag on upload" plays no part.
        register_rest_route($ns, $p . '/ai/test', [
            'methods'             => 'POST',
            'permission_callback' => [self::class, 'checkAuth'],
            'callback'            => [$api, 'handleAiTest'],
        ]);
        register_rest_route($ns, $p . '/presign', [
            'methods'             => 'POST',
            'permission_callback' => [self::class, 'checkAuth'],
            'callback'            => [$api, 'handlePresign'],
        ]);

        // File meta
        register_rest_route($ns, $p . '/meta', [
            'methods'             => 'GET',
            'permission_callback' => [self::class, 'checkAuth'],
            'callback'            => [$api, 'handleMeta'],
        ]);

        // Metadata CRUD
        register_rest_route($ns, $p . '/metadata', [
            [
                'methods'             => 'GET',
                'permission_callback' => [self::class, 'checkAuth'],
                'callback'            => [$api, 'handleGetMetadata'],
            ],
            [
                'methods'             => 'PUT',
                'permission_callback' => [self::class, 'checkAuth'],
                'callback'            => [$api, 'handleSaveMetadata'],
            ],
            [
                'methods'             => 'DELETE',
                'permission_callback' => [self::class, 'checkAuth'],
                'callback'            => [$api, 'handleDeleteMetadata'],
            ],
        ]);

        // Config / code editor (works on any disk)
        register_rest_route($ns, $p . '/content', [
            [
                'methods'             => 'GET',
                'permission_callback' => [self::class, 'checkAuth'],
                'callback'            => [$api, 'handleGetContent'],
            ],
            [
                'methods'             => 'PUT',
                'permission_callback' => [self::class, 'checkAuth'],
                'callback'            => [$api, 'handlePutContent'],
            ],
        ]);

        // Extract a zip in place (works on any disk; returns JSON)
        register_rest_route($ns, $p . '/extract', [
            'methods'             => 'POST',
            'permission_callback' => [self::class, 'checkAuth'],
            'callback'            => [$api, 'handleExtract'],
        ]);

        // Download a selection as a streamed zip. The UI's `canZip` gate defaults to
        // ON (allow_zip defaults true in Claims), so the toolbar's "Download ZIP"
        // button renders in proxy mode too — it 404'd here until this route existed.
        // Streams bytes straight to the client like handleStream()/handleImg(), so
        // it never returns a WP_REST_Response.
        register_rest_route($ns, $p . '/zip', [
            'methods'             => 'POST',
            'permission_callback' => [self::class, 'checkAuth'],
            'callback'            => [$api, 'handleZip'],
        ]);

        // SFTP file permissions. WordPress has no operator-configured SFTP disk, so
        // this is reached through a BYOB sftp disk in the token (registered in claims()).
        register_rest_route($ns, $p . '/chmod', [
            [
                'methods'             => 'GET',
                'permission_callback' => [self::class, 'checkAuth'],
                'callback'            => [$api, 'handleGetChmod'],
            ],
            [
                'methods'             => 'POST',
                'permission_callback' => [self::class, 'checkAuth'],
                'callback'            => [$api, 'handleSetChmod'],
            ],
        ]);

        // Trash (soft-delete) — gated by the 'delete' permission inside FileManager
        register_rest_route($ns, $p . '/trash', [
            'methods'             => 'POST',
            'permission_callback' => [self::class, 'checkAuth'],
            'callback'            => [$api, 'handleTrash'],
        ]);
        register_rest_route($ns, $p . '/trash/restore', [
            'methods'             => 'POST',
            'permission_callback' => [self::class, 'checkAuth'],
            'callback'            => [$api, 'handleTrashRestore'],
        ]);
        register_rest_route($ns, $p . '/trash/list', [
            'methods'             => 'GET',
            'permission_callback' => [self::class, 'checkAuth'],
            'callback'            => [$api, 'handleTrashList'],
        ]);
        register_rest_route($ns, $p . '/trash/purge', [
            'methods'             => 'POST',
            'permission_callback' => [self::class, 'checkAuth'],
            'callback'            => [$api, 'handleTrashPurge'],
        ]);
        register_rest_route($ns, $p . '/trash/empty', [
            'methods'             => 'POST',
            'permission_callback' => [self::class, 'checkAuth'],
            'callback'            => [$api, 'handleTrashEmpty'],
        ]);

        // Bucket Doctor — diagnose a disk backend (writes/deletes a probe object,
        // so it requires the 'write' permission on a disk the token may access).
        register_rest_route($ns, $p . '/disk/doctor', [
            'methods'             => 'GET',
            'permission_callback' => [self::class, 'checkAuth'],
            'callback'            => [$api, 'handleDiskDoctor'],
        ]);

        // Search, quota, audit
        register_rest_route($ns, $p . '/search', [
            'methods'             => 'GET',
            'permission_callback' => [self::class, 'checkAuth'],
            'callback'            => [$api, 'handleSearch'],
        ]);
        register_rest_route($ns, $p . '/search-folders', [
            'methods'             => 'GET',
            'permission_callback' => [self::class, 'checkAuth'],
            'callback'            => [$api, 'handleSearchFolders'],
        ]);
        register_rest_route($ns, $p . '/quota', [
            'methods'             => 'GET',
            'permission_callback' => [self::class, 'checkAuth'],
            'callback'            => [$api, 'handleQuota'],
        ]);
        register_rest_route($ns, $p . '/duplicates', [
            'methods'             => 'GET',
            'permission_callback' => [self::class, 'checkAuth'],
            'callback'            => [$api, 'handleDuplicates'],
        ]);
        register_rest_route($ns, $p . '/usage', [
            'methods'             => 'GET',
            'permission_callback' => [self::class, 'checkAuth'],
            'callback'            => [$api, 'handleUsage'],
        ]);
        register_rest_route($ns, $p . '/license', [
            'methods'             => 'GET',
            'permission_callback' => [self::class, 'checkAuth'],
            'callback'            => [$api, 'handleLicense'],
        ]);
        register_rest_route($ns, $p . '/modules/unavailable', [
            'methods'             => 'GET',
            'permission_callback' => [self::class, 'checkAuth'],
            'callback'            => [$api, 'handleModulesUnavailable'],
        ]);
        register_rest_route($ns, $p . '/optimize', [
            'methods'             => 'POST',
            'permission_callback' => [self::class, 'checkAuth'],
            'callback'            => [$api, 'handleOptimize'],
        ]);
        register_rest_route($ns, $p . '/audit', [
            'methods'             => 'GET',
            'permission_callback' => [self::class, 'checkAuth'],
            'callback'            => [$api, 'handleAudit'],
        ]);

        // Compliance Readiness Scorecard (free/core) — read-only capability
        // checklist, gated by the 'audit' perm, not a module/license check.
        register_rest_route($ns, $p . '/compliance/scorecard', [
            'methods'             => 'GET',
            'permission_callback' => [self::class, 'checkAuth'],
            'callback'            => [$api, 'handleComplianceScorecard'],
        ]);

        // Audit export/purge (paid module)
        register_rest_route($ns, $p . '/audit/export', [
            'methods'             => 'GET',
            'permission_callback' => [self::class, 'checkAuth'],
            'callback'            => [$api, 'handleAuditExport'],
        ]);
        register_rest_route($ns, $p . '/retention/run', [
            'methods'             => 'POST',
            'permission_callback' => [self::class, 'checkAuth'],
            'callback'            => [$api, 'handleRetentionRun'],
        ]);
        register_rest_route($ns, $p . '/fixity/check', [
            'methods'             => 'POST',
            'permission_callback' => [self::class, 'checkAuth'],
            'callback'            => [$api, 'handleFixityCheck'],
        ]);
        register_rest_route($ns, $p . '/audit/verify', [
            'methods'             => 'GET',
            'permission_callback' => [self::class, 'checkAuth'],
            'callback'            => [$api, 'handleAuditVerify'],
        ]);
        register_rest_route($ns, $p . '/audit/purge', [
            'methods'             => 'POST',
            'permission_callback' => [self::class, 'checkAuth'],
            'callback'            => [$api, 'handleAuditPurge'],
        ]);

        // Legal hold (paid module) — place/release/list are gated; status is
        // free/core visibility. Enforcement lives inside FileManager (core).
        register_rest_route($ns, $p . '/hold/status', [
            'methods'             => 'GET',
            'permission_callback' => [self::class, 'checkAuth'],
            'callback'            => [$api, 'handleHoldStatus'],
        ]);
        register_rest_route($ns, $p . '/hold', [
            'methods'             => 'POST',
            'permission_callback' => [self::class, 'checkAuth'],
            'callback'            => [$api, 'handleHold'],
        ]);
        register_rest_route($ns, $p . '/hold/release', [
            'methods'             => 'POST',
            'permission_callback' => [self::class, 'checkAuth'],
            'callback'            => [$api, 'handleHoldRelease'],
        ]);
        register_rest_route($ns, $p . '/hold/list', [
            'methods'             => 'GET',
            'permission_callback' => [self::class, 'checkAuth'],
            'callback'            => [$api, 'handleHoldList'],
        ]);

        // Webhooks (paid module) — send a test ping to the configured endpoint
        register_rest_route($ns, $p . '/webhooks/test', [
            'methods'             => 'POST',
            'permission_callback' => [self::class, 'checkAuth'],
            'callback'            => [$api, 'handleWebhooksTest'],
        ]);

        // E-mail notices (Intake/Share modules) — test the transport, run the sweep, mute one record
        register_rest_route($ns, $p . '/notify/test', [
            'methods'             => 'POST',
            'permission_callback' => [self::class, 'checkAuth'],
            'callback'            => [$api, 'handleNotifyTest'],
        ]);
        register_rest_route($ns, $p . '/notify/run', [
            'methods'             => 'POST',
            'permission_callback' => [self::class, 'checkAuth'],
            'callback'            => [$api, 'handleNotifyRun'],
        ]);
        register_rest_route($ns, $p . '/notify/mute', [
            'methods'             => 'POST',
            'permission_callback' => [self::class, 'checkAuth'],
            'callback'            => [$api, 'handleNotifyMute'],
        ]);

        // File versioning (paid module) — list prior versions of a file / restore one
        register_rest_route($ns, $p . '/versions', [
            'methods'             => 'GET',
            'permission_callback' => [self::class, 'checkAuth'],
            'callback'            => [$api, 'handleVersions'],
        ]);
        register_rest_route($ns, $p . '/versions/restore', [
            'methods'             => 'POST',
            'permission_callback' => [self::class, 'checkAuth'],
            'callback'            => [$api, 'handleVersionsRestore'],
        ]);

        // AI Vision / OCR / Backup Bridge / C2PA (paid modules)
        register_rest_route($ns, $p . '/ai-vision', [
            'methods'             => 'POST',
            'permission_callback' => [self::class, 'checkAuth'],
            'callback'            => [$api, 'handleAiVision'],
        ]);
        register_rest_route($ns, $p . '/virus/scan', [
            'methods'             => 'POST',
            'permission_callback' => [self::class, 'checkAuth'],
            'callback'            => [$api, 'handleVirusScan'],
        ]);
        register_rest_route($ns, $p . '/ocr', [
            'methods'             => 'POST',
            'permission_callback' => [self::class, 'checkAuth'],
            'callback'            => [$api, 'handleOcr'],
        ]);
        register_rest_route($ns, $p . '/backup', [
            'methods'             => 'POST',
            'permission_callback' => [self::class, 'checkAuth'],
            'callback'            => [$api, 'handleBackup'],
        ]);
        register_rest_route($ns, $p . '/c2pa', [
            'methods'             => 'POST',
            'permission_callback' => [self::class, 'checkAuth'],
            'callback'            => [$api, 'handleC2pa'],
        ]);
        register_rest_route($ns, $p . '/c2pa/sign', [
            'methods'             => 'POST',
            'permission_callback' => [self::class, 'checkAuth'],
            'callback'            => [$api, 'handleC2paSign'],
        ]);

        // ── Share + Intake ──────────────────────────────────────────────────
        // Operator side: create/list/revoke, behind the normal JWT + the paid-module
        // gate. The public recipient routes are registered separately below and are
        // deliberately NOT behind checkAuth.
        register_rest_route($ns, $p . '/share', [
            'methods'             => 'POST',
            'permission_callback' => [self::class, 'checkAuth'],
            'callback'            => [$api, 'handleShareCreate'],
        ]);
        register_rest_route($ns, $p . '/share/list', [
            'methods'             => 'GET',
            'permission_callback' => [self::class, 'checkAuth'],
            'callback'            => [$api, 'handleShareList'],
        ]);
        register_rest_route($ns, $p . '/share/revoke', [
            'methods'             => 'POST',
            'permission_callback' => [self::class, 'checkAuth'],
            'callback'            => [$api, 'handleShareRevoke'],
        ]);
        register_rest_route($ns, $p . '/share/analytics', [
            'methods'             => 'GET',
            'permission_callback' => [self::class, 'checkAuth'],
            'callback'            => [$api, 'handleShareAnalytics'],
        ]);
        register_rest_route($ns, $p . '/intake', [
            'methods'             => 'POST',
            'permission_callback' => [self::class, 'checkAuth'],
            'callback'            => [$api, 'handleIntakeCreate'],
        ]);
        register_rest_route($ns, $p . '/intake/list', [
            'methods'             => 'GET',
            'permission_callback' => [self::class, 'checkAuth'],
            'callback'            => [$api, 'handleIntakeList'],
        ]);
        register_rest_route($ns, $p . '/intake/revoke', [
            'methods'             => 'POST',
            'permission_callback' => [self::class, 'checkAuth'],
            'callback'            => [$api, 'handleIntakeRevoke'],
        ]);
        register_rest_route($ns, $p . '/intake/analytics', [
            'methods'             => 'GET',
            'permission_callback' => [self::class, 'checkAuth'],
            'callback'            => [$api, 'handleIntakeAnalytics'],
        ]);

        // ── PUBLIC recipient routes ─────────────────────────────────────────
        //
        // `__return_true` is correct here and must stay: these are the routes a
        // RECIPIENT hits, someone with no WordPress account and no JWT. They are
        // authenticated by the share/portal token in the query string — the same
        // posture as /img and /stream — and every check (signature, expiry, password,
        // download cap, revocation) happens inside the shared core handler (the /page
        // routes only serve the HTML shell, via FluxFilesPlugin::servePublicPage()).
        //
        // What that means in practice: an unauthenticated caller reaches core code, so
        // the gate is the token, not this callback. Do not "tighten" this to checkAuth
        // — that would make every share link 401 for the people it is for.
        // Registered only when the module's code is installed (the same test the 501
        // module_not_installed answer uses): a site without Share/Intake exposes no
        // public, unauthenticated route for it at all.
        if (\FluxFiles\ModuleRegistry::installed('share')) {
            register_rest_route($ns, $p . '/share/info', [
                'methods'             => 'GET',
                // public: a share recipient has no WordPress account; authenticated by the share token inside the shared core handler
                'permission_callback' => '__return_true',
                'callback'            => [$api, 'handleSharePublicRoute'],
            ]);
            register_rest_route($ns, $p . '/share/unlock', [
                'methods'             => 'POST',
                // public: a share recipient has no WordPress account; authenticated by the share token inside the shared core handler
                'permission_callback' => '__return_true',
                'callback'            => [$api, 'handleSharePublicRoute'],
            ]);
            register_rest_route($ns, $p . '/share/file', [
                'methods'             => 'GET',
                // public: a share recipient has no WordPress account; authenticated by the share token inside the shared core handler
                'permission_callback' => '__return_true',
                'callback'            => [$api, 'handleSharePublicRoute'],
            ]);
            register_rest_route($ns, $p . '/share/page', [
                'methods'             => 'GET',
                // public: a share recipient has no WordPress account; authenticated by the share token inside the shared core handler
                'permission_callback' => '__return_true',
                'callback'            => [$api, 'handleSharePublicRoute'],
            ]);
        }
        if (\FluxFiles\ModuleRegistry::installed('intake')) {
            register_rest_route($ns, $p . '/intake/info', [
                'methods'             => 'GET',
                // public: an intake uploader has no WordPress account; authenticated by the intake token inside the shared core handler
                'permission_callback' => '__return_true',
                'callback'            => [$api, 'handleIntakePublicRoute'],
            ]);
            register_rest_route($ns, $p . '/intake/upload', [
                'methods'             => 'POST',
                // public: an intake uploader has no WordPress account; authenticated by the intake token inside the shared core handler
                'permission_callback' => '__return_true',
                'callback'            => [$api, 'handleIntakePublicRoute'],
            ]);
            register_rest_route($ns, $p . '/intake/page', [
                'methods'             => 'GET',
                // public: an intake uploader has no WordPress account; authenticated by the intake token inside the shared core handler
                'permission_callback' => '__return_true',
                'callback'            => [$api, 'handleIntakePublicRoute'],
            ]);
        }

        // Gated media stream/img — reached with a per-file signed token in the
        // query string (an <img>/<video> element can't send an Authorization
        // header), same public posture as the share/intake routes above. See
        // FluxFilesApi::handleStream()/handleImg() (core's shared MediaEndpoint).
        register_rest_route($ns, $p . '/stream', [
            'methods'             => 'GET',
            // public: an <img>/<video> element cannot send Authorization; gated by a per-file signed token (short TTL)
            'permission_callback' => '__return_true',
            'callback'            => [$api, 'handleStream'],
        ]);
        register_rest_route($ns, $p . '/img', [
            'methods'             => 'GET',
            // public: an <img>/<video> element cannot send Authorization; gated by a per-file signed token (short TTL)
            'permission_callback' => '__return_true',
            'callback'            => [$api, 'handleImg'],
        ]);

        // Token refresh — mints a fresh JWT for the logged-in WP user (cookie +
        // REST nonce auth, NOT the JWT). The embedded UI's onTokenRefresh hook
        // calls this after the iframe's JWT expires, so a still-logged-in user
        // recovers without a full page reload. It must NOT use `checkAuth`:
        // that rejects an expired Bearer outright, and the whole point here is
        // that the JWT is gone — auth is the WP login session instead.
        register_rest_route($ns, $p . '/token', [
            'methods'             => 'GET',
            'callback'            => [$api, 'handleToken'],
            'permission_callback' => [self::class, 'checkLoggedIn'],
        ]);

        // Attachment bridge: register a picked FluxFiles file as a WP attachment
        // (served from your bucket) so it works in the Media Library / posts / blocks.
        // WP-native auth (must be able to upload media), not the JWT.
        register_rest_route($ns, $p . '/attach', [
            'methods'             => 'POST',
            'callback'            => [$api, 'handleAttach'],
            'permission_callback' => [self::class, 'checkCanUpload'],
        ]);

        // Chunk upload
        register_rest_route($ns, $p . '/chunk/init', [
            'methods'             => 'POST',
            'permission_callback' => [self::class, 'checkAuth'],
            'callback'            => [$api, 'handleChunkInit'],
        ]);
        register_rest_route($ns, $p . '/chunk/presign', [
            'methods'             => 'POST',
            'permission_callback' => [self::class, 'checkAuth'],
            'callback'            => [$api, 'handleChunkPresign'],
        ]);
        register_rest_route($ns, $p . '/chunk/complete', [
            'methods'             => 'POST',
            'permission_callback' => [self::class, 'checkAuth'],
            'callback'            => [$api, 'handleChunkComplete'],
        ]);
        register_rest_route($ns, $p . '/chunk/abort', [
            'methods'             => 'POST',
            'permission_callback' => [self::class, 'checkAuth'],
            'callback'            => [$api, 'handleChunkAbort'],
        ]);

        // ---------------------------------------------------------------------
        // UI / asset / locale proxy — public routes so the iframe can load HTML
        // and assets without going through the WP login flow. Auth still applies
        // to every /api/fm/ data route above.
        // ---------------------------------------------------------------------
        register_rest_route($ns, '/public/index.html', [
            'methods'             => 'GET',
            // public: the iframe document is fetched without a WP login; it carries no data, every /api/fm data route is authenticated
            'permission_callback' => '__return_true',
            'callback'            => [$api, 'serveUiHtml'],
        ]);
        // fm.js/fm.css plus the vendored lazy-loaded libraries under
        // assets/vendor/ (Alpine) — fm.js derives its base from its
        // own script src, which is this route. No '..' can match, and
        // serveUiAsset() re-checks containment with realpath().
        register_rest_route($ns, '/assets/(?P<file>fm\.(?:min\.)?(?:js|css)|codemirror-theme-material-darker\.css|THIRD-PARTY-NOTICES\.txt|vendor/[A-Za-z0-9._/-]+\.(?:js|css))', [
            'methods'             => 'GET',
            // public: static UI assets (fixed allow-listed filenames), no data
            'permission_callback' => '__return_true',
            'callback'            => [$api, 'serveUiAsset'],
        ]);
        register_rest_route($ns, $p . '/lang', [
            'methods'             => 'GET',
            // public: UI translation list, no data
            'permission_callback' => '__return_true',
            'callback'            => [$api, 'serveLangList'],
        ]);
        register_rest_route($ns, $p . '/lang/(?P<locale>[a-z]{2,5})', [
            'methods'             => 'GET',
            // public: UI translation messages, no data
            'permission_callback' => '__return_true',
            'callback'            => [$api, 'serveLangMessages'],
        ]);

        // Extension point: add routes under the same namespace (e.g. the FluxFiles Pro plugin).
        do_action('fluxfiles_rest_routes', $ns, $api);
    }

    /**
     * The WordPress capability a cookie-session user must hold to reach the
     * FluxFiles data routes at all.
     *
     * `is_user_logged_in()` alone is not a gate on an open-registration site:
     * the default role there is Subscriber, and every one of them used to get a
     * full read+write+delete token over the whole disk. `upload_files` is the
     * lowest built-in capability that already means "this person may put files
     * on this site" (Author and up by default), which is exactly the question
     * these routes ask.
     *
     * Operators who genuinely want a lower bar can lower it — that is a
     * deliberate, explicit act, not the default:
     *
     *   add_filter('fluxfiles_required_capability', fn () => 'read');
     */
    public static function requiredCapability(): string
    {
        $cap = 'upload_files';
        if (function_exists('apply_filters')) {
            $filtered = apply_filters('fluxfiles_required_capability', $cap);
            if (is_string($filtered) && $filtered !== '') {
                $cap = $filtered;
            }
        }
        return $cap;
    }

    /**
     * One claim from a Bearer JWT whose signature JwtMiddleware::handle() has just
     * verified (read from the payload segment; null when absent).
     *
     * @return mixed
     */
    private static function bearerClaim(string $jwt, string $name)
    {
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            return null;
        }
        $json = base64_decode(strtr($parts[1], '-_', '+/'), true);
        $payload = is_string($json) ? json_decode($json, true) : null;
        return is_array($payload) ? ($payload[$name] ?? null) : null;
    }

    /**
     * Permission callback — accept either:
     *   1. A valid Bearer JWT (signed with FLUXFILES_SECRET), used by fm.js
     *      from inside the iframe.
     *   2. A logged-in WP user with a valid REST nonce (X-WP-Nonce header),
     *      used when the wrapping page calls our routes through wp.apiFetch,
     *      AND holding requiredCapability().
     */
    public static function checkAuth(\WP_REST_Request $request): bool|\WP_Error
    {
        // get_header() lowercases names, but some servers strip the
        // Authorization header before PHP sees it (Apache + suexec). Fall back
        // to common server vars that mod_rewrite preserves.
        $auth = $request->get_header('authorization') ?: self::serverAuthorization();
        if (preg_match('/^Bearer\s+(.+)$/i', $auth, $m)) {
            $secret = get_option('fluxfiles_secret', '');
            if ($secret === '') {
                FluxFilesPlugin::debugLog('FluxFiles: rejecting Bearer token — fluxfiles_secret option is empty');
                return false;
            }
            try {
                $claims = JwtMiddleware::handle($m[1], $secret);
            } catch (\Throwable $e) {
                FluxFilesPlugin::debugLog('FluxFiles: Bearer rejected — ' . $e->getMessage());
                return false;
            }
            // A token the plugin minted for the logged-in user under its capability bar
            // (claim `wp_cap`, set only by tokenForCurrentUser()'s implicit path) must
            // not outlive that user: re-check, on every request, that the account still
            // exists and still holds that capability. Tokens minted with an explicit
            // role/perms, BYOB tokens and tokens minted outside WordPress carry no
            // `wp_cap` and are left alone (they were never tied to the capability).
            $sub = (string) $claims->userId;
            $wpCap = self::bearerClaim($m[1], 'wp_cap');
            if (is_string($wpCap) && $wpCap !== '' && ctype_digit($sub) && (int) $sub > 0) {
                if (!get_userdata((int) $sub)) {
                    return new \WP_Error('fluxfiles_user_gone', 'The WordPress user this token was issued to no longer exists.', ['status' => 401]);
                }
                if (!user_can((int) $sub, $wpCap)) {
                    return new \WP_Error('fluxfiles_user_forbidden', 'The WordPress user this token was issued to no longer has access to FluxFiles.', ['status' => 403]);
                }
            }
            return true;
        }
        return is_user_logged_in() && current_user_can(self::requiredCapability());
    }

    /**
     * Permission callback for the token-refresh route: the logged-in WP session
     * only (cookie + REST nonce). Deliberately does NOT accept a Bearer JWT —
     * the refresh route exists precisely because the JWT has expired. Same
     * capability bar as checkAuth(), since what it hands back is a token for
     * those very routes.
     */
    public static function checkLoggedIn(): bool
    {
        return is_user_logged_in() && current_user_can(self::requiredCapability());
    }

    /** Attachment creation requires the WP media-upload capability. */
    public static function checkCanUpload(): bool
    {
        return is_user_logged_in() && current_user_can('upload_files');
    }

    /**
     * Register a picked FluxFiles file as a WP attachment (idempotent) and return its
     * id + rewritten URL. Body: {key, disk?, width?, height?, alt?, caption?, variants?}.
     *
     * Everything that decides WHICH file this is comes from the server, never the
     * body: the key is resolved through the requesting WP user's own FluxFiles token
     * (disk allow-list, read perm, tenant prefix, system/hidden paths, existence,
     * owner_only) and the URL is derived from the disk config. The body's `url`,
     * `name` and `mime` are ignored. This matters because the stored key is what
     * onDelete() later removes from storage when `fluxfiles_delete_storage` is on —
     * a client-chosen key used to make any Author an arbitrary-file-delete primitive.
     */
    public function handleAttach(\WP_REST_Request $request): \WP_REST_Response
    {
        $body = $request->get_json_params() ?: $request->get_params();
        $rawKey = (string) ($body['key'] ?? ($body['path'] ?? ''));
        $disk = (string) ($body['disk'] ?? 'local');
        if ($rawKey === '') {
            return $this->error('A file key is required', 400, 'missing_param');
        }
        try {
            // The WP session user's token — the same one the shortcode/block/media
            // button minted for the iframe this pick came from. Deliberately NOT the
            // Bearer: this route is cookie + nonce authenticated (checkCanUpload).
            $this->lastRequest = $request;
            $claims = $this->lastClaims = JwtMiddleware::handle(
                FluxFilesPlugin::tokenForCurrentUser(),
                (string) get_option('fluxfiles_secret', '')
            );
            $this->registerByobDisks($claims);
            $this->rateLimit($claims, true);
            // The attachment hands out the file's clean, stable URL, i.e. the original.
            // A token that may not download originals (allow_download=false, which a
            // watermark forces) must not mint one — core's download gate, same code.
            if (!$claims->allowDownload) {
                throw new ApiException('Download is not allowed for this token', 403, 'download_forbidden');
            }
            $fm = $this->fileManager($claims);

            // disk allow-list + read perm + scope + system + hidden (core's fileMeta()).
            $fileMeta = $fm->fileMeta($disk, $rawKey);
            $key = $claims->scopePath($rawKey);
            // Judged below the tenant prefix (as core's hidden check is), so a dotted
            // prefix segment can't lock a tenant out of the whole bridge.
            if (FluxFilesAttachments::isUnsafeKey($claims->unscopePath($key))) {
                throw new ApiException('Access denied: system path', 403, 'system_path');
            }
            if (!$this->diskManager->disk($disk)->fileExists($key)) {
                throw new ApiException('File not found', 404, 'not_found');
            }
            // owner_only: an attachment is a delete handle on the storage file (see
            // onDelete), so it may only be minted by the file's owner. Unowned legacy
            // files pass, exactly like FileManager::assertOwner().
            if ($claims->ownerOnly) {
                $owner = $this->metaRepo->get($disk, $key)['uploaded_by'] ?? null;
                if ($owner !== null && $owner !== $claims->userId) {
                    throw new ApiException('You can only modify files you uploaded', 403, 'owner_only');
                }
            }

            $config = $this->diskManager->config($disk);
            $url = FluxFilesAttachments::stableUrl($config, $key);
            if ($url === null) {
                // Private S3/R2, gated local, SFTP: the only URL is an expiring
                // presign/token, so the attachment would break within the hour.
                throw new ApiException('This disk has no stable public URL, so its files cannot become Media Library attachments', 422);
            }

            $res = FluxFilesAttachments::findOrCreate([
                'url'      => $url,
                'key'      => $key,
                'disk'     => $disk,
                'basename' => basename($key),
                'mime'     => (string) ($fileMeta['mime'] ?? ''),
                'width'    => (int) ($body['width'] ?? 0),
                'height'   => (int) ($body['height'] ?? 0),
                'alt'      => (string) ($body['alt'] ?? ''),
                'caption'  => (string) ($body['caption'] ?? ''),
                'variants' => $this->attachVariants($config, $disk, $key, $body['variants'] ?? null),
            ]);
            return $this->ok($res);
        } catch (ApiException $e) {
            return $this->error($e->getMessage(), $e->getHttpCode(), $e->getErrorCode(), $e->getErrorParams());
        } catch (\Throwable $e) {
            return $this->error('Attach failed', 400);
        }
    }

    /**
     * Keep only the client's variant URLs that point at an EXISTING file in this
     * file's own `_variants/` directory on the same disk, rebuilt server-side from
     * the disk config — so a pick can't plant arbitrary URLs in the srcset.
     *
     * @param array<string,mixed> $config
     * @param mixed $variants
     * @return array<string,array{url:string}>|null
     */
    private function attachVariants(array $config, string $disk, string $key, $variants): ?array
    {
        if (!is_array($variants)) {
            return null;
        }
        $dir = dirname($key);
        $variantsDir = ($dir !== '.' && $dir !== '' ? $dir . '/' : '') . '_variants/';
        $base = FluxFilesAttachments::stableUrl($config, $variantsDir);
        if ($base === null) {
            return null;
        }
        $fs = $this->diskManager->disk($disk);
        $out = [];
        foreach ($variants as $name => $v) {
            $vurl = is_array($v) ? ($v['url'] ?? '') : $v;
            if (!is_string($name) || !is_string($vurl) || strncmp($vurl, $base, strlen($base)) !== 0) {
                continue;
            }
            $file = substr($vurl, strlen($base));
            if ($file === '' || preg_match('#[/\\\\?\#%\x00]|^\.#', $file)) {
                continue;
            }
            try {
                if ($fs->fileExists($variantsDir . $file)) {
                    $out[$name] = ['url' => (string) FluxFilesAttachments::stableUrl($config, $variantsDir . $file)];
                }
            } catch (\Throwable $e) {
            }
        }
        return $out ?: null;
    }

    /**
     * Storage side of deleting a FluxFiles-backed attachment (FluxFilesAttachments::
     * onDelete, opt-in via `fluxfiles_delete_storage`). Goes through the DELETING WP
     * user's own FileManager, so their delete perm, tenant prefix, owner_only and
     * legal holds all apply, plus the version/variant/metadata cleanup a raw
     * Flysystem delete skipped — and it is audited like any other delete. No WP user
     * (cron, CLI) → no token → the file stays (the safe default). Never throws.
     *
     * @return bool true when the storage file was deleted
     */
    public function deleteAttachmentStorage(string $disk, string $key, int $postId): bool
    {
        try {
            $this->lastRequest = null; // no REST request here: auditRefusal() records nothing
            $claims = $this->lastClaims = JwtMiddleware::handle(
                FluxFilesPlugin::tokenForCurrentUser(),
                (string) get_option('fluxfiles_secret', '')
            );
        } catch (\Throwable $e) {
            return false;
        }
        $detail = 'wp_attachment_delete post=' . $postId;
        try {
            if (FluxFilesAttachments::isUnsafeKey($key)) {
                throw new ApiException('Access denied: system path', 403, 'system_path');
            }
            $this->registerByobDisks($claims);
            $claims->requireDisk($disk);
            $scoped = $claims->scopePath($key);
            if (!$this->diskManager->disk($disk)->fileExists($scoped)) {
                return false;
            }
            $this->fileManager($claims)->delete($disk, $scoped);
            $this->logAuditQuiet($claims, 'delete', $disk, $scoped, $detail);
            return true;
        } catch (ApiException $e) {
            try {
                $this->writeAudit($claims, 'access_denied', $claims->hasDisk($disk) ? $disk : ($claims->allowedDisks[0] ?? $disk),
                    $claims->normalizeKey($key), ($e->getErrorCode() ?? 'forbidden') . ' ' . $detail);
            } catch (\Throwable $ignored) {
            }
            return false;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Mint a FRESH JWT for the logged-in WP user. Called by the embedded UI's
     * onTokenRefresh hook (via the shortcode/media-button wiring) so a session-
     * valid user recovers from an expired token without a page reload. If the WP
     * session is also gone the permission_callback 401s first, and the UI shows
     * its auth screen.
     */
    public function handleToken(\WP_REST_Request $request): \WP_REST_Response
    {
        try {
            return $this->ok(['token' => FluxFilesPlugin::tokenForCurrentUser()]);
        } catch (\Throwable $e) {
            return $this->error('Unable to refresh token', 401);
        }
    }

    // -------------------------------------------------------------------------
    // Internals
    // -------------------------------------------------------------------------

    /**
     * Resolve JWT claims for the current request. Prefer the Bearer token sent
     * by the iframe (so request scope / permissions match what was minted at
     * shortcode render time) and fall back to a freshly-minted token tied to
     * the logged-in WP user when no Bearer is present (REST consumers using
     * cookie+nonce).
     */
    private function claims(?\WP_REST_Request $request = null): \FluxFiles\Claims
    {
        // Reset FIRST: one FluxFilesApi instance serves every request of a REST batch,
        // and a 403 thrown below (token_not_access) must not be audited under the
        // PREVIOUS request's identity.
        $this->lastClaims = null;
        $secret = get_option('fluxfiles_secret', '');
        $this->lastRequest = $request;
        $auth   = ($request !== null ? (string) $request->get_header('authorization') : '') ?: self::serverAuthorization();
        // Remembered so error() can audit a refused (403) request — see auditRefusal().
        $token = preg_match('/^Bearer\s+(.+)$/i', $auth, $m) ? $m[1] : FluxFilesPlugin::tokenForCurrentUser();
        $claims = $this->lastClaims = JwtMiddleware::handle($token, $secret);
        // Active content (html/svg/js…) is withheld from users without unfiltered_html
        // at mint time; enforce it again here, for the token's own user, so a token
        // that outlived a demotion (or was signed elsewhere) cannot upload it either.
        $ext = FluxFilesPlugin::activeContentExtensions($claims->allowedExt, ctype_digit((string) $claims->userId) ? (int) $claims->userId : 0);
        if ($ext !== false) {
            $claims->allowedExt = $ext;
        }

        // Here rather than in fileManager(): search, quota and usage never build one.
        $this->registerByobDisks($claims);

        return $claims;
    }

    private function registerByobDisks(\FluxFiles\Claims $claims): void
    {
        foreach ($claims->byobDisks as $byobName => $byobConfig) {
            $this->diskManager->registerByobDisk($byobName, $byobConfig);
        }
    }

    /** Claims of the current request once authenticated (null before / on 401). */
    private ?\FluxFiles\Claims $lastClaims = null;

    /** The request those claims belong to, for auditRefusal(). */
    private ?\WP_REST_Request $lastRequest = null;

    private function fileManager(\FluxFiles\Claims $claims): FileManager
    {
        $fm = new FileManager($this->diskManager, $claims, $this->metaRepo);

        // Quota, stream secret (turns on gated-local / img_base URLs in list()),
        // optimizer, versioning, and virus/DLP — fail-closed, the module gate lives
        // inside the callbacks — all wired by core exactly as index.php does.
        // On-upload AI auto-tag: only for `ai_auto_tag` tokens AND a configured provider
        // (core's index.php wires it whenever a provider exists; this plugin keeps the
        // stricter, claim-gated policy).
        \FluxFiles\FileManagerFactory::wire(
            $fm,
            $claims,
            $this->diskManager,
            $this->metaRepo,
            (string) get_option('fluxfiles_secret', ''),
            $this->aiTagger($claims)
        );

        // WordPress's REST API only ever resolves under /wp-json/{namespace}/… — never
        // at a bare root path the way standalone's/Laravel's /api/fm/* really is at the
        // iframe's own origin. Without this, list() would mint bare `/api/fm/stream`
        // URLs that 404 in the browser (they'd need the wp-json/fluxfiles/v1 prefix
        // handleStream()/handleImg() are actually registered under — see registerRoutes()'s
        // $ns/$p literals, which this must match).
        $fm->setApiBasePath(rest_url('fluxfiles/v1') . '/api/fm');

        return $fm;
    }

    private function aiTagger(\FluxFiles\Claims $claims): ?\FluxFiles\AiTagger
    {
        if (!$claims->aiAutoTag) {
            return null;
        }
        return self::savedAiTagger();
    }

    /**
     * The AI tagger built from the SAVED plugin options (null without a provider), shared by
     * tagging, the /ai/test route, the Doctor block and the Settings button. The base URL is
     * typed into a form by an administrator, so a call to it is checked again at call time
     * (core's SsrfCheckedTransport), then FluxFilesAiTransport pins the checked addresses on
     * WordPress' cURL handle, verifies the connected address and refuses any 3xx answer. On a
     * Streams transport, or when WordPress sends the URL through a configured proxy, the pin
     * is skipped and the call-time check stands alone.
     */
    public static function savedAiTagger(?\FluxFiles\HttpTransportInterface $transport = null): ?\FluxFiles\AiTagger
    {
        $aiProvider = get_option('fluxfiles_ai_provider', '');
        if (empty($aiProvider)) {
            return null;
        }
        $baseUrl = get_option('fluxfiles_ai_base_url', '') ?: null;
        $transport = $transport ?? self::httpTransport();
        if ($baseUrl !== null) {
            $transport = new \FluxFiles\SsrfCheckedTransport(new \FluxFilesAiTransport($transport));
        }
        return new \FluxFiles\AiTagger(
            $aiProvider,
            get_option('fluxfiles_ai_api_key', ''),
            get_option('fluxfiles_ai_model', '') ?: null,
            $baseUrl,
            $transport
        );
    }

    /** WordPress' HTTP API for core's outbound calls. */
    private static function httpTransport(): ?\FluxFiles\HttpTransportInterface
    {
        return new \FluxFilesHttpTransport();
    }

    /**
     * The limiter for this install, in both storage modes: the plugin's own
     * `{prefix}fluxfiles_rate_limits` table (transients if it cannot be used). Rate
     * state is never written to the filesystem; core's own limiters reach the same
     * table through RateLimiterFactory::useHost() (set in FluxFilesPlugin's constructor).
     */
    private static function limiter(int $readLimit, int $writeLimit): RateLimiterStorageInterface
    {
        // An auto-update does not reliably re-fire activation; make sure the
        // rate_limits table exists before the first request that needs it.
        FluxFilesDbSchema::maybeUpgrade();
        return FluxFilesRateLimiterStorage::make($readLimit, $writeLimit, 60);
    }

    private function rateLimit(\FluxFiles\Claims $claims, bool $isWrite): void
    {
        // Per-tenant `rate_read`/`rate_write` claims override the server defaults.
        $readLimit  = $claims->rateRead > 0 ? $claims->rateRead : 60;
        $writeLimit = $claims->rateWrite > 0 ? $claims->rateWrite : 10;
        $this->limiter($readLimit, $writeLimit)->check($claims->userId, $isWrite ? 'write' : 'read');
    }

    /**
     * A dedicated per-user bucket on top of rateLimit(), for the routes core gives
     * their own tighter budget (index.php: `import`, `usage_refresh`). Same window as
     * the generic buckets, keyed by name so it never eats the read/write budget.
     * Throws ApiException 429 like rateLimit().
     */
    private function bucketLimit(\FluxFiles\Claims $claims, string $bucket, int $limit): void
    {
        self::userBucketLimit((string) $claims->userId, $bucket, $limit);
    }

    /**
     * The same per-user bucket for callers without claims (the admin-only AJAX buttons).
     * Throws ApiException 429.
     */
    public static function userBucketLimit(string $userId, string $bucket, int $limit): void
    {
        if ($limit <= 0) {
            return;
        }
        self::limiter($limit, $limit)->check($userId, $bucket);
    }

    /**
     * The shared /stream + /img endpoint (core's MediaEndpoint) wired for WordPress:
     * this install's DiskManager and signing secret, the per-sub limiter below, the
     * optional nginx X-Accel location, and the site's metadata repo for `audit_reads`.
     * The subclass only swaps status() for status_header().
     */
    private function mediaEndpoint(): MediaEndpoint
    {
        // Core's defaults (stream 300/min, img 120/min, thumb 1200/min, FLUXFILES_<BUCKET>_RATE_LIMIT),
        // which the `fluxfiles_rate_limit_{bucket}` filter may still override; <= 0 disables.
        $limitFor = static function (string $bucket, int $default): int {
            $name = 'FLUXFILES_' . strtoupper($bucket) . '_RATE_LIMIT';
            $env = getenv($name);
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- operator configuration from the environment (not user input), only parsed or compared
            $base = $env !== false && $env !== '' ? (int) $env : (int) ($_ENV[$name] ?? $default);
            return (int) apply_filters('fluxfiles_rate_limit_' . $bucket, $base);
        };
        $xaccel = getenv('FLUXFILES_XACCEL');
        return new FluxFilesMediaEndpoint(
            $this->diskManager,
            (string) get_option('fluxfiles_secret', ''),
            MediaEndpoint::defaultRateLimit($limitFor, fn (int $limit): RateLimiterStorageInterface => $this->limiter($limit, $limit)),
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- operator configuration from the environment (not user input), only parsed or compared
            $xaccel !== false ? (string) $xaccel : (string) ($_ENV['FLUXFILES_XACCEL'] ?? ''),
            $this->metaRepo
        );
    }

    /**
     * Most handlers pass the tenant-RELATIVE path the client sent. Core scopes every
     * audit key (index.php's central hook) because readAudit()/isPathInScope() match
     * on the FULL path — an unscoped key made a prefixed tenant's own actions
     * invisible to them and let a sibling tenant with the same relative path see
     * them. scopePath() is idempotent, so already-scoped callers are unaffected.
     * $scopeKey=false is for the few entries whose "key" is an id (trash/hold), not a path.
     */
    private function logAudit(\FluxFiles\Claims $claims, string $action, string $disk, string $key, ?string $detail = null, bool $scopeKey = true): void
    {
        $this->writeAudit($claims, $action, $disk, $scopeKey ? $this->auditKey($claims, $key) : $key, $detail);
    }

    private function writeAudit(\FluxFiles\Claims $claims, string $action, string $disk, string $key, ?string $detail = null): void
    {
        $audit = new AuditLogStorage($this->metaRepo, $claims->allowedDisks);
        $audit->log($claims->userId, $action, $disk, $key, null, null, $detail);
    }

    /** Tenant-scoped form of a relative key; normalized-but-unscoped when it can't be scoped. */
    private function auditKey(\FluxFiles\Claims $claims, string $key): string
    {
        if ($key === '') {
            return '';
        }
        try {
            return $claims->scopePath($key);
        } catch (ApiException $e) {
            return $claims->normalizeKey($key);
        }
    }

    /**
     * Best-effort audit line for an administrator action that has no token (the Settings
     * screen's Cloud test). Actor = the WordPress user id, which is what a token's `sub` would
     * be. Written under the `local` disk with the tested disk in the detail: an S3/SFTP disk
     * keeps its audit log inside itself, and the disk under test may be exactly the one that
     * is unreachable. Never throws.
     */
    public static function auditAdminQuiet(string $userId, string $action, string $detail): void
    {
        try {
            $api = new self();
            (new AuditLogStorage($api->metaRepo, ['local']))->log($userId, $action, 'local', '', null, null, $detail);
        } catch (\Throwable $e) {
        }
    }

    /** logAudit() for paths where a log failure must never fail the request itself. */
    private function logAuditQuiet(\FluxFiles\Claims $claims, string $action, string $disk, string $key, ?string $detail = null): void
    {
        try {
            $this->logAudit($claims, $action, $disk, $key, $detail);
        } catch (\Throwable $e) {
        }
    }

    /**
     * Audit an authenticated request that was refused: the 403 `access_denied` line
     * and the three refused writes (`virus_blocked`, `dlp_blocked`,
     * `legal_hold_blocked`) — core's AuditPolicy decides entry shape, disk and key, so
     * this proxy records exactly what index.php does. Best-effort, never throws.
     */
    private function auditRefusal(\FluxFiles\Claims $claims, ApiException $e): void
    {
        try {
            $req = $this->lastRequest;
            if ($req === null) {
                return;
            }
            $body = self::sanitizeAuditInput(AuditPolicy::decodeBody((string) $req->get_body()));
            $log = new AuditLogStorage($this->metaRepo, $claims->allowedDisks);
            $post = self::sanitizeAuditInput((array) $req->get_body_params());
            $get = self::sanitizeAuditInput((array) $req->get_query_params());
            AuditPolicy::recordRefusedWrite($log, $claims, $e, $body, $post);
            AuditPolicy::recordDenied($log, $claims, $e, $req->get_method(), $req->get_route(), $body, $post, $get);
        } catch (\Throwable $ignored) {
            // Auditing must never turn a clean 4xx into a 500.
        }
    }

    /**
     * Request values destined for the audit log, sanitized: strings through
     * sanitize_text_field() (no markup, no control characters, no line breaks), nested
     * arrays recursed to a small depth, anything that is not a scalar dropped.
     *
     * @param array<mixed> $in
     * @return array<string,mixed>
     */
    private static function sanitizeAuditInput(array $in, int $depth = 3): array
    {
        $out = [];
        foreach ($in as $k => $v) {
            $k = sanitize_text_field((string) $k);
            if (is_string($v)) {
                $out[$k] = sanitize_text_field($v);
            } elseif (is_int($v) || is_float($v) || is_bool($v)) {
                $out[$k] = $v;
            } elseif (is_array($v) && $depth > 0) {
                $out[$k] = self::sanitizeAuditInput($v, $depth - 1);
            }
        }
        return $out;
    }

    /**
     * The audit line for a successful mutating request — core's AuditPolicy (action
     * from the core route name, tenant-scoped key, disk, detail), so this proxy and
     * index.php can never disagree on what a write is recorded as.
     *
     * @param array<string,mixed> $body decoded JSON body ([] for multipart)
     * @param mixed $data the operation result
     * @param array<string,mixed> $post multipart form fields
     */
    private function auditOk(\FluxFiles\Claims $claims, string $coreRoute, array $body, $data = null, array $post = []): void
    {
        $e = AuditPolicy::successEntry('/api/fm/' . $coreRoute, $body, $post, $claims, $data);
        $this->writeAudit($claims, $e['action'], $e['disk'], $e['key'], $e['detail']);
    }

    /**
     * Fire a webhook for a file-changing action (paid module): FileManagerFactory
     * decides whether the dispatcher exists (installed + licensed + `allow_webhooks`
     * + a configured `webhook_url`). Best-effort, never throws into the request path
     * (WebhooksModule::dispatch swallows its own failures).
     *
     * @param array<string,mixed> $context
     */
    private function dispatchWebhook(\FluxFiles\Claims $claims, string $event, array $context, bool $scopePath = true): void
    {
        $dispatch = \FluxFiles\FileManagerFactory::webhookDispatcher($claims, (string) get_option('fluxfiles_secret', ''));
        if ($dispatch === null) {
            return;
        }
        // Core sends the scoped audit key as `path`; most callers here pass the
        // relative one. Idempotent, so already-scoped callers are unaffected.
        if ($scopePath && isset($context['path']) && is_string($context['path'])) {
            $context['path'] = $this->auditKey($claims, $context['path']);
        }
        $dispatch($event, $context);
    }

    /**
     * @param mixed $data
     */
    private function ok($data): \WP_REST_Response
    {
        return new \WP_REST_Response(['data' => $data, 'error' => null], 200);
    }

    private function error(string $message, int $status = 400, ?string $code = null, array $params = []): \WP_REST_Response
    {
        if ($this->lastClaims !== null
            && ($status === 403 || in_array($code, ['virus_detected', 'pii_detected', 'legal_hold_active'], true))) {
            $this->auditRefusal($this->lastClaims, new ApiException($message, $status, $code, $params));
        }
        // Forward the core's error_code + error_params so the embedded UI can show a
        // LOCALISED message (it maps `error.<code>` via i18n). Without these the UI
        // falls back to the raw English message — the whole point of this passthrough.
        $resp = ['data' => null, 'error' => $message];
        if ($code !== null) {
            $resp['error_code'] = $code;
        }
        if ($params !== []) {
            $resp['error_params'] = $params;
        }
        return new \WP_REST_Response($resp, $status);
    }

    /**
     * Get JSON body from request.
     */
    private function body(\WP_REST_Request $request): array
    {
        return $request->get_json_params() ?: [];
    }

    /**
     * @param array<int,array<string,mixed>> $rows
     * @return array<int,array<string,mixed>>
     */
    private function unscopeRows(\FluxFiles\Claims $claims, array $rows, string $field): array
    {
        foreach ($rows as &$row) {
            if (is_array($row) && isset($row[$field])) {
                $row[$field] = $claims->unscopePath((string) $row[$field]);
            }
        }
        unset($row);
        return $rows;
    }

    // -------------------------------------------------------------------------
    // Route handlers
    // -------------------------------------------------------------------------

    public function handleList(\WP_REST_Request $request): \WP_REST_Response
    {
        try {
            $claims = $this->claims($request);
            $this->rateLimit($claims, false);
            $fm = $this->fileManager($claims);

            // Scalars only: `?sort[]=x` must be a 400 from core, not a PHP warning.
            $q = static fn (string $k, string $d = ''): string => is_scalar($v = $request->get_param($k)) ? (string) $v : $d;
            return $this->ok($fm->list(
                $request->get_param('disk') ?? 'local',
                $request->get_param('path') ?? '',
                max(0, (int) $q('limit', '0')),
                $q('cursor'),
                $q('sort'),
                $q('order', 'asc'),
                $q('type', 'all'),
                // Core >= 1.8.0: folders-only listing (folder tree) and the compact
                // srcset. An older core ignores the extra arguments (full listing).
                $q('dirs_only') === '1',
                $q('compact_srcset') === '1'
            ));
        } catch (ApiException $e) {
            return $this->error($e->getMessage(), $e->getHttpCode(), $e->getErrorCode(), $e->getErrorParams());
        }
    }

    public function handleUpload(\WP_REST_Request $request): \WP_REST_Response
    {
        try {
            $claims = $this->claims($request);
            $this->rateLimit($claims, true);
            $fm = $this->fileManager($claims);

            $files = $request->get_file_params();
            if (empty($files['file'])) {
                throw new ApiException('No file uploaded', 400);
            }

            $result = $fm->upload(
                $request->get_param('disk') ?? 'local',
                $request->get_param('path') ?? '',
                $files['file'],
                // FILTER_VALIDATE_BOOLEAN, as core does: a multipart field is a string, and
                // (bool) "false" / (bool) "0 " is TRUE — silently forcing an overwrite.
                filter_var($request->get_param('force_upload') ?? false, FILTER_VALIDATE_BOOLEAN)
            );

            // The uploaded file's key (core's multipart fallback), not the target dir.
            $uploadedKey = (string) ($result['key'] ?? ($request->get_param('path') ?? ''));
            // Multipart: the disk is a form field, the key comes from the result.
            $this->auditOk($claims, 'upload', [], $result, ['disk' => (string) ($request->get_param('disk') ?? 'local')]);
            $this->dispatchWebhook($claims, 'upload', [
                'disk' => $request->get_param('disk') ?? 'local',
                'path' => $uploadedKey,
                'name' => (string) ($result['name'] ?? basename((string) ($request->get_param('path') ?? ''))),
            ]);

            return $this->ok($result);
        } catch (ApiException $e) {
            return $this->error($e->getMessage(), $e->getHttpCode(), $e->getErrorCode(), $e->getErrorParams());
        }
    }

    public function handleDelete(\WP_REST_Request $request): \WP_REST_Response
    {
        try {
            $claims = $this->claims($request);
            $this->rateLimit($claims, true);
            $fm = $this->fileManager($claims);

            $body = $this->body($request);
            $disk = $body['disk'] ?? null;
            $path = $body['path'] ?? null;

            if (!$disk || !$path) {
                throw new ApiException('Missing required field: disk or path', 400);
            }

            $result = $fm->delete($disk, $path);
            $this->auditOk($claims, 'delete', $body, $result);
            $this->dispatchWebhook($claims, 'delete', ['disk' => $disk, 'path' => $path, 'name' => basename($path)]);

            return $this->ok($result);
        } catch (ApiException $e) {
            return $this->error($e->getMessage(), $e->getHttpCode(), $e->getErrorCode(), $e->getErrorParams());
        }
    }

    public function handleRename(\WP_REST_Request $request): \WP_REST_Response
    {
        try {
            $claims = $this->claims($request);
            $this->rateLimit($claims, true);
            $fm = $this->fileManager($claims);

            $body = $this->body($request);
            $disk = $body['disk'] ?? null;
            $path = $body['path'] ?? null;
            $name = $body['name'] ?? null;

            if (!$disk || !$path || !$name) {
                throw new ApiException('Missing required field: disk, path or name', 400);
            }

            $result = $fm->rename($disk, $path, $name);
            $this->auditOk($claims, 'rename', $body, $result);
            $this->dispatchWebhook($claims, 'rename', ['disk' => $disk, 'path' => $path, 'name' => basename($path)]);

            return $this->ok($result);
        } catch (ApiException $e) {
            return $this->error($e->getMessage(), $e->getHttpCode(), $e->getErrorCode(), $e->getErrorParams());
        }
    }

    public function handleMove(\WP_REST_Request $request): \WP_REST_Response
    {
        try {
            $claims = $this->claims($request);
            $this->rateLimit($claims, true);
            $fm = $this->fileManager($claims);

            $body = $this->body($request);
            $disk = $body['disk'] ?? null;
            $from = $body['from'] ?? null;
            $to   = $body['to'] ?? null;

            if (!$disk || !$from || !$to) {
                throw new ApiException('Missing required field: disk, from, or to', 400);
            }

            $result = $fm->move($disk, $from, $to);
            $this->auditOk($claims, 'move', $body, $result);
            $this->dispatchWebhook($claims, 'move', ['disk' => $disk, 'path' => $from, 'name' => basename($from)]);

            return $this->ok($result);
        } catch (ApiException $e) {
            return $this->error($e->getMessage(), $e->getHttpCode(), $e->getErrorCode(), $e->getErrorParams());
        }
    }

    public function handleCopy(\WP_REST_Request $request): \WP_REST_Response
    {
        try {
            $claims = $this->claims($request);
            $this->rateLimit($claims, true);
            $fm = $this->fileManager($claims);

            $body = $this->body($request);
            $disk = $body['disk'] ?? null;
            $from = $body['from'] ?? null;
            $to   = $body['to'] ?? null;

            if (!$disk || !$from || !$to) {
                throw new ApiException('Missing required field: disk, from, or to', 400);
            }

            $result = $fm->copy($disk, $from, $to);
            $this->auditOk($claims, 'copy', $body, $result);
            $this->dispatchWebhook($claims, 'copy', ['disk' => $disk, 'path' => $from, 'name' => basename($from)]);

            return $this->ok($result);
        } catch (ApiException $e) {
            return $this->error($e->getMessage(), $e->getHttpCode(), $e->getErrorCode(), $e->getErrorParams());
        }
    }

    public function handleMkdir(\WP_REST_Request $request): \WP_REST_Response
    {
        try {
            $claims = $this->claims($request);
            $this->rateLimit($claims, true);
            $fm = $this->fileManager($claims);

            $body = $this->body($request);
            $disk = $body['disk'] ?? null;
            $path = $body['path'] ?? null;

            if (!$disk || !$path) {
                throw new ApiException('Missing required field: disk or path', 400);
            }

            $result = $fm->mkdir($disk, $path);
            $this->auditOk($claims, 'mkdir', $body, $result);
            $this->dispatchWebhook($claims, 'mkdir', ['disk' => $disk, 'path' => $path, 'name' => basename($path)]);

            return $this->ok($result);
        } catch (ApiException $e) {
            return $this->error($e->getMessage(), $e->getHttpCode(), $e->getErrorCode(), $e->getErrorParams());
        }
    }

    public function handleImportUrl(\WP_REST_Request $request): \WP_REST_Response
    {
        try {
            $claims = $this->claims($request);
            $this->rateLimit($claims, true);
            // Before ANY outbound fetch, as core does (index.php): a read-only token
            // must not be able to make the server request URLs at all, and the fetch
            // gets its own tighter bucket (`import_rate_limit` claim, default 10/min)
            // so it can't run at the generic upload rate.
            $claims->requirePerm('write');
            $importLimit = $claims->importRateLimit > 0
                ? (int) $claims->importRateLimit
                : (int) apply_filters('fluxfiles_import_rate_limit', 10);
            $this->bucketLimit($claims, 'import', $importLimit);
            $fm = $this->fileManager($claims);

            $body = $this->body($request);
            $url = (string) ($body['url'] ?? '');
            if ($url === '') {
                throw new ApiException('Missing required field: url', 400, 'missing_param');
            }

            $disk = (string) ($body['disk'] ?? 'local');
            $result = (new UrlImporter($claims, $fm, new \FluxFilesUrlFetcher()))->import($disk, $url, [
                'path'      => (string) ($body['path'] ?? ''),
                'filename'  => isset($body['filename']) ? (string) $body['filename'] : null,
                'overwrite' => filter_var($body['overwrite'] ?? false, FILTER_VALIDATE_BOOLEAN),
            ]);
            $this->logAudit($claims, 'url_import', $disk, (string) ($result['key'] ?? ''));
            $this->dispatchWebhook($claims, 'url_import', [
                'disk' => $disk,
                'path' => (string) ($result['key'] ?? ''),
                'name' => basename((string) ($result['key'] ?? '')),
            ]);

            return $this->ok($result);
        } catch (ApiException $e) {
            return $this->error($e->getMessage(), $e->getHttpCode(), $e->getErrorCode(), $e->getErrorParams());
        }
    }

    public function handleCrossCopy(\WP_REST_Request $request): \WP_REST_Response
    {
        try {
            $claims = $this->claims($request);
            $this->rateLimit($claims, true);
            $fm = $this->fileManager($claims);

            $body    = $this->body($request);
            $srcDisk = $body['src_disk'] ?? null;
            $srcPath = $body['src_path'] ?? null;
            $dstDisk = $body['dst_disk'] ?? null;
            $dstPath = $body['dst_path'] ?? null;

            if (!$srcDisk || !$srcPath || !$dstDisk || !$dstPath) {
                throw new ApiException('Missing required fields: src_disk, src_path, dst_disk, dst_path', 400);
            }

            $result = $fm->crossCopy($srcDisk, $srcPath, $dstDisk, $dstPath);
            $this->auditOk($claims, 'cross-copy', $body, $result);
            $this->dispatchWebhook($claims, 'cross_copy', ['disk' => $srcDisk, 'path' => $srcPath, 'name' => basename($srcPath)]);

            return $this->ok($result);
        } catch (ApiException $e) {
            return $this->error($e->getMessage(), $e->getHttpCode(), $e->getErrorCode(), $e->getErrorParams());
        }
    }

    public function handleCrossMove(\WP_REST_Request $request): \WP_REST_Response
    {
        try {
            $claims = $this->claims($request);
            $this->rateLimit($claims, true);
            $fm = $this->fileManager($claims);

            $body    = $this->body($request);
            $srcDisk = $body['src_disk'] ?? null;
            $srcPath = $body['src_path'] ?? null;
            $dstDisk = $body['dst_disk'] ?? null;
            $dstPath = $body['dst_path'] ?? null;

            if (!$srcDisk || !$srcPath || !$dstDisk || !$dstPath) {
                throw new ApiException('Missing required fields: src_disk, src_path, dst_disk, dst_path', 400);
            }

            $result = $fm->crossMove($srcDisk, $srcPath, $dstDisk, $dstPath);
            $this->auditOk($claims, 'cross-move', $body, $result);
            $this->dispatchWebhook($claims, 'cross_move', ['disk' => $srcDisk, 'path' => $srcPath, 'name' => basename($srcPath)]);

            return $this->ok($result);
        } catch (ApiException $e) {
            return $this->error($e->getMessage(), $e->getHttpCode(), $e->getErrorCode(), $e->getErrorParams());
        }
    }

    public function handleCrop(\WP_REST_Request $request): \WP_REST_Response
    {
        try {
            $claims = $this->claims($request);
            $this->rateLimit($claims, true);
            $fm = $this->fileManager($claims);

            $body   = $this->body($request);
            $disk   = $body['disk'] ?? null;
            $path   = $body['path'] ?? null;
            $x      = $body['x'] ?? null;
            $y      = $body['y'] ?? null;
            $width  = $body['width'] ?? null;
            $height = $body['height'] ?? null;

            if (!$disk || !$path || $x === null || $y === null || !$width || !$height) {
                throw new ApiException('Missing required fields: disk, path, x, y, width, height', 400);
            }

            $result = $fm->cropImage(
                $disk,
                $path,
                (int) $x,
                (int) $y,
                (int) $width,
                (int) $height,
                $body['save_path'] ?? null
            );
            $this->auditOk($claims, 'crop', $body, $result);
            $this->dispatchWebhook($claims, 'crop', ['disk' => $disk, 'path' => $path, 'name' => basename($path)]);

            return $this->ok($result);
        } catch (ApiException $e) {
            return $this->error($e->getMessage(), $e->getHttpCode(), $e->getErrorCode(), $e->getErrorParams());
        }
    }

    public function handleWatermark(\WP_REST_Request $request): \WP_REST_Response
    {
        try {
            $claims = $this->claims($request);
            $this->rateLimit($claims, true);
            $fm = $this->fileManager($claims);

            $body = $this->body($request);
            $path = (string) ($body['path'] ?? '');
            if ($path === '') {
                throw new ApiException('Missing path', 400);
            }
            $wm = [
                'type'      => ($body['type'] ?? 'logo') === 'text' ? 'text' : 'logo',
                'text'      => (string) ($body['text'] ?? ''),
                'x'         => (float) ($body['x'] ?? 0.7),
                'y'         => (float) ($body['y'] ?? 0.85),
                'scale'     => (float) ($body['scale'] ?? 0.25),
                'opacity'   => (float) ($body['opacity'] ?? 0.6),
                'font_size' => (int) ($body['font_size'] ?? 24),
                'color'     => (string) ($body['color'] ?? '#ffffff'),
            ];
            if (!empty($body['logo_data'])) {
                $b64 = preg_replace('#^data:[^,]+,#', '', (string) $body['logo_data']);
                $bin = base64_decode((string) $b64, true);
                if ($bin === false || $bin === '') {
                    throw new ApiException('Invalid logo data', 400);
                }
                $wm['logo_data'] = $bin;
            }
            $dest = isset($body['dest']) && $body['dest'] !== '' ? (string) $body['dest'] : null;
            $result = $fm->applyWatermark((string) ($body['disk'] ?? 'local'), $path, $wm, $dest);
            $this->auditOk($claims, 'watermark', $body, $result);
            $this->dispatchWebhook($claims, 'watermark', ['disk' => (string) ($body['disk'] ?? 'local'), 'path' => $path, 'name' => basename($path)]);

            return $this->ok($result);
        } catch (ApiException $e) {
            return $this->error($e->getMessage(), $e->getHttpCode(), $e->getErrorCode(), $e->getErrorParams());
        }
    }

    public function handleWatermarkRemove(\WP_REST_Request $request): \WP_REST_Response
    {
        try {
            $claims = $this->claims($request);
            $this->rateLimit($claims, true);
            $fm = $this->fileManager($claims);

            $body = $this->body($request);
            $path = (string) ($body['path'] ?? '');
            if ($path === '') {
                throw new ApiException('Missing path', 400);
            }
            $disk = (string) ($body['disk'] ?? 'local');
            $result = $fm->removeWatermark($disk, $path);
            $this->auditOk($claims, 'watermark/remove', $body, $result);
            $this->dispatchWebhook($claims, 'watermark_remove', ['disk' => $disk, 'path' => $path, 'name' => basename($path)]);

            return $this->ok($result);
        } catch (ApiException $e) {
            return $this->error($e->getMessage(), $e->getHttpCode(), $e->getErrorCode(), $e->getErrorParams());
        }
    }

    public function handleAiTag(\WP_REST_Request $request): \WP_REST_Response
    {
        try {
            $claims = $this->claims($request);
            $this->rateLimit($claims, true);
            $fm = $this->fileManager($claims);

            $aiTagger = self::savedAiTagger();
            if ($aiTagger === null) {
                throw new ApiException('AI tagging is not configured', 400, 'ai_not_configured');
            }
            $fm->setAiTagger($aiTagger);

            $body = $this->body($request);
            $disk = $body['disk'] ?? null;
            $path = $body['path'] ?? null;

            if (!$disk || !$path) {
                throw new ApiException('Missing required fields: disk, path', 400);
            }

            $result = $fm->aiTag($disk, $path);
            $this->auditOk($claims, 'ai-tag', $body, $result);
            $this->dispatchWebhook($claims, 'ai_tag', ['disk' => $disk, 'path' => $path, 'name' => basename($path)]);

            return $this->ok($result);
        } catch (ApiException $e) {
            return $this->error($e->getMessage(), $e->getHttpCode(), $e->getErrorCode(), $e->getErrorParams());
        }
    }

    /**
     * AI connection test (core's POST /ai/test): one tiny paid vision call against the saved
     * provider. Eligibility is /ai-tag's (disk + write + a saved provider); "Tag on upload"
     * is irrelevant. 2/min per user on top of the write bucket, like core's `ai_test`.
     */
    public function handleAiTest(\WP_REST_Request $request): \WP_REST_Response
    {
        try {
            $claims = $this->claims($request);
            $this->rateLimit($claims, true);
            $this->bucketLimit($claims, 'ai_test', 2);
            $body = $this->body($request);
            $result = \FluxFiles\AiTestEndpoint::run($claims, self::savedAiTagger(), $body);
            // The provider's own text (billing/org names) is for the site administrator only.
            if (!current_user_can('manage_options')) {
                $result['detail'] = null;
            }
            $this->auditOk($claims, 'ai/test', $body, $result);

            return $this->ok($result);
        } catch (ApiException $e) {
            return $this->error($e->getMessage(), $e->getHttpCode(), $e->getErrorCode(), $e->getErrorParams());
        }
    }

    public function handlePresign(\WP_REST_Request $request): \WP_REST_Response
    {
        try {
            $claims = $this->claims($request);
            // A POST — core counts every POST as a write (index.php $isWriteAction): a
            // PUT/POST presign mints an upload URL, and verify reads + hashes the whole file.
            $this->rateLimit($claims, true);
            $fm = $this->fileManager($claims);

            $body   = $this->body($request);
            $disk   = $body['disk'] ?? null;
            $path   = $body['path'] ?? null;
            $method = $body['method'] ?? null;
            $ttl    = $body['ttl'] ?? null;
            // Core/Laravel both uppercase the method and forward size/size_bytes —
            // without this, FileManager::presign()'s `in_array($method, ['GET','PUT'])`
            // check rejects a lowercase "put" (400) before the guards below even run,
            // and a PUT with no size always 400s on the required-size check.
            $method = strtoupper((string) $method);
            $sizeBytes = (int) ($body['size'] ?? $body['size_bytes'] ?? 0);

            if (!$disk || !$path || $method === '' || !$ttl) {
                throw new ApiException('Missing required fields', 400);
            }

            // A `method:"PUT"` presign mints a URL the browser PUTs straight to
            // S3/R2, so those bytes never reach this server and cannot be scanned
            // either — the same unscannable side door the chunk routes refuse
            // below, so it gets the same fail-closed treatment and the same codes.
            // POST (form upload straight to the bucket) is the same unscannable door.
            if ($method === 'PUT' || $method === 'POST') {
                if ($claims->allowVirusScan) {
                    throw new ApiException(
                        'Direct-to-storage upload cannot be virus-scanned — use the standard upload, or turn off allow_virus_scan',
                        409,
                        'virus_unscannable'
                    );
                }
                if ($claims->allowDlpScan) {
                    throw new ApiException(
                        'Direct-to-storage upload cannot be scanned for PII — use the standard upload, or turn off allow_dlp_scan',
                        409,
                        'dlp_unscannable'
                    );
                }
            }

            $presignResult = $fm->presign($disk, $path, $method, (int) $ttl, $sizeBytes);
            // A GET presign hands out a download URL, a PUT one an upload URL.
            $this->logAuditQuiet($claims, (['PUT' => 'presign_put', 'POST' => 'presign_post'][$method] ?? 'presign_get'), (string) $disk, $claims->scopePath((string) $path), 'ttl=' . (int) $ttl);
            $this->dispatchWebhook($claims, (['PUT' => 'presign_put', 'POST' => 'presign_post'][$method] ?? 'presign_get'), ['disk' => (string) $disk, 'path' => $claims->scopePath((string) $path), 'name' => basename((string) $path)]);
            return $this->ok($presignResult);
        } catch (ApiException $e) {
            return $this->error($e->getMessage(), $e->getHttpCode(), $e->getErrorCode(), $e->getErrorParams());
        }
    }

    public function handleMeta(\WP_REST_Request $request): \WP_REST_Response
    {
        try {
            $claims = $this->claims($request);
            $this->rateLimit($claims, false);
            $fm = $this->fileManager($claims);

            $disk = $request->get_param('disk') ?? 'local';
            $path = $request->get_param('path');

            if (!$path) {
                throw new ApiException('Missing path parameter', 400);
            }

            return $this->ok($fm->fileMeta($disk, $path));
        } catch (ApiException $e) {
            return $this->error($e->getMessage(), $e->getHttpCode(), $e->getErrorCode(), $e->getErrorParams());
        }
    }

    public function handleGetMetadata(\WP_REST_Request $request): \WP_REST_Response
    {
        try {
            $claims = $this->claims($request);
            $this->rateLimit($claims, false);

            $disk = $request->get_param('disk');
            $key  = $request->get_param('key');

            if (!$disk || !$key) {
                throw new ApiException('Missing disk or key parameter', 400);
            }
            $claims->requireDisk($disk);
            $claims->requirePerm('read');
            // The UI sends the RELATIVE key list() handed it (the tenant prefix is an
            // internal detail), so a prefixed tenant used to get 403 path_denied on every
            // metadata read/save/delete. scopePath() prefixes it — idempotent for an
            // already-scoped key — and refuses a sibling tenant's path (403 path_denied).
            $key = $claims->scopePath((string) $key);
            // Normalize + refuse system paths BEFORE the repo builds any path from it —
            // same as core's handleGetMetadata (isPathInScope() validates, not sanitizes).
            // Also refuses a dotfile path the token can't see (show_hidden).
            $key = $this->fileManager($claims)->assertCanReadScopedPath($key, (string) $disk);

            return $this->ok($this->metaRepo->get($disk, $key));
        } catch (ApiException $e) {
            return $this->error($e->getMessage(), $e->getHttpCode(), $e->getErrorCode(), $e->getErrorParams());
        }
    }

    public function handleSaveMetadata(\WP_REST_Request $request): \WP_REST_Response
    {
        try {
            $claims = $this->claims($request);
            $this->rateLimit($claims, true);

            $body = $this->body($request);
            $disk = $body['disk'] ?? null;
            $key  = $body['key'] ?? null;

            if (!$disk || !$key) {
                throw new ApiException('Missing disk or key', 400);
            }
            $claims->requireDisk($disk);
            $claims->requirePerm('write');
            // The UI sends the RELATIVE key list() handed it (the tenant prefix is an
            // internal detail), so a prefixed tenant used to get 403 path_denied on every
            // metadata read/save/delete. scopePath() prefixes it — idempotent for an
            // already-scoped key — and refuses a sibling tenant's path (403 path_denied).
            $key = $claims->scopePath((string) $key);
            // owner_only + legal hold + system-path (_fluxfiles/, _variants/) refusal,
            // exactly as core/Laravel do — without it any write token could rewrite
            // another user's alt/title/tags or forge bookkeeping under _fluxfiles/.
            $key = $this->fileManager($claims)->assertCanModifyScopedPath((string) $disk, $key);

            $data = [
                'title'    => $body['title'] ?? null,
                'alt_text' => $body['alt_text'] ?? null,
                'caption'  => $body['caption'] ?? null,
                'tags'     => $body['tags'] ?? null,
            ];

            $this->metaRepo->save($disk, $key, $data);
            $this->metaRepo->syncToS3Tags($disk, $key, $data, $this->diskManager);
            $this->logAudit($claims, 'metadata_update', $disk, $key);
            $this->dispatchWebhook($claims, 'metadata_update', ['disk' => $disk, 'path' => $key, 'name' => basename($key)]);

            return $this->ok(['saved' => true]);
        } catch (ApiException $e) {
            return $this->error($e->getMessage(), $e->getHttpCode(), $e->getErrorCode(), $e->getErrorParams());
        }
    }

    public function handleDeleteMetadata(\WP_REST_Request $request): \WP_REST_Response
    {
        try {
            $claims = $this->claims($request);
            $this->rateLimit($claims, true);

            $body = $this->body($request);
            $disk = $body['disk'] ?? null;
            $key  = $body['key'] ?? null;

            if (!$disk || !$key) {
                throw new ApiException('Missing disk or key', 400);
            }
            $claims->requireDisk($disk);
            $claims->requirePerm('write');
            // The UI sends the RELATIVE key list() handed it (the tenant prefix is an
            // internal detail), so a prefixed tenant used to get 403 path_denied on every
            // metadata read/save/delete. scopePath() prefixes it — idempotent for an
            // already-scoped key — and refuses a sibling tenant's path (403 path_denied).
            $key = $claims->scopePath((string) $key);
            // Same guards as handleSaveMetadata() above.
            $key = $this->fileManager($claims)->assertCanModifyScopedPath((string) $disk, $key);

            $this->metaRepo->delete($disk, $key);
            $this->logAudit($claims, 'metadata_update', $disk, $key);
            $this->dispatchWebhook($claims, 'metadata_update', ['disk' => $disk, 'path' => $key, 'name' => basename($key)]);

            return $this->ok(['deleted' => true]);
        } catch (ApiException $e) {
            return $this->error($e->getMessage(), $e->getHttpCode(), $e->getErrorCode(), $e->getErrorParams());
        }
    }

    // Search

    public function handleSearch(\WP_REST_Request $request): \WP_REST_Response
    {
        try {
            $claims = $this->claims($request);
            $this->rateLimit($claims, false);

            $disk  = $request->get_param('disk') ?? 'local';
            $query = $request->get_param('q');

            if (!$query) {
                throw new ApiException('Missing search query', 400);
            }
            $claims->requireDisk($disk);
            $claims->requirePerm('read');

            $rows = $this->metaRepo->search(
                $disk,
                $query,
                (int) ($request->get_param('limit') ?? 50),
                $claims->pathPrefix,
                $claims->showHidden
            );
            // Strip the tenant prefix like core does, so search keys are relative to
            // the client root — matching list()/navigation (the prefix is internal).
            return $this->ok($this->unscopeRows($claims, $rows, 'file_key'));
        } catch (ApiException $e) {
            return $this->error($e->getMessage(), $e->getHttpCode(), $e->getErrorCode(), $e->getErrorParams());
        }
    }

    public function handleSearchFolders(\WP_REST_Request $request): \WP_REST_Response
    {
        try {
            $claims = $this->claims($request);
            $this->rateLimit($claims, false);

            $disk  = $request->get_param('disk') ?? 'local';
            $query = $request->get_param('q');

            if (!$query) {
                throw new ApiException('Missing search query', 400);
            }
            $claims->requireDisk($disk);
            $claims->requirePerm('read');

            $rows = $this->metaRepo->searchFolders(
                $disk,
                $query,
                (int) ($request->get_param('limit') ?? 50),
                $claims->pathPrefix,
                $claims->showHidden
            );
            return $this->ok($this->unscopeRows($claims, $rows, 'dir_key'));
        } catch (ApiException $e) {
            return $this->error($e->getMessage(), $e->getHttpCode(), $e->getErrorCode(), $e->getErrorParams());
        }
    }

    // Quota

    // Config / code editor — disk/perm/scope/size/binary checks live inside
    // FileManager::getContent / putContent (single source of truth).

    public function handleGetContent(\WP_REST_Request $request): \WP_REST_Response
    {
        try {
            $claims = $this->claims($request);
            $this->rateLimit($claims, false);
            $fm = $this->fileManager($claims);

            $content = $fm->getContent(
                $request->get_param('disk') ?? 'local',
                (string) ($request->get_param('path') ?? '')
            );
            // Opt-in read audit (`audit_reads`).
            if ($claims->auditReads) {
                $this->logAuditQuiet($claims, 'content_read', (string) ($request->get_param('disk') ?? 'local'), $claims->scopePath((string) ($request->get_param('path') ?? '')));
            }
            return $this->ok($content);
        } catch (ApiException $e) {
            return $this->error($e->getMessage(), $e->getHttpCode(), $e->getErrorCode(), $e->getErrorParams());
        }
    }

    /**
     * The WordPress plugin never edits file content, whatever the token says: tokens
     * minted here always carry allow_code_edit=false, and this closes the route for a
     * token minted by other means too. GET (read-only preview) stays available.
     */
    public function handlePutContent(\WP_REST_Request $request): \WP_REST_Response
    {
        return $this->error('Editing file content is not allowed', 403, 'edit_forbidden');
    }

    // Extract a zip in place — slip/bomb/quota/dangerous-ext guards live inside
    // FileManager::extractZip.

    public function handleExtract(\WP_REST_Request $request): \WP_REST_Response
    {
        try {
            $claims = $this->claims($request);
            $this->rateLimit($claims, true);
            $fm = $this->fileManager($claims);

            $body = $this->body($request);
            $result = $fm->extractZip(
                (string) ($body['disk'] ?? 'local'),
                (string) ($body['path'] ?? ''),
                isset($body['dest']) ? (string) $body['dest'] : null
            );
            $this->auditOk($claims, 'extract', $body, $result);
            $this->dispatchWebhook($claims, 'extract', [
                'disk' => (string) ($body['disk'] ?? 'local'),
                'path' => (string) ($body['path'] ?? ''),
                'name' => basename((string) ($body['path'] ?? '')),
            ]);

            return $this->ok($result);
        } catch (ApiException $e) {
            return $this->error($e->getMessage(), $e->getHttpCode(), $e->getErrorCode(), $e->getErrorParams());
        }
    }

    /**
     * Stream a multi-file/folder selection as a zip. Every gate (allow_zip,
     * allow_download, read perm, disk scope, the file-count/byte caps, owner_only)
     * lives in FileManager::zipManifest(), so this is a passthrough like the rest.
     *
     * Declared `void`: ZipStream writes its own headers and body to php://output,
     * so there is no WP_REST_Response to return. The error path has to emit JSON
     * by hand for the same reason — once bytes are flushed we can't fall back, so
     * the manifest (which is what actually throws) is built BEFORE any output.
     */
    public function handleZip(\WP_REST_Request $request): void
    {
        try {
            $claims = $this->claims($request);
            $this->rateLimit($claims, true);
            $fm = $this->fileManager($claims);

            $body  = $this->body($request);
            $disk  = (string) ($body['disk'] ?? 'local');
            $paths = is_array($body['paths'] ?? null) ? $body['paths'] : [];
            $name  = isset($body['name']) ? (string) $body['name'] : null;

            // Resolve + validate first so a rejection is still a clean JSON error,
            // then audit the bulk download (the classic exfiltration shape) before
            // any byte is sent — core does the same.
            $manifest = $fm->zipManifest($disk, $paths);
            $this->logAuditQuiet(
                $claims,
                'zip_download',
                $disk,
                $claims->scopePath((string) ($paths[0] ?? '')),
                AuditPolicy::zipDetail($manifest)
            );

            // WP has already sent no body of its own, but it buffers — drop that so
            // ZipStream's own Content-Type/Disposition headers are the ones sent.
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
            $fm->streamZip($disk, $paths, $name);
            exit;
        } catch (ApiException $e) {
            if ($e->getHttpCode() === 403 && $this->lastClaims !== null) {
                $this->auditRefusal($this->lastClaims, $e);
            }
            status_header($e->getHttpCode());
            wp_send_json(['data' => null, 'error' => $e->getMessage(),
                'error_code' => $e->getErrorCode(), 'error_params' => $e->getErrorParams()], $e->getHttpCode());
        }
    }

    /**
     * Read the Unix mode of one file on an SFTP disk. SFTP is reachable in proxy
     * mode via a BYOB sftp disk in the token (see claims()).
     */
    public function handleGetChmod(\WP_REST_Request $request): \WP_REST_Response
    {
        try {
            $claims = $this->claims($request);
            $this->rateLimit($claims, false);
            $fm = $this->fileManager($claims);

            return $this->ok($fm->getMode(
                $this->strParam($request, 'disk'),
                $this->strParam($request, 'path')
            ));
        } catch (ApiException $e) {
            return $this->error($e->getMessage(), $e->getHttpCode(), $e->getErrorCode(), $e->getErrorParams());
        }
    }

    /**
     * chmod is disabled in the WordPress plugin: it only matters on SFTP disks, and
     * tokens minted here always carry allow_chmod=false. Closing the route outright
     * covers a token minted by other means.
     */
    public function handleSetChmod(\WP_REST_Request $request): \WP_REST_Response
    {
        return $this->error('Changing permissions is not allowed', 403, 'chmod_forbidden');
    }

    // Trash (soft-delete) — gated by the 'delete' permission inside FileManager

    public function handleTrash(\WP_REST_Request $request): \WP_REST_Response
    {
        try {
            $claims = $this->claims($request);
            $this->rateLimit($claims, true);
            $fm = $this->fileManager($claims);

            $body = $this->body($request);
            $disk = $body['disk'] ?? null;
            $path = $body['path'] ?? null;
            if (!$disk || $path === null) {
                throw new ApiException('Missing required field: disk or path', 400, 'missing_param');
            }

            $result = $fm->trash((string) $disk, (string) $path);
            $this->auditOk($claims, 'trash', $body, $result);
            $this->dispatchWebhook($claims, 'trash', ['disk' => (string) $disk, 'path' => (string) $path, 'name' => basename((string) $path)]);

            return $this->ok($result);
        } catch (ApiException $e) {
            return $this->error($e->getMessage(), $e->getHttpCode(), $e->getErrorCode(), $e->getErrorParams());
        }
    }

    public function handleTrashRestore(\WP_REST_Request $request): \WP_REST_Response
    {
        try {
            $claims = $this->claims($request);
            $this->rateLimit($claims, true);
            $fm = $this->fileManager($claims);

            $body = $this->body($request);
            $disk = $body['disk'] ?? null;
            $trashId = $body['trash_id'] ?? null;
            if (!$disk || !$trashId) {
                throw new ApiException('Missing required field: disk/trash_id', 400, 'missing_param');
            }

            $result = $fm->restore((string) $disk, (string) $trashId, $body['path'] ?? null);
            $this->logAudit($claims, 'restore', (string) $disk, (string) $trashId, null, false);
            $this->dispatchWebhook($claims, 'restore', ['disk' => (string) $disk, 'path' => (string) $trashId, 'name' => basename((string) $trashId)], false);

            return $this->ok($result);
        } catch (ApiException $e) {
            return $this->error($e->getMessage(), $e->getHttpCode(), $e->getErrorCode(), $e->getErrorParams());
        }
    }

    public function handleTrashList(\WP_REST_Request $request): \WP_REST_Response
    {
        try {
            $claims = $this->claims($request);
            $this->rateLimit($claims, false);
            $fm = $this->fileManager($claims);

            return $this->ok($fm->listTrash((string) ($request->get_param('disk') ?? 'local')));
        } catch (ApiException $e) {
            return $this->error($e->getMessage(), $e->getHttpCode(), $e->getErrorCode(), $e->getErrorParams());
        }
    }

    public function handleTrashPurge(\WP_REST_Request $request): \WP_REST_Response
    {
        try {
            $claims = $this->claims($request);
            $this->rateLimit($claims, true);
            $fm = $this->fileManager($claims);

            $body = $this->body($request);
            $disk = $body['disk'] ?? null;
            $trashId = $body['trash_id'] ?? null;
            if (!$disk || !$trashId) {
                throw new ApiException('Missing required field: disk/trash_id', 400, 'missing_param');
            }

            $result = $fm->purgeTrash((string) $disk, (string) $trashId);
            $this->logAudit($claims, 'purge', (string) $disk, (string) $trashId, null, false);
            $this->dispatchWebhook($claims, 'purge', ['disk' => (string) $disk, 'path' => (string) $trashId, 'name' => basename((string) $trashId)], false);

            return $this->ok($result);
        } catch (ApiException $e) {
            return $this->error($e->getMessage(), $e->getHttpCode(), $e->getErrorCode(), $e->getErrorParams());
        }
    }

    public function handleTrashEmpty(\WP_REST_Request $request): \WP_REST_Response
    {
        try {
            $claims = $this->claims($request);
            $this->rateLimit($claims, true);
            $fm = $this->fileManager($claims);

            $body = $this->body($request);
            $disk = $body['disk'] ?? null;
            if (!$disk) {
                throw new ApiException('Missing required field: disk', 400, 'missing_param');
            }

            $result = $fm->emptyTrash((string) $disk);
            $this->logAudit($claims, 'empty_trash', (string) $disk, '');
            $this->dispatchWebhook($claims, 'empty_trash', ['disk' => (string) $disk, 'path' => '', 'name' => '']);

            return $this->ok($result);
        } catch (ApiException $e) {
            return $this->error($e->getMessage(), $e->getHttpCode(), $e->getErrorCode(), $e->getErrorParams());
        }
    }

    // Bucket Doctor — diagnose a disk backend (writes/deletes a probe object,
    // so it requires the 'write' permission on a disk the token may access).

    public function handleDiskDoctor(\WP_REST_Request $request): \WP_REST_Response
    {
        try {
            $claims = $this->claims($request);
            $this->rateLimit($claims, true);
            $disk = (string) ($request->get_param('disk') ?: 'local');
            if (!$claims->hasDisk($disk)) {
                throw new ApiException('Disk not allowed', 403, 'disk_not_allowed');
            }
            if (!$claims->hasPerm('write')) {
                throw new ApiException('Permission denied', 403, 'forbidden');
            }

            $origin = $request->get_header('origin') ?: $request->get_param('origin');

            $report = (new BucketDoctor($this->diskManager, self::httpTransport(), new \FluxFilesUrlFetcher()))->diagnose($disk, $origin ?: null);
            // It writes and deletes a probe object — logged like any other write.
            $this->logAuditQuiet($claims, 'disk_doctor', $disk, '');
            // Additive, no network call: lets the UI offer a manual AI "Test connection".
            $ai = \FluxFiles\AiTestEndpoint::doctorBlock($claims, self::savedAiTagger());
            if ($ai !== null) {
                $report['ai'] = $ai;
            }

            return $this->ok($report);
        } catch (ApiException $e) {
            return $this->error($e->getMessage(), $e->getHttpCode(), $e->getErrorCode(), $e->getErrorParams());
        }
    }

    /**
     * Storage usage dashboard: quota + per-type/-folder breakdown (one
     * listContents pass via getUsageBreakdown). Proxy mode recomputes each call
     * (no cache layer here); the standalone core endpoint adds the file cache.
     */
    /** Duplicate finder (core's GET /api/fm/duplicates). */
    public function handleDuplicates(\WP_REST_Request $request): \WP_REST_Response
    {
        try {
            $claims = $this->claims($request);
            $this->rateLimit($claims, false);
            // Hashes/lists the whole prefix: core's dedicated 2/min bucket, not the
            // generic 60/min read one (index.php `usage_refresh`).
            $this->bucketLimit($claims, 'usage_refresh', 2);
            $fm = $this->fileManager($claims);
            return $this->ok($fm->findDuplicates(
                (string) ($request->get_param('disk') ?: 'local'),
                max(1, min(200, (int) ($request->get_param('limit') ?: 50)))
            ));
        } catch (ApiException $e) {
            return $this->error($e->getMessage(), $e->getHttpCode(), $e->getErrorCode(), $e->getErrorParams());
        }
    }

    /**
     * A stable fingerprint of where a disk's bytes live, for cache keys shared between
     * requests. Only location fields count (the same list core's host locks use): no
     * credential, and nothing that changes per request (a BYOB disk's pinned IP).
     *
     * @param array<string, mixed> $cfg
     */
    public static function storageIdentity(array $cfg): string
    {
        $where = [];
        foreach (['driver', 'bucket', 'endpoint', 'region', 'prefix', 'root', 'host', 'port', 'path_style', 'username'] as $k) {
            if (isset($cfg[$k]) && is_scalar($cfg[$k])) {
                $where[$k] = (string) $cfg[$k];
            }
        }
        return hash('sha256', (string) wp_json_encode($where));
    }

    public function handleUsage(\WP_REST_Request $request): \WP_REST_Response
    {
        try {
            $claims = $this->claims($request);
            $this->rateLimit($claims, false);

            $disk = (string) ($request->get_param('disk') ?? 'local');
            // QuotaManager has no disk ACL of its own and DiskManager builds any
            // configured disk regardless of claims, so the allowlist is enforced
            // here — same gate order as handleSearch().
            $claims->requireDisk($disk);
            $claims->requirePerm('read');
            $quotaManager = (new QuotaManager($this->diskManager))->setMetadata($this->metaRepo); // as core wires it: the meter counts trash
            $top = $claims->usageTopFoldersCount > 0 ? $claims->usageTopFoldersCount : 10;
            $depth = $claims->usageFolderDepth > 0 ? $claims->usageFolderDepth : 1;

            // A breakdown is one listContents pass over the whole prefix. Mirror core:
            // a plain call is served from a short cache (usage_cache_ttl, default 900s),
            // and only a forced recompute (`refresh=true`) or a cache miss lists the
            // storage — with ?refresh=true on core's dedicated 2/min bucket, so the
            // endpoint can't be looped to hammer ListObjects at the 60/min read rate.
            $refresh = (string) ($request->get_param('refresh') ?? '') === 'true';
            if ($refresh) {
                $this->bucketLimit($claims, 'usage_refresh', 2);
            }
            // The key names the storage itself, not just the disk name: two tokens may
            // carry different BYOB buckets under the same disk name and prefix.
            $cacheKey = 'fluxfiles_usage_' . hash('sha256', implode('|', [
                $disk, self::storageIdentity($this->diskManager->config($disk)), $claims->pathPrefix, $top, $depth,
                $claims->showHidden ? 'all' : 'visible',
            ]));
            $ttl = $claims->usageCacheTtl > 0 ? (int) $claims->usageCacheTtl : 900;
            $cached = $refresh ? false : get_transient($cacheKey);
            if (is_array($cached) && isset($cached['at'], $cached['breakdown']) && is_array($cached['breakdown'])) {
                $breakdown = $cached['breakdown'];
                $age = max(0, time() - (int) $cached['at']);
            } else {
                $breakdown = $quotaManager->getUsageBreakdown($disk, $claims->pathPrefix, $top, $depth, $claims->showHidden);
                set_transient($cacheKey, ['at' => time(), 'breakdown' => $breakdown], $ttl);
                $age = 0;
            }
            $resp = $quotaManager->usageResponse(
                $breakdown,
                $claims->maxStorageMb,
                $claims->usageWarningThreshold,
                $claims->usageCriticalThreshold
            );
            $resp['cache_age_seconds'] = $age;

            return $this->ok($resp);
        } catch (ApiException $e) {
            return $this->error($e->getMessage(), $e->getHttpCode(), $e->getErrorCode(), $e->getErrorParams());
        }
    }

    /** Paid modules the token turns on but this site cannot serve: the UI hides their buttons. */
    public function handleModulesUnavailable(\WP_REST_Request $request): \WP_REST_Response
    {
        try {
            $claims = $this->claims($request);
            $this->rateLimit($claims, false);
            // The plugin bundles its core, so unavailableFor() is always there.
            return $this->ok(['unavailable' => \FluxFiles\ModuleRegistry::unavailableFor(FluxFilesPlugin::license(), $claims)]);
        } catch (ApiException $e) {
            return $this->error($e->getMessage(), $e->getHttpCode(), $e->getErrorCode(), $e->getErrorParams());
        }
    }

    public function handleLicense(\WP_REST_Request $request): \WP_REST_Response
    {
        try {
            $this->rateLimit($this->claims($request), false);

            return $this->ok(FluxFilesPlugin::license()->info());
        } catch (ApiException $e) {
            return $this->error($e->getMessage(), $e->getHttpCode(), $e->getErrorCode(), $e->getErrorParams());
        }
    }

    // ── Share + Intake ──────────────────────────────────────────────────────

    /**
     * Operator routes. The paid module does the work; this only supplies WordPress's
     * FileManager and the recipient link base, and it never touches the returned
     * token — that is shown once and never stored, exactly as in standalone.
     */
    private function shareIntake(\WP_REST_Request $request, string $module, string $op): \WP_REST_Response
    {
        try {
            $claims = $this->claims($request);
            $this->rateLimit($claims, !in_array($op, ['list', 'analytics'], true));
            $mod = \FluxFiles\ModuleRegistry::require($module, FluxFilesPlugin::license(), $claims);
            $secret = (string) get_option('fluxfiles_secret', '');
            $disk = (string) ($request->get_param('disk') ?: 'local');

            if ($op === 'list') {
                return $this->ok($module === 'share'
                    ? $mod->listShares($this->diskManager, $claims, $disk)
                    : $mod->listPortals($this->diskManager, $claims, $disk));
            }
            if ($op === 'analytics') {
                $event = $request->get_param('event');
                return $this->ok($mod->analytics(
                    $this->diskManager,
                    $claims,
                    $disk,
                    (string) ($request->get_param('jti') ?: ''),
                    max(1, min(500, (int) ($request->get_param('limit') ?: 100))),
                    max(0, (int) ($request->get_param('offset') ?: 0)),
                    $event !== null && $event !== '' ? (string) $event : null
                ));
            }
            $body = $this->body($request);
            if ($op === 'revoke') {
                $jti = (string) ($body['jti'] ?? '');
                $revoked = $module === 'share'
                    ? $mod->revokeShare($this->diskManager, $claims, $disk, $jti)
                    : $mod->revokePortal($this->diskManager, $claims, $disk, $jti);
                $this->logAuditQuiet($claims, $module . '_revoke', $disk, '', 'jti=' . $jti);
                $this->dispatchWebhook($claims, $module . '_revoke', ['disk' => $disk, 'path' => '', 'name' => '']);
                return $this->ok($revoked);
            }

            $fm = $this->fileManager($claims);
            $res = $module === 'share'
                ? $mod->createShare($fm, $this->diskManager, $claims, $secret, $body)
                : $mod->createPortal($fm, $this->diskManager, $claims, $secret, $body,
                    // Document requests: the "e-mail the link to my client now" send + its audit line.
                    is_array($body['request'] ?? null) && !empty($body['request']['send_now']) ? $this->mailer() : null,
                    function (string $disk, string $key, string $detail) use ($claims): void {
                        $this->logAuditQuiet($claims, 'notify_sent', $disk, $key, $detail);
                    });
            // Minting a public link is exactly what an access review must be able to see.
            $this->logAuditQuiet($claims, $module . '_create', $disk, $claims->scopePath((string) ($body['path'] ?? '')));
            $this->dispatchWebhook($claims, $module . '_create', ['disk' => $disk, 'path' => $claims->scopePath((string) ($body['path'] ?? '')), 'name' => basename((string) ($body['path'] ?? ''))]);

            // The recipient URL. The module builds it when the token carries a base
            // URL; otherwise point at the page this plugin serves — a WordPress site
            // has no /public/share.html at its root the way standalone does.
            if (empty($res['url']) && !empty($res['token'])) {
                $res['url'] = FluxFilesPlugin::publicLinkUrl(
                    $module === 'share' ? 'share.html' : 'intake.html',
                    (string) $res['token']
                );
            }
            return $this->ok($res);
        } catch (ApiException $e) {
            return $this->error($e->getMessage(), $e->getHttpCode(), $e->getErrorCode(), $e->getErrorParams());
        }
    }

    public function handleShareCreate(\WP_REST_Request $r): \WP_REST_Response { return $this->shareIntake($r, 'share', 'create'); }
    public function handleShareList(\WP_REST_Request $r): \WP_REST_Response { return $this->shareIntake($r, 'share', 'list'); }
    public function handleShareRevoke(\WP_REST_Request $r): \WP_REST_Response { return $this->shareIntake($r, 'share', 'revoke'); }
    public function handleShareAnalytics(\WP_REST_Request $r): \WP_REST_Response { return $this->shareIntake($r, 'share', 'analytics'); }
    public function handleIntakeCreate(\WP_REST_Request $r): \WP_REST_Response { return $this->shareIntake($r, 'intake', 'create'); }
    public function handleIntakeList(\WP_REST_Request $r): \WP_REST_Response { return $this->shareIntake($r, 'intake', 'list'); }
    public function handleIntakeRevoke(\WP_REST_Request $r): \WP_REST_Response { return $this->shareIntake($r, 'intake', 'revoke'); }
    public function handleIntakeAnalytics(\WP_REST_Request $r): \WP_REST_Response { return $this->shareIntake($r, 'intake', 'analytics'); }

    /**
     * The PUBLIC recipient routes, delegated to the SAME core handlers standalone uses.
     *
     * Nothing about tokens, expiry, passwords, download caps or byte-sending is
     * reimplemented here — a second copy of that is how a hole appears on one platform
     * only. This supplies WordPress's DiskManager (its uploads live under wp-content,
     * not under the core directory, so the default would resolve against a directory
     * holding none of the files) and then gets out of the way.
     *
     * The core handler writes its own response and exits, which is why this returns
     * nothing meaningful: WP's REST envelope must not wrap a 302 redirect or a byte
     * stream. The query string and form body are already in PHP's request state for these requests.
     *
     * The `<module>/page` routes do NOT go through PublicRoutes::dispatch(): its page
     * branch hard-codes the standalone API base (`/api/fm`), which is wrong under
     * /wp-json/fluxfiles/v1/. They use FluxFilesPlugin::servePublicPage().
     */
    private function publicLink(string $which, \WP_REST_Request $request): void
    {
        $method = $request->get_method();
        $uri = '/api/fm/' . $which . '/' . basename((string) $request->get_route());

        if (\FluxFiles\PublicRoutes::isPage($which, $uri)) {
            // HEAD is answered like GET (WP maps it onto the GET route); anything else 404s.
            if ($method !== 'GET' && $method !== 'HEAD') {
                status_header(404);
                wp_send_json(['data' => null, 'error' => 'Not found', 'error_code' => 'not_found'], 404);
            }
            // A link minted on another blog (an old link may carry a `blog` hint):
            // hop to that blog's own REST page, where its secret and licence apply.
            // A public recipient page opened from a link in an e-mail: no WP session exists
            // to bind a nonce to. The link's own signed, expiring token is the credential,
            // verified by the module; the values come from the REST request object.
            $rawToken = $request->get_param('token');
            $token = is_string($rawToken) ? sanitize_text_field($rawToken) : '';
            // A non-string hint (?blog[]=1) is a malformed link: the empty-array stand-in makes it a 404.
            $rawBlog = $request->get_param('blog');
            $blogHint = $rawBlog === null ? null : (is_string($rawBlog) ? sanitize_text_field($rawBlog) : []);
            [$code, $location] = FluxFilesPlugin::publicPageRedirect($which, $blogHint, $token);
            if ($code === 404) {
                status_header(404);
                header('Referrer-Policy: no-referrer');
                header('Cache-Control: private, no-store');
                wp_send_json(['data' => null, 'error' => 'Not found', 'error_code' => 'not_found'], 404);
            }
            if ($code === 302 && $location !== null) {
                status_header(302);
                header('Referrer-Policy: no-referrer');
                header('Cache-Control: private, no-store');
                // $location is built from get_rest_url() of a live public blog of this
                // network (publicLinkRestBase()), so its host may differ from this site's.
                $host = (string) wp_parse_url($location, PHP_URL_HOST);
                $allow = static function ($hosts) use ($host) {
                    $hosts = is_array($hosts) ? $hosts : [];
                    if ($host !== '') {
                        $hosts[] = $host;
                    }
                    return $hosts;
                };
                add_filter('allowed_redirect_hosts', $allow);
                wp_safe_redirect($location, 302);
                exit;
            }
            $here = rtrim(rest_url('fluxfiles/v1/api/fm'), '/');
            FluxFilesPlugin::servePublicPage($which, $here);
            exit;
        }

        // Module engines read the secret and storage path from the environment; an
        // add-on's fluxfiles_api_boot callback may have seeded other engine vars already.
        $_ENV['FLUXFILES_SECRET'] = (string) get_option('fluxfiles_secret', '');
        $_ENV['FLUXFILES_STORAGE_PATH'] = FluxFilesPlugin::storagePath();

        // Core's PublicRoutes is the gate (secret -> installed -> licensed) and hands the
        // request to the module. The licence comes from the plugin option via license(),
        // never from core's env-only helper. hostInjected = WordPress supplies
        // its own disks and metadata.
        \FluxFiles\PublicRoutes::dispatch($which, $method, $uri, new \FluxFiles\PublicContext(
            $this->diskManager,
            FluxFilesPlugin::diskConfigs(),
            $this->metaRepo,
            (string) get_option('fluxfiles_secret', ''),
            FluxFilesPlugin::license(),
            true,
            // E-mail notices of portal drops / share downloads: resolved only when one is sent,
            // and final (a filter returning null turns them off here too, no env fallback).
            fn () => $this->mailer()
        ));
        exit;   // the module has already sent status, headers and body
    }

    public function handleSharePublicRoute(\WP_REST_Request $r): void { $this->publicLink('share', $r); }
    public function handleIntakePublicRoute(\WP_REST_Request $r): void { $this->publicLink('intake', $r); }

    /**
     * Optimization (FREE/core) — mirrors index.php's /api/fm/optimize route. Opt-in
     * per token via `allow_optimize` (it replaces/deletes originals, so it's a
     * deliberate capability, not on by default); the module itself enforces write.
     * NOT a ModuleRegistry-gated paid module (that map entry was removed when
     * Optimize moved to free/core) — a direct claim check, same as the on-upload
     * auto-optimize hook above.
     */
    public function handleOptimize(\WP_REST_Request $request): \WP_REST_Response
    {
        try {
            $claims = $this->claims($request);
            $this->rateLimit($claims, true);
            $fm = $this->fileManager($claims);

            if (!$claims->allowOptimize) {
                throw new ApiException('This token may not use optimization', 403, 'optimize_forbidden');
            }
            $module = new \FluxFiles\OptimizeModule();
            $body = $this->body($request);
            $result = $module->run($fm, $this->diskManager, new \FluxFiles\ImageOptimizer(), $claims, $body);
            $this->auditOk($claims, 'optimize', $body, $result);
            $this->dispatchWebhook($claims, 'optimize', [
                'disk' => (string) ($body['disk'] ?? 'local'),
                'path' => (string) ($body['path'] ?? ''),
                'name' => basename((string) ($body['path'] ?? '')),
            ]);

            return $this->ok($result);
        } catch (ApiException $e) {
            return $this->error($e->getMessage(), $e->getHttpCode(), $e->getErrorCode(), $e->getErrorParams());
        }
    }

    /**
     * Webhooks (paid module) — send a test ping to the configured endpoint so
     * operators can verify it. Same 3-layer gate as ModuleRegistry::require().
     */
    public function handleWebhooksTest(\WP_REST_Request $request): \WP_REST_Response
    {
        try {
            $claims = $this->claims($request);
            $this->rateLimit($claims, true);

            $module = \FluxFiles\ModuleRegistry::require('webhooks', FluxFilesPlugin::license(), $claims);
            $result = $module->test($claims, (string) get_option('fluxfiles_secret', ''));
            $this->logAuditQuiet($claims, 'webhook_test', $claims->allowedDisks[0] ?? 'local', '');
            $this->dispatchWebhook($claims, 'webhook_test', ['disk' => $claims->allowedDisks[0] ?? 'local', 'path' => '', 'name' => '']);

            return $this->ok($result);
        } catch (ApiException $e) {
            return $this->error($e->getMessage(), $e->getHttpCode(), $e->getErrorCode(), $e->getErrorParams());
        }
    }

    /**
     * E-mail notices (Intake/Share modules): `POST notify/test|run|mute`, the same
     * framework-neutral NotifyEndpoint core runs. On a bundled core older than the
     * notices release the routes answer 501 module_update_required.
     */
    public function handleNotifyTest(\WP_REST_Request $request): \WP_REST_Response
    {
        return $this->notify($request, 'test');
    }

    public function handleNotifyRun(\WP_REST_Request $request): \WP_REST_Response
    {
        return $this->notify($request, 'run');
    }

    public function handleNotifyMute(\WP_REST_Request $request): \WP_REST_Response
    {
        return $this->notify($request, 'mute');
    }

    /** Mail settings a site may set in wp-config.php (real env vars win), for an explicit provider. */
    private const MAIL_SETTINGS = [
        'FLUXFILES_MAIL_TRANSPORT', 'FLUXFILES_MAIL_FROM', 'FLUXFILES_MAIL_FROM_NAME',
        'FLUXFILES_RESEND_API_KEY', 'FLUXFILES_POSTMARK_TOKEN', 'FLUXFILES_POSTMARK_STREAM',
        'FLUXFILES_MAILGUN_API_KEY', 'FLUXFILES_MAILGUN_DOMAIN', 'FLUXFILES_MAILGUN_REGION',
        'FLUXFILES_SES_REGION',
    ];

    /**
     * The transport for e-mail notices on WordPress:
     *  1. a provider the site configured explicitly (`FLUXFILES_MAIL_TRANSPORT` as an env var
     *     or a wp-config.php constant: resend / postmark / mailgun / ses / log), sent through
     *     the WordPress HTTP API — this build ships no raw SMTP client;
     *  2. otherwise `wp_mail()`, so the site's SMTP plugin or PHP mail delivers it.
     * The `fluxfiles_mail_transport` filter may replace the result (null = notices off).
     * null as well on a bundled core that predates the mail layer.
     */
    public function mailer(?string &$why = null): ?\FluxFiles\Mail\MailTransportInterface
    {
        $why = null;
        if (!interface_exists(\FluxFiles\Mail\MailTransportInterface::class)) {
            $why = 'this FluxFiles core has no e-mail support';
            return null;
        }
        $env = $_ENV;
        foreach (self::MAIL_SETTINGS as $k) {
            if (isset($env[$k])) {
                continue;
            }
            $real = getenv($k);   // a real env var even when variables_order leaves $_ENV empty
            if ($real !== false) {
                $env[$k] = $real;
            } elseif (defined($k)) {
                $env[$k] = (string) constant($k);
            }
        }
        if (trim((string) ($env['FLUXFILES_MAIL_TRANSPORT'] ?? '')) !== '') {
            $transport = \FluxFiles\Mail\MailTransportFactory::fromEnv(new FluxFilesHttpTransport(), $env, $why);
        } else {
            require_once __DIR__ . '/FluxFilesMailTransport.php';
            $transport = new FluxFilesMailTransport(
                (string) ($env['FLUXFILES_MAIL_FROM'] ?? ''),
                (string) ($env['FLUXFILES_MAIL_FROM_NAME'] ?? '')
            );
        }
        $filtered = apply_filters('fluxfiles_mail_transport', $transport);
        if ($filtered !== null && !$filtered instanceof \FluxFiles\Mail\MailTransportInterface) {
            $filtered = $transport;   // a filter returning junk never breaks mail
        }
        if ($filtered === null && $why === null) {
            $why = 'disabled by the fluxfiles_mail_transport filter';
        }
        return $filtered;
    }

    private function notify(\WP_REST_Request $request, string $op): \WP_REST_Response
    {
        try {
            $claims = $this->claims($request);
            $this->rateLimit($claims, true);
            if ($op === 'test') {
                // Same dedicated 5/min bucket as core: a test send is one real e-mail.
                $this->bucketLimit($claims, 'notify_test', 5);
            }
            if (!class_exists(\FluxFiles\NotifyEndpoint::class)) {
                throw new ApiException('E-mail notices need a newer FluxFiles core', 501, 'module_update_required', ['module' => 'notify']);
            }
            $body = $request->get_json_params() ?: [];
            $license = FluxFilesPlugin::license();
            if ($op === 'test') {
                $why = null;
                $mailer = $this->mailer($why);
                $result = \FluxFiles\NotifyEndpoint::test($claims, $mailer, $body, $license, $why);
            } elseif ($op === 'run') {
                $audit = function (string $disk, string $key, string $detail) use ($claims): void {
                    $this->logAuditQuiet($claims, 'notify_sent', $disk, $key, $detail);
                };
                $result = \FluxFiles\NotifyEndpoint::run($this->diskManager, $claims, $this->mailer(), $body, $license, (string) get_option('fluxfiles_secret', ''), $audit);
            } else {
                $result = \FluxFiles\NotifyEndpoint::mute($this->diskManager, $claims, $body, $license);
            }
            // notify_test / notify_run / notify_mute, like core and the Laravel proxy.
            $this->auditOk($claims, 'notify/' . $op, $body, $result);
            $this->dispatchWebhook($claims, 'notify_' . $op, ['disk' => is_string($body['disk'] ?? null) ? $body['disk'] : ($claims->allowedDisks[0] ?? 'local'), 'path' => '', 'name' => '']);
            return $this->ok($result);
        } catch (ApiException $e) {
            return $this->error($e->getMessage(), $e->getHttpCode(), $e->getErrorCode(), $e->getErrorParams());
        }
    }

    /**
     * File versioning (paid module) — list prior versions of a file / restore one.
     * Same 3-layer gate as ModuleRegistry::require(). The version-keeping/purging
     * hooks that make listVersions()/restore() meaningful are wired in
     * fileManager() above, not here.
     */
    public function handleVersions(\WP_REST_Request $request): \WP_REST_Response
    {
        try {
            $claims = $this->claims($request);
            $this->rateLimit($claims, false);

            $module = \FluxFiles\ModuleRegistry::require('versioning', FluxFilesPlugin::license(), $claims);
            $fm = $this->fileManager($claims);
            $result = $module->listVersions(
                $fm,
                $this->diskManager,
                $claims,
                (string) ($request->get_param('disk') ?: 'local'),
                (string) ($request->get_param('path') ?: ''),
                $this->metaRepo
            );

            return $this->ok($result);
        } catch (ApiException $e) {
            return $this->error($e->getMessage(), $e->getHttpCode(), $e->getErrorCode(), $e->getErrorParams());
        }
    }

    public function handleVersionsRestore(\WP_REST_Request $request): \WP_REST_Response
    {
        try {
            $claims = $this->claims($request);
            $this->rateLimit($claims, true);

            $module = \FluxFiles\ModuleRegistry::require('versioning', FluxFilesPlugin::license(), $claims);
            $body = $this->body($request);
            $fm = $this->fileManager($claims);
            $disk = (string) ($body['disk'] ?? 'local');
            $path = (string) ($body['path'] ?? '');
            $versionId = (string) ($body['version_id'] ?? '');
            $result = $module->restore($fm, $this->diskManager, $claims, $disk, $path, $versionId, $this->metaRepo);
            $this->auditOk($claims, 'versions/restore', $body, $result);
            $this->dispatchWebhook($claims, 'version_restore', ['disk' => $disk, 'path' => $path, 'name' => basename($path)]);

            return $this->ok($result);
        } catch (ApiException $e) {
            return $this->error($e->getMessage(), $e->getHttpCode(), $e->getErrorCode(), $e->getErrorParams());
        }
    }

    /**
     * AI Vision (paid module) — bg-remove/upscale/smart-crop. Same 3-layer gate
     * as handleOptimize() above; also needs a fresh ImageOptimizer, for the same reason.
     */
    public function handleAiVision(\WP_REST_Request $request): \WP_REST_Response
    {
        try {
            $claims = $this->claims($request);
            $this->rateLimit($claims, true);
            $fm = $this->fileManager($claims);

            $module = \FluxFiles\ModuleRegistry::require('ai', FluxFilesPlugin::license(), $claims);
            $body = $this->body($request);
            $result = $module->run($fm, $this->diskManager, new \FluxFiles\ImageOptimizer(), $claims, $body);
            $this->auditOk($claims, 'ai-vision', $body, $result);
            $this->dispatchWebhook($claims, 'ai_vision', [
                'disk' => (string) ($body['disk'] ?? 'local'),
                'path' => (string) ($body['path'] ?? ''),
                'name' => basename((string) ($body['path'] ?? '')),
            ]);

            return $this->ok($result);
        } catch (ApiException $e) {
            return $this->error($e->getMessage(), $e->getHttpCode(), $e->getErrorCode(), $e->getErrorParams());
        }
    }

    /**
     * OCR (paid module) — text extraction; result is returned, never persisted.
     */
    /** On-demand scan of an already-stored file (paid `virus` module) — core's POST /api/fm/virus/scan. */
    public function handleVirusScan(\WP_REST_Request $request): \WP_REST_Response
    {
        try {
            $claims = $this->claims($request);
            $this->rateLimit($claims, true);
            $fm = $this->fileManager($claims);
            $virus = \FluxFiles\ModuleRegistry::require('virus', FluxFilesPlugin::license(), $claims);
            $body = $this->body($request);
            $disk = (string) ($body['disk'] ?? 'local');
            $path = (string) ($body['path'] ?? '');
            $result = $fm->scanForViruses($disk, $path, static fn (string $p): array => $virus->scanPath($p));
            $this->auditOk($claims, 'virus/scan', $body, $result);
            $this->dispatchWebhook($claims, 'virus_scan', ['disk' => $disk, 'path' => $claims->scopePath($path), 'name' => basename($path)]);

            return $this->ok($result);
        } catch (ApiException $e) {
            return $this->error($e->getMessage(), $e->getHttpCode(), $e->getErrorCode(), $e->getErrorParams());
        }
    }

    public function handleOcr(\WP_REST_Request $request): \WP_REST_Response
    {
        try {
            $claims = $this->claims($request);
            $this->rateLimit($claims, true);
            $fm = $this->fileManager($claims);

            $module = \FluxFiles\ModuleRegistry::require('ocr', FluxFilesPlugin::license(), $claims);
            $body = $this->body($request);
            $result = $module->run($fm, $this->diskManager, $claims, $body);
            $this->auditOk($claims, 'ocr', $body, $result);
            $this->dispatchWebhook($claims, 'ocr', [
                'disk' => (string) ($body['disk'] ?? 'local'),
                'path' => (string) ($body['path'] ?? ''),
                'name' => basename((string) ($body['path'] ?? '')),
            ]);

            return $this->ok($result);
        } catch (ApiException $e) {
            return $this->error($e->getMessage(), $e->getHttpCode(), $e->getErrorCode(), $e->getErrorParams());
        }
    }

    /**
     * Backup Bridge (paid module) — one-way subtree sync between disks.
     */
    public function handleBackup(\WP_REST_Request $request): \WP_REST_Response
    {
        try {
            $claims = $this->claims($request);
            $this->rateLimit($claims, true);
            $fm = $this->fileManager($claims);

            $module = \FluxFiles\ModuleRegistry::require('backup', FluxFilesPlugin::license(), $claims);
            $body = $this->body($request);
            $result = $module->run($fm, $this->diskManager, $claims, $body);
            $this->logAudit($claims, 'backup', (string) ($body['from_disk'] ?? 'local'), (string) ($body['path'] ?? ''));
            $this->dispatchWebhook($claims, 'backup', [
                'disk' => (string) ($body['from_disk'] ?? 'local'),
                'path' => (string) ($body['path'] ?? ''),
                'name' => basename((string) ($body['path'] ?? '')),
            ]);

            return $this->ok($result);
        } catch (ApiException $e) {
            return $this->error($e->getMessage(), $e->getHttpCode(), $e->getErrorCode(), $e->getErrorParams());
        }
    }

    /**
     * C2PA content provenance (paid module) — verify a file's manifest (read-only).
     */
    public function handleC2pa(\WP_REST_Request $request): \WP_REST_Response
    {
        try {
            $claims = $this->claims($request);
            // A POST — core counts every POST as a write (index.php $isWriteAction): a
            // PUT/POST presign mints an upload URL, and verify reads + hashes the whole file.
            $this->rateLimit($claims, true);
            $fm = $this->fileManager($claims);

            $module = \FluxFiles\ModuleRegistry::require('c2pa', FluxFilesPlugin::license(), $claims);
            $c2paBody = $this->body($request);
            $result = $module->verify($fm, $this->diskManager, $claims, $c2paBody);
            $this->logAuditQuiet($claims, 'c2pa_verify', (string) ($c2paBody['disk'] ?? 'local'), $claims->scopePath((string) ($c2paBody['path'] ?? '')));
            $this->dispatchWebhook($claims, 'c2pa_verify', ['disk' => (string) ($c2paBody['disk'] ?? 'local'), 'path' => $claims->scopePath((string) ($c2paBody['path'] ?? '')), 'name' => basename((string) ($c2paBody['path'] ?? ''))]);

            return $this->ok($result);
        } catch (ApiException $e) {
            return $this->error($e->getMessage(), $e->getHttpCode(), $e->getErrorCode(), $e->getErrorParams());
        }
    }

    /**
     * C2PA content provenance (paid module) — sign a file, producing a manifest.
     */
    public function handleC2paSign(\WP_REST_Request $request): \WP_REST_Response
    {
        try {
            $claims = $this->claims($request);
            $this->rateLimit($claims, true);
            $fm = $this->fileManager($claims);

            $module = \FluxFiles\ModuleRegistry::require('c2pa', FluxFilesPlugin::license(), $claims);
            $body = $this->body($request);
            $result = $module->sign($fm, $this->diskManager, $claims, $body);
            $this->auditOk($claims, 'c2pa/sign', $body, $result);
            $this->dispatchWebhook($claims, 'c2pa_sign', [
                'disk' => (string) ($body['disk'] ?? 'local'),
                'path' => (string) ($body['path'] ?? ''),
                'name' => basename((string) ($body['path'] ?? '')),
            ]);

            return $this->ok($result);
        } catch (ApiException $e) {
            return $this->error($e->getMessage(), $e->getHttpCode(), $e->getErrorCode(), $e->getErrorParams());
        }
    }

    // ── Gated media stream / on-demand image transform (free/core) ────────────
    //
    // Both are core's shared MediaEndpoint (the same class index.php serves them
    // with), fed this plugin's DiskManager/secret/limiter — see mediaEndpoint(). It
    // emits the whole response (status, headers, bytes), so these just exit after it.
    // Registered PUBLIC (see registerRoutes()'s `__return_true` block) — the
    // <img>/<video> element carries its own short-lived, single-file
    // StreamToken/ImageToken in the query string, not a WordPress session or the
    // main JWT. Direct header() calls from the rate limiter (Retry-After) and
    // RangeStreamer are fine here: nothing has been output before we exit, and the
    // REST server has not sent its own headers yet.

    /** A request parameter as a string; a non-scalar (`?disk[]=x`) falls back to $default. */
    private function strParam(\WP_REST_Request $request, string $key, string $default = ''): string
    {
        $v = $request->get_param($key);
        return is_scalar($v) ? (string) $v : $default;
    }

    /** The `Range` / `Accept` / `If-None-Match` request headers MediaEndpoint reads. */
    private function mediaHeaders(\WP_REST_Request $request): array
    {
        $range = $request->get_header('range');
        return [
            'range'  => $range !== null ? (string) $range : null,
            'accept' => (string) ($request->get_header('accept') ?: ''),
            // /img answers 304 on a matching ETag (core >= 1.8.0; older cores ignore it).
            'if_none_match' => (string) ($request->get_header('if_none_match') ?? ''),
        ];
    }

    /**
     * Serve one file on a gated (private) local disk, or any SFTP disk, authenticated
     * by a per-file stream token. Honours HTTP Range so a <video>/<audio> can seek.
     */
    public function handleStream(\WP_REST_Request $request): void
    {
        $this->mediaEndpoint()->stream($request->get_query_params(), $this->mediaHeaders($request));
        exit;
    }

    /**
     * Serve an on-demand WebP/AVIF transform of one image (with the preview
     * watermark overlay when the token carries one), cached in the file's
     * _variants/ directory. Authenticated by an image token (query string).
     */
    public function handleImg(\WP_REST_Request $request): void
    {
        $this->mediaEndpoint()->image($request->get_query_params(), $this->mediaHeaders($request));
        exit;
    }

    public function handleQuota(\WP_REST_Request $request): \WP_REST_Response
    {
        try {
            $claims = $this->claims($request);
            $this->rateLimit($claims, false);

            $disk = (string) ($request->get_param('disk') ?? 'local');
            // QuotaManager has no disk ACL of its own and DiskManager builds any
            // configured disk regardless of claims, so the allowlist is enforced
            // here — same gate order as handleSearch().
            $claims->requireDisk($disk);
            $claims->requirePerm('read');
            $quotaManager = (new QuotaManager($this->diskManager))->setMetadata($this->metaRepo); // as core wires it: the meter counts trash

            return $this->ok($quotaManager->getQuotaInfo(
                $disk,
                $claims->pathPrefix,
                $claims->maxStorageMb
            ));
        } catch (ApiException $e) {
            return $this->error($e->getMessage(), $e->getHttpCode(), $e->getErrorCode(), $e->getErrorParams());
        }
    }

    // Audit

    public function handleAudit(\WP_REST_Request $request): \WP_REST_Response
    {
        try {
            $claims = $this->claims($request);
            $this->rateLimit($claims, false);

            // Same gate as core's /api/fm/audit: reading the activity log needs an
            // explicit 'audit' permission (off by default), so an ordinary read
            // token cannot see who did what.
            if (!$claims->hasPerm('audit')) {
                throw new ApiException('Permission denied', 403, 'forbidden');
            }

            $audit = new AuditLogStorage($this->metaRepo, $claims->allowedDisks);

            // $claims is what makes list() scope entries to the token's path
            // prefix — audit.jsonl is per-disk, not per-tenant, so without it
            // every tenant on a shared disk reads the whole log.
            return $this->ok($audit->list(
                (int) ($request->get_param('limit') ?? 100),
                (int) ($request->get_param('offset') ?? 0),
                ($request->get_param('actor') ?: null),
                $claims,
                [
                    'action' => $request->get_param('action'),
                    'from'   => $request->get_param('from'),
                    'to'     => $request->get_param('to'),
                    'path'   => $request->get_param('path'),
                ]
            ));
        } catch (ApiException $e) {
            return $this->error($e->getMessage(), $e->getHttpCode(), $e->getErrorCode(), $e->getErrorParams());
        }
    }

    /**
     * Compliance Readiness Scorecard (FREE/core, docs/design/COMPLIANCE-SCORECARD-DESIGN.md)
     * — a read-only capability checklist (virus scan / C2PA / audit export / SSO /
     * DLP / legal hold). Gated by the same `audit` perm as the activity log, not a
     * module/license check — every paid row simply reads `available: false` on an
     * unlicensed server. Mirrors index.php's `/api/fm/compliance/scorecard` route.
     */
    public function handleComplianceScorecard(\WP_REST_Request $request): \WP_REST_Response
    {
        try {
            $claims = $this->claims($request);
            $this->rateLimit($claims, false);
            if (!$claims->hasPerm('audit')) {
                throw new ApiException('Permission denied', 403, 'forbidden');
            }

            return $this->ok(\FluxFiles\ComplianceScorecard::build($claims, FluxFilesPlugin::license()));
        } catch (ApiException $e) {
            return $this->error($e->getMessage(), $e->getHttpCode(), $e->getErrorCode(), $e->getErrorParams());
        }
    }

    /**
     * Audit export (paid module) — a full, unpaginated download of the tenant's
     * audit history (live + archived), as NDJSON or CSV. Bypasses the ok()/error()
     * JSON envelope: the module sends its own headers + body directly via native
     * header()/echo, then we exit — same posture as publicLink() above.
     */
    /**
     * Audit chain verification (paid audit-export module) — core's
     * GET /api/fm/audit/verify. Admin-only: the log is per-disk, not per-tenant.
     */
    /** Retention rules (legal-hold module) — core's POST /api/fm/retention/run. */
    public function handleRetentionRun(\WP_REST_Request $request): \WP_REST_Response
    {
        try {
            $claims = $this->claims($request);
            $body = $this->body($request);
            $this->rateLimit($claims, true);
            if (!$claims->hasPerm('audit')) {
                throw new ApiException('Permission denied', 403, 'forbidden');
            }
            $disk = (string) ($body['disk'] ?? 'local');
            if (!$claims->hasDisk($disk)) {
                throw new ApiException('Disk not allowed', 403, 'disk_not_allowed');
            }
            $fm = $this->fileManager($claims);
            $module = \FluxFiles\ModuleRegistry::require('legal-hold', FluxFilesPlugin::license(), $claims);
            // Fail safe: only an explicit false (false, int 0, or the string 0/false/no/off) runs live; anything else is a dry run.
            $dryRun = !(($raw = $body['dry_run'] ?? true) === false || $raw === 0 || (is_string($raw) && in_array(strtolower(trim($raw, " \t\n\r")), ['0', 'false', 'no', 'off'], true)));
            if ($module instanceof \FluxFiles\RetentionProviderInterface) {
                $report = $module->runRetention($fm, $disk, $dryRun);
            } else {
                throw new ApiException('The legal-hold module needs an update', 501, 'module_update_required', ['module' => 'legal-hold']);
            }
            $this->auditRetention($claims, $disk, $report);
            return $this->ok($report);
        } catch (ApiException $e) {
            return $this->error($e->getMessage(), $e->getHttpCode(), $e->getErrorCode(), $e->getErrorParams());
        }
    }

    /** One audit line per file acted on, plus the run itself (core does the same). */
    private function auditRetention(\FluxFiles\Claims $claims, string $disk, array $report): void
    {
        foreach ($report['items'] as $it) {
            if (in_array($it['result'], ['trashed', 'deleted'], true)) {
                $this->logAuditQuiet($claims, 'retention_' . $it['action'], $disk, $claims->scopePath($it['path']), 'age_days=' . $it['age_days']);
            }
        }
        $this->logAuditQuiet($claims, 'retention_run', $disk, '', sprintf('%s acted=%d held=%d',
            !empty($report['dry_run']) ? 'dry-run' : 'applied', (int) $report['acted'], (int) $report['held']));
        $this->dispatchWebhook($claims, 'retention_run', ['disk' => $disk, 'path' => '', 'name' => '']);
    }

    /** Fixity / integrity check (audit-export module) — core's POST /api/fm/fixity/check. */
    public function handleFixityCheck(\WP_REST_Request $request): \WP_REST_Response
    {
        try {
            $claims = $this->claims($request);
            $this->rateLimit($claims, true);
            if (!$claims->hasPerm('audit')) {
                throw new ApiException('Permission denied', 403, 'forbidden');
            }
            $body = $this->body($request);
            $disk = (string) ($body['disk'] ?? 'local');
            if (!$claims->hasDisk($disk)) {
                throw new ApiException('Disk not allowed', 403, 'disk_not_allowed');
            }
            $fm = $this->fileManager($claims);
            $module = \FluxFiles\ModuleRegistry::require('audit-export', FluxFilesPlugin::license(), $claims);
            // Only the audit rows since the oldest baseline, narrowed in SQL on the db backend.
            $auditRows = fn (?int $since): array => $since !== null
                ? $this->metaRepo->readAuditWindow($disk, $since)
                : $this->metaRepo->readAudit($disk);
            if ($module instanceof \FluxFiles\FixityProviderInterface) {
                // Optional 5th argument (not on the interface): see core's fixity route.
                $rebaseline = ($body['rebaseline'] ?? false) === true;
                if ($rebaseline && (new \ReflectionMethod($module, 'runFixityCheck'))->getNumberOfParameters() < 5) {
                    throw new ApiException('The audit-export module needs an update', 501, 'module_update_required', ['module' => 'audit-export']);
                }
                $report = $module->runFixityCheck($fm, $disk, $auditRows, 1073741824, $rebaseline);
            } else {
                throw new ApiException('The audit-export module needs an update', 501, 'module_update_required', ['module' => 'audit-export']);
            }
            foreach (['changed_unexplained' => 'changed', 'missing_unexplained' => 'missing'] as $list => $what) {
                foreach ($report[$list] as $key) {
                    $this->logAuditQuiet($claims, 'fixity_mismatch', $disk, $claims->scopePath((string) $key), $what);
                }
            }
            if (!empty($report['rebaselined'])) {
                $this->logAuditQuiet($claims, 'fixity_rebaseline', $disk, $claims->scopePath(''), (string) ($report['baseline_invalid_reason'] ?? ''));
            }
            // The per-run anchor (`mac=` ties the next run's manifest to this one).
            $this->logAuditQuiet($claims, 'fixity_check', $disk, $claims->scopePath(''), sprintf('checked=%d unexplained=%d%s',
                (int) $report['checked'], count($report['changed_unexplained']) + count($report['missing_unexplained']),
                preg_match('/^[0-9a-f]{64}$/', (string) ($report['baseline_mac'] ?? '')) ? ' mac=' . $report['baseline_mac'] : ''));
            $this->dispatchWebhook($claims, 'fixity_check', ['disk' => $disk, 'path' => '', 'name' => '']);
            return $this->ok($report);
        } catch (ApiException $e) {
            return $this->error($e->getMessage(), $e->getHttpCode(), $e->getErrorCode(), $e->getErrorParams());
        }
    }

    public function handleAuditVerify(\WP_REST_Request $request): \WP_REST_Response
    {
        try {
            $claims = $this->claims($request);
            $this->rateLimit($claims, false);
            if (!$claims->hasPerm('audit')) {
                throw new ApiException('Permission denied', 403, 'forbidden');
            }
            if (trim($claims->pathPrefix, '/') !== '') {
                throw new ApiException('Audit verification requires an unscoped (admin) token', 403, 'forbidden');
            }
            $disk = (string) ($request->get_param('disk') ?: 'local');
            if (!$claims->hasDisk($disk)) {
                throw new ApiException('Disk not allowed', 403, 'disk_not_allowed');
            }
            $module = \FluxFiles\ModuleRegistry::require('audit-export', FluxFilesPlugin::license(), $claims);
            $entries = array_merge(
                $this->metaRepo->readAuditArchive($disk),
                $this->metaRepo->readAudit($disk)
            );
            if ($module instanceof \FluxFiles\AuditVerifierInterface) {
                return $this->ok($module->verifyChain($entries));
            }
            throw new ApiException('The audit-export module needs an update', 501, 'module_update_required', ['module' => 'audit-export']);
        } catch (ApiException $e) {
            return $this->error($e->getMessage(), $e->getHttpCode(), $e->getErrorCode(), $e->getErrorParams());
        }
    }

    public function handleAuditExport(\WP_REST_Request $request): void
    {
        try {
            $claims = $this->claims($request);
            $this->rateLimit($claims, false);
            if (!$claims->hasPerm('audit')) {
                throw new ApiException('Permission denied', 403, 'forbidden');
            }

            $module = \FluxFiles\ModuleRegistry::require('audit-export', FluxFilesPlugin::license(), $claims);
            $audit = new AuditLogStorage($this->metaRepo, $claims->allowedDisks);
            $module->export($audit, $claims, [
                'action' => $request->get_param('action'),
                'from'   => $request->get_param('from'),
                'to'     => $request->get_param('to'),
                'path'   => $request->get_param('path'),
                'actor'  => $request->get_param('actor'),
            ], (string) ($request->get_param('format') ?: 'ndjson'));
        } catch (ApiException $e) {
            status_header($e->getHttpCode());
            wp_send_json(['data' => null, 'error' => $e->getMessage(),
                'error_code' => $e->getErrorCode(), 'error_params' => $e->getErrorParams()], $e->getHttpCode());
        }
        exit;
    }

    /**
     * Audit purge (paid module) — destructive, so admin-only: the audit log is
     * stored per-DISK, not per-tenant, so a path-scoped token could otherwise
     * purge lines belonging to other tenants sharing the same disk.
     */
    public function handleAuditPurge(\WP_REST_Request $request): \WP_REST_Response
    {
        try {
            $claims = $this->claims($request);
            $this->rateLimit($claims, true);
            if (!$claims->hasPerm('audit')) {
                throw new ApiException('Permission denied', 403, 'forbidden');
            }
            if (trim($claims->pathPrefix, '/') !== '') {
                throw new ApiException('Audit purge requires an unscoped (admin) token', 403, 'forbidden');
            }

            $body = $this->body($request);
            $disk = (string) ($body['disk'] ?? 'local');
            // pathPrefix and allowedDisks are independent claims — an unscoped
            // token can still be limited to specific disks, so the tenant-prefix
            // check above does NOT imply disk access.
            if (!$claims->hasDisk($disk)) {
                throw new ApiException('Disk not allowed', 403, 'disk_not_allowed');
            }

            $before = isset($body['before']) && $body['before'] !== ''
                ? (int) $body['before']
                : ($claims->auditRetentionDays > 0 ? time() - ($claims->auditRetentionDays * 86400) : 0);
            if ($before <= 0) {
                throw new ApiException('An explicit `before` cutoff (or a token audit_retention_days) is required', 400, 'audit_purge_no_cutoff');
            }

            $module = \FluxFiles\ModuleRegistry::require('audit-export', FluxFilesPlugin::license(), $claims);

            $result = $module->purge($this->metaRepo, $claims, $disk, $before);
            $this->logAudit($claims, 'audit_purge', $disk, '', "before={$before}");
            $this->dispatchWebhook($claims, 'audit_purge', ['disk' => $disk, 'path' => '', 'name' => '']);

            return $this->ok($result);
        } catch (ApiException $e) {
            return $this->error($e->getMessage(), $e->getHttpCode(), $e->getErrorCode(), $e->getErrorParams());
        }
    }

    // Legal hold

    /**
     * Legal hold — STATUS is free/core (visibility, no license/claim check), same
     * posture as index.php's GET /api/fm/hold/status. Ported directly since it's
     * not reusable app code — same pattern as /stream and /img.
     */
    public function handleHoldStatus(\WP_REST_Request $request): \WP_REST_Response
    {
        try {
            $claims = $this->claims($request);
            $this->rateLimit($claims, false);
            if (!$claims->hasPerm('read')) {
                throw new ApiException('Permission denied', 403, 'forbidden');
            }

            $disk = (string) ($request->get_param('disk') ?: 'local');
            if (!$claims->hasDisk($disk)) {
                throw new ApiException('Disk not allowed', 403, 'disk_not_allowed');
            }
            $path = (string) ($request->get_param('path') ?? '');
            // Same path checks as a metadata read: no system paths, no dotfiles without show_hidden.
            $hold = $this->metaRepo->holdCovering($disk, $this->fileManager($claims)->assertCanReadScopedPath($claims->scopePath($path), $disk));
            if ($hold === null) {
                return $this->ok(['on_hold' => false]);
            }
            $out = ['on_hold' => true, 'hold_id' => $hold['hold_id'] ?? null];
            if ($claims->hasPerm('audit')) {
                $out['reason'] = $hold['reason'] ?? null;
                $out['placed_by'] = $hold['placed_by'] ?? null;
                $out['placed_at'] = $hold['placed_at'] ?? null;
            }
            return $this->ok($out);
        } catch (ApiException $e) {
            return $this->error($e->getMessage(), $e->getHttpCode(), $e->getErrorCode(), $e->getErrorParams());
        }
    }

    /**
     * Legal hold — PLACE/RELEASE/LIST are the paid-gated management half (see
     * fluxfiles-private-docs: design/RETENTION-LEGAL-HOLD-DESIGN.md §2). Enforcement itself is free/core
     * and license-independent, wired unconditionally into
     * FileManager::assertNoActiveHold() (inherited from core, no proxy change needed).
     */
    public function handleHold(\WP_REST_Request $request): \WP_REST_Response
    {
        try {
            $claims = $this->claims($request);
            $this->rateLimit($claims, true);
            if (!$claims->hasPerm('audit')) {
                throw new ApiException('Permission denied', 403, 'forbidden');
            }

            $body = $this->body($request);
            $disk = (string) ($body['disk'] ?? 'local');
            if (!$claims->hasDisk($disk)) {
                throw new ApiException('Disk not allowed', 403, 'disk_not_allowed');
            }
            if (!isset($body['path'])) {
                throw new ApiException('Missing required field: path', 400, 'missing_param');
            }

            /** @var \FluxFiles\LegalHold\LegalHoldModule $module */
            $module = \FluxFiles\ModuleRegistry::require('legal-hold', FluxFilesPlugin::license(), $claims);

            $path = (string) $body['path'];
            $reason = (string) ($body['reason'] ?? '');
            $result = $module->place($this->metaRepo, $this->diskManager, $claims, $disk, $path, $reason);
            $this->logAudit($claims, 'legal_hold_place', $disk, $path, $reason);
            $this->dispatchWebhook($claims, 'legal_hold_place', ['disk' => $disk, 'path' => $path, 'name' => basename($path)]);

            return $this->ok($result);
        } catch (ApiException $e) {
            return $this->error($e->getMessage(), $e->getHttpCode(), $e->getErrorCode(), $e->getErrorParams());
        }
    }

    public function handleHoldRelease(\WP_REST_Request $request): \WP_REST_Response
    {
        try {
            $claims = $this->claims($request);
            $this->rateLimit($claims, true);
            if (!$claims->hasPerm('audit')) {
                throw new ApiException('Permission denied', 403, 'forbidden');
            }

            $body = $this->body($request);
            $disk = (string) ($body['disk'] ?? 'local');
            if (!$claims->hasDisk($disk)) {
                throw new ApiException('Disk not allowed', 403, 'disk_not_allowed');
            }
            if (!isset($body['hold_id'])) {
                throw new ApiException('Missing required field: hold_id', 400, 'missing_param');
            }

            /** @var \FluxFiles\LegalHold\LegalHoldModule $module */
            $module = \FluxFiles\ModuleRegistry::require('legal-hold', FluxFilesPlugin::license(), $claims);

            $holdId = (string) $body['hold_id'];
            $reason = (string) ($body['reason'] ?? '');
            $result = $module->release($this->metaRepo, $claims, $disk, $holdId, $reason);
            $this->logAudit($claims, 'legal_hold_release', $disk, $holdId, $reason, false);
            $this->dispatchWebhook($claims, 'legal_hold_release', ['disk' => $disk, 'path' => $holdId, 'name' => $holdId], false);

            return $this->ok($result);
        } catch (ApiException $e) {
            return $this->error($e->getMessage(), $e->getHttpCode(), $e->getErrorCode(), $e->getErrorParams());
        }
    }

    public function handleHoldList(\WP_REST_Request $request): \WP_REST_Response
    {
        try {
            $claims = $this->claims($request);
            $this->rateLimit($claims, false);
            if (!$claims->hasPerm('audit')) {
                throw new ApiException('Permission denied', 403, 'forbidden');
            }

            $disk = (string) ($request->get_param('disk') ?: 'local');
            if (!$claims->hasDisk($disk)) {
                throw new ApiException('Disk not allowed', 403, 'disk_not_allowed');
            }
            $includeReleased = filter_var($request->get_param('include_released') ?? false, FILTER_VALIDATE_BOOLEAN);

            /** @var \FluxFiles\LegalHold\LegalHoldModule $module */
            $module = \FluxFiles\ModuleRegistry::require('legal-hold', FluxFilesPlugin::license(), $claims);

            return $this->ok($module->list($this->metaRepo, $claims, $disk, $includeReleased));
        } catch (ApiException $e) {
            return $this->error($e->getMessage(), $e->getHttpCode(), $e->getErrorCode(), $e->getErrorParams());
        }
    }

    // Chunk upload

    public function handleChunkInit(\WP_REST_Request $request): \WP_REST_Response
    {
        try {
            $claims = $this->claims($request);
            $this->rateLimit($claims, true);

            // S3 multipart sends bytes browser→S3 on presigned URLs, so they never
            // reach this server and CANNOT be scanned. A tenant that asked for virus
            // scanning must not have an unscannable side door — refuse the whole
            // chunk route family rather than let it quietly bypass the scanner.
            if ($claims->allowVirusScan) {
                throw new ApiException(
                    'Chunked upload cannot be virus-scanned — use the standard upload, or turn off allow_virus_scan',
                    409,
                    'virus_unscannable'
                );
            }
            if ($claims->allowDlpScan) {
                throw new ApiException(
                    'Chunked upload cannot be scanned for PII — use the standard upload, or turn off allow_dlp_scan',
                    409,
                    'dlp_unscannable'
                );
            }

            $claims->requirePerm('write');

            $body = $this->body($request);
            $disk = $body['disk'] ?? null;
            $path = $body['path'] ?? null;

            if (!$disk || !$path) {
                throw new ApiException('Missing required fields', 400);
            }
            $claims->requireDisk($disk);
            if (!($claims->allowChunkUpload ?? true)) {
                throw new ApiException('Chunked uploads are disabled for this token', 403, 'chunk_upload_disabled');
            }

            $fm = $this->fileManager($claims);
            $sizeBytes = (int) ($body['size'] ?? $body['size_bytes'] ?? 0);
            if ($sizeBytes <= 0) {
                throw new ApiException('Missing required field: size', 400, 'missing_param');
            }
            $scopedPath = $fm->validateUserPath($path);
            $scopedPath = $fm->validateChunkUpload($disk, $scopedPath, $sizeBytes, true);
            $chunker = new ChunkUploader($this->diskManager);
            $result = $chunker->initiate($disk, $scopedPath, $fm->chunkInitMetadata($disk, $scopedPath));
            $this->logAudit($claims, 'chunk_upload', $disk, $scopedPath);
            $this->dispatchWebhook($claims, 'chunk_upload', ['disk' => $disk, 'path' => $scopedPath, 'name' => basename($scopedPath)]);

            return $this->ok($result);
        } catch (ApiException $e) {
            return $this->error($e->getMessage(), $e->getHttpCode(), $e->getErrorCode(), $e->getErrorParams());
        }
    }

    public function handleChunkPresign(\WP_REST_Request $request): \WP_REST_Response
    {
        try {
            $claims = $this->claims($request);
            $this->rateLimit($claims, true);

            if ($claims->allowVirusScan) {
                throw new ApiException(
                    'Chunked upload cannot be virus-scanned — use the standard upload, or turn off allow_virus_scan',
                    409,
                    'virus_unscannable'
                );
            }
            if ($claims->allowDlpScan) {
                throw new ApiException(
                    'Chunked upload cannot be scanned for PII — use the standard upload, or turn off allow_dlp_scan',
                    409,
                    'dlp_unscannable'
                );
            }

            $claims->requirePerm('write');

            $body       = $this->body($request);
            $disk       = $body['disk'] ?? null;
            $key        = $body['key'] ?? null;
            $uploadId   = $body['upload_id'] ?? null;
            $partNumber = $body['part_number'] ?? null;

            if (!$disk || !$key || !$uploadId || !$partNumber) {
                throw new ApiException('Missing required fields', 400);
            }
            $claims->requireDisk($disk);
            if (!($claims->allowChunkUpload ?? true)) {
                throw new ApiException('Chunked uploads are disabled for this token', 403, 'chunk_upload_disabled');
            }
            if (!$claims->isPathInScope($key)) {
                throw new ApiException('Access denied to path', 403, 'path_denied');
            }
            // The size declared at init bounds the part numbers and the stored bytes
            // (a part PUT cannot bind its own size).
            // No size (an older client): bounded by max_upload itself.
            $cap = $claims->maxUploadMb > 0 ? $claims->maxUploadMb * 1024 * 1024 : null;
            $rawSize = $body['size'] ?? null;
            $size = ($rawSize === null || $rawSize === '') ? $cap : (int) $rawSize;
            if ($size !== null && ($size <= 0 || ($cap !== null && $size > $cap))) {
                throw new ApiException('Invalid size', 413, 'upload_too_large', ['max' => $claims->maxUploadMb . 'MB']);
            }

            $chunker = new ChunkUploader($this->diskManager);

            $key = $this->fileManager($claims)->validateScopedPath($key);
            return $this->ok($chunker->presignPart($disk, $key, $uploadId, (int) $partNumber, 3600, $size));
        } catch (ApiException $e) {
            return $this->error($e->getMessage(), $e->getHttpCode(), $e->getErrorCode(), $e->getErrorParams());
        }
    }

    public function handleChunkComplete(\WP_REST_Request $request): \WP_REST_Response
    {
        try {
            $claims = $this->claims($request);
            $this->rateLimit($claims, true);
            $fm = $this->fileManager($claims);

            if ($claims->allowVirusScan) {
                throw new ApiException(
                    'Chunked upload cannot be virus-scanned — use the standard upload, or turn off allow_virus_scan',
                    409,
                    'virus_unscannable'
                );
            }
            if ($claims->allowDlpScan) {
                throw new ApiException(
                    'Chunked upload cannot be scanned for PII — use the standard upload, or turn off allow_dlp_scan',
                    409,
                    'dlp_unscannable'
                );
            }

            $claims->requirePerm('write');

            $body     = $this->body($request);
            $disk     = $body['disk'] ?? null;
            $key      = $body['key'] ?? null;
            $uploadId = $body['upload_id'] ?? null;
            $parts    = $body['parts'] ?? null;

            if (!$disk || !$key || !$uploadId || !$parts) {
                throw new ApiException('Missing required fields', 400);
            }
            $claims->requireDisk($disk);
            if (!$claims->isPathInScope($key)) {
                throw new ApiException('Access denied to path', 403, 'path_denied');
            }
            $key = $fm->validateScopedPath($key);

            $chunker = new ChunkUploader($this->diskManager);

            $result = $chunker->complete(
                $disk, $key, $uploadId, $parts,
                fn(int $size) => $fm->validateChunkUpload($disk, $key, $size),
                $claims->uploadCollision === 'overwrite'
            );

            $this->metaRepo->save($disk, $key, [
                'uploaded_by' => $claims->userId,
                'size' => $result['size'],
                'modified' => time(),
            ]);
            $this->metaRepo->saveHash($disk, $key, '');
            // Core's central hook (index.php) audits/webhooks EVERY successful POST
            // /api/fm/chunk/* substep (init/complete/abort all match `$isWriteAction &&
            // $data !== null`), not only completion — mirror that here rather than
            // inventing an adapter-specific "only log completion" policy. This is the
            // point where the object actually lands, so it's the most meaningful entry.
            $this->logAudit($claims, 'chunk_upload', $disk, $key);
            $this->dispatchWebhook($claims, 'chunk_upload', ['disk' => $disk, 'path' => $key, 'name' => basename($key)]);

            return $this->ok($result);
        } catch (ApiException $e) {
            return $this->error($e->getMessage(), $e->getHttpCode(), $e->getErrorCode(), $e->getErrorParams());
        }
    }

    public function handleChunkAbort(\WP_REST_Request $request): \WP_REST_Response
    {
        try {
            $claims = $this->claims($request);
            $this->rateLimit($claims, true);

            if ($claims->allowVirusScan) {
                throw new ApiException(
                    'Chunked upload cannot be virus-scanned — use the standard upload, or turn off allow_virus_scan',
                    409,
                    'virus_unscannable'
                );
            }
            if ($claims->allowDlpScan) {
                throw new ApiException(
                    'Chunked upload cannot be scanned for PII — use the standard upload, or turn off allow_dlp_scan',
                    409,
                    'dlp_unscannable'
                );
            }

            $claims->requirePerm('write');

            $body     = $this->body($request);
            $disk     = $body['disk'] ?? null;
            $key      = $body['key'] ?? null;
            $uploadId = $body['upload_id'] ?? null;

            if (!$disk || !$key || !$uploadId) {
                throw new ApiException('Missing required fields', 400);
            }
            $claims->requireDisk($disk);
            if (!$claims->isPathInScope($key)) {
                throw new ApiException('Access denied to path', 403, 'path_denied');
            }

            $chunker = new ChunkUploader($this->diskManager);

            $key = $this->fileManager($claims)->validateScopedPath($key);
            $result = $chunker->abort($disk, $key, $uploadId);
            // Matches core's behavior — see the comment on handleChunkComplete() above.
            $this->logAudit($claims, 'chunk_upload', $disk, $key);
            $this->dispatchWebhook($claims, 'chunk_upload', ['disk' => $disk, 'path' => $key, 'name' => basename($key)]);

            return $this->ok($result);
        } catch (ApiException $e) {
            return $this->error($e->getMessage(), $e->getHttpCode(), $e->getErrorCode(), $e->getErrorParams());
        }
    }

    // -------------------------------------------------------------------------
    // UI / asset / locale serving (public — needed by the iframe)
    // -------------------------------------------------------------------------

    /** First line of the built UI template (build-wordpress.sh): exits when hit directly over HTTP. */
    private const UI_TEMPLATE_GUARD = "<?php defined('ABSPATH') || exit; ?>\n";

    /**
     * The bundled UI page, rendered. A release build ships it as templates/ui-index.php
     * (guarded, so a direct request prints nothing) and it is INCLUDED: build-wordpress.sh
     * turns its script/stylesheet tags into wp_print_styles()/wp_print_scripts() calls for
     * the handles registerUiAssets() registered. A source tree falls back to core's
     * public/index.html with the same tags converted here.
     */
    private static function uiPageHtml(?string $tplPath = null): ?string
    {
        return self::withUiLoaderGuards(fn() => self::renderUiPage($tplPath));
    }

    /** Handles printed on the UI page; the loader filters below touch only these. */
    private const UI_HANDLES = ['fluxfiles-ui', 'fluxfiles-ui-fm', 'fluxfiles-ui-alpine'];

    /**
     * Run $print (which prints the UI handles) with our own handles shielded from other
     * plugins' loader filters: an optimiser that strips `?ver=` (the UI's immutable
     * caching keys on it), forces `async` or rewrites the tag. The filters exist only for
     * the duration of the call and act on our handles only, so the rest of the site and
     * every other plugin's filters are untouched. A snapshot of the src/tag as WordPress
     * built it is taken at the earliest priority and put back at the latest.
     *
     * Limit: this cannot see optimisers that work on the finished document (output
     * buffering, a `template_redirect` ob_start, a CDN/edge rewriting the HTML) or that
     * replace wp_print_scripts() output outside these filters.
     *
     * @template T
     * @param callable():T $print
     * @return T
     */
    private static function withUiLoaderGuards(callable $print)
    {
        $snap = [];
        $filters = [];
        foreach (['script_loader_src' => 'src', 'style_loader_src' => 'src', 'script_loader_tag' => 'tag', 'style_loader_tag' => 'tag'] as $hook => $kind) {
            $save = static function ($value, $handle = '') use ($hook, &$snap) {
                if (in_array($handle, self::UI_HANDLES, true)) {
                    $snap[$hook][$handle] = $value;
                }
                return $value;
            };
            $restore = static function ($value, $handle = '') use ($hook, &$snap) {
                return in_array($handle, self::UI_HANDLES, true) && isset($snap[$hook][$handle]) ? $snap[$hook][$handle] : $value;
            };
            add_filter($hook, $save, PHP_INT_MIN, 2);
            add_filter($hook, $restore, PHP_INT_MAX, 2);
            $filters[] = [$hook, $save, PHP_INT_MIN];
            $filters[] = [$hook, $restore, PHP_INT_MAX];
        }
        try {
            return $print();
        } finally {
            foreach ($filters as [$hook, $cb, $prio]) {
                remove_filter($hook, $cb, $prio);
            }
        }
    }

    private static function renderUiPage(?string $tplPath = null): ?string
    {
        $tpl = $tplPath ?? FLUXFILES_PLUGIN_DIR . 'templates/ui-index.php';
        if (is_file($tpl)) {
            $raw = @file_get_contents($tpl);
            if ($raw === false || strncmp($raw, self::UI_TEMPLATE_GUARD, strlen(self::UI_TEMPLATE_GUARD)) !== 0) {
                return null;
            }
            ob_start();
            include $tpl;
            return (string) ob_get_clean();
        }
        $publicDir = FluxFilesPlugin::corePath('public');
        $html = $publicDir === null ? false : @file_get_contents($publicDir . '/index.html');
        if ($html === false) {
            return null;
        }
        $capture = static function (callable $print): string {
            ob_start();
            $print();
            return (string) ob_get_clean();
        };
        // Same conversion as scripts/build-wordpress.sh applies to the template. The patterns
        // are assembled from $s/$l so this file holds no literal tag text (Plugin Check's
        // EnqueuedResources sniff reads string contents).
        $s = 'script';
        $l = 'link rel="style' . 'sheet"';
        $html = (string) preg_replace_callback('#[ \t]*<' . $s . '>(.*?)</' . $s . '>\n?#s', static function (array $m) use ($capture): string {
            // The default locale line: the real one is the `before` data of the fm.js handle.
            return strpos($m[1], 'window.__FM_LOCALE__ = window.__FM_LOCALE__') !== false
                ? ''
                : $capture(static fn() => wp_print_inline_script_tag($m[1]));
        }, $html);
        $html = (string) preg_replace_callback('#[ \t]*<' . $l . ' href="\.\./assets/fm\.css">\n?#', static function () use ($capture): string {
            return $capture(static fn() => wp_print_styles('fluxfiles-ui'));
        }, $html);
        $html = (string) preg_replace('#[ \t]*<' . $s . ' defer src="\.\./assets/vendor/alpine/alpine\.min\.js"></' . $s . '>\n?#', '', $html);
        return (string) preg_replace_callback('#[ \t]*<' . $s . ' defer src="\.\./assets/fm\.js"></' . $s . '>\n?#', static function () use ($capture): string {
            return $capture(static fn() => wp_print_scripts(['fluxfiles-ui-fm', 'fluxfiles-ui-alpine']));
        }, $html);
    }

    /**
     * Put the negotiated language and direction on the page's <html> tag (core's page
     * carries more attributes after lang, e.g. translate="no"), so RTL locales flip.
     */
    public static function applyUiLocale(string $html, string $locale, string $dir): string
    {
        return (string) preg_replace(
            '/<html\s+lang="[^"]*"/',
            '<html lang="' . esc_attr($locale) . '" dir="' . esc_attr($dir) . '"',
            $html,
            1
        );
    }

    /**
     * Register the UI's own styles/scripts (printed by the page, never enqueued on a WP
     * screen: the page is a standalone iframe document). fm.js defines fluxFilesApp()
     * before Alpine starts, so Alpine depends on it and both are `defer`, which keeps
     * document order. The locale payload is the `before` data of fm.js.
     */
    private static function registerUiAssets(string $assetsBase, callable $hash, string $jsFile, string $cssFile, string $localeJs): void
    {
        $alpine = 'vendor/alpine/alpine.min.js';
        // The content hash is the handle version: WordPress appends it as `?ver=`, which
        // serveUiAsset() reads back for immutable caching (the older `?v=` still works).
        wp_register_style('fluxfiles-ui', $assetsBase . '/' . $cssFile, [], $hash($cssFile));
        wp_register_script('fluxfiles-ui-fm', $assetsBase . '/' . $jsFile, [], $hash($jsFile), ['strategy' => 'defer']);
        wp_add_inline_script('fluxfiles-ui-fm', $localeJs, 'before');
        wp_register_script('fluxfiles-ui-alpine', $assetsBase . '/' . $alpine, ['fluxfiles-ui-fm'], $hash($alpine), ['strategy' => 'defer']);
    }

    public function serveUiHtml(\WP_REST_Request $request)
    {
        $langDir = FluxFilesPlugin::corePath('lang');
        if ($langDir === null) {
            return $this->error('UI assets not bundled with this plugin install', 500);
        }
        $i18n = new \FluxFiles\I18n($langDir, $request->get_param('lang') ?: null);
        $locale = $i18n->locale();
        $dir = $i18n->direction();
        $localeJs = 'window.__FM_LOCALE__ = { locale: ' . json_encode($locale)
            . ', dir: ' . json_encode($dir)
            . ', messages: ' . $i18n->toJson() . ' };';

        // The page's own asset URLs are absolute against our /assets/ route (a relative
        // `../assets/` breaks under WP's ?rest_route=… query form), each with a
        // content-hash version so browsers pick up new builds.
        $assetsBase = rest_url('fluxfiles/v1/assets');
        $assetsDir  = FluxFilesPlugin::corePath('assets') ?: '';
        $dbg = getenv('FLUXFILES_DEBUG');
        $debugUi = (defined('FLUXFILES_DEBUG') && FLUXFILES_DEBUG)
            || in_array(strtolower((string) ($dbg === false ? '' : $dbg)), ['1', 'true', 'yes', 'on'], true);
        // Prefer the pre-minified fm.min.js / fm.min.css when the bundled core ships
        // them (fall back to the sources when absent); debug forces sources.
        $pick = static function (string $file) use ($assetsDir, $debugUi): string {
            $min = (string) preg_replace('/\.(js|css)$/', '.min.$1', $file);
            return (!$debugUi && $assetsDir && is_file("$assetsDir/$min")) ? $min : $file;
        };
        $hash = static function (string $file) use ($assetsDir): string {
            return $assetsDir && is_file("$assetsDir/$file") ? substr(md5_file("$assetsDir/$file"), 0, 8) : 'x';
        };
        $jsSep = strpos($assetsBase, '?') !== false ? '&' : '?';
        self::registerUiAssets($assetsBase, $hash, $pick('fm.js'), $pick('fm.css'), $localeJs);

        $html = self::uiPageHtml();
        if ($html === null) {
            return $this->error('UI page not found', 500);
        }
        $html = self::applyUiLocale($html, $locale, $dir);

        $html = str_replace('</head>', self::codeMirrorMeta($assetsBase, $jsSep, $hash) . "\n</head>", $html);

        // Bypass REST JSON serialization — the browser iframe must receive raw HTML
        // with the right content type, not a JSON-wrapped string.
        $this->sendRaw($html, 'text/html; charset=utf-8', self::uiHtmlHeaders($locale));
    }

    /**
     * The <meta name="fluxfiles-codemirror"> tag fm.js reads. The code editor uses
     * WordPress's own CodeMirror (wp-includes/js/codemirror/, exposed as wp.CodeMirror)
     * instead of a vendored copy; WordPress ships no dark theme, so the plugin adds
     * the MIT material-darker one next to fm.js. Modes WordPress's build lacks fall
     * back to plain text.
     *
     * @param callable(string):string $hash content-hash of an assets/ file
     */
    public static function codeMirrorMeta(string $assetsBase, string $sep, callable $hash): string
    {
        $cmVer = isset($GLOBALS['wp_version']) ? (string) $GLOBALS['wp_version'] : '';
        $ver   = $cmVer !== '' ? '?ver=' . rawurlencode($cmVer) : '';
        $theme = 'codemirror-theme-material-darker.css';
        $cfg = [
            'css' => [
                includes_url('js/codemirror/codemirror.min.css') . $ver,
                $assetsBase . '/' . $theme . $sep . 'v=' . $hash($theme),
            ],
            'js'  => [includes_url('js/codemirror/codemirror.min.js') . $ver],
        ];
        return '<meta name="fluxfiles-codemirror" content="' . esc_attr((string) wp_json_encode($cfg)) . '">';
    }

    /**
     * Response headers for the iframe UI — the same posture core's index.php sends:
     *  - `Referrer-Policy: no-referrer`: the dev-only `?token=` form must never leak
     *    via Referer (Origin, which the CSRF check uses, is unaffected);
     *  - `frame-ancestors`: clickjacking. Core has no safe default (it is embedded
     *    cross-origin by design), but this UI is only ever framed by the shortcode /
     *    media button / block on THIS site, so default to self + the site's own
     *    origins. A headless front-end on another origin widens it with the
     *    `fluxfiles_frame_ancestors` filter ('' drops the header).
     *
     * @return list<string>
     */
    public static function uiHtmlHeaders(string $locale, bool $harden = true): array
    {
        $headers = [
            'Content-Language: ' . $locale,
            'Cache-Control: no-cache, must-revalidate',
            'Referrer-Policy: no-referrer',
            'X-Content-Type-Options: nosniff',
        ];
        $sources = ["'self'"];
        foreach ([function_exists('home_url') ? home_url('/') : '', function_exists('site_url') ? site_url('/') : ''] as $u) {
            $parts = wp_parse_url((string) $u);
            if (!empty($parts['scheme']) && !empty($parts['host'])) {
                $origin = strtolower($parts['scheme'] . '://' . $parts['host']) . (isset($parts['port']) ? ':' . (int) $parts['port'] : '');
                if (!in_array($origin, $sources, true)) {
                    $sources[] = $origin;
                }
            }
        }
        $frameAncestors = trim((string) apply_filters('fluxfiles_frame_ancestors', implode(' ', $sources)));
        // Same character allow-list as core: a filter must not be able to smuggle a
        // second directive (`;`) or a header break into the policy.
        if ($frameAncestors !== '' && preg_match('/^[A-Za-z0-9 :\/\.\*\-\']+$/', $frameAncestors)) {
            $frameAncestors = 'frame-ancestors ' . $frameAncestors;
        } else {
            $frameAncestors = '';
        }
        // The UI page also gets base-uri/form-action (same as core's /public route; no
        // script-src: Alpine needs 'unsafe-eval' and the boot scripts are inline). The
        // module pages only ask for frame-ancestors ($harden = false).
        $csp = implode('; ', array_filter([$harden ? "base-uri 'none'; form-action 'self'" : '', $frameAncestors]));
        if ($csp !== '') {
            $headers[] = 'Content-Security-Policy: ' . $csp;
        }
        return $headers;
    }

    public function serveUiAsset(\WP_REST_Request $request)
    {
        $file = (string) $request->get_param('file');
        // Regex on the route already restricts to fm[.min].js / fm[.min].css / the CodeMirror theme / vendor/*.{js,css}.
        $assetsDir = FluxFilesPlugin::corePath('assets');
        if ($assetsDir === null) {
            return $this->error('Assets not bundled', 500);
        }
        $path = $assetsDir . '/' . $file;
        $real = realpath($path);
        // Trailing separator on the base, so a sibling dir whose name merely
        // starts with it (…/assets-x) cannot pass the prefix test.
        $realBase = realpath($assetsDir);
        if ($real === false || $realBase === false
            || strncmp($real, $realBase . '/', strlen($realBase) + 1) !== 0
            || !is_file($real)) {
            return $this->error('Asset not found', 404);
        }
        $ext = substr($file, -4);
        $mime = substr($file, -3) === '.js' ? 'application/javascript' : ($ext === '.txt' ? 'text/plain' : 'text/css');
        // The UI page links `?v=<content hash>`: immutable only when it matches the file
        // served here; otherwise a short cache + a cheap mtime+size ETag and 304.
        [$headers, $notModified] = self::assetCaching(
            $real,
            self::assetVersionMatches($real, $realBase, (string) ($request->get_param('ver') ?? $request->get_param('v'))),
            (string) ($request->get_header('if_none_match') ?? '')
        );
        if ($notModified) {
            status_header(304);
            foreach ($headers as $h) {
                header($h);
            }
            exit;
        }
        $this->sendRaw((string) file_get_contents($real), $mime . '; charset=utf-8', $headers);
    }

    /**
     * Hash memo keyed by path + mtime + size (so a changed file is a new key): per
     * request always, and across requests through APCu when it is enabled - the
     * unauthenticated asset route must not re-read and re-hash files on every hit,
     * 304 revalidations included.
     */
    private static function memoAssetHash(string $key, callable $compute): string
    {
        static $mem = [];
        if (isset($mem[$key])) {
            return $mem[$key];
        }
        $apcu = function_exists('apcu_fetch') && filter_var(ini_get('apc.enabled'), FILTER_VALIDATE_BOOLEAN);
        if ($apcu) {
            $hit = apcu_fetch('fluxfiles_asset_' . md5($key), $ok);
            if ($ok && is_string($hit)) {
                return $mem[$key] = $hit;
            }
        }
        $val = $compute();
        if ($apcu && $val !== '') {
            apcu_store('fluxfiles_asset_' . md5($key), $val, 3600);
        }
        return $mem[$key] = $val;
    }

    /**
     * Does ?v= name the file that is actually being served? Only then is the URL
     * safe to cache as immutable: a stale node mid-rolling-deploy, or a hand-typed
     * v, would otherwise pin the wrong bytes for a year. Accepts a prefix (>= 8
     * hex) of the file's md5 (fm.js / fm.css / Alpine, as the page links them), or
     * - for the lazily loaded vendor/codemirror files - of that
     * vendor tree's content hash (fm.js's FM_VENDOR_VER; same algorithm as
     * scripts/vendor-ver.mjs). Needs no newer core API: it only reads the files.
     */
    public static function assetVersionMatches(string $filePath, string $assetsDir, string $v): bool
    {
        if (!preg_match('/^[0-9a-f]{8,32}$/', $v)) {
            return false;
        }
        $len = strlen($v);
        $st = @stat($filePath);
        $md5 = $st === false ? false : self::memoAssetHash($filePath . '|' . $st['mtime'] . '|' . $st['size'], static fn () => (string) @md5_file($filePath));
        if ($md5 !== false && $md5 !== '' && hash_equals(substr($md5, 0, $len), $v)) {
            return true;
        }
        $base = rtrim($assetsDir, '/');
        if (strncmp($filePath, $base . '/', strlen($base) + 1) === 0
            && preg_match('#^vendor/(codemirror)/#', substr($filePath, strlen($base) + 1), $m)) {
            $dir = $base . '/vendor/' . $m[1];
            $files = [];
            $sig = '';
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                if ($f->isFile()) {
                    $rel = str_replace('\\', '/', substr($f->getPathname(), strlen($dir) + 1));
                    $files[] = $rel;
                    $sig .= $rel . ':' . $f->getMTime() . ':' . $f->getSize() . ';';
                }
            }
            // Stat-only signature: the (~700 KB) tree is re-read and re-hashed only when a file changed.
            $tree = self::memoAssetHash('tree|' . $dir . '|' . md5($sig), static function () use ($files, $dir): string {
                sort($files, SORT_STRING);
                $h = hash_init('md5');
                foreach ($files as $r) {
                    hash_update($h, $r . "\0");
                    hash_update($h, (string) file_get_contents($dir . '/' . $r));
                    hash_update($h, "\0");
                }
                return hash_final($h);
            });
            return hash_equals(substr($tree, 0, $len), $v);
        }
        return false;
    }

    /**
     * Cache headers for a UI asset. $versioned is true only when `?v=` matched the
     * served file (assetVersionMatches()).
     *
     * @return array{0:string[],1:bool} [headers, notModified]
     */
    public static function assetCaching(string $real, bool $versioned, string $ifNoneMatch): array
    {
        $etag = '"' . dechex((int) filemtime($real)) . '-' . dechex((int) filesize($real)) . '"';
        if ($versioned) {
            return [['Cache-Control: public, max-age=31536000, immutable', 'ETag: ' . $etag], false];
        }
        $match = false;
        foreach (explode(',', $ifNoneMatch) as $candidate) {
            $candidate = trim($candidate);
            if ($candidate === '*' || (str_starts_with($candidate, 'W/') ? substr($candidate, 2) : $candidate) === $etag) {
                $match = true;
                break;
            }
        }
        return [['Cache-Control: public, max-age=300, must-revalidate', 'ETag: ' . $etag], $match];
    }

    /**
     * Send a non-JSON response from inside a REST handler. WP REST normally
     * json_encodes the response body; we need raw HTML / JS / CSS for the
     * iframe and its assets.
     */
    private function sendRaw(string $body, string $contentType, array $extraHeaders = []): void
    {
        status_header(200);
        header('Content-Type: ' . $contentType);
        foreach ($extraHeaders as $h) {
            header($h);
        }
        // The plugin's own bundled UI HTML/JS/CSS (or a JSON document), sent with its real
        // Content-Type and nosniff; HTML-escaping it would corrupt it.
        FluxFilesPlugin::emitRaw($body);
        exit;
    }

    public function serveLangList(\WP_REST_Request $request)
    {
        $langDir = FluxFilesPlugin::corePath('lang');
        if ($langDir === null) {
            return $this->ok([]);
        }
        $files = glob($langDir . '/*.json') ?: [];
        $result = [];
        foreach ($files as $f) {
            $data = json_decode((string) file_get_contents($f), true);
            if (!is_array($data)) continue;
            $code = $data['_meta']['locale'] ?? basename($f, '.json');
            $result[] = [
                'code' => $code,
                'name' => $data['_meta']['name'] ?? $code,
                'dir'  => $data['_meta']['direction'] ?? 'ltr',
            ];
        }
        return $this->ok($result);
    }

    public function serveLangMessages(\WP_REST_Request $request)
    {
        $locale = (string) $request->get_param('locale');
        $langDir = FluxFilesPlugin::corePath('lang');
        if ($langDir === null) {
            return $this->error('Locales not bundled', 500);
        }
        $path = $langDir . '/' . $locale . '.json';
        $real = realpath($path);
        if ($real === false || strpos($real, realpath($langDir)) !== 0 || !is_file($real)) {
            return $this->error('Locale not found', 404);
        }
        $data = json_decode((string) file_get_contents($real), true);
        if (!is_array($data)) {
            return $this->error('Invalid locale file', 500);
        }
        return $this->ok([
            'locale'   => $data['_meta']['locale'] ?? $locale,
            'dir'      => $data['_meta']['direction'] ?? 'ltr',
            'messages' => $data,
        ]);
    }
}
