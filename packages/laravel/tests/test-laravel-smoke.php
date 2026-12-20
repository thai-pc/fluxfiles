<?php

/**
 * Laravel adapter smoke test — exercises FluxFilesManager's token generation,
 * BYOB token, and endpoint resolution with stubbed Laravel helpers, so it runs
 * without a full Laravel app. Covers TEST-PLAN section 7 (Laravel).
 *
 * Usage (after `composer install -d packages/core`):
 *   php packages/laravel/tests/test-laravel-smoke.php
 */

declare(strict_types=1);

$green = "\033[32m"; $red = "\033[31m"; $cyan = "\033[36m"; $reset = "\033[0m";
$passed = 0; $failed = 0;

function test(string $name, callable $fn): void
{
    global $passed, $failed, $green, $red, $reset;
    try { $fn(); echo "  {$green}PASS{$reset} {$name}\n"; $passed++; }
    catch (\Throwable $e) { echo "  {$red}FAIL{$reset} {$name}: {$e->getMessage()}\n"; $failed++; }
}
function assertTrue($c, string $m): void { if (!$c) throw new \RuntimeException($m); }
function assertEqual($e, $a, string $m = ''): void { if ($e !== $a) throw new \RuntimeException($m ?: "Expected " . json_encode($e) . " got " . json_encode($a)); }

// ── Minimal Laravel shims ──────────────────────────────────────────────────
$GLOBALS['LARAVEL_CONFIG'] = [
    'fluxfiles.secret'   => 'laravel-smoke-secret-key-0123456789ab',   // ≥32 bytes for jwt v7
    'fluxfiles.mode'     => 'direct',
    'fluxfiles.endpoint' => 'https://files.example.com/',
    'app.url'            => 'https://app.example.com',
    'fluxfiles.defaults' => [
        'perms' => ['read', 'write'], 'disks' => ['local'], 'prefix' => '',
        'max_upload' => 10, 'allowed_ext' => null, 'max_storage' => 0, 'ttl' => 3600,
    ],
];
if (!function_exists('config')) {
    function config($key, $default = null) {
        $cfg = $GLOBALS['LARAVEL_CONFIG'];
        return $cfg[$key] ?? $default;
    }
}
if (!function_exists('env')) {
    function env($key, $default = null) { return $default; }
}
if (!function_exists('storage_path')) {
    function storage_path($path = '') { return '/app/storage' . ($path !== '' ? '/' . $path : ''); }
}

// Default: the sibling core in this monorepo (always newest). CI's floor check
// overrides FLUXFILES_CORE_AUTOLOAD to point at core built at composer.json's
// declared floor, so a call to a core API newer than the floor fails here
// instead of in a user's production app.
$coreAutoload = getenv('FLUXFILES_CORE_AUTOLOAD') ?: __DIR__ . '/../../core/vendor/autoload.php';
require_once $coreAutoload;   // FluxFiles\JwtCompat, CredentialEncryptor
require_once __DIR__ . '/../src/ClaimsResolverRequired.php';
require_once __DIR__ . '/../src/Editions.php';
require_once __DIR__ . '/../src/FluxFilesManager.php';
require_once __DIR__ . '/../src/ModuleBridge.php';
require_once __DIR__ . '/route-recorder-stub.php';
require_once __DIR__ . '/../src/Http/RouteTable.php';

/**
 * The core /api/fm routes the adapter REALLY registers: runs routes/fluxfiles.php (the
 * FluxFilesAuth group) and RouteTable::registerPublic() (the provider's no-middleware routes)
 * against the recording Route stub. 'METHOD /api/fm/path' => [action, group, prefix, without].
 * The host's own routes (token, fluxfiles.js, public/*.html, assets/*) are not core routes and
 * stay literal in FluxFilesServiceProvider.
 *
 * @return array<string, array{action: string, group: string, prefix: string, without: list<string>}>
 */
function laravelCoreRoutes(): array
{
    $log = [];
    \Illuminate\Support\Facades\Route::$log = [];
    require __DIR__ . '/../routes/fluxfiles.php';
    $log['proxied'] = \Illuminate\Support\Facades\Route::$log;
    \Illuminate\Support\Facades\Route::$log = [];
    \FluxFiles\Laravel\Http\RouteTable::registerPublic('api/fm');
    $log['public'] = \Illuminate\Support\Facades\Route::$log;
    $out = [];
    foreach ($log as $group => $rows) {
        foreach ($rows as $r) {
            foreach ($r->methods as $m) {
                $k = strtoupper($m) . ' /api/fm/' . $r->uri;
                assertTrue(!isset($out[$k]), "registered twice: {$k}");
                assertTrue($r->action[0] === \FluxFiles\Laravel\Http\Controllers\FluxFilesController::class, "{$k} goes to FluxFilesController");
                $out[$k] = ['action' => $r->action[1], 'group' => $group, 'prefix' => $r->prefix, 'without' => $r->without];
            }
        }
    }
    return $out;
}

use FluxFiles\Laravel\FluxFilesManager;

echo "\n{$cyan}══════════════════════════════════════════════════{$reset}\n";
echo "  FluxFiles Laravel Adapter Smoke Test\n";
echo "{$cyan}══════════════════════════════════════════════════{$reset}\n\n";

$secret = $GLOBALS['LARAVEL_CONFIG']['fluxfiles.secret'];

test('token() → decodable JWT with default claims', function () use ($secret) {
    $mgr = new FluxFilesManager();
    $token = $mgr->token('user-42');
    $claims = \FluxFiles\JwtCompat::decode($token, $secret);
    assertEqual('user-42', $claims->sub, 'sub = userId');
    assertTrue(in_array('read', $claims->perms, true), 'default perms');
    assertTrue(in_array('local', $claims->disks, true), 'default disk');
    assertTrue($claims->exp > time(), 'not expired');
});

test('token() honours overrides (perms/prefix/owner_only)', function () use ($secret) {
    $mgr = new FluxFilesManager();
    $token = $mgr->token(7, ['perms' => ['read'], 'prefix' => 'u7/', 'owner_only' => true]);
    $claims = \FluxFiles\JwtCompat::decode($token, $secret);
    assertEqual(['read'], $claims->perms, 'perms overridden');
    assertEqual('u7/', $claims->prefix, 'prefix overridden');
    assertEqual(true, $claims->owner_only ?? false, 'owner_only set');
});

test('token() emits per-tenant overrides without depending on a core method', function () use ($secret) {
    $mgr = new FluxFilesManager();
    $token = $mgr->token(9, [
        'ai_auto_tag' => true,
        'rate_read'   => 200,
        'variants'    => ['large' => 2560],
    ]);
    $claims = \FluxFiles\JwtCompat::decode($token, $secret);
    assertEqual(true, $claims->ai_auto_tag ?? null, 'ai_auto_tag carried');
    assertEqual(200, $claims->rate_read ?? 0, 'rate_read carried');
    assertEqual(['large' => 2560], (array) ($claims->variants ?? null), 'variants passed through (core sanitizes on decode)');
});

test('token() forwards about / brand_name / brand_logo_url / accent_color in the raw payload', function () use ($secret) {
    $mgr = new FluxFilesManager();
    $claims = \FluxFiles\JwtCompat::decode($mgr->token(12, [
        'about' => false, 'brand_name' => 'Tệp Acme', 'brand_logo_url' => 'https://acme.example/l.png', 'accent_color' => '#0a7f5a',
    ]), $secret);
    assertEqual(false, $claims->about ?? null, 'about forwarded (false kept)');
    assertEqual('Tệp Acme', $claims->brand_name ?? '', 'brand_name forwarded');
    assertEqual('https://acme.example/l.png', $claims->brand_logo_url ?? '', 'brand_logo_url forwarded');
    assertEqual('#0a7f5a', $claims->accent_color ?? '', 'accent_color forwarded');
});


// The webhook HMAC key must never be a readable claim (a JWT is signed, not encrypted). Sealing
// needs core >= 1.1.3; on an older core (the declared floor) minting WITH a secret must refuse
// rather than emit plaintext, while minting without one keeps working (tests above).
test('webhook_secret is sealed into webhook_secret_enc, or refused on a core that cannot seal', function () use ($secret) {
    if (!method_exists(\FluxFiles\CredentialEncryptor::class, 'sealWebhookSecret')) {
        $threw = false;
        try { (new FluxFilesManager())->token(52, ['webhook_secret' => 'whsec_abc123']); } catch (\RuntimeException $e) { $threw = strpos($e->getMessage(), '1.1.3') !== false; }
        assertEqual(true, $threw, 'older core: refuses instead of emitting a plaintext secret');
        return;
    }
    $token = (new FluxFilesManager())->token(52, ['webhook_secret' => 'whsec_abc123']);
    $p = \FluxFiles\JwtCompat::decode($token, $secret);
    assertEqual(false, isset($p->webhook_secret), 'webhook_secret is NOT readable in the token');
    $blob = base64_decode((string) ($p->webhook_secret_enc ?? ''), true);
    // Decrypted inline (HKDF info + AES-256-GCM) so the smoke pins the wire format, not a core API.
    $whKey = hash_hkdf('sha256', $secret, 32, 'fluxfiles-webhook-secret-enc');
    assertEqual('whsec_abc123', openssl_decrypt(substr($blob, 12, -16), 'aes-256-gcm', $whKey, OPENSSL_RAW_DATA, substr($blob, 0, 12), substr($blob, -16)), 'webhook_secret sealed as webhook_secret_enc');
});

test('token() forwards URL-import claims so the feature can be enabled', function () use ($secret) {
    $mgr = new FluxFilesManager();
    $token = $mgr->token(11, [
        'allow_url_import'     => true,
        'max_import_mb'        => 20,
        'import_url_allowlist' => ['*.unsplash.com'],
        'import_path'          => 'imports',
        'import_rate_limit'    => 5,
    ]);
    $claims = \FluxFiles\Claims::fromJwtPayload(\FluxFiles\JwtCompat::decode($token, $secret), $secret);
    assertEqual(true, $claims->allowUrlImport, 'allow_url_import carried');
    assertEqual(20, $claims->maxImportMb, 'max_import_mb carried');
    assertEqual(['*.unsplash.com'], $claims->importUrlAllowlist, 'allowlist carried');
    assertEqual('imports', $claims->importPath, 'import_path carried');
    assertEqual(5, $claims->importRateLimit, 'import_rate_limit carried');
});

test('token() forwards media-preview claims', function () use ($secret) {
    $mgr = new FluxFilesManager();
    $token = $mgr->token(21, [
        'media_preview'    => false,
        'preview_url_ttl'  => 7200,
        'max_preview_mb'   => 250,
        'stream_token_ttl' => 1800,
    ]);
    $c = \FluxFiles\Claims::fromJwtPayload(\FluxFiles\JwtCompat::decode($token, $secret));
    assertEqual(false, $c->mediaPreview, 'media_preview');
    assertEqual(7200, $c->previewUrlTtl, 'preview_url_ttl');
    assertEqual(250, $c->maxPreviewMb, 'max_preview_mb');
    assertEqual(1800, $c->streamTokenTtl, 'stream_token_ttl');
});

test('token() forwards webp claims', function () use ($secret) {
    $mgr = new FluxFilesManager();
    $token = $mgr->token(31, ['webp_enabled' => false, 'webp_max_width' => 1600, 'webp_default_quality' => 75,
        'srcset_widths' => [400, 1200], 'srcset_sizes' => '100vw']);
    $c = \FluxFiles\Claims::fromJwtPayload(\FluxFiles\JwtCompat::decode($token, $secret));
    assertEqual(false, $c->webpEnabled, 'webp_enabled');
    assertEqual(1600, $c->webpMaxWidth, 'webp_max_width');
    assertEqual(75, $c->webpDefaultQuality, 'webp_default_quality');
    assertEqual([400, 1200], $c->srcsetWidths, 'srcset_widths');
    assertEqual('100vw', $c->srcsetSizes, 'srcset_sizes');
});

test('token() forwards download/zip claims and the overlay watermark in BOTH modes', function () use ($secret) {
    $mgr = new FluxFilesManager();
    $overrides = [
        'allow_download' => false, 'allow_chmod' => false, 'allow_code_edit' => true, 'allow_optimize' => true,
        'allow_zip' => false, 'allow_extract' => false, 'zip_max_mb' => 50,
        'watermark_enabled' => true, 'watermark_type' => 'text', 'watermark_text' => '© Acme',
        'watermark_position' => 'center', 'watermark_opacity' => 0.5,
    ];
    $c = \FluxFiles\Claims::fromJwtPayload(\FluxFiles\JwtCompat::decode($mgr->token(41, $overrides), $secret));
    assertEqual(false, $c->allowDownload, 'allow_download');
    assertEqual(false, $c->allowChmod, 'allow_chmod');
    assertEqual(true, $c->allowCodeEdit, 'allow_code_edit');
    assertEqual(true, $c->allowOptimize, 'allow_optimize');
    assertEqual(false, $c->allowZip, 'allow_zip');
    assertEqual(50, $c->zipMaxMb, 'zip_max_mb');

    // /api/fm/img is the shared core MediaEndpoint in proxy mode too, which composites
    // the overlay, so the claim forwards whatever the mode.
    foreach (['direct', 'standalone'] as $mode) {
        $prev = $GLOBALS['LARAVEL_CONFIG']['fluxfiles.mode'];
        $GLOBALS['LARAVEL_CONFIG']['fluxfiles.mode'] = $mode;
        try {
            $wc = \FluxFiles\Claims::fromJwtPayload(\FluxFiles\JwtCompat::decode($mgr->token(41, $overrides), $secret));
            assertEqual('© Acme', $wc->watermark['text'] ?? null, "watermark text ({$mode})");
            assertEqual('center', $wc->watermark['position'] ?? null, "watermark position ({$mode})");
        } finally {
            $GLOBALS['LARAVEL_CONFIG']['fluxfiles.mode'] = $prev;
        }
    }
});

test('token() forwards usage-dashboard claims', function () use ($secret) {
    $mgr = new FluxFilesManager();
    $token = $mgr->token(51, ['usage_cache_ttl' => 600, 'usage_warning_threshold' => 60, 'usage_folder_depth' => 2]);
    $c = \FluxFiles\Claims::fromJwtPayload(\FluxFiles\JwtCompat::decode($token, $secret));
    assertEqual(600, $c->usageCacheTtl, 'cache_ttl');
    assertEqual(60, $c->usageWarningThreshold, 'warning');
    assertEqual(2, $c->usageFolderDepth, 'depth');
});

// Regression: the module GATE claims (allow_versioning/allow_webhooks) shipped here
// but their config claims did not, so a Laravel host could turn Webhooks on and have
// it POST nowhere. Gate + config must travel together.
test('token() forwards versioning + webhook config claims, not just the gate', function () use ($secret) {
    $mgr = new FluxFilesManager();
    // Both versioning and webhooks now have proxy routes, so both forward in any
    // mode (the default proxy mode here included) — no mode toggling needed.
    $token = $mgr->token(52, [
        'allow_versioning'  => true,
        'versioning_max'    => 5,
        'versioning_max_mb' => 50,
        'allow_webhooks'    => true,
        'webhook_url'       => 'https://hooks.acme.com/flux',
        'webhook_events'    => ['upload', 'delete'],
    ]);
    // Assert on the raw JWT payload, not Claims::fromJwtPayload — forwarding a claim
    // needs no core API, so this must keep passing against the declared core floor
    // (a core too old to know these keys simply ignores them). Validation belongs to
    // the core and is tested there (test-claims.php).
    $p = \FluxFiles\JwtCompat::decode($token, $secret);
    assertEqual(true, $p->allow_versioning ?? null, 'versioning gate');
    assertEqual(5, $p->versioning_max ?? 0, 'versioning_max');
    assertEqual(50, $p->versioning_max_mb ?? 0, 'versioning_max_mb');
    assertEqual(true, $p->allow_webhooks ?? null, 'webhooks gate');
    assertEqual('https://hooks.acme.com/flux', $p->webhook_url ?? '', 'webhook_url');
    assertEqual(['upload', 'delete'], (array) ($p->webhook_events ?? []), 'webhook_events');

    // A config file naturally holds a comma-separated string; the core normalizes it.
    $csv = \FluxFiles\JwtCompat::decode(
        $mgr->token(53, ['allow_webhooks' => true, 'webhook_events' => 'upload,delete']),
        $secret
    );
    assertEqual('upload,delete', $csv->webhook_events ?? '', 'CSV events forwarded as-is');
});

// Share + Intake now have routes in BOTH modes (proxy: FluxFilesController's
// shareIntake()/publicLink() dispatchers; standalone: index.php), so the gate
// claims — and the config that travels with them (link base, presigned-URL TTL,
// preview policy, analytics — all read at create time) — forward unconditionally
// in both modes, same as the other module gates below.
test('intake_base_url defaults to the adapter page (app.url) once Intake is on, so a document request can e-mail the link', function () use ($secret) {
    $mgr = new FluxFilesManager();
    $p = \FluxFiles\JwtCompat::decode($mgr->token(71, ['allow_intake' => true]), $secret);
    assertEqual(FluxFilesManager::publicLinkUrl('intake.html'), $p->intake_base_url ?? '', 'default base');
    assertTrue(str_starts_with((string) ($p->intake_base_url ?? ''), 'http'), 'an http(s) base the module trusts');
    $off = \FluxFiles\JwtCompat::decode($mgr->token(72, []), $secret);
    assertTrue(!isset($off->intake_base_url), 'no Intake, no base');
    $own = \FluxFiles\JwtCompat::decode($mgr->token(73, ['allow_intake' => true, 'intake_base_url' => 'https://x.test/p.html']), $secret);
    assertEqual('https://x.test/p.html', $own->intake_base_url ?? '', 'an explicit base wins');
});
test('list forwards dirs_only/compact_srcset and /img hands If-None-Match to core', function () {
    $src = (string) file_get_contents(__DIR__ . '/../src/Http/Controllers/FluxFilesController.php');
    assertTrue(str_contains($src, "\$q('dirs_only') === '1'"), 'list forwards dirs_only');
    assertTrue(str_contains($src, "\$q('compact_srcset') === '1'"), 'list forwards compact_srcset');
    assertTrue(str_contains($src, "->image(\$request->query(), \\FluxFiles\\MediaEndpoint::headersFromServer("), '/img uses headersFromServer');
    $h = \FluxFiles\MediaEndpoint::headersFromServer(['HTTP_IF_NONE_MATCH' => '"abc"']);
    if (array_key_exists('if_none_match', $h)) {
        assertEqual('"abc"', $h['if_none_match'], 'If-None-Match reaches the 304 check');
    }
});
test('createPortal gets a mailer only for request.send_now, plus an audit callback', function () {
    $src = (string) file_get_contents(__DIR__ . '/../src/Http/Controllers/FluxFilesController.php');
    $call = substr($src, (int) strpos($src, '$mailer = is_array($body[\'request\']'), 1400);
    assertTrue(str_contains($call, "!empty(\$body['request']['send_now']) ? fn () => \$this->mailer() : null"), 'mailer only for send_now');
    assertTrue(str_contains($call, "logAuditQuiet(\$claims, 'notify_sent'"), 'audit callback writes notify_sent');
});
test('share/intake gates + their config forward in proxy mode', function () use ($secret) {
    $mgr = new FluxFilesManager();
    $overrides = [
        'allow_share'     => true,
        'allow_intake'    => true,
        'share_url_ttl'   => 120,
        'share_base_url'  => 'https://files.acme.com/public/share.html',
        'share_preview'   => false,
        'share_analytics' => true,
        'intake_base_url' => 'https://files.acme.com/public/intake.html',
        'intake_analytics' => true,
        'notify_to'        => ['ops@acme.com'],
        'notify_batch_window' => 300,
        'intake_notify_receipt' => true,
        'intake_request_any_recipient' => true,
    ];
    // Assert on the RAW JWT payload, not Claims — the adapter only writes payload
    // keys (no new core API), so this stays valid against the declared core floor.
    $p = \FluxFiles\JwtCompat::decode($mgr->token(56, $overrides), $secret);
    assertEqual(true, $p->allow_share ?? null, 'share gate');
    assertEqual(true, $p->allow_intake ?? null, 'intake gate');
    assertEqual(120, $p->share_url_ttl ?? 0, 'share_url_ttl');
    assertEqual('https://files.acme.com/public/share.html', $p->share_base_url ?? '', 'share_base_url');
    assertEqual(false, $p->share_preview ?? null, 'share_preview');
    assertEqual(true, $p->share_analytics ?? null, 'share_analytics');
    assertEqual('https://files.acme.com/public/intake.html', $p->intake_base_url ?? '', 'intake_base_url');
    assertEqual(true, $p->intake_analytics ?? null, 'intake_analytics');
    assertEqual(['ops@acme.com'], $p->notify_to ?? null, 'notify_to forwarded');
    assertEqual(300, $p->notify_batch_window ?? null, 'notify_batch_window forwarded');
    assertEqual(config('app.timezone', 'UTC'), $p->notify_timezone ?? null, 'notify_timezone defaults to the app zone');
    assertEqual(true, $p->intake_notify_receipt ?? null, 'intake_notify_receipt forwarded');
    assertEqual(true, $p->intake_request_any_recipient ?? null, 'intake_request_any_recipient forwarded');
    $none = \FluxFiles\JwtCompat::decode($mgr->token(58, ['allow_intake' => true]), $secret);
    assertTrue(!isset($none->intake_request_any_recipient), 'not set unless asked for');

    // …including via the edition preset, which defaults both gates for 'pro'.
    $pro = \FluxFiles\JwtCompat::decode($mgr->token(57, ['edition' => 'pro']), $secret);
    assertEqual(true, $pro->allow_share ?? null, 'edition preset lights up share in proxy mode');
    assertEqual(true, $pro->allow_intake ?? null, 'edition preset lights up intake in proxy mode');
    assertEqual(true, $pro->allow_optimize ?? null, 'the rest of the preset is unaffected');

    // The site default (FLUXFILES_DEFAULT_EDITION) fills in when the call names no edition.
    $_ENV['FLUXFILES_DEFAULT_EDITION'] = 'pro';
    $def = \FluxFiles\JwtCompat::decode($mgr->token(59, []), $secret);
    assertEqual(true, $def->allow_share ?? null, 'the site default edition lights up share');
    $off = \FluxFiles\JwtCompat::decode($mgr->token(59, ['allow_share' => false]), $secret);
    assertEqual(false, $off->allow_share ?? null, 'a claim the call sets beats the site default');
    $free = \FluxFiles\JwtCompat::decode($mgr->token(59, ['edition' => 'free']), $secret);
    assertTrue(!isset($free->allow_share), 'an explicit edition beats the site default');
    unset($_ENV['FLUXFILES_DEFAULT_EDITION']);
});

test('role preset (docs/design/ACL-ROLE-PRESETS-DESIGN.md) sets the exact claim bundle', function () use ($secret) {
    $mgr = new FluxFilesManager();

    $admin = \FluxFiles\JwtCompat::decode($mgr->token(60, ['role' => 'admin']), $secret);
    assertEqual(['read', 'write', 'delete', 'audit'], (array) $admin->perms, 'admin perms');
    assertEqual(true, ($admin->owner_only ?? false) === false, 'admin is not owner-scoped');
    assertEqual(true, $admin->allow_extract ?? null, 'admin allow_extract');
    assertEqual(true, $admin->allow_chmod ?? null, 'admin allow_chmod');
    assertEqual(true, $admin->allow_code_edit ?? null, 'admin allow_code_edit');
    assertEqual(true, $admin->show_hidden ?? null, 'admin show_hidden');

    $viewer = \FluxFiles\JwtCompat::decode($mgr->token(61, ['role' => 'viewer']), $secret);
    assertEqual(['read'], (array) $viewer->perms, 'viewer perms');
    assertEqual(true, $viewer->owner_only ?? false, 'viewer is owner-scoped');
    // Regression (B1): allow_extract/allow_chmod default TRUE when absent from
    // the JWT (Claims::fromJwtPayload) — viewer/editor must set them explicitly
    // false, not rely on omission, or a proxy-minted "editor" token silently
    // gets chmod on SFTP disks.
    assertEqual(false, $viewer->allow_extract ?? null, 'viewer allow_extract');
    assertEqual(false, $viewer->allow_chmod ?? null, 'viewer allow_chmod');

    // Regression: perms is resolved BEFORE the base payload array (which already
    // has an unconditional ['read'] default) — a plain post-hoc guard would never fire.
    $editor = \FluxFiles\JwtCompat::decode($mgr->token(62, ['role' => 'editor']), $secret);
    assertEqual(['read', 'write'], (array) $editor->perms, 'editor perms-early-resolution');
    assertEqual(true, $editor->allow_extract ?? null, 'editor allow_extract');
    assertEqual(false, $editor->allow_chmod ?? null, 'editor allow_chmod');

    // Explicit overrides win over the role default.
    $overridden = \FluxFiles\JwtCompat::decode($mgr->token(63, ['role' => 'viewer', 'perms' => ['read', 'write', 'delete'], 'owner_only' => false]), $secret);
    assertEqual(['read', 'write', 'delete'], (array) $overridden->perms, 'explicit perms overrides role');
    assertEqual(false, $overridden->owner_only ?? false, 'explicit owner_only=false overrides role default of true');

    // edition + role compose without clobbering each other.
    $both = \FluxFiles\JwtCompat::decode($mgr->token(64, ['edition' => 'pro', 'role' => 'admin']), $secret);
    assertEqual(true, $both->allow_share ?? null, 'edition claim present alongside role');
    assertEqual(['read', 'write', 'delete', 'audit'], (array) $both->perms, 'role claim present alongside edition');
});

// The other module gates have no mode-conditional history, so they keep forwarding
// in both modes too (documented in the manager).
test('the other module gates still forward in proxy mode', function () use ($secret) {
    $p = \FluxFiles\JwtCompat::decode(
        (new FluxFilesManager())->token(58, ['allow_ocr' => true, 'allow_c2pa' => true]),
        $secret
    );
    assertEqual(true, $p->allow_ocr ?? null, 'allow_ocr unchanged');
    assertEqual(true, $p->allow_c2pa ?? null, 'allow_c2pa unchanged');
});

test('token() without a secret → throws', function () {
    $prev = $GLOBALS['LARAVEL_CONFIG']['fluxfiles.secret'];
    $GLOBALS['LARAVEL_CONFIG']['fluxfiles.secret'] = '';
    try {
        (new FluxFilesManager())->token('u');
        throw new \RuntimeException('should throw');
    } catch (\RuntimeException $e) {
        assertTrue(stripos($e->getMessage(), 'secret') !== false, 'mentions secret');
    } finally {
        $GLOBALS['LARAVEL_CONFIG']['fluxfiles.secret'] = $prev;
    }
});

