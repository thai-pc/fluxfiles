<?php

declare(strict_types=1);

require __DIR__ . '/../autoload.php';
// Small shared helpers (ff_str_param, ff_public_meta_repo, ff_sso_rate_limit). Their own
// file so the WordPress plugin can reuse them without including this one — including this
// one would run auth and routing as a side effect.
require_once __DIR__ . '/helpers.php';

use FluxFiles\ApiException;
use FluxFiles\AuditLogStorage;
use FluxFiles\BucketDoctor;
use FluxFiles\Claims;
use FluxFiles\DiskManager;
use FluxFiles\FileManager;
use FluxFiles\JwtMiddleware;
use FluxFiles\MetadataRepositoryInterface;
use FluxFiles\QuotaManager;
use FluxFiles\StorageMetadataHandler;

// Load config: real env vars first, then .env for anything still unset (EnvBootstrap)
// (package root, then the monorepo / host project root: EnvBootstrap::serverDirs)
\FluxFiles\EnvBootstrap::load(\FluxFiles\EnvBootstrap::serverDirs(__DIR__ . '/..'));

// Trusted SFTP/import hosts allowed past the SSRF public-IP requirement. Legit
// use: an operator whose SFTP server lives on their own private/reserved network
// (a VPS behind a VPN). Comma-separated host[:port]; empty = full SSRF protection.
\FluxFiles\SsrfGuard::setAllowHosts((string) ($_ENV['FLUXFILES_SSRF_ALLOW_HOSTS'] ?? ''));

// Opt-in (FLUXFILES_LICENSE_AUTO_REFRESH=1): a monthly key near its expiry is refreshed AFTER this
// response is sent, at most once per 6 h. A no-op otherwise; never throws. See LicenseAutoRefresh.
\FluxFiles\LicenseAutoRefresh::schedule($_ENV);

// CORS
$allowedOrigins = array_filter(
    array_map('trim', explode(',', $_ENV['FLUXFILES_ALLOWED_ORIGINS'] ?? ''))
);
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';

if (in_array($origin, $allowedOrigins, true)) {
    header("Access-Control-Allow-Origin: {$origin}");
    // The value depends on the request Origin, so shared caches must key on it.
    header('Vary: Origin', false);
    header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, HEAD, DELETE, OPTIONS');
    header('Access-Control-Allow-Headers: Authorization, Content-Type, Tus-Resumable, Upload-Length, Upload-Metadata, Upload-Offset');
    // Resumable (tus) uploads read these from a cross-origin response.
    header('Access-Control-Expose-Headers: Location, Tus-Resumable, Tus-Version, Tus-Extension, Upload-Offset, Upload-Length, Upload-Expires, X-FluxFiles-Result, Retry-After');
    header('Access-Control-Max-Age: 86400');
}

// Preflight. A tus client's OPTIONS (server discovery) is answered here too —
// it carries no token, so it never reached TusServer anyway; the size cap is
// per-token and only enforced at creation.
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    $preflightPath = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
    if ($preflightPath === '/api/fm/tus' || str_starts_with($preflightPath, '/api/fm/tus/')) {
        header('Tus-Resumable: ' . \FluxFiles\TusServer::VERSION);
        header('Tus-Version: ' . \FluxFiles\TusServer::VERSION);
        header('Tus-Extension: creation,termination');
    }
    http_response_code(204);
    exit;
}

