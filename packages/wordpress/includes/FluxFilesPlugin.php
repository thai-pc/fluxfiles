<?php

defined('ABSPATH') || exit;

require_once __DIR__ . '/FluxFilesStorage.php';

/**
 * Main plugin class — singleton that wires all hooks.
 */
class FluxFilesPlugin
{
    /** Disks an administrator can enable under Settings › Access, in display order. */
    public const DISKS = ['local', 's3', 'r2', 'sftp'];

    private static ?self $instance = null;

    public static function instance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct()
    {
        self::seedSsrfAllowHosts();
        // Core resolves the licence for its own module wiring (FileManagerFactory,
        // AboutInfo) through this; the free plugin answers NoLicense unless an add-on
        // supplies one via the `fluxfiles_license` filter.
        \FluxFiles\ModuleRegistry::setLicenseResolver([self::class, 'license']);
        // Every limiter core builds on its own (share/intake public routes, notice caps)
        // uses the plugin's table too: rate state never lands in the storage directory.
        \FluxFiles\RateLimiterFactory::useHost(static function (int $read, int $write, int $window): \FluxFiles\RateLimiterStorageInterface {
            FluxFilesDbSchema::maybeUpgrade();
            return FluxFilesRateLimiterStorage::make($read, $write, $window);
        });
        // Core's scratch files (archive extraction, image work, scans) go to WordPress's own
        // temp directory, never a path the plugin resolves itself.
        \FluxFiles\TempDir::useHost(static fn (): string => untrailingslashit(get_temp_dir()));
        // Lock files (metadata write locks for S3/SFTP disks, image-transform locks,
        // URL-import slots) live in the plugin's protected folder under
        // wp_upload_dir(), never in the plugin folder or the temp dir. Without a
        // usable uploads dir (or before the storage folder exists) there is none, and
        // the locks are skipped. One directory for the network: lock names are keyed by
        // storage location, so sites writing the same bucket share its lock.
        \FluxFiles\TempDir::useLockHost(static fn (): ?string => FluxFilesStorage::onFallback() || !is_dir(FluxFilesStorage::base())
            ? null : FluxFilesStorage::base() . '/locks');
        // Add-ons boot here: after every plugin file is loaded, before anything else.
        add_action('plugins_loaded', [self::class, 'loaded'], 1);
        // Core's warnings (Log::warn) go to the same WP_DEBUG-gated log as the plugin's own.
        \FluxFiles\Log::setSink([self::class, 'debugLog']);

        register_activation_hook(FLUXFILES_PLUGIN_FILE, [$this, 'activate']);
        add_action('wp_initialize_site', [self::class, 'onNewSite'], 900);
        add_action('init', [self::class, 'ensureSiteReady'], 1);
        // Flipping private local storage rewrites the uploads .htaccess on save, not on the
        // next API call (extra hook arguments are ignored by protectStorage()).
        add_action('add_option_fluxfiles_local_private', [self::class, 'protectStorage']);
        add_action('update_option_fluxfiles_local_private', [self::class, 'protectStorage']);
        register_deactivation_hook(FLUXFILES_PLUGIN_FILE, [$this, 'deactivate']);
        add_action('admin_init', [FluxFilesDbSchema::class, 'maybeUpgrade']);

        // Tools > Site Health > Info: the operator's "About" (versions, modules, tools).
        add_filter('debug_information', [self::class, 'siteHealthInfo']);
        // ...and its tests: cloud storage + AI model (async, cached, read-only).
        FluxFilesSiteHealth::register();

        // Admin
        if (is_admin()) {
            new FluxFilesAdmin();
            new FluxFilesMediaButton();
        }
        // Native media-modal integration (experimental, opt-in) — runs in admin +
        // the Customizer, so it's booted outside the is_admin() block.
        new FluxFilesMediaIntegration();

        // REST API
        add_action('rest_api_init', [FluxFilesApi::class, 'registerRoutes']);

        // Shortcode
        new FluxFilesShortcode();

        // Attachment bridge (3-in-1 media manager): register FluxFiles picks as WP
        // attachments served from your bucket + a Gutenberg block. URL-rewrite filters
        // load early; the block registers on init.
        add_action('plugins_loaded', ['FluxFilesAttachments', 'register']);
        new FluxFilesBlock();
    }

    /**
     * `plugins_loaded` priority 1: let add-ons register module directories, then hand
     * them the plugin. Order matters: the module paths are registered with core's
     * autoloader BEFORE `fluxfiles_loaded` fires, so a listener can already use them.
     */
    public static function loaded(): void
    {
        $paths = apply_filters('fluxfiles_module_paths', []);
        if (is_array($paths)) {
            // Absolute, existing directories only (a relative path would resolve against
            // whatever the cwd happens to be); realpath() so the autoloader sees one form.
            $abs = static fn (string $p): bool => function_exists('path_is_absolute')
                ? path_is_absolute($p)
                : preg_match('#^(/|[A-Za-z]:[\\\\/]|\\\\\\\\)#', $p) === 1;
            $clean = [];
            foreach ($paths as $p) {
                if (!is_string($p) || $p === '' || !$abs($p) || !is_dir($p)) {
                    continue;
                }
                $real = realpath($p);
                if ($real !== false) {
                    $clean[] = $real;
                }
            }
            $paths = array_values(array_unique($clean));
            if ($paths !== []) {
                \FluxFiles\ModuleAutoloader::register($paths);
            }
        }
        do_action('fluxfiles_loaded', self::instance());
    }

    /**
     * Plugin activation — create storage directory and set default options.
     */
    public function activate(bool $networkWide = false): void
    {
        if ($networkWide && self::isMultisite() && function_exists('get_sites')) {
            // Network activation runs this once, on the main site only: every other
            // sub-site would be left without a secret ("Unable to generate token").
            // WordPress records the plugin as active only AFTER this hook returns, so the
            // loop has a budget (sites and seconds) and is skipped on a large network; the
            // sites it does not reach are set up by ensureSiteReady() on their first request.
            $network = function_exists('get_current_network_id') ? (int) get_current_network_id() : 1;
            if (!(function_exists('wp_is_large_network') && wp_is_large_network('sites'))) {
                $maxSites = max(0, (int) apply_filters('fluxfiles_activation_max_sites', 200));
                $deadline = microtime(true) + (float) apply_filters('fluxfiles_activation_budget_seconds', 10);
                $done = 0;
                $offset = 0;
                $batch = 100;
                do {
                    $ids = (array) get_sites(['fields' => 'ids', 'number' => $batch, 'offset' => $offset, 'network_id' => $network]);
                    foreach ($ids as $id) {
                        if ($done >= $maxSites || microtime(true) >= $deadline) {
                            break 2;
                        }
                        switch_to_blog((int) $id);
                        try {
                            self::initSite();
                        } finally {
                            restore_current_blog();
                        }
                        $done++;
                    }
                    $offset += $batch;
                } while (count($ids) === $batch);
            }
        } else {
            self::initSite();
        }

        flush_rewrite_rules();
    }

    /**
     * A site created while FluxFiles is network-active gets its own defaults + storage
     * root (priority > 100 so core has populated the new site's options first).
     *
     * @param mixed $site WP_Site
     */
    public static function onNewSite($site): void
    {
        if (!is_object($site) || empty($site->blog_id) || !self::networkActive()) {
            return;
        }
        switch_to_blog((int) $site->blog_id);
        try {
            self::initSite();
        } finally {
            restore_current_blog();
        }
    }