test('tokenWithByob() → encrypted byob disk round-trips', function () use ($secret) {
    $mgr = new FluxFilesManager();
    $token = $mgr->tokenWithByob('u9', [
        'my-s3' => ['driver' => 's3', 'bucket' => 'cust', 'key' => 'AK', 'secret' => 'SK', 'region' => 'us-east-1'],
    ]);
    $claims = \FluxFiles\JwtCompat::decode($token, $secret);
    assertTrue(isset($claims->byob_disks->{'my-s3'}), 'byob disk present');
    $cfg = \FluxFiles\CredentialEncryptor::decrypt((string) $claims->byob_disks->{'my-s3'}, $secret);
    assertEqual('cust', $cfg['bucket'], 'decrypted bucket');
});

test('endpoint() resolves by mode (standalone → fluxfiles.endpoint, else app.url)', function () {
    $mgr = new FluxFilesManager();
    $prev = $GLOBALS['LARAVEL_CONFIG']['fluxfiles.mode'];
    try {
        $GLOBALS['LARAVEL_CONFIG']['fluxfiles.mode'] = 'standalone';
        assertEqual('https://files.example.com', $mgr->endpoint(), 'standalone → fluxfiles.endpoint (trimmed)');
        $GLOBALS['LARAVEL_CONFIG']['fluxfiles.mode'] = 'proxy';
        assertEqual('https://app.example.com', $mgr->endpoint(), 'proxy → app.url');
    } finally {
        $GLOBALS['LARAVEL_CONFIG']['fluxfiles.mode'] = $prev;
    }
});


test('the default local disk leaves root/url to LocalDisk; FLUXFILES_LOCAL_ROOT keeps its old url', function () {
    $cfg = require __DIR__ . '/../config/fluxfiles.php';
    assertEqual(null, $cfg['disks']['local']['root'], 'local root');
    assertEqual(null, $cfg['disks']['local']['url'], 'local url');
});

require_once __DIR__ . '/../src/LocalDisk.php';
use FluxFiles\Laravel\LocalDisk;

test('a new install keeps the local disk outside the web root; an existing one keeps its directory and URLs', function () {
    $tmp = sys_get_temp_dir() . '/ff-localdisk-' . bin2hex(random_bytes(4));
    $default = ['local' => ['driver' => 'local', 'root' => null, 'url' => null]];
    $linked = $tmp . '/app/public/fluxfiles/uploads';
    $private = $tmp . '/app/fluxfiles/uploads';

    $d = LocalDisk::resolve($default, $tmp)['local'];
    assertEqual([$private, '/fluxfiles-media'], [$d['root'], $d['url']], 'new install');

    $expect = static function (string $root, string $url, string $why) use ($default, $tmp): void {
        $d = LocalDisk::resolve($default, $tmp)['local'];
        assertEqual([$root, $url], [$d['root'], $d['url']], $why);
    };

    mkdir($linked, 0775, true);
    $expect($linked, '/storage/fluxfiles/uploads', 'existing install, nothing uploaded yet');

    mkdir("$linked/photos", 0775, true);
    file_put_contents("$linked/photos/a.txt", 'x');
    $expect($linked, '/storage/fluxfiles/uploads', 'existing data stays put');

    // An empty new directory (bookkeeping and guard files only) must not hide the files.
    mkdir("$private/_fluxfiles", 0775, true);
    mkdir("$private/empty", 0775, true);
    foreach (["$private/_fluxfiles/index.json", "$private/.htaccess", "$private/.gitignore"] as $f) {
        file_put_contents($f, 'x');
    }
    $expect($linked, '/storage/fluxfiles/uploads', 'empty new directory');

    file_put_contents("$private/b.txt", 'x');
    $expect($private, '/fluxfiles-media', 'both hold files: the new one');

    unlink("$linked/photos/a.txt");
    rmdir("$linked/photos");
    unlink("$private/b.txt");
    $expect($private, '/fluxfiles-media', 'neither holds files and the new one exists');

    // A published config's literal values are never rewritten.
    $own = ['local' => ['driver' => 'local', 'root' => '/srv/up', 'url' => '/up'], 's3' => ['driver' => 's3']];
    assertEqual($own, LocalDisk::resolve($own, $tmp), 'explicit config');
    assertEqual('/storage/fluxfiles/uploads', LocalDisk::resolve(['local' => ['driver' => 'local', 'root' => '/srv/up']], $tmp)['local']['url'], 'root only');

    foreach (["$private/_fluxfiles/index.json", "$private/.htaccess", "$private/.gitignore"] as $f) {
        unlink($f);
    }
    foreach (["$private/_fluxfiles", "$private/empty", $linked, dirname($linked), dirname($linked, 2), $private, dirname($private), dirname($private, 2), $tmp] as $dir) {
        rmdir($dir);
    }
});

test('doctor warns about a leftover web-served _fluxfiles and about files in both roots', function () {
    require_once __DIR__ . '/../src/Doctor.php';
    $tmp = sys_get_temp_dir() . '/ff-leftover-' . bin2hex(random_bytes(4));
    [$private, $linked] = LocalDisk::defaultRoots("$tmp/storage");
    mkdir("$private", 0775, true);
    mkdir("$linked/_fluxfiles", 0775, true);
    mkdir("$tmp/public", 0775, true);
    symlink("$tmp/storage/app/public", "$tmp/public/storage");
    $disks = ['local' => ['driver' => 'local', 'root' => $private]];
    $ids = static fn (array $disks): array => array_column(
        \FluxFiles\Laravel\Doctor::leftoverChecks($disks, "$tmp/storage", "$tmp/public"), 'id');

    assertEqual(['old_bookkeeping'], $ids($disks), 'old bookkeeping');
    file_put_contents("$private/a.txt", 'x');
    file_put_contents("$linked/a.txt", 'x');
    assertEqual(['old_bookkeeping', 'two_local_roots'], $ids($disks), 'both hold files');
    // The old root still in use is the exposure check's business, not a leftover.
    assertEqual(['two_local_roots'], $ids(['local' => ['driver' => 'local', 'root' => $linked]]), 'old root active');
    // A disk rooted inside the old directory still uses it; one rooted above it keeps
    // the warning, without the advice to delete.
    mkdir("$linked/sub", 0755, true);
    foreach ([$linked, "$linked/sub"] as $used) {
        assertEqual(false, in_array('old_bookkeeping', $ids($disks + ['docs' => ['driver' => 'local', 'root' => $used]]), true), "in use: $used");
    }
    rmdir("$linked/sub");
    $above = \FluxFiles\Laravel\Doctor::leftoverChecks(
        $disks + ['docs' => ['driver' => 'local', 'root' => dirname($linked, 2)]], "$tmp/storage", "$tmp/public");
    assertEqual('old_bookkeeping', $above[0]['id'], 'disk rooted above: still warned');
    assertTrue(!str_contains($above[0]['fix'], 'delete'), 'disk rooted above: no delete advice');
    unlink("$linked/a.txt");
    rmdir("$linked/_fluxfiles");
    assertEqual([], $ids($disks), 'clean');

    unlink("$private/a.txt");
    unlink("$tmp/public/storage");
    foreach ([$linked, dirname($linked), dirname($linked, 2), $private, dirname($private), dirname($private, 2), "$tmp/storage", "$tmp/public", $tmp] as $dir) {
        rmdir($dir);
    }
});

test('the public media route never serves bookkeeping, dotfiles or anything outside the root', function () {
    $tmp = sys_get_temp_dir() . '/ff-media-' . bin2hex(random_bytes(4));
    $root = $tmp . '/root';
    foreach (['_fluxfiles/trash/1', 'users/bob/_fluxfiles', '_variants'] as $dir) {
        mkdir("$root/$dir", 0775, true);
    }
    $files = ['a.txt', '_variants/a.webp', 'users/bob/b.txt', '.htaccess', '_fluxfiles/audit.jsonl',
        '_fluxfiles/trash/1/x.txt', 'users/bob/_fluxfiles/index.json'];
    foreach ($files as $f) {
        file_put_contents("$root/$f", 'x');
    }
    file_put_contents("$tmp/outside.txt", 'x');
    symlink("$root/_fluxfiles/audit.jsonl", "$root/inner.txt");
    symlink("$tmp/outside.txt", "$root/outer.txt");
    $cfg = ['driver' => 'local', 'root' => $root, 'url' => '/fluxfiles-media'];

    foreach (['a.txt', '_variants/a.webp', 'users/bob/b.txt'] as $ok) {
        assertEqual(realpath("$root/$ok"), LocalDisk::publicFile($cfg, $ok), "served: $ok");
    }
    $refused = ['_fluxfiles/audit.jsonl', '_FluxFiles/audit.jsonl', '_fluxfiles./audit.jsonl', '_FLUXF~1/audit.jsonl',
        '_fluxfiles::$INDEX_ALLOCATION/audit.jsonl', '_fluxfiles/trash/1/x.txt', 'users/bob/_fluxfiles/index.json',
        'users/../_fluxfiles/audit.jsonl', '../outside.txt', './a.txt', 'users//bob/b.txt', 'users\\bob\\b.txt',
        ".htaccess", "a.txt\0", 'inner.txt', 'outer.txt', 'users', 'nope.txt', '',
        // Other spellings a case-insensitive filesystem may resolve to the same folder.
        "_fluxfile\u{017F}/audit.jsonl", "_flux\u{FB01}les/audit.jsonl", "_\u{FB02}uxfiles/audit.jsonl",
        "_fluxf\u{0131}les/audit.jsonl", "_flux\u{200C}files/audit.jsonl", "_flux\u{00AD}files/audit.jsonl",
        '_F1A2B~1/audit.jsonl', "\u{200C}.htaccess"];
    foreach ($refused as $no) {
        assertEqual(null, LocalDisk::publicFile($cfg, $no), 'refused: ' . addslashes($no));
    }
    // Only a disk that publishes its files here: never a private, relocated or remote one.
    foreach ([['private' => true], ['url' => '/storage/fluxfiles/uploads'], ['driver' => 's3']] as $over) {
        assertEqual(null, LocalDisk::publicFile($over + $cfg, 'a.txt'), 'disk ' . json_encode($over));
    }

    foreach (array_merge($files, ['inner.txt', 'outer.txt']) as $f) {
        unlink("$root/$f");
    }
    unlink("$tmp/outside.txt");
    foreach (['_fluxfiles/trash/1', '_fluxfiles/trash', '_fluxfiles', 'users/bob/_fluxfiles', 'users/bob', 'users', '_variants', ''] as $dir) {
        rmdir(rtrim("$root/$dir", '/'));
    }
    rmdir($tmp);
});

/** Ops the installed core's manifest withholds from Laravel only until the next adapter release. @return list<string> */
function laravelAheadOps(): array
{
    $ops = [];
    foreach (\FluxFiles\Http\RouteManifest::all() as $route) {
        $why = $route->hosts['laravel'] ?? true;
        if (is_string($why) && str_contains($why, 'follows in the next adapter release')) {
            $ops[] = $route->op;
        }
    }
    return $ops;
}

test('Laravel registers exactly the core routes the route manifest gives it, each with a controller method (stage 3)', function () {
    // docs/design/ROUTE-MANIFEST-DESIGN.md: routes/fluxfiles.php and the provider loop over the
    // manifest, so a route exists here iff its row says Laravel serves it AND RouteTable::HANDLERS
    // names its method. This is where a new core route the adapter forgot shows up.
    $ctrlSrc = (string) file_get_contents(__DIR__ . '/../src/Http/Controllers/FluxFilesController.php');
    $expected = [];
    foreach (\FluxFiles\Http\RouteManifest::all() as $route) {
        if ($route->servedBy('laravel')) {
            $expected[$route->op] = $route;
            assertTrue(isset(\FluxFiles\Laravel\Http\RouteTable::HANDLERS[$route->op]), "the manifest gives Laravel {$route->method} {$route->path} (op {$route->op}), RouteTable::HANDLERS has no method for it");
        }
    }
    // An adapter may be AHEAD of the core it requires: a route whose manifest row says the proxy
    // "follows in the next adapter release" is allowed in RouteTable (it is only registered once a
    // core whose manifest serves it is installed). Anything else must be in the manifest.
    $ahead = laravelAheadOps();
    foreach (\FluxFiles\Laravel\Http\RouteTable::HANDLERS as $op => $method) {
        assertTrue(isset($expected[$op]) || in_array($op, $ahead, true), "RouteTable::HANDLERS names '{$op}', which the manifest does not give Laravel");
        assertTrue(preg_match('#public function\s+' . preg_quote($method, '#') . '\s*\(#', $ctrlSrc) === 1, "FluxFilesController has no public {$method}() for '{$op}'");
    }
    $registered = laravelCoreRoutes();
    $want = [];
    foreach ($expected as $route) {
        $want[$route->method . ' ' . $route->path] = \FluxFiles\Laravel\Http\RouteTable::HANDLERS[$route->op];
    }
    $got = array_map(fn ($r) => $r['action'], array_intersect_key($registered, $want));
    ksort($want);
    ksort($got);
    assertEqual($want, $got, 'each route goes to its method');
    $extra = array_keys(array_diff_key($registered, $want));
    $missing = array_keys(array_diff_key($want, $registered));
    assertTrue($missing === [], 'the manifest gives Laravel these, nothing registers them: ' . implode(', ', $missing));
    assertTrue($extra === [], 'registered but not given to Laravel by the manifest: ' . implode(', ', $extra));
});

test('route groups keep their auth posture: bearer in the FluxFilesAuth group, lang drops auth, public + media outside any group', function () {
    foreach (laravelCoreRoutes() as $k => $r) {
        $route = \FluxFiles\Http\RouteManifest::find(...explode(' ', $k, 2));
        assertTrue($route !== null, "{$k} is a manifest route");
        if ($route->auth === 'bearer') {
            assertEqual(['proxied', []], [$r['group'], $r['without']], "{$k}: inside the auth group, nothing removed");
        } elseif (in_array($route->op, ['lang', 'lang.locale'], true)) {
            // The UI fetches translations WITHOUT its Bearer (A-H3).
            assertEqual(['proxied', ['auth', \FluxFiles\Laravel\Http\Middleware\FluxFilesAuth::class]], [$r['group'], $r['without']], "{$k}: in the session group, auth layers removed");
        } else {
            // public share/intake + media: no middleware at all, not even 'web' (CSRF would 403 them).
            assertTrue(in_array($route->auth, ['public', 'media'], true), "{$k}: auth {$route->auth}");
            assertEqual(['public', 'api/fm', []], [$r['group'], $r['prefix'], $r['without']], "{$k}: outside every group, under the prefix");
        }
    }
    $prov = (string) file_get_contents(__DIR__ . '/../src/FluxFilesServiceProvider.php');
    $groupAt = strpos($prov, "->group(__DIR__ . '/../routes/fluxfiles.php')");
    $publicAt = strpos($prov, 'Http\RouteTable::registerPublic($prefix);');
    assertTrue($groupAt !== false && $publicAt !== false, 'provider registers both');
    // registerPublic() must not run inside a Route::group() closure / middleware chain.
    assertTrue(str_contains($prov, "\n        Http\\RouteTable::registerPublic(\$prefix);\n"), 'registerPublic() is a top-level statement of registerRoutes()');
});

test('Laravel applies the dedicated rate bucket from the route manifest in exactly the handlers that need one', function () {
    // Stage 2 of docs/design/ROUTE-MANIFEST-DESIGN.md: a route the manifest gives a bucket (import,
    // usage_refresh, notify_test, ai_test) must check it in its handler, and no other handler may.
    if (!class_exists(\FluxFiles\Http\RouteManifest::class) || !method_exists(\FluxFiles\Http\RouteManifest::class, 'bucket')) {
        return;
    }
    $src = (string) file_get_contents(__DIR__ . '/../src/Http/Controllers/FluxFilesController.php');
    // function name => the buckets its body checks
    preg_match_all('#function\s+([A-Za-z0-9_]+)\s*\(#', $src, $fns, PREG_OFFSET_CAPTURE);
    $called = [];   // function => buckets its own body checks
    $calls = [];    // function => the $this->helpers it calls
    foreach ($fns[1] as [$name, $pos]) {
        $open = strpos($src, '{', $pos);
        $semi = strpos($src, ';', $pos);
        if ($open === false || ($semi !== false && $semi < $open)) {
            continue; // abstract/interface
        }
        $depth = 0;
        for ($i = $open, $n = strlen($src); $i < $n; $i++) {
            if ($src[$i] === '{') {
                $depth++;
            } elseif ($src[$i] === '}' && --$depth === 0) {
                break;
            }
        }
        preg_match_all('#rateLimitBucket\(\s*\$claims,\s*\x27([a-z_]+)\x27#', substr($src, $open, $i - $open), $b);
        if ($b[1] !== []) {
            $called[$name] = array_values(array_unique($b[1]));
        }
        preg_match_all('#\$this->([A-Za-z0-9_]+)\(#', substr($src, $open, $i - $open), $h);
        $calls[$name] = array_values(array_unique($h[1]));
    }
    $handlers = array_map(fn ($r) => $r['action'], laravelCoreRoutes());
    $expected = [];   // handler => bucket
    foreach (\FluxFiles\Http\RouteManifest::all() as $route) {
        if ($route->bucket === null || !$route->servedBy('laravel')) {
            continue;
        }
        $k = $route->method . ' ' . $route->path;
        assertTrue(isset($handlers[$k]), "no handler found for {$k}");
        $expected[$handlers[$k]] = $route->bucket;
    }
    // A handler may delegate one level (notifyTest → notify($request, 'test'), which checks
    // the bucket only for 'test'): it passes if it, or a helper it calls, checks its bucket.
    foreach ($expected as $handler => $bucket) {
        $where = array_merge([$handler], $calls[$handler] ?? []);
        $hit = false;
        foreach ($where as $fn) {
            $hit = $hit || in_array($bucket, $called[$fn] ?? [], true);
        }
        assertTrue($hit, "{$handler} does not check the '{$bucket}' bucket the manifest gives its route");
    }
    // And nothing else checks one: every bucket check sits in the handler of a route with that
    // bucket, or in a helper such a handler calls.
    $aheadHandlers = array_map(static fn ($op) => \FluxFiles\Laravel\Http\RouteTable::HANDLERS[$op] ?? '', laravelAheadOps());
    foreach ($called as $fn => $buckets) {
        if (in_array($fn, $aheadHandlers, true)) {
            continue;   // ahead of the manifest: its route is not served yet
        }
        foreach ($buckets as $bucket) {
            $owners = array_keys(array_filter($expected, fn ($b, $h) => $b === $bucket && ($h === $fn || in_array($fn, $calls[$h] ?? [], true)), ARRAY_FILTER_USE_BOTH));
            assertTrue($owners !== [], "{$fn}() checks the '{$bucket}' bucket, but no route the manifest gives that bucket is handled there");
        }
    }
});

test('public share/intake routes dispatch through PublicRoutes (no legacy PublicLinks.php)', function () {
    $src = (string) file_get_contents(__DIR__ . '/../src/Http/Controllers/FluxFilesController.php');
    assertTrue(!str_contains($src, 'PublicLinks.php'), 'no PublicLinks.php include');
    assertTrue(!str_contains($src, 'handleSharePublic') && !str_contains($src, 'handleIntakePublic'), 'no legacy handlers');
    assertTrue(str_contains($src, 'PublicRoutes::dispatch(') && str_contains($src, 'new \FluxFiles\PublicContext('), 'dispatches via PublicRoutes/PublicContext');
    foreach (['RetentionProviderInterface', 'FixityProviderInterface', 'AuditVerifierInterface'] as $i) {
        // The released provider interfaces gate the level-1 path (legacyInterface:), the verifier is an instanceof.
        assertTrue(str_contains($src, 'instanceof \FluxFiles\\' . $i) || str_contains($src, 'legacyInterface: \FluxFiles\\' . $i . '::class'), "dispatches to {$i}");
    }
    $routes = laravelCoreRoutes();
    assertTrue(isset($routes['GET /api/fm/share/page'], $routes['GET /api/fm/intake/page']), 'page routes registered');
});

test('every proxy route maps to an existing controller method', function () {
    // The host's own literal routes in the provider, plus every core route RouteTable registers.
    $provSrc  = (string) file_get_contents(__DIR__ . '/../src/FluxFilesServiceProvider.php');
    $ctrlSrc  = (string) file_get_contents(__DIR__ . '/../src/Http/Controllers/FluxFilesController.php');
    preg_match_all("#FluxFilesController::class,\\s*'([a-zA-Z0-9_]+)'#", $provSrc, $m);
    assertTrue(count($m[1]) >= 6, 'found the host routes (token, sdkJs, publicIndex, asset, the two pages)');
    $missing = [];
    foreach (array_unique(array_merge($m[1], array_column(laravelCoreRoutes(), 'action'))) as $method) {
        if (!preg_match('#function\s+' . preg_quote($method, '#') . '\s*\(#', $ctrlSrc)) {
            $missing[] = $method;
        }
    }
    assertTrue($missing === [], 'routes reference missing controller methods: ' . implode(', ', $missing));
});

// Session-expiry recovery: the embedded UI must be able to re-mint a JWT from
// the Laravel session (NOT the expired JWT) so "Try again" works without a full
// page reload. Three pieces must line up: the controller method, a session-auth
// token route in the ServiceProvider, and the blade wiring onTokenRefresh.
test('token-refresh recovery wiring is present (controller + route + blade)', function () {
    $ctrlSrc  = (string) file_get_contents(__DIR__ . '/../src/Http/Controllers/FluxFilesController.php');
    $provSrc  = (string) file_get_contents(__DIR__ . '/../src/FluxFilesServiceProvider.php');
    $bladeSrc = (string) file_get_contents(__DIR__ . '/../src/Views/components/fluxfiles.blade.php');

    assertTrue(preg_match('#function\s+token\s*\(#', $ctrlSrc) === 1, 'controller has token() method');
    // The refresh route must be registered with the bare middleware (session),
    // NOT the FluxFilesAuth JWT class — the JWT is expired at refresh time.
    assertTrue(strpos($provSrc, "'token', [FluxFilesController::class, 'token']") !== false, 'ServiceProvider registers GET token route');
    assertTrue(strpos($bladeSrc, 'onTokenRefresh') !== false, 'blade wires onTokenRefresh');
    assertTrue(strpos($bladeSrc, '$tokenUrl') !== false, 'blade fetches the token-refresh URL');
});

test('BYOB disks register for every route, and file text is read untrimmed', function () {
    $ctrl = (string) file_get_contents(__DIR__ . '/../src/Http/Controllers/FluxFilesController.php');
    preg_match('/private function claims\(.*?\n    }\n/s', $ctrl, $claims);
    assertTrue(str_contains($claims[0] ?? '', 'registerByobDisk'), 'claims() registers BYOB disks (search, quota, usage never build a FileManager)');
    preg_match('/public function putContent\(.*?\n    }\n/s', $ctrl, $put);
    assertTrue(str_contains($put[0] ?? '', '$this->rawContent($request)'), 'putContent bypasses TrimStrings');
    assertTrue(str_contains($ctrl, '$request->getContent()'), 'rawContent reads the raw body');
    assertTrue(str_contains((string) file_get_contents(__DIR__ . '/../src/FluxFilesServiceProvider.php'), 'SsrfGuard::setAllowHosts('), 'the provider applies FLUXFILES_SSRF_ALLOW_HOSTS');
    // Actually called, so the adapter-core floor guard fails if composer.json allows a core without it.
    \FluxFiles\SsrfGuard::setAllowHosts('Sftp.Example:22');
    assertEqual(['sftp.example:22'], \FluxFiles\SsrfGuard::$allowHosts, 'parsed');
    \FluxFiles\SsrfGuard::setAllowHosts('');
});

test('allow_versioning (+ its tuning claims) forwards in proxy mode', function () use ($secret) {
    $mgr = new FluxFilesManager();
    $overrides = [
        'allow_versioning'  => true,
        'versioning_max'    => 5,
        'versioning_max_mb' => 50,
    ];

    // Versioning now has routes in both modes (proxy: versions()/versionsRestore()
    // + the version-keeper hook wired in fileManager()), so the gate + its tuning
    // claims forward unconditionally — proxy mode (default) included.
    $p = \FluxFiles\JwtCompat::decode($mgr->token(7, $overrides), $secret);
    assertEqual(true, ($p->allow_versioning ?? false), 'versioning gate forwarded in proxy mode');
    assertEqual(5, $p->versioning_max ?? 0, 'versioning_max forwarded in proxy mode');
    assertEqual(50, $p->versioning_max_mb ?? 0, 'versioning_max_mb forwarded in proxy mode');
});

test('allow_audit_export (+ audit_retention_days) forwards in proxy mode', function () use ($secret) {
    $mgr = new FluxFilesManager();
    $overrides = [
        'allow_audit_export'   => true,
        'audit_retention_days' => 365,
    ];

    // Audit export/purge now has routes in both modes (proxy: auditExport()/
    // auditPurge(); standalone: index.php), so the gate + its tuning claim
    // forward unconditionally — proxy mode (default) included.
    $p = \FluxFiles\JwtCompat::decode($mgr->token(7, $overrides), $secret);
    assertEqual(true, ($p->allow_audit_export ?? false), 'audit-export gate forwarded in proxy mode');
    assertEqual(365, $p->audit_retention_days ?? 0, 'audit_retention_days forwarded in proxy mode');
});

test('audit_reads forwards in proxy mode', function () use ($secret) {
    $p = \FluxFiles\JwtCompat::decode((new FluxFilesManager())->token(7, ['audit_reads' => true]), $secret);
    assertEqual(true, $p->audit_reads ?? null, 'audit_reads forwarded');
});