// CSRF protection: verify the Origin header on mutating requests. Browsers always
// send Origin on cross-site mutating requests, so a forged one can be rejected.
// When no allowlist is configured we fall back to same-origin only — never "allow
// all" (the previous behaviour silently skipped the check on an empty allowlist).
// Requests with no Origin (non-browser API clients) are unaffected: they carry the
// JWT bearer token and are not a CSRF vector.
if (in_array($_SERVER['REQUEST_METHOD'], ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
    $reqOrigin = $_SERVER['HTTP_ORIGIN'] ?? '';
    if ($reqOrigin !== '') {
        $isHttps = (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
        $selfOrigin = ($isHttps ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? '');
        $allowed = in_array($reqOrigin, $allowedOrigins, true) || $reqOrigin === $selfOrigin;
        if (!$allowed) {
            http_response_code(403);
            header('Content-Type: application/json; charset=utf-8');
            header('X-Content-Type-Options: nosniff');
            echo json_encode(['data' => null, 'error' => 'Origin not allowed', 'error_code' => 'origin_denied']);
            exit;
        }
    }
}

header('Content-Type: application/json; charset=utf-8');
// Every JSON answer: never let a browser re-interpret an API body as HTML/script.
header('X-Content-Type-Options: nosniff');

// I18n — initialize before routing
$envLocale = $_ENV['FLUXFILES_LOCALE'] ?? '';
$queryLang = isset($_GET['lang']) && is_string($_GET['lang']) ? $_GET['lang'] : null; // string-only: ?lang[]= is ignored
$i18n = new \FluxFiles\I18n(__DIR__ . '/../lang', $envLocale !== '' ? $envLocale : null, $queryLang);
header('Content-Language: ' . $i18n->locale());

// Parse URI early for lang routes (no auth required)
$uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$uri = rtrim($uri, '/');
$method = $_SERVER['REQUEST_METHOD'];

// Serve UI with pre-injected locale (no flash). HEAD too: uptime monitors and `curl -I`
// got 401 from the auth layer below. PHP sends the headers and drops the body itself.
if (($method === 'GET' || $method === 'HEAD') && ($uri === '/public/index.html' || $uri === '/public' || $uri === '/public/')) {
    header('Content-Type: text/html; charset=utf-8');
    // The HTML is dynamic (locale + asset hashes) and must always be revalidated,
    // otherwise a cached page would keep pointing at the old ?v= asset URLs.
    header('Cache-Control: no-cache, must-revalidate');
    // Security: this page may be opened with a `?token=<JWT>` (standalone mode), so
    // never leak the URL (token included) via the Referer header to any sub-resource
    // or outbound link. Does NOT affect the Origin header → CSRF same-origin still works.
    header('Referrer-Policy: no-referrer');
    // Clickjacking: constrain who may frame the UI. There is no safe universal
    // default — the whole product is an iframe embed, so `frame-ancestors 'self'`
    // would break every working install. Precedence:
    //   1. FLUXFILES_FRAME_ANCESTORS — explicit source list, verbatim.
    //   2. FLUXFILES_ALLOWED_ORIGINS — the hosts already trusted for CORS.
    //   3. neither set → no header (unchanged behaviour), which is the case an
    //      operator should fix; docs/reference/CONFIG.md says so.
    // X-Frame-Options is deliberately NOT sent alongside: it has no multi-origin
    // form, so it would contradict an allow-list that CSP is expressing correctly.
    //   4. exception: when this page carries a login (SSO) or an injected demo token
    //      (__FM_BOOT__) and nothing is configured, default to `frame-ancestors 'self'`
    //      rather than leaving it frameable by anyone. A plain postMessage embed
    //      (no SSO/demo) keeps the unconfigured behaviour above.
    $frameAncestors = \FluxFiles\FrameAncestors::policy(
        $allowedOrigins,
        \FluxFiles\DemoMode::enabled()
            || (($_ENV['FLUXFILES_SSO_ENABLED'] ?? '') === 'true' && \FluxFiles\ModuleRegistry::installed('sso'))
    );
    // Hardening that never breaks the UI: no <base> hijack, forms only to ourselves.
    // Sent as ONE header together with frame-ancestors. No script-src (the Alpine
    // build needs 'unsafe-eval' and the boot/locale scripts are inline) and no
    // object-src 'none' (the PDF preview is an <embed>, which object-src governs).
    header('Content-Security-Policy: ' . implode('; ', array_filter(["base-uri 'none'; form-action 'self'", (string) ($frameAncestors ?? '')])));
    $localeJson = $i18n->toBootJson();
    $locale = $i18n->locale();
    $dir = $i18n->direction();
    $html = file_get_contents(__DIR__ . '/../public/index.html');
    // Cache-bust the UI assets with a short content hash, so a core update is never
    // served from a stale browser/proxy cache (the static fm.js/fm.css URLs carry no
    // version of their own). Per-file hash → each invalidates only when it changes.
    // Prefer the pre-minified fm.min.js / fm.min.css (built by scripts/build-ui.sh and
    // committed) when present; FLUXFILES_DEBUG=1 serves the readable sources instead.
    $debugUi = in_array(strtolower((string) ($_ENV['FLUXFILES_DEBUG'] ?? '')), ['1', 'true', 'yes', 'on'], true);
    // Comments and indentation are for authors. Before the injections below, whose targets
    // it keeps.
    if (!$debugUi) {
        $html = \FluxFiles\UiHtml::compact($html);
    }
    $assetFile = static function (string $file) use ($debugUi): string {
        $min = preg_replace('/\.(js|css)$/', '.min.$1', $file);
        return (!$debugUi && is_file(__DIR__ . '/../assets/' . $min)) ? $min : $file;
    };
    $assetVer = static function (string $file): string {
        $p = __DIR__ . '/../assets/' . $file;
        return is_file($p) ? substr(md5_file($p), 0, 10) : (string) time();
    };
    $jsFile = $assetFile('fm.js');
    $cssFile = $assetFile('fm.css');
    $html = str_replace(
        ['../assets/fm.css"', '../assets/fm.js"', '../assets/vendor/alpine/alpine.min.js"'],
        [
            '../assets/' . $cssFile . '?v=' . $assetVer($cssFile) . '"',
            '../assets/' . $jsFile . '?v=' . $assetVer($jsFile) . '"',
            '../assets/vendor/alpine/alpine.min.js?v=' . $assetVer('vendor/alpine/alpine.min.js') . '"',
        ],
        $html
    );
    // HEX flags keep these safe to embed inside the inline <script> (no </script> breakout).
    $jsFlags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
    $injection = "window.__FM_LOCALE__ = { locale: " . json_encode($locale, $jsFlags) . ", dir: " . json_encode($dir, $jsFlags) . ", messages: {$localeJson} };";
    $html = str_replace(
        "window.__FM_LOCALE__ = window.__FM_LOCALE__ || { locale: 'en', dir: 'ltr', messages: {} };",
        $injection,
        $html
    );
    // The tag carries more attributes (translate="no"), so match the opening only.
    $html = preg_replace('/<html lang="en"/', '<html lang="' . htmlspecialchars($locale) . '" dir="' . htmlspecialchars($dir) . '"', $html, 1) ?? $html;

    // Public demo mode (FLUXFILES_DEMO=1): inject a hardened, per-visitor demo token as
    // window.__FM_BOOT__ so an embedded iframe lets anonymous visitors upload for real
    // inside their own `demo/<id>/` sandbox — the token never reaches the marketing site.
    // Not for HEAD: nobody reads that body, and each token costs a sandbox and throttle budget.
    if ($method === 'GET' && \FluxFiles\DemoMode::enabled()) {
        require_once __DIR__ . '/../embed.php';
        $stateDir = rtrim($_ENV['FLUXFILES_STORAGE_PATH'] ?? (__DIR__ . '/../storage'), '/');
        $boot = \FluxFiles\DemoMode::bootConfig($stateDir);
        // Only inject when a token was issued. A throttled IP (too many fresh sandboxes
        // this hour) gets none → the UI shows the auth-required state, which for the demo
        // reads as "try again later" and stops one abuser spinning up unlimited sandboxes.
        if (!empty($boot['token'])) {
            $bootJson = json_encode($boot, $jsFlags);
            $html = str_replace('</head>', "<script>window.__FM_BOOT__ = {$bootJson};</script>\n</head>", $html);
        }
        // Opportunistic purge (~5% of loads): TTL sweep + global size-budget enforcement.
        // Deferred until the response is flushed (below), throttled + locked by purgeIfDue().
        if (random_int(1, 20) === 1) {
            $demoPurge = [$_ENV['FLUXFILES_LOCAL_ROOT'] ?? ($stateDir . '/uploads'), $stateDir];
        }
    }

    // Dev only (FLUXFILES_DEV_TOKEN_URL, or FLUXFILES_DEBUG): only then may the
    // standalone UI boot from a `?token=<JWT>` query string, which lands in
    // access/proxy logs and browser history. Otherwise the UI ignores (and strips)
    // it and shows the normal auth screen.
    $devTokenUrl = in_array(strtolower((string) ($_ENV['FLUXFILES_DEV_TOKEN_URL'] ?? '')), ['1', 'true', 'yes', 'on'], true);
    if ($debugUi || $devTokenUrl) {
        $html = str_replace('</head>', "<script>window.__FM_DEV__ = true;</script>\n</head>", $html);
    }

    // SSO bridge (paid module): tell the standalone UI whether to show the
    // "Sign in with SSO" button. Non-sensitive — a bool + the fixed, public login
    // path; the real IdP/client config never leaves the server.
    if (($_ENV['FLUXFILES_SSO_ENABLED'] ?? '') === 'true' && \FluxFiles\ModuleRegistry::installed('sso')) {
        $ssoJson = json_encode(['enabled' => true, 'loginUrl' => '/api/fm/sso/login'], $jsFlags);
        $html = str_replace('</head>', "<script>window.__FM_SSO__ = {$ssoJson};</script>\n</head>", $html);
    }

    // Conditional GET: the page is dynamic (locale + asset hashes) but identical
    // between visits, so let the browser revalidate for a 304 instead of
    // re-downloading ~250 KB. `no-cache` stays — it means "revalidate", not "don't
    // store". Per-request injections that make the body unique to this response:
    //   - DemoMode __FM_BOOT__ (a fresh per-visitor token) -> never ETag
    //   - the time() fallback of $assetVer when an asset file is missing (fm.js,
    //     fm.css and Alpine are all checked below)
    // Everything else (locale, asset hashes, SSO flag, frame-ancestors) is a pure
    // function of env + files, so it is covered by hashing the final HTML.
    if (!\FluxFiles\DemoMode::enabled() && is_file(__DIR__ . '/../assets/fm.js') && is_file(__DIR__ . '/../assets/fm.css')
        && is_file(__DIR__ . '/../assets/vendor/alpine/alpine.min.js')) {
        $etag = '"' . md5($html) . '"';
        header('ETag: ' . $etag);
        $inm = $_SERVER['HTTP_IF_NONE_MATCH'] ?? '';
        if ($inm !== '' && (trim($inm) === '*' || (preg_match_all('#(?:W/)?("[^"]*")#', $inm, $em) && in_array($etag, $em[1], true)))) {
            http_response_code(304);
            exit;
        }
    }

    echo $html;
    if (isset($demoPurge)) {
        // Never make a visitor wait for the sweep: flush first when FPM lets us.
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }
        ignore_user_abort(true);
        \FluxFiles\DemoMode::purgeIfDue($demoPurge[0], $demoPurge[1]);
    }
    exit;
}

// Language routes — public, no auth needed
if ($method === 'GET' && $uri === '/api/fm/lang') {
    $files = glob(__DIR__ . '/../lang/*.json');
    $result = [];
    foreach ($files as $f) {
        // Only `_meta` is needed, and it leads every locale file — decode just that
        // object from the first KB instead of parsing all ~30 KB x 16 files.
        $head = (string) file_get_contents($f, false, null, 0, 2048);
        $meta = null;
        if (preg_match('/"_meta"\s*:\s*(\{[^{}]*\})/', $head, $mm)) {
            $meta = json_decode($mm[1], true);
        }
        if (!is_array($meta)) { // unexpected layout → full parse, as before
            $data = json_decode(file_get_contents($f), true);
            if (!is_array($data)) continue;
            $meta = $data['_meta'] ?? [];
        }
        $code = $meta['locale'] ?? basename($f, '.json');
        $result[] = [
            'code' => $code,
            'name' => $meta['name'] ?? $code,
            'dir'  => $meta['direction'] ?? 'ltr',
        ];
    }
    echo json_encode(['data' => $result, 'error' => null]);
    exit;
}

if ($method === 'GET' && preg_match('#^/api/fm/lang/([a-z]{2,5})$#', $uri, $m)) {
    $locale = $m[1];
    $path = __DIR__ . "/../lang/{$locale}.json";
    if (!file_exists($path)) {
        http_response_code(404);
        echo json_encode(['data' => null, 'error' => 'Locale not found']);
        exit;
    }
    // Revalidate every time: these strings change with a core update and have no ?v=.
    header('Cache-Control: no-cache, must-revalidate');
    // `?ns=a,b` answers only those namespaces (I18n::subset); without it, the whole file.
    $ns = null;
    if (isset($_GET['ns'])) {
        $ns = \FluxFiles\I18n::parseNs($_GET['ns']);
        if ($ns === null) {
            http_response_code(400);
            echo json_encode(['data' => null, 'error' => 'Invalid ns parameter']);
            exit;
        }
    }
    $data = $ns === null
        ? json_decode(file_get_contents($path), true)
        : (new \FluxFiles\I18n(__DIR__ . '/../lang', $locale))->subset($ns);
    echo json_encode(['data' => [
        'locale'   => $data['_meta']['locale'] ?? $locale,
        'dir'      => $data['_meta']['direction'] ?? 'ltr',
        'messages' => $data,
    ], 'error' => null]);
    exit;
}

// A Composer install whose data would live inside vendor/ (deleted by the next
// `composer update`) serves no data route at all; the UI page and the language files
// above still load, so the UI can show the translated error. See VendorStorageGuard.
try {
    \FluxFiles\VendorStorageGuard::assertSafe(\FluxFiles\DiskConfig::load());
} catch (ApiException $e) {
    http_response_code($e->getHttpCode());
    echo json_encode(['data' => null, 'error' => $e->getMessage(), 'error_code' => $e->getErrorCode()]);
    exit;
}

// Gated local media stream — authenticated by a per-file stream token in the query
// string (a <video>/<audio> element can't send an Authorization header), NOT by the
// main access JWT. Only ever serves files on a local disk marked `private => true`.
if ($method === 'GET' && $uri === '/api/fm/stream') {
    ff_media_endpoint()->stream($_GET, \FluxFiles\MediaEndpoint::headersFromServer($_SERVER));
    exit;
}

// On-demand WebP transform — authenticated by a per-file image token in the query
// string (an <img> can't send an Authorization header). Serves a resized WebP from
// (or into) the file's _variants/ cache. Never raw bytes of an arbitrary file.
if ($method === 'GET' && $uri === '/api/fm/img') {
    ff_media_endpoint()->image($_GET, \FluxFiles\MediaEndpoint::headersFromServer($_SERVER));
    exit;
}

// Share landing + Intake / Upload Portals — PUBLIC endpoints (no main JWT; authenticated
// by the share/portal token itself, like /img and /stream). Share: `info` = the landing
// card, `unlock` = exchange a password for a short-lived grant, `file` = the bytes (or a
// presigned redirect). Intake: `info` = the landing page's data, `upload` = an anonymous
// visitor dropping a file into the operator's storage. `page` (both) = the recipient HTML.
// PublicRoutes is the gate (secret → 501 not installed → 402 not licensed) and serves the
// route from the module, or from the in-core handlers for a module that predates the
// PublicModuleInterface. The create/manage side is authed + gated under the main routes below.
$publicModule = \FluxFiles\PublicRoutes::moduleFor($uri);
if ($publicModule !== null) {
    \FluxFiles\PublicRoutes::dispatch($publicModule, $method, $uri, \FluxFiles\PublicContext::standalone());
    exit;
}

// SSO bridge (paid module) — PUBLIC endpoints, no main JWT (there isn't one yet).
// `login` 302s to the IdP, `callback` completes the OIDC exchange and 302s back to
// the UI with a one-time bootstrap token in the URL *fragment*, `exchange` trades
// that fragment token for the real access JWT via a POST body. Gated by the
// FLUXFILES_SSO_ENABLED server flag + the module's own install/license layers,
// checked inside each handler — never by a JWT claim (there's no token yet).
if ($method === 'GET' && $uri === '/api/fm/sso/login') {
    handleSsoLogin();
    exit;
}
if ($method === 'GET' && $uri === '/api/fm/sso/callback') {
    handleSsoCallback();
    exit;
}
if ($method === 'POST' && $uri === '/api/fm/sso/exchange') {
    handleSsoExchange();
    exit;
}

try {
    // Auth
    $secret = $_ENV['FLUXFILES_SECRET'] ?? '';
    if ($secret === '' || $secret === 'change-me-to-random-32-char-string') {
        throw new ApiException('FLUXFILES_SECRET is not configured', 500);
    }

    $token = JwtMiddleware::tokenFromHeader(JwtMiddleware::serverAuthorization($_SERVER));
    $claims = JwtMiddleware::handle($token, $secret);

    // Dependencies
    $diskConfigs = \FluxFiles\DiskConfig::load();
    // Public demo mode: hard-strip every non-local disk so the demo can never touch
    // S3/R2/SFTP (no egress cost, no BYOB) — defense-in-depth over the local-only token.
    if (\FluxFiles\DemoMode::enabled()) {
        $diskConfigs = \FluxFiles\DemoMode::forceLocalDisks($diskConfigs);
    }
    $diskManager = new DiskManager($diskConfigs);

    // Register BYOB (Bring Your Own Bucket) disks from JWT
    foreach ($claims->byobDisks as $byobName => $byobConfig) {
        $diskManager->registerByobDisk($byobName, $byobConfig);
    }
    // Runtime-state dir (rate-limit counter). Overridable so read-only/immutable
    // deployments can point it at a writable volume; defaults to packages/core/storage.
    $storagePath = rtrim($_ENV['FLUXFILES_STORAGE_PATH'] ?? (__DIR__ . '/../storage'), '/');
    $storageBackend = $_ENV['FLUXFILES_STORAGE_BACKEND'] ?? 'json';
    $dbConn = null;
    if ($storageBackend === 'db') {
        $dbConn = \FluxFiles\Db\Connection::fromEnv();
        if (($_ENV['FLUXFILES_DB_AUTO_MIGRATE'] ?? 'false') === 'true') {
            (new \FluxFiles\Db\MigrationRunner($dbConn))->migrate(__DIR__ . '/../db/migrations');
        }
        $metaRepo = new \FluxFiles\Db\DbMetadataHandler($dbConn, $diskManager);
    } else {
        $metaRepo = new StorageMetadataHandler($diskManager);
    }
    $fm = new FileManager($diskManager, $claims, $metaRepo);

    // AI Tagger (optional) — built when the operator configured a provider.
    $aiTagger = \FluxFiles\AiTagger::fromEnv($_ENV);

    // Quota, stream secret, optimizer, AI, versioning, virus/DLP (fail-closed — the
    // module gate lives inside the callbacks), all in one place.
    // One RequestLicense per request: every gate below shares a single licence resolution.
    $requestLicense = new \FluxFiles\RequestLicense();
    \FluxFiles\FileManagerFactory::wire($fm, $claims, $diskManager, $metaRepo, $secret, $aiTagger, $requestLicense);

    // Webhooks (paid module): fires after the response; see FileManagerFactory.
    $webhookDispatcher = \FluxFiles\FileManagerFactory::webhookDispatcher($claims, $secret, $requestLicense, $fm, $diskManager, $metaRepo);
    $webhookEvent = null;

    // Rate limiting (JSON file). Per-tenant `rate_read`/`rate_write` claims override
    // the server defaults when set (> 0); otherwise inherit the env limits.
    $rateLimiter = \FluxFiles\RateLimiterFactory::make(
        $claims->rateRead > 0 ? $claims->rateRead : (int) ($_ENV['FLUXFILES_RATE_LIMIT_READ'] ?? 60),
        $claims->rateWrite > 0 ? $claims->rateWrite : (int) ($_ENV['FLUXFILES_RATE_LIMIT_WRITE'] ?? 10),
        60,
        $dbConn
    );
    $isWriteAction = in_array($method, ['POST', 'PUT', 'DELETE'], true);
    // Per-tenant bucket key (sub + prefix hash), shared with the Laravel and WordPress proxies.
    $rlKey = \FluxFiles\RateLimiterFactory::keyFor($claims);
    $isTus = $uri === '/api/fm/tus' || str_starts_with($uri, '/api/fm/tus/');
    // The dedicated bucket of this route comes from the route manifest (Http\RouteManifest);
    // its limit stays here. tus PATCH/HEAD use theirs INSTEAD of the general write bucket (one
    // large file is hundreds of PATCH chunks); every other dedicated bucket comes on top of it.
    $bucket = \FluxFiles\Http\RouteManifest::bucket($method, $uri, $_GET);
    if ($bucket !== 'tus') {
        $rateLimiter->check($rlKey, $isWriteAction ? 'write' : 'read');
    }
    if ($bucket !== null) {
        $bucketLimit = match ($bucket) {
            // Roomy: one large upload is hundreds of PATCH chunks.
            'tus' => (int) ($_ENV['FLUXFILES_TUS_RATE_LIMIT'] ?? 600),
            // URL import is an outbound HTTP request from the server: tighter than uploads.
            'import' => $claims->importRateLimit > 0 ? $claims->importRateLimit : (int) ($_ENV['FLUXFILES_IMPORT_RATE_LIMIT'] ?? 10),
            // A forced usage recompute or a duplicate scan lists the whole prefix (ListObjects).
            'usage_refresh' => 2,
            // A notice test is an outbound e-mail per call.
            'notify_test' => 5,
            // The AI connection test is a paid provider call per hit.
            'ai_test' => 2,
            // Pasting a licence key: an operator does it once, so a guesser gets almost nothing.
            'license_activate' => 5,
        };
        \FluxFiles\RateLimiterFactory::make($bucketLimit, $bucketLimit, 60, $dbConn)->check($rlKey, $bucket);
    }

    // Audit log (lưu trong user storage)
    $auditLog = new AuditLogStorage($metaRepo, $claims->allowedDisks);
    $chunker = new \FluxFiles\ChunkUploader($diskManager);
    $quotaManager = (new QuotaManager($diskManager))->setMetadata($metaRepo);

    // Resumable uploads (tus 1.0) — not a JSON-envelope API: status + headers only.
    if ($isTus) {
        $tusHeaders = [];
        foreach ($_SERVER as $k => $v) {
            if (str_starts_with($k, 'HTTP_')) {
                $tusHeaders[strtolower(str_replace('_', '-', substr($k, 5)))] = (string) $v;
            }
        }
        if (isset($_SERVER['CONTENT_TYPE'])) {
            $tusHeaders['content-type'] = (string) $_SERVER['CONTENT_TYPE'];
        }
        $tusBody = fopen('php://input', 'rb');
        [$tusStatus, $tusOut, $tusDone] = (new \FluxFiles\TusServer($storagePath))->handle(
            $method,
            $uri === '/api/fm/tus' ? '' : substr($uri, strlen('/api/fm/tus/')),
            $tusHeaders,
            $tusBody,
            $fm,
            $claims
        );
        header_remove('Content-Type');
        http_response_code($tusStatus);
        foreach ($tusOut as $hk => $hv) {
            header($hk . ': ' . $hv);
        }
        if ($tusDone !== null) {
            // The finished file, for the client (the PATCH itself has no body).
            header('X-FluxFiles-Result: ' . base64_encode((string) json_encode($tusDone)));
            $auditLog->log($claims->userId, 'upload', (string) ($tusDone['disk'] ?? 'local'), $claims->scopePath((string) ($tusDone['key'] ?? '')));
            if ($webhookDispatcher !== null) {
                if (function_exists('fastcgi_finish_request')) {
                    fastcgi_finish_request();
                }
                $webhookDispatcher('upload', ['disk' => (string) ($tusDone['disk'] ?? 'local'), 'path' => $claims->scopePath((string) ($tusDone['key'] ?? '')), 'name' => (string) ($tusDone['name'] ?? '')]);
            }
        }
        exit;
    }

    // Routing
    $data = routeRequest($method, $uri, $fm, $metaRepo, $diskManager, $claims, $auditLog, $chunker, $quotaManager, $dbConn, $aiTagger, $requestLicense);

    // Log write actions
    if ($isWriteAction && $data !== null) {
        $raw = file_get_contents('php://input');
        $body = \FluxFiles\AuditPolicy::decodeBody((string) $raw);
        $audit = \FluxFiles\AuditPolicy::successEntry($uri, $body, $_POST, $claims, $data);
        $auditAction = $audit['action'];
        $auditDisk = $audit['disk'];
        $auditKey = $audit['key'];
        $auditLog->log($claims->userId, $auditAction, $auditDisk, $auditKey, null, null, $audit['detail']);

        // Capture the webhook event; it's DISPATCHED AFTER the response is flushed
        // (below) so a slow/unreachable endpoint never adds to the client's latency.
        if ($webhookDispatcher !== null) {
            $webhookEvent = [$auditAction, [
                'disk' => (string) $auditDisk,
                'path' => (string) $auditKey,
                'name' => is_array($data) ? (string) ($data['name'] ?? basename((string) $auditKey)) : '',
            ]];
        }
    }

    // Opt-in read auditing (`audit_reads`): who opened which file's bytes. Only
    // the routes that return a file's CONTENT — a listing or a metadata lookup is
    // not a read of the file. Best-effort: a log failure never fails the read.
    if (!$isWriteAction && $data !== null && $claims->auditReads) {
        $readAction = ['/api/fm/content' => 'content_read'][$uri] ?? null;
        if ($readAction !== null) {
            try {
                $auditLog->log(
                    $claims->userId,
                    $readAction,
                    (string) ($_GET['disk'] ?? 'local'),
                    $claims->scopePath(ff_str_param($_GET, 'path'))
                );
            } catch (\Throwable $ignored) {
            }
        }
    }

    echo json_encode(['data' => $data, 'error' => null]);

    // Fire the webhook (paid module; best-effort) AFTER the response. Under php-fpm
    // fastcgi_finish_request() flushes the response to the client first, so the sync
    // HTTP POST is off the request's critical path; elsewhere it runs sync (bounded
    // by a short timeout in the module).
    if (!empty($webhookEvent) && $webhookDispatcher !== null) {
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }
        $webhookDispatcher($webhookEvent[0], $webhookEvent[1]);
    }
} catch (ApiException $e) {
    // Refused writes that must leave a trace even though the write failed: an
    // infected file (virus_blocked), PII (dlp_blocked), and a destructive op on a
    // held path (legal_hold_blocked) — the audit log only records SUCCESSFUL writes.
    // Then any other authenticated 403 as access_denied (the signal an access review
    // looks for first). See AuditPolicy.
    if (isset($auditLog, $claims)) {
        $errBody = in_array($e->getErrorCode(), ['virus_detected', 'pii_detected', 'legal_hold_active'], true)
            || $e->getHttpCode() === 403
            ? \FluxFiles\AuditPolicy::decodeBody((string) file_get_contents('php://input'))
            : [];
        \FluxFiles\AuditPolicy::recordRefusedWrite($auditLog, $claims, $e, $errBody, $_POST);
        \FluxFiles\AuditPolicy::recordDenied($auditLog, $claims, $e, $method, $uri, $errBody, $_POST, $_GET);
    }
    [$errStatus, $errResp] = \FluxFiles\ApiErrorMapper::fromThrowable($e);
    http_response_code($errStatus);
    echo json_encode($errResp);
} catch (\Throwable $e) {
    // Bad paths / parameter types → 400, anything else → 500 (logged): one mapping,
    // shared with the Laravel and WordPress proxies (ApiErrorMapper).
    [$errStatus, $errResp] = \FluxFiles\ApiErrorMapper::fromThrowable($e);
    http_response_code($errStatus);
    echo json_encode($errResp);
}