    private static function networkActive(): bool
    {
        if (!function_exists('is_plugin_active_for_network') && defined('ABSPATH') && is_file(ABSPATH . 'wp-admin/includes/plugin.php')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        return function_exists('is_plugin_active_for_network')
            && is_plugin_active_for_network(plugin_basename(FLUXFILES_PLUGIN_FILE));
    }

    /**
     * Safety net behind activation: a site that never ran initSite() (added before
     * this was network-aware, imported, cloned, or activated by a deploy tool that
     * skips the hook) gets its defaults on its first request instead of failing
     * every token with "secret is not configured". One cheap option read once set.
     */
    public static function ensureSiteReady(): void
    {
        if (get_option('fluxfiles_secret', false) === false) {
            self::initSite();
        }
    }

    /**
     * Per-site setup: storage directory + protection files, default options and the
     * DB tables, for the CURRENT blog (the caller switches blogs on multisite).
     */
    public static function initSite(): void
    {
        // Decide the storage base before anything creates a directory, so an
        // existing wp-content/fluxfiles is kept and a fresh install lands in uploads/.
        FluxFilesStorage::decide();
        $storagePath = self::storagePath();

        if (!FluxFilesStorage::onFallback()) {
            if (!is_dir($storagePath)) {
                wp_mkdir_p($storagePath);
            }
            if (!is_dir($storagePath . '/uploads')) {
                wp_mkdir_p($storagePath . '/uploads');
            }
            self::protectStorage();
        }

        // Set default options if not already set
        if (get_option('fluxfiles_secret') === false) {
            update_option('fluxfiles_secret', wp_generate_password(32, false));
        }
        if (get_option('fluxfiles_disks') === false) {
            update_option('fluxfiles_disks', ['local']);
        }
        if (get_option('fluxfiles_default_perms') === false) {
            update_option('fluxfiles_default_perms', ['read', 'write', 'delete']);
        }
        if (get_option('fluxfiles_max_upload') === false) {
            update_option('fluxfiles_max_upload', 10);
        }
        if (get_option('fluxfiles_max_storage') === false) {
            update_option('fluxfiles_max_storage', 0);
        }
        if (get_option('fluxfiles_ttl') === false) {
            update_option('fluxfiles_ttl', 3600);
        }

        FluxFilesDbSchema::install();
    }

    /**
     * Plugin deactivation.
     */
    public function deactivate(): void
    {
        flush_rewrite_rules();
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    /**
     * Get the FluxFiles storage directory path
     * (FLUXFILES_STORAGE_DIR > `fluxfiles_storage_base` filter > option; see FluxFilesStorage).
     */
    public static function storagePath(): string
    {
        $base = FluxFilesStorage::base();
        $site = self::multisiteSegment();
        return $site === '' ? $base : $base . '/' . $site;
    }

    /**
     * Remove the counters the JSON-file rate limiter kept in the storage root up to
     * plugin 1.3.7 (`rate_limit.json`, `rate_limit.d/<shard>.json`). The limiter now
     * lives in the database; this runs once, on the schema upgrade. Only those exact
     * names are touched.
     */
    public static function removeLegacyRateLimitFiles(): void
    {
        $root = self::storagePath();
        if ($root === '' || !is_dir($root)) {
            return;
        }
        if (is_file($root . '/rate_limit.json')) {
            wp_delete_file($root . '/rate_limit.json');
        }
        $shards = $root . '/rate_limit.d';
        if (is_dir($shards) && !is_link($shards)) {
            foreach ((array) glob($shards . '/*') as $f) {
                if (is_string($f) && is_file($f) && !is_link($f)) {
                    wp_delete_file($f);
                }
            }
            if (count((array) scandir($shards)) === 2) {
                rmdir($shards); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- removes the plugin's own now-empty legacy directory; WP_Filesystem may need credentials outside wp-admin
            }
        }
    }

    /**
     * `sites/<blog_id>` on a multisite network, '' on a single site. Every blog
     * gets its OWN storage root (uploads, `_fluxfiles/` index/audit/trash, rate
     * limits): the token `prefix` is empty by default, so a shared root would let
     * any sub-site user address every other site's files. Blog 1 is included on
     * purpose — its root must not be the parent of `sites/2`.
     */
    private static function multisiteSegment(): string
    {
        if (!function_exists('is_multisite') || !is_multisite()) {
            return '';
        }
        $id = function_exists('get_current_blog_id') ? (int) get_current_blog_id() : 1;
        return 'sites/' . max(1, $id);
    }

    /**
     * The local disk root relative to the directory its public URL is built from
     * (wp-content, or the uploads dir when the base lives there); '' when the
     * storage is outside both and has no public URL.
     */
    public static function uploadsRelPath(): string
    {
        return FluxFilesStorage::relPath(self::storagePath() . '/uploads');
    }

    /** Bump when the generated rules change, so existing installs get rewritten. */
    private const PROTECT_VERSION = 2;
    private const PROTECT_MARKER  = FluxFilesStorage::PROTECT_MARKER;

    /**
     * Write web-server rules into the storage dir, which lives under the publicly
     * served wp-content/. The standalone app gets these from router.php / the
     * shipped nginx config; WordPress serves the directory raw, so without them:
     *
     *  - `uploads/…/_fluxfiles/` (audit log with IPs, search index, trash.json
     *    and every tenant's soft-deleted bytes, the pre-watermark originals) was
     *    downloadable by anyone;
     *  - an uploaded .html/.svg rendered as active content in the SAME origin as
     *    wp-admin — a stored-XSS path WordPress core itself closes for Authors;
     *  - a host that maps `.php8`/`.pht`/… to PHP could execute an upload.
     *
     * Apache / LiteSpeed only (`.htaccess`); nginx sites must add the equivalent
     * rules by hand (see readme.txt), or enable "private local storage".
     * Idempotent and cheap (one file_exists per call); never overwrites a file
     * the operator wrote themselves (no marker), only our own older versions.
     */
    public static function protectStorage(): void
    {
        $root = self::storagePath();
        $uploads = $root . '/uploads';
        if (!is_dir($uploads)) {
            return;
        }
        self::writeProtectFile($root . '/.htaccess', self::rootHtaccess());
        // Private local storage: nothing under uploads/ may be fetched by its plain URL
        // (files stream through the signed REST route), so the folder is denied too.
        if ((bool) get_option('fluxfiles_local_private', false)) {
            self::writeProtectFile($uploads . '/.htaccess', self::privateUploadsHtaccess(), '-private');
        } else {
            self::writeProtectFile($uploads . '/.htaccess', self::uploadsHtaccess());
        }
        foreach ([$root, $uploads] as $dir) {
            if (!file_exists($dir . '/index.php')) {
                @file_put_contents($dir . '/index.php', FluxFilesStorage::INDEX_STUB);
            }
        }
    }

    private static function writeProtectFile(string $path, string $body, string $variant = ''): void
    {
        $header = self::PROTECT_MARKER . self::PROTECT_VERSION . $variant;
        if (is_file($path)) {
            $current = (string) @file_get_contents($path, false, null, 0, 256);
            if (strtok($current, "\r\n") === $header) {
                return; // already current (this mode)
            }
            if (strpos($current, self::PROTECT_MARKER) === false) {
                return; // operator-authored — leave it alone
            }
        }
        @file_put_contents($path, $header . "\n" . $body);
    }

    /** Storage root: runtime state only — nothing here is public except uploads/. */
    private static function rootHtaccess(): string
    {
        return <<<'HTACCESS'
# Rate-limit state, demo/ssh runtime files: never web-served.
<IfModule mod_authz_core.c>
    Require all denied
</IfModule>
<IfModule !mod_authz_core.c>
    Order deny,allow
    Deny from all
</IfModule>
HTACCESS;
    }

    /** Private local storage: the whole uploads folder is denied; files are only served through the signed REST route. */
    private static function privateUploadsHtaccess(): string
    {
        return <<<'HTACCESS'
# Private local storage: uploads are never fetched by their plain URL.
<IfModule mod_authz_core.c>
    Require all denied
</IfModule>
<IfModule !mod_authz_core.c>
    Order deny,allow
    Deny from all
</IfModule>
HTACCESS;
    }

    /** Public user uploads: serve as inert bytes, never as code or active content. */
    private static function uploadsHtaccess(): string
    {
        return <<<'HTACCESS'
<IfModule mod_authz_core.c>
    Require all granted
</IfModule>
<IfModule !mod_authz_core.c>
    Order allow,deny
    Allow from all
</IfModule>

# Storage-resident bookkeeping at ANY depth (a path-scoped tenant keeps it at
# <prefix>/_fluxfiles/), case-insensitively, plus every dotfile.
RedirectMatch 403 (?i)/_fluxfiles(/|$)
RedirectMatch 403 /\.

# Never hand an upload to a script handler.
<IfModule mod_php.c>
    php_flag engine off
</IfModule>
<IfModule mod_php7.c>
    php_flag engine off
</IfModule>
RemoveHandler .php .php3 .php4 .php5 .php7 .php8 .pht .phtml .phar .cgi .pl .py .shtml
<FilesMatch "\.(?i:php[0-9]?|pht|phtml?|phar|phps|pgif|shtml?|stm|cgi|pl|py|asp|aspx|jsp)$">
    <IfModule mod_authz_core.c>
        Require all denied
    </IfModule>
    <IfModule !mod_authz_core.c>
        Order deny,allow
        Deny from all
    </IfModule>
</FilesMatch>

# HTML/XML-family documents are never rendered (works without mod_headers).
# Apache maps EVERY extension in a name, so `a.html.zz` is text/html: match `(\.|$)`.
<FilesMatch "\.(?i:html?|xht(ml)?|shtml?|xml|xslt?)(\.|$)">
    ForceType application/octet-stream
</FilesMatch>
<IfModule !mod_headers.c>
    # No CSP sandbox available: no upload may render as a document (SVG, RDF,
    # MathML, any +xml type), so every file is served as plain bytes.
    ForceType application/octet-stream
</IfModule>

<IfModule mod_headers.c>
    Header always set X-Content-Type-Options "nosniff"
    # Images still display; scripts inside an SVG/HTML opened directly cannot run.
    Header always set Content-Security-Policy "sandbox"
    <FilesMatch "\.(?i:html?|xht(ml)?|shtml?|xml|xslt?|svgz?)(\.|$)">
        Header always set Content-Disposition "attachment"
    </FilesMatch>
</IfModule>
HTACCESS;
    }

    /** Diagnostics go to the PHP error log only when the site runs with WP_DEBUG. */
    public static function debugLog(string $msg): void
    {
        if (defined('WP_DEBUG') && WP_DEBUG) {
            error_log($msg); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- gated on WP_DEBUG
        }
    }

    /**
     * The licence verifier. The free plugin has no licence of its own: it is NoLicense
     * unless an add-on (FluxFiles Pro) returns a LicenseCheckInterface from the
     * `fluxfiles_license` filter (anything else is ignored). Every paid-module gate in
     * the plugin goes through this, and core reads it via ModuleRegistry::license().
     */
    public static function license(): \FluxFiles\LicenseCheckInterface
    {
        try {
            $custom = apply_filters('fluxfiles_license', null);
        } catch (\Throwable $e) {
            // A throwing filter must fail closed (no licence), not 500 the caller.
            self::debugLog('FluxFiles: fluxfiles_license filter threw ' . get_class($e));
            return new \FluxFiles\NoLicense();
        }
        return $custom instanceof \FluxFiles\LicenseCheckInterface ? $custom : new \FluxFiles\NoLicense();
    }

    /**
     * `debug_information` filter: a "FluxFiles" section in Site Health > Info, built from
     * core's AboutInfo (the same report as `fluxfiles about` / `artisan about`). Never
     * carries a key, credential or endpoint. Rows that name disks, the licence or the
     * SSRF allow-list are `private`, so "Copy site info to clipboard" leaves them out of
     * a support ticket. Every value is escaped here, not trusted to the renderer.
     * Against an older core without AboutInfo it degrades to the plugin version alone.
     *
     * @param array<string,mixed> $info
     * @return array<string,mixed>
     */
    public static function siteHealthInfo(array $info): array
    {
        $esc = static fn ($v): string => function_exists('esc_html') ? esc_html((string) $v) : htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $fields = [
            'plugin_version' => ['label' => 'Plugin version', 'value' => $esc(defined('FLUXFILES_VERSION') ? FLUXFILES_VERSION : 'unknown'), 'private' => false],
        ];
        $bundledCore = self::bundledCoreVersion();
        if ($bundledCore !== null) {
            $fields['bundled_core'] = ['label' => 'Bundled core', 'value' => $esc($bundledCore), 'private' => false];
        }
        if (class_exists(\FluxFiles\AboutInfo::class)) {
            try {
                $ssrf = defined('FLUXFILES_SSRF_ALLOW_HOSTS')
                    ? constant('FLUXFILES_SSRF_ALLOW_HOSTS')
                    // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- operator configuration from the environment (not user input), only parsed or compared
                    : (getenv('FLUXFILES_SSRF_ALLOW_HOSTS') ?: ($_ENV['FLUXFILES_SSRF_ALLOW_HOSTS'] ?? ''));
                $about = \FluxFiles\AboutInfo::collect([
                    'env' => array_merge($_ENV, $bundledCore !== null ? ['FLUXFILES_CORE_VERSION' => $bundledCore] : [], [
                        'FLUXFILES_STORAGE_BACKEND' => (string) get_option('fluxfiles_storage_backend', 'json'),
                        'FLUXFILES_SSRF_ALLOW_HOSTS' => (string) $ssrf,
                    ]),
                    'disks' => self::diskConfigs(),
                    // core ships inside the plugin zip: don't tell a WP admin to set an env var
                    'bundled_with' => defined('FLUXFILES_VERSION') ? 'plugin ' . FLUXFILES_VERSION : null,
                ]);
                foreach (\FluxFiles\AboutInfo::rows($about) as $i => $row) {
                    $fields['about_' . $i] = ['label' => $esc($row['label']), 'value' => $esc($row['value']), 'private' => $row['private']];
                }
            } catch (\Throwable $e) {
                $fields['about_error'] = ['label' => 'Report', 'value' => 'unavailable', 'private' => false];
            }
        } else {
            $fields['about_unavailable'] = ['label' => 'Report', 'value' => 'update the bundled FluxFiles core for the full report', 'private' => false];
        }
        $info['fluxfiles'] = ['label' => 'FluxFiles', 'fields' => $fields];
        return $info;
    }

    /**
     * The release of the core bundled in this build, as stamped by build-wordpress.sh from
     * the latest core-v* tag; null in an unstamped (dev checkout) copy. The bundled core
     * has no Composer metadata, so AboutInfo cannot discover its version by itself.
     */
    public static function bundledCoreVersion(): ?string
    {
        if (!defined('FLUXFILES_CORE_VERSION')) {
            return null;
        }
        $v = (string) constant('FLUXFILES_CORE_VERSION');
        return preg_match('/^[0-9]+\.[0-9]+\.[0-9]+$/', $v) === 1 ? $v : null;
    }

    /**
     * FLUXFILES_SSRF_ALLOW_HOSTS for a server on the operator's private network, as a
     * wp-config.php constant or a real env var. Deliberately no Settings field: it
     * loosens the SSRF guard, so it stays with whoever controls the server.
     */
    public static function seedSsrfAllowHosts(): void
    {
        $raw = defined('FLUXFILES_SSRF_ALLOW_HOSTS')
            ? constant('FLUXFILES_SSRF_ALLOW_HOSTS')
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- operator configuration from the environment (not user input), only parsed or compared
            : (getenv('FLUXFILES_SSRF_ALLOW_HOSTS') ?: ($_ENV['FLUXFILES_SSRF_ALLOW_HOSTS'] ?? ''));
        \FluxFiles\SsrfGuard::setAllowHosts((string) $raw);
    }

    /**
     * Gate and send a module's recipient page (share / intake) with the API base pointed
     * at this site's REST namespace. Used by the REST `<module>/page`
     * routes.
     *
     * Core's PublicRoutes::dispatch() cannot be used for pages: it hard-codes
     * `/api/fm` as the base (right for standalone, wrong here), so the gate is repeated
     * in the same order (secret configured -> module installed -> licensed) and the page
     * is rendered via PublicRoutes::page(). A gate failure is core's standard
     * `{data,error,error_code}` envelope. Sends headers and body; the caller exits.
     *
     * On multisite the caller must already have switched to the link's blog, so the
     * secret, licence and frame-ancestors read here are that site's.
     *
     * @param string $apiBase REST base the page calls, no trailing slash
     */
    public static function servePublicPage(string $which, string $apiBase): void
    {
        try {
            if (!in_array($which, ['share', 'intake'], true)) {
                throw new \FluxFiles\ApiException('Not found', 404, 'not_found');
            }
            $secret = (string) get_option('fluxfiles_secret', '');
            if ($secret === '' || $secret === \FluxFiles\PublicContext::DEFAULT_SECRET) {
                throw new \FluxFiles\ApiException('FLUXFILES_SECRET is not configured', 500, 'server_error');
            }
            \FluxFiles\ModuleRegistry::requireServer($which, self::license());
            $html = \FluxFiles\PublicRoutes::page($which, $apiBase);
            if ($html === null) {
                // Installed, but too old to ship its page (or core cannot find it).
                throw new \FluxFiles\ApiException(
                    "The '{$which}' module needs an update",
                    501,
                    'module_update_required',
                    ['module' => $which]
                );
            }
        } catch (\FluxFiles\ApiException $e) {
            $body = ['data' => null, 'error' => $e->getMessage()];
            if ($e->getErrorCode() !== null) {
                $body['error_code'] = $e->getErrorCode();
            }
            if ($e->getErrorParams()) {
                $body['error_params'] = $e->getErrorParams();
            }
            status_header($e->getHttpCode());
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: private, no-store');
            header('Referrer-Policy: no-referrer');
            header('X-Content-Type-Options: nosniff');
            self::emitRaw((string) wp_json_encode($body));
            return;
        }

        // The URL carries the token: no Referer leak, no shared-proxy caching.
        status_header(200);
        header('Content-Type: text/html; charset=utf-8');
        header('Referrer-Policy: no-referrer');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, no-store');
        // Same frame-ancestors policy as the WP UI (self + site origins, filterable) —
        // core's FrameAncestors helper reads only $_ENV, which WordPress never fills.
        foreach (FluxFilesApi::uiHtmlHeaders('en', false) as $h) {
            if (stripos($h, 'Content-Security-Policy:') === 0) {
                header($h);
            }
        }
        // A complete static HTML page from the module; the only dynamic value (the API
        // base) is attribute-escaped by PublicRoutes::injectApiBase().
        self::emitRaw($html);
    }

    /**
     * Write a complete, already-final response body (a bundled UI page/asset or a module's
     * static page) to the output stream. Callers have sent the real Content-Type and
     * nosniff first; HTML-escaping would corrupt the document.
     */
    public static function emitRaw(string $body): void
    {
        // Plain output, no stream handles (the WordPress.org scanner flags those).
        echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a complete, final document (bundled UI page/asset, a module's static page, or JSON) sent after its real Content-Type and nosniff; escaping would corrupt it
    }

    /**
     * Locate a core asset path. Release ZIPs bundle core under <plugin>/{public,assets,lang};
     * monorepo dev checkouts have them at packages/core/{public,assets,lang}.
     */
    public static function corePath(string $subdir): ?string
    {
        $candidates = [
            FLUXFILES_PLUGIN_DIR . $subdir,
            dirname(FLUXFILES_PLUGIN_DIR) . '/core/' . $subdir, // @fluxfiles-dev-only (monorepo checkout; stripped from the release zip)
        ];
        foreach ($candidates as $path) {
            if (is_dir($path)) {
                return rtrim($path, '/');
            }
        }
        return null;
    }

    /**
     * The translations the UI page carries: the boot share when core can send the rest
     * later (`?ns=`), else the whole locale.
     */
    public static function uiMessagesJson(\FluxFiles\I18n $i18n): string
    {
        return method_exists($i18n, 'toBootJson') ? $i18n->toBootJson() : $i18n->toJson();
    }

    /**
     * The `?ns=` answer of the lang route: the named namespaces only. Null when there is
     * no `ns` to apply (absent, or a core that only knows whole files); false when the
     * value is refused.
     *
     * @param mixed $ns
     * @return array<string,mixed>|false|null
     */
    public static function uiLangSubset(string $langDir, string $locale, $ns)
    {
        if ($ns === null || !method_exists(\FluxFiles\I18n::class, 'parseNs')) {
            return null;
        }
        $names = \FluxFiles\I18n::parseNs($ns);
        return $names === null ? false : (new \FluxFiles\I18n($langDir, $locale))->subset($names);
    }

    /**
     * The public URL of a bundled recipient page (share.html / intake.html), with the
     * one-shot token attached.
     *
     * Standalone serves these from /public/ at the site root; a WordPress site has no
     * such path, so the link is this site's own REST `<module>/page` route, which injects
     * the REST base the static page cannot know. get_rest_url() is per blog, so on
     * multisite the link already names the minting site and needs no `blog` hint; and on
     * plain permalinks it is the `?rest_route=` form (the token is appended with `&`).
     */
    public static function publicLinkUrl(string $page, string $token = ''): string
    {
        $which = $page === 'intake.html' ? 'intake' : 'share';
        $path = 'fluxfiles/v1/api/fm/' . $which . '/page';
        $url = self::isMultisite() && function_exists('get_rest_url')
            ? get_rest_url((int) get_current_blog_id(), $path)
            : rest_url($path);
        // Token omitted = the BASE url, which is what the *_base_url claims carry: the
        // module appends the token itself, so a base that already had one would
        // produce two and resolve the wrong (first) value.
        return $token !== '' ? add_query_arg(['token' => rawurlencode($token)], $url) : $url;
    }

    public static function isMultisite(): bool
    {
        return function_exists('is_multisite') && is_multisite();
    }

    /**
     * What the REST `<module>/page` route does with a `?blog=` hint (carried by an
     * old link). The target is built from the validated
     * site record, never from the request, so it cannot be steered to another host.
     *
     * @param mixed $blogParam raw `?blog=` value
     * @return array{0:int,1:?string} [200, null] serve here; [404, null] bad blog;
     *                                [302, url] redirect to that blog's own page route
     */
    public static function publicPageRedirect(string $which, $blogParam, string $token): array
    {
        if (!self::isMultisite() || $blogParam === null || $blogParam === '') {
            return [200, null];
        }
        $base = self::publicLinkRestBase($blogParam);
        if ($base === null) {
            return [404, null];
        }
        if ($base === rtrim(rest_url('fluxfiles/v1/api/fm'), '/')) {
            return [200, null];
        }
        $target = $base . '/' . ($which === 'intake' ? 'intake' : 'share') . '/page';
        return [302, $token !== '' ? add_query_arg(['token' => rawurlencode($token)], $target) : $target];
    }

    /**
     * The REST base the recipient page must call, for the site a public link belongs to.
     * Returns null when the link names a blog that is not a live, public site (the caller
     * answers 404). Single site: always this site's base, `$blogParam` is ignored.
     * Multisite: a missing `blog` means the current site (pre-1.0.4 behaviour).
     *
     * @param mixed $blogParam raw `?blog=` value
     */
    public static function publicLinkRestBase($blogParam): ?string
    {
        if (!self::isMultisite()) {
            return rtrim(rest_url('fluxfiles/v1/api/fm'), '/');
        }
        if ($blogParam === null || $blogParam === '') {
            $id = (int) get_current_blog_id();
        } elseif (is_string($blogParam) && preg_match('/^[1-9][0-9]{0,9}\z/', $blogParam) === 1) {
            $id = (int) $blogParam;
        } else {
            return null;
        }
        if (!function_exists('get_site') || !function_exists('get_rest_url')) {
            return null;
        }
        $site = get_site($id);
        if (!$site || (int) $site->blog_id !== $id) {
            return null;
        }
        foreach (['deleted', 'archived', 'spam'] as $flag) {
            if (!empty($site->$flag)) {
                return null;
            }
        }
        return rtrim(get_rest_url($id, 'fluxfiles/v1/api/fm'), '/');
    }

    /**
     * Get disk configurations.
     */
    public static function diskConfigs(): array
    {
        $storagePath = self::storagePath();
        $localUrl = FluxFilesStorage::url($storagePath . '/uploads');

        $disks = [];
        // No local disk at all while the storage base is the unusable-uploads fallback
        // (stream-wrapper uploads such as S3 Uploads / WP-Stateless): it would create
        // directories there without the storage protection files. A request for `local`
        // then fails with core's disk-not-configured error.
        if (!FluxFilesStorage::onFallback()) {
            $disks['local'] = [
                'driver' => 'local',
                'root'   => $storagePath . '/uploads',
                // '' = the base is outside uploads/ and wp-content/ (custom
                // FLUXFILES_STORAGE_DIR): no public URL, bytes go through /stream.
                'url'    => $localUrl,
                // The plugin's own protection files in the disk root: listed by no
                // one (core matches these exact root keys only).
                'hidden_files' => FluxFilesStorage::guardFiles(),
                // true = files are NOT served from the public 'url' above; the UI's
                // list() marks them gated and the embedded client fetches bytes via
                // the signed `/api/fm/stream` route instead. Off by default (the WP
                // content dir is normally web-served).
                'private' => (bool) get_option('fluxfiles_local_private', false) || $localUrl === '',
            ];
        }

        // S3
        $s3Bucket = get_option('fluxfiles_s3_bucket', '');
        if (!empty($s3Bucket)) {
            $disks['s3'] = [
                'driver'     => 's3',
                'region'     => get_option('fluxfiles_s3_region', 'ap-southeast-1'),
                'bucket'     => $s3Bucket,
                'key'        => get_option('fluxfiles_s3_key', ''),
                'secret'     => get_option('fluxfiles_s3_secret', ''),
                // Custom S3-compatible endpoint (MinIO / DO Spaces). Empty = native AWS.
                'endpoint'   => get_option('fluxfiles_s3_endpoint', ''),
                // 'private' = presigned URLs (default); 'public' = direct object URLs.
                'visibility' => get_option('fluxfiles_s3_visibility', 'private'),
                'public_url' => get_option('fluxfiles_s3_public_url', ''),
                // Presigned GET-URL lifetime (seconds) on a private disk. Default 1h.
                'url_ttl'    => (int) get_option('fluxfiles_s3_url_ttl', 3600),
            ];
        }

        // R2
        $r2Bucket = get_option('fluxfiles_r2_bucket', '');
        if (!empty($r2Bucket)) {
            $accountId = get_option('fluxfiles_r2_account_id', '');
            $disks['r2'] = [
                'driver'     => 's3',
                'endpoint'   => "https://{$accountId}.r2.cloudflarestorage.com",
                'region'     => 'auto',
                'bucket'     => $r2Bucket,
                'key'        => get_option('fluxfiles_r2_key', ''),
                'secret'     => get_option('fluxfiles_r2_secret', ''),
                // 'public' needs a public bucket + public_url (r2.dev / custom domain).
                'visibility' => get_option('fluxfiles_r2_visibility', 'private'),
                'public_url' => get_option('fluxfiles_r2_public_url', ''),
                // Presigned GET-URL lifetime (seconds) on a private disk. Default 1h.
                'url_ttl'    => (int) get_option('fluxfiles_r2_url_ttl', 3600),
            ];
        }

        // SFTP: exists only when a host is saved (Settings › Cloud). allow_chmod stays
        // forced false on every token (disableFileEditing()), so the permissions dialog
        // never appears on it.
        $sftpHost = trim((string) get_option('fluxfiles_sftp_host', ''));
        if ($sftpHost !== '') {
            $disks['sftp'] = [
                'driver'                 => 'sftp',
                'host'                   => $sftpHost,
                'port'                   => (int) get_option('fluxfiles_sftp_port', 22) ?: 22,
                'username'               => (string) get_option('fluxfiles_sftp_username', ''),
                'password'               => (string) get_option('fluxfiles_sftp_password', ''),
                'private_key'            => (string) get_option('fluxfiles_sftp_private_key', ''),
                'private_key_passphrase' => (string) get_option('fluxfiles_sftp_private_key_passphrase', ''),
                'root'                   => (string) get_option('fluxfiles_sftp_root', '') ?: '/',
                // Colon-hex host-key pin(s); empty = trust any key unless require_host_key is on.
                'host_fingerprint'       => (string) get_option('fluxfiles_sftp_host_fingerprint', ''),
                'require_host_key'       => get_option('fluxfiles_sftp_require_host_key', '0') === '1',
                'strict_algorithms'      => get_option('fluxfiles_sftp_strict_algorithms', '0') === '1',
            ];
        }

        return $disks;
    }

    /**
     * Generate a JWT token for a WordPress user.
     */
    public static function generateToken(
        int $userId,
        array $overrides = []
    ): string {
        $secret = get_option('fluxfiles_secret', '');

        if (empty($secret)) {
            throw new \RuntimeException('FluxFiles secret is not configured.');
        }

        $defaultPerms  = get_option('fluxfiles_default_perms', ['read', 'write', 'delete']);
        $defaultDisks  = self::withoutUnusableLocal((array) get_option('fluxfiles_disks', ['local']));
        $maxUpload     = (int) get_option('fluxfiles_max_upload', 10);
        $maxStorage    = (int) get_option('fluxfiles_max_storage', 0);
        $maxFiles      = (int) get_option('fluxfiles_max_files', 0);
        $ttl           = (int) get_option('fluxfiles_ttl', 3600);

        $now = time();

        // Role preset (DX sugar, docs/design/ACL-ROLE-PRESETS-DESIGN.md): resolved BEFORE the
        // base payload array, because `perms` already has an unconditional default baked
        // into that array below — a plain "set if absent" guard would never fire for it.
        $roleDefaults = self::rolePreset(isset($overrides['role']) ? (string) $overrides['role'] : null);

        $payload = [
            'sub'         => (string) $userId,
            'iat'         => $now,
            'exp'         => $now + ($overrides['ttl'] ?? $ttl),
            'jti'         => bin2hex(random_bytes(12)),
            'perms'       => $overrides['perms'] ?? ($roleDefaults['perms'] ?? $defaultPerms),
            'disks'       => isset($overrides['disks']) ? self::withoutUnusableLocal((array) $overrides['disks']) : $defaultDisks,
            'prefix'      => $overrides['prefix'] ?? '',
            'max_upload'  => $overrides['max_upload'] ?? $maxUpload,
            'allowed_ext' => $overrides['allowed_ext'] ?? null,
            'max_storage' => $overrides['max_storage'] ?? $maxStorage,
            'max_files'   => $overrides['max_files'] ?? $maxFiles,
        ];

        if (array_key_exists('owner_only', $overrides) ? (bool) $overrides['owner_only'] : ($roleDefaults['owner_only'] ?? false)) {
            $payload['owner_only'] = true;
        }
        self::applyTenantOverrides($payload, $overrides, $roleDefaults);
        // Last, so neither `allowed_ext` nor the raw `claims` escape hatch can undo it.
        self::restrictActiveContent($payload, $userId);
        self::disableFileEditing($payload);

        return \FluxFiles\JwtCompat::encode(self::sealWebhook($payload, (string) $secret), $secret);
    }

    /**
     * The WordPress plugin is a sandboxed media/document library, never a code or
     * file-content editor (WordPress.org guideline: no arbitrary code insertion or
     * execution). Runs last on every token, after role presets, overrides, the raw
     * `claims` escape hatch and the `fluxfiles_token_overrides` filter:
     *
     *  - `allow_code_edit`: core's putContent() deliberately skips the dangerous-
     *    extension block (editing an existing .php is its job on a server you manage),
     *    so it is forced false. Read-only previews (getContent) are unaffected.
     *  - `allow_chmod`: only meaningful on SFTP disks, which exist in WordPress only
     *    through a developer-minted BYOB token. Forced false everywhere rather than
     *    per disk type: simpler, and nothing in the UI depends on it.
     *
     *  - `terminal_pty_url`: no terminal or shell entry in the WordPress plugin; the
     *    claim is removed so the UI toolbar never shows one.
     *
     * @param array<string,mixed> $payload
     */
    private static function disableFileEditing(array &$payload): void
    {
        $payload['allow_code_edit'] = false;
        $payload['allow_chmod']     = false;
        unset($payload['terminal_pty_url']);
    }

    /**
     * File types that render as ACTIVE content (script/markup/server code) when
     * served from the site's own origin. A user without `unfiltered_html` can never
     * be handed a token that uploads them, whatever the override or filter says.
     */
    private const ACTIVE_CONTENT_EXT = [
        'html', 'htm', 'xhtml', 'shtml', 'shtm', 'svg', 'svgz', 'xml', 'xsl', 'xslt',
        'js', 'mjs', 'cjs', 'swf', 'phtml', 'pht', 'phar', 'phps',
    ];

    /**
     * Stored XSS guard (Author → Administrator). The local disk lives under
     * wp-content/, the SAME origin as wp-admin, and only Apache gets the .htaccess
     * that serves uploads inertly — on nginx an uploaded .html/.svg runs script as
     * the site. WordPress itself withholds these types from anyone lacking
     * `unfiltered_html`; FluxFiles used to mint `allowed_ext: null` (= everything).
     *
     * For such a user the minted `allowed_ext` becomes: the requested list (or, when
     * unrestricted, everything) ∩ the extensions get_allowed_mime_types() grants that
     * user, minus ACTIVE_CONTENT_EXT and php*. An empty result stays `[]`, which core
     * reads as "nothing allowed" (fail closed), never as "no restriction".
     * Outside WordPress (no user_can()/get_allowed_mime_types()) it is a no-op.
     *
     * @param array<string,mixed> $payload
     */
    private static function restrictActiveContent(array &$payload, int $userId): void
    {
        $clamped = self::activeContentExtensions($payload['allowed_ext'] ?? null, $userId);
        if ($clamped !== false) {
            $payload['allowed_ext'] = $clamped;
        }
    }

    /**
     * The extension list a token for $userId may carry: false = leave it as is (the
     * user has unfiltered_html, or this is not WordPress), otherwise the clamped list
     * (see restrictActiveContent()). FluxFilesApi applies it again to every incoming
     * Bearer token, so a token minted before a demotion, or signed outside
     * generateToken(), cannot upload active content either.
     *
     * @param mixed $requested the token's allowed_ext (null = unrestricted)
     * @return list<string>|false
     */
    public static function activeContentExtensions($requested, int $userId)
    {
        if (!function_exists('user_can') || !function_exists('get_allowed_mime_types')) {
            return false;
        }
        if ($userId > 0 && user_can($userId, 'unfiltered_html')) {
            return false;
        }
        // The token's user, not the current one: get_allowed_mime_types(null) would
        // judge whoever is logged in (an admin minting a token for an Author).
        $wpExt = [];
        foreach (array_keys((array) get_allowed_mime_types($userId > 0 ? $userId : null)) as $group) {
            foreach (explode('|', strtolower((string) $group)) as $ext) {
                $ext = trim($ext);
                if ($ext !== '') {
                    $wpExt[$ext] = true;
                }
            }
        }
        $candidates = is_array($requested)
            ? array_map(static fn ($e) => strtolower(ltrim(trim((string) $e), '.')), $requested)
            : array_keys($wpExt);
        $out = [];
        foreach ($candidates as $ext) {
            if ($ext === '' || !isset($wpExt[$ext]) || in_array($ext, self::ACTIVE_CONTENT_EXT, true)
                || strncmp($ext, 'php', 3) === 0) {
                continue;
            }
            $out[$ext] = true;
        }
        return array_keys($out);
    }

    /**
     * Forward the optional per-tenant override claims into a token payload. The
     * core sanitizes/clamps them on decode, so this only copies them — no hard
     * dependency on a specific core method.
     *
     * @param array<string,mixed> $payload
     * @param array<string,mixed> $overrides
     */
    /** @param array<string,mixed> $payload */
    private static function applyEditionPreset(array &$payload, ?string $edition): void
    {
        if ($edition === null || $edition === '') {
            return;
        }
        // The free plugin ships no editions: an add-on (FluxFiles Pro) registers them.
        // Shape: ['<edition>' => ['allow_x' => true, ...]]; anything malformed is skipped.
        $presets = apply_filters('fluxfiles_edition_presets', []);
        // Match case-insensitively: normalise the map's keys the same way $key is.
        if (is_array($presets)) {
            $presets = array_change_key_case($presets, CASE_LOWER);
        }
        $key = strtolower($edition);
        if (!is_array($presets) || !isset($presets[$key]) || !is_array($presets[$key])) {
            // A typo or an edition whose add-on is not installed: ignore (mint stays
            // valid, just without the extra claims) and tell the developer under WP_DEBUG.
            if (defined('WP_DEBUG') && WP_DEBUG && function_exists('_doing_it_wrong')) {
                _doing_it_wrong(
                    'fluxfiles_token',
                    sprintf('Unknown FluxFiles edition "%s" ignored (registered: %s).', esc_html($edition), is_array($presets) && $presets ? esc_html(implode(', ', array_keys($presets))) : 'none'),
                    '1.1.0'
                );
            }
            return;
        }
        foreach ($presets[$key] as $k => $v) {
            if (is_string($k) && !array_key_exists($k, $payload)) {
                $payload[$k] = $v;
            }
        }
    }

    /**
     * Look up a role preset's raw claim map (DX sugar, docs/design/ACL-ROLE-PRESETS-DESIGN.md).
     * `role` never itself becomes a JWT claim — it only ever expands, at mint time, into
     * ordinary claims the core already decodes. Mirrors packages/core/embed.php's
     * fluxfiles_role_preset() / packages/laravel/src/FluxFilesManager.php's rolePreset().
     *
     * @return array<string,mixed>
     */
    private static function rolePreset(?string $role): array
    {
        $presets = [
            'viewer'     => ['perms' => ['read'], 'owner_only' => true,
                              'allow_extract' => false, 'allow_chmod' => false],
            'editor'     => ['perms' => ['read', 'write'], 'owner_only' => true,
                              'allow_extract' => true, 'allow_chmod' => false],
            'admin'      => ['perms' => ['read', 'write', 'delete', 'audit'], 'owner_only' => false,
                              'allow_extract' => true, 'allow_chmod' => false, 'show_hidden' => true],
            'superadmin' => ['perms' => ['read', 'write', 'delete', 'audit'], 'owner_only' => false,
                              'allow_extract' => true, 'allow_chmod' => false, 'show_hidden' => true],
        ];

        if ($role === null || $role === '') {
            return [];
        }
        $key = strtolower($role);
        if (!isset($presets[$key])) {
            // An unknown role used to expand to NOTHING, so the token fell back to the
            // site-wide default perms (read+write+delete) — a typo like `'veiwer'`
            // failed OPEN. Refuse to mint instead.
            throw new \InvalidArgumentException('Unknown FluxFiles role "' . esc_html($role) . '" (expected: ' . esc_html(implode(', ', array_keys($presets))) . ')');
        }
        return $presets[$key];
    }

    /**
     * Map the CURRENT WordPress user's capabilities onto a role preset name,
     * so the minted token can never exceed what they may do on the site.
     *
     *   manage_options       → admin  (read/write/delete/audit, cross-owner)
     *   delete_others_posts  → admin  (an Editor already deletes other people's content),
     *                          minus `audit`, which only manage_options gets
     *   upload_files         → editor (read/write, owner_only)
     *   anything else        → viewer (read, owner_only)
     *
     * NOT `delete_posts`: that is "delete MY OWN posts" and every Contributor and
     * Author holds it by default, so mapping it to admin handed both roles a
     * cross-owner read/write/delete + code-edit + chmod token over the whole disk.
     *
     * The presets are still intersected with the site-wide
     * `fluxfiles_default_perms` ceiling by generateToken(): a role can only
     * ever narrow, never widen, what the operator configured. Returns null when
     * the capability functions are unavailable (non-WP context / unit stubs),
     * which leaves the previous behaviour untouched.
     */
    private static function roleForCapabilities(): ?string
    {
        if (!function_exists('current_user_can')) {
            return null;
        }
        if (current_user_can('manage_options') || current_user_can('delete_others_posts')) {
            return 'admin';
        }
        if (current_user_can('upload_files')) {
            return 'editor';
        }
        return 'viewer';
    }

    /**
     * Seal the webhook HMAC key into `webhook_secret_enc` right before encoding (a JWT is
     * signed, not encrypted). Needs core >= 1.1.3; on an older core a supplied secret is
     * refused rather than ever being emitted in plaintext.
     */
    private static function sealWebhook(array $payload, string $secret): array
    {
        return \FluxFiles\CredentialEncryptor::sealWebhookSecret($payload, $secret);
    }

    /**
     * Apply a role preset's default claims onto $payload. Only sets a claim when it's not
     * already present, so explicit overrides win. Deliberately excludes `perms` and
     * `owner_only` — both are already resolved earlier (in generateToken()/generateByobToken(),
     * before this function ever runs), because unlike these claims they already have an
     * unconditional default baked into the base payload array and this guard would never
     * fire for them.
     *
     * @param array<string,mixed> $payload
     * @param array<string,mixed> $roleDefaults
     */
    private static function applyRolePreset(array &$payload, array $roleDefaults): void
    {
        foreach ($roleDefaults as $k => $v) {
            if ($k !== 'perms' && $k !== 'owner_only' && !array_key_exists($k, $payload)) {
                $payload[$k] = $v;
            }
        }
    }

    private static function applyTenantOverrides(array &$payload, array $overrides, array $roleDefaults = []): void
    {
        // Edition preset (DX sugar): default a tier's claims before explicit overrides.
        self::applyEditionPreset($payload, isset($overrides['edition']) ? (string) $overrides['edition'] : null);
        // Role preset: the rest of the bundle (perms/owner_only already resolved by the
        // caller before this runs). Reaches BYOB tokens too, since this method is shared by
        // generateToken()/generateByobToken() and edition already reaches both.
        self::applyRolePreset($payload, $roleDefaults);
        // The option-to-claim forwarding is core's TokenBuilder (shared with Laravel); the
        // post-processors are what only WordPress knows. The raw `claims` map is merged last.
        \FluxFiles\TokenBuilder::applyOverrides($payload, $overrides, [
            static function (array &$p, array $o): void {
                // Settings › AI "Tag new images on upload"; an explicit override still wins.
                if (!array_key_exists('ai_auto_tag', $p) && get_option('fluxfiles_ai_auto_tag', '0') === '1') {
                    $p['ai_auto_tag'] = true;
                }
            },
            static function (array &$p, array $o): void {
                // The recipient link bases default to this site's own pages: empty makes the
                // module fall back to the request origin plus `/public/share.html`, a path a
                // WordPress site does not have.
                if (empty($p['share_base_url'])) {
                    $p['share_base_url'] = self::publicLinkUrl('share.html');
                }
                if (empty($p['intake_base_url'])) {
                    $p['intake_base_url'] = self::publicLinkUrl('intake.html');
                }
            },
            static function (array &$p, array $o): void {
                // UI upsell hints for paid modules. Core decodes an absent claim as TRUE, so the
                // free plugin always embeds it: false unless the caller (or an add-on that sells
                // modules) explicitly turns it on.
                if (!array_key_exists('pro_hints', $p)) {
                    $p['pro_hints'] = false;
                }
            },
        ]);
    }

    /**
     * Generate a BYOB (Bring Your Own Bucket) JWT token.
     *
     * @param int   $userId    WordPress user ID
     * @param array $byobDisks Map of disk name => S3 config array
     * @param array $overrides Optional overrides
     */
    public static function generateByobToken(
        int $userId,
        array $byobDisks,
        array $overrides = []
    ): string {
        $secret = get_option('fluxfiles_secret', '');

        if (empty($secret)) {
            throw new \RuntimeException('FluxFiles secret is not configured.');
        }

        $defaultPerms = get_option('fluxfiles_default_perms', ['read', 'write', 'delete']);
        $defaultDisks = self::withoutUnusableLocal((array) get_option('fluxfiles_disks', ['local']));
        $maxUpload    = (int) get_option('fluxfiles_max_upload', 10);
        $maxStorage   = (int) get_option('fluxfiles_max_storage', 0);
        $ttl          = (int) get_option('fluxfiles_ttl', 3600);

        $now = time();

        // Encrypt BYOB disk configs
        $encryptedDisks = [];
        foreach ($byobDisks as $name => $config) {
            \FluxFiles\CredentialEncryptor::validate($name, $config);
            $encryptedDisks[$name] = \FluxFiles\CredentialEncryptor::encrypt($config, $secret);
        }

        $serverDisks = self::withoutUnusableLocal((array) ($overrides['disks'] ?? $defaultDisks));
        $allDisks = array_merge($serverDisks, array_keys($byobDisks));

        // Role preset — see the identical early-resolution note in generateToken() above.
        $roleDefaults = self::rolePreset(isset($overrides['role']) ? (string) $overrides['role'] : null);

        $payload = [
            'sub'         => (string) $userId,
            'iat'         => $now,
            'exp'         => $now + min($overrides['ttl'] ?? $ttl, 1800), // cap at 1800s for BYOB
            'jti'         => bin2hex(random_bytes(12)),
            'perms'       => $overrides['perms'] ?? ($roleDefaults['perms'] ?? $defaultPerms),
            'disks'       => $allDisks,
            'prefix'      => $overrides['prefix'] ?? '',
            'max_upload'  => $overrides['max_upload'] ?? $maxUpload,
            'allowed_ext' => $overrides['allowed_ext'] ?? null,
            'max_storage' => $overrides['max_storage'] ?? $maxStorage,
            'byob_disks'  => $encryptedDisks,
        ];

        if (array_key_exists('owner_only', $overrides) ? (bool) $overrides['owner_only'] : ($roleDefaults['owner_only'] ?? false)) {
            $payload['owner_only'] = true;
        }
        self::applyTenantOverrides($payload, $overrides, $roleDefaults);
        // Last, so neither `allowed_ext` nor the raw `claims` escape hatch can undo it.
        self::restrictActiveContent($payload, $userId);
        self::disableFileEditing($payload);

        return \FluxFiles\JwtCompat::encode(self::sealWebhook($payload, (string) $secret), $secret);
    }

    /**
     * Generate a token for the current logged-in user.
     *
     * The built-in shortcode / media button / REST proxy mint tokens through
     * here, so the `fluxfiles_token_overrides` filter is the supported way to
     * set per-tenant claims (e.g. enable Import from URL) without a custom
     * token caller:
     *
     *   add_filter('fluxfiles_token_overrides', function ($overrides, $userId) {
     *       $overrides['allow_url_import'] = true;
     *       $overrides['max_import_mb']    = 20;
     *       return $overrides;
     *   }, 10, 2);
     */
    public static function tokenForCurrentUser(array $overrides = []): string
    {
        $userId = get_current_user_id();

        if ($userId === 0) {
            throw new \RuntimeException('No authenticated WordPress user.');
        }

        // Cap the minted token by what this WP user may actually do on this
        // site. Without this, every logged-in user — including a Subscriber on
        // an open-registration site — got the same read+write+delete token over
        // an empty prefix, because `fluxfiles_default_perms` is one site-wide
        // value applied to everybody.
        //
        // `role` (not `perms`) so it goes through the same claim bundle the
        // other three token builders use: viewer is read + owner_only, editor
        // adds write, admin adds delete. Then intersected with the site-wide
        // option, so this path can only ever NARROW what the operator
        // configured — a site set read-only stays read-only for an
        // administrator too.
        //
        // Only this implicit, capability-derived path is capped. An explicit
        // `role`/`perms` override is a deliberate operator decision and still
        // means exactly what it means in the other three builders; so does the
        // fluxfiles_token_overrides filter below, which runs after this.
        if (!isset($overrides['role']) && !isset($overrides['perms'])) {
            // Same capability bar as the REST routes (FluxFilesApi::checkAuth). The
            // shortcode, block editor, media button and media-library integration
            // all mint through here and embed the result as a Bearer token — which
            // checkAuth() then accepts WITHOUT re-checking the capability. So the
            // gate has to live at mint time too, or `[fluxfiles]` on any page hands
            // a Subscriber a read token over every user's files. Operators who want
            // that can lower the bar via the `fluxfiles_required_capability` filter.
            if (function_exists('current_user_can') && class_exists('FluxFilesApi')
                && !current_user_can(FluxFilesApi::requiredCapability())) {
                throw new \RuntimeException('The current WordPress user may not use FluxFiles.');
            }
            // Record the capability this token was issued under, so checkAuth() can
            // re-check it on every request (a deleted or demoted user loses access at
            // once). Only this implicit path carries it: a token minted with an explicit
            // role/perms, a BYOB token, or one minted outside WordPress was never tied
            // to the capability and is not re-checked.
            if (class_exists('FluxFilesApi')) {
                $overrides['claims'] = (array) ($overrides['claims'] ?? []) + ['wp_cap' => FluxFilesApi::requiredCapability()];
            }
            $role = self::roleForCapabilities();
            if ($role !== null) {
                $overrides['role']  = $role;
                $bundle             = self::rolePreset($role);
                $perms = array_intersect(
                    $bundle['perms'] ?? [],
                    (array) get_option('fluxfiles_default_perms', ['read', 'write', 'delete'])
                );
                // `audit` (activity log with IPs, legal holds, retention, audit purge) is
                // administrators only, as the settings page promises: an Editor maps to the
                // admin preset for cross-owner file work, never for the audit trail.
                if (!current_user_can('manage_options')) {
                    $perms = array_diff($perms, ['audit']);
                }
                $overrides['perms'] = array_values($perms);
            }
        }

        $wpCap = $overrides['claims']['wp_cap'] ?? null;
        if (function_exists('apply_filters')) {
            $filtered = apply_filters('fluxfiles_token_overrides', $overrides, $userId);
            if (is_array($filtered)) {
                $overrides = $filtered;
            }
        }
        // wp_cap is what lets checkAuth() revoke a deleted or demoted user's token at
        // once. A filter that assigns `claims` instead of merging must not drop or
        // change it, so it is put back after the filter.
        if (is_string($wpCap) && $wpCap !== '') {
            $overrides['claims'] = (array) ($overrides['claims'] ?? []);
            $overrides['claims']['wp_cap'] = $wpCap;
        }

        return self::generateToken($userId, $overrides);
    }

    /**
     * Get the FluxFiles REST API endpoint base URL.
     */
    /**
     * The disks enabled under Settings › Access, in order, for the picker's disk switcher.
     * The token carries the same list; without it the embedded UI only offers `local`.
     *
     * @return string[]
     */
    /**
     * Two-letter UI language for the file manager. determine_locale() is the user's profile
     * language in wp-admin (and the site language on the front end); get_locale() is always
     * the site language, so an admin who set English on a Vietnamese site got a Vietnamese UI.
     */
    public static function uiLocale(): string
    {
        $locale = function_exists('determine_locale') ? determine_locale() : get_locale();
        return substr((string) $locale, 0, 2);
    }

    public static function enabledDisks(): array
    {
        $disks = array_values(array_filter(
            array_map('strval', (array) get_option('fluxfiles_disks', ['local'])),
            static function ($d) { return in_array($d, self::DISKS, true); }
        ));
        $disks = self::withoutUnusableLocal($disks);
        return $disks ?: (FluxFilesStorage::onFallback() ? [] : ['local']);
    }

    /**
     * Drop `local` from a disk list while local storage is switched off (the uploads
     * location is a stream wrapper or unavailable, FluxFilesStorage::onFallback()).
     *
     * @param array<int|string, mixed> $disks
     * @return array<int, mixed>
     */
    public static function withoutUnusableLocal(array $disks): array
    {
        if (!FluxFilesStorage::onFallback()) {
            return array_values($disks);
        }
        return array_values(array_filter($disks, static function ($d) { return $d !== 'local'; }));
    }

    /**
     * Admin URL of the full-page file manager (Media > FluxFiles). The slug is stable and
     * is not the settings slug: two pages with the same `page` under different parents
     * confuse WordPress' parent lookup. Use it for links in e-mails and notices.
     */
    public static function managerUrl(): string
    {
        return admin_url('upload.php?page=fluxfiles-manager');
    }

    public static function apiEndpoint(): string
    {
        return rest_url('fluxfiles/v1');
    }
}