test('audit: the proxy routes success/denial auditing through core AuditPolicy, with no copy of its tables', function () {
    $src = (string) file_get_contents(__DIR__ . '/../src/Http/Controllers/FluxFilesController.php');
    foreach (['AuditPolicy::successEntry(', 'AuditPolicy::recordRefusedWrite(', 'AuditPolicy::recordDenied(', 'FileManagerFactory::webhookDispatcher('] as $needle) {
        assertTrue(strpos($src, $needle) !== false, "uses {$needle}");
    }
    foreach (['function auditKey(', 'function auditDenied(', 'function auditRefusedWrite(', 'function dispatchWebhook(', 'function logAudit(',
              "'virus_detected'    =>", "'presign_post'", "\$module . '_create'", "'c2pa_verify'", "'webhook_test'"] as $gone) {
        assertTrue(strpos($src, $gone) === false, "no hand-written copy: {$gone}");
    }
    foreach (["'zip_download'", "'content_read'", "'disk_doctor'", "'stream_read'" ] as $kept) {
        // stream_read now lives in MediaEndpoint; the other three are read/GET-side entries core also writes by hand.
        if ($kept === "'stream_read'") { continue; }
        assertTrue(strpos($src, $kept) !== false, "still logs {$kept}");
    }
});

test('allow_ai_vision forwards in proxy mode', function () use ($secret) {
    $mgr = new FluxFilesManager();

    // AI Vision now has a route in both modes (proxy: aiVision(); standalone:
    // index.php), so the gate forwards unconditionally — proxy mode (default)
    // included. Previously this was standalone-only.
    $p = \FluxFiles\JwtCompat::decode($mgr->token(7, ['allow_ai_vision' => true]), $secret);
    assertEqual(true, ($p->allow_ai_vision ?? false), 'ai-vision gate forwarded in proxy mode');
});

test('allow_dlp_scan (+ its 4 tuning claims) forwards in proxy mode', function () use ($secret) {
    $mgr = new FluxFilesManager();
    $overrides = [
        'allow_dlp_scan'      => true,
        'dlp_entity_types'    => ['US_SSN', 'CREDIT_CARD'],
        'dlp_scan_extensions' => ['txt', 'csv'],
        'dlp_max_scan_kb'     => 512,
        'dlp_min_score'       => 0.8,
    ];

    // DLP now has full proxy parity (fileManager()'s setDlpScanner() wiring + the
    // chunk-route 409 checks), so the gate + its tuning claims forward
    // unconditionally — proxy mode (default) included, matching
    // allow_versioning/allow_audit_export above. This regression-tests the exact
    // gap the webhooks/auto_optimize/ai_auto_tag history warns about: a claim that
    // decodes fine but whose hook was never wired in the proxy.
    $p = \FluxFiles\JwtCompat::decode($mgr->token(7, $overrides), $secret);
    assertEqual(true, ($p->allow_dlp_scan ?? false), 'dlp gate forwarded in proxy mode');
    assertEqual(['US_SSN', 'CREDIT_CARD'], (array) ($p->dlp_entity_types ?? []), 'dlp_entity_types forwarded');
    assertEqual(['txt', 'csv'], (array) ($p->dlp_scan_extensions ?? []), 'dlp_scan_extensions forwarded');
    assertEqual(512, $p->dlp_max_scan_kb ?? 0, 'dlp_max_scan_kb forwarded');
    assertEqual(0.8, $p->dlp_min_score ?? 0, 'dlp_min_score forwarded');

    // …but the enterprise edition preset must NOT turn it on: DLP is fail-closed.
    $ent = \FluxFiles\JwtCompat::decode($mgr->token(8, ['edition' => 'enterprise']), $secret);
    assertEqual(null, $ent->allow_dlp_scan ?? null, 'enterprise edition preset leaves allow_dlp_scan off (fail-closed)');
    assertEqual(null, $ent->allow_virus_scan ?? null, 'enterprise edition preset leaves allow_virus_scan off (fail-closed)');
});

test('allow_legal_hold forwards in proxy mode', function () use ($secret) {
    $mgr = new FluxFilesManager();

    // Legal hold has full proxy parity (FluxFilesController's hold()/
    // holdRelease()/holdList()/holdStatus()), so the gate forwards
    // unconditionally — proxy mode (default) included, matching
    // allow_versioning/allow_audit_export/allow_dlp_scan above. Enforcement
    // itself needs no claim at all — it is wired inside core's FileManager
    // and inherited automatically since the proxy builds the same class.
    $p = \FluxFiles\JwtCompat::decode($mgr->token(7, ['allow_legal_hold' => true]), $secret);
    assertEqual(true, ($p->allow_legal_hold ?? false), 'legal-hold gate forwarded in proxy mode');

    // …including via the enterprise edition preset.
    $ent = \FluxFiles\JwtCompat::decode($mgr->token(8, ['edition' => 'enterprise']), $secret);
    assertEqual(true, $ent->allow_legal_hold ?? null, 'enterprise edition preset lights up allow_legal_hold');
});

test('the 4 legal-hold routes exist and only place/release/list are module-gated (status is free/core)', function () {
    // Mirrors the DLP inert-claims regression check above: assert the actual
    // wiring is present, not just that the claim decodes.
    $ctrlSrc = (string) file_get_contents(__DIR__ . '/../src/Http/Controllers/FluxFilesController.php');
    assertTrue(strpos($ctrlSrc, "moduleCall(\$claims, 'legal-hold'") !== false, 'hold()/holdRelease()/holdList() resolve the legal-hold module gate');
    assertTrue(strpos($ctrlSrc, 'function holdStatus(') !== false, 'holdStatus() exists');
    assertTrue(strpos($ctrlSrc, 'function hold(') !== false, 'hold() exists');
    assertTrue(strpos($ctrlSrc, 'function holdRelease(') !== false, 'holdRelease() exists');
    assertTrue(strpos($ctrlSrc, 'function holdList(') !== false, 'holdList() exists');

    $routes = array_map(fn ($r) => $r['action'], laravelCoreRoutes());
    assertEqual('holdStatus', $routes['GET /api/fm/hold/status'] ?? null, 'GET hold/status route registered');
    assertEqual('hold', $routes['POST /api/fm/hold'] ?? null, 'POST hold route registered');
    assertEqual('holdRelease', $routes['POST /api/fm/hold/release'] ?? null, 'POST hold/release route registered');
    assertEqual('holdList', $routes['GET /api/fm/hold/list'] ?? null, 'GET hold/list route registered');
});

test('compliance/scorecard route exists, maps to complianceScorecard(), and is gated by audit perm only (free/core, no module/license gate)', function () {
    // The scorecard is intentionally the OPPOSITE gating shape from every paid
    // module above (share/versioning/legal-hold/audit-export all call
    // ModuleRegistry::require()) — it's free/core, so a copy-paste of that
    // pattern onto this route would be a real regression (locking a free
    // dashboard behind a license check it was explicitly designed not to need).
    $ctrlSrc = (string) file_get_contents(__DIR__ . '/../src/Http/Controllers/FluxFilesController.php');
    assertTrue(strpos($ctrlSrc, 'function complianceScorecard(') !== false, 'complianceScorecard() exists');
    $body = substr($ctrlSrc, strpos($ctrlSrc, 'function complianceScorecard('));
    $body = substr($body, 0, strpos($body, "\n    }\n") ?: strlen($body));
    assertTrue(strpos($body, "hasPerm('audit')") !== false, 'complianceScorecard() gates on the audit perm');
    assertTrue(strpos($body, 'ComplianceScorecard::build(') !== false, 'complianceScorecard() calls the shared ComplianceScorecard::build()');
    assertTrue(strpos($body, 'ModuleRegistry::require(') === false, 'complianceScorecard() must NOT have a module/license gate — it is free/core');

    assertEqual('complianceScorecard', laravelCoreRoutes()['GET /api/fm/compliance/scorecard']['action'] ?? null, 'GET compliance/scorecard route registered');
});

test('fileManager() wires every hook through the shared core factory (the inert-claims regression)', function () {
    $ctrlSrc = (string) file_get_contents(__DIR__ . '/../src/Http/Controllers/FluxFilesController.php');
    assertTrue(strpos($ctrlSrc, 'FileManagerFactory::wire(') !== false, 'fileManager() delegates to FileManagerFactory::wire()');
    foreach (['setDlpScanner(', 'setVirusScanner(', 'setVersionMover(', 'setStreamSecret('] as $own) {
        assertTrue(strpos($ctrlSrc, $own) === false, "the adapter no longer wires {$own} itself");
    }
    // The chunk handlers + presign(PUT) still refuse with 409 while a scan claim is on.
    assertEqual(5, substr_count($ctrlSrc, "'dlp_unscannable'"), 'the 4 chunk handlers AND presign(PUT) each check dlp_unscannable');
    assertEqual(5, substr_count($ctrlSrc, "'virus_unscannable'"), 'and the same 5 sites for virus_unscannable');
});

test('gated media stream/img is the shared MediaEndpoint and exits after it (no Laravel default Response)', function () {
    $ctrlSrc = (string) file_get_contents(__DIR__ . '/../src/Http/Controllers/FluxFilesController.php');
    assertTrue(strpos($ctrlSrc, 'new \\FluxFiles\\MediaEndpoint(') !== false, 'builds core MediaEndpoint');
    assertTrue(strpos($ctrlSrc, '->stream($request->query()') !== false && strpos($ctrlSrc, '->image($request->query()') !== false, 'both routes delegate');
    // The old hand-ported copies are gone.
    foreach (['StreamToken::verify(', 'ImageToken::verify(', 'function serveBytes', 'function snapQuality', 'function xaccelUri', 'function mediaRateLimit'] as $gone) {
        assertTrue(strpos($ctrlSrc, $gone) === false, "port removed: {$gone}");
    }
    // A void action lets Laravel's kernel send its own Response over the raw headers -> must exit.
    foreach (['stream', 'img'] as $m) {
        $start = strpos($ctrlSrc, "public function {$m}(");
        $body = substr($ctrlSrc, $start, strpos($ctrlSrc, "\n    }\n", $start) - $start);
        assertTrue(strpos($body, 'exit;') !== false, "{$m}() exits");
        assertTrue(!preg_match('/\breturn;/', $body), "{$m}() has no bare return");
    }
    $cfg = require __DIR__ . '/../config/fluxfiles.php';
    assertTrue(array_key_exists('private', $cfg['disks']['local']), "local disk config has a 'private' key");
});

test('controller branches metadata backend on fluxfiles.storage_backend', function () {
    // db mode = 4-table SQL backend (fluxfiles_*), added alongside core's own
    // DB storage backend (core-v0.2.79) — see LaravelDbMetadataHandler.
    $ctrlSrc = (string) file_get_contents(__DIR__ . '/../src/Http/Controllers/FluxFilesController.php');
    assertTrue(strpos($ctrlSrc, "config('fluxfiles.storage_backend') === 'db'") !== false, 'constructor checks storage_backend');
    assertTrue(strpos($ctrlSrc, 'LaravelDbMetadataHandler(') !== false, 'constructor can build LaravelDbMetadataHandler');
    assertTrue(strpos($ctrlSrc, "use FluxFiles\\Laravel\\LaravelDbMetadataHandler;") !== false, 'imports LaravelDbMetadataHandler');

    $cfg = require __DIR__ . '/../config/fluxfiles.php';
    assertTrue(array_key_exists('storage_backend', $cfg), "config has 'storage_backend'");
    assertTrue(array_key_exists('db_connection', $cfg), "config has 'db_connection'");
    assertEqual('json', $cfg['storage_backend'], 'storage_backend defaults to json');

    $provSrc = (string) file_get_contents(__DIR__ . '/../src/FluxFilesServiceProvider.php');
    assertTrue(strpos($provSrc, "'fluxfiles-migrations'") !== false, 'ServiceProvider publishes the migrations tag');
});

test('MigrateJsonToDbCommand is registered and exposes the expected signature', function () {
    $provSrc = (string) file_get_contents(__DIR__ . '/../src/FluxFilesServiceProvider.php');
    assertTrue(strpos($provSrc, 'Console\MigrateJsonToDbCommand::class') !== false, 'ServiceProvider registers MigrateJsonToDbCommand');

    $cmdSrc = (string) file_get_contents(__DIR__ . '/../src/Console/MigrateJsonToDbCommand.php');
    assertTrue(strpos($cmdSrc, "'fluxfiles:migrate-json-to-db") !== false, 'command signature is fluxfiles:migrate-json-to-db');
    assertTrue(strpos($cmdSrc, '--dry-run') !== false, 'command has --dry-run');
    assertTrue(strpos($cmdSrc, '--verify') !== false, 'command has --verify');
    assertTrue(strpos($cmdSrc, 'LaravelDbMetadataHandler(') !== false, 'command targets LaravelDbMetadataHandler');
});

test('optimize() gates on the allow_optimize claim directly, not ModuleRegistry (FREE/core, not a paid module)', function () {
    // 'optimize' was removed from ModuleRegistry::$map when Optimize moved to
    // free/core (core index.php's /api/fm/optimize route does a direct claim
    // check, not ModuleRegistry::require()). This adapter's manual-trigger route
    // regressed to the stale gate once — assert it mirrors the on-upload hook
    // in the same file (setUploadOptimizer's `if ($claims->autoOptimize ?? false)`
    // block) instead of the paid-module 3-layer gate.
    $ctrlSrc = (string) file_get_contents(__DIR__ . '/../src/Http/Controllers/FluxFilesController.php');

    $start = strpos($ctrlSrc, 'function optimize(');
    assertTrue($start !== false, 'optimize() method exists');
    $end = strpos($ctrlSrc, "\n    public function ", $start + 1);
    $body = $end !== false ? substr($ctrlSrc, $start, $end - $start) : substr($ctrlSrc, $start);

    assertTrue(strpos($body, "ModuleRegistry::require('optimize'") === false, 'optimize() no longer calls ModuleRegistry::require for optimize');
    assertTrue(strpos($body, 'allowOptimize') !== false, 'optimize() checks the allowOptimize claim directly');
    assertTrue(strpos($body, "'optimize_forbidden'") !== false, 'optimize() throws optimize_forbidden when the claim is absent');
    assertTrue(strpos($body, 'new \\FluxFiles\\OptimizeModule()') !== false, 'optimize() instantiates OptimizeModule directly');
});

test('chunkComplete() wires preflight validation without deleting an existing object', function () {
    // Behavior is exercised by core's test-chunk-preflight and write-policy-parity.
    $ctrlSrc = (string) file_get_contents(__DIR__ . '/../src/Http/Controllers/FluxFilesController.php');
    $start = strpos($ctrlSrc, 'function chunkComplete(');
    assertTrue($start !== false, 'chunkComplete() method exists');
    $end = strpos($ctrlSrc, "\n    public function ", $start + 1);
    $body = $end !== false ? substr($ctrlSrc, $start, $end - $start) : substr($ctrlSrc, $start);
    assertTrue(strpos($body, 'fn(int $size) => $fm->validateChunkUpload($disk, $key, $size)') !== false, 'validates the measured parts before completion');
    assertTrue(strpos($body, 'deleteObject(') === false, 'must not delete a live key after a rejected upload');
    assertTrue(strpos($body, "\$claims->uploadCollision === 'overwrite'") !== false, 'passes the collision policy to conditional completion');
});

// ── licenseInfo() (LICENSE-EXPIRY-NOTIFICATIONS-DESIGN.md §5/§C) ────────────
// No HTTP route backs this method — FluxFilesController::license() requires a
// Claims object built from an authenticated request, which a scheduled Artisan
// command or a host app's own admin panel doesn't have. licenseInfo() is a direct
// in-process call instead, so the regression to guard is "does it actually return
// what calling the core LicenseManager directly would", not an HTTP contract.

test('licenseInfo() returns exactly what a direct \\FluxFiles\\LicenseManager::fromEnv()->info() call would', function () {
    $mgr = new FluxFilesManager();
    $expected = \FluxFiles\LicenseManager::fromEnv()->info();
    $actual = $mgr->licenseInfo();
    assertEqual($expected, $actual, 'licenseInfo() must mirror the direct core call, not reimplement or wrap it differently');
    assertEqual('free', $actual['edition'] ?? null, 'no FLUXFILES_LICENSE_KEY in this env -> free edition');
    foreach (['status', 'enforcement', 'modules', 'expires', 'days_left', 'updates_allowed'] as $key) {
        assertTrue(array_key_exists($key, $actual), "info() shape includes '{$key}'");
    }
});

test('licenseInfo() picks up FLUXFILES_LICENSE_KEY from the environment, still matching a direct call', function () {
    $prev = $_ENV['FLUXFILES_LICENSE_KEY'] ?? null;
    $_ENV['FLUXFILES_LICENSE_KEY'] = 'not-a-real-license-key';
    try {
        $mgr = new FluxFilesManager();
        assertEqual(\FluxFiles\LicenseManager::fromEnv()->info(), $mgr->licenseInfo(), 'still mirrors fromEnv()->info() once an env key is present');
    } finally {
        if ($prev === null) { unset($_ENV['FLUXFILES_LICENSE_KEY']); } else { $_ENV['FLUXFILES_LICENSE_KEY'] = $prev; }
    }
});

test('every successful write is audited + webhooked centrally, through AuditPolicy (not per-route)', function () {
    // Like core's index.php: ONE hook in ok(). A route can no longer forget to log
    // (legal-hold / audit-purge / version-restore / metadata-delete / ocr / chunk-lifecycle
    // each did, once, when every route called logAudit() by hand).
    $ctrlSrc = (string) file_get_contents(__DIR__ . '/../src/Http/Controllers/FluxFilesController.php');
    $ok = substr($ctrlSrc, strpos($ctrlSrc, 'private function ok('), 500);
    assertTrue(strpos($ok, 'recordWrite(') !== false, 'ok() records the write');
    assertEqual(0, preg_match('/\$this->(logAudit|dispatchWebhook)\(/', $ctrlSrc), 'no route logs or dispatches by hand');
    // The audit body reads the same sources as $request->input() (query, form, JSON), so a
    // delete sent as ?disk=…&path=… is not logged with a blank path.
    $rw = substr($ctrlSrc, (int) strpos($ctrlSrc, 'private function recordWrite('), 1800);
    assertTrue(strpos($rw, 'array_replace(') !== false && strpos($rw, '$request->query()') !== false, 'recordWrite audits query-string fields too');
    // Every mutating route in the route file resolves to a named action (not "unknown").
    $mutating = 0;
    foreach (array_keys(laravelCoreRoutes()) as $k) {
        [$method, $path] = explode(' ', $k, 2);
        if (!in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)
            || \FluxFiles\Http\RouteManifest::find($method, $path)->auth !== 'bearer') {
            continue; // share/unlock + intake/upload are the modules' own public posts, audited there
        }
        $mutating++;
        $route = substr($path, strlen('/api/fm/'));
        // The adapter-core floor guard runs this against older cores: there the notify
        // routes answer 501 module_update_required (no NotifyEndpoint), never a success.
        if (str_starts_with($route, 'notify/') && !class_exists(\FluxFiles\NotifyEndpoint::class)) {
            continue;
        }
        $action = \FluxFiles\AuditPolicy::resolveAction($path, $method);
        assertTrue($action !== 'unknown', "{$method} /{$route} maps to an audit action");
    }
    assertTrue($mutating >= 40, "found the mutating routes ({$mutating})");
});

// ══ 2026-10-23 adapter audit ══════════════════════════════════════════════
// Behavioural tests drive the real controller/middleware through the minimal
// Illuminate HTTP stubs in laravel-http-stubs.php (this smoke runs on core's
// autoload alone — CI never installs illuminate/* for it).
require_once __DIR__ . '/laravel-http-stubs.php';
require_once __DIR__ . '/../src/ClaimsResolver.php';
require_once __DIR__ . '/../src/Http/Middleware/FluxFilesAuth.php';
require_once __DIR__ . '/../src/AiTaggerFactory.php';
require_once __DIR__ . '/../src/Http/Controllers/FluxFilesController.php';

use FluxFiles\Laravel\Http\Controllers\FluxFilesController;
use FluxFiles\Laravel\Http\Middleware\FluxFilesAuth;
use Illuminate\Http\Request;

$ffTmp = sys_get_temp_dir() . '/ff_laravel_smoke_' . getmypid();
@mkdir($ffTmp . '/disk', 0775, true);
@mkdir($ffTmp . '/state', 0775, true);
$GLOBALS['LARAVEL_CONFIG'] += [
    'fluxfiles.storage_path'    => $ffTmp . '/state',
    'fluxfiles.storage_backend' => 'json',
    'fluxfiles.disks'           => ['local' => ['driver' => 'local', 'root' => $ffTmp . '/disk', 'url' => '/storage']],
    'fluxfiles.base_path'       => realpath(__DIR__ . '/../../core'),
    'fluxfiles.allowed_origins' => [],
];
register_shutdown_function(static function () use ($ffTmp) {
    exec('rm -rf ' . escapeshellarg($ffTmp));
});

/** Run $fn with config keys temporarily overridden; resets the manager singleton too. */
function withConfig(array $over, callable $fn)
{
    $prev = $GLOBALS['LARAVEL_CONFIG'];
    $GLOBALS['LARAVEL_CONFIG'] = array_replace($prev, $over);
    unset($GLOBALS['LARAVEL_MANAGER']);
    try {
        return $fn();
    } finally {
        $GLOBALS['LARAVEL_CONFIG'] = $prev;
        unset($GLOBALS['LARAVEL_MANAGER']);
    }
}

/** A fresh rate-limit state, so one test's buckets never leak into the next. */
function freshController(): FluxFilesController
{
    @unlink($GLOBALS['LARAVEL_CONFIG']['fluxfiles.storage_path'] . '/rate_limit.json');
    return new FluxFilesController();
}

function bearer(array $overrides, string $user = 'u1'): array
{
    return ['Authorization' => 'Bearer ' . (new FluxFilesManager())->token($user, $overrides)];
}

/** @return array<string,mixed> */
function decodeJwt(string $token): array
{
    return (array) \FluxFiles\JwtCompat::decode($token, $GLOBALS['LARAVEL_CONFIG']['fluxfiles.secret']);
}

final class SmokeTenantResolver implements \FluxFiles\Laravel\ClaimsResolver
{
    public function resolve(\Illuminate\Contracts\Auth\Authenticatable $user): array
    {
        return ['perms' => ['read'], 'prefix' => 'tenants/' . $user->getAuthIdentifier(), 'claims' => ['show_hidden' => false]];
    }
}

// ── A-N2: unknown role / edition ───────────────────────────────────────────
test('A-N2: an unknown/typo role or edition throws instead of failing open to the defaults', function () {
    $mgr = new FluxFilesManager();
    foreach ([['role' => 'viewr'], ['edition' => 'enterprize']] as $bad) {
        try {
            $mgr->token('u', $bad);
            throw new \RuntimeException('should throw for ' . json_encode($bad));
        } catch (\InvalidArgumentException $e) {
            assertTrue(stripos($e->getMessage(), 'unknown') !== false, 'names the problem');
        }
    }
    try {
        $mgr->tokenWithByob('u', [], ['role' => 'root']);
        throw new \RuntimeException('BYOB builder should throw too');
    } catch (\InvalidArgumentException $e) {
    }
    // Valid names (any case), empty, and edition "free" (a no-op preset) still mint.
    $p = decodeJwt($mgr->token('u', ['role' => 'Viewer', 'edition' => 'free']));
    assertEqual(['read'], (array) $p['perms'], 'case-insensitive role still applies');
    decodeJwt($mgr->token('u', ['role' => '', 'edition' => '']));
});

// ── A-H3: per-user claims resolver ─────────────────────────────────────────
test('A-H3: tokenForUser() applies the configured resolver; explicit overrides win; claims maps merge', function () {
    $GLOBALS['LARAVEL_AUTH_USER'] = new StubUser(7);
    try {
        withConfig(['fluxfiles.claims_resolver' => SmokeTenantResolver::class], function () {
            $mgr = new FluxFilesManager();
            assertTrue($mgr->hasClaimsResolver(), 'class-string resolver detected');
            $p = decodeJwt($mgr->tokenForUser());
            assertEqual('tenants/7', $p['prefix'], 'resolver prefix applied (was the empty config default)');
            assertEqual(['read'], (array) $p['perms'], 'resolver perms applied (was rwd)');

            $p = decodeJwt($mgr->tokenForUser(['prefix' => 'tenants/7/album', 'claims' => ['allow_zip' => false]]));
            assertEqual('tenants/7/album', $p['prefix'], 'component/tag override wins over the resolver');
            assertEqual(false, $p['allow_zip'] ?? null, 'override claims map applied');
            assertEqual(false, $p['show_hidden'] ?? null, 'resolver claims map kept (merged, not replaced)');
        });
        // Runtime registration wins over config and survives config:cache.
        $mgr = new FluxFilesManager();
        assertTrue(!$mgr->hasClaimsResolver(), 'no resolver by default');
        $mgr->resolveClaimsUsing(fn ($u) => ['prefix' => 'rt/' . $u->getAuthIdentifier()]);
        assertEqual('rt/7', decodeJwt($mgr->tokenForUser())['prefix'], 'runtime resolver');
        $mgr->resolveClaimsUsing(fn ($u) => null);
        try {
            $mgr->tokenForUser();
            throw new \RuntimeException('a non-array resolver result must fail closed');
        } catch (\RuntimeException $e) {
            assertTrue(strpos($e->getMessage(), 'must return an array') !== false, 'fails closed: ' . $e->getMessage());
        }
        withConfig(['fluxfiles.claims_resolver' => 12345], function () {
            try {
                (new FluxFilesManager())->tokenForUser();
                throw new \RuntimeException('should throw');
            } catch (\RuntimeException $e) {
                assertTrue(strpos($e->getMessage(), 'claims_resolver must be') !== false, 'a misconfigured resolver is not "no resolver"');
            }
        });
    } finally {
        unset($GLOBALS['LARAVEL_AUTH_USER']);
    }
});