// --- Helper functions ---

/**
 * Route the request to the appropriate handler.
 *
 * @return mixed
 */
function routeRequest(
    string $method,
    string $uri,
    FileManager $fm,
    MetadataRepositoryInterface $metaRepo,
    DiskManager $diskManager,
    \FluxFiles\Claims $claims,
    AuditLogStorage $auditLog,
    \FluxFiles\ChunkUploader $chunker,
    \FluxFiles\QuotaManager $quotaManager,
    ?\FluxFiles\Db\Connection $dbConn = null,
    ?\FluxFiles\AiTagger $aiTagger = null,
    ?\FluxFiles\RequestLicense $requestLicense = null
) {
    // Fail closed BEFORE any chunk route (or an unknown /chunk/ path) is looked up: S3
    // multipart bytes never reach this server, so they cannot be virus- or DLP-scanned.
    // The chunk handlers call the same check again.
    if (str_starts_with($uri, '/api/fm/chunk/')) {
        \FluxFiles\Http\Handlers\ChunkHandlers::refuseUnscannable($claims);
    }

    // Every route is served by its handler in Http\Handlers (route manifest stage 3).
    $handler = \FluxFiles\Http\Handlers\Registry::for($method, $uri);
    if ($handler !== null) {
        return $handler(new \FluxFiles\Http\Handlers\RouteContext(
            $method, $uri, $fm, $metaRepo, $diskManager, $claims, $auditLog, $chunker, $quotaManager, $dbConn, $aiTagger, $requestLicense
        ));
    }

    throw new ApiException('Not found', 404, 'not_found');
}