// ── GHSA regression: implicit tokens with NO resolver must refuse, not mint the defaults ──
test('implicit token paths refuse without a claims resolver (never the config defaults)', function () {
    $GLOBALS['LARAVEL_AUTH_USER'] = new StubUser(7);
    try {
        $mgr = new FluxFilesManager();
        assertTrue(!$mgr->hasClaimsResolver(), 'precondition: published default, no resolver');
        // Each of these minted perms [read,write] / prefix "" (full disk) before the fix.
        $paths = [
            'tokenForUser()'                => fn () => $mgr->tokenForUser(),
            'tokenForUser(overrides)'       => fn () => $mgr->tokenForUser(['claims' => ['allow_zip' => false]]),
            'tokenForResolvedUser(user)'    => fn () => $mgr->tokenForResolvedUser(new StubUser(7)),
            'tokenForResolvedUser(user,[])' => fn () => $mgr->tokenForResolvedUser(new StubUser(7), []),
            'tokenForResolvedUser(locale)'  => fn () => $mgr->tokenForResolvedUser(new StubUser(7), ['locale' => 'vi']),
            'tokenForResolvedUser(disks)'   => fn () => $mgr->tokenForResolvedUser(new StubUser(7), ['disks' => ['local']]),
            'tokenForResolvedUser(claims)'  => fn () => $mgr->tokenForResolvedUser(new StubUser(7), ['claims' => ['allow_zip' => false]]),
        ];
        foreach ($paths as $what => $fn) {
            try {
                $tok = $fn();
                throw new \LogicException("{$what}: minted a token without a resolver: " . json_encode(decodeJwt($tok)));
            } catch (\FluxFiles\Laravel\ClaimsResolverRequired $e) {
                assertTrue(strpos($e->getMessage(), 'claims_resolver') !== false, "{$what}: developer-facing message names claims_resolver");
            }
        }
        // The Blade-facing helper degrades to null (the view renders a safe message).
        assertEqual(null, $mgr->tokenForUserOrNull(), 'tokenForUserOrNull() is null without a resolver');
        // Explicit token() with explicit claims keeps working, as documented.
        $p = decodeJwt($mgr->token(new StubUser(7), ['prefix' => 'users/7', 'perms' => ['read']]));
        assertEqual('users/7', $p['prefix'], 'explicit token() unchanged');
        // With a resolver everything works as before.
        $mgr->resolveClaimsUsing(fn ($u) => ['prefix' => 'rt/' . $u->getAuthIdentifier()]);
        assertEqual('rt/7', decodeJwt($mgr->tokenForUserOrNull())['prefix'], 'resolver configured → token');
    } finally {
        unset($GLOBALS['LARAVEL_AUTH_USER']);
    }
});

test('refresh tickets minted before the fix (MAC label v1) no longer verify', function () {
    $mgr = new FluxFilesManager();
    $u = new StubUser(3);
    $key = hash_hmac('sha256', 'fluxfiles/laravel/refresh-ticket/v1', $GLOBALS['LARAVEL_CONFIG']['fluxfiles.secret'], true);
    $body = rtrim(strtr(base64_encode(json_encode(['sub' => '3', 'exp' => time() + 3600, 'o' => ['disks' => ['local']]])), '+/', '-_'), '=');
    $old = $body . '.' . rtrim(strtr(base64_encode(hash_hmac('sha256', $body, $key, true)), '+/', '-_'), '=');
    try {
        $mgr->verifyRefreshTicket($u, $old);
        throw new \LogicException('pre-fix ticket still verifies');
    } catch (\RuntimeException $e) {
    }
});

test('Blade component and @fluxfilesToken go through the refusing helper', function () {
    $blade = (string) file_get_contents(__DIR__ . '/../src/Views/components/fluxfiles.blade.php');
    assertTrue(strpos($blade, 'tokenForUserOrNull(') !== false, 'component uses the null-safe implicit helper');
    assertTrue(strpos($blade, '$token === null') !== false, 'component renders a safe message when refused');
    assertTrue(strpos($blade, 'tokenForUser(') === false, 'component no longer calls the throwing/raw helper directly');
    $prov = (string) file_get_contents(__DIR__ . '/../src/FluxFilesServiceProvider.php');
    assertTrue(strpos($prov, 'tokenForUserOrNull(') !== false, '@fluxfilesToken uses the null-safe helper');
});

test('upload 500 does not leak the exception message (SQLSTATE/host) to the client', function () use ($ffTmp) {
    $ctrl = freshController();
    $hdr = bearer(['perms' => ['read', 'write'], 'prefix' => 'leak', 'rate_write' => 50]);
    $file = new class {
        public function getClientOriginalName(): string { return 'a.txt'; }
        public function getMimeType(): string { throw new \RuntimeException('SQLSTATE[HY000] [2002] host=db.internal port=3306 dbname=prod'); }
        public function getRealPath(): string { return ''; }
        public function getError(): int { return 0; }
        public function getSize(): int { return 1; }
    };
    $prevLog = ini_set('error_log', $ffTmp . '/php-errors.log');
    $resp = $ctrl->upload(new Request('POST', ['disk' => 'local', 'path' => ''], $hdr, null, 'https://app.example.com', ['file' => $file], 'api/fm/upload'));
    ini_set('error_log', (string) $prevLog);
    $blob = json_encode($resp->getData());
    assertEqual(500, $resp->getStatusCode(), 'still a 500');
    foreach (['SQLSTATE', 'db.internal', '3306', 'prod'] as $needle) {
        assertTrue(strpos($blob, $needle) === false, "leaked {$needle}: {$blob}");
    }
    assertTrue(strpos((string) @file_get_contents($ffTmp . '/php-errors.log'), 'db.internal') !== false, 'detail is logged server-side');
    assertEqual('server_error', $resp->getData(true)['error_code'] ?? null, 'core-identical envelope: server_error');
    assertEqual('Internal server error', $resp->getData(true)['error'] ?? null, 'generic message');
    assertTrue(!array_key_exists('detail', $resp->getData(true)), 'no detail with debug off');

    // Debug on: the operator opted in to seeing the detail.
    $GLOBALS['LARAVEL_CONFIG']['app.debug'] = true;
    $ctrl = freshController();
    $prevLog = ini_set('error_log', $ffTmp . '/php-errors2.log');
    $resp = $ctrl->upload(new Request('POST', ['disk' => 'local', 'path' => ''], $hdr, null, 'https://app.example.com', ['file' => $file], 'api/fm/upload'));
    ini_set('error_log', (string) $prevLog);
    unset($GLOBALS['LARAVEL_CONFIG']['app.debug']);
    assertTrue(strpos((string) ($resp->getData(true)['detail'] ?? ''), 'SQLSTATE') !== false, 'detail present with debug on');
});

test('A-H3: refresh ticket round-trips the rendered overrides and is bound to the user', function () {
    $mgr = new FluxFilesManager();
    $alice = new StubUser(1);
    $ticket = $mgr->refreshTicket($alice, ['prefix' => 'a/', 'perms' => ['read']]);
    assertEqual(['prefix' => 'a/', 'perms' => ['read']], $mgr->verifyRefreshTicket($alice, $ticket), 'round trip');
    // The ticket is rendered into the page: its overrides (a webhook secret) must not be readable from it.
    $withSecret = $mgr->refreshTicket($alice, ['webhook_secret' => 'whsec-do-not-leak-0123456789']);
    $decoded = (string) base64_decode(strtr(explode('.', $withSecret)[0], '-_', '+/'), true);
    assertTrue(!str_contains($decoded, 'whsec-do-not-leak') && !str_contains($withSecret, 'whsec-do-not-leak'), 'secret sealed');
    assertEqual(['webhook_secret' => 'whsec-do-not-leak-0123456789'], $mgr->verifyRefreshTicket($alice, $withSecret), 'sealed round trip');
    foreach ([
        'other user' => fn () => $mgr->verifyRefreshTicket(new StubUser(2), $ticket),
        'tampered'   => fn () => $mgr->verifyRefreshTicket($alice, substr($ticket, 0, -2) . 'xx'),
        'forged'     => fn () => $mgr->verifyRefreshTicket($alice, rtrim(strtr(base64_encode('{"sub":"1","exp":9999999999,"o":{"perms":["read","write","delete"]}}'), '+/', '-_'), '=') . '.' . explode('.', $ticket)[1]),
        'malformed'  => fn () => $mgr->verifyRefreshTicket($alice, 'nope'),
        'expired'    => function () use ($mgr, $alice) {
            $key = new \ReflectionMethod($mgr, 'ticketKey');
            $body = rtrim(strtr(base64_encode('{"sub":"1","exp":' . (time() - 1) . ',"o":{}}'), '+/', '-_'), '=');
            $mac = rtrim(strtr(base64_encode(hash_hmac('sha256', $body, $key->invoke($mgr), true)), '+/', '-_'), '=');
            $mgr->verifyRefreshTicket($alice, $body . '.' . $mac);
        },
    ] as $what => $fn) {
        try {
            $fn();
            throw new \LogicException("{$what}: accepted");
        } catch (\RuntimeException $e) {
        }
    }
});

test('A-H3/A-N11: GET /token never mints the bare config defaults; no-store; Origin-checked', function () {
    $user = new StubUser(9);
    $call = function (array $headers = [], array $cfg = []) use ($user) {
        return withConfig($cfg, function () use ($headers, $user) {
            $resp = (new FluxFilesController())->token(new Request('GET', [], $headers, $user));
            return [$resp->getStatusCode(), $resp->getData(), $resp->headers];
        });
    };

    // No ticket, no resolver: refuse (used to be 200 + an unscoped rwd token).
    [$st, $body, $h] = $call();
    assertEqual(403, $st, 'no policy → refused');
    assertEqual('token_refresh_unconfigured', $body['error_code'] ?? null, 'error code');
    assertTrue(strpos($h['cache-control'] ?? '', 'no-store') !== false, 'no-store on errors too');

    // A ticket does not help without a resolver (pre-fix tickets carry arbitrary overrides).
    foreach ([['prefix' => 'tag/9', 'perms' => ['read']], ['disks' => ['local']], ['locale' => 'vi'], []] as $o) {
        [$st, $body] = $call(['X-FluxFiles-Refresh-Ticket' => (new FluxFilesManager())->refreshTicket($user, $o)]);
        assertEqual(403, $st, 'ticket ' . json_encode($o) . ' + no resolver → refused');
        assertTrue(!isset($body['data']['token']), 'no token in the body');
    }

    // With the component's ticket (and a resolver): the rendered overrides on top of it.
    $rcfg = ['fluxfiles.claims_resolver' => SmokeTenantResolver::class];
    $ticket = (new FluxFilesManager())->refreshTicket($user, ['prefix' => 'tag/9', 'perms' => ['read']]);
    [$st, $body, $h] = $call(['X-FluxFiles-Refresh-Ticket' => $ticket], $rcfg);
    assertEqual(200, $st, 'ticket refresh ok');
    $p = decodeJwt($body['data']['token']);
    assertEqual('tag/9', $p['prefix'], 'same prefix as the page');
    assertEqual(['read'], (array) $p['perms'], 'same perms as the page');
    assertTrue(strpos($h['cache-control'] ?? '', 'no-store') !== false, 'token response is no-store (A-N11)');

    // Someone else's ticket → refused.
    $foreign = (new FluxFilesManager())->refreshTicket(new StubUser(10), ['prefix' => '']);
    [$st] = $call(['X-FluxFiles-Refresh-Ticket' => $foreign], $rcfg);
    assertEqual(403, $st, "another user's ticket is refused");

    // Resolver configured: its policy.
    [$st, $body] = $call([], ['fluxfiles.claims_resolver' => SmokeTenantResolver::class]);
    assertEqual(200, $st, 'resolver refresh ok');
    assertEqual('tenants/9', decodeJwt($body['data']['token'])['prefix'], 'resolver prefix');

    // Cross-site caller (cookie-only route) → refused before minting.
    [$st, $body] = $call(['X-FluxFiles-Refresh-Ticket' => $ticket, 'Origin' => 'https://evil.example'], $rcfg);
    assertEqual(403, $st, 'cross-origin refresh refused');
    assertEqual('origin_denied', $body['error_code'] ?? null, 'origin_denied');
});

test('A-H3: FluxFilesAuth — no Bearer: writes refused, reads need a resolver + same site', function () {
    $user = new StubUser(5);
    $seen = null;
    $next = function ($req) use (&$seen) {
        $seen = $req;
        return response()->json(['data' => 'ok'], 200);
    };
    $run = function (Request $req, array $cfg = []) use ($next, &$seen) {
        $seen = null;
        return withConfig($cfg, fn () => (new FluxFilesAuth())->handle($req, $next));
    };
    $resolver = ['fluxfiles.claims_resolver' => SmokeTenantResolver::class];

    // Cookie-only POST: used to be auto-minted a full-power token → CSRF-able.
    $r = $run(new Request('POST', [], [], $user), $resolver);
    assertEqual(401, $r->getStatusCode(), 'state-changing request without Bearer refused');
    assertTrue($seen === null, 'controller never reached');

    // Cookie-only GET without a resolver: used to get the config defaults.
    $r = $run(new Request('GET', [], [], $user));
    assertEqual(401, $r->getStatusCode(), 'no resolver → no implicit token');

    // Cross-site GET (Origin or Sec-Fetch-Site) with a resolver → refused.
    assertEqual(403, $run(new Request('GET', [], ['Origin' => 'https://evil.example'], $user), $resolver)->getStatusCode(), 'foreign Origin');
    assertEqual(403, $run(new Request('GET', [], ['Sec-Fetch-Site' => 'cross-site'], $user), $resolver)->getStatusCode(), 'cross-site fetch');

    // Same-site GET with a resolver → resolver-scoped token injected.
    $r = $run(new Request('GET', [], ['Sec-Fetch-Site' => 'same-origin'], $user), $resolver);
    assertEqual(200, $r->getStatusCode(), 'same-site read allowed');
    assertEqual('tenants/5', decodeJwt((string) $seen->bearerToken())['prefix'], 'minted from the resolver, not the defaults');

    // A Bearer passes through untouched (any method; the JWT is the credential).
    $hdr = bearer(['perms' => ['read', 'write']]);
    $r = $run(new Request('POST', [], $hdr + ['Origin' => 'https://other.example'], $user));
    assertEqual(200, $r->getStatusCode(), 'Bearer request passes');
    assertEqual(substr($hdr['Authorization'], 7), $seen->bearerToken(), 'Bearer not replaced');

    // Pure origin decision: allow-listed origin + `none` (typed URL) pass.
    assertTrue(FluxFilesAuth::isSameSiteRequest('https://cms.example', '', 'https://app.example.com', ['https://cms.example']), 'allow-listed Origin');
    assertTrue(FluxFilesAuth::isSameSiteRequest('', 'none', 'https://app.example.com', []), 'typed URL');
    assertTrue(!FluxFilesAuth::isSameSiteRequest('', 'same-site', 'https://app.example.com', []), 'sibling subdomain is not same-origin');
});

test('A-H3: lang routes skip FluxFilesAuth (the UI fetches them without a Bearer); blade sends the ticket header', function () {
    $routes = laravelCoreRoutes();
    foreach (['GET /api/fm/lang', 'GET /api/fm/lang/{locale}'] as $k) {
        assertEqual(['auth', FluxFilesAuth::class], $routes[$k]['without'] ?? null, "{$k} drops auth + FluxFilesAuth");
    }
    $blade = (string) file_get_contents(__DIR__ . '/../src/Views/components/fluxfiles.blade.php');
    assertTrue(strpos($blade, "'X-FluxFiles-Refresh-Ticket': @json(\$refreshTicket)") !== false, 'default refresh hook sends the ticket');
    assertTrue(strpos($blade, 'refreshTicketForUser($overrides)') !== false, 'ticket carries the tag overrides');
});

// ── A-M3: audit (and webhook) keys are scoped ──────────────────────────────
test('A-M3: audit entries are logged under the scoped key, so the tenant sees its own', function () use ($ffTmp) {
    $secret = $GLOBALS['LARAVEL_CONFIG']['fluxfiles.secret'];
    $ctrl = freshController();
    $hdr = bearer(['prefix' => 'tenant-a', 'perms' => ['read', 'write', 'audit']], 't1');
    // A write whose body names the key RELATIVE to the tenant, and one already scoped (idempotent).
    $ctrl->mkdir(new Request('POST', ['disk' => 'local', 'path' => 'docs/a'], $hdr, null, 'https://app.example.com', [], 'api/fm/mkdir'));
    $ctrl->mkdir(new Request('POST', ['disk' => 'local', 'path' => 'tenant-a/docs/b'], $hdr, null, 'https://app.example.com', [], 'api/fm/mkdir'));
    $claims = \FluxFiles\JwtMiddleware::handle(substr($hdr['Authorization'], 7), $secret);
    $repoProp = new \ReflectionProperty($ctrl, 'metaRepo');
    $keys = array_column(array_filter($repoProp->getValue($ctrl)->readAudit('local'), fn ($r) => $r['action'] === 'mkdir' && $r['user_id'] === 't1'), 'file_key');
    assertTrue(in_array('tenant-a/docs/a', $keys, true), 'relative key scoped: ' . json_encode($keys));
    assertTrue(in_array('tenant-a/docs/b', $keys, true), 'scoped key not double-prefixed');
    $listed = (new \FluxFiles\AuditLogStorage($repoProp->getValue($ctrl), ['local']))->list(100, 0, null, $claims);
    $rows = $listed['entries'] ?? $listed['data'] ?? $listed;
    assertEqual(2, count(array_filter((array) $rows, fn ($r) => is_array($r) && ($r['action'] ?? '') === 'mkdir' && str_starts_with((string) ($r['file_key'] ?? ''), 'tenant-a/'))), "the tenant's own audit view shows both");
});

// ── A-N5: search results are tenant-relative ───────────────────────────────
test('A-N5: search/search-folders strip the tenant prefix from returned keys', function () {
    $ctrl = freshController();
    $repoProp = new \ReflectionProperty($ctrl, 'metaRepo');
    $repo = $repoProp->getValue($ctrl);
    @mkdir($GLOBALS['LARAVEL_CONFIG']['fluxfiles.disks']['local']['root'] . '/tenant-s/sub', 0775, true);
    file_put_contents($GLOBALS['LARAVEL_CONFIG']['fluxfiles.disks']['local']['root'] . '/tenant-s/report.pdf', 'x');
    $repo->save('local', 'tenant-s/report.pdf', ['title' => 'Quarterly', 'uploaded_by' => 'u1']);
    $repo->trackDir('local', 'tenant-s/sub');
    $hdr = bearer(['prefix' => 'tenant-s', 'perms' => ['read']]);

    $rows = $ctrl->search(new Request('GET', ['disk' => 'local', 'q' => 'Quarterly'], $hdr))->getData()['data'];
    assertEqual(['report.pdf'], array_column($rows, 'file_key'), 'file_key relative');
    $dirs = $ctrl->searchFolders(new Request('GET', ['disk' => 'local', 'q' => 'sub'], $hdr))->getData()['data'];
    assertEqual(['sub'], array_column($dirs, 'dir_key'), 'dir_key relative');
});

// ── A-N4: force_upload parsed as a boolean ─────────────────────────────────
test('A-N4: force_upload="false" is false (dedupe still applies)', function () use ($ffTmp) {
    $ctrl = freshController();
    $hdr = bearer(['perms' => ['read', 'write'], 'prefix' => 'up-t', 'dedupe_uploads' => true, 'rate_write' => 50]);
    $mk = function (string $name) use ($ffTmp) {
        $tmp = tempnam($ffTmp, 'up');
        file_put_contents($tmp, 'same-bytes-for-dedupe');
        return new class($tmp, $name) {
            public function __construct(private string $tmp, private string $name) {}
            public function getClientOriginalName(): string { return $this->name; }
            public function getMimeType(): string { return 'text/plain'; }
            public function getRealPath(): string { return $this->tmp; }
            public function getError(): int { return UPLOAD_ERR_OK; }
            public function getSize(): int { return (int) filesize($this->tmp); }
        };
    };
    $up = fn (string $name, array $extra) => $ctrl->upload(new Request('POST', ['disk' => 'local', 'path' => ''] + $extra, $hdr, null, 'https://app.example.com', ['file' => $mk($name)]))->getData();
    $first = $up('one.txt', []);
    assertTrue(empty($first['error']), 'first upload ok: ' . json_encode($first));
    $second = $up('two.txt', ['force_upload' => 'false']);
    assertEqual(true, $second['data']['duplicate'] ?? null, '"false" must not force past dedupe: ' . json_encode($second));
});

// ── A-M4: URL import — write perm before the fetch + its own bucket ────────
test('A-M4: import-url checks write before fetching and has its own bucket (import_rate_limit)', function () {
    $ctrl = freshController();
    $ro = $ctrl->importUrl(new Request('POST', ['url' => 'http://127.0.0.1/x', 'disk' => 'local'], bearer(['perms' => ['read'], 'allow_url_import' => true])));
    assertEqual(403, $ro->getStatusCode(), 'read-only token refused');
    assertEqual('permission_denied', $ro->getData()['error_code'] ?? null, 'refused on the perm, not by the importer');

    $ctrl = freshController();
    $hdr = bearer(['perms' => ['read', 'write'], 'allow_url_import' => true, 'import_rate_limit' => 1, 'rate_write' => 50]);
    $req = fn () => new Request('POST', ['url' => 'http://127.0.0.1/x', 'disk' => 'local'], $hdr);
    $ctrl->importUrl($req());
    $second = $ctrl->importUrl($req());
    assertEqual(429, $second->getStatusCode(), 'import bucket honours the import_rate_limit claim');
});

// ── A-M2 / A-N3: dedicated + write buckets ─────────────────────────────────
test('notify/test takes its own 5/min bucket on top of the write bucket, as core does', function () {
    $ctrl = freshController();
    $hdr = bearer(['perms' => ['read', 'write'], 'rate_write' => 1000], 'notify-rl');
    $codes = [];
    for ($i = 0; $i < 6; $i++) {
        try {
            $codes[] = $ctrl->notifyTest(new Request('POST', [], $hdr))->getStatusCode();
        } catch (\Error $e) {
            $codes[] = 0;   // past the limiter the smoke has no mailer to resolve; only 429 matters here
        }
    }
    assertTrue($codes[4] !== 429, 'the fifth test send is not limited (' . json_encode($codes) . ')');
    assertEqual(429, $codes[5], 'the sixth test send in a minute is limited (' . json_encode($codes) . ')');
});

test('A-M2: /usage and /duplicates take the tight usage_refresh bucket (2/min)', function () {
    foreach (['usage', 'duplicates'] as $route) {
        $ctrl = freshController();
        $hdr = bearer(['perms' => ['read'], 'rate_read' => 100]);
        $codes = [];
        for ($i = 0; $i < 3; $i++) {
            $codes[] = $ctrl->{$route}(new Request('GET', ['disk' => 'local'], $hdr))->getStatusCode();
        }
        assertEqual(429, $codes[2], "{$route}: third call in a minute is limited (" . json_encode($codes) . ')');
        assertTrue($codes[0] !== 429, "{$route}: first call not limited");
    }
});

test('A-N3: presign PUT/POST and c2pa verify count against the WRITE bucket', function () {
    $hdr = bearer(['perms' => ['read', 'write'], 'rate_read' => 100, 'rate_write' => 1]);
    $ctrl = freshController();
    $put = fn () => $ctrl->presign(new Request('POST', ['disk' => 'local', 'path' => 'a.txt', 'method' => 'PUT', 'ttl' => 60], $hdr))->getStatusCode();
    $put();
    assertEqual(429, $put(), 'second upload presign hits rate_write=1');

    $ctrl = freshController();
    $get = fn () => $ctrl->presign(new Request('POST', ['disk' => 'local', 'path' => 'a.txt', 'method' => 'GET', 'ttl' => 60], $hdr))->getStatusCode();
    $get();
    assertTrue($get() !== 429, 'a download presign stays on the read bucket');

    $ctrl = freshController();
    $c2pa = fn () => $ctrl->c2pa(new Request('POST', ['disk' => 'local', 'path' => 'a.jpg'], $hdr))->getStatusCode();
    $c2pa();
    assertEqual(429, $c2pa(), 'c2pa verify is a write (POST), as in core');
});