/** The full decoded JSON body (for routes with optional fields). */
/**
 * The size bound for /chunk/presign: the declared `size`, capped by max_upload, or
 * max_upload itself when the client sent none (null = no bound at all).
 */
function ff_chunk_declared_size($raw, int $maxUploadMb): ?int
{
    $cap = $maxUploadMb > 0 ? $maxUploadMb * 1024 * 1024 : null;
    if ($raw === null || $raw === '') {
        return $cap;
    }
    $size = (int) $raw;
    if ($size <= 0 || ($cap !== null && $size > $cap)) {
        throw new ApiException('Invalid size', 413, 'upload_too_large', ['max' => $maxUploadMb . 'MB']);
    }
    return $size;
}

function jsonBodyAll(): array
{
    return \FluxFiles\Http\Handlers\Input::json();
}

function jsonBody(string ...$keys): array
{
    return \FluxFiles\Http\Handlers\Input::fields(...$keys);
}

/**
 * SSO bridge, step 1: start a login round-trip. Validates the return path,
 * signs an SsoStateToken, and delegates to the paid module to build the IdP's
 * authorization URL (from OidcDiscovery) and 302 there. Emits plain text on
 * failure — this is a browser navigation, not a fetch(), so there's no JSON
 * envelope to return errors in (same posture as MediaEndpoint).
 */
function handleSsoLogin(): void
{
    try {
        if (($_ENV['FLUXFILES_SSO_ENABLED'] ?? '') !== 'true') {
            throw new ApiException('SSO is not enabled on this server', 403, 'sso_disabled');
        }
        ff_sso_rate_limit('login');
        $module = \FluxFiles\Http\Handlers\ModuleDispatch::server('sso', \FluxFiles\Module\SsoProvider::class, (new \FluxFiles\RequestLicense())->get());

        // Open-redirect guard lives entirely in SsoModule::login() (via its
        // private sanitizeRedirect()) — passing the raw value through here
        // rather than re-validating keeps the check in exactly one place, so
        // a future refinement can't fix one copy and miss the other.
        $redirect = ff_str_param($_GET, 'redirect', '/public/index.html');
        $module->login($redirect);
    } catch (ApiException $e) {
        http_response_code($e->getHttpCode());
        header('Content-Type: text/plain; charset=utf-8');
        echo $e->getMessage();
    } catch (\Throwable $e) {
        http_response_code(500);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Internal server error';
    }
}

/**
 * SSO bridge, step 2: the IdP redirects back here with `code`/`state`. Delegates
 * to the paid module, which verifies `state`, exchanges `code` at the token
 * endpoint, verifies the `id_token` via JWKS, resolves claims, mints the real
 * access JWT, wraps it in a 60s SsoBootToken, and 302s back to
 * `/public/index.html#boot=<token>` — a URL *fragment*, never a query string, so
 * the real JWT's carrier never reaches server access logs.
 */