// ── A-M1 (retired): the proxy /img used to 415 a watermark scope; it now overlays ──
test('A-M1: /img composites the overlay watermark for a watermarked token instead of refusing it', function () use ($ffTmp) {
    $root = $GLOBALS['LARAVEL_CONFIG']['fluxfiles.disks']['local']['root'];
    $png = $root . '/wm.png';
    $im = imagecreatetruecolor(200, 120);
    imagefill($im, 0, 0, imagecolorallocate($im, 40, 40, 40));
    imagepng($im, $png);
    $secretKey = $GLOBALS['LARAVEL_CONFIG']['fluxfiles.secret'];
    // Mint exactly as the adapter does: watermark_enabled forwarded -> the scope carries `wm`.
    $claims = \FluxFiles\JwtMiddleware::handle((new FluxFilesManager())->token('u1', [
        'watermark_enabled' => true, 'watermark_type' => 'text', 'watermark_text' => 'CONFIDENTIAL',
    ]), $secretKey);
    assertTrue($claims->watermark !== null, 'the minted token carries the watermark claim');
    $mint = static fn (?array $wm) => \FluxFiles\ImageToken::mint('local', 'wm.png', 'u1', 300, $secretKey, 2000, 80, $wm, false);
    // img() emits raw bytes and exit()s, so run it in a child process.
    $run = function (string $token) use ($ffTmp): string {
        $script = $ffTmp . '/img-child.php';
        file_put_contents($script, '<?php
            $GLOBALS["LARAVEL_CONFIG"] = ' . var_export($GLOBALS['LARAVEL_CONFIG'], true) . ';
            function config($k, $d = null) { return $GLOBALS["LARAVEL_CONFIG"][$k] ?? $d; }
            function env($k, $d = null) { return $d; }
            function storage_path($p = "") { return "/app/storage/" . $p; }
            require ' . var_export(getenv('FLUXFILES_CORE_AUTOLOAD') ?: __DIR__ . '/../../core/vendor/autoload.php', true) . ';
            require ' . var_export(__DIR__ . '/laravel-http-stubs.php', true) . ';
            require ' . var_export(__DIR__ . '/../src/LocalDisk.php', true) . ';
            require ' . var_export(__DIR__ . '/../src/Http/Controllers/FluxFilesController.php', true) . ';
            (new FluxFiles\Laravel\Http\Controllers\FluxFilesController())->img(
                new Illuminate\Http\Request("GET", ["token" => ' . var_export($token, true) . ', "format" => "webp", "width" => 100], ["Accept" => "image/webp"])
            );');
        return (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' 2>&1');
    };
    $wmOut = $run($mint(['enabled' => true, 'type' => 'text', 'text' => 'CONFIDENTIAL']));
    assertTrue(strpos($wmOut, 'Watermarked previews are not available') === false, '415 branch is gone');
    assertTrue(substr($wmOut, 0, 4) === 'RIFF' && substr($wmOut, 8, 4) === 'WEBP', 'an image is served, got (hex): ' . bin2hex(substr($wmOut, 0, 24)));
    $plainOut = $run($mint(null));
    assertTrue(substr($plainOut, 0, 4) === 'RIFF', 'control: unwatermarked token also served');
    assertTrue($wmOut !== $plainOut, 'the watermarked bytes differ from the plain transform (the overlay was composited)');
});

// ── A-N6: UI page headers ──────────────────────────────────────────────────
test('A-N6: /public/index.html sends Referrer-Policy no-referrer and frame-ancestors', function () {
    $h = withConfig(['fluxfiles.allowed_origins' => ['https://cms.example']], fn () => (new FluxFilesController())->publicIndex()->headers);
    assertEqual('no-referrer', $h['referrer-policy'] ?? null, 'Referrer-Policy');
    assertEqual("base-uri 'none'; form-action 'self'; frame-ancestors 'self' https://cms.example", $h['content-security-policy'] ?? null, 'falls back to allowed_origins, plus the base-uri/form-action hardening');
    $h = withConfig(['fluxfiles.frame_ancestors' => "'self' https://a.example"], fn () => (new FluxFilesController())->publicIndex()->headers);
    assertEqual("base-uri 'none'; form-action 'self'; frame-ancestors 'self' https://a.example", $h['content-security-policy'] ?? null, 'explicit list wins');
    $h = withConfig(['fluxfiles.frame_ancestors' => "x; script-src *"], fn () => (new FluxFilesController())->publicIndex()->headers);
    assertEqual("base-uri 'none'; form-action 'self'", $h['content-security-policy'] ?? null, 'an unsafe frame-ancestors value is not emitted; the hardening stays');
});

// ── B2: version purger/mover independent of the acting token's claim ──────
test('B2: version purger + mover are wired whenever versioning is installed+licensed (shared factory); only the keeper is claim-gated', function () {
    $src = (string) file_get_contents(__DIR__ . '/../../core/api/FileManagerFactory.php');
    // The module class comes from the registry (ModuleRegistry::classFor()); the outer
    // gate is "resolved (installed) + licensed" only. wire() and wireForPublic() share
    // wireVersioning(), which sits right before wireScanners(). Behaviour: core
    // test-module-host.php.
    assertEqual(2, substr_count($src, 'self::wireVersioning('), 'wire() and wireForPublic() both wire versioning');
    assertEqual(2, substr_count($src, 'self::wireScanners('), 'wire() and wireForPublic() both wire the scanners');
    $start = strpos($src, "ModuleRegistry::classFor('versioning')");
    assertTrue($start !== false, 'versioning resolved through the registry');
    $end = strpos($src, 'function wireScanners(', $start);
    assertTrue($end !== false, 'end marker (wireScanners) found after the versioning block');
    $block = substr($src, $start, $end - $start);
    $cond = substr($block, 0, strpos($block, '{'));
    assertTrue(strpos($cond, "licensed('versioning')") !== false, 'outer gate is installed+licensed only');
    assertTrue(strpos($cond, 'allowVersioning') === false, 'outer condition does not test the claim');
    $keeperGate = strpos($block, 'if ($claims->allowVersioning) {');
    assertTrue($keeperGate !== false && strpos($block, 'setVersionKeeper(') > $keeperGate, 'keeper stays claim-gated');
    $keeperEnd = strpos($block, '}', strpos($block, '});', $keeperGate) + 3);
    assertTrue(strpos($block, 'setVersionPurger(') > $keeperEnd, 'purger is outside the claim gate');
    assertTrue(strpos($block, 'setVersionMover(') > $keeperEnd, 'mover is outside the claim gate');
});

// ── N3: audit purge gets the repository the controller already has ─────────
test('N3: auditPurge passes the MetadataRepositoryInterface (works in DB mode), nothing assumes StorageMetadataHandler', function () {
    $src = (string) file_get_contents(__DIR__ . '/../src/Http/Controllers/FluxFilesController.php');
    assertTrue(strpos($src, '$m->purge($this->metaRepo, $claims, $disk, $before)') !== false, 'purge() gets $this->metaRepo');
    $prop = new \ReflectionProperty(FluxFilesController::class, 'metaRepo');
    assertEqual(\FluxFiles\MetadataRepositoryInterface::class, (string) $prop->getType(), 'typed as the interface');
    assertEqual(1, substr_count($src, 'new StorageMetadataHandler('), 'StorageMetadataHandler only built as the json backend');
    assertTrue(!preg_match('/StorageMetadataHandler\s+\$/', $src), 'no parameter/property typed StorageMetadataHandler');
});

test('licence key route: proxied through core\'s activateKey (gate, opt-out, store), own bucket, and the status says ui_activate', function () {
    $src = (string) file_get_contents(__DIR__ . '/../src/Http/Controllers/FluxFilesController.php');
    assertTrue(method_exists(FluxFilesController::class, 'licenseActivate'), 'controller method');
    assertTrue(strpos($src, 'LicenseHandlers::activateKey($claims, $_ENV,') !== false, 'the rules are core\'s, not a copy');
    assertTrue(strpos($src, "rateLimitBucket(\$claims, 'license_activate', 5)") !== false, 'the same 5/min bucket as core');
    assertTrue(strpos($src, '\'ui_activate\' => $this->licenseActivateServed() && \\FluxFiles\\Http\\Handlers\\LicenseHandlers::activateAllowed(') !== false, 'status carries ui_activate only when the installed core serves the route');
    assertEqual('licenseActivate', \FluxFiles\Laravel\Http\RouteTable::HANDLERS['license.activate'] ?? null, 'route table');
});

// ══ 2026-10-24 live Laravel paid-module rig (core/tests/modules-live/laravel) ══
// Each of these broke a real `composer require fluxfiles/laravel` install on Linux
// and was invisible to the macOS-hosted adapter e2e.

/** Read the local disk's audit.jsonl rows (the smoke's JSON backend). */
function smokeAuditRows(string $root): array
{
    $f = $root . '/_fluxfiles/audit.jsonl';
    // Rows are {ts, action, context:{user_id, file_key, detail…}} — flattened here.
    return is_file($f) ? array_values(array_filter(array_map(
        static fn ($l) => is_array($r = json_decode($l, true)) ? ['action' => $r['action'] ?? ''] + (array) ($r['context'] ?? []) : null,
        preg_split('/\R/', (string) file_get_contents($f)) ?: []
    ))) : [];
}

test('L1: every src/ class autoloads on a CASE-SENSITIVE filesystem (the <x-fluxfiles> component was unloadable on Linux)', function () {
    $composer = json_decode((string) file_get_contents(__DIR__ . '/../composer.json'), true);
    $src = realpath(__DIR__ . '/../src');
    $psr4 = $composer['autoload']['psr-4'] ?? [];
    assertEqual(['FluxFiles\\Laravel\\' => 'src/'], $psr4, 'psr-4 root');
    $classmapDirs = array_map(static fn ($d) => realpath(__DIR__ . '/../' . $d), (array) ($composer['autoload']['classmap'] ?? []));
    // Exact-case existence check: walk each segment with scandir() (is_file() is
    // case-insensitive on the default macOS filesystem, which is how this hid).
    $existsExactCase = static function (string $base, string $relative): bool {
        $dir = $base;
        foreach (explode('/', $relative) as $seg) {
            if (!is_dir($dir) || !in_array($seg, scandir($dir) ?: [], true)) {
                return false;
            }
            $dir .= '/' . $seg;
        }
        return true;
    };
    $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($src, \FilesystemIterator::SKIP_DOTS));
    $checked = 0;
    foreach ($it as $file) {
        if ($file->getExtension() !== 'php' || str_ends_with($file->getFilename(), '.blade.php')) {
            continue;
        }
        $code = (string) file_get_contents($file->getPathname());
        if (!preg_match('/^namespace\s+([^;]+);/m', $code, $ns) || !preg_match('/^(?:final\s+|abstract\s+)?(?:class|interface|trait)\s+(\w+)/m', $code, $cl)) {
            continue;
        }
        $fqcn = trim($ns[1]) . '\\' . $cl[1];
        assertTrue(str_starts_with($fqcn, 'FluxFiles\\Laravel\\'), "$fqcn under the psr-4 root");
        $expected = str_replace('\\', '/', substr($fqcn, strlen('FluxFiles\\Laravel\\'))) . '.php';
        $inClassmap = false;
        foreach ($classmapDirs as $d) {
            if ($d && str_starts_with(realpath($file->getPathname()), $d . '/')) {
                $inClassmap = true;
            }
        }
        assertTrue($existsExactCase($src, $expected) || $inClassmap, "$fqcn: neither src/$expected (exact case) nor a classmap entry");
        $checked++;
    }
    assertTrue($checked >= 8, "scanned the adapter's classes ($checked)");
    assertTrue(in_array(realpath(__DIR__ . '/../src/Views/components'), $classmapDirs, true), 'the Blade component dir is classmapped');
});

test('L2: /fluxfiles.js resolves on a default Composer install (core ships no fluxfiles.js) and the bundled copy matches packages/sdk', function () use ($ffTmp) {
    $bundled = realpath(__DIR__ . '/../resources/fluxfiles.js');
    assertTrue($bundled !== false, 'adapter ships resources/fluxfiles.js');
    @mkdir($ffTmp . '/core-split', 0775, true);   // a core install: no fluxfiles.js, no ../sdk sibling
    assertEqual($bundled, realpath((string) FluxFilesController::resolveSdkPath($ffTmp . '/core-split')), 'falls back to the bundled copy');
    file_put_contents($ffTmp . '/core-split/fluxfiles.js', '/* operator copy */');
    assertEqual($ffTmp . '/core-split/fluxfiles.js', FluxFilesController::resolveSdkPath($ffTmp . '/core-split'), 'an operator copy in the base path wins');
    @unlink($ffTmp . '/core-split/fluxfiles.js');
    $sdk = __DIR__ . '/../../sdk/fluxfiles.js';
    if (is_file($sdk)) {   // monorepo: keep the shipped copy in lock-step with the SDK source
        assertTrue(hash_file('sha256', $sdk) === hash_file('sha256', $bundled), 'packages/laravel/resources/fluxfiles.js is stale — cp packages/sdk/fluxfiles.js packages/laravel/resources/');
    }
    $resp = withConfig(['fluxfiles.base_path' => $ffTmp . '/core-split'], fn () => (new FluxFilesController())->sdkJs());
    assertEqual(200, $resp->getStatusCode(), 'sdkJs() serves it');
    assertTrue(str_contains((string) $resp->content, 'FluxFiles'), 'SDK body');
});

test('L3: /public/index.html carries the translations (embedded UI rendered raw i18n keys without them)', function () {
    $html = (string) (new FluxFilesController())->publicIndex()->content;
    assertTrue(str_contains($html, 'window.__FM_LOCALE__ = { locale: "en"'), 'English injected by default');
    assertTrue(!str_contains($html, "messages: {} }"), 'the empty placeholder is replaced');
    assertTrue(preg_match('/"new_folder":"New folder"/', $html) === 1, 'real labels present');
    $vi = withConfig(['fluxfiles.locale' => 'vi'], fn () => (string) (new FluxFilesController())->publicIndex()->content);
    assertTrue(str_contains($vi, '<html lang="vi" dir="ltr" translate="no"') && str_contains($vi, 'locale: "vi"'), 'fluxfiles.locale picks the locale (and the <html> tag follows)');
    $bad = FluxFilesController::injectLocale('<html lang="en"><script>x</script>', __DIR__ . '/nonexistent-lang', 'en');
    assertEqual('<html lang="en"><script>x</script>', $bad, 'no lang dir → page untouched');
});

test('L4: FLUXFILES_* server env survives config:cache — captured into config, re-seeded into $_ENV, never overwriting', function () {
    $_ENV['FLUXFILES_ZZ_SMOKE_CAPTURE'] = 'yes';
    $_ENV['ZZ_SMOKE_NOT_OURS'] = 'no';
    $cfg = require __DIR__ . '/../config/fluxfiles.php';
    unset($_ENV['FLUXFILES_ZZ_SMOKE_CAPTURE'], $_ENV['ZZ_SMOKE_NOT_OURS']);
    assertEqual('yes', $cfg['server_env']['FLUXFILES_ZZ_SMOKE_CAPTURE'] ?? null, 'FLUXFILES_* captured');
    assertTrue(!array_key_exists('ZZ_SMOKE_NOT_OURS', $cfg['server_env']), 'non-FLUXFILES_ env not captured');

    $_ENV['FLUXFILES_ZZ_PRESENT'] = 'real-env';
    $n = FluxFilesManager::seedServerEnv([
        'FLUXFILES_ZZ_SEEDED'  => 'from-cache',
        'FLUXFILES_ZZ_PRESENT' => 'stale-cache',
        'APP_KEY'              => 'must-not-leak',
        'FLUXFILES_ZZ_ARRAY'   => ['nope'],
    ]);
    assertEqual(1, $n, 'one key filled');
    assertEqual('from-cache', $_ENV['FLUXFILES_ZZ_SEEDED'] ?? null, 'absent key seeded');
    assertEqual('real-env', $_ENV['FLUXFILES_ZZ_PRESENT'], 'a real value always wins');
    assertTrue(!isset($_ENV['APP_KEY']) || $_ENV['APP_KEY'] !== 'must-not-leak', 'only FLUXFILES_* keys');
    unset($_ENV['FLUXFILES_ZZ_SEEDED'], $_ENV['FLUXFILES_ZZ_PRESENT']);
    // What this is for: the license gate reads $_ENV, in the adapter AND in the module's public handler.
    assertTrue(!\FluxFiles\LicenseManager::fromEnv(['FLUXFILES_LICENSE_KEY' => null])->licensed('share'), 'sanity: no key → unlicensed');
    $prov = (string) file_get_contents(__DIR__ . '/../src/FluxFilesServiceProvider.php');
    assertTrue(str_contains($prov, "FluxFilesManager::seedServerEnv((array) config('fluxfiles.server_env', []))"), 'provider seeds at register()');
});

test('L5: an upload is audited under the uploaded FILE key, not its destination folder', function () use ($ffTmp) {
    $ctrl = freshController();
    $hdr = bearer(['perms' => ['read', 'write'], 'prefix' => 'aud-up', 'rate_write' => 50]);
    $tmp = tempnam($ffTmp, 'up');
    file_put_contents($tmp, 'audit-me-' . uniqid());
    $file = new class($tmp) {
        public function __construct(private string $tmp) {}
        public function getClientOriginalName(): string { return 'evidence.txt'; }
        public function getMimeType(): string { return 'text/plain'; }
        public function getRealPath(): string { return $this->tmp; }
        public function getError(): int { return UPLOAD_ERR_OK; }
        public function getSize(): int { return (int) filesize($this->tmp); }
    };
    $res = $ctrl->upload(new Request('POST', ['disk' => 'local', 'path' => ''], $hdr, null, 'https://app.example.com', ['file' => $file], 'api/fm/upload'))->getData();
    assertTrue(empty($res['error']), 'upload ok: ' . json_encode($res));
    $rows = array_values(array_filter(smokeAuditRows($ffTmp . '/disk'), static fn ($r) => ($r['action'] ?? '') === 'upload' && ($r['user_id'] ?? '') === 'u1'));
    $keys = array_column($rows, 'file_key');
    assertTrue(in_array('aud-up/evidence.txt', $keys, true), 'file key logged, got ' . json_encode($keys));
    assertTrue(!in_array('aud-up', $keys, true) && !in_array('', $keys, true), 'never the bare folder');
});

test('share/intake pages: 501 module_not_installed when the module is absent', function () {
    if (!class_exists(\FluxFiles\PublicRoutes::class)) {
        return; // core older than PublicRoutes: the adapter answers 501 core_missing
    }
    foreach (['share' => 'sharePage', 'intake' => 'intakePage'] as $id => $method) {
        if (\FluxFiles\ModuleRegistry::classFor($id) !== null) {
            continue; // module installed here: the not-installed path is not reachable
        }
        $res = freshController()->$method();
        assertEqual(501, $res->getStatusCode(), "{$id} page status");
        $d = $res->getData();
        assertEqual('module_not_installed', $d['error_code'] ?? null, "{$id} error_code: " . json_encode($d));
        assertEqual($id, $d['error_params']['module'] ?? null, "{$id} module param");
    }
});

test('share/intake JSON info routes: 501 module_not_installed through PublicRoutes::dispatch', function () {
    if (!class_exists(\FluxFiles\PublicRoutes::class)) {
        return; // core older than PublicRoutes
    }
    $ctx = (new \ReflectionMethod(FluxFilesController::class, 'publicContext'))->invoke(freshController());
    foreach (['share' => '/api/fm/share/info', 'intake' => '/api/fm/intake/info'] as $id => $uri) {
        if (\FluxFiles\ModuleRegistry::classFor($id) !== null) {
            continue; // module installed here
        }
        ob_start();
        @\FluxFiles\PublicRoutes::dispatch($id, 'GET', $uri, $ctx); // returns, does not exit; @ = CLI headers-already-sent
        $body = json_decode((string) ob_get_clean(), true);
        assertEqual('module_not_installed', $body['error_code'] ?? null, "{$id} error_code: " . json_encode($body));
    }
});

test('retention/fixity/verify gate order without modules: perm, disk, scope, then 501', function () {
    $ctrl = freshController();
    $cases = [
        'retentionRun' => ['POST', 'legal-hold'],
        'fixityCheck' => ['POST', 'audit-export'],
        'auditVerify' => ['GET', 'audit-export'],
    ];
    foreach ($cases as $method => [$verb, $module]) {
        $req = static fn (array $q, array $claims) => new Request($verb, $q, bearer($claims), null, 'https://app.example.com', [], 'api/fm/x');
        $res = $ctrl->$method($req([], ['perms' => ['read']]));
        assertEqual(403, $res->getStatusCode(), "{$method} no audit perm status");
        assertEqual('forbidden', $res->getData()['error_code'] ?? null, "{$method} no audit perm code");

        $res = $ctrl->$method($req(['disk' => 'nope'], ['perms' => ['read', 'audit']]));
        assertEqual(403, $res->getStatusCode(), "{$method} disk status");
        assertEqual('disk_not_allowed', $res->getData()['error_code'] ?? null, "{$method} disk code");

        if ($method === 'auditVerify') {
            $res = $ctrl->$method($req([], ['perms' => ['read', 'audit'], 'prefix' => 'scoped']));
            assertEqual(403, $res->getStatusCode(), 'verify scoped token status');
            assertEqual('forbidden', $res->getData()['error_code'] ?? null, 'verify scoped token code');
        }

        if (\FluxFiles\ModuleRegistry::classFor($module) !== null) {
            continue; // module installed here: the not-installed path is not reachable
        }
        $res = $ctrl->$method($req([], ['perms' => ['read', 'audit']]));
        assertEqual(501, $res->getStatusCode(), "{$method} status");
        assertEqual('module_not_installed', $res->getData()['error_code'] ?? null, "{$method} code");
    }
});


test('fixity host wiring: anchor row (scope key + mac=), fixity_rebaseline, 5th-arg reflection 501', function () {
    $src = (string) file_get_contents(__DIR__ . '/../src/Http/Controllers/FluxFilesController.php');
    $pos = strpos($src, 'function fixityCheck(');
    assertTrue($pos !== false, 'handler present');
    $h = substr($src, $pos, 4500);
    foreach (["'rebaseline'", 'ReflectionMethod', 'getNumberOfParameters() < 5', "'module_update_required'", "'fixity_rebaseline'", "'fixity_check'", "scopePath('')", "' mac='"] as $needle) {
        assertTrue(strpos($h, $needle) !== false, "contains {$needle}");
    }
});

test('N11: renaming a missing file is a 404 not_found envelope, not a 500 (core parity)', function () {
    $ctrl = freshController();
    $hdr = bearer(['perms' => ['read', 'write'], 'prefix' => 'rn-missing', 'rate_write' => 50]);
    $res = $ctrl->rename(new Request('POST', ['disk' => 'local', 'path' => 'ghost.txt', 'name' => 'x.txt'], $hdr, null, 'https://app.example.com', [], 'api/fm/rename'));
    assertEqual(404, $res->getStatusCode(), 'status');
    $d = $res->getData();
    assertEqual('not_found', $d['error_code'] ?? null, 'error_code: ' . json_encode($d));
});

test('L6: refused writes leave virus_blocked / dlp_blocked / legal_hold_blocked audit lines (core parity)', function () use ($ffTmp) {
    $ctrl = freshController();
    $claims = \FluxFiles\JwtMiddleware::handle(
        (new FluxFilesManager())->token('refuser', ['perms' => ['read', 'write'], 'prefix' => 'refused']),
        $GLOBALS['LARAVEL_CONFIG']['fluxfiles.secret']
    );
    (new \ReflectionProperty(FluxFilesController::class, 'lastClaims'))->setValue($ctrl, $claims);
    (new \ReflectionProperty(FluxFilesController::class, 'lastRequest'))->setValue($ctrl, new Request('POST', []));
    $error = new \ReflectionMethod(FluxFilesController::class, 'error');
    $error->invoke($ctrl, 'virus', 422, 'virus_detected', ['name' => 'eicar.txt', 'threat' => 'Eicar-Signature']);
    $error->invoke($ctrl, 'pii', 422, 'pii_detected', ['name' => 'card.txt', 'entities' => ['CREDIT_CARD']]);
    $resp = $error->invoke($ctrl, 'held', 403, 'legal_hold_active', ['hold_id' => 'h-1', 'path' => 'refused/held.txt']);
    assertEqual('legal_hold_active', $resp->getData()['error_code'] ?? null, 'response unchanged');
    $mine = array_values(array_filter(smokeAuditRows($ffTmp . '/disk'), static fn ($r) => ($r['user_id'] ?? '') === 'refuser'));
    $by = [];
    foreach ($mine as $r) {
        $by[$r['action']][] = $r;
    }
    assertEqual('refused/eicar.txt', $by['virus_blocked'][0]['file_key'] ?? null, 'virus_blocked, scoped key');
    assertEqual('refused/card.txt', $by['dlp_blocked'][0]['file_key'] ?? null, 'dlp_blocked, scoped key');
    assertEqual('CREDIT_CARD', $by['dlp_blocked'][0]['detail'] ?? null, 'entity TYPE only');
    assertEqual('refused/held.txt', $by['legal_hold_blocked'][0]['file_key'] ?? null, 'legal_hold_blocked');
    assertEqual('h-1', $by['legal_hold_blocked'][0]['detail'] ?? null, 'hold id as detail');
    assertTrue(!isset($by['access_denied']), 'a hold refusal is not ALSO logged as access_denied');
    $error->invoke($ctrl, 'nope', 403, 'permission_denied', []);
    $mine = array_filter(smokeAuditRows($ffTmp . '/disk'), static fn ($r) => ($r['user_id'] ?? '') === 'refuser' && ($r['action'] ?? '') === 'access_denied');
    assertEqual(1, count($mine), 'other 403s still audited as access_denied');
});

test('L7: audit/export errors use the standard envelope (error_code/error_params), not code/params', function () {
    $ctrl = freshController();
    $resp = $ctrl->auditExport(new Request('GET', ['format' => 'ndjson'], bearer(['perms' => ['read']])));
    assertEqual(403, $resp->getStatusCode(), 'no audit perm → 403');
    $body = $resp->getData();
    assertTrue(array_key_exists('data', $body) && $body['data'] === null, 'data:null');
    assertEqual('forbidden', $body['error_code'] ?? null, 'error_code present');
    assertTrue(!array_key_exists('code', $body), 'legacy `code` key gone');
});

// ── proxy-parity fixes: X-Accel encoding, audit names, blocked-write key, 403 codes, asset caching ──
if (!function_exists('request')) {
    /** Current-request stub: tests park a Request in $GLOBALS['SMOKE_REQ']; null otherwise. */
    function request() { return $GLOBALS['SMOKE_REQ'] ?? null; }
}

test('lang: ?ns= answers only those namespaces; the page carries the boot share', function () {
    $split = method_exists(\FluxFiles\I18n::class, 'parseNs');   // false: a core at the floor, whole files only
    $html = (string) (new FluxFilesController())->publicIndex()->content;
    assertEqual($split, str_contains($html, '"partial":true'), 'boot share injected');
    // A core without UiHtml serves the page as written.
    assertEqual(!class_exists(\FluxFiles\UiHtml::class), str_contains($html, '<!--'), 'comments stripped');
    assertEqual(!$split, str_contains($html, '"rule_delete"'), 'the deferred strings are not on the page');
    $lang = function (array $query): array {
        $GLOBALS['SMOKE_REQ'] = new Request('GET', $query);
        $res = (new FluxFilesController())->langGet('vi')->getData();
        unset($GLOBALS['SMOKE_REQ']);
        return $res;
    };
    $some = $lang(['ns' => 'retention'])['data']['messages'] ?? [];
    assertTrue(isset($some['retention']['rule_delete']), 'the asked namespace, whole');
    assertTrue(isset($lang([])['data']['messages']['common']), 'no ns → the whole file');
    if (!$split) {
        return;
    }
    assertEqual(['retention', '_meta'], array_keys($some), 'only the asked namespace');
    foreach (['../en', 'a,,b', '', ['x']] as $bad) {
        assertEqual('Invalid ns parameter', $lang(['ns' => $bad])['error'] ?? null, 'refused: ' . json_encode($bad));
    }
});

test('L8: the X-Accel target is percent-encoded per segment by the shared endpoint', function () {
    assertEqual('/internal/a%20b/50%25%20off%3F%23.pdf', \FluxFiles\MediaEndpoint::xaccelUri('/internal/', 'a b/50% off?#.pdf'), 'segments encoded');
    $src = (string) file_get_contents(__DIR__ . '/../src/Http/Controllers/FluxFilesController.php');
    assertTrue(!str_contains($src, 'X-Accel-Redirect'), 'the adapter no longer builds the header itself');
    assertTrue(str_contains($src, "FLUXFILES_XACCEL"), 'the X-Accel base still comes from FLUXFILES_XACCEL');
});

test('L9: a code-editor save is audited and webhooked as content_update (the name the UI labels)', function () use ($ffTmp) {
    $ctrl = freshController();
    $prefix = 'cu-' . uniqid();
    $hdr = bearer(['perms' => ['read', 'write'], 'allow_code_edit' => true, 'prefix' => $prefix], 'cu-user');
    @mkdir($ffTmp . '/disk/' . $prefix, 0775, true);
    file_put_contents($ffTmp . '/disk/' . $prefix . '/conf.txt', 'old');
    $res = $ctrl->putContent(new Request('PUT', ['disk' => 'local', 'path' => 'conf.txt', 'content' => 'new'], $hdr, null, 'https://app.example.com', [], 'api/fm/content'))->getData();
    assertTrue(empty($res['error']), 'save ok: ' . json_encode($res));
    $actions = array_column(array_filter(smokeAuditRows($ffTmp . '/disk'), static fn ($r) => ($r['user_id'] ?? '') === 'cu-user'), 'action');
    assertTrue(in_array('content_update', $actions, true), 'content_update logged: ' . json_encode($actions));
    assertTrue(!in_array('content_edit', $actions, true), 'legacy name gone');
    $src = (string) file_get_contents(__DIR__ . '/../src/Http/Controllers/FluxFilesController.php');
    assertTrue(!str_contains($src, "'content_edit'"), 'legacy name not in the adapter either');
});