function handleSsoCallback(): void
{
    try {
        if (($_ENV['FLUXFILES_SSO_ENABLED'] ?? '') !== 'true') {
            throw new ApiException('SSO is not enabled on this server', 403, 'sso_disabled');
        }
        ff_sso_rate_limit('callback');
        $module = \FluxFiles\Http\Handlers\ModuleDispatch::server('sso', \FluxFiles\Module\SsoProvider::class, (new \FluxFiles\RequestLicense())->get());

        $module->callback(ff_str_param($_GET, 'code'), ff_str_param($_GET, 'state'));
    } catch (ApiException $e) {
        http_response_code($e->getHttpCode());
        header('Content-Type: text/plain; charset=utf-8');
        echo $e->getMessage();
    } catch (\Throwable $e) {
        http_response_code(500);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Internal server error';
    }
}

/**
 * SSO bridge, step 3: the browser's boot script trades the fragment's one-time
 * SsoBootToken for the real access JWT, via a POST body — the only way the real
 * JWT is ever transmitted. Standard JSON envelope (this IS a fetch(), unlike
 * login/callback above), same try/catch shape as the Share/Intake module handlers.
 */
function handleSsoExchange(): void
{
    try {
        if (($_ENV['FLUXFILES_SSO_ENABLED'] ?? '') !== 'true') {
            throw new ApiException('SSO is not enabled on this server', 403, 'sso_disabled');
        }
        ff_sso_rate_limit('exchange');
        $module = \FluxFiles\Http\Handlers\ModuleDispatch::server('sso', \FluxFiles\Module\SsoProvider::class, (new \FluxFiles\RequestLicense())->get());

        $body = json_decode(file_get_contents('php://input') ?: '{}', true) ?: [];
        $result = $module->exchange(ff_str_param($body, 'token'));
        echo json_encode(['data' => $result, 'error' => null]);
    } catch (ApiException $e) {
        http_response_code($e->getHttpCode());
        $r = ['data' => null, 'error' => $e->getMessage()];
        if ($e->getErrorCode() !== null) { $r['error_code'] = $e->getErrorCode(); }
        if ($e->getErrorParams()) { $r['error_params'] = $e->getErrorParams(); }
        echo json_encode($r);
    } catch (\Throwable $e) {
        http_response_code(500);
        echo json_encode(['data' => null, 'error' => 'Internal server error', 'error_code' => 'server_error']);
    }
}

/**
 * The /stream + /img endpoint (see MediaEndpoint) wired for the standalone app:
 * the configured disks, FLUXFILES_SECRET, the env-driven per-sub rate limit, the
 * optional nginx X-Accel location, and the operator's metadata backend for
 * `audit_reads`. These routes run before auth, so there is no Claims here — the
 * disk list is the unfiltered config, exactly as before.
 */
function ff_media_endpoint(): \FluxFiles\MediaEndpoint
{
    try {
        $dm = new DiskManager(\FluxFiles\DiskConfig::load());
    } catch (ApiException $e) {
        // Pre-auth route outside the main try/catch: a broken FLUXFILES_DISKS_CONFIG
        // must still surface as the JSON envelope, not a fatal.
        http_response_code($e->getHttpCode());
        header('Content-Type: application/json');
        echo json_encode(['data' => null, 'error' => $e->getMessage(), 'error_code' => $e->getErrorCode()]);
        exit;
    }
    return new \FluxFiles\MediaEndpoint(
        $dm,
        (string) ($_ENV['FLUXFILES_SECRET'] ?? ''),
        \FluxFiles\MediaEndpoint::defaultRateLimit(),
        (string) ($_ENV['FLUXFILES_XACCEL'] ?? ''),
        static fn () => ff_public_meta_repo($dm)
    );
}

/**
 * This request's own origin (scheme + host), honouring a TLS-terminating proxy.
 *
 * `Host` (and `X-Forwarded-Proto`) are client-influenced — behind a misconfigured
 * or cache-poisoning-prone proxy a forged `Host` would otherwise make
 * ff_public_link_url() hand an operator back a recipient link on an attacker's
 * domain. When the operator has declared trusted origins via
 * `FLUXFILES_ALLOWED_ORIGINS` (the same allowlist the CORS/CSRF check above
 * reuses for "origins this deployment trusts"), an origin outside that list is
 * refused in favour of the first declared one instead of trusted blindly. An
 * empty allowlist (the default) keeps prior behaviour unchanged — operators who
 * haven't set it get no new restriction, only those who opt in via CORS config.
 */