/** A multipart-style request: the fields are form data ($_POST), the body is not JSON. */
class SmokeFormRequest extends Request
{
    public function getContent(): string { return ''; }
    /** @return array<string,mixed> */
    public function post(): array { return $this->all(); }
}

test('L10: a blocked upload into a subfolder is audited under folder/name (core blockedWriteKey)', function () use ($ffTmp) {
    $ctrl = freshController();
    $claims = \FluxFiles\JwtMiddleware::handle(
        (new FluxFilesManager())->token('bw-user', ['perms' => ['read', 'write'], 'prefix' => 'bw']),
        $GLOBALS['LARAVEL_CONFIG']['fluxfiles.secret']
    );
    (new \ReflectionProperty(FluxFilesController::class, 'lastClaims'))->setValue($ctrl, $claims);
    (new \ReflectionProperty(FluxFilesController::class, 'lastRequest'))->setValue($ctrl, new SmokeFormRequest('POST', ['disk' => 'local', 'path' => '/docs/in/']));
    $error = new \ReflectionMethod(FluxFilesController::class, 'error');
    $error->invoke($ctrl, 'virus', 422, 'virus_detected', ['name' => 'eicar.txt', 'threat' => 'X']);
    $error->invoke($ctrl, 'virus', 422, 'virus_detected', ['entry' => 'inner/zip.txt']);   // extract entry stays relative
    $keys = array_column(array_filter(smokeAuditRows($ffTmp . '/disk'), static fn ($r) => ($r['user_id'] ?? '') === 'bw-user' && ($r['action'] ?? '') === 'virus_blocked'), 'file_key');
    assertTrue(in_array('bw/docs/in/eicar.txt', $keys, true), 'folder + name, scoped: ' . json_encode($keys));
    assertTrue(in_array('bw/inner/zip.txt', $keys, true), 'extract entry relative: ' . json_encode($keys));
});

test('L11: 403s carry the codes core uses (disk_denied / permission_denied) and none is codeless', function () {
    $ctrl = freshController();
    $r = $ctrl->saveMetadata(new Request('PUT', ['disk' => 'local', 'key' => 'a.txt'], bearer(['perms' => ['read']])));
    assertEqual(403, $r->getStatusCode(), 'write needed');
    assertEqual('permission_denied', $r->getData()['error_code'] ?? null, 'permission_denied');
    $r = $ctrl->search(new Request('GET', ['disk' => 'nope', 'q' => 'x'], bearer(['perms' => ['read', 'write']])));
    assertEqual(403, $r->getStatusCode(), 'disk refused');
    assertEqual('disk_denied', $r->getData()['error_code'] ?? null, 'disk_denied');
    $src = (string) file_get_contents(__DIR__ . '/../src/Http/Controllers/FluxFilesController.php');
    assertTrue(preg_match_all('/new ApiException\((?:[^;]*?),\s*403\s*\)/s', $src, $m) === 0, 'codeless 403 left: ' . json_encode($m[0] ?? []));
});

test('L11b: PUT /metadata refuses non-text fields (422 invalid_metadata) and joins a tags list', function () {
    // The check ships with core >= the release that added MetadataFields; the floor core lacks it.
    if (!class_exists(\FluxFiles\MetadataFields::class)) {
        return;
    }
    $ctrl = freshController();
    $auth = bearer(['perms' => ['read', 'write']]);
    $r = $ctrl->saveMetadata(new Request('PUT', ['disk' => 'local', 'key' => 'docs/meta-types.txt', 'title' => 5], $auth));
    assertEqual(422, $r->getStatusCode(), 'a number title is refused');
    assertEqual('invalid_metadata', $r->getData()['error_code'] ?? null, 'invalid_metadata');
    assertEqual('title', $r->getData()['error_params']['field'] ?? null, 'names the field');
    $r = $ctrl->saveMetadata(new Request('PUT', ['disk' => 'local', 'key' => 'docs/meta-types.txt', 'title' => 't', 'tags' => ['a', 'b']], $auth));
    assertEqual(200, $r->getStatusCode(), 'a tags list is accepted');
    $r = $ctrl->getMetadata(new Request('GET', ['disk' => 'local', 'key' => 'docs/meta-types.txt'], $auth));
    assertEqual('a, b', $r->getData()['data']['tags'] ?? null, 'tags stored joined with ", "');
});

test('PUT /metadata is a partial update: an omitted field is kept, "" clears it', function () {
    $ctrl = freshController();
    $auth = bearer(['perms' => ['read', 'write']]);
    $key = ['disk' => 'local', 'key' => 'docs/meta-partial.txt'];
    // input() here does what Laravel's global TrimStrings + ConvertEmptyStringsToNull
    // do (tags elements included); the raw body keeps what was sent.
    $put = fn (array $fields) => $ctrl->saveMetadata(new class ('PUT', $key + $fields, $auth) extends Request {
        public function input(?string $key = null, $default = null)
        {
            $clean = static fn ($v) => is_string($v) ? (trim($v) === '' ? null : trim($v)) : $v;
            $value = parent::input($key, $default);
            return is_array($value) ? array_map($clean, $value) : $clean($value);
        }
    });
    $stored = fn () => $ctrl->getMetadata(new Request('GET', $key, $auth))->getData()['data'];
    $all = ['title' => 'T', 'alt_text' => 'A', 'caption' => 'C', 'tags' => 'x, y'];
    assertEqual(200, $put($all)->getStatusCode(), 'full save');
    assertEqual(200, $put(['title' => 'T2'])->getStatusCode(), 'partial save');
    foreach (['title' => 'T2'] + $all as $field => $value) {
        assertEqual($value, $stored()[$field] ?? null, "partial: {$field}");
    }
    assertEqual(200, $put(['caption' => ''])->getStatusCode(), 'clear');
    foreach (['title' => 'T2', 'caption' => ''] + $all as $field => $value) {
        assertEqual($value, $stored()[$field] ?? null, "clear: {$field}");
    }
    $put($all);
    assertEqual(200, $put(['title' => ''])->getStatusCode(), 'clear the title alone');
    foreach (['title' => ''] + $all as $field => $value) {
        assertEqual($value, $stored()[$field] ?? null, "title alone: {$field}");
    }
    $put($all);
    assertEqual(200, $put(['title' => '  padded  ', 'alt_text' => "  \t "])->getStatusCode(), 'whitespace');
    assertEqual('padded', $stored()['title'], 'trimmed as before');
    assertEqual('', $stored()['alt_text'], 'whitespace only clears');
    // A non-blank value that some other middleware turned into null is not a clear.
    $put($all);
    $r = $ctrl->saveMetadata(new class ('PUT', $key + ['title' => 'N/A', 'alt_text' => "\u{00A0}"], $auth) extends Request {
        public function input(?string $key = null, $default = null)
        {
            $value = parent::input($key, $default);
            return $value === 'N/A' || $value === "\u{00A0}" ? null : $value;
        }
    });
    assertEqual(200, $r->getStatusCode(), 'nulled by another middleware');
    assertEqual('T', $stored()['title'], 'kept');
    assertEqual('', $stored()['alt_text'], 'a no-break space is blank to TrimStrings');
    // A tags list is only normalised by core >= the release that added MetadataFields.
    if (class_exists(\FluxFiles\MetadataFields::class)) {
        assertEqual(200, $put(['tags' => ['a', ' ']])->getStatusCode(), 'a blank tag (null after the middleware) is not a 422');
        assertEqual('a', $stored()['tags'], 'blank tag dropped');
    }
});

test('PUT /metadata from a form post: a sent "" clears, an unsent field is kept', function () {
    $ctrl = freshController();
    $auth = bearer(['perms' => ['read', 'write']]);
    $key = ['disk' => 'local', 'key' => 'docs/meta-form.txt'];
    $ctrl->saveMetadata(new Request('PUT', $key + ['title' => 'T', 'alt_text' => 'A', 'caption' => 'C'], $auth));
    // No JSON body; the fields are in post(), already converted by the middleware.
    $r = $ctrl->saveMetadata(new class ('PUT', $key + ['title' => 'F', 'caption' => null], $auth) extends Request {
        public function getContent(): string
        {
            return 'title=F&caption=';
        }

        public function post(): array
        {
            return $this->all();
        }
    });
    assertEqual(200, $r->getStatusCode(), 'saved');
    $got = $ctrl->getMetadata(new Request('GET', $key, $auth))->getData()['data'];
    assertEqual(['F', 'A', ''], [$got['title'], $got['alt_text'], $got['caption']], 'fields');
});

test('L12: assets are immutable when versioned (?v=), else ETag + a real 304', function () use ($ffTmp) {
    @mkdir($ffTmp . '/core-assets/assets', 0775, true);
    file_put_contents($ffTmp . '/core-assets/assets/fm.js', 'console.log(1);');
    $get = fn (array $q, array $h = []) => withConfig(['fluxfiles.base_path' => $ffTmp . '/core-assets'], fn () => (new FluxFilesController())->asset('fm.js', new Request('GET', $q, $h)));
    $good = substr(md5('console.log(1);'), 0, 10);
    $v = $get(['v' => $good]);
    assertEqual('public, max-age=31536000, immutable', $v->headers['cache-control'] ?? null, 'immutable when v matches the served file');
    // A v that does NOT name the served bytes (stale node mid-deploy, hand-typed) must not pin them.
    assertEqual('public, max-age=300, must-revalidate', $get(['v' => 'abc12345ef'])->headers['cache-control'] ?? null, 'mismatched v is not immutable');
    assertEqual('public, max-age=300, must-revalidate', $get(['v' => 'abc123'])->headers['cache-control'] ?? null, 'junk v is not immutable');
    // Lazy vendor files carry their vendor tree's hash (fm.js FM_VENDOR_VER).
    @mkdir($ffTmp . '/core-assets/assets/vendor/codemirror', 0775, true);
    file_put_contents($ffTmp . '/core-assets/assets/vendor/codemirror/a.js', 'A');
    file_put_contents($ffTmp . '/core-assets/assets/vendor/codemirror/b.css', 'B');
    $tree = substr(md5("a.js\0A\0b.css\0B\0"), 0, 10);
    $vget = fn (string $q) => withConfig(['fluxfiles.base_path' => $ffTmp . '/core-assets'], fn () => (new FluxFilesController())->asset('vendor/codemirror/a.js', new Request('GET', ['v' => $q])));
    assertEqual('public, max-age=31536000, immutable', $vget($tree)->headers['cache-control'] ?? null, 'vendor tree hash is immutable');
    assertEqual('public, max-age=300, must-revalidate', $vget(substr($tree, 1) . '0')->headers['cache-control'] ?? null, 'wrong tree hash is not');
    $plain = $get([]);
    assertEqual(200, $plain->getStatusCode(), '200 without validator');
    $etag = $plain->headers['etag'] ?? '';
    assertTrue($etag !== '', 'ETag sent');
    assertEqual('public, max-age=300, must-revalidate', $plain->headers['cache-control'] ?? null, 'revalidating cache');
    $nm = $get([], ['If-None-Match' => $etag]);
    assertEqual(304, $nm->getStatusCode(), 'matching If-None-Match -> 304');
    assertEqual('', (string) $nm->content, '304 has no body');
    assertEqual(200, $get([], ['If-None-Match' => '"stale"'])->getStatusCode(), 'stale ETag -> 200');
});

test('L12b: a directory under assets/ is a 404, not a 500', function () use ($ffTmp) {
    @mkdir($ffTmp . '/core-assets/assets/ui', 0775, true);
    @mkdir($ffTmp . '/core-assets/assets/vendor', 0775, true);
    foreach (['ui', 'ui/', 'vendor', '../assets/ui', '..'] as $dir) {
        $code = null;
        try {
            withConfig(['fluxfiles.base_path' => $ffTmp . '/core-assets'], fn () => (new FluxFilesController())->asset($dir, new Request('GET', [])));
        } catch (\Throwable $e) {
            $code = method_exists($e, 'getStatusCode') ? $e->getStatusCode() : $e->getCode();
        }
        assertEqual(404, $code, "asset('$dir') aborts with 404");
    }
});

test('L13: UI html points at fm.min.* when the core ships them, else (or in debug) the sources', function () use ($ffTmp) {
    $dir = $ffTmp . '/core-min/assets';
    @mkdir($dir . '/vendor/alpine', 0775, true);
    foreach (['fm.js', 'fm.css'] as $f) {
        file_put_contents("$dir/$f", "/* $f */");
    }
    $html = '<link href="../assets/fm.css"><script defer src="../assets/fm.js"></script><script defer src="../assets/vendor/alpine/alpine.min.js"></script>';
    $old = FluxFilesController::rewriteUiAssets($html, $dir, false);
    assertTrue(str_contains($old, '../assets/fm.js?v=') && str_contains($old, '../assets/fm.css?v='), 'no min files -> sources');
    foreach (['fm.min.js', 'fm.min.css', 'vendor/alpine/alpine.min.js'] as $f) {
        file_put_contents("$dir/$f", "/* $f */");
    }
    $new = FluxFilesController::rewriteUiAssets($html, $dir, false);
    assertTrue(str_contains($new, '../assets/fm.min.js?v=') && str_contains($new, '../assets/fm.min.css?v='), 'min preferred');
    assertTrue(str_contains($new, 'alpine.min.js?v='), 'alpine versioned');
    $dbg = FluxFilesController::rewriteUiAssets($html, $dir, true);
    assertTrue(str_contains($dbg, '../assets/fm.js?v=') && !str_contains($dbg, 'fm.min'), 'debug -> sources');
});

test('fileManager() really wires the hooks per claim: fail-closed scanners only on the claim, AI tagger only on ai_auto_tag', function () use ($secret) {
    $ctrl = new \FluxFiles\Laravel\Http\Controllers\FluxFilesController();
    $build = new \ReflectionMethod($ctrl, 'fileManager');
    // wiring() exists from the core that introduced FileContext; older cores (adapter-core-floor) keep the hooks in private properties.
    $prop = static fn (object $fm, string $name) => method_exists($fm, 'wiring')
        ? $fm->wiring()[$name]
        : (new \ReflectionProperty(\FluxFiles\FileManager::class, $name))->getValue($fm);
    $claimsFor = static fn (array $o) => \FluxFiles\JwtMiddleware::handle((new FluxFilesManager())->token('wire', $o), $secret);

    $plain = $build->invoke($ctrl, $claimsFor([]));
    assertTrue($prop($plain, 'virusScanner') === null && $prop($plain, 'dlpScanner') === null, 'no scanner without the claim');
    assertTrue($prop($plain, 'quotaManager') !== null, 'quota manager wired');
    assertEqual($secret, $prop($plain, 'streamSecret'), 'stream secret wired (gated-local / img_base URLs)');
    assertTrue($prop($plain, 'aiTagger') === null, 'no AI tagger without ai_auto_tag');

    $scanned = $build->invoke($ctrl, $claimsFor(['allow_virus_scan' => true, 'allow_dlp_scan' => true]));
    assertTrue($prop($scanned, 'virusScanner') instanceof \Closure, 'virus scanner wired on the claim');
    assertTrue($prop($scanned, 'dlpScanner') instanceof \Closure, 'dlp scanner wired on the claim');
    // Fail-closed: the module gate runs INSIDE the callback, so an uninstalled/unlicensed
    // module surfaces as an ApiException on the write, never as an unscanned file.
    $threw = null;
    try {
        ($prop($scanned, 'virusScanner'))('/dev/null');
    } catch (\FluxFiles\ApiException $e) {
        $threw = $e->getHttpCode();
    }
    assertTrue(in_array($threw, [501, 402, 403], true), 'virus gate resolves inside the callback (got ' . json_encode($threw) . ')');

    // ai_auto_tag + a provider -> tagger wired; ai_auto_tag alone (no provider) -> still none.
    $GLOBALS['LARAVEL_CONFIG']['fluxfiles.ai_provider'] = 'openai';
    try {
        assertTrue($prop($build->invoke($ctrl, $claimsFor(['ai_auto_tag' => true])), 'aiTagger') !== null, 'tagger wired for ai_auto_tag + provider');
        assertTrue($prop($build->invoke($ctrl, $claimsFor([])), 'aiTagger') === null, 'provider alone does NOT wire the tagger (adapter policy)');
    } finally {
        unset($GLOBALS['LARAVEL_CONFIG']['fluxfiles.ai_provider']);
    }
});

// ── round 3: shared core services (rate limiter backend, media limits, audit URI) ──
test('rate limiter: db mode selects the DB limiter; a missing/unusable DB falls back to the file limiter instead of 500ing', function () {
    $src = (string) file_get_contents(__DIR__ . '/../src/Http/Controllers/FluxFilesController.php');
    assertTrue(str_contains($src, 'RateLimiterFactory::makeDb(') && str_contains($src, 'RateLimiterFactory::makeFile('), 'both backends come from the core factory');
    assertTrue(!str_contains($src, 'new RateLimiterFileStorage('), 'no hand-built file limiter');

    // No Illuminate DB in this smoke, so the DB limiter cannot run: it must degrade, still enforce the limit.
    require_once __DIR__ . '/../src/LaravelPdoConnection.php';
    require_once __DIR__ . '/../src/LaravelSqlExecutor.php';
    require_once __DIR__ . '/../src/LaravelDbMetadataHandler.php';
    $prevLog = ini_set('error_log', '/dev/null');
    try {
        withConfig(['fluxfiles.storage_backend' => 'db'], function () {
            $ctrl = freshController();
            $hdr = bearer(['perms' => ['read', 'write'], 'rate_write' => 1], 'rl-db');
            $codes = [];
            for ($i = 0; $i < 2; $i++) {
                // Missing `path`: a 400 after the limiter ran, without touching the (absent) DB metadata store.
                $codes[] = $ctrl->mkdir(new Request('POST', ['disk' => 'local'], $hdr, null, 'https://app.example.com', [], 'api/fm/mkdir'))->getStatusCode();
            }
            assertEqual(400, $codes[0], 'first call reaches the handler');
            assertEqual(429, $codes[1], 'the fallback limiter still enforces rate_write=1: ' . json_encode($codes));
        });
    } finally {
        ini_set('error_log', (string) $prevLog);
    }
});

test('media rate limits use core defaults (stream 300 / img 120) unless the adapter config overrides them', function () {
    // Unset in the smoke config: the callable falls back to the core defaults it is handed.
    $ctrl = freshController();
    $rl = (new \ReflectionProperty(\FluxFiles\MediaEndpoint::class, 'rateLimit'))->getValue((new \ReflectionMethod($ctrl, 'mediaEndpoint'))->invoke($ctrl));
    $hits = 0;
    while ($rl('rl-default', 'stream', 300) && $hits < 400) { $hits++; }
    assertEqual(300, $hits, 'stream allows 300/min by default');
    $hits = 0;
    while ($rl('rl-default', 'img', 120) && $hits < 400) { $hits++; }
    assertEqual(120, $hits, 'img allows 120/min by default');
    $cfg = require __DIR__ . '/../config/fluxfiles.php';
    assertEqual(300, $cfg['rate_limit_stream'], 'published config default = core default (stream)');
    assertEqual(120, $cfg['rate_limit_img'], 'published config default = core default (img)');
    assertEqual(1200, $cfg['rate_limit_thumb'], 'published config default = core default (thumb)');

    // A tight override is honoured, 0 disables.
    withConfig(['fluxfiles.rate_limit_img' => 1], function () {
        $ctrl = freshController();
        $rl = (new \ReflectionProperty(\FluxFiles\MediaEndpoint::class, 'rateLimit'))->getValue((new \ReflectionMethod($ctrl, 'mediaEndpoint'))->invoke($ctrl));
        assertTrue($rl('rl-img-sub', 'img', 120) === true, 'first request passes');
        assertTrue($rl('rl-img-sub', 'img', 120) === false, 'second is limited by the adapter override');
    });
    withConfig(['fluxfiles.rate_limit_img' => 0], function () {
        $ctrl = freshController();
        $rl = (new \ReflectionProperty(\FluxFiles\MediaEndpoint::class, 'rateLimit'))->getValue((new \ReflectionMethod($ctrl, 'mediaEndpoint'))->invoke($ctrl));
        for ($i = 0; $i < 5; $i++) {
            assertTrue($rl('rl-off', 'img', 120) === true, 'disabled bucket never limits');
        }
    });
});

test('the audit route is derived from the request path relative to route_prefix (a custom prefix cannot change the action)', function () {
    $ctrl = new FluxFilesController();
    $uri = new \ReflectionMethod($ctrl, 'coreUri');
    assertEqual('/api/fm/delete', $uri->invoke($ctrl, new Request('DELETE', [], [], null, 'https://x', [], 'api/fm/delete')), 'default prefix');
    assertEqual('/api/fm/delete', withConfig(['fluxfiles.route_prefix' => 'upload/files'], fn () => $uri->invoke($ctrl, new Request('DELETE', [], [], null, 'https://x', [], 'upload/files/delete'))), 'a prefix that contains "upload" does not turn a delete into an upload');
});

test('a gated-local disk without a root falls back to core\'s default root, not the filesystem root', function () {
    $src = (string) file_get_contents(__DIR__ . '/../../core/api/MediaEndpoint.php');
    assertTrue(str_contains($src, "storage/uploads"), 'MediaEndpoint owns the default root');
    $ctrl = (string) file_get_contents(__DIR__ . '/../src/Http/Controllers/FluxFilesController.php');
    assertTrue(!str_contains($ctrl, "realpath((string) (\$config['root']"), 'the adapter no longer resolves the root itself');
});

// ── Doctor: web exposure + config drift + fluxfiles:doctor ────────────────
require_once __DIR__ . '/../src/Doctor.php';

namespace_stub_console();
function namespace_stub_console(): void
{
    if (class_exists('Illuminate\Console\Command', false)) {
        return;
    }
    eval('namespace Illuminate\Console; class Command {
        const SUCCESS = 0; const FAILURE = 1;
        public static array $opts = []; public array $out = [];
        public function option($k) { return static::$opts[$k] ?? false; }
        public function line($m) { $this->out[] = $m; } public function warn($m) { $this->out[] = $m; }
        public function error($m) { $this->out[] = $m; } public function info($m) { $this->out[] = $m; }
    }');
}
if (!function_exists('public_path')) {
    function public_path($p = '') { return $GLOBALS['SMOKE_PUBLIC'] . ($p !== '' ? '/' . $p : ''); }
}
$GLOBALS['SMOKE_PUBLIC'] = $ffTmp . '/site/public';
@mkdir($GLOBALS['SMOKE_PUBLIC'] . '/uploads', 0775, true);
@mkdir($ffTmp . '/site/storage/app/public/fx', 0775, true);
@mkdir($ffTmp . '/site/storage/app/private', 0775, true);

test('doctor: a local root inside public/ warns; one outside does not', function () use ($ffTmp) {
    $pub = $GLOBALS['SMOKE_PUBLIC'];
    $in  = \FluxFiles\Laravel\Doctor::exposureChecks(['local' => ['driver' => 'local', 'root' => $pub . '/uploads/missing-yet']], $pub);
    assertEqual('warn', $in[0]['status'], 'inside public/ warns (even if the root is not created yet)');
    assertTrue(str_contains($in[0]['fix'], '_fluxfiles') && str_contains($in[0]['message'], '/uploads/missing-yet'), 'fix + url path');
    assertTrue(!str_contains($in[0]['message'], $pub), 'no absolute path unless showRoot');
    $out = \FluxFiles\Laravel\Doctor::exposureChecks(['local' => ['driver' => 'local', 'root' => $ffTmp . '/site/storage/app/private']], $pub);
    assertEqual('ok', $out[0]['status'], 'outside the web root is ok');
    $s3 = \FluxFiles\Laravel\Doctor::exposureChecks(['s3' => ['driver' => 's3']], $pub);
    assertEqual('ok', $s3[0]['status'], 's3 disks are ignored');
});

test('doctor: storage/app/public only counts when public/storage links to it', function () use ($ffTmp) {
    $pub  = $GLOBALS['SMOKE_PUBLIC'];
    $disk = ['local' => ['driver' => 'local', 'root' => $ffTmp . '/site/storage/app/public/fx']];
    assertEqual('ok', \FluxFiles\Laravel\Doctor::exposureChecks($disk, $pub)[0]['status'], 'no storage:link yet -> not served');
    symlink($ffTmp . '/site/storage/app/public', $pub . '/storage');
    $w = \FluxFiles\Laravel\Doctor::exposureChecks($disk, $pub);
    assertEqual('warn', $w[0]['status'], 'after storage:link it is served');
    assertTrue(str_contains($w[0]['message'], '/storage/fx'), 'URL path goes through the symlink');
    assertEqual(null, \FluxFiles\Laravel\Doctor::webPath($ffTmp . '/site/storage/app/private', $pub), 'private stays private');
});

test('audit 2026-12-06: a web-served local root also warns about active content (svg/html on the app origin)', function () {
    $pub = $GLOBALS['SMOKE_PUBLIC'];
    $c = \FluxFiles\Laravel\Doctor::exposureChecks(['local' => ['driver' => 'local', 'root' => $pub . '/uploads/x']], $pub);
    $ids = array_column($c, 'id');
    assertTrue(in_array('active_content:local', $ids, true), 'active-content check present: ' . json_encode($ids));
    $a = $c[array_search('active_content:local', $ids, true)];
    assertEqual('warn', $a['status'], 'warns');
    assertTrue(str_contains($a['fix'], 'Content-Disposition') && str_contains($a['fix'], 'FLUXFILES_LOCAL_PRIVATE'), 'fix names the nginx rule and the private root');
});

test('doctor: config drift lists missing and unknown top-level keys', function () {
    $d = \FluxFiles\Laravel\Doctor::configDrift(['secret' => 1, 'legacy' => 1], ['secret' => 1, 'claims_resolver' => null, 'storage_backend' => 'json']);
    assertEqual(['claims_resolver', 'storage_backend'], $d['missing'], 'missing');
    assertEqual(['legacy'], $d['unknown'], 'unknown');
    $c = \FluxFiles\Laravel\Doctor::driftChecks(['secret' => 1, 'legacy' => 1], ['secret' => 1, 'claims_resolver' => null]);
    assertEqual(['warn', 'info'], array_column($c, 'status'), 'missing warns, unknown is info');
    assertTrue(str_contains($c[0]['message'], 'claims_resolver'), 'names the key');
    assertEqual('ok', \FluxFiles\Laravel\Doctor::driftChecks(['a' => 1], ['a' => 1])[0]['status'], 'no drift is ok');
    assertEqual('warn', \FluxFiles\Laravel\Doctor::summarize($c), 'summary');
});

test('doctor: diskDoctor endpoint keeps its shape and appends the host checks', function () use ($ffTmp) {
    $r = withConfig(['fluxfiles.disks' => ['local' => ['driver' => 'local', 'root' => $GLOBALS['SMOKE_PUBLIC'] . '/uploads', 'url' => '/uploads']]], function () {
        return freshController()->diskDoctor(new Request('GET', ['disk' => 'local'], bearer(['perms' => ['read', 'write']])));
    });
    $d = $r->getData()['data'];
    assertTrue(isset($d['disk'], $d['driver'], $d['summary'], $d['checks']), 'original keys');
    $ids = array_column($d['checks'], 'id');
    assertTrue(in_array('write', $ids, true), 'BucketDoctor checks kept');
    assertTrue(in_array('web_exposure:local', $ids, true), 'exposure warning added');
    assertEqual('warn', $d['summary'], 'summary reflects the warning');
});

test('doctor: fluxfiles:doctor is registered and exits non-zero on a problem', function () use ($ffTmp) {
    $prov = (string) file_get_contents(__DIR__ . '/../src/FluxFilesServiceProvider.php');
    assertTrue(str_contains($prov, 'Console\DoctorCommand::class'), 'registered in the provider');
    require_once __DIR__ . '/../src/Console/DoctorCommand.php';
    $cmd = new \FluxFiles\Laravel\Console\DoctorCommand();
    assertTrue(str_contains((new ReflectionProperty($cmd, 'signature'))->getValue($cmd), 'fluxfiles:doctor'), 'signature');
    \Illuminate\Console\Command::$opts = ['no-probe' => true];
    $bad = withConfig(['fluxfiles.disks' => ['local' => ['driver' => 'local', 'root' => $GLOBALS['SMOKE_PUBLIC'] . '/uploads']]], fn () => $cmd->handle());
    assertEqual(1, $bad, 'exposed root -> FAILURE');
    $cmd2 = new \FluxFiles\Laravel\Console\DoctorCommand();
    // Clean disk, but the stubbed app config lacks most package keys -> still a (drift) problem.
    $ok = withConfig(['fluxfiles.disks' => ['local' => ['driver' => 'local', 'root' => $ffTmp . '/site/storage/app/private']]], fn () => $cmd2->handle());
    assertEqual(1, $ok, 'config drift also fails');
    assertTrue(!empty(array_filter($cmd2->out, fn ($l) => str_contains($l, 'config_missing_keys'))), 'drift reported');
});

// ── AI connection test (docs/design/CONNECTION-TEST-DESIGN.md §8) ─────────
final class SmokeAiTransport implements \FluxFiles\HttpTransportInterface
{
    public static array $answer = [];
    public static int $calls = 0;
    public static array $urls = [];

    public function request(string $method, string $url, array $headers = [], ?string $body = null, int $timeout = 30): array
    {
        self::$calls++;
        self::$urls[] = $url;
        return self::$answer;
    }
}
$aiOk   = ['status' => 200, 'headers' => [], 'body' => json_encode(['content' => [['type' => 'text', 'text' => 'OK']]])];
$aiAuth = ['status' => 401, 'headers' => [], 'body' => json_encode(['error' => ['message' => 'invalid x-api-key for org Acme Billing']])];
$aiCfg  = ['fluxfiles.ai_provider' => 'claude', 'fluxfiles.ai_api_key' => 'sk-ant-SMOKESECRET12345', 'fluxfiles.ai_model' => 'claude-sonnet-4-5', 'fluxfiles.ai_base_url' => ''];
$aiBind = function (array $answer): void {
    SmokeAiTransport::$answer = $answer;
    SmokeAiTransport::$calls = 0;
    SmokeAiTransport::$urls = [];
    $GLOBALS['LARAVEL_BINDINGS'][\FluxFiles\Laravel\AiTaggerFactory::TRANSPORT_KEY] = new SmokeAiTransport();
};
$aiPost = function (array $over, array $input = ['disk' => 'local'], ?FluxFilesController $ctrl = null, string $user = 'ai-u1') use ($aiCfg) {
    $ctrl ??= freshController();
    return $ctrl->aiTest(new Request('POST', $input, bearer($over, $user), null, 'https://app.example.com', [], 'api/fm/ai/test'));
};

{
    test('ai/test: proxied, 200 with ok result even when ai_auto_tag is off; no key in the response', function () use ($aiCfg, $aiOk, $aiBind, $aiPost) {
        $aiBind($aiOk);
        $r = withConfig($aiCfg, fn () => $aiPost(['perms' => ['read', 'write']]));
        assertEqual(200, $r->getStatusCode());
        $d = $r->getData()['data'];
        assertEqual(true, $d['ok']);
        assertEqual('claude', $d['provider']);
        assertEqual(1, SmokeAiTransport::$calls, 'one provider call');
        assertTrue(!str_contains((string) json_encode($r->getData()), 'SMOKESECRET'), 'key never in the response');
        assertEqual('aiTest', laravelCoreRoutes()['POST /api/fm/ai/test']['action'] ?? null, 'route registered');
    });
    test('ai/test: a failed test is a 200 diagnosis with the code + hint; detail only for an operator-grade token', function () use ($aiCfg, $aiAuth, $aiBind, $aiPost) {
        $aiBind($aiAuth);
        $op = withConfig($aiCfg, fn () => $aiPost(['perms' => ['read', 'write']], ['disk' => 'local'], null, 'ai-op'))->getData()['data'];
        assertEqual(false, $op['ok']);
        assertEqual('ai_auth', $op['code']);
        assertTrue($op['hint'] !== '', 'hint present');
        assertTrue(!empty($op['detail']) && str_contains($op['detail'], 'Acme Billing'), 'operator keeps the provider detail');
        assertTrue(!str_contains((string) json_encode($op), 'SMOKESECRET'), 'no key');
        foreach ([['prefix' => 'tenant-a/'], ['owner_only' => true]] as $i => $scope) {
            $t = withConfig($aiCfg, fn () => $aiPost(['perms' => ['read', 'write']] + $scope, ['disk' => 'local'], null, 'ai-t' . $i))->getData()['data'];
            assertEqual('ai_auth', $t['code']);
            assertEqual(null, $t['detail'], 'tenant/owner_only gets no provider detail: ' . json_encode($scope));
        }
        $byobTok = (new FluxFilesManager())->tokenWithByob('ai-byob', ['mine' => ['driver' => 's3', 'bucket' => 'b', 'key' => 'k', 'secret' => 's', 'region' => 'us-east-1']], ['perms' => ['read', 'write'], 'disks' => ['local', 'mine']]);
        $byob = withConfig($aiCfg, fn () => freshController()->aiTest(new Request('POST', ['disk' => 'local'], ['Authorization' => 'Bearer ' . $byobTok], null, 'https://app.example.com', [], 'api/fm/ai/test')))->getData()['data'];
        assertEqual(null, $byob['detail'], 'BYOB token gets no provider detail');
    });
    test('ai/test: gate parity with /ai-tag (403 read-only, 403 disk, 400 not configured) and no provider call', function () use ($aiCfg, $aiOk, $aiBind, $aiPost) {
        $aiBind($aiOk);
        $ro = withConfig($aiCfg, fn () => $aiPost(['perms' => ['read']], ['disk' => 'local'], null, 'ai-ro'));
        assertEqual(403, $ro->getStatusCode());
        $nd = withConfig($aiCfg, fn () => $aiPost(['perms' => ['read', 'write']], ['disk' => 'other'], null, 'ai-nd'));
        assertEqual(403, $nd->getStatusCode());
        $nc = withConfig(['fluxfiles.ai_provider' => ''], fn () => $aiPost(['perms' => ['read', 'write']], ['disk' => 'local'], null, 'ai-nc'));
        assertEqual(400, $nc->getStatusCode());
        assertEqual('ai_not_configured', $nc->getData()['error_code'] ?? null);
        assertEqual(0, SmokeAiTransport::$calls, 'a refused request never reaches the provider');
        // /ai-tag itself reports the same coded error when unconfigured.
        $tag = withConfig(['fluxfiles.ai_provider' => ''], fn () => freshController()->aiTag(new Request('POST', ['disk' => 'local', 'path' => 'a.png'], bearer(['perms' => ['read', 'write']], 'ai-tag'))));
        assertEqual('ai_not_configured', $tag->getData()['error_code'] ?? null);
    });
    test('ai/test: the third call within a minute is 429 (ai_test bucket of 2), and a test is audited as ai_test', function () use ($aiCfg, $aiOk, $aiBind, $aiPost) {
        $aiBind($aiOk);
        $ctrl = freshController();
        $codes = [];
        withConfig($aiCfg, function () use (&$codes, $aiPost, $ctrl) {
            for ($i = 0; $i < 3; $i++) {
                $codes[] = $aiPost(['perms' => ['read', 'write']], ['disk' => 'local'], $ctrl, 'ai-rl')->getStatusCode();
            }
        });
        assertEqual([200, 200, 429], $codes);
        assertEqual(2, SmokeAiTransport::$calls, 'the limited call never reached the provider');
        $all = '';
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($GLOBALS['LARAVEL_CONFIG']['fluxfiles.disks']['local']['root'], \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if (str_contains($f->getFilename(), 'audit')) {
                $all .= (string) file_get_contents($f->getPathname());
            }
        }
        assertTrue(str_contains($all, 'ai_test'), 'audit action ai_test recorded: ' . $all);
        assertTrue(!str_contains($all, 'SMOKESECRET'), 'no key in the audit log');
    });
    test('doctor: the additive ai block needs write + a provider, makes no provider call', function () use ($aiCfg, $aiOk, $aiBind) {
        $aiBind($aiOk);
        $get = fn (array $perms) => withConfig(['fluxfiles.disks' => ['local' => ['driver' => 'local', 'root' => $GLOBALS['LARAVEL_CONFIG']['fluxfiles.disks']['local']['root'], 'url' => '/storage']]] + $aiCfg,
            fn () => freshController()->diskDoctor(new Request('GET', ['disk' => 'local'], bearer(['perms' => $perms], 'ai-doc'))))->getData()['data'];
        $d = $get(['read', 'write']);
        assertEqual(['configured' => true, 'provider' => 'claude', 'model' => 'claude-sonnet-4-5'], $d['ai']);
        assertEqual(0, SmokeAiTransport::$calls, 'no network call');
        assertTrue(!str_contains((string) json_encode($d), 'SMOKESECRET'), 'no key');
        $none = withConfig(['fluxfiles.ai_provider' => ''], fn () => freshController()->diskDoctor(new Request('GET', ['disk' => 'local'], bearer(['perms' => ['read', 'write']], 'ai-doc2'))))->getData()['data'];
        assertTrue(!array_key_exists('ai', $none), 'no provider: no ai field');
    });
    test('fluxfiles:doctor --ai / --cheap: signature, ok line, failing transport exits non-zero, key and base URL never printed', function () use ($ffTmp, $aiCfg, $aiOk, $aiAuth, $aiBind) {
        require_once __DIR__ . '/../src/Console/DoctorCommand.php';
        $cmd = new \FluxFiles\Laravel\Console\DoctorCommand();
        $sig = (new ReflectionProperty($cmd, 'signature'))->getValue($cmd);
        assertTrue(str_contains($sig, '{--ai') && str_contains($sig, '{--cheap'), 'signature has --ai and --cheap');
        $disks = ['fluxfiles.disks' => ['local' => ['driver' => 'local', 'root' => $ffTmp . '/site/storage/app/private']]];
        $run = function (array $opts, array $cfg) use ($disks): array {
            \Illuminate\Console\Command::$opts = ['no-probe' => true] + $opts;
            $c = new \FluxFiles\Laravel\Console\DoctorCommand();
            $code = withConfig($cfg + $disks, fn () => $c->handle());
            return [$code, implode("\n", $c->out)];
        };
        // Without --ai nothing is called.
        $aiBind($aiOk);
        [, $out] = $run([], $aiCfg);
        assertEqual(0, SmokeAiTransport::$calls);
        assertTrue(!str_contains($out, ' ai - '), 'no ai line without --ai');
        // --ai, healthy.
        [, $out] = $run(['ai' => true], $aiCfg);
        assertEqual(1, SmokeAiTransport::$calls, 'one vision call');
        assertTrue(str_contains($out, 'OK    ai - claude/claude-sonnet-4-5'), $out);
        // --ai --cheap: the model lookup, not a vision POST.
        $aiBind(['status' => 200, 'headers' => [], 'body' => json_encode(['id' => 'claude-sonnet-4-5'])]);
        [, $out] = $run(['ai' => true, 'cheap' => true], $aiCfg);
        assertTrue(str_contains($out, 'ai - ') && !str_contains($out, 'FAIL  ai'), $out);
        // Failing transport whose error names the gateway host (config URL, then env-only URL).
        $netErr = ['status' => 0, 'headers' => [], 'body' => '', 'error' => 'Failed to connect to llm.internal.example port 8443: Connection refused'];
        foreach ([['fluxfiles.ai_base_url' => 'https://llm.internal.example:8443'], ['fluxfiles.ai_base_url' => '']] as $i => $urlCfg) {
            $aiBind($netErr);
            if ($i === 1) { $_ENV['FLUXFILES_AI_BASE_URL'] = 'https://llm.internal.example:8443'; }
            try {
                [$code, $out] = $run(['ai' => true], $urlCfg + $aiCfg);
            } finally {
                unset($_ENV['FLUXFILES_AI_BASE_URL']);
            }
            assertEqual(1, $code, 'a failed AI test fails the command');
            assertTrue(str_contains($out, 'FAIL  ai - ') && str_contains($out, 'fix: '), $out);
            assertTrue(str_contains($out, '<host>'), 'host replaced: ' . $out);
            assertTrue(!str_contains($out, 'SMOKESECRET') && !str_contains($out, 'llm.internal.example'), 'no key/base URL/host printed: ' . $out);
        }
        // Not configured.
        [$code, $out] = $run(['ai' => true], ['fluxfiles.ai_provider' => ''] + $aiCfg);
        assertEqual(1, $code);
        assertTrue(str_contains($out, 'ai_not_configured'), $out);
    });
    test('ai/test: ?disk= in the query string cannot override the body (core reads the body only)', function () use ($aiCfg, $aiOk, $aiBind) {
        $aiBind($aiOk);
        $r = withConfig($aiCfg, fn () => freshController()->aiTest(new Request('GET', ['disk' => 'other'], bearer(['perms' => ['read', 'write']], 'ai-q'), null, 'https://app.example.com', [], 'api/fm/ai/test')));
        assertEqual(200, $r->getStatusCode(), 'GET stub has no JSON body: falls back to the default disk');
        assertEqual(1, SmokeAiTransport::$calls);
    });
    test('AiTaggerFactory: a transport bound under fluxfiles.ai_transport is used, none bound uses the default', function () use ($aiCfg, $aiOk, $aiBind) {
        $aiBind($aiOk);
        $t = withConfig($aiCfg, fn () => \FluxFiles\Laravel\AiTaggerFactory::make());
        assertTrue($t instanceof \FluxFiles\AiTagger, 'tagger built');
        $t->testConnection();
        assertEqual(1, SmokeAiTransport::$calls, 'bound transport carried the call');
        unset($GLOBALS['LARAVEL_BINDINGS'][\FluxFiles\Laravel\AiTaggerFactory::TRANSPORT_KEY]);
        assertTrue(withConfig($aiCfg, fn () => \FluxFiles\Laravel\AiTaggerFactory::make()) instanceof \FluxFiles\AiTagger, 'default transport');
        assertEqual(null, withConfig(['fluxfiles.ai_provider' => ''], fn () => \FluxFiles\Laravel\AiTaggerFactory::make()));
    });
}

// ── `artisan about` section ──────────────────────────────────────────────
require_once __DIR__ . '/../src/About.php';

test('About::data() lists the report by driver and leaks no secrets', function () {
    $data = withConfig([
        'fluxfiles.storage_backend' => 'db',
        'fluxfiles.disks' => ['media' => ['driver' => 's3', 'bucket' => 'leaky-bucket', 'key' => 'AKIALEAKY', 'secret' => 'LEAKY-SECRET', 'endpoint' => 'https://u:p@minio.internal']],
    ], fn () => \FluxFiles\Laravel\About::data());
    assertTrue(is_array($data) && $data !== [], 'non-empty');
    foreach ($data as $k => $v) {
        assertTrue(is_string($k) && is_string($v), 'label => string');
    }
    if (class_exists(\FluxFiles\AboutInfo::class)) {
        assertEqual('db', $data['Storage backend']);
        assertEqual('media (s3)', $data['Disks']);
    }
    $blob = json_encode($data);
    foreach (['leaky-bucket', 'AKIALEAKY', 'LEAKY-SECRET', 'minio.internal'] as $needle) {
        assertTrue(strpos($blob, $needle) === false, "leaked {$needle}");
    }
});

test('About::register() is a no-op without AboutCommand and the provider calls it', function () {
    \FluxFiles\Laravel\About::register();   // must not throw on any Laravel
    $provider = file_get_contents(__DIR__ . '/../src/FluxFilesServiceProvider.php');
    assertTrue(strpos($provider, 'About::register();') !== false, 'provider registers the about section');
    assertTrue(strpos(file_get_contents(__DIR__ . '/../src/About.php'), 'class_exists(\\Illuminate\\Foundation\\Console\\AboutCommand::class)') !== false, 'guarded by class_exists');
});

// ── E-mail notices on Laravel: the app's own mailer (Mail::raw) by default ──
if (interface_exists(\FluxFiles\Mail\MailTransportInterface::class)) {
    eval('namespace Illuminate\Support\Facades; if (!class_exists(Mail::class, false)) { final class Mail {
        public static array $sent = []; public static ?string $failWith = null; public static array $mailers = [];
        public static function getFacadeRoot(): object { return new MailFake(null); }
        public static function mailer(string $name): object { self::$mailers[] = $name; return new MailFake($name); }
    } final class MailFake { public function __construct(private ?string $mailer) {}
        public function raw(string $text, callable $cb): void { if (Mail::$failWith !== null) { throw new \RuntimeException(Mail::$failWith); }
            $m = new MailMsg(); $cb($m); Mail::$sent[] = ["mailer" => $this->mailer, "text" => $text] + $m->d; } }
    final class MailMsg { public array $d = ["headers" => []];
        public function to($a) { $this->d["to"] = $a; return $this; } public function subject($s) { $this->d["subject"] = $s; return $this; }
        public function from($a, $n = null) { $this->d["from"] = [$a, $n]; return $this; } public function replyTo($a) { $this->d["reply_to"] = $a; return $this; }
        public function getSymfonyMessage() { $o = $this; return new class($o) { public function __construct(private object $o) {} public function getHeaders() { $o = $this->o; return new class($o) { public function __construct(private object $o) {} public function addTextHeader($k, $v) { $this->o->d["headers"][$k] = $v; } }; } }; } } }');
    require_once __DIR__ . '/../src/LaravelMailTransport.php';
    require_once __DIR__ . '/../src/MailerResolver.php';

    test('notices: Laravel transport sends through Mail::raw with recipients, subject, Reply-To, auto headers, the display name', function () {
        \Illuminate\Support\Facades\Mail::$sent = [];
        $GLOBALS['LARAVEL_CONFIG']['mail.from.address'] = 'app@acme.test';
        (new \FluxFiles\Laravel\LaravelMailTransport())->send(new \FluxFiles\Mail\MailMessage(['ops@acme.test'], 'New files', 'a.pdf', 'Acme', 'help@acme.test'));
        $m = \Illuminate\Support\Facades\Mail::$sent[0];
        assertEqual(['ops@acme.test'], $m['to']);
        assertEqual('New files', $m['subject']);
        assertEqual('a.pdf', $m['text']);
        assertEqual(['app@acme.test', 'Acme'], $m['from'], 'the app mail.from address, the notice display name');
        assertEqual('help@acme.test', $m['reply_to']);
        assertEqual('auto-generated', $m['headers']['Auto-Submitted'] ?? null);
        assertEqual(null, $m['mailer'], 'the default mailer');
    });
    test('notices: FLUXFILES_LARAVEL_MAILER picks a named mailer; a mailer error becomes a scrubbed MailException', function () {
        \Illuminate\Support\Facades\Mail::$sent = [];
        (new \FluxFiles\Laravel\LaravelMailTransport('ses'))->send(new \FluxFiles\Mail\MailMessage(['ops@acme.test'], 's', 't'));
        assertEqual('ses', \Illuminate\Support\Facades\Mail::$sent[0]['mailer']);
        \Illuminate\Support\Facades\Mail::$failWith = 'Connection refused for user ops@acme.test with key ' . 'sk_' . 'live_ABCDEFGHIJKLMNOPQRSTUVWXYZ012345';   // built at runtime: a fake key, kept out of push scanners
        try {
            (new \FluxFiles\Laravel\LaravelMailTransport())->send(new \FluxFiles\Mail\MailMessage(['ops@acme.test'], 's', 't'));
            throw new \RuntimeException('expected MailException');
        } catch (\FluxFiles\Mail\MailException $e) {
            assertTrue(str_contains($e->getMessage(), 'laravel_mail') && !str_contains($e->getMessage(), 'ops@acme.test') && !str_contains($e->getMessage(), 'sk_live_ABCDEFGH'), $e->getMessage());
        } finally {
            \Illuminate\Support\Facades\Mail::$failWith = null;
        }
    });
    test('notices: the controller picks Laravel mail by default, an explicit FLUXFILES_MAIL_TRANSPORT wins, and the public routes get it', function () {
        $ref = new \ReflectionMethod(\FluxFiles\Laravel\Http\Controllers\FluxFilesController::class, 'mailer');
        $ref->setAccessible(true);
        $ctrl = (new \ReflectionClass(\FluxFiles\Laravel\Http\Controllers\FluxFilesController::class))->newInstanceWithoutConstructor();
        assertEqual('laravel_mail', $ref->invoke($ctrl)->name());
        $_ENV['FLUXFILES_MAIL_TRANSPORT'] = 'log';
        try { assertEqual('log', $ref->invoke($ctrl)->name()); } finally { unset($_ENV['FLUXFILES_MAIL_TRANSPORT']); }
        $src = (string) file_get_contents(__DIR__ . '/../src/Http/Controllers/FluxFilesController.php');
        assertTrue(str_contains($src, "fn () => \$this->mailer()\n        );") || str_contains($src, "fn () => \$this->mailer()\n"), 'publicContext() injects a lazy resolver');
        $notify = substr($src, strpos($src, 'private function notify('), 2500);
        assertEqual(0, substr_count($notify, 'MailTransportFactory::fromEnv'), 'notify routes go through mailer()');
    });

    // fluxfiles:notify-run (design INTAKE-DOCUMENT-REQUESTS §11). Needs a core that ships the sweep.
    if (class_exists(\FluxFiles\NotifyScheduler::class) && interface_exists(\FluxFiles\NotifyProviderInterface::class)) {
        require_once __DIR__ . '/../src/Console/NotifyRunCommand.php';
        eval('namespace FluxFiles\Laravel\Tests; final class FakeNotifyIntake implements \FluxFiles\ModuleInterface, \FluxFiles\NotifyProviderInterface {
            public static array $seen = []; public static array $prefixes = []; public static bool $fail = false;
            public static function id(): string { return "intake"; }
            public static function claim(): string { return "allow_intake"; }
            public function runNotify(\FluxFiles\DiskManager $dm, \FluxFiles\Claims $c, string $disk, ?\FluxFiles\Mail\MailTransportInterface $m, bool $dry, int $max, string $secret, ?callable $audit = null): array {
                self::$prefixes[] = $c->pathPrefix;
                if (self::$fail) { throw new \RuntimeException("storage down"); }
                self::$seen = ["claims" => $c, "disk" => $disk, "dry" => $dry, "max" => $max, "mailer" => $m !== null ? $m->name() : null];
                return ["sent" => $dry ? 0 : 3, "coalesced" => 1, "rate_limited" => 0, "truncated" => false, "items" => []];
            }
            public function mute(\FluxFiles\DiskManager $dm, \FluxFiles\Claims $c, string $disk, string $jti, bool $muted): array { return []; }
        }');
        $notifyRun = function (array $opts, array $cfg = []) use ($ffTmp): array {
            $root = $ffTmp . '/notify-disk';
            @mkdir($root, 0775, true);
            $base = [
                'fluxfiles.disks' => ['local' => ['driver' => 'local', 'root' => $root]],
            ];
            \Illuminate\Console\Command::$opts = $opts + ['disk' => 'local', 'prefix' => [], 'prefixes-file' => '', 'discover' => false, 'dry-run' => false, 'max' => '50'];
            \FluxFiles\Laravel\Tests\FakeNotifyIntake::$prefixes = [];
            \FluxFiles\ModuleRegistry::register('intake', \FluxFiles\Laravel\Tests\FakeNotifyIntake::class);
            \FluxFiles\ModuleRegistry::setLicenseResolver(static fn () => new class implements \FluxFiles\LicenseCheckInterface {
                public function licensed(string $module): bool { return true; }
                public function status(): string { return 'active'; }
                public function info(): array { return []; }
            });
            try {
                $cmd = new \FluxFiles\Laravel\Console\NotifyRunCommand();
                $code = withConfig($cfg + $base, fn () => $cmd->handle());
                return [$code, $cmd->out];
            } finally {
                \FluxFiles\ModuleRegistry::reset();
                \FluxFiles\ModuleRegistry::setLicenseResolver(null);
            }
        };
        test('notify-run: registered, claims carry gates/disk/prefix only, mail through the shared resolver', function () use ($notifyRun) {
            assertTrue(str_contains((string) file_get_contents(__DIR__ . '/../src/FluxFilesServiceProvider.php'), 'Console\NotifyRunCommand::class'), 'registered in the provider');
            [$code, $out] = $notifyRun(['prefix' => ['/t1/'], 'max' => '7']);
            assertEqual(0, $code, implode("\n", $out));
            $seen = \FluxFiles\Laravel\Tests\FakeNotifyIntake::$seen;
            assertEqual([], $seen['claims']->notifyTo);
            assertEqual('t1', $seen['claims']->pathPrefix);
            assertEqual(7, $seen['max']);
            assertEqual('laravel_mail', $seen['mailer']);
            assertTrue(str_contains(implode("\n", $out), 'swept 1 store, sent 3'), implode("\n", $out));
        });
        test('notify-run: --prefix is repeatable, --prefixes-file adds lines, --discover walks a local disk', function () use ($notifyRun, $ffTmp) {
            [$code] = $notifyRun(['prefix' => ['a', 'b/c']]);
            assertEqual(0, $code); assertEqual(['a', 'b/c'], \FluxFiles\Laravel\Tests\FakeNotifyIntake::$prefixes);
            $f = $ffTmp . '/prefixes.txt';
            file_put_contents($f, "# tenants\nusers/1\n\nusers/2\n");
            $notifyRun(['prefix' => ['x'], 'prefixes-file' => $f]);
            assertEqual(['x', 'users/1', 'users/2'], \FluxFiles\Laravel\Tests\FakeNotifyIntake::$prefixes);
            assertEqual(1, $notifyRun(['prefixes-file' => $ffTmp . '/missing.txt'])[0]);
            @mkdir($ffTmp . '/notify-disk/users/9/_fluxfiles', 0775, true);
            file_put_contents($ffTmp . '/notify-disk/users/9/_fluxfiles/intakes.json', '{}');
            [$code, $out] = $notifyRun(['discover' => true]);
            assertEqual(0, $code, implode("\n", $out)); assertEqual(['users/9'], \FluxFiles\Laravel\Tests\FakeNotifyIntake::$prefixes);
        });
        test('notify-run: a short secret is a clear error, a failing store exits 2 without a stack dump', function () use ($notifyRun) {
            [$code, $out] = $notifyRun([], ['fluxfiles.secret' => 'short']);
            assertEqual(1, $code); assertTrue(str_contains(implode("\n", $out), 'FLUXFILES_SECRET'), implode("\n", $out));
            \FluxFiles\Laravel\Tests\FakeNotifyIntake::$fail = true;
            try { [$code, $out] = $notifyRun(['prefix' => ['t1']]); } finally { \FluxFiles\Laravel\Tests\FakeNotifyIntake::$fail = false; }
            assertEqual(2, $code); assertTrue(str_contains(implode("\n", $out), "Store 't1' failed"), implode("\n", $out));
            assertTrue(!str_contains(implode("\n", $out), '#0'), 'no stack trace');
        });
        test('notify-run: --dry-run sends nothing; a bad --max or unknown disk fails fast', function () use ($notifyRun) {
            [$code, $out] = $notifyRun(['dry-run' => true]);
            assertEqual(0, $code); assertEqual(true, \FluxFiles\Laravel\Tests\FakeNotifyIntake::$seen['dry']);
            assertTrue(str_contains(implode("\n", $out), 'Dry run'), implode("\n", $out));
            assertEqual(1, $notifyRun(['max' => 'abc'])[0]);
            assertEqual(1, $notifyRun(['disk' => 'nope'])[0]);
        });
        test('notify-run: no module installed is a clean failure, not a crash', function () use ($notifyRun, $ffTmp) {
            \Illuminate\Console\Command::$opts = ['disk' => 'local', 'prefix' => [], 'prefixes-file' => '', 'discover' => false, 'dry-run' => false, 'max' => '50'];
            \FluxFiles\ModuleRegistry::reset();
            $cmd = new \FluxFiles\Laravel\Console\NotifyRunCommand();
            $code = withConfig(['fluxfiles.disks' => ['local' => ['driver' => 'local', 'root' => $ffTmp . '/notify-disk']]], fn () => $cmd->handle());
            assertEqual(1, $code, implode("\n", $cmd->out));
        });
    }
}