function ff_request_origin(): string
{
    $isHttps = (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $origin = ($isHttps ? 'https' : 'http') . '://' . (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');

    $allowedOrigins = array_values(array_filter(
        array_map('trim', explode(',', $_ENV['FLUXFILES_ALLOWED_ORIGINS'] ?? ''))
    ));
    if ($allowedOrigins !== [] && !in_array($origin, $allowedOrigins, true)) {
        return $allowedOrigins[0];
    }

    return $origin;
}

/**
 * Public recipient link for a one-shot module token, when the module built none
 * (the tenant set no `share_base_url` / `intake_base_url`). Derived from the
 * request's own origin, i.e. from the `Host` header — behind a proxy/CDN the
 * operator should set the base-URL claim explicitly instead.
 */
function ff_public_link_url(string $page, string $token): string
{
    return ff_request_origin() . '/public/' . $page . '?token=' . rawurlencode($token);
}

/**
 * Storage usage dashboard. One recursive pass over the prefix (via
 * getUsageBreakdown) → quota + by-type + top-folders, cached in
 * `_fluxfiles/usage-v2.json` (`usage-hidden.json` for show_hidden tokens; per prefix, TTL = usage_cache_ttl). `?refresh=true`
 * bypasses the cache (rate-limited upstream).
 */
function handleUsage(QuotaManager $quotaManager, DiskManager $diskManager, \FluxFiles\Claims $claims, $metaRepo = null): array
{
    $disk = $_GET['disk'] ?? 'local';
    $prefix = $claims->pathPrefix;
    $refresh = ($_GET['refresh'] ?? '') === 'true';
    $ttl = $claims->usageCacheTtl > 0 ? $claims->usageCacheTtl : 900;

    $fs = $diskManager->disk($disk);
    // Cache lives in the tenant's own prefix tree (so each prefix has its own
    // file — no cross-tenant contention) and is excluded from the breakdown.
    $pt = trim($prefix, '/');
    // A show_hidden token gets its own file: only its breakdown names dot-folders. The
    // plain one is renamed (core 1.8.5) so a pre-1.8.5 usage.json, written by any token,
    // is never served again.
    $cachePath = ($pt !== '' ? $pt . '/' : '') . '_fluxfiles/' . ($claims->showHidden ? 'usage-hidden.json' : 'usage-v2.json');

    // Cumulative "bytes saved" by the Optimization module — read fresh (cheap, and
    // it changes on every optimize, so it's never cached with the breakdown).
    $optimizeStats = \FluxFiles\OptimizeStats::read($fs, $prefix);

    if (!$refresh && $ttl > 0) {
        $cached = ff_usage_cache_read($fs, $cachePath, $ttl);
        if ($cached !== null) {
            $cached['cache_age_seconds'] = max(0, time() - (int) strtotime($cached['computed_at'] ?? 'now'));
            $cached['optimize'] = $optimizeStats;
            return $cached + ff_usage_index_info($metaRepo, $disk, $claims);
        }
    }

    $top = $claims->usageTopFoldersCount > 0 ? $claims->usageTopFoldersCount : 10;
    $depth = $claims->usageFolderDepth > 0 ? $claims->usageFolderDepth : 1;
    $breakdown = $quotaManager->getUsageBreakdown($disk, $prefix, $top, $depth, $claims->showHidden);
    $resp = $quotaManager->usageResponse(
        $breakdown,
        $claims->maxStorageMb,
        $claims->usageWarningThreshold,
        $claims->usageCriticalThreshold
    );

    if ($ttl > 0) {
        ff_usage_cache_write($fs, $cachePath, $resp);
    }
    $resp['cache_age_seconds'] = 0;
    $resp['optimize'] = $optimizeStats;
    return $resp + ff_usage_index_info($metaRepo, $disk, $claims);
}

/**
 * Size of the JSON backend's disk-wide metadata index, for operators only (an
 * unscoped token — the index spans every tenant on the disk). `warn` asks the
 * UI to suggest the database backend. Empty on the DB backend (no such file).
 *
 * @return array{metadata_index?: array{bytes:int,warn_bytes:int,warn:bool}}
 */
function ff_usage_index_info($metaRepo, string $disk, \FluxFiles\Claims $claims): array
{
    if (trim($claims->pathPrefix, '/') !== '' || !($metaRepo instanceof \FluxFiles\Metadata\IndexSizeReport)) {
        return [];
    }
    $bytes = $metaRepo->indexBytes($disk);
    if ($bytes === null) {
        return [];
    }
    $warnAt = \FluxFiles\StorageMetadataHandler::indexWarnBytes();
    return ['metadata_index' => ['bytes' => $bytes, 'warn_bytes' => $warnAt, 'warn' => $warnAt > 0 && $bytes >= $warnAt]];
}

/** Read a fresh (< $ttl) cached usage summary at $path, or null. */
function ff_usage_cache_read($fs, string $path, int $ttl): ?array
{
    try {
        if (!$fs->fileExists($path)) {
            return null;
        }
        $entry = json_decode((string) $fs->read($path), true);
        if (!is_array($entry)) {
            return null;
        }
        $age = time() - (int) strtotime($entry['computed_at'] ?? '');
        return ($age >= 0 && $age <= $ttl) ? $entry : null;
    } catch (\Throwable $e) {
        return null;
    }
}

/** Best-effort write of a usage summary to its prefix-scoped cache file. */
function ff_usage_cache_write($fs, string $path, array $resp): void
{
    try {
        // Private on a public-read disk: the breakdown lists folder names, sizes and counts.
        $fs->write($path, (string) json_encode($resp), \FluxFiles\StorageMetadataHandler::INTERNAL_WRITE);
    } catch (\Throwable $e) {
        /* cache is best-effort */
    }
}

function handleChunkInit(
    \FluxFiles\ChunkUploader $chunker,
    \FluxFiles\Claims $claims,
    FileManager $fm,
    \FluxFiles\QuotaManager $quotaManager
): array
{
    $claims->requirePerm('write');

    $raw = file_get_contents('php://input');
    $body = json_decode($raw, true);
    if (!is_array($body)) {
        throw new ApiException('Invalid JSON body', 400, 'invalid_json');
    }

    $disk = $body['disk'] ?? null;
    $path = $body['path'] ?? null;
    if ($disk === null || $path === null) {
        throw new ApiException('Missing required field: disk or path', 400);
    }

    $claims->requireDisk($disk);
    if (!$claims->allowChunkUpload) {
        throw new ApiException('Chunked uploads are disabled for this token', 403, 'chunk_upload_disabled');
    }

    $sizeBytes = (int) ($body['size'] ?? $body['size_bytes'] ?? 0);
    if ($sizeBytes <= 0) {
        throw new ApiException('Missing required field: size', 400, 'missing_param');
    }
    $scopedPath = $fm->validateUserPath((string) $path);
    $scopedPath = $fm->validateChunkUpload($disk, $scopedPath, $sizeBytes, true);

    return $chunker->initiate($disk, $scopedPath, $fm->chunkInitMetadata($disk, $scopedPath));
}

function handleChunkPresign(\FluxFiles\ChunkUploader $chunker, \FluxFiles\Claims $claims, FileManager $fm): array
{
    $claims->requirePerm('write');
    $presignBody = jsonBodyAll();
    [$disk, $key, $uploadId, $partNumber] = jsonBody('disk', 'key', 'upload_id', 'part_number');
    $claims->requireDisk($disk);
    if (!$claims->allowChunkUpload) {
        throw new ApiException('Chunked uploads are disabled for this token', 403, 'chunk_upload_disabled');
    }
    if (!$claims->isPathInScope($key)) {
        throw new ApiException('Access denied to path', 403, 'path_denied');
    }
    // The size declared at init bounds the part numbers and the bytes already stored
    // (a part PUT cannot bind its own size). Never above this token's max_upload; a
    // client that sends no size (an older UI or SDK) is bounded by max_upload itself.
    $size = ff_chunk_declared_size($presignBody['size'] ?? null, $claims->maxUploadMb);
    // Normalize BEFORE building any downstream path — see validateScopedPath().
    $key = $fm->validateScopedPath($key);
    return $chunker->presignPart($disk, $key, $uploadId, (int) $partNumber, 3600, $size);
}

function handleChunkComplete(
    \FluxFiles\ChunkUploader $chunker,
    \FluxFiles\Claims $claims,
    FileManager $fm,
    MetadataRepositoryInterface $metaRepo,
    DiskManager $diskManager,
    \FluxFiles\QuotaManager $quotaManager
): array
{
    $claims->requirePerm('write');
    [$disk, $key, $uploadId, $parts] = jsonBody('disk', 'key', 'upload_id', 'parts');
    $claims->requireDisk($disk);
    if (!$claims->isPathInScope($key)) {
        throw new ApiException('Access denied to path', 403, 'path_denied');
    }
    // Normalize BEFORE building any downstream path — see validateScopedPath().
    $key = $fm->validateScopedPath($key);
    $result = $chunker->complete(
        $disk, $key, $uploadId, $parts,
        fn(int $size) => $fm->validateChunkUpload($disk, $key, $size),
        $claims->uploadCollision === 'overwrite'
    );

    $metaRepo->save($disk, $key, [
        'uploaded_by' => $claims->userId,
        'size' => $result['size'],
        'modified' => time(),
    ]);
    $metaRepo->saveHash($disk, $key, '');
    // Folder search index, like every other write path (upload() does it after the write).
    $metaRepo->trackParents($disk, $key);
    return $result;
}

function handleChunkAbort(\FluxFiles\ChunkUploader $chunker, \FluxFiles\Claims $claims, FileManager $fm): array
{
    $claims->requirePerm('write');
    [$disk, $key, $uploadId] = jsonBody('disk', 'key', 'upload_id');
    $claims->requireDisk($disk);
    if (!$claims->isPathInScope($key)) {
        throw new ApiException('Access denied to path', 403, 'path_denied');
    }
    // Normalize BEFORE building any downstream path — see validateScopedPath().
    $key = $fm->validateScopedPath($key);
    return $chunker->abort($disk, $key, $uploadId);
}