test('review 2026-12-11 A5: every handler error is the JSON envelope (non-API errors no longer escape)', function () {
    $c = freshController();
    $fail = (new \ReflectionClass($c))->getMethod('failure');
    $fail->setAccessible(true);
    $r = $fail->invoke($c, new \TypeError('array given'));
    assertEqual([400, 'invalid_param'], [$r->getStatusCode(), $r->getData()['error_code'] ?? null]);
    $r = $fail->invoke($c, \League\Flysystem\PathTraversalDetected::forPath('../x'));
    assertEqual([400, 'name_invalid'], [$r->getStatusCode(), $r->getData()['error_code'] ?? null]);
    $r = $fail->invoke($c, new \RuntimeException('SQLSTATE secret'));
    assertEqual([500, 'server_error'], [$r->getStatusCode(), $r->getData()['error_code'] ?? null], 'through serverError()');
    $r = $fail->invoke($c, new \FluxFiles\ApiException('Nope', 409, 'name_conflict', ['name' => 'a']));
    assertEqual([409, 'name_conflict'], [$r->getStatusCode(), $r->getData()['error_code'] ?? null]);
    $src = (string) file_get_contents(__DIR__ . '/../src/Http/Controllers/FluxFilesController.php');
    assertEqual(0, preg_match('/catch \(ApiException \$e\) \{\s*return \$this->error\(\$e->getMessage\(\), \$e->getHttpCode\(\), \$e->getErrorCode\(\), \$e->getErrorParams\(\)\);\s*\}(?!\s*catch)/', $src),
        'a handler that only catches ApiException');
});

test('review 2026-12-11 A2: rate buckets use core\'s per-tenant key; no_file code', function () {
    $src = (string) file_get_contents(__DIR__ . '/../src/Http/Controllers/FluxFilesController.php');
    assertEqual(2, substr_count($src, '$this->checkRate(\FluxFiles\RateLimiterFactory::keyFor($claims),'), 'generic + dedicated buckets');
    assertEqual(0, substr_count($src, '$this->checkRate($claims->userId,'), 'no userId-only key left');
    assertTrue(str_contains($src, "throw new ApiException('No file uploaded', 400, 'no_file');"), 'no_file code');
});

test('activation UX: the provider registers <storage_path>/modules with the module autoloader', function () {
    $src = (string) file_get_contents(__DIR__ . '/../src/FluxFilesServiceProvider.php');
    assertTrue(str_contains($src, "config('fluxfiles.storage_path'"), 'reads storage_path');
    assertTrue(str_contains($src, "\FluxFiles\ModuleAutoloader::register([rtrim(\$storagePath, '/\\\\') . '/modules/'])"), 'registers <storage_path>/modules/');
});

// ══ Module dual path (docs/design/MODULE-CONTRACT-DESIGN.md, Transition step 5) ══
// The same request reaches a level-1 module by name and a level-2 module through its interface
// with a ModuleHost, and both record the same values. The level-1 half also runs against the
// core floor composer.json declares (scripts/check-adapter-core-floor.sh), where there is no
// ModuleHost at all: that is the proof the by-name fallback is intact.
require_once __DIR__ . '/module-dual-path-fixtures.php';

/** Run one module route of the adapter with $class registered as that module. */
function dualCall(array $route, string $class, ?array $tokenOver = null, ?callable $license = null): array
{
    \FluxFiles\ModuleRegistry::reset();
    \FluxFiles\ModuleRegistry::register($route['id'], $class);
    \FluxFiles\ModuleRegistry::setLicenseResolver($license ?? static fn () => new \FxDual\LicAll());
    \FxDual\Rec::reset();
    try {
        $ctrl = freshController();
        $hdr = bearer(($tokenOver ?? $route['tok']) + ['rate_read' => 900, 'rate_write' => 900]);
        $resp = $ctrl->{$route['lv']}(new Request($route['verb'], $route['req'], $hdr, null, 'https://app.example.com', [], 'api/fm/x'));
        return [$resp->getStatusCode(), $resp->getData(), \FxDual\Rec::normalized($GLOBALS['LARAVEL_CONFIG']['fluxfiles.secret'])];
    } finally {
        \FluxFiles\ModuleRegistry::reset();
        \FluxFiles\ModuleRegistry::setLicenseResolver(null);
    }
}

test('dual path: a level-1 module is called by name on every module route, with the old values', function () {
    foreach (\FxDual\routes() as $r) {
        if ($r['id'] === 'versioning' && !interface_exists(\FluxFiles\Module\VersionHooks::class)) {
            continue; // an old core names the versioning class itself while building the FileManager
        }
        [$status, $body, $calls] = dualCall($r, $r['l1']);
        assertEqual(200, $status, "{$r['label']} status: " . json_encode($body));
        assertEqual(1, count($calls), "{$r['label']}: one module call: " . json_encode($calls));
        assertEqual($r['name'], $calls[0][0], "{$r['label']} by-name method");
        assertTrue(($body['data']['ok'] ?? null) === 1 || isset($body['data']), "{$r['label']} returns the module's data");
    }
});

test('dual path: a level-2 module gets a ModuleHost for the same request and records the same values', function () {
    if (!interface_exists(\FluxFiles\Module\WebhookEvents::class)) {
        return; // core older than the module API level: the adapter has only the by-name path
    }
    $n = 0;
    foreach (\FxDual\routes() as $r) {
        if ($r['l2'] === null) {
            continue;
        }
        $n++;
        [$s1, $b1, $c1] = dualCall($r, $r['l1']);
        [$s2, $b2, $c2] = dualCall($r, $r['l2']);
        assertEqual(200, $s2, "{$r['label']} level-2 status: " . json_encode($b2));
        assertEqual($c1, $c2, "{$r['label']}: same request, same recorded values");
        assertEqual($b1['data'], $b2['data'], "{$r['label']}: same response data");
        assertEqual('u1', \FxDual\Rec::$hostUser, "{$r['label']}: the host carries the request's claims");
        assertEqual(1, \FxDual\Rec::$hostCalls, "{$r['label']}: dispatched through the interface exactly once");
    }
    assertTrue($n >= 20, "walked the level-2 routes ({$n})");
});

test('dual path: an installed module with neither the interface nor the method answers 501 module_update_required', function () {
    foreach (\FxDual\routes() as $r) {
        \FxDual\Bare::$id = $r['id'];
        [$status, $body, $calls] = dualCall($r, \FxDual\Bare::class);
        assertEqual(501, $status, "{$r['label']} status");
        assertEqual('module_update_required', $body['error_code'] ?? null, "{$r['label']} code");
        assertEqual($r['id'], $body['error_params']['module'] ?? null, "{$r['label']} names the module");
    }
});

test('dual path: the gate order is unchanged (not installed 501, unlicensed 402, then the claim 403)', function () {
    $r = ['label' => 'versions', 'id' => 'versioning', 'lv' => 'versions', 'verb' => 'GET', 'req' => ['disk' => 'local', 'path' => 'a'], 'tok' => []];
    // Not installed.
    \FluxFiles\ModuleRegistry::reset();
    \FluxFiles\ModuleRegistry::register('versioning', 'FxDual\\DefinitelyMissing');
    $resp = freshController()->versions(new Request('GET', $r['req'], bearer(['rate_read' => 900]), null, 'https://app.example.com', [], 'api/fm/x'));
    assertEqual(['module_not_installed', 501], [$resp->getData()['error_code'] ?? null, $resp->getStatusCode()], 'not installed');
    // Installed, no licence: the module never runs.
    \FluxFiles\ModuleRegistry::reset();
    \FluxFiles\ModuleRegistry::register('versioning', \FxDual\L1Versioning::class);
    \FluxFiles\ModuleRegistry::setLicenseResolver(static fn () => new \FluxFiles\NoLicense());
    \FxDual\Rec::reset();
    try {
        $resp = freshController()->versions(new Request('GET', $r['req'], bearer(['rate_read' => 900]), null, 'https://app.example.com', [], 'api/fm/x'));
        assertEqual(402, $resp->getStatusCode(), 'unlicensed');
        assertEqual([], \FxDual\Rec::$calls, 'the module did not run');
    } finally {
        \FluxFiles\ModuleRegistry::reset();
        \FluxFiles\ModuleRegistry::setLicenseResolver(null);
    }
});

test('dual path: a class with the interface but no declared level stays on the by-name path; a future level is refused', function () {
    if (!class_exists(\FxDual\ShareHalf::class)) {
        return; // core without the module interfaces
    }
    $list = ['label' => 'share list', 'id' => 'share', 'lv' => 'shareList', 'verb' => 'GET', 'req' => ['disk' => 'local'], 'tok' => []];
    [$status, , $calls] = dualCall($list, \FxDual\ShareHalf::class);
    assertEqual(200, $status, 'status');
    assertEqual([['listShares', ['local']]], $calls, 'level 1 by name, the *WithHost twin never ran');
    [$status, $body, $calls] = dualCall($list, \FxDual\ShareFuture::class);
    assertEqual([501, 'core_update_required', []], [$status, $body['error_code'] ?? null, $calls], 'a module from the future does not run');
});

test('dual path: the on-demand virus scan takes the same scanPath at both levels, and 501s without it', function () {
    $r = ['label' => 'virus scan', 'id' => 'virus', 'lv' => 'virusScan', 'verb' => 'POST', 'req' => ['disk' => 'local', 'path' => 'nothing.txt'], 'tok' => ['allow_virus_scan' => true]];
    [$status, $body] = dualCall($r, \FxDual\BareVirus::class);
    assertEqual([501, 'module_update_required'], [$status, $body['error_code'] ?? null], 'bare module');
    // A real scanner passes the gate: the next failure is the (missing) file, not the dispatch.
    foreach (array_filter([\FxDual\L1Virus::class, class_exists(\FxDual\L2Virus::class) ? \FxDual\L2Virus::class : null]) as $class) {
        [$status, $body] = dualCall($r, $class);
        assertTrue(($body['error_code'] ?? '') !== 'module_update_required' && $status !== 501, "{$class} passes the gate: " . json_encode($body));
    }
});

/** An upload of $name with $content under a token that asks for scanning. */
function dualUpload(string $class, string $name, array $tokenOver): array
{
    global $ffTmp;
    \FluxFiles\ModuleRegistry::reset();
    \FluxFiles\ModuleRegistry::register('virus', $class);
    \FluxFiles\ModuleRegistry::setLicenseResolver(static fn () => new \FxDual\LicAll());
    \FxDual\Rec::reset();
    try {
        $tmp = tempnam($ffTmp, 'sc');
        file_put_contents($tmp, 'scan-me-' . uniqid());
        $file = new class($tmp, $name) {
            public function __construct(private string $tmp, private string $name) {}
            public function getClientOriginalName(): string { return $this->name; }
            public function getMimeType(): string { return 'text/plain'; }
            public function getRealPath(): string { return $this->tmp; }
            public function getError(): int { return UPLOAD_ERR_OK; }
            public function getSize(): int { return (int) filesize($this->tmp); }
        };
        $hdr = bearer($tokenOver + ['perms' => ['read', 'write'], 'prefix' => 'scanned', 'rate_write' => 900, 'rate_read' => 900]);
        $resp = freshController()->upload(new Request('POST', ['disk' => 'local', 'path' => ''], $hdr, null, 'https://app.example.com', ['file' => $file], 'api/fm/upload'));
        return [$resp->getStatusCode(), $resp->getData(), \FxDual\Rec::normalized('')];
    } finally {
        \FluxFiles\ModuleRegistry::reset();
        \FluxFiles\ModuleRegistry::setLicenseResolver(null);
    }
}

test('dual path: scanning stays fail-closed through the adapter (a scanner that cannot scan refuses the write)', function () use ($ffTmp) {
    $over = ['allow_virus_scan' => true];
    foreach (array_filter([\FxDual\L1Virus::class, class_exists(\FxDual\L2Virus::class) ? \FxDual\L2Virus::class : null]) as $class) {
        $name = 'ok-' . substr(md5($class), 0, 6) . '.txt';
        [$status, $body, $calls] = dualUpload($class, $name, $over);
        assertEqual(200, $status, "{$class} upload: " . json_encode($body));
        assertEqual(['scanPath'], array_column($calls, 0), "{$class} scanned the file it was handed");
        assertTrue(is_file($ffTmp . '/disk/scanned/' . $name), "{$class} stored the scanned file");
    }
    [$status, $body] = dualUpload(\FxDual\BareVirus::class, 'unscanned.txt', $over);
    assertTrue($status >= 400, 'a scanner that cannot scan does not let the file through: ' . json_encode($body));
    assertTrue(!is_file($ffTmp . '/disk/scanned/unscanned.txt'), 'the file was not stored');
    if (interface_exists(\FluxFiles\Module\WebhookEvents::class)) {
        assertEqual([501, 'module_update_required'], [$status, $body['error_code'] ?? null], 'a clear 501, not a 500');
    }
});

test('dual path: a webhook reaches a level-1 module by name and a level-2 module with its ModuleHost', function () {
    if (!interface_exists(\FluxFiles\Module\WebhookEvents::class)) {
        return; // an old core names the webhooks class itself
    }
    $over = ['allow_webhooks' => true, 'webhook_url' => 'https://hooks.acme.com/flux', 'perms' => ['read', 'write']];
    $run = function (string $class) use ($over): array {
        \FluxFiles\ModuleRegistry::reset();
        \FluxFiles\ModuleRegistry::register('webhooks', $class);
        \FluxFiles\ModuleRegistry::setLicenseResolver(static fn () => new \FxDual\LicAll());
        \FxDual\Rec::reset();
        try {
            $hdr = bearer($over + ['rate_write' => 900, 'prefix' => 'wh']);
            $resp = freshController()->mkdir(new Request('POST', ['disk' => 'local', 'path' => 'hook-' . uniqid()], $hdr, null, 'https://app.example.com', [], 'api/fm/mkdir'));
            return [$resp->getStatusCode(), \FxDual\Rec::normalized(''), \FxDual\Rec::$hostUser];
        } finally {
            \FluxFiles\ModuleRegistry::reset();
            \FluxFiles\ModuleRegistry::setLicenseResolver(null);
        }
    };
    [$status, $calls] = $run(\FxDual\L1Webhooks::class);
    assertEqual(200, $status, 'mkdir');
    assertEqual('dispatch', $calls[0][0] ?? null, 'level 1 by name');
    assertEqual('mkdir', $calls[0][1][0] ?? null, 'the event');
    if (!class_exists(\FxDual\L2Webhooks::class)) {
        return;
    }
    [$status, $calls2, $hostUser] = $run(\FxDual\L2Webhooks::class);
    assertEqual(200, $status, 'mkdir (level 2)');
    assertEqual('dispatch', $calls2[0][0] ?? null, 'level 2 through dispatchWithHost');
    assertEqual('mkdir', $calls2[0][1][0] ?? null, 'the same event');
    assertEqual(array_keys($calls[0][1][1]), array_keys($calls2[0][1][1]), 'the same context shape');
    assertEqual(1, count($calls2), 'delivered once (at-most-once)');
    assertEqual('u1', $hostUser, 'the module got a working ModuleHost for this request');
    // A module with neither entry point is a quiet no-op, never a failed write.
    \FxDual\Bare::$id = 'webhooks';
    [$status] = $run(\FxDual\Bare::class);
    assertEqual(200, $status, 'a too-old webhooks module does not break the write');
});

test('dual path: audit export gates (501) before the stream starts, then streams through the module', function () {
    $ctrl = freshController();
    $req = new Request('GET', ['format' => 'csv'], bearer(['perms' => ['read', 'audit'], 'rate_read' => 900]), null, 'https://app.example.com', [], 'api/fm/audit/export');
    foreach ([[\FxDual\Bare::class, true], [\FxDual\L1AuditExport::class, false], [class_exists(\FxDual\L2AuditExport::class) ? \FxDual\L2AuditExport::class : null, false]] as [$class, $bare]) {
        if ($class === null) {
            continue;
        }
        \FxDual\Bare::$id = 'audit-export';
        \FluxFiles\ModuleRegistry::reset();
        \FluxFiles\ModuleRegistry::register('audit-export', $class);
        \FluxFiles\ModuleRegistry::setLicenseResolver(static fn () => new \FxDual\LicAll());
        \FxDual\Rec::reset();
        try {
            $resp = $ctrl->auditExport($req);
            if ($bare) {
                assertEqual([501, 'module_update_required'], [$resp->getStatusCode(), $resp->getData()['error_code'] ?? null], 'refused before streaming');
                continue;
            }
            assertEqual([], \FxDual\Rec::$calls, 'nothing ran before the response is consumed');
            ($resp->content)();
            $c = \FxDual\Rec::normalized('');
            assertEqual('export', $c[0][0] ?? null, "{$class} export ran");
            assertEqual(['csv'], array_values(array_filter($c[0][1], 'is_string')), "{$class} got the format");
        } finally {
            \FluxFiles\ModuleRegistry::reset();
            \FluxFiles\ModuleRegistry::setLicenseResolver(null);
        }
    }
});

test('dual path: the level-2 probe is true at the adapter\'s declared core floor', function () {
    $has = \FluxFiles\Laravel\ModuleBridge::coreHasHost();
    assertEqual(interface_exists(\FluxFiles\Module\WebhookEvents::class), $has, 'the probe is the complete-interface check');
    if (getenv('FLUXFILES_CORE_AUTOLOAD')) { // scripts/check-adapter-core-floor.sh
        assertTrue($has, 'the floor core (>= 1.17.0) has level 2, so the level-1 fallback is only for a host that loads an older core');
    }
});

test('dual path: retention/fixity need the released interface, a module with only the method is 501', function () {
    foreach (['retention run' => \FxDual\MethodOnlyLegalHold::class, 'fixity check' => \FxDual\MethodOnlyAuditExport::class] as $label => $class) {
        $r = array_values(array_filter(\FxDual\routes(), static fn ($x) => $x['label'] === $label))[0];
        [$status, $body, $calls] = dualCall($r, $class);
        assertEqual([501, 'module_update_required', []], [$status, $body['error_code'] ?? null, $calls], $label);
    }
});

test('dual path: the on-demand virus scan keeps the gate (402 unlicensed, 403 without the claim, 501 not installed)', function () {
    $r = ['label' => 'virus scan', 'id' => 'virus', 'lv' => 'virusScan', 'verb' => 'POST', 'req' => ['disk' => 'local', 'path' => 'nothing.txt'], 'tok' => ['allow_virus_scan' => true]];
    [$status, $body, $calls] = dualCall($r, \FxDual\L1Virus::class, null, static fn () => new \FluxFiles\NoLicense());
    assertEqual([402, []], [$status, $calls], 'unlicensed: ' . json_encode($body));
    [$status, $body, $calls] = dualCall($r, \FxDual\L1Virus::class, ['perms' => ['read', 'write']]);
    assertEqual([403, 'allow_virus_scan_forbidden', []], [$status, $body['error_code'] ?? null, $calls], 'claim missing');
    [$status, $body] = dualCall($r, 'FxDual\\DefinitelyMissing');
    assertEqual([501, 'module_not_installed'], [$status, $body['error_code'] ?? null], 'not installed');
});

test('dual path: the host carries the request\'s claims, the stream secret (as core), the mailer and an audit writer', function () use ($ffTmp) {
    if (!interface_exists(\FluxFiles\Module\WebhookEvents::class)) {
        return;
    }
    require_once __DIR__ . '/../src/MailerResolver.php';
    $r = array_values(array_filter(\FxDual\routes(), static fn ($x) => $x['label'] === 'intake create'))[0];
    $r['req'] += ['request' => ['send_now' => true]];
    $expect = \FluxFiles\Laravel\MailerResolver::resolve();
    [$status, $body] = dualCall($r, \FxDual\L2Intake::class);
    assertEqual(200, $status, json_encode($body));
    assertEqual('u1', \FxDual\Rec::$hostUser, 'claims');
    assertEqual($GLOBALS['LARAVEL_CONFIG']['fluxfiles.secret'], \FxDual\Rec::$hostSecret, 'secret (core parity: every route host)');
    assertEqual($expect === null ? null : get_class($expect), \FxDual\Rec::$hostMailer, 'mailer only because of request.send_now');
    $rows = array_values(array_filter(smokeAuditRows($ffTmp . '/disk'), static fn ($x) => ($x['action'] ?? '') === 'dual_probe'));
    assertTrue($rows !== [] && ($rows[count($rows) - 1]['user_id'] ?? '') === 'u1', 'host audit() lands in the audit log as the request\'s user');
    // No send_now: no transport is built for the host.
    $r['req'] = ['disk' => 'local', 'path' => 'in'];
    dualCall($r, \FxDual\L2Intake::class);
    assertEqual(null, \FxDual\Rec::$hostMailer, 'no mailer without send_now');
});

test('dual path: per-request state is reset at the top of claims() (a reused controller, Octane)', function () {
    $ctrl = freshController();
    $set = static function (string $prop, $v) use ($ctrl) { $p = new \ReflectionProperty(FluxFilesController::class, $prop); $p->setValue($ctrl, $v); };
    $get = static function (string $prop) use ($ctrl) { return (new \ReflectionProperty(FluxFilesController::class, $prop))->getValue($ctrl); };
    if (!class_exists(\FluxFiles\RequestLicense::class)) {
        $set('lastFm', null);
    } else {
        $set('requestLicense', new \FluxFiles\RequestLicense(new \FxDual\LicAll()));
    }
    $stale = (new \ReflectionMethod($ctrl, 'fileManager'))->invoke($ctrl, \FluxFiles\JwtMiddleware::handle((new FluxFilesManager())->token('old'), $GLOBALS['LARAVEL_CONFIG']['fluxfiles.secret']));
    assertTrue($get('lastFm') === $stale, 'fileManager() remembers its build');
    $ctrl->versions(new Request('GET', ['disk' => 'local', 'path' => 'x'], bearer(['rate_read' => 900], 'new'), null, 'https://app.example.com', [], 'api/fm/versions'));
    assertTrue($get('lastFm') !== $stale, 'the previous request\'s FileManager is not kept');
    assertTrue($get('requestLicense') === null || !($get('requestLicense')->get() instanceof \FxDual\LicAll), 'the previous request\'s licence is not kept');
});

echo "\n{$cyan}──────────────────────────────────────────────────{$reset}\n";
echo "  Total: " . ($passed + $failed) . "  {$green}Passed: {$passed}{$reset}  {$red}Failed: {$failed}{$reset}\n";
echo "{$cyan}──────────────────────────────────────────────────{$reset}\n\n";

exit($failed > 0 ? 1 : 0);

