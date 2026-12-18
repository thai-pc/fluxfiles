<?php

/**
 * WordPress plugin smoke test — exercises FluxFilesPlugin's pure-PHP logic
 * (token generation, BYOB token, disk-config mapping) with stubbed WordPress
 * functions, so it runs without a full WP runtime. Covers TEST-PLAN section 7 (WP).
 *
 * Usage (from repo root, after `composer install -d packages/core`):
 *   php packages/wordpress/tests/test-wp-smoke.php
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
if (!function_exists('esc_html')) { function esc_html($s) { return htmlspecialchars((string) $s, ENT_QUOTES); } }

// ── Minimal WordPress shims ────────────────────────────────────────────────
$GLOBALS['WP_OPTIONS'] = [
    'fluxfiles_secret' => 'wp-smoke-secret-key-0123456789abcdef',   // ≥32 bytes for jwt v7
];
if (!defined('WP_DEBUG')) {
    define('WP_DEBUG', true);   // FluxFilesPlugin::debugLog() only writes under WP_DEBUG
}
if (!defined('ABSPATH')) {
    define('ABSPATH', sys_get_temp_dir() . '/');   // plugin file guards with `defined('ABSPATH') || exit`
}
if (!defined('WP_CONTENT_DIR')) {
    define('WP_CONTENT_DIR', sys_get_temp_dir() . '/wp-content-' . uniqid());
}
if (!function_exists('wp_upload_dir')) {
    // A real local uploads dir: without it FluxFilesStorage is on its no-local-disk fallback.
    function wp_upload_dir($t = null, $c = true) { return ['basedir' => WP_CONTENT_DIR . '/uploads', 'baseurl' => 'http://wp.test/wp-content/uploads', 'error' => false]; }
}
if (!function_exists('get_option')) {
    function get_option($key, $default = false) { return $GLOBALS['WP_OPTIONS'][$key] ?? $default; }
}
if (!function_exists('content_url')) {
    function content_url($path = '') { return 'http://wp.test/wp-content/' . ltrim($path, '/'); }
}
if (!function_exists('wp_mkdir_p')) {
    function wp_mkdir_p($dir) { return is_dir($dir) || mkdir($dir, 0777, true); }
}
if (!function_exists('wp_generate_password')) {
    function wp_generate_password($len = 12, $special = true) { return substr(bin2hex(random_bytes($len)), 0, $len); }
}
// Hooks added through add_action() are only recorded (WP_ADDED_ACTIONS[tag][]), never fired by do_action().
$GLOBALS['WP_ADDED_ACTIONS'] = [];
if (!function_exists('add_action')) { function add_action($tag, $cb = null, ...$a) { $GLOBALS['WP_ADDED_ACTIONS'][$tag][] = $cb; } }
// Action registry for the extension-API tests: $GLOBALS['WP_ACTIONS'][tag][] = callable.
$GLOBALS['WP_ACTIONS'] = [];
if (!function_exists('do_action')) {
    function do_action($tag, ...$args) { foreach ($GLOBALS['WP_ACTIONS'][$tag] ?? [] as $cb) { $cb(...$args); } }
}
// WP_DEBUG on so the "unknown edition" _doing_it_wrong() notice is observable.
if (!defined('WP_DEBUG')) { define('WP_DEBUG', true); }
$GLOBALS['WP_DOING_IT_WRONG'] = [];
if (!function_exists('_doing_it_wrong')) {
    function _doing_it_wrong($fn, $msg, $ver) { $GLOBALS['WP_DOING_IT_WRONG'][] = [$fn, $msg, $ver]; }
}
// Minimal filter registry so we can exercise the fluxfiles_token_overrides hook.
$GLOBALS['WP_FILTERS'] = [];
if (!function_exists('add_filter')) {
    function add_filter($tag, $cb, $priority = 10, $args = 1) { $GLOBALS['WP_FILTERS'][$tag][] = $cb; if (is_object($cb)) { $GLOBALS['WP_FILTER_PRIO'][spl_object_id($cb)] = $priority; } return true; }
}
if (!function_exists('remove_filter')) { function remove_filter($tag, $cb, $prio = 10) { foreach ($GLOBALS['WP_FILTERS'][$tag] ?? [] as $i => $f) { if ($f === $cb) { unset($GLOBALS['WP_FILTERS'][$tag][$i]); } } return true; } }
if (!function_exists('apply_filters')) {
    function apply_filters($tag, $value, ...$args) {
        $list = array_values($GLOBALS['WP_FILTERS'][$tag] ?? []);
        $prio = static fn($cb) => is_object($cb) ? ($GLOBALS['WP_FILTER_PRIO'][spl_object_id($cb)] ?? 10) : 10;
        $order = array_keys($list);
        usort($order, static fn($a, $b) => [$prio($list[$a]), $a] <=> [$prio($list[$b]), $b]); // like WP: by priority, then insertion
        foreach ($order as $i) { $value = $list[$i]($value, ...$args); }
        return $value;
    }
}
$GLOBALS['WP_TRANSIENTS'] = [];
if (!function_exists('esc_attr__')) { function esc_attr__($t, $d = null) { return htmlspecialchars((string) $t, ENT_QUOTES); } }
if (!function_exists('__')) { function __($t, $d = null) { return $t; } }
if (!defined('MINUTE_IN_SECONDS')) { define('MINUTE_IN_SECONDS', 60); }
if (!function_exists('admin_url')) { function admin_url($p = '') { return 'http://wp.test/wp-admin/' . $p; } }
if (!function_exists('wp_create_nonce')) { function wp_create_nonce($a = -1) { return 'nonce-' . $a; } }
if (!function_exists('wp_kses_post')) { function wp_kses_post($s) { return $s; } }
if (!function_exists('wp_kses')) { function wp_kses($s, $allowed = []) { return $s; } }
if (!function_exists('wp_verify_nonce')) { function wp_verify_nonce($n, $a = -1) { return $n === 'nonce-' . $a ? 1 : false; } }
if (!function_exists('delete_transient')) { function delete_transient($k) { unset($GLOBALS['WP_TRANSIENTS'][$k]); return true; } }
if (!function_exists('get_transient')) {
    function get_transient($k) { return $GLOBALS['WP_TRANSIENTS'][$k] ?? false; }
}
if (!function_exists('set_transient')) {
    function set_transient($k, $v, $ttl = 0) { $GLOBALS['WP_TRANSIENTS'][$k] = $v; return true; }
}
if (!function_exists('delete_transient')) {
    function delete_transient($k) { unset($GLOBALS['WP_TRANSIENTS'][$k]); return true; }
}
if (!function_exists('plugin_basename')) {
    function plugin_basename($f) { return 'fluxfiles/fluxfiles.php'; }
}
if (!function_exists('get_bloginfo')) { function get_bloginfo($k = '') { return '6.5'; } }
if (!function_exists('wp_unslash')) { function wp_unslash($v) { return $v; } }
if (!function_exists('sanitize_text_field')) { function sanitize_text_field($v) { return trim(strip_tags((string) $v)); } }
if (!function_exists('wp_parse_url')) { function wp_parse_url($u, $c = -1) { return parse_url($u, $c); } }
if (!function_exists('wp_delete_file')) { function wp_delete_file($f) { @unlink($f); } }
if (!function_exists('add_query_arg')) {
    function add_query_arg($args, $url) { return $url . (strpos($url, '?') === false ? '?' : '&') . implode('&', array_map(fn($k, $v) => $k . '=' . $v, array_keys($args), $args)); }
}
if (!defined('HOUR_IN_SECONDS')) { define('HOUR_IN_SECONDS', 3600); }
if (!defined('ARRAY_A')) { define('ARRAY_A', 'ARRAY_A'); }
if (!defined('FLUXFILES_PLUGIN_FILE')) { define('FLUXFILES_PLUGIN_FILE', __DIR__ . '/../fluxfiles.php'); }
if (!defined('FLUXFILES_VERSION')) { define('FLUXFILES_VERSION', '1.0.0'); }
if (!function_exists('plugins_url')) {
    function plugins_url($path = '', $plugin = '') { return 'http://wp.test/wp-content/plugins/fluxfiles/' . ltrim($path, '/'); }
}
if (!function_exists('rest_url')) {
    // $GLOBALS['WP_PLAIN_PERMALINKS'] switches to the ?rest_route= form WordPress uses without pretty permalinks.
    function rest_url($path = '') {
        return empty($GLOBALS['WP_PLAIN_PERMALINKS'])
            ? 'http://wp.test/wp-json/' . ltrim($path, '/')
            : 'http://wp.test/?rest_route=/' . ltrim($path, '/');
    }
}
if (!defined('FLUXFILES_PLUGIN_URL')) { define('FLUXFILES_PLUGIN_URL', 'http://wp.test/wp-content/plugins/fluxfiles/'); }
if (!defined('FLUXFILES_VERSION')) { define('FLUXFILES_VERSION', '0.0.0-test'); }
if (!function_exists('wp_enqueue_script')) {
    function wp_enqueue_script($h, $src = '', $deps = [], $ver = false, $foot = false) { $GLOBALS['WP_ENQUEUED'][$h] = $src; }
    function wp_localize_script($h, $name, $data) { $GLOBALS['WP_LOCALIZED'][$h] = [$name, $data]; return true; }
}
if (!function_exists('get_user_meta')) {
    function get_user_meta($u, $k, $single = false) { return $GLOBALS['WP_USER_META'][$u][$k] ?? ''; }
    function update_user_meta($u, $k, $v) { $GLOBALS['WP_USER_META'][$u][$k] = $v; return true; }
}
if (!function_exists('get_current_user_id')) {
    function get_current_user_id() { return (int) ($GLOBALS['WP_OPTIONS']['_test_user_id'] ?? 0); }
}

// Multisite stubs — $GLOBALS['WP_MULTISITE'] / ['WP_BLOG_ID'] drive them; single-site by default.
$GLOBALS['WP_MULTISITE'] = false;
$GLOBALS['WP_BLOG_ID'] = 1;
if (!function_exists('is_multisite')) { function is_multisite() { return (bool) $GLOBALS['WP_MULTISITE']; } }
if (!function_exists('get_current_blog_id')) { function get_current_blog_id() { return (int) $GLOBALS['WP_BLOG_ID']; } }
// Site registry for the multisite page-redirect tests: blog id => [url, flags].
$GLOBALS['WP_SITES'] = [
    1 => ['url' => 'http://wp.test/'],
    2 => ['url' => 'http://wp.test/two/'],
    3 => ['url' => 'http://wp.test/three/', 'archived' => true],
];
if (!function_exists('get_site')) {
    function get_site($id) {
        $d = $GLOBALS['WP_SITES'][(int) $id] ?? null;
        return $d === null ? null : (object) ($d + ['blog_id' => (string) (int) $id, 'deleted' => 0, 'archived' => 0, 'spam' => 0]);
    }
}
if (!function_exists('get_rest_url')) {
    function get_rest_url($id, $path = '') { return $GLOBALS['WP_SITES'][(int) $id]['url'] . 'wp-json/' . ltrim($path, '/'); }
}

// Capability stub — $GLOBALS['WP_CAPS'] is the current user's capability set.
// Defaults to a full-capability administrator so every pre-existing test keeps
// the behaviour it was written against; the H-6 tests set it explicitly.
$GLOBALS['WP_CAPS'] = ['manage_options' => true, 'delete_posts' => true, 'upload_files' => true, 'read' => true];
if (!function_exists('current_user_can')) {
    function current_user_can($cap) { return !empty($GLOBALS['WP_CAPS'][$cap]); }
}
if (!function_exists('is_user_logged_in')) {
    function is_user_logged_in() { return (int) ($GLOBALS['WP_OPTIONS']['_test_user_id'] ?? 0) > 0; }
}

// See test-laravel-smoke.php: CI's floor check overrides FLUXFILES_CORE_AUTOLOAD
// to run against core at this adapter's declared composer floor.
$coreAutoload = getenv('FLUXFILES_CORE_AUTOLOAD') ?: __DIR__ . '/../../core/vendor/autoload.php';
require_once $coreAutoload;   // FluxFiles\JwtCompat, CredentialEncryptor
require_once __DIR__ . '/../includes/FluxFilesPlugin.php';

echo "\n{$cyan}══════════════════════════════════════════════════{$reset}\n";
echo "  FluxFiles WordPress Plugin Smoke Test\n";
echo "{$cyan}══════════════════════════════════════════════════{$reset}\n\n";

$secret = $GLOBALS['WP_OPTIONS']['fluxfiles_secret'];

test('generateToken → decodable JWT with correct claims', function () use ($secret) {
    $token = FluxFilesPlugin::generateToken(42);
    $claims = \FluxFiles\JwtCompat::decode($token, $secret);
    assertEqual('42', $claims->sub, 'sub = userId');
    assertTrue(in_array('read', $claims->perms, true), 'default perms include read');
    assertTrue(in_array('local', $claims->disks, true), 'default disk local');
    assertTrue($claims->exp > time(), 'not expired');
});

test('generateToken honours overrides (perms/prefix/owner_only)', function () use ($secret) {
    $token = FluxFilesPlugin::generateToken(7, [
        'perms' => ['read'], 'prefix' => 'u7/', 'owner_only' => true,
    ]);
    $claims = \FluxFiles\JwtCompat::decode($token, $secret);
    assertEqual(['read'], $claims->perms, 'perms overridden');
    assertEqual('u7/', $claims->prefix, 'prefix overridden');
    assertEqual(true, $claims->owner_only ?? false, 'owner_only set');
});

test('generateToken forwards URL-import claims', function () use ($secret) {
    $token = FluxFilesPlugin::generateToken(13, [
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


// The webhook HMAC key must never be a readable claim (a JWT is signed, not encrypted). Sealing
// needs core >= 1.1.3; on an older core (the declared floor) minting WITH a secret must refuse
// rather than emit plaintext, while minting without one keeps working (tests above).
test('webhook_secret is sealed into webhook_secret_enc, or refused on a core that cannot seal', function () use ($secret) {
    if (!method_exists(\FluxFiles\CredentialEncryptor::class, 'sealWebhookSecret')) {
        $threw = false;
        try { FluxFilesPlugin::generateToken(54, ['webhook_secret' => 'whsec_abc123']); } catch (\RuntimeException $e) { $threw = strpos($e->getMessage(), '1.1.3') !== false; }
        assertEqual(true, $threw, 'older core: refuses instead of emitting a plaintext secret');
        return;
    }
    $token = FluxFilesPlugin::generateToken(54, ['webhook_secret' => 'whsec_abc123']);
    $p = \FluxFiles\JwtCompat::decode($token, $secret);
    assertEqual(false, isset($p->webhook_secret), 'webhook_secret is NOT readable in the token');
    $blob = base64_decode((string) ($p->webhook_secret_enc ?? ''), true);
    // Decrypted inline (HKDF info + AES-256-GCM) so the smoke pins the wire format, not a core API.
    $whKey = hash_hkdf('sha256', $secret, 32, 'fluxfiles-webhook-secret-enc');
    assertEqual('whsec_abc123', openssl_decrypt(substr($blob, 12, -16), 'aes-256-gcm', $whKey, OPENSSL_RAW_DATA, substr($blob, 0, 12), substr($blob, -16)), 'webhook_secret sealed as webhook_secret_enc');
});

test('fluxfiles_token_overrides filter can enable URL import for the built-in flow', function () use ($secret) {
    $GLOBALS['WP_OPTIONS']['_test_user_id'] = 99; // for get_current_user_id stub
    add_filter('fluxfiles_token_overrides', function (array $o, int $userId) {
        $o['allow_url_import'] = true;
        $o['max_import_mb']    = 30;
        return $o;
    }, 10, 2);
    $token  = FluxFilesPlugin::tokenForCurrentUser();
    $claims = \FluxFiles\Claims::fromJwtPayload(\FluxFiles\JwtCompat::decode($token, $secret), $secret);
    assertEqual(true, $claims->allowUrlImport, 'filter enabled import');
    assertEqual(30, $claims->maxImportMb, 'filter set max_import_mb');
    $GLOBALS['WP_FILTERS'] = []; // reset
});

test('generateToken forwards media-preview claims', function () use ($secret) {
    $token = FluxFilesPlugin::generateToken(23, [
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

test('generateToken forwards webp claims', function () use ($secret) {
    $token = FluxFilesPlugin::generateToken(33, ['webp_enabled' => false, 'webp_max_width' => 1600, 'webp_default_quality' => 75,
        'srcset_widths' => [400, 1200], 'srcset_sizes' => '100vw']);
    $c = \FluxFiles\Claims::fromJwtPayload(\FluxFiles\JwtCompat::decode($token, $secret));
    assertEqual(false, $c->webpEnabled, 'webp_enabled');
    assertEqual(1600, $c->webpMaxWidth, 'webp_max_width');
    assertEqual(75, $c->webpDefaultQuality, 'webp_default_quality');
    assertEqual([400, 1200], $c->srcsetWidths, 'srcset_widths');
    assertEqual('100vw', $c->srcsetSizes, 'srcset_sizes');
});

test('generateToken forwards download/zip claims and the overlay watermark config', function () use ($secret) {
    $token = FluxFilesPlugin::generateToken(43, [
        'allow_download' => false, 'allow_chmod' => false, 'allow_code_edit' => true, 'allow_optimize' => true,
        'allow_zip' => false, 'allow_extract' => false, 'zip_max_files' => 7,
        'watermark_enabled' => true, 'watermark_type' => 'logo', 'watermark_logo_path' => 'cfg/logo.png',
        'watermark_position' => 'top-right',
    ]);
    $c = \FluxFiles\Claims::fromJwtPayload(\FluxFiles\JwtCompat::decode($token, $secret));
    assertEqual(false, $c->allowDownload, 'allow_download');
    assertEqual(false, $c->allowChmod, 'allow_chmod');
    assertEqual(false, $c->allowCodeEdit, 'allow_code_edit is forced off in WordPress even when requested');
    assertEqual(true, $c->allowOptimize, 'allow_optimize');
    assertEqual(false, $c->allowZip, 'allow_zip');
    assertEqual(false, $c->allowExtract, 'allow_extract');
    assertEqual(7, $c->zipMaxFiles, 'zip_max_files');
    // The proxy's /img is core's MediaEndpoint, which composites the overlay, so the
    // watermark_* claims forward (Claims clamps them on decode).
    assertTrue(is_array($c->watermark) && !empty($c->watermark['enabled']), 'overlay watermark forwarded');
    assertEqual('logo', $c->watermark['type'] ?? null, 'watermark_type');
    assertEqual('cfg/logo.png', $c->watermark['logo_path'] ?? null, 'watermark_logo_path');
    assertEqual('top-right', $c->watermark['position'] ?? null, 'watermark_position');
});

test('watermark_* sub-claims without the gate are not forwarded', function () use ($secret) {
    $p = \FluxFiles\JwtCompat::decode(FluxFilesPlugin::generateToken(44, ['watermark_text' => 'X', 'watermark_opacity' => 0.4]), $secret);
    assertTrue(!isset($p->watermark_enabled) && !isset($p->watermark_text) && !isset($p->watermark_opacity), 'only the enabled gate carries the config');
    $p = \FluxFiles\JwtCompat::decode(FluxFilesPlugin::generateToken(44, [
        'watermark_enabled' => true, 'watermark_text' => 'CONFIDENTIAL', 'watermark_opacity' => 0.4, 'watermark_font_size' => 30,
    ]), $secret);
    assertEqual(true, $p->watermark_enabled ?? null, 'gate');
    assertEqual('CONFIDENTIAL', $p->watermark_text ?? null, 'text');
    assertEqual(0.4, $p->watermark_opacity ?? null, 'opacity');
    assertEqual(30, $p->watermark_font_size ?? null, 'font size');
});

test('generateToken forwards usage-dashboard claims', function () use ($secret) {
    $token = FluxFilesPlugin::generateToken(53, ['usage_cache_ttl' => 600, 'usage_critical_threshold' => 85, 'usage_top_folders_count' => 5]);
    $c = \FluxFiles\Claims::fromJwtPayload(\FluxFiles\JwtCompat::decode($token, $secret));
    assertEqual(600, $c->usageCacheTtl, 'cache_ttl');
    assertEqual(85, $c->usageCriticalThreshold, 'critical');
    assertEqual(5, $c->usageTopFoldersCount, 'top folders');
});

// Regression: the module GATE claim (allow_webhooks) shipped here but its config
// claims did not, so a WP host could turn Webhooks on and have it POST nowhere.
// Gate + config must travel together.
test('generateToken forwards webhook config claims, not just the gate', function () use ($secret) {
    $token = FluxFilesPlugin::generateToken(54, [
        'allow_webhooks'    => true,
        'webhook_url'       => 'https://hooks.acme.com/flux',
        'webhook_events'    => ['upload', 'delete'],
    ]);
    // Assert on the raw JWT payload, not Claims::fromJwtPayload — forwarding a claim
    // needs no core API, so this must keep passing against the declared core floor
    // (a core too old to know these keys simply ignores them). Validation belongs to
    // the core and is tested there (test-claims.php).
    $p = \FluxFiles\JwtCompat::decode($token, $secret);
    assertEqual(true, $p->allow_webhooks ?? null, 'webhooks gate');
    assertEqual('https://hooks.acme.com/flux', $p->webhook_url ?? '', 'webhook_url');
    assertEqual(['upload', 'delete'], (array) ($p->webhook_events ?? []), 'webhook_events');

    // A settings field naturally holds a comma-separated string; the core normalizes it.
    $csv = \FluxFiles\JwtCompat::decode(
        FluxFilesPlugin::generateToken(55, ['allow_webhooks' => true, 'webhook_events' => 'upload,delete']),
        $secret
    );
    assertEqual('upload,delete', $csv->webhook_events ?? '', 'CSV events forwarded as-is');
});

// Versioning now has proxy routes (/api/fm/versions + /versions/restore, see
// FluxFilesApi's handleVersions()/handleVersionsRestore()), so the gate and its
// tuning claims forward unconditionally — same as allow_share/allow_intake.
test('generateToken forwards versioning claims', function () use ($secret) {
    $token = FluxFilesPlugin::generateToken(56, [
        'allow_versioning'  => true,
        'versioning_max'    => 5,
        'versioning_max_mb' => 50,
    ]);
    $p = \FluxFiles\JwtCompat::decode($token, $secret);
    assertEqual(true, ($p->allow_versioning ?? false), 'versioning gate forwarded');
    assertEqual(5, $p->versioning_max ?? 0, 'versioning_max forwarded');
    assertEqual(50, $p->versioning_max_mb ?? 0, 'versioning_max_mb forwarded');
});

// Audit export/purge now has proxy routes (/api/fm/audit/export + /audit/purge,
// see FluxFilesApi's handleAuditExport()/handleAuditPurge()), so the gate and
// its retention-days tuning claim forward unconditionally — same as versioning.
test('generateToken forwards audit-export claims', function () use ($secret) {
    $token = FluxFilesPlugin::generateToken(57, [
        'allow_audit_export'   => true,
        'audit_retention_days' => 365,
    ]);
    $p = \FluxFiles\JwtCompat::decode($token, $secret);
    assertEqual(true, ($p->allow_audit_export ?? false), 'audit-export gate forwarded');
    assertEqual(365, $p->audit_retention_days ?? 0, 'audit_retention_days forwarded');
});

// AI Vision now has a proxy route (/api/fm/ai-vision, see FluxFilesApi's
// handleAiVision()), so the gate forwards unconditionally — it used to be a
// comment-only "intentionally NOT forwarded" note with no code at all.
test('generateToken forwards ai-vision gate', function () use ($secret) {
    $token = FluxFilesPlugin::generateToken(58, ['allow_ai_vision' => true]);
    $p = \FluxFiles\JwtCompat::decode($token, $secret);
    assertEqual(true, ($p->allow_ai_vision ?? false), 'ai-vision gate forwarded');
});

test('terminal_pty_url is never minted (no terminal in the WordPress plugin), whatever override, claims hatch or filter says', function () use ($secret) {
    $keepFilters = $GLOBALS['WP_FILTERS'];
    $url = 'https://ttyd.example.com/';
    try {
        foreach ([
            FluxFilesPlugin::generateToken(61, ['terminal_pty_url' => $url]),
            FluxFilesPlugin::generateToken(61, ['claims' => ['terminal_pty_url' => $url]]),
            FluxFilesPlugin::generateToken(61, ['role' => 'admin', 'terminal_pty_url' => $url, 'claims' => ['terminal_pty_url' => $url]]),
            FluxFilesPlugin::generateByobToken(61, [], ['terminal_pty_url' => $url, 'claims' => ['terminal_pty_url' => $url]]),
        ] as $i => $t) {
            assertTrue(!property_exists(\FluxFiles\JwtCompat::decode($t, $secret), 'terminal_pty_url'), "token #{$i} has no terminal_pty_url");
        }
        $GLOBALS['WP_FILTERS']['fluxfiles_token_overrides'][] = fn ($o) => array_merge((array) $o, ['terminal_pty_url' => $url, 'claims' => ['terminal_pty_url' => $url]]);
        $p = \FluxFiles\JwtCompat::decode(FluxFilesPlugin::tokenForCurrentUser(), $secret);
        assertTrue(!property_exists($p, 'terminal_pty_url'), 'filter cannot re-add it');
    } finally {
        $GLOBALS['WP_FILTERS'] = $keepFilters;
    }
});

test('about / brand_name / brand_logo_url / accent_color are forwarded in the raw payload', function () use ($secret) {
    $p = \FluxFiles\JwtCompat::decode(FluxFilesPlugin::generateToken(62, [
        'about' => false, 'brand_name' => 'Tệp Acme', 'brand_logo_url' => 'https://acme.example/l.png', 'accent_color' => '#0a7f5a',
    ]), $secret);
    assertEqual(false, $p->about ?? null, 'about forwarded (false kept)');
    assertEqual('Tệp Acme', $p->brand_name ?? '', 'brand_name forwarded');
    assertEqual('https://acme.example/l.png', $p->brand_logo_url ?? '', 'brand_logo_url forwarded');
    assertEqual('#0a7f5a', $p->accent_color ?? '', 'accent_color forwarded');
});

test('BYOB disks register for every route; the SSRF allow-list is applied', function () {
    $src = (string) file_get_contents(__DIR__ . '/../includes/FluxFilesApi.php');
    preg_match('/private function claims\(.*?\n    }\n/s', $src, $claims);
    assertTrue(str_contains($claims[0] ?? '', 'registerByobDisk'), 'claims() registers BYOB disks (search, quota, usage never build a FileManager)');
    $plugin = (string) file_get_contents(__DIR__ . '/../includes/FluxFilesPlugin.php');
    assertTrue(str_contains($plugin, 'self::seedSsrfAllowHosts();'), 'applied at plugin boot, before any token is decoded');
    assertTrue(str_contains($plugin, "defined('FLUXFILES_SSRF_ALLOW_HOSTS')"), 'wp-config constant honoured');
    preg_match('/public function handleAttach\(.*?\n    }\n/s', $src, $attach);
    assertTrue(str_contains($attach[0] ?? '', 'registerByobDisks'), 'handleAttach mints its own claims, so it registers too');
    // Actually called, so the adapter-core floor guard fails if composer.json allows a core without it.
    putenv('FLUXFILES_SSRF_ALLOW_HOSTS=Sftp.Example:22');
    FluxFilesPlugin::seedSsrfAllowHosts();
    assertEqual(['sftp.example:22'], \FluxFiles\SsrfGuard::$allowHosts, 'env var applied');
    putenv('FLUXFILES_SSRF_ALLOW_HOSTS');
    FluxFilesPlugin::seedSsrfAllowHosts();
    assertEqual([], \FluxFiles\SsrfGuard::$allowHosts, 'cleared');
});

// DLP/PII redaction (fluxfiles-private-docs: design/DLP-PII-REDACTION-DESIGN.md): the gate + its 4 tuning
// claims forward the same way as versioning/audit-export above (unconditional
// gate, !empty() tuning claims) — this was a genuine gap (no assertion existed
// for either virus OR dlp forwarding on this adapter before now).
test('allow_dlp_scan (+ its 4 tuning claims) forwards in proxy mode', function () use ($secret) {
    $token = FluxFilesPlugin::generateToken(61, [
        'allow_dlp_scan'      => true,
        'dlp_entity_types'    => ['US_SSN', 'EMAIL_ADDRESS'],
        'dlp_scan_extensions' => ['txt', 'csv'],
        'dlp_max_scan_kb'     => 4096,
        'dlp_min_score'       => 0.8,
    ]);
    $p = \FluxFiles\JwtCompat::decode($token, $secret);
    assertEqual(true, ($p->allow_dlp_scan ?? false), 'dlp gate forwarded');
    assertEqual(['US_SSN', 'EMAIL_ADDRESS'], (array) ($p->dlp_entity_types ?? []), 'dlp_entity_types forwarded');
    assertEqual(['txt', 'csv'], (array) ($p->dlp_scan_extensions ?? []), 'dlp_scan_extensions forwarded');
    assertEqual(4096, $p->dlp_max_scan_kb ?? 0, 'dlp_max_scan_kb forwarded');
    assertEqual(0.8, $p->dlp_min_score ?? 0, 'dlp_min_score forwarded');
});

// The inert-claims regression (see webhooks/auto_optimize/ai_auto_tag precedent in
// CLAUDE.md): a claim can decode fine in the JWT while fileManager() never actually
// wires the hook. Assert the REAL wiring, not just that the claim round-trips.
test('fileManager() actually WIRES setDlpScanner() (not just a decodable claim) — the inert-claims regression', function () {
    $apiSrc = (string) file_get_contents(__DIR__ . '/../includes/FluxFilesApi.php');
    // Wired by core's FileManagerFactory (the module gate lives INSIDE its callbacks, so
    // it stays fail-closed); the behavioural twin is "fileManager() wires …" below.
    assertTrue(strpos($apiSrc, 'FileManagerFactory::wire(') !== false, 'fileManager() delegates the hook wiring to core\'s FileManagerFactory');
    assertTrue(strpos($apiSrc, 'setDlpScanner(') === false && strpos($apiSrc, 'setVirusScanner(') === false, 'no hand-wired scanner copy left in the proxy');
    // 5 sites, not 4: the 4 chunk handlers plus presign(), where a
    // `method:"PUT"` mints a browser→S3 upload URL — the same unscannable side
    // door by another name, so it is refused with the same code.
    $count = substr_count($apiSrc, "'dlp_unscannable'");
    assertEqual(5, $count, 'the 4 chunk handlers AND presign(PUT) each check dlp_unscannable independently');
    assertEqual(5, substr_count($apiSrc, "'virus_unscannable'"), 'and the same 5 sites for virus_unscannable');
});

// Legal hold (fluxfiles-private-docs: design/RETENTION-LEGAL-HOLD-DESIGN.md): the gate forwards like any
// other paid-module claim. Enforcement itself needs no claim at all — it's
// wired inside core's FileManager and inherited automatically since this
// proxy builds the same class, unlike every other hook on this list.
test('allow_legal_hold forwards in proxy mode', function () use ($secret) {
    $token = FluxFilesPlugin::generateToken(62, ['allow_legal_hold' => true]);
    $p = \FluxFiles\JwtCompat::decode($token, $secret);
    assertEqual(true, ($p->allow_legal_hold ?? false), 'legal-hold gate forwarded');
});

test('the 4 legal-hold routes exist and only place/release/list are module-gated (status is free/core)', function () {
    $apiSrc = (string) file_get_contents(__DIR__ . '/../includes/FluxFilesApi.php');
    assertTrue(strpos($apiSrc, "moduleCall(\$claims, 'legal-hold'") !== false, 'handleHold()/handleHoldRelease()/handleHoldList() resolve the legal-hold module gate');
    assertTrue(strpos($apiSrc, 'function handleHoldStatus(') !== false, 'handleHoldStatus() exists');
    assertTrue(strpos($apiSrc, 'function handleHold(') !== false, 'handleHold() exists');
    assertTrue(strpos($apiSrc, 'function handleHoldRelease(') !== false, 'handleHoldRelease() exists');
    assertTrue(strpos($apiSrc, 'function handleHoldList(') !== false, 'handleHoldList() exists');
    assertTrue(strpos(wpRouteSource(), "/hold/status'") !== false, 'GET hold/status route registered');
    assertTrue(strpos(wpRouteSource(), "/hold'") !== false, 'POST hold route registered');
    assertTrue(strpos(wpRouteSource(), "/hold/release'") !== false, 'POST hold/release route registered');
    assertTrue(strpos(wpRouteSource(), "/hold/list'") !== false, 'GET hold/list route registered');
});

test('compliance/scorecard route exists, maps to handleComplianceScorecard(), and is gated by audit perm only (free/core, no module/license gate)', function () {
    // The scorecard is intentionally the OPPOSITE gating shape from every paid
    // module above (handleHold*/handleAuditExport all call ModuleRegistry::require())
    // — it's free/core, so a copy-paste of that pattern onto this route would be
    // a real regression (locking a free dashboard behind a license check it was
    // explicitly designed not to need).
    $apiSrc = (string) file_get_contents(__DIR__ . '/../includes/FluxFilesApi.php');
    assertTrue(strpos($apiSrc, 'function handleComplianceScorecard(') !== false, 'handleComplianceScorecard() exists');
    $body = substr($apiSrc, strpos($apiSrc, 'function handleComplianceScorecard('));
    $body = substr($body, 0, strpos($body, "\n    }\n") ?: strlen($body));
    assertTrue(strpos($body, "hasPerm('audit')") !== false, 'handleComplianceScorecard() gates on the audit perm');
    assertTrue(strpos($body, 'ComplianceScorecard::build(') !== false, 'handleComplianceScorecard() calls the shared ComplianceScorecard::build()');
    assertTrue(strpos($body, 'ModuleRegistry::require(') === false, 'handleComplianceScorecard() must NOT have a module/license gate — it is free/core');
    assertTrue(strpos(wpRouteSource(), "/compliance/scorecard'") !== false, 'GET compliance/scorecard route registered');
});

test('gated media stream/img is wired (setStreamSecret + local disk private key)', function () {
    $apiSrc = (string) file_get_contents(__DIR__ . '/../includes/FluxFilesApi.php');
    assertTrue(strpos($apiSrc, 'FileManagerFactory::wire(') !== false, 'fileManager() wires setStreamSecret() via core\'s FileManagerFactory');
    assertTrue(strpos($apiSrc, '->mediaEndpoint()->stream(') !== false, 'handleStream() runs core\'s MediaEndpoint::stream()');
    assertTrue(strpos($apiSrc, '->mediaEndpoint()->image(') !== false, 'handleImg() runs core\'s MediaEndpoint::image()');
    assertTrue(strpos($apiSrc, 'StreamToken::verify(') === false && strpos($apiSrc, 'ImageToken::verify(') === false, 'no hand-ported token handling left');

    $disks = FluxFilesPlugin::diskConfigs();
    assertTrue(array_key_exists('private', $disks['local']), "local disk config has a 'private' key");
});

test('gated media stream/img URLs are prefixed with the REST namespace, not a bare root path', function () {
    // Files\MediaUrl::gatedLocalUrl()/imgBaseUrl() default to a bare `/api/fm/...` path,
    // which is only reachable at the iframe's own origin for standalone/Laravel. WP's
    // REST API never resolves at a bare root — only under /wp-json/{namespace}/... —
    // so without setApiBasePath() every <img>/<video> pointed at gated media 404s in
    // a real browser (found via the real-adapter e2e: the emitted src was literally
    // "/api/fm/stream?token=..." with no wp-json/fluxfiles/v1 prefix at all).
    $apiSrc = (string) file_get_contents(__DIR__ . '/../includes/FluxFilesApi.php');
    assertTrue(strpos($apiSrc, 'setApiBasePath(') !== false, 'fileManager() wires setApiBasePath()');
    assertTrue(
        (bool) preg_match("/setApiBasePath\(\s*rest_url\(\s*'fluxfiles\/v1'\s*\)\s*\.\s*'\/api\/fm'\s*\)/", $apiSrc),
        'setApiBasePath() is given the REST-namespaced base (rest_url(\'fluxfiles/v1\') . \'/api/fm\'), matching registerRoutes()\'s $ns/$p'
    );
});

test('generateToken forwards the share/intake gates and their config', function () use ($secret) {
    // This test used to assert the OPPOSITE: the claims were stripped because the REST
    // API exposed none of the endpoints, so a forwarded claim meant a button that 404s.
    // The proxy now serves all eleven routes, so stripping them would instead hide a
    // feature the customer paid for.
    $token = FluxFilesPlugin::generateToken(56, [
        'allow_share'     => true,
        'allow_intake'    => true,
        'share_url_ttl'   => 120,
        'share_base_url'  => 'https://files.acme.com/public/share.html',
        'share_preview'   => false,
        'share_analytics' => true,
        'intake_base_url' => 'https://files.acme.com/public/intake.html',
        'intake_analytics' => true,
        'notify_to'        => ['ops@acme.com'],
        'notify_timezone'  => 'Asia/Ho_Chi_Minh',
        'notify_batch_window' => 300,
        'intake_notify_receipt' => true,
        'intake_request_any_recipient' => true,
    ]);
    $p = \FluxFiles\JwtCompat::decode($token, $secret);
    assertEqual(true, $p->allow_share ?? null, 'share gate forwarded');
    assertEqual(true, $p->allow_intake ?? null, 'intake gate forwarded');
    assertEqual(120, $p->share_url_ttl ?? null, 'share_url_ttl forwarded');
    assertEqual('https://files.acme.com/public/share.html', $p->share_base_url ?? null);
    assertEqual(false, $p->share_preview ?? null, 'share_preview forwarded');
    assertEqual(true, $p->share_analytics ?? null, 'share_analytics forwarded');
    assertEqual('https://files.acme.com/public/intake.html', $p->intake_base_url ?? null);
    assertEqual(true, $p->intake_analytics ?? null, 'intake_analytics forwarded');
    assertEqual(['ops@acme.com'], $p->notify_to ?? null, 'notify_to forwarded');
    assertEqual('Asia/Ho_Chi_Minh', $p->notify_timezone ?? null, 'notify_timezone forwarded');
    assertEqual(300, $p->notify_batch_window ?? null, 'notify_batch_window forwarded');
    assertEqual(true, $p->intake_notify_receipt ?? null, 'intake_notify_receipt forwarded');
    assertEqual(true, $p->intake_request_any_recipient ?? null, 'intake_request_any_recipient forwarded');
    $none = \FluxFiles\JwtCompat::decode(FluxFilesPlugin::generateToken(58, ['allow_intake' => true]), $secret);
    assertTrue(!isset($none->intake_request_any_recipient), 'not set unless asked for');
    // createPortal: a mailer only for request.send_now, plus an audit callback.
    $apiSrc = (string) file_get_contents(__DIR__ . '/../includes/FluxFilesApi.php');
    $call = substr($apiSrc, (int) strpos($apiSrc, '$mailer = is_array($body[\'request\']'), 1400);
    assertTrue(str_contains($call, "!empty(\$body['request']['send_now']) ? fn () => \$this->mailer() : null"), 'mailer only for send_now');
    assertTrue(str_contains($call, "logAuditQuiet(\$claims, 'notify_sent'"), 'audit callback writes notify_sent');

    // The edition preset (registered by an add-on via fluxfiles_edition_presets) enables both gates.
    $GLOBALS['WP_FILTERS']['fluxfiles_edition_presets'] = [fn () => require __DIR__ . '/fixtures/edition-presets.php'];
    $pro = \FluxFiles\JwtCompat::decode(FluxFilesPlugin::generateToken(57, ['edition' => 'pro']), $secret);
    assertEqual(true, $pro->allow_share ?? null, 'edition preset enables share');
    assertEqual(true, $pro->allow_intake ?? null, 'edition preset enables intake');
    assertEqual(true, $pro->allow_optimize ?? null, 'the rest of the preset is unaffected');
    unset($GLOBALS['WP_FILTERS']['fluxfiles_edition_presets']);
});

test('role preset (docs/design/ACL-ROLE-PRESETS-DESIGN.md) sets the exact claim bundle', function () use ($secret) {
    $admin = \FluxFiles\JwtCompat::decode(FluxFilesPlugin::generateToken(60, ['role' => 'admin']), $secret);
    assertEqual(['read', 'write', 'delete', 'audit'], (array) $admin->perms, 'admin perms');
    assertEqual(false, $admin->owner_only ?? false, 'admin is not owner-scoped');
    assertEqual(true, $admin->allow_extract ?? null, 'admin allow_extract');
    assertEqual(false, $admin->allow_chmod ?? null, 'admin allow_chmod (forced off in WordPress)');
    assertEqual(false, $admin->allow_code_edit ?? null, 'admin allow_code_edit (forced off in WordPress)');
    assertEqual(true, $admin->show_hidden ?? null, 'admin show_hidden');

    $viewer = \FluxFiles\JwtCompat::decode(FluxFilesPlugin::generateToken(61, ['role' => 'viewer']), $secret);
    assertEqual(['read'], (array) $viewer->perms, 'viewer perms');
    assertEqual(true, $viewer->owner_only ?? false, 'viewer is owner-scoped');
    // Regression (B1): allow_extract/allow_chmod default TRUE when absent from
    // the JWT (Claims::fromJwtPayload) — viewer/editor must set them explicitly
    // false, not rely on omission, or a proxy-minted "editor" token silently
    // gets chmod on SFTP disks.
    assertEqual(false, $viewer->allow_extract ?? null, 'viewer allow_extract');
    assertEqual(false, $viewer->allow_chmod ?? null, 'viewer allow_chmod');

    // Regression: perms is resolved BEFORE the base payload array (which already
    // has an unconditional default) — a plain post-hoc guard would never fire.
    $editor = \FluxFiles\JwtCompat::decode(FluxFilesPlugin::generateToken(62, ['role' => 'editor']), $secret);
    assertEqual(['read', 'write'], (array) $editor->perms, 'editor perms-early-resolution');
    assertEqual(true, $editor->allow_extract ?? null, 'editor allow_extract');
    assertEqual(false, $editor->allow_chmod ?? null, 'editor allow_chmod');

    // Explicit overrides win over the role default.
    $overridden = \FluxFiles\JwtCompat::decode(
        FluxFilesPlugin::generateToken(63, ['role' => 'viewer', 'perms' => ['read', 'write', 'delete'], 'owner_only' => false]),
        $secret
    );
    assertEqual(['read', 'write', 'delete'], (array) $overridden->perms, 'explicit perms overrides role');
    assertEqual(false, $overridden->owner_only ?? false, 'explicit owner_only=false overrides role default of true');

    // edition + role compose without clobbering each other.
    $GLOBALS['WP_FILTERS']['fluxfiles_edition_presets'] = [fn () => require __DIR__ . '/fixtures/edition-presets.php'];
    $both = \FluxFiles\JwtCompat::decode(FluxFilesPlugin::generateToken(64, ['edition' => 'pro', 'role' => 'admin']), $secret);
    unset($GLOBALS['WP_FILTERS']['fluxfiles_edition_presets']);
    assertEqual(true, $both->allow_share ?? null, 'edition claim present alongside role');
    assertEqual(['read', 'write', 'delete', 'audit'], (array) $both->perms, 'role claim present alongside edition');

    // role reaches BYOB tokens too in this file (edition already does; a deliberate
    // consistency choice — see FluxFilesPlugin::applyTenantOverrides()'s comment).
    $byob = \FluxFiles\JwtCompat::decode(FluxFilesPlugin::generateByobToken(65, [
        'my-s3' => ['driver' => 's3', 'bucket' => 'b', 'key' => 'k', 'secret' => 's'],
    ], ['role' => 'admin']), $secret);
    assertEqual(['read', 'write', 'delete', 'audit'], (array) $byob->perms, 'role reaches BYOB perms');
    assertEqual(true, $byob->allow_extract ?? null, 'role reaches BYOB power-user toggles');
    assertEqual(false, $byob->allow_chmod ?? null, 'chmod stays forced off for BYOB (1.1.3)');
});

test('generateToken without a secret → throws', function () {
    $prev = $GLOBALS['WP_OPTIONS']['fluxfiles_secret'];
    $GLOBALS['WP_OPTIONS']['fluxfiles_secret'] = '';
    try {
        FluxFilesPlugin::generateToken(1);
        throw new \RuntimeException('should throw');
    } catch (\RuntimeException $e) {
        assertTrue(stripos($e->getMessage(), 'secret') !== false, 'mentions secret');
    } finally {
        $GLOBALS['WP_OPTIONS']['fluxfiles_secret'] = $prev;
    }
});

test('generateByobToken → encrypted byob disk round-trips', function () use ($secret) {
    $token = FluxFilesPlugin::generateByobToken(9, [
        'my-s3' => ['driver' => 's3', 'bucket' => 'cust', 'key' => 'AK', 'secret' => 'SK', 'region' => 'us-east-1'],
    ]);
    $claims = \FluxFiles\JwtCompat::decode($token, $secret);
    assertTrue(isset($claims->byob_disks->{'my-s3'}), 'byob disk present in token');
    $cfg = \FluxFiles\CredentialEncryptor::decrypt((string) $claims->byob_disks->{'my-s3'}, $secret);
    assertEqual('cust', $cfg['bucket'], 'decrypted bucket matches');
    assertEqual('SK', $cfg['secret'], 'decrypted secret matches');
});

test('diskConfigs → local only by default', function () {
    $disks = FluxFilesPlugin::diskConfigs();
    assertTrue(isset($disks['local']), 'local disk present');
    assertEqual('local', $disks['local']['driver'], 'local driver');
    assertTrue(!isset($disks['s3']) && !isset($disks['r2']), 's3/r2 absent without config');
});

test('diskConfigs → adds s3 + r2 when options are set', function () {
    $GLOBALS['WP_OPTIONS']['fluxfiles_s3_bucket'] = 'my-bucket';
    $GLOBALS['WP_OPTIONS']['fluxfiles_r2_bucket'] = 'r2-bucket';
    $GLOBALS['WP_OPTIONS']['fluxfiles_r2_account_id'] = 'acc123';
    try {
        $disks = FluxFilesPlugin::diskConfigs();
        assertEqual('my-bucket', $disks['s3']['bucket'] ?? '', 's3 mapped');
        assertEqual('s3', $disks['r2']['driver'] ?? '', 'r2 uses s3 driver');
        assertEqual('https://acc123.r2.cloudflarestorage.com', $disks['r2']['endpoint'] ?? '', 'r2 endpoint built');
        // New flow keys: present with safe defaults so the core consumes them.
        assertEqual('private', $disks['s3']['visibility'] ?? '', 's3 visibility defaults private');
        assertTrue(array_key_exists('endpoint', $disks['s3']), 's3 endpoint key present (MinIO/Spaces)');
        assertTrue(array_key_exists('public_url', $disks['s3']), 's3 public_url key present');
        assertEqual(3600, $disks['s3']['url_ttl'] ?? 0, 's3 url_ttl defaults to 1h');
        assertEqual('private', $disks['r2']['visibility'] ?? '', 'r2 visibility defaults private');
        assertEqual(3600, $disks['r2']['url_ttl'] ?? 0, 'r2 url_ttl defaults to 1h');
    } finally {
        unset($GLOBALS['WP_OPTIONS']['fluxfiles_s3_bucket'], $GLOBALS['WP_OPTIONS']['fluxfiles_r2_bucket'], $GLOBALS['WP_OPTIONS']['fluxfiles_r2_account_id']);
    }
});

test('diskConfigs → s3 endpoint + visibility are settable (MinIO / public flow)', function () {
    $GLOBALS['WP_OPTIONS']['fluxfiles_s3_bucket']     = 'b';
    $GLOBALS['WP_OPTIONS']['fluxfiles_s3_endpoint']   = 'http://localhost:9000';
    $GLOBALS['WP_OPTIONS']['fluxfiles_s3_visibility'] = 'public';
    $GLOBALS['WP_OPTIONS']['fluxfiles_s3_public_url'] = 'https://cdn.example.com';
    try {
        $s3 = FluxFilesPlugin::diskConfigs()['s3'];
        assertEqual('http://localhost:9000', $s3['endpoint'], 's3 endpoint carried');
        assertEqual('public', $s3['visibility'], 's3 visibility carried');
        assertEqual('https://cdn.example.com', $s3['public_url'], 's3 public_url carried');
    } finally {
        unset(
            $GLOBALS['WP_OPTIONS']['fluxfiles_s3_bucket'], $GLOBALS['WP_OPTIONS']['fluxfiles_s3_endpoint'],
            $GLOBALS['WP_OPTIONS']['fluxfiles_s3_visibility'], $GLOBALS['WP_OPTIONS']['fluxfiles_s3_public_url']
        );
    }
});

// Session-expiry recovery: the embedded UI must re-mint a JWT from the WP login
// session (cookie + nonce, NOT the expired JWT) so "Try again" recovers without
// a page reload. The REST route uses checkLoggedIn (not checkAuth, which rejects
// an expired Bearer), the handler exists, and both the shortcode and the media
// button wire onTokenRefresh.
test('token-refresh recovery wiring is present (api + shortcode + media button)', function () {
    $apiSrc = (string) file_get_contents(__DIR__ . '/../includes/FluxFilesApi.php');
    $scSrc  = (string) file_get_contents(__DIR__ . '/../includes/FluxFilesShortcode.php');
    $mbSrc  = (string) file_get_contents(__DIR__ . '/../assets/media-button.js');

    assertTrue(preg_match('#function\s+handleToken\s*\(#', $apiSrc) === 1, 'API has handleToken()');
    assertTrue(preg_match('#function\s+checkLoggedIn\s*\(#', $apiSrc) === 1, 'API has checkLoggedIn() permission cb');
    assertTrue(strpos($apiSrc, "'/token'") !== false, 'API registers the /token route');
    assertTrue(strpos($apiSrc, "'permission_callback' => [self::class, 'checkLoggedIn']") !== false, 'token route uses checkLoggedIn (not checkAuth)');
    assertTrue(strpos($scSrc, 'onTokenRefresh') !== false, 'shortcode wires onTokenRefresh');
    assertTrue(strpos($scSrc, '<script') === false && strpos($scSrc, 'wp_add_inline_script') !== false, 'shortcode attaches its loader to the SDK handle, no raw <script> in the page');
    assertTrue(strpos($mbSrc, 'onTokenRefresh') !== false, 'media button wires onTokenRefresh');
});

// [fluxfiles width/height] go into style="": only a strict CSS length may pass.
test('shortcode width/height accept only a strict CSS length (no CSS injection)', function () {
    require_once __DIR__ . '/../includes/FluxFilesShortcode.php';
    foreach (['100%', '600px', '50vh', '80vw', '30em', '2.5rem', ' 400px ', 'calc(100% - 40px)', 'calc(100vh + 2rem)'] as $ok) {
        assertEqual(trim($ok), FluxFilesShortcode::cssSize($ok, 'DEF'), "accepts {$ok}");
    }
    foreach ([
        '100%;position:fixed;inset:0', '600px" onload="x', 'url(http://e.x/a)', 'expression(alert(1))',
        '100%/*', '-5px', '10', 'px', '', 'auto', 'calc(100% - 40px) !important', 'calc(100%;color:red)',
        "10px\n;top:0", 'calc(1px + calc(2px + 3px))', '100% 100%', 'var(--x)',
    ] as $bad) {
        assertEqual('DEF', FluxFilesShortcode::cssSize($bad, 'DEF'), 'rejects ' . json_encode($bad));
    }
});

// ── Attachment bridge (3-in-1 media manager) ────────────────────────────────
// Stub the WP attachment functions so FluxFilesAttachments can run headless.
$GLOBALS['WP_POSTS'] = [];   // id => ['post' => [...], 'meta' => [...]]
$GLOBALS['WP_NEXT_ID'] = 100;
if (!function_exists('wp_insert_attachment')) {
    function wp_insert_attachment($args, $file = false, $parent = 0, $wp_error = false) {
        $id = $GLOBALS['WP_NEXT_ID']++;
        $GLOBALS['WP_POSTS'][$id] = ['post' => $args, 'meta' => []];
        return $id;
    }
}
if (!function_exists('update_post_meta')) {
    function update_post_meta($id, $k, $v) { $GLOBALS['WP_POSTS'][$id]['meta'][$k] = $v; return true; }
}
if (!function_exists('get_post_meta')) {
    function get_post_meta($id, $k, $single = false) { return $GLOBALS['WP_POSTS'][$id]['meta'][$k] ?? ''; }
}
if (!function_exists('wp_update_attachment_metadata')) {
    function wp_update_attachment_metadata($id, $meta) { $GLOBALS['WP_POSTS'][$id]['attmeta'] = $meta; return true; }
}
if (!function_exists('is_wp_error')) { function is_wp_error($x) { return $x instanceof \WP_Error; } }
// HTTP stubs. $GLOBALS['WP_HTTP_LAST'] records the request; the canned reply is a plain failure.
$GLOBALS['WP_HTTP_LAST'] = null;
if (!function_exists('wp_remote_get')) {
    function wp_remote_get($url, $args = []) {
        $GLOBALS['WP_HTTP_LAST'] = ['url' => $url, 'args' => $args];
        return ['response' => ['code' => 500], 'body' => ''];
    }
}
if (!function_exists('wp_remote_retrieve_response_code')) {
    function wp_remote_retrieve_response_code($r) { return $r['response']['code'] ?? 0; }
}
if (!function_exists('wp_remote_retrieve_body')) {
    function wp_remote_retrieve_body($r) { return $r['body'] ?? ''; }
}
if (!class_exists('WP_Error')) {
    // Enough of WP_Error for the REST-auth filter to inspect codes.
    class WP_Error {
        private array $codes = [];
        private string $message;
        public function __construct($code = '', $message = '', $data = '') { $this->message = (string) $message; if ($code !== '') { $this->codes[] = (string) $code; } }
        public function get_error_message(): string { return $this->message; }
        public function get_error_codes(): array { return $this->codes; }
        public function get_error_code() { return $this->codes[0] ?? ''; }
    }
}
if (!function_exists('wp_json_encode')) { function wp_json_encode($d, $o = 0, $depth = 512) { return json_encode($d, $o, $depth); } }
if (!function_exists('sanitize_file_name')) { function sanitize_file_name($n) { return preg_replace('/[^A-Za-z0-9._-]/', '-', (string) $n); } }
if (!function_exists('esc_url_raw')) { function esc_url_raw($u) { return $u; } }
if (!function_exists('wp_check_filetype')) {
    function wp_check_filetype($f, $m = null) {
        $ext = strtolower(pathinfo($f, PATHINFO_EXTENSION));
        $map = ['jpg'=>'image/jpeg','jpeg'=>'image/jpeg','png'=>'image/png','webp'=>'image/webp','pdf'=>'application/pdf'];
        return ['ext' => $ext, 'type' => $map[$ext] ?? ''];
    }
}
// WP_Query stub that searches WP_POSTS meta for the find-by-key lookup.
if (!class_exists('WP_Query')) {
    class WP_Query {
        public array $posts = [];
        public function __construct($args) {
            $want = [];
            foreach ($args['meta_query'] ?? [] as $c) {
                if (isset($c['key'])) { $want[$c['key']] = $c['value']; }
            }
            foreach ($GLOBALS['WP_POSTS'] as $id => $p) {
                $ok = true;
                foreach ($want as $k => $v) { if (($p['meta'][$k] ?? null) !== $v) { $ok = false; break; } }
                if ($ok && $want) { $this->posts[] = $id; }
            }
        }
        public function have_posts(): bool { return count($this->posts) > 0; }
    }
}
require_once __DIR__ . '/../includes/FluxFilesAttachments.php';

test('attachment bridge: findOrCreate creates a WP attachment with FluxFiles markers', function () {
    $GLOBALS['WP_POSTS'] = [];
    $res = FluxFilesAttachments::findOrCreate([
        'url' => 'https://cdn.example.com/s3/photos/cat.jpg', 'key' => 'photos/cat.jpg',
        'disk' => 's3', 'basename' => 'cat.jpg', 'width' => 800, 'height' => 600,
    ]);
    assertTrue($res['id'] > 0, 'returns an attachment id');
    assertEqual('image/jpeg', $res['mime'], 'mime inferred from name');
    $meta = $GLOBALS['WP_POSTS'][$res['id']]['meta'];
    assertEqual('https://cdn.example.com/s3/photos/cat.jpg', $meta['_fluxfiles_url'], 'url marker stored');
    assertEqual('photos/cat.jpg', $meta['_fluxfiles_key'], 'key marker stored');
    assertEqual('s3', $meta['_fluxfiles_disk'], 'disk marker stored');
    assertEqual(800, $GLOBALS['WP_POSTS'][$res['id']]['attmeta']['width'], 'width recorded');
});

test('attachment bridge: findOrCreate is idempotent on (disk, key)', function () {
    $GLOBALS['WP_POSTS'] = [];
    $a = FluxFilesAttachments::findOrCreate(['url' => 'https://x/y/a.png', 'key' => 'y/a.png', 'disk' => 'local']);
    $b = FluxFilesAttachments::findOrCreate(['url' => 'https://x/y/a.png', 'key' => 'y/a.png', 'disk' => 'local']);
    assertEqual($a['id'], $b['id'], 'same file → same attachment (no duplicate)');
    assertEqual(1, count($GLOBALS['WP_POSTS']), 'only one attachment stored');
});

test('attachment bridge: URL filters rewrite our attachments, leave others alone', function () {
    $GLOBALS['WP_POSTS'] = [];
    $res = FluxFilesAttachments::findOrCreate(['url' => 'https://cdn/z/pic.webp', 'key' => 'z/pic.webp', 'disk' => 'r2']);
    // ours → rewritten to the FluxFiles URL
    assertEqual('https://cdn/z/pic.webp', FluxFilesAttachments::filterUrl('http://wp/wp-content/uploads/pic.webp', $res['id']), 'our attachment URL rewritten');
    $img = FluxFilesAttachments::filterImageSrc(['http://wp/local.webp', 800, 600, false], $res['id'], 'full', false);
    assertEqual('https://cdn/z/pic.webp', $img[0], 'our image src rewritten');
    // a normal attachment (no marker) → untouched
    $GLOBALS['WP_POSTS'][999] = ['post' => [], 'meta' => []];
    assertEqual('http://wp/normal.jpg', FluxFilesAttachments::filterUrl('http://wp/normal.jpg', 999), 'normal attachment untouched');
});

test('attachment bridge: get_attached_file gives our attachments a never-existing path so WP treats them as images', function () {
    if (!function_exists('wp_get_upload_dir')) { function wp_get_upload_dir() { return ['basedir' => '/var/www/wp-content/uploads']; } }
    $GLOBALS['WP_POSTS'] = [];
    $res = FluxFilesAttachments::findOrCreate(['url' => 'https://cdn/z/pic.webp', 'key' => 'z/pic.webp', 'disk' => 'r2']);
    $p = FluxFilesAttachments::filterAttachedFile('', $res['id']);
    assertTrue(is_string($p) && $p !== '', 'empty _wp_attached_file gets a placeholder');
    assertEqual('/var/www/wp-content/uploads/fluxfiles-offload/ff-' . $res['id'] . '/pic.webp', $p, 'visible (non-dot) folder of its own, named after the file');
    $other = FluxFilesAttachments::findOrCreate(['url' => 'https://cdn/other/pic.webp', 'key' => 'other/pic.webp', 'disk' => 'r2']);
    assertTrue(FluxFilesAttachments::filterAttachedFile('', $other['id']) !== $p, 'two files with the same name never share a placeholder (a delete could hit the other one\'s crop)');
    assertEqual('/real/file.jpg', FluxFilesAttachments::filterAttachedFile('/real/file.jpg', $res['id']), 'a real path is never replaced');
    $GLOBALS['WP_POSTS'][998] = ['post' => [], 'meta' => []];
    assertEqual('', FluxFilesAttachments::filterAttachedFile('', 998), 'a normal attachment is left alone');
});

test('attachment bridge: wired into the plugin (routes + button + block)', function () {
    $apiSrc = (string) file_get_contents(__DIR__ . '/../includes/FluxFilesApi.php');
    $mbSrc  = (string) file_get_contents(__DIR__ . '/../includes/FluxFilesMediaButton.php')
        . (string) file_get_contents(__DIR__ . '/../assets/media-button.js');
    assertTrue(strpos($apiSrc, "'/attach'") !== false, 'API registers the /attach route');
    assertTrue(strpos($apiSrc, 'checkCanUpload') !== false, 'attach route gated by upload_files cap');
    assertTrue(strpos($mbSrc, 'attach') !== false, 'media button calls the attach endpoint');
    assertTrue(is_file(__DIR__ . '/../assets/block.js'), 'Gutenberg block script exists');
    assertTrue(is_file(__DIR__ . '/../includes/FluxFilesBlock.php'), 'block registrar exists');
});

test('attachment bridge: syncs alt text + caption onto the attachment', function () {
    $GLOBALS['WP_POSTS'] = [];
    $res = FluxFilesAttachments::findOrCreate([
        'url' => 'https://cdn/x/hero.jpg', 'key' => 'x/hero.jpg', 'disk' => 's3',
        'basename' => 'hero.jpg', 'alt' => 'A mountain at dawn', 'caption' => 'Shot on location',
    ]);
    assertEqual('A mountain at dawn', $GLOBALS['WP_POSTS'][$res['id']]['meta']['_wp_attachment_image_alt'], 'alt synced');
    assertEqual('Shot on location', $GLOBALS['WP_POSTS'][$res['id']]['post']['post_excerpt'], 'caption → excerpt');
});

test('srcset: offloaded image gets a real responsive srcset from FluxFiles variants', function () {
    $GLOBALS['WP_POSTS'] = [];
    $res = FluxFilesAttachments::findOrCreate([
        'url' => 'https://cdn/p/big.jpg', 'key' => 'p/big.jpg', 'disk' => 's3',
        'basename' => 'big.jpg', 'width' => 2400, 'height' => 1600,
        'variants' => [
            'thumb'  => ['url' => 'https://cdn/p/big-thumb.webp'],
            'medium' => ['url' => 'https://cdn/p/big-medium.webp'],
            'large'  => ['url' => 'https://cdn/p/big-large.webp'],
        ],
    ]);
    $stored = json_decode($GLOBALS['WP_POSTS'][$res['id']]['meta']['_fluxfiles_variants'], true);
    // thumb 150, medium 768, large 1920 + original 2400
    assertEqual('https://cdn/p/big-thumb.webp', $stored['150'], 'thumb → 150w');
    assertEqual('https://cdn/p/big-medium.webp', $stored['768'], 'medium → 768w');
    assertEqual('https://cdn/p/big-large.webp', $stored['1920'], 'large → 1920w');
    assertEqual('https://cdn/p/big.jpg', $stored['2400'], 'original → natural width');

    // The filter turns stored variants into WP srcset sources.
    $sources = FluxFilesAttachments::filterSrcset([], [2400, 1600], 'https://cdn/p/big.jpg', [], $res['id']);
    assertEqual(4, count($sources), 'four srcset candidates');
    assertEqual('https://cdn/p/big-medium.webp', $sources[768]['url'], 'source keyed by width');
    assertEqual('w', $sources[768]['descriptor'], 'width descriptor');
    // A normal attachment (no variants) → WP result untouched.
    $GLOBALS['WP_POSTS'][777] = ['post' => [], 'meta' => []];
    assertEqual(['x'], FluxFilesAttachments::filterSrcset(['x'], [100, 100], 'u', [], 777), 'non-FluxFiles untouched');
});

test('stableUrl: public/local yield stable URLs, private/sftp are rejected', function () {
    // public S3 with a CDN → stable
    assertEqual('https://cdn.example.com/wp/pic.jpg',
        FluxFilesAttachments::stableUrl(['driver' => 's3', 'visibility' => 'public', 'public_url' => 'https://cdn.example.com'], 'wp/pic.jpg'),
        'public S3 uses public_url');
    // local (non-gated) → stable
    assertEqual('/storage/uploads/a/b.png',
        FluxFilesAttachments::stableUrl(['driver' => 'local', 'url' => '/storage/uploads'], 'a/b.png'),
        'local uses disk url');
    // private S3 → null (presigned expires)
    assertEqual(null, FluxFilesAttachments::stableUrl(['driver' => 's3', 'visibility' => 'private', 'bucket' => 'b'], 'k'), 'private S3 rejected');
    // gated local → null
    assertEqual(null, FluxFilesAttachments::stableUrl(['driver' => 'local', 'url' => '/u', 'private' => true], 'k'), 'gated local rejected');
    // sftp → null
    assertEqual(null, FluxFilesAttachments::stableUrl(['driver' => 'sftp'], 'k'), 'sftp rejected');
});

test('isUnsafeKey: reserved names are matched folded, ordinary non-ASCII keys are not', function () {
    foreach (['_FLUXFILES/x', "_fluxfile\u{017F}/index.json", "a/_variant\u{017F}/b.webp", "a.txt.meta.j\u{017F}on", '.htaccess'] as $k) {
        assertTrue(FluxFilesAttachments::isUnsafeKey($k), bin2hex($k) . ' must be refused');
    }
    foreach (['Tài liệu/Báo cáo.pdf', 'straße/Ảnh.jpg'] as $k) {
        assertTrue(!FluxFilesAttachments::isUnsafeKey($k), "{$k} is an ordinary key");
    }
});

test('delete sync: onDelete is a no-op unless opted in, and only for our attachments', function () {
    $GLOBALS['WP_POSTS'] = [];
    // a normal (non-FluxFiles) attachment → locate returns null → onDelete does nothing
    $GLOBALS['WP_POSTS'][501] = ['post' => [], 'meta' => []];
    assertEqual(null, FluxFilesAttachments::locate(501), 'non-FluxFiles attachment not located');
    // a FluxFiles attachment → located
    $res = FluxFilesAttachments::findOrCreate(['url' => 'https://cdn/d/e.jpg', 'key' => 'd/e.jpg', 'disk' => 'local']);
    $loc = FluxFilesAttachments::locate($res['id']);
    assertEqual('d/e.jpg', $loc['key'], 'FluxFiles attachment located by key');
    assertEqual('local', $loc['disk'], 'disk resolved');
    // onDelete with the option OFF must not throw and must not attempt storage deletion
    $GLOBALS['WP_OPTIONS']['fluxfiles_delete_storage'] = '0';
    FluxFilesAttachments::onDelete($res['id']); // no exception = pass (option off → skip)
    assertTrue(true, 'onDelete safe when delete-from-storage is off');
});

test('media parity: featured image + native-picker integration wired', function () {
    $blockJs = (string) file_get_contents(__DIR__ . '/../assets/block.js');
    assertTrue(strpos($blockJs, 'featured_media') !== false, 'block can set the featured image');
    assertTrue(is_file(__DIR__ . '/../assets/media-integration.js'), 'native media integration script exists');
    assertTrue(is_file(__DIR__ . '/../includes/FluxFilesMediaIntegration.php'), 'native integration registrar exists');
    $intSrc = (string) file_get_contents(__DIR__ . '/../includes/FluxFilesMediaIntegration.php');
    assertTrue(strpos($intSrc, 'fluxfiles_replace_picker') !== false, 'native picker is opt-in via a setting');
    assertTrue(strpos($intSrc, 'wp_enqueue_media') !== false, 'integration loads the native media JS');
});

// ── No paid plumbing in the free plugin ──────────────────────────────────────
// The licence key, the module-engine settings and the self-updater moved to the
// separate FluxFiles Pro plugin; the free (WordPress.org) build must carry none of it.

test('gates read the licence through the plugin, never straight from the env', function () {
    // LicenseManager::fromEnv() ignores the extension filter entirely.
    $api = (string) file_get_contents(__DIR__ . '/../includes/FluxFilesApi.php');
    assertTrue(strpos($api, 'LicenseManager::fromEnv()') === false, 'no fromEnv() left in the REST proxy');
    assertTrue(substr_count($api, 'FluxFilesPlugin::license()') >= 3, 'gates go through the plugin helper');
});

test('no licence / updater / module-engine plumbing remains in the plugin', function () {
    $root = realpath(__DIR__ . '/..');
    $files = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        $path = $f->getPathname();
        if (strpos($path, '/vendor/') !== false || strpos($path, '/tests/') !== false) { continue; }
        if (preg_match('/\.(php|js)$/', $path) === 1) { $files[] = $path; }
    }
    assertTrue(count($files) > 5, 'scanned the plugin sources');
    $banned = ['fluxfiles_license_key', 'upgrader_pre_download', 'plugins_api', 'pre_set_site_transient_update_plugins',
               'fluxfiles_module_env', 'seedModuleEnv', 'FluxFilesUpdater', 'LicenseManager',
               'site_transient_update_plugins', 'upgrader_post_install', 'http_request_args'];
    foreach ($files as $f) {
        $src = (string) file_get_contents($f);
        foreach ($banned as $needle) {
            assertTrue(strpos($src, $needle) === false, basename($f) . ' must not contain ' . $needle);
        }
    }
    assertTrue(!is_file(__DIR__ . '/../includes/FluxFilesUpdater.php'), 'the updater file is gone');
});

test('the reference update server reads the licence from the header, both spellings', function () {
    // Apache+CGI/FastCGI drops `Authorization` unless explicitly passed through, and
    // re-exposes it as REDIRECT_HTTP_AUTHORIZATION. Reading only the plain spelling
    // makes every client on such a host look unlicensed, with no error to explain it.
    $src = (string) file_get_contents(__DIR__ . '/../../../docs/update-server.example.php');
    assertTrue(strpos($src, "REDIRECT_HTTP_AUTHORIZATION") !== false,
        'the CGI spelling is accepted too');
    assertTrue(strpos($src, "\$_GET['license']") === false,
        'the server never accepts the licence from the query string');
});

test('Authorization stripped by the host: the X-FluxFiles-Authorization twin is the last-resort carrier', function () {
    // Plain permalinks on Apache leave WordPress without its .htaccess rewrite block, so
    // `Authorization` never reaches PHP and every proxied call answered 401. The UI sends a twin
    // header there; it is read only when no real Authorization variable exists.
    require_once __DIR__ . '/../includes/FluxFilesApi.php';
    $keep = [$_SERVER['HTTP_AUTHORIZATION'] ?? null, $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? null, $_SERVER['HTTP_X_FLUXFILES_AUTHORIZATION'] ?? null];
    unset($_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION']);
    $_SERVER['HTTP_X_FLUXFILES_AUTHORIZATION'] = 'Bearer twin.jwt.value';
    assertEqual('Bearer twin.jwt.value', FluxFilesApi::serverAuthorization(), 'twin used when Authorization is absent');
    $_SERVER['HTTP_AUTHORIZATION'] = '';   // WordPress's .htaccess block exports an empty value when the header was not sent
    assertEqual('Bearer twin.jwt.value', FluxFilesApi::serverAuthorization(), 'an empty HTTP_AUTHORIZATION does not mask the twin');
    unset($_SERVER['HTTP_AUTHORIZATION']);
    $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] = 'Bearer redirect.jwt.value';
    assertEqual('Bearer redirect.jwt.value', FluxFilesApi::serverAuthorization(), 'real (redirected) Authorization wins');
    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer real.jwt.value';
    assertEqual('Bearer real.jwt.value', FluxFilesApi::serverAuthorization(), 'real Authorization wins over the twin');
    foreach (['HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION', 'HTTP_X_FLUXFILES_AUTHORIZATION'] as $i => $k) {
        $keep[$i] === null ? (function () use ($k) { unset($_SERVER[$k]); })() : ($_SERVER[$k] = $keep[$i]);
    }
    // The UI sends the twin only through the WordPress proxy endpoint, never in a URL.
    $ui = (string) file_get_contents(__DIR__ . '/../../core/assets/src/core/api.js');
    assertTrue(strpos($ui, "'X-FluxFiles-Authorization'") !== false && strpos($ui, '/fluxfiles/v1') !== false, 'UI sends the twin for the WP endpoint');
});

test('plugin no longer declares Update URI (updates come from wordpress.org)', function () {
    $head = (string) file_get_contents(__DIR__ . '/../fluxfiles.php');
    assertTrue(strpos($head, 'Update URI:') === false, 'Update URI header absent');
});

// ── Share + Intake over the WordPress proxy ──────────────────────────────────
// WordPress is the channel the strategy calls "bread-and-butter", and until now a
// customer who bought Pro could not use either hero product here: the REST API
// exposed none of the endpoints and the plugin stripped the claims.

test('share/intake: the claims are forwarded now that the endpoints exist', function () {
    $tok = FluxFilesPlugin::generateToken(1, ['allow_share' => true, 'allow_intake' => true]);
    $p = \FluxFiles\JwtCompat::decode($tok, $GLOBALS['WP_OPTIONS']['fluxfiles_secret']);
    assertEqual(true, $p->allow_share ?? null, 'allow_share reaches the token');
    assertEqual(true, $p->allow_intake ?? null, 'allow_intake reaches the token');
});

test('share/intake: base URLs point at this site, not a path WordPress lacks', function () {
    // Left empty, the module falls back to the request origin + /public/share.html —
    // a path a WordPress site does not serve, so every link would 404.
    $tok = FluxFilesPlugin::generateToken(1, ['allow_share' => true]);
    $p = \FluxFiles\JwtCompat::decode($tok, $GLOBALS['WP_OPTIONS']['fluxfiles_secret']);
    $base = (string) ($p->share_base_url ?? '');
    assertEqual('http://wp.test/wp-json/fluxfiles/v1/api/fm/share/page', $base, 'points at this site\'s REST page route');
    // The module appends `&token=…` itself. A base that already carried one would
    // produce two, and the first (empty) one wins.
    assertTrue(strpos($base, 'token=') === false, 'the base carries NO token');
});

test('share/intake: an explicit base_url override still wins', function () {
    $tok = FluxFilesPlugin::generateToken(1, [
        'allow_share' => true, 'share_base_url' => 'https://files.acme.com/s',
    ]);
    $p = \FluxFiles\JwtCompat::decode($tok, $GLOBALS['WP_OPTIONS']['fluxfiles_secret']);
    assertEqual('https://files.acme.com/s', $p->share_base_url ?? null);
});

test('the seven PUBLIC share/intake routes are deliberately unauthenticated', function () {
    // A recipient has no WordPress account and no JWT — the share token in the query
    // string is the whole gate. If someone "tightens" these to checkAuth, every share
    // link 401s for exactly the people it is for, so the intent is asserted here.
    $api = wpRouteSource();
    foreach (['/share/info', '/share/unlock', '/share/file', '/share/page', '/intake/info', '/intake/upload', '/intake/page'] as $r) {
        assertTrue(strpos($api, "\$p . '{$r}'") !== false, "public route registered: {$r}");
    }
    assertTrue(strpos($api, "'permission_callback' => '__return_true'") !== false,
        'public routes use __return_true');
    // …and the operator routes must NOT be public.
    foreach (['/share/list', '/share/revoke', '/intake/list', '/intake/revoke'] as $r) {
        $pos = strpos($api, "\$p . '{$r}'");
        assertTrue($pos !== false, "operator route registered: {$r}");
        $window = substr($api, $pos, 200);
        assertTrue(strpos($window, '__return_true') === false, "{$r} is NOT public");
    }
});

test('public routes delegate to the module dispatcher rather than reimplementing the checks', function () {
    // A second copy of the traversal guards, the MIME rules, the brute-force limiter
    // and the download counter is how a hole appears on one platform only.
    $api = (string) file_get_contents(__DIR__ . '/../includes/FluxFilesApi.php');
    assertTrue(strpos($api, 'PublicRoutes::dispatch(') !== false, 'hands the request to core\'s PublicRoutes');
    assertTrue(strpos($api, 'new \\FluxFiles\\PublicContext(') !== false, 'builds a PublicContext');
    assertTrue(strpos($api, 'handleSharePublic(') === false, 'no call into the legacy in-core share handler');
    assertTrue(strpos($api, 'handleIntakePublic(') === false, 'no call into the legacy in-core intake handler');
    assertTrue(strpos($api, 'PublicLinks.php') === false, 'does not include the legacy core file');
    // WordPress uploads live under wp-content, not under the core directory: without
    // passing its own DiskManager the module resolves against a directory holding
    // none of the files.
    assertTrue(strpos($api, '$this->diskManager,') !== false && strpos($api, 'FluxFilesPlugin::diskConfigs(),') !== false,
        'the WP DiskManager is injected');
    assertTrue(strpos($api, "FluxFilesPlugin::license(),\n            true,\n") !== false,
        'the option-aware licence is passed and the context is host-injected');
    assertTrue(strpos($api, "fn () => \$this->mailer()\n        ));") !== false, 'the site mail transport is injected as a lazy, final resolver');
});

test('every outbound fetch in the plugin goes through the WordPress HTTP API (no cURL transport/fetcher left to default to)', function () {
    require_once __DIR__ . '/../includes/FluxFilesUrlFetcher.php';
require_once __DIR__ . '/../includes/FluxFilesAiTransport.php';
    $api = (string) file_get_contents(__DIR__ . '/../includes/FluxFilesApi.php');
    assertTrue(strpos($api, 'new UrlImporter($claims, $fm, new \\FluxFilesUrlFetcher())') !== false, 'URL import gets the wp fetcher');
    assertTrue(strpos($api, 'new BucketDoctor($this->diskManager, self::httpTransport(), new \\FluxFilesUrlFetcher())') !== false, 'bucket doctor gets the wp transport + fetcher');
    assertEqual(0, substr_count($api, 'CurlTransport'), 'no direct CurlTransport use');
    assertTrue((new FluxFilesUrlFetcher()) instanceof \FluxFiles\UrlFetcherInterface, 'fetcher implements core\'s interface');
    assertTrue(strpos((string) file_get_contents(__DIR__ . '/../../../scripts/build-wordpress.sh'), 'api/CurlTransport.php') !== false, 'the build drops CurlTransport');
});

test('FluxFilesHttpTransport maps core requests onto wp_remote_request and never throws', function () {
    require_once __DIR__ . '/../includes/FluxFilesHttpTransport.php';
    $GLOBALS['WP_REMOTE'] = null;
    $GLOBALS['WP_REMOTE_CALL'] = null;
    if (!function_exists('wp_remote_request')) {
        function wp_remote_request($url, $args = []) {
            $GLOBALS['WP_REMOTE_CALL'] = [$url, $args];
            $r = $GLOBALS['WP_REMOTE'];
            if ($r instanceof Throwable) { throw $r; }
            return $r;
        }
    }
    if (!function_exists('is_wp_error')) { function is_wp_error($v) { return $v instanceof WP_Error; } }
    if (!function_exists('wp_remote_retrieve_headers')) { function wp_remote_retrieve_headers($r) { return $r['headers'] ?? []; } }
    if (!function_exists('wp_remote_retrieve_response_code')) { function wp_remote_retrieve_response_code($r) { return $r['response']['code'] ?? ''; } }
    if (!function_exists('wp_remote_retrieve_body')) { function wp_remote_retrieve_body($r) { return $r['body'] ?? ''; } }

    $t = new FluxFilesHttpTransport();
    assertTrue($t instanceof \FluxFiles\HttpTransportInterface, 'implements core\'s interface');

    $GLOBALS['WP_REMOTE'] = ['response' => ['code' => 201], 'body' => 'ok', 'headers' => ['Content-Type' => 'text/x', 'X-Multi' => ['a', 'b']]];
    $r = $t->request('post', 'https://example.test/x', ['Authorization: Bearer k', 'Content-Type' => 'application/json'], '{}', 7);
    [$url, $args] = $GLOBALS['WP_REMOTE_CALL'];
    assertEqual('https://example.test/x', $url, 'url passed through');
    assertTrue($args['redirection'] === 0, 'redirects are never followed');
    assertEqual('POST', $args['method'], 'method upper-cased');
    assertEqual(7, $args['timeout'], 'timeout');
    assertEqual('{}', $args['body'], 'body');
    assertEqual(['Authorization' => 'Bearer k', 'Content-Type' => 'application/json', 'user-agent' => 'FluxFiles'], $args['headers'], 'both header shapes accepted');
    assertEqual(201, $r['status'], 'status');
    assertEqual('ok', $r['body'], 'body returned');
    assertEqual(['content-type' => 'text/x', 'x-multi' => 'a, b'], $r['headers'], 'response headers lower-cased');

    $GLOBALS['WP_REMOTE'] = new WP_Error('http_request_failed', 'cURL error 28');
    $r = $t->request('GET', 'https://example.test/x');
    assertEqual(0, $r['status'], 'WP_Error -> status 0');
    assertEqual('', $r['body'], 'empty body');
    assertTrue(strpos((string) ($r['error'] ?? ''), 'cURL error 28') !== false, 'error message carried');
    assertTrue(!array_key_exists('body', $GLOBALS['WP_REMOTE_CALL'][1]), 'no body key without a body');

    $GLOBALS['WP_REMOTE'] = ['response' => ['code' => ''], 'body' => 'x', 'headers' => []];
    $r = $t->request('GET', 'https://example.test/x');
    assertTrue($r['status'] === 0 && ($r['error'] ?? '') !== '', 'status 0 always carries an error message');

    $GLOBALS['WP_REMOTE'] = ['response' => ['code' => 200], 'body' => '', 'headers' => new class { public function getAll() { return ['Content-Type' => 'a/b', 'X-Two' => ['1', '2']]; } }];
    $r = $t->request('GET', 'https://example.test/x');
    assertEqual(['content-type' => 'a/b', 'x-two' => '1, 2'], $r['headers'], 'a getAll() header object is flattened');
    assertEqual('FluxFiles', $GLOBALS['WP_REMOTE_CALL'][1]['headers']['user-agent'], 'default user-agent is sent');
    $t->request('GET', 'https://example.test/x', ['User-Agent' => 'Custom/1']);
    assertEqual(['User-Agent' => 'Custom/1'], $GLOBALS['WP_REMOTE_CALL'][1]['headers'], 'a caller-set user-agent is kept');

    $GLOBALS['WP_REMOTE'] = new RuntimeException('boom');
    $r = $t->request('GET', 'https://example.test/x');
    assertEqual(0, $r['status'], 'a throwing HTTP API is contained');
});

test('debugLog is silent without WP_DEBUG and writes with it', function () {
    $run = static function (string $define): string {
        $f = tempnam(sys_get_temp_dir(), 'ffdl') . '.php';
        $log = $f . '.log';
        file_put_contents($f, '<?php define("ABSPATH", "/"); ' . $define . ' ini_set("error_log", $argv[2]); ini_set("log_errors", "1");'
            . 'require $argv[1]; FluxFilesPlugin::debugLog("fx-debug-marker");');
        $p = proc_open([PHP_BINARY, $f, __DIR__ . '/../includes/FluxFilesPlugin.php', $log], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        proc_close($p);
        $out = (string) @file_get_contents($log);
        @unlink($f);
        @unlink($log);
        return $out;
    };
    assertTrue(strpos($run(''), 'fx-debug-marker') === false, 'silent without WP_DEBUG');
    assertTrue(strpos($run('define("WP_DEBUG", false);'), 'fx-debug-marker') === false, 'silent with WP_DEBUG false');
    assertTrue(strpos($run('define("WP_DEBUG", true);'), 'fx-debug-marker') !== false, 'logs with WP_DEBUG');
    $api = (string) file_get_contents(__DIR__ . '/../includes/FluxFilesApi.php')
        . (string) file_get_contents(__DIR__ . '/../includes/FluxFilesRateLimiterStorage.php');
    assertTrue(strpos($api, 'error_log(') === false, 'no raw error_log in the API / limiter');
});

test('REST share/page + intake/page are registered as public routes', function () {
    $api = wpRouteSource();
    foreach (['/share/page', '/intake/page'] as $r) {
        $pos = strpos($api, "\$p . '{$r}'");
        assertTrue($pos !== false, "route registered: {$r}");
        assertTrue(strpos(substr($api, $pos, 300), "'permission_callback' => '__return_true'") !== false, "{$r} is public (literal __return_true)");
    }
});

test('retention / fixity / verify prefer the module seam and 501 module_update_required without one', function () {
    $api = (string) file_get_contents(__DIR__ . '/../includes/FluxFilesApi.php');
    foreach (['RetentionProviderInterface', 'FixityProviderInterface', 'AuditVerifierInterface'] as $i) {
        // The released provider interfaces gate the level-1 path (legacyInterface:), the verifier is an instanceof.
        assertTrue(strpos($api, 'instanceof \\FluxFiles\\' . $i) !== false || strpos($api, 'legacyInterface: \\FluxFiles\\' . $i . '::class') !== false, "dispatches to {$i}");
    }
    // Floor is core ^1.1.0, which carries only the module seam: no pre-seam fallbacks.
    assertTrue(strpos($api, 'method_exists(') === false, 'no method_exists() fallbacks to a pre-seam core');
    assertTrue(strpos($api, 'class_exists(\\FluxFiles\\PublicRoutes::class)') === false, 'no PublicRoutes existence guard');
    // The shared dispatch (FluxFilesModuleBridge) owns the 501 for a module with neither interface nor method.
    $bridge = (string) file_get_contents(__DIR__ . '/../includes/FluxFilesModuleBridge.php');
    assertTrue(substr_count($api . $bridge, "'module_update_required'") >= 3, 'otherwise 501 module_update_required');
});


test('fixity host wiring: anchor row (scope key + mac=), fixity_rebaseline, 5th-arg reflection 501', function () {
    $src = (string) file_get_contents(__DIR__ . '/../includes/FluxFilesApi.php');
    $pos = strpos($src, 'function handleFixityCheck(');
    assertTrue($pos !== false, 'handler present');
    $h = substr($src, $pos, 4500);
    foreach (["'rebaseline'", 'ReflectionMethod', 'getNumberOfParameters() < 5', "'module_update_required'", "'fixity_rebaseline'", "'fixity_check'", "scopePath('')", "' mac='"] as $needle) {
        assertTrue(strpos($h, $needle) !== false, "contains {$needle}");
    }
});

// ── error() passthrough regression (B1) ─────────────────────────────────────
// error() used to be declared with only (message, status), so every `catch
// (ApiException $e) { return $this->error($e->getMessage(), $e->getHttpCode(),
// $e->getErrorCode(), $e->getErrorParams()); }` call site silently dropped the
// extra two args (PHP does not warn on this). fm.js reads `error_code`/
// `error_params` off the JSON body to localise the message and branch the UI —
// without them every WordPress error came through as an unlocalised, code-less
// string. These tests drive REAL route handlers end-to-end (not error()
// directly) so a regression at either the signature OR a call site is caught.

// Minimal WP_REST_Request/WP_REST_Response stand-ins — good enough for the
// handler methods actually used below (get_json_params/get_param/get_params).
if (!class_exists('WP_REST_Request')) {
    class WP_REST_Request {
        private array $body;
        private array $query;
        public function __construct(array $body = [], array $query = []) { $this->body = $body; $this->query = $query; }
        public function get_json_params() { return $this->body; }
        public function get_params() { return $this->body + $this->query; }
        public function get_param($key) { return $this->body[$key] ?? $this->query[$key] ?? null; }
        public function get_file_params() { return []; }
        public function get_header($name) { return null; }
        public function get_method() { return 'POST'; }
        public function get_route() { return ''; }
        public function get_body_params() { return $this->body; }
        public function get_query_params() { return $this->query; }
        public function get_body() { return ''; }
    }
}
if (!class_exists('WP_REST_Response')) {
    class WP_REST_Response {
        private $data;
        private int $status;
        public function __construct($data, int $status = 200) { $this->data = $data; $this->status = $status; }
        public function get_data() { return $this->data; }
        public function get_status(): int { return $this->status; }
        private array $headers = [];
        public function header(string $key, string $value): void { $this->headers[$key] = $value; }
        public function get_headers(): array { return $this->headers; }
    }
}

require_once __DIR__ . '/../includes/FluxFilesDbSchema.php';
require_once __DIR__ . '/../includes/FluxFilesRateLimiterStorage.php';
require_once __DIR__ . '/../includes/FluxFilesTransientRateLimiter.php';

/**
 * The default `$wpdb` of this runtime: just enough of MySQL for the plugin's rate
 * limiter (the plugin keeps rate state only in `{prefix}fluxfiles_rate_limits`) and
 * for FluxFilesDbSchema::install()'s table check. Tests that need another shape swap
 * in a WpdbSpy and restore this one afterwards. `reset()` empties the limiter.
 */
class FxRateWpdb
{
    public string $prefix = 'wp_';
    public string $charset = 'utf8mb4';
    public string $last_error = '';
    /** @var array<int, array{identifier:string,bucket:string,ts:int}> */
    public array $rows = [];
    private int $nextId = 1;

    public function reset(): void { $this->rows = []; }
    public function suppress_errors($on = true) { return false; }
    public function esc_like($s) { return addcslashes((string) $s, '_%\\'); }
    public function get_charset_collate(): string { return 'DEFAULT CHARSET=utf8mb4'; }

    public function prepare(string $sql, ...$args)
    {
        $args = isset($args[0]) && is_array($args[0]) ? $args[0] : $args;
        $i = 0;
        return preg_replace_callback('/%[sdi]/', function ($m) use (&$i, $args) {
            $v = $args[$i++] ?? null;
            if ($m[0] === '%i') {
                return '`' . str_replace('`', '``', (string) $v) . '`';
            }
            return $m[0] === '%d' ? (string) (int) $v : "'" . addslashes((string) $v) . "'";
        }, $sql);
    }

    /** @return string[] the quoted literals of $sql, unescaped */
    private static function literals(string $sql): array
    {
        preg_match_all("/'((?:[^'\\\\]|\\\\.)*)'/", $sql, $m);
        return array_map('stripslashes', $m[1]);
    }

    public function query(string $sql)
    {
        if (preg_match('/^INSERT INTO `?\S*fluxfiles_rate_limits`? \(identifier, bucket, ts\) VALUES \((.*), (\d+)\)$/s', $sql, $m)) {
            [$id, $bucket] = self::literals($m[1]);
            $this->rows[$this->nextId++] = ['identifier' => $id, 'bucket' => $bucket, 'ts' => (int) $m[2]];
            return 1;
        }
        if (preg_match('/^DELETE FROM `\S*fluxfiles_rate_limits` WHERE id = (\d+)$/', $sql, $m)) {
            unset($this->rows[(int) $m[1]]);
            return 1;
        }
        if (preg_match("/^DELETE FROM `\S*fluxfiles_rate_limits` WHERE bucket = '([^']*)' AND ts < (\d+)$/", $sql, $m)) {
            $this->rows = array_filter($this->rows, fn ($r) => !($r['bucket'] === $m[1] && $r['ts'] < (int) $m[2]));
            return 1;
        }
        return 1;
    }

    public function get_var(string $sql)
    {
        if (str_starts_with($sql, 'SELECT GET_LOCK') || str_starts_with($sql, 'SELECT RELEASE_LOCK')) {
            return '1';
        }
        if (str_starts_with($sql, 'SHOW TABLES LIKE')) {
            return str_replace('\\', '', self::literals($sql)[0] ?? '');
        }
        return null;
    }

    public function get_results(string $sql, $output = null)
    {
        if (str_starts_with($sql, 'SELECT id, ts FROM') && str_contains($sql, 'fluxfiles_rate_limits')) {
            [$id, $bucket] = self::literals($sql);
            $out = [];
            foreach ($this->rows as $k => $r) {
                if ($r['identifier'] === $id && $r['bucket'] === $bucket) {
                    $out[] = ['id' => $k, 'ts' => $r['ts']];
                }
            }
            return $out;
        }
        return [];
    }
}
if (!function_exists('update_option')) { function update_option($k, $v, $autoload = null) { $GLOBALS['WP_OPTIONS'][$k] = $v; return true; } }
if (!function_exists('add_option')) { function add_option($k, $v = '', $dep = '', $autoload = null) { if (array_key_exists($k, $GLOBALS['WP_OPTIONS'])) { return false; } $GLOBALS['WP_OPTIONS'][$k] = $v; return true; } }
if (!function_exists('delete_option')) { function delete_option($k) { unset($GLOBALS['WP_OPTIONS'][$k]); return true; } }
if (!function_exists('dbDelta')) { function dbDelta($sql) { $GLOBALS['FX_DBDELTA'][] = $sql; return []; } }
$GLOBALS['wpdb'] = new FxRateWpdb();
require_once __DIR__ . '/../includes/FluxFilesHttpTransport.php';
require_once __DIR__ . '/../includes/FluxFilesUrlFetcher.php';
require_once __DIR__ . '/../includes/FluxFilesMediaEndpoint.php';
require_once __DIR__ . '/../includes/FluxFilesModuleBridge.php';
require_once __DIR__ . '/../includes/FluxFilesApi.php';
require_once __DIR__ . '/../includes/FluxFilesRoutes.generated.php';

$GLOBALS['WP_OPTIONS']['fluxfiles_default_perms'] = ['read', 'write', 'delete'];
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . FluxFilesPlugin::generateToken(1);

test('error(): ApiException code/params reach the REST response body (missing_param)', function () {
    $api = new FluxFilesApi();
    $resp = $api->handleImportUrl(new WP_REST_Request(['disk' => 'local'])); // no 'url'
    assertTrue($resp instanceof WP_REST_Response, 'handler returns a WP_REST_Response');
    assertEqual(400, $resp->get_status(), 'status forwarded');
    $data = $resp->get_data();
    assertEqual('missing_param', $data['error_code'] ?? null, 'error_code present in body');
    assertTrue(($data['error'] ?? '') !== '', 'human message still present');
});

test('list forwards dirs_only/compact_srcset and /img passes If-None-Match to core', function () {
    $apiSrc = (string) file_get_contents(__DIR__ . '/../includes/FluxFilesApi.php');
    assertTrue(strpos($apiSrc, "\$q('dirs_only') === '1'") !== false, 'handleList forwards dirs_only');
    assertTrue(strpos($apiSrc, "\$q('compact_srcset') === '1'") !== false, 'handleList forwards compact_srcset');
    $m = new ReflectionMethod(FluxFilesApi::class, 'mediaHeaders');
    $m->setAccessible(true);
    $api = (new ReflectionClass(FluxFilesApi::class))->newInstanceWithoutConstructor();
    $mk = static fn (?string $etag) => new class($etag) extends WP_REST_Request {
        public function __construct(private ?string $etag) { parent::__construct(); }
        public function get_header($name) { return $name === 'if_none_match' ? $this->etag : null; }
    };
    $h = $m->invoke($api, $mk('"abc"'));
    assertEqual('"abc"', $h['if_none_match'], 'mediaHeaders() carries If-None-Match');
    assertEqual('', $m->invoke($api, $mk(null))['if_none_match'], 'absent header is an empty string');
});

test('error(): ApiException params reach the REST response body (folder_exists → name)', function () {
    $api = new FluxFilesApi();
    $dirName = 'errtest-dir-' . uniqid();
    $first = $api->handleMkdir(new WP_REST_Request(['disk' => 'local', 'path' => $dirName]));
    assertEqual(200, $first->get_status(), 'first mkdir succeeds');

    // Same folder again → 409 with error_code + error_params (the name of the conflict).
    $second = $api->handleMkdir(new WP_REST_Request(['disk' => 'local', 'path' => $dirName]));
    $data = $second->get_data();
    assertEqual(409, $second->get_status(), 'conflict status forwarded');
    assertEqual('folder_exists', $data['error_code'] ?? null, 'error_code present');
    assertEqual($dirName, $data['error_params']['name'] ?? null, 'error_params carried through');
});

test('audit: a refused (403) request is logged as access_denied', function () {
    $keepAuth = $_SERVER['HTTP_AUTHORIZATION'];
    $keepGet = $_GET;
    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . FluxFilesPlugin::generateToken(7701, ['perms' => ['read']]);
    $_GET = ['disk' => 'local', 'path' => 'probe-' . uniqid() . '.txt'];
    try {
        $resp = (new FluxFilesApi())->handleDelete(new WP_REST_Request(['disk' => 'local', 'path' => $_GET['path']]));
        assertEqual(403, $resp->get_status(), 'read-only token cannot delete');
        $log = (string) @file_get_contents(FluxFilesPlugin::storagePath() . '/uploads/_fluxfiles/audit.jsonl');
        $hit = null;
        foreach (array_filter(explode("\n", $log)) as $line) {
            $row = json_decode($line, true);
            if (($row['action'] ?? '') === 'access_denied' && ($row['context']['user_id'] ?? '') === '7701') {
                $hit = $row;
            }
        }
        assertTrue($hit !== null, 'access_denied written');
        assertEqual($_GET['path'], $hit['context']['file_key'] ?? null, 'probed key recorded');
        assertTrue(strpos((string) ($hit['context']['detail'] ?? ''), 'permission_denied') === 0, 'error code in detail');
    } finally {
        $_SERVER['HTTP_AUTHORIZATION'] = $keepAuth;
        $_GET = $keepGet;
    }
});

test('audit: refused writes leave virus_blocked / dlp_blocked / legal_hold_blocked lines (core parity)', function () {
    $keepAuth = $_SERVER['HTTP_AUTHORIZATION'];
    $keepPost = $_POST;
    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . FluxFilesPlugin::generateToken(7704, ['perms' => ['read', 'write'], 'prefix' => 'refused']);
    $api = new FluxFilesApi();
    try {
        $api->handleMkdir(new WP_REST_Request(['disk' => 'local', 'path' => 'rf-' . uniqid()])); // authenticates → lastClaims
        $error = new ReflectionMethod(FluxFilesApi::class, 'error');
        $lastReq = new ReflectionProperty(FluxFilesApi::class, 'lastRequest');
        $lastReq->setValue($api, new WP_REST_Request(['disk' => 'local', 'path' => 'docs/in']));
        $error->invoke($api, 'virus', 422, 'virus_detected', ['name' => 'eicar.txt', 'threat' => 'Eicar-Signature']);
        $lastReq->setValue($api, new WP_REST_Request([]));
        $error->invoke($api, 'pii', 422, 'pii_detected', ['name' => 'card.txt', 'entities' => ['CREDIT_CARD', 'IBAN']]);
        $resp = $error->invoke($api, 'held', 403, 'legal_hold_active', ['hold_id' => 'h-1', 'path' => 'held.txt']);
        assertEqual('legal_hold_active', $resp->get_data()['error_code'] ?? null, 'response unchanged');
        $by = [];
        $read = function () use (&$by) {
            $by = [];
            $log = (string) @file_get_contents(FluxFilesPlugin::storagePath() . '/uploads/_fluxfiles/audit.jsonl');
            foreach (array_filter(explode("\n", $log)) as $line) {
                $row = json_decode($line, true);
                if (($row['context']['user_id'] ?? '') === '7704') {
                    $by[$row['action']][] = $row['context'];
                }
            }
        };
        $read();
        assertEqual('refused/docs/in/eicar.txt', $by['virus_blocked'][0]['file_key'] ?? null, 'virus_blocked: scoped key incl. upload folder');
        assertEqual('refused/card.txt', $by['dlp_blocked'][0]['file_key'] ?? null, 'dlp_blocked: scoped key');
        assertEqual('CREDIT_CARD,IBAN', $by['dlp_blocked'][0]['detail'] ?? null, 'entity TYPES only');
        assertEqual('refused/held.txt', $by['legal_hold_blocked'][0]['file_key'] ?? null, 'legal_hold_blocked: scoped key');
        assertEqual('h-1', $by['legal_hold_blocked'][0]['detail'] ?? null, 'hold id as detail');
        assertTrue(!isset($by['access_denied']), 'a hold refusal is not ALSO logged as access_denied');
        $error->invoke($api, 'nope', 403, 'permission_denied', []);
        $read();
        assertEqual(1, count($by['access_denied'] ?? []), 'other 403s still audited as access_denied');
    } finally {
        $_SERVER['HTTP_AUTHORIZATION'] = $keepAuth;
        $_POST = $keepPost;
    }
});

test('audit: a typed token refused at auth is never logged under a previous caller', function () use ($secret) {
    $keepAuth = $_SERVER['HTTP_AUTHORIZATION'];
    $api = new FluxFilesApi();
    try {
        // 1st request authenticates as user 7703 (sets lastClaims)…
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . FluxFilesPlugin::generateToken(7703);
        $api->handleMkdir(new WP_REST_Request(['disk' => 'local', 'path' => 'lc-' . uniqid()]));
        // …2nd presents a stream token as a Bearer → 403 token_not_access inside claims().
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . \FluxFiles\StreamToken::mint('local', 'x', 'evil', 60, $secret);
        $resp = $api->handleDelete(new WP_REST_Request(['disk' => 'local', 'path' => 'x']));
        assertEqual(403, $resp->get_status());
        $log = (string) @file_get_contents(FluxFilesPlugin::storagePath() . '/uploads/_fluxfiles/audit.jsonl');
        foreach (array_filter(explode("\n", $log)) as $line) {
            $row = json_decode($line, true);
            assertTrue(!(($row['action'] ?? '') === 'access_denied' && ($row['context']['user_id'] ?? '') === '7703'),
                'no access_denied attributed to the previous caller');
        }
    } finally {
        $_SERVER['HTTP_AUTHORIZATION'] = $keepAuth;
    }
});

test('audit: presign/zip/share/c2pa/webhook/stream/content are covered in the proxy', function () {
    $src = (string) file_get_contents(__DIR__ . '/../includes/FluxFilesApi.php');
    foreach (["'POST' => 'presign_post'", "'zip_download'", "\$module . '_create'", "\$module . '_revoke'",
              "'c2pa_verify'", "'webhook_test'", "'content_read'", "'notify/' . \$op"] as $needle) {
        assertTrue(strpos($src, $needle) !== false, "proxy logs {$needle}");
    }
    // stream_read (audit_reads) is MediaEndpoint's job now; the proxy must hand it the metadata repo.
    assertTrue((bool) preg_match('/new FluxFilesMediaEndpoint\([^;]*\$this->metaRepo\s*\)/s', $src), 'the media endpoint is given the metadata repo for stream_read');
});

test('audit_reads forwards through the token builder', function () use ($secret) {
    $p = \FluxFiles\JwtCompat::decode(FluxFilesPlugin::generateToken(7702, ['audit_reads' => true]), $secret);
    assertEqual(true, $p->audit_reads ?? null, 'audit_reads forwarded');
});

// ── DB storage backend (FluxFilesDbMetadataHandler) ─────────────────────────────────
// Fast/no-DB coverage of the SQL FluxFilesDbMetadataHandler builds, using a spy
// `wpdb` that records every query() string and lets a test seed canned
// get_row()/get_results()/get_var() responses. Mirrors the shape of
// test-laravel-smoke.php's config-branch wiring check below, plus the SQL
// generation itself since WordPress has no equivalent ORM-query-log fixture.
require_once __DIR__ . '/../includes/FluxFilesWpdbDialect.php';
require_once __DIR__ . '/../includes/FluxFilesWpdbExecutor.php';
require_once __DIR__ . '/../includes/FluxFilesDbMetadataHandler.php';

class WpdbSpy
{
    public string $prefix = 'wp_';
    public string $charset = 'utf8mb4';
    /**
     * The rate limiter's traffic (GET_LOCK … RELEASE_LOCK, the schema's table check)
     * goes to an in-memory FxRateWpdb instead of this spy, so the queues and the query
     * log below hold only what the test is about. False = record it here too.
     */
    public bool $passRate = true;
    private ?FxRateWpdb $rate = null;
    private bool $inLimiter = false;

    private function rateCall(string $method, string $sql)
    {
        if (!$this->passRate) {
            return [false, null];
        }
        $isRate = $this->inLimiter || str_starts_with($sql, 'SELECT GET_LOCK') || str_starts_with($sql, 'SHOW TABLES LIKE')
            || str_starts_with($sql, 'SHOW INDEX') || str_contains($sql, 'fluxfiles_rate_limits');
        if (!$isRate) {
            return [false, null];
        }
        if (str_starts_with($sql, 'SELECT GET_LOCK')) {
            $this->inLimiter = true;
        } elseif (str_starts_with($sql, 'SELECT RELEASE_LOCK')) {
            $this->inLimiter = false;
        }
        $this->rate ??= new FxRateWpdb();
        return [true, $this->rate->$method($sql)];
    }

    public function suppress_errors($on = true) { return false; }
    public function esc_like($s) { return addcslashes((string) $s, '_%\\'); }
    /** like wpdb::$last_error (read by FluxFilesRateLimiterStorage's fallback log line) */
    public string $last_error = '';
    public array $queries = [];
    /** @var array<int, array|null> queue of canned get_row() results, consumed in order */
    public array $rowQueue = [];
    /** @var array<int, array> queue of canned get_results() results, consumed in order */
    public array $resultsQueue = [];
    /** @var array<int, mixed> queue of canned get_var() results, consumed in order */
    public array $varQueue = [];

    public function prepare(string $sql, $args)
    {
        $args = is_array($args) ? $args : array_slice(func_get_args(), 1);
        $i = 0;
        return preg_replace_callback('/%%|%[sdi]/', function ($m) use (&$i, $args) {
            if ($m[0] === '%%') {
                return '%';
            }
            $v = $args[$i++] ?? null;
            if ($m[0] === '%i') {
                return '`' . str_replace('`', '``', (string) $v) . '`';
            }
            return is_int($v) ? (string) $v : "'" . addslashes((string) $v) . "'";
        }, $sql);
    }

    public function query(string $sql)
    {
        [$done, $r] = $this->rateCall('query', $sql);
        if ($done) {
            return $r;
        }
        $this->queries[] = $sql;
        return 1;
    }

    public function get_row(string $sql, $output = ARRAY_A)
    {
        $this->queries[] = $sql;
        return array_shift($this->rowQueue);
    }

    public function get_results(string $sql, $output = ARRAY_A)
    {
        [$done, $r] = $this->rateCall('get_results', $sql);
        if ($done) {
            return $r;
        }
        $this->queries[] = $sql;
        return array_shift($this->resultsQueue) ?? [];
    }

    public function get_var(string $sql)
    {
        [$done, $r] = $this->rateCall('get_var', $sql);
        if ($done) {
            return $r;
        }
        $this->queries[] = $sql;
        return array_shift($this->varQueue);
    }

    public function get_charset_collate(): string
    {
        return 'DEFAULT CHARSET=utf8mb4';
    }
}

function makeWpDbHandler(WpdbSpy $spy): FluxFilesDbMetadataHandler
{
    global $wpdb;
    $wpdb = $spy;
    return new FluxFilesDbMetadataHandler(new \FluxFiles\DiskManager([]));
}

test('FluxFilesDbMetadataHandler::audit() chains under a locked head row and advances it', function () {
    \FluxFiles\AuditChain::configure(str_repeat('k', 40));
    try {
        $spy = new WpdbSpy();
        $prev = str_repeat('a', 64);
        $spy->resultsQueue[] = [['head_hash' => $prev]]; // SELECT head_hash … FOR UPDATE
        makeWpDbHandler($spy)->audit('local', 'upload', ['user_id' => 'u', 'file_key' => 'x.txt']);
        $q = $spy->queries;
        assertEqual('START TRANSACTION', $q[0] ?? null, 'transaction opened');
        assertTrue(str_contains($q[1] ?? '', 'wp_fluxfiles_audit_chain_head') && str_contains($q[1], 'FOR UPDATE'), 'head locked: ' . ($q[1] ?? ''));
        $insert = $q[2] ?? '';
        assertTrue(str_contains($insert, 'prev_hash') && str_contains($insert, "'{$prev}'"), 'row links to the previous head');
        preg_match_all("/'([0-9a-f]{64})'/", $insert, $m);
        $hash = end($m[1]);
        assertTrue($hash !== $prev && strlen((string) $hash) === 64, 'new entry hash written');
        assertTrue(str_contains($q[3] ?? '', 'UPDATE') && str_contains($q[3], (string) $hash), 'head advanced to the new hash');
        assertEqual('COMMIT', $q[4] ?? null, 'committed');
    } finally {
        \FluxFiles\AuditChain::configure('');
    }
});

test('FluxFilesDbMetadataHandler::audit() without a secret stays a plain insert', function () {
    \FluxFiles\AuditChain::configure('');
    $keep = $_ENV['FLUXFILES_SECRET'] ?? null;
    unset($_ENV['FLUXFILES_SECRET']);
    try {
        $spy = new WpdbSpy();
        makeWpDbHandler($spy)->audit('local', 'upload', ['user_id' => 'u']);
        assertEqual(1, count($spy->queries), 'single INSERT');
        assertTrue(str_starts_with($spy->queries[0], 'INSERT INTO wp_fluxfiles_audit_log'), 'plain insert');
    } finally {
        if ($keep !== null) { $_ENV['FLUXFILES_SECRET'] = $keep; }
    }
});

test('FluxFilesDbMetadataHandler::save() upserts with ON DUPLICATE KEY UPDATE against the file_metadata table', function () {
    $spy = new WpdbSpy();
    makeWpDbHandler($spy)->save('local', 'a.txt', ['title' => 'A', 'uploaded_by' => 'u']);
    $sql = implode(' ', $spy->queries);
    assertTrue(str_contains($sql, 'ON DUPLICATE KEY UPDATE'), 'save() uses an upsert');
    assertTrue(str_contains($sql, 'INSERT INTO wp_fluxfiles_file_metadata'), 'save() targets the prefixed file_metadata table');
});

test('FluxFilesDbMetadataHandler::save() keeps created_at sticky from the existing row, not the new call', function () {
    $spy = new WpdbSpy();
    $spy->resultsQueue[] = [['id' => 1, 'title' => 'A', 'alt_text' => null, 'caption' => null, 'tags' => null,
        'owner' => 'u', 'mime' => null, 'size' => null, 'width' => null, 'height' => null,
        'created_at' => '1000', 'modified_at' => null, 'file_hash' => null, 'object_uuid' => null]];
    makeWpDbHandler($spy)->save('local', 'a.txt', ['title' => 'A', 'uploaded_by' => 'u', 'created' => 2000]);
    $sql = implode(' ', $spy->queries);
    assertTrue(str_contains($sql, '1000'), 'sticky created_at (1000) reaches the SQL');
    assertTrue(!str_contains($sql, '2000'), 'the new call\'s created (2000) must NOT override an existing created_at');
});

test('FluxFilesDbMetadataHandler::renameChildren() deletes the destination slot, then updates the source row, in a transaction', function () {
    $spy = new WpdbSpy();
    $spy->resultsQueue[] = [['id' => '5', 'path' => 'old/a.txt']];
    assertEqual(1, makeWpDbHandler($spy)->renameChildren('local', 'old', 'new'));
    $deleteIdx = null; $updateIdx = null;
    foreach ($spy->queries as $i => $q) {
        if ($deleteIdx === null && str_starts_with($q, 'DELETE FROM wp_fluxfiles_file_metadata WHERE disk')) {
            $deleteIdx = $i;
        }
        if ($updateIdx === null && str_starts_with($q, 'UPDATE wp_fluxfiles_file_metadata SET path')) {
            $updateIdx = $i;
        }
    }
    assertTrue($deleteIdx !== null && $updateIdx !== null, 'both a DELETE (destination clear) and UPDATE (move) query ran: ' . json_encode($spy->queries));
    assertTrue($deleteIdx < $updateIdx, 'DELETE (clear destination) must run before UPDATE (move source in) — source wins on collision');
    assertTrue(str_contains($spy->queries[$updateIdx], 'WHERE id = 5'), 'the row id is bound as an int');
    assertTrue(in_array('START TRANSACTION', $spy->queries, true) && in_array('COMMIT', $spy->queries, true), 'wraps the move in a transaction');
});

test('FluxFilesDbMetadataHandler::renameDirPrefix() deletes the source, then checks before inserting at the destination', function () {
    $spy = new WpdbSpy();
    $spy->resultsQueue[] = [['path' => 'old', 'path_hash' => hash('sha256', 'old')]];
    $spy->resultsQueue[] = []; // destination does not already exist -> INSERT should run
    assertEqual(1, makeWpDbHandler($spy)->renameDirPrefix('local', 'old', 'new'));
    $deleteIdx = null; $selectIdx = null; $insertIdx = null;
    foreach ($spy->queries as $i => $q) {
        if ($deleteIdx === null && str_starts_with($q, 'DELETE FROM wp_fluxfiles_directories')) {
            $deleteIdx = $i;
        }
        if ($selectIdx === null && str_starts_with($q, 'SELECT 1 AS x FROM wp_fluxfiles_directories')) {
            $selectIdx = $i;
        }
        if ($insertIdx === null && str_starts_with($q, 'INSERT INTO wp_fluxfiles_directories')) {
            $insertIdx = $i;
        }
    }
    assertTrue($deleteIdx !== null && $selectIdx !== null && $insertIdx !== null, 'DELETE, destination SELECT, and INSERT all ran: ' . json_encode($spy->queries));
    assertTrue($deleteIdx < $selectIdx && $selectIdx < $insertIdx, 'sequence is DELETE source -> SELECT destination -> INSERT (destination wins on collision)');
});

test('FluxFilesWpdbExecutor::translate(): ? becomes %d/%s/NULL outside quotes, every other % is doubled, counts are checked', function () {
    [$sql, $vals] = FluxFilesWpdbExecutor::translate("SELECT * FROM t WHERE a = ? AND b = ? AND c = ? AND d LIKE ? ESCAPE '\\\\' AND e = '?%' AND f = ?", [1, 'x%y', null, '%\\_%', true]);
    assertEqual("SELECT * FROM t WHERE a = %d AND b = %s AND c = NULL AND d LIKE %s ESCAPE '\\\\' AND e = '?%%' AND f = %d", $sql, 'sql');
    assertEqual([1, 'x%y', '%\\_%', 1], $vals, 'values: NULL inlined, bool as int, strings untouched');
    [$sql] = FluxFilesWpdbExecutor::translate('SELECT 50% FROM `odd?name`', []);
    assertEqual('SELECT 50%% FROM `odd?name`', $sql, 'a ? inside an identifier is not a placeholder');
    foreach ([['a = ?', []], ['a = ?', [1, 2]], ["a = 'open", []]] as [$bad, $params]) {
        try {
            FluxFilesWpdbExecutor::translate($bad, $params);
            throw new \RuntimeException("accepted: {$bad}");
        } catch (\FluxFiles\Db\SqlException $e) {
            // expected
        }
    }
});

test('FluxFilesWpdbExecutor: every value goes through $wpdb->prepare(), a null is the keyword NULL, % in a value survives', function () {
    $spy = new WpdbSpy();
    makeWpDbHandler($spy)->save('local', '100%/n.txt', ['title' => "it's 50%"]); // owner/mime/size... are null
    $sql = implode(' ', $spy->queries);
    assertTrue(str_contains($sql, "'100%/n.txt'") && str_contains($sql, "'it\\'s 50%'"), 'values quoted by prepare(), % kept: ' . $sql);
    assertTrue(str_contains($sql, ', NULL,'), 'null columns are SQL NULL');
    assertTrue(!str_contains($sql, '?') && !str_contains($sql, '%s') && !str_contains($sql, '%d'), 'no placeholder left behind');
    $raw = (string) file_get_contents(__DIR__ . '/../includes/FluxFilesWpdbExecutor.php');
    $code = '';
    foreach (token_get_all($raw) as $t) {
        $code .= is_array($t) ? (in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true) ? '' : $t[1]) : $t;
    }
    assertEqual(6, substr_count($code, '$wpdb->get_results(') + substr_count($code, '$wpdb->query(') + substr_count($code, '$wpdb->prepare('), 'select, execute, three fixed transaction keywords, one prepare');
    assertEqual(6, substr_count($raw, '// phpcs:ignore WordPress.DB.'), 'each call site says why it is safe');
});

test('FluxFilesWpdbExecutor: a failed statement throws, and a failed rename rolls back instead of committing half of it', function () {
    $spy = new class extends WpdbSpy {
        public int $failOn = 0;
        public function query(string $sql)
        {
            $this->last_error = '';
            $r = parent::query($sql);
            if ($this->failOn > 0 && str_starts_with($sql, 'UPDATE') && --$this->failOn === 0) {
                $this->last_error = 'Deadlock found';
                return false;
            }
            return $r;
        }
        public function get_results(string $sql, $output = ARRAY_A)
        {
            $this->last_error = '';
            return parent::get_results($sql, $output);
        }
    };
    $spy->resultsQueue[] = [['id' => '5', 'path' => 'old/a.txt'], ['id' => '6', 'path' => 'old/b.txt']];
    $spy->failOn = 2; // the second move fails
    try {
        makeWpDbHandler($spy)->renameChildren('local', 'old', 'new');
        throw new \RuntimeException('no exception');
    } catch (\FluxFiles\Db\SqlException $e) {
        assertTrue(str_contains($e->getMessage(), 'Deadlock found'), 'the database error is in the message');
    }
    assertTrue(in_array('ROLLBACK', $spy->queries, true) && !in_array('COMMIT', $spy->queries, true), 'rolled back, not committed: ' . json_encode($spy->queries));
});

test('FluxFilesDbMetadataHandler trash round-trip decodes JSON columns and casts is_dir/size/deleted_at', function () {
    $spy = new WpdbSpy();
    $spy->resultsQueue[] = [[
        'id' => 'trash-id-1', 'original_key' => 'a/b', 'disk' => 'local', 'basename' => 'b', 'is_dir' => '1',
        'size' => '42', 'deleted_at' => '1700000000', 'owner' => 'u',
        'variants' => '{"thumb":"x"}', 'meta' => '{"title":"t"}', 'files' => '[]', 'dirs' => '[]',
    ]];
    $entry = makeWpDbHandler($spy)->getTrash('local', 'trash-id-1');
    assertTrue($entry !== null, 'getTrash() found the row');
    assertTrue($entry['is_dir'] === true, 'is_dir cast to bool');
    assertTrue($entry['size'] === 42, 'size cast to int');
    assertTrue($entry['deleted_at'] === 1700000000, 'deleted_at cast to int');
    assertEqual(['thumb' => 'x'], $entry['variants'], 'variants JSON decoded');
    assertEqual(['title' => 't'], $entry['meta'], 'meta JSON decoded');
});

test('storage backend option branches metadata repo between StorageMetadataHandler and FluxFilesDbMetadataHandler', function () {
    $apiSrc = (string) file_get_contents(__DIR__ . '/../includes/FluxFilesApi.php');
    assertTrue(
        strpos($apiSrc, "get_option('fluxfiles_storage_backend', 'json') === 'db'") !== false,
        'constructor checks the fluxfiles_storage_backend option'
    );
    assertTrue(strpos($apiSrc, 'new FluxFilesDbMetadataHandler(') !== false, 'constructor can build FluxFilesDbMetadataHandler');

    $bootSrc = (string) file_get_contents(__DIR__ . '/../fluxfiles.php');
    assertTrue(
        strpos($bootSrc, "includes/FluxFilesDbMetadataHandler.php") !== false,
        'fluxfiles.php requires FluxFilesDbMetadataHandler.php'
    );
});

test('WP-CLI: migrate_json_to_db is wired as `wp fluxfiles migrate-json-to-db`', function () {
    $cliSrc = (string) file_get_contents(__DIR__ . '/../includes/FluxFilesCli.php');
    assertTrue(strpos($cliSrc, 'function migrate_json_to_db') !== false, 'FluxFilesCli defines migrate_json_to_db()');
    assertTrue(strpos($cliSrc, 'wp fluxfiles migrate-json-to-db') !== false, 'docblock documents the migrate-json-to-db example');
    assertTrue(strpos($cliSrc, 'FluxFilesDbMetadataHandler(') !== false, 'command targets FluxFilesDbMetadataHandler');
    assertTrue(strpos($cliSrc, 'JsonToDbMigrator(') !== false, 'command builds a JsonToDbMigrator');
});

// A recording register_rest_route() (the same stub the Site Health section defines later).
if (!function_exists('register_rest_route')) { function register_rest_route($ns, $route, $args = []) { $GLOBALS['WP_REST_ROUTES'][] = [$ns, $route, $args]; return true; } }

/** The source that registers the REST routes: FluxFilesApi (the plugin's own) + the generated core routes. */
function wpRouteSource(): string
{
    return (string) file_get_contents(__DIR__ . '/../includes/FluxFilesApi.php') . "\n"
        . (string) file_get_contents(__DIR__ . '/../includes/FluxFilesRoutes.generated.php');
}

test('the generated core route file is fresh (scripts/gen-wp-routes.php --check)', function () {
    // Stage 3 of docs/design/ROUTE-MANIFEST-DESIGN.md: the core routes are generated from the
    // manifest as literal register_rest_route() calls. Skipped against an older core (the
    // adapter-core floor guard), which has no manifest; the generator always reads the sibling core.
    // The generator reads the monorepo's core, so the check belongs to the normal run: the
    // adapter-core floor guard (FLUXFILES_CORE_AUTOLOAD) loads an older core and does not
    // install the monorepo's vendor/.
    if (!class_exists(\FluxFiles\Http\RouteManifest::class) || getenv('FLUXFILES_CORE_AUTOLOAD')) {
        return;
    }
    $php = escapeshellarg(PHP_BINARY);
    $script = escapeshellarg(__DIR__ . '/../../../scripts/gen-wp-routes.php');
    exec("{$php} {$script} --check 2>&1", $out, $code);
    assertEqual(0, $code, implode("\n", $out));
});

test('FluxFilesApi registers only the plugin\x27s own routes by hand; every core route comes from the generated file', function () {
    $api = (string) file_get_contents(__DIR__ . '/../includes/FluxFilesApi.php');
    preg_match_all("#register_rest_route\\(\\s*\\\$ns,\\s*(?:\\\$p\\s*\\.\\s*)?'([^']+)'#", $api, $m);
    sort($m[1]);
    assertEqual(['/assets/(?P<file>fm\\.(?:min\\.)?(?:js|css)|codemirror-theme-material-darker\\.css|THIRD-PARTY-NOTICES\\.txt|vendor/[A-Za-z0-9._/-]+\\.(?:js|css)|ui/[a-z0-9-]+(?:\\.min)?\\.js)', '/attach', '/public/index.html', '/token'], $m[1], 'hand-written routes');
    $start = strpos($api, 'public static function registerRoutes(): void');
    $body = substr($api, $start, strpos($api, "\n    }\n", $start) - $start);
    assertTrue(str_contains($body, 'FluxFilesRoutes::register($ns, $p, $api);'), 'registerRoutes() registers the generated core routes');
    assertTrue(strpos($body, 'FluxFilesRoutes::register(') < strpos($body, "do_action('fluxfiles_rest_routes'"), 'before the extension hook');
    $main = (string) file_get_contents(__DIR__ . '/../fluxfiles.php');
    assertTrue(str_contains($main, "require_once FLUXFILES_PLUGIN_DIR . 'includes/FluxFilesRoutes.generated.php';"), 'the plugin loads the generated file');
});

test('the generated routes keep their posture: bearer → checkAuth, Share/Intake public routes only while installed', function () {
    if (!class_exists(\FluxFiles\Http\RouteManifest::class)) {
        return;
    }
    $record = static function (bool $modules): array {
        $GLOBALS['WP_REST_ROUTES'] = [];
        \FluxFiles\ModuleRegistry::reset();
        foreach (['share', 'intake'] as $id) {
            // installed() only asks whether the module's class exists.
            \FluxFiles\ModuleRegistry::register($id, $modules ? \FluxFiles\Http\RouteManifest::class : 'FluxFiles\\NotInstalled\\Module');
        }
        FluxFilesRoutes::register('fluxfiles/v1', '/api/fm', (new ReflectionClass(FluxFilesApi::class))->newInstanceWithoutConstructor());
        \FluxFiles\ModuleRegistry::reset();
        $out = [];
        foreach ($GLOBALS['WP_REST_ROUTES'] as [$ns, $route, $args]) {
            assertEqual('fluxfiles/v1', $ns, 'namespace');
            $path = (string) preg_replace('#/\(\?P<([a-z_]+)>[^)]*\)#', '/{$1}', $route);
            foreach (isset($args['methods']) ? [$args] : $args as $e) {
                $out[$e['methods'] . ' ' . $path] = $e;
            }
        }
        return $out;
    };
    $all = $record(true);
    $bare = $record(false);
    $expected = [];
    foreach (\FluxFiles\Http\RouteManifest::all() as $route) {
        if (!$route->servedBy('wordpress')) {
            continue;
        }
        $k = $route->method . ' ' . $route->path;
        $expected[] = $k;
        assertTrue(isset($all[$k]), "{$k} registered");
        $e = $all[$k];
        assertTrue(is_callable([FluxFilesApi::class, $e['callback'][1]]) || method_exists(FluxFilesApi::class, $e['callback'][1]), "{$k}: FluxFilesApi::{$e['callback'][1]}() exists");
        if ($route->auth === 'bearer') {
            assertEqual([FluxFilesApi::class, 'checkAuth'], $e['permission_callback'], "{$k}: checkAuth");
            assertTrue(isset($bare[$k]), "{$k}: registered whatever is installed");
        } else {
            assertEqual('__return_true', $e['permission_callback'], "{$k}: public ({$route->auth})");
            $gated = $route->auth === 'public' && $route->module !== null;
            assertEqual(!$gated, isset($bare[$k]), "{$k}: " . ($gated ? 'only while the module is installed' : 'always'));
        }
    }
    sort($expected);
    $got = array_keys($all);
    sort($got);
    assertEqual($expected, $got, 'the generated file registers exactly the manifest\x27s WordPress rows');
});

// ── Route parity vs core: the route manifest (docs/design/ROUTE-MANIFEST-DESIGN.md) ──
// The old path-only diff against index.php's `$uri ===` branches is gone: since core 1.11.0
// (this plugin's floor) every route is a manifest row, and the tests below check the plugin
// against it (method + path, the generated route file, each row's handler and posture).
test('WordPress serves exactly the core routes the route manifest says it does (method + path)', function () {
    // Stage 1 of docs/design/ROUTE-MANIFEST-DESIGN.md. Skipped against a core that predates the
    // manifest (the adapter-core floor guard runs this smoke against the declared floor).
    if (!class_exists(\FluxFiles\Http\RouteManifest::class)) {
        return;
    }
    $apiSrc = wpRouteSource();
    // Each register_rest_route($ns, $p . '/path', [...]): every 'methods' inside its own
    // bracketed arguments, whether one handler or a list of them (GET + PUT + DELETE /metadata).
    preg_match_all("#register_rest_route\\(\\s*\\\$ns,\\s*\\\$p\\s*\\.\\s*'([^']+)',#", $apiSrc, $calls, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
    $wp = [];
    foreach ($calls as $call) {
        $start = $call[0][1] + strlen($call[0][0]);
        $depth = 0;
        $end = $start;
        for ($i = $start, $n = strlen($apiSrc); $i < $n; $i++) {
            if ($apiSrc[$i] === '[') {
                $depth++;
            } elseif ($apiSrc[$i] === ']' && --$depth === 0) {
                $end = $i;
                break;
            }
        }
        preg_match_all("#'methods'\\s*=>\\s*'([A-Z]+)'#", substr($apiSrc, $start, $end - $start + 1), $ms);
        $path = '/api/fm' . preg_replace('#/\(\?P<([a-z_]+)>[^)]*\)#', '/{$1}', $call[1][0]);
        foreach ($ms[1] as $method) {
            $wp[$method . ' ' . $path] = true;
        }
    }
    // The plugin's own routes, not core API routes: `token` re-mints the JWT from the WP login
    // session; `attach` registers a picked file as a WP attachment; the UI page and its assets.
    foreach (array_keys($wp) as $k) {
        if (in_array($k, ['GET /api/fm/token', 'POST /api/fm/attach', 'GET /api/fm/public/index.html'], true)
            || str_starts_with($k, 'GET /api/fm/assets/')) {
            unset($wp[$k]);
        }
    }
    $expected = [];
    foreach (\FluxFiles\Http\RouteManifest::all() as $route) {
        if ($route->servedBy('wordpress')) {
            $expected[$route->method . ' ' . $route->path] = true;
        }
    }
    $missing = array_keys(array_diff_key($expected, $wp));
    $extra = array_keys(array_diff_key($wp, $expected));
    assertTrue($missing === [], 'manifest says WordPress serves these, FluxFilesApi does not: ' . implode(', ', $missing));
    assertTrue($extra === [], 'FluxFilesApi registers these, the manifest does not list them for WordPress: ' . implode(', ', $extra));
});

test('WordPress applies the dedicated rate bucket from the route manifest in exactly the handlers that need one', function () {
    // Stage 2 of docs/design/ROUTE-MANIFEST-DESIGN.md: a route the manifest gives a bucket (import,
    // usage_refresh, notify_test, ai_test) must check it in its handler, and no other handler may.
    if (!class_exists(\FluxFiles\Http\RouteManifest::class) || !method_exists(\FluxFiles\Http\RouteManifest::class, 'bucket')) {
        return;
    }
    $src = (string) file_get_contents(__DIR__ . '/../includes/FluxFilesApi.php');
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
        preg_match_all('#bucketLimit\(\s*\$claims,\s*\x27([a-z_]+)\x27#', substr($src, $open, $i - $open), $b);
        if ($b[1] !== []) {
            $called[$name] = array_values(array_unique($b[1]));
        }
        preg_match_all('#\$this->([A-Za-z0-9_]+)\(#', substr($src, $open, $i - $open), $h);
        $calls[$name] = array_values(array_unique($h[1]));
    }
    $handlers = (function (): array {
        $api = wpRouteSource();
        preg_match_all('#register_rest_route\(\s*\$ns,\s*\$p\s*\.\s*\x27([^\x27]+)\x27,\s*\[\s*\x27methods\x27\s*=>\s*\x27([A-Z]+)\x27,\s*\x27permission_callback\x27\s*=>\s*[^\n]+\n\s*\x27callback\x27\s*=>\s*\[\$api,\s*\x27([A-Za-z0-9_]+)\x27\]#', $api, $m, PREG_SET_ORDER);
        $out = [];
        foreach ($m as $x) {
            $out[$x[2] . ' /api/fm' . $x[1]] = $x[3];
        }
        return $out;
    })();
    $expected = [];   // handler => bucket
    foreach (\FluxFiles\Http\RouteManifest::all() as $route) {
        if ($route->bucket === null || !$route->servedBy('wordpress')) {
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
    foreach ($called as $fn => $buckets) {
        foreach ($buckets as $bucket) {
            $owners = array_keys(array_filter($expected, fn ($b, $h) => $b === $bucket && ($h === $fn || in_array($fn, $calls[$h] ?? [], true)), ARRAY_FILTER_USE_BOTH));
            assertTrue($owners !== [], "{$fn}() checks the '{$bucket}' bucket, but no route the manifest gives that bucket is handled there");
        }
    }
});

test('every proxied route maps to an existing FluxFilesApi method', function () {
    $apiSrc = (string) file_get_contents(__DIR__ . '/../includes/FluxFilesApi.php');
    preg_match_all("#'callback'\\s*=>\\s*\\[\\\$api,\\s*'([a-zA-Z0-9_]+)'\\]#", wpRouteSource(), $m);
    assertTrue(count(array_unique($m[1])) > 60, 'found the route callbacks');
    $missing = [];
    foreach (array_unique($m[1]) as $method) {
        if (!preg_match('#function\s+' . preg_quote($method, '#') . '\s*\(#', $apiSrc)) {
            $missing[] = $method;
        }
    }
    assertTrue($missing === [], 'routes reference missing FluxFilesApi methods: ' . implode(', ', $missing));
});

test('handleOptimize() gates on the allow_optimize claim directly, not ModuleRegistry (FREE/core, not a paid module)', function () {
    // 'optimize' was removed from ModuleRegistry::$map when Optimize moved to
    // free/core (core index.php's /api/fm/optimize route does a direct claim
    // check, not ModuleRegistry::require()). This adapter's manual-trigger route
    // regressed to the stale gate once — assert it mirrors the on-upload hook
    // in the same file (setUploadOptimizer's `if ($claims->autoOptimize ?? false)`
    // block) instead of the paid-module 3-layer gate.
    $apiSrc = (string) file_get_contents(__DIR__ . '/../includes/FluxFilesApi.php');

    $start = strpos($apiSrc, 'function handleOptimize(');
    assertTrue($start !== false, 'handleOptimize() method exists');
    $end = strpos($apiSrc, "\n    public function ", $start + 1);
    $body = $end !== false ? substr($apiSrc, $start, $end - $start) : substr($apiSrc, $start);

    assertTrue(strpos($body, "ModuleRegistry::require('optimize'") === false, 'handleOptimize() no longer calls ModuleRegistry::require for optimize');
    assertTrue(strpos($body, 'allowOptimize') !== false, 'handleOptimize() checks the allowOptimize claim directly');
    assertTrue(strpos($body, "'optimize_forbidden'") !== false, 'handleOptimize() throws optimize_forbidden when the claim is absent');
    assertTrue(strpos($body, 'new \\FluxFiles\\OptimizeModule()') !== false, 'handleOptimize() instantiates OptimizeModule directly');
});

test('handleChunkComplete() wires preflight validation without deleting an existing object', function () {
    // Behavior is exercised by core's test-chunk-preflight and write-policy-parity.
    $apiSrc = (string) file_get_contents(__DIR__ . '/../includes/FluxFilesApi.php');
    $start = strpos($apiSrc, 'function handleChunkComplete(');
    assertTrue($start !== false, 'handleChunkComplete() method exists');
    $end = strpos($apiSrc, "\n    public function ", $start + 1);
    $body = $end !== false ? substr($apiSrc, $start, $end - $start) : substr($apiSrc, $start);
    assertTrue(strpos($body, 'fn(int $size) => $fm->validateChunkUpload($disk, $key, $size)') !== false, 'validates the measured parts before completion');
    assertTrue(strpos($body, 'deleteObject(') === false, 'must not delete a live key after a rejected upload');
    assertTrue(strpos($body, "\$claims->uploadCollision === 'overwrite'") !== false, 'passes the collision policy to conditional completion');
});

test('every mutating route logs audit + dispatches webhook (regression: legal-hold/audit-purge/version-restore/metadata-delete/ocr/chunk-lifecycle silently skipped both, twice for version-restore)', function () {
    // Unlike core's index.php (one centralized post-response hook), this proxy has
    // NO central hook — every write route must call logAudit()/dispatchWebhook()
    // itself. A security audit found 6 routes that silently didn't. Guard each one
    // by name so a 3rd recurrence (this is version_restore's SECOND time) fails CI
    // instead of shipping silently again.
    $apiSrc = (string) file_get_contents(__DIR__ . '/../includes/FluxFilesApi.php');

    $extractMethod = function (string $src, string $name): string {
        $start = strpos($src, "function {$name}(");
        assertTrue($start !== false, "method {$name}() exists");
        $end = strpos($src, "\n    public function ", $start + 1);
        if ($end === false) {
            $end = strpos($src, "\n    private function ", $start + 1);
        }
        return $end !== false ? substr($src, $start, $end - $start) : substr($src, $start);
    };

    $mustLog = [
        'handleHold'            => 'legal_hold_place',
        'handleHoldRelease'     => 'legal_hold_release',
        'handleAuditPurge'      => 'audit_purge',
        'handleVersionsRestore' => 'versions/restore', // 2nd recurrence of this exact bug — see docs above
        'handleDeleteMetadata'  => 'metadata_update',
        'handleOcr'             => 'ocr',
        'handleChunkComplete'   => 'chunk_upload',
        'handleChunkAbort'      => 'chunk_upload',
    ];
    foreach ($mustLog as $method => $action) {
        $body = $extractMethod($apiSrc, $method);
        assertTrue(strpos($body, 'logAudit(') !== false || strpos($body, 'auditOk(') !== false, "{$method}() records an audit entry");
        assertTrue(strpos($body, "'{$action}'") !== false, "{$method}() logs the '{$action}' action");
        assertTrue(strpos($body, 'dispatchWebhook(') !== false, "{$method}() calls dispatchWebhook()");
    }

    // handleChunkInit() logging at INIT (before any bytes exist) is intentional here —
    // it mirrors core's own behavior (index.php's central hook fires on every
    // successful POST /api/fm/chunk/* substep, not only completion). Assert it's
    // still present so a future edit doesn't silently remove it while "fixing" this test.
    $chunkInitBody = $extractMethod($apiSrc, 'handleChunkInit');
    assertTrue(strpos($chunkInitBody, 'logAudit(') !== false, 'handleChunkInit() still logs too, matching core');
});

// ── H-6: WordPress Subscribers no longer receive full read+write+delete tokens ──

test("H-6: the minted token follows the WP user's capabilities, not one site-wide default", function () use ($secret) {
    $GLOBALS['WP_OPTIONS']['_test_user_id'] = 4242;
    $GLOBALS['WP_OPTIONS']['fluxfiles_default_perms'] = ['read', 'write', 'delete'];
    $saveCaps = $GLOBALS['WP_CAPS'];

    try {
        // A Subscriber on an open-registration site: no upload_files. Used to get
        // read+write+delete over an empty prefix, then a read token over every
        // user's files via [fluxfiles]. Now: no token at all by default…
        $GLOBALS['WP_CAPS'] = ['read' => true];
        $threw = false;
        try { FluxFilesPlugin::tokenForCurrentUser(); } catch (\RuntimeException $e) { $threw = true; }
        assertTrue($threw, 'subscriber is refused a token at mint time');

        // …unless the operator deliberately lowers the bar — then viewer.
        $GLOBALS['WP_FILTERS']['fluxfiles_required_capability'][] = fn () => 'read';
        try {
            $p = \FluxFiles\JwtCompat::decode(FluxFilesPlugin::tokenForCurrentUser(), $secret);
            assertEqual(['read'], (array) $p->perms, 'subscriber gets read only');
            assertEqual(true, $p->owner_only ?? null, 'subscriber is owner-scoped');
            assertEqual(false, $p->allow_chmod ?? null, 'subscriber cannot chmod');

            // A Contributor (delete_posts, no upload_files) with the lowered bar:
            // delete_posts must NOT promote to admin.
            $GLOBALS['WP_CAPS'] = ['read' => true, 'edit_posts' => true, 'delete_posts' => true];
            $p = \FluxFiles\JwtCompat::decode(FluxFilesPlugin::tokenForCurrentUser(), $secret);
            assertEqual(['read'], (array) $p->perms, 'contributor is a viewer, not an admin');
        } finally {
            unset($GLOBALS['WP_FILTERS']['fluxfiles_required_capability']);
        }

        // An Author as WordPress really defines one: upload_files AND delete_posts
        // (own posts) → editor, NOT admin.
        $GLOBALS['WP_CAPS'] = ['read' => true, 'upload_files' => true, 'delete_posts' => true];
        $p = \FluxFiles\JwtCompat::decode(FluxFilesPlugin::tokenForCurrentUser(), $secret);
        assertEqual(['read', 'write'], (array) $p->perms, 'author gets read+write');
        assertEqual(true, $p->owner_only ?? null, 'author is owner-scoped');
        assertTrue(empty($p->allow_code_edit), 'author gets no code editor');

        // A WP Editor (delete_others_posts) → admin bundle.
        $GLOBALS['WP_CAPS'] = ['read' => true, 'upload_files' => true, 'delete_posts' => true, 'delete_others_posts' => true];
        $p = \FluxFiles\JwtCompat::decode(FluxFilesPlugin::tokenForCurrentUser(), $secret);
        assertEqual(['read', 'write', 'delete'], (array) $p->perms, 'wp editor gets the site ceiling');

        // An Administrator → admin bundle.
        $GLOBALS['WP_CAPS'] = ['read' => true, 'upload_files' => true, 'delete_posts' => true, 'manage_options' => true];
        $p = \FluxFiles\JwtCompat::decode(FluxFilesPlugin::tokenForCurrentUser(), $secret);
        assertEqual(['read', 'write', 'delete'], (array) $p->perms, 'admin gets the site ceiling');
        assertEqual(false, $p->owner_only ?? false, 'admin is not owner-scoped');
    } finally {
        $GLOBALS['WP_CAPS'] = $saveCaps;
    }
});

test('H-6: the site-wide perms option is a ceiling the capability role cannot exceed', function () use ($secret) {
    $GLOBALS['WP_OPTIONS']['_test_user_id'] = 4243;
    $savePerms = $GLOBALS['WP_OPTIONS']['fluxfiles_default_perms'] ?? null;
    $saveCaps  = $GLOBALS['WP_CAPS'];
    try {
        // Operator narrowed the whole site to read-only: even an administrator
        // must not be minted a write/delete token by the preset.
        $GLOBALS['WP_OPTIONS']['fluxfiles_default_perms'] = ['read'];
        $GLOBALS['WP_CAPS'] = ['read' => true, 'upload_files' => true, 'delete_posts' => true, 'manage_options' => true];
        $p = \FluxFiles\JwtCompat::decode(FluxFilesPlugin::tokenForCurrentUser(), $secret);
        assertEqual(['read'], (array) $p->perms, 'ceiling wins over the admin bundle');
    } finally {
        $GLOBALS['WP_OPTIONS']['fluxfiles_default_perms'] = $savePerms;
        $GLOBALS['WP_CAPS'] = $saveCaps;
    }
});

test('H-6: an explicit role override still means what it means in the other builders', function () use ($secret) {
    $GLOBALS['WP_OPTIONS']['_test_user_id'] = 4244;
    $saveCaps = $GLOBALS['WP_CAPS'];
    try {
        // A Subscriber, but the operator deliberately asked for editor.
        $GLOBALS['WP_CAPS'] = ['read' => true];
        $p = \FluxFiles\JwtCompat::decode(FluxFilesPlugin::tokenForCurrentUser(['role' => 'editor']), $secret);
        assertEqual(['read', 'write'], (array) $p->perms, 'explicit role is not capability-capped');
    } finally {
        $GLOBALS['WP_CAPS'] = $saveCaps;
    }
});

test('H-6: the REST permission callbacks require a capability, not just a session', function () {
    $src = file_get_contents(__DIR__ . '/../includes/FluxFilesApi.php');
    assertTrue(strpos($src, 'function requiredCapability()') !== false, 'requiredCapability() exists');
    assertTrue(strpos($src, "\$cap = 'upload_files';") !== false, 'it defaults to upload_files');
    assertTrue(strpos($src, "apply_filters('fluxfiles_required_capability'") !== false,
        'operators can lower the bar deliberately, via a filter');
    // No permission callback may fall back to a bare is_user_logged_in().
    assertTrue(strpos($src, 'return is_user_logged_in();') === false,
        'no permission callback returns is_user_logged_in() alone');
    foreach (['checkAuth', 'checkLoggedIn'] as $fn) {
        $pos = strpos($src, "function {$fn}(");
        assertTrue($pos !== false, "{$fn}() exists");
        $tail = substr($src, $pos, 2600);
        assertTrue(strpos($tail, 'current_user_can(self::requiredCapability())') !== false,
            "{$fn}() checks the required capability");
    }
});

test('storage protection: .htaccess guards _fluxfiles/, scripts and active content', function () {
    $root = FluxFilesPlugin::storagePath();
    @mkdir($root . '/uploads', 0777, true);
    @unlink($root . '/.htaccess');
    @unlink($root . '/uploads/.htaccess');
    FluxFilesPlugin::protectStorage();

    $rootHt = (string) @file_get_contents($root . '/.htaccess');
    assertTrue(strpos($rootHt, 'Require all denied') !== false, 'storage root denied');
    $up = (string) @file_get_contents($root . '/uploads/.htaccess');
    assertTrue(strpos($up, 'Require all granted') !== false, 'uploads re-allowed');
    assertTrue(strpos($up, 'RedirectMatch 403 (?i)/_fluxfiles(/|$)') !== false, '_fluxfiles at any depth');
    assertTrue(strpos($up, 'php_flag engine off') !== false, 'php engine off');
    assertTrue(strpos($up, 'php[0-9]?|pht') !== false, 'php8/pht denied');
    assertTrue(strpos($up, 'Content-Security-Policy "sandbox"') !== false, 'csp sandbox');
    assertTrue(strpos($up, 'ForceType application/octet-stream') !== false, 'html never rendered');
    // Apache maps every extension in a name: `a.html.zz`, `.xht`, `.xsl` must be caught too.
    preg_match_all('/<FilesMatch "([^"]+)">/', $up, $fm);
    $disp = '/' . end($fm[1]) . '/';
    foreach (['a.html.zz', 'b.svg.zz', 'c.xht', 'd.xsl', 'e.SVG'] as $n) {
        assertTrue(preg_match($disp, $n) === 1, "attachment misses {$n}");
    }
    assertTrue(preg_match($disp, 'photo.jpg') !== 1, 'attachment over-matches');
    assertTrue(strpos($up, 'v2') !== false || strpos((string) file_get_contents($root . '/uploads/.htaccess', false, null, 0, 64), 'protection v2') !== false, 'guard version bumped');
    assertTrue(is_file($root . '/uploads/index.php'), 'no directory listing');

    // Never clobbers an operator-authored file…
    file_put_contents($root . '/.htaccess', "# mine\n");
    FluxFilesPlugin::protectStorage();
    assertEqual("# mine\n", file_get_contents($root . '/.htaccess'), 'operator file kept');
    // …but does refresh one of our own older versions.
    file_put_contents($root . '/uploads/.htaccess', "# FluxFiles storage protection v0\nold\n");
    FluxFilesPlugin::protectStorage();
    assertTrue(strpos((string) file_get_contents($root . '/uploads/.htaccess'), 'Require all granted') !== false, 'own old version refreshed');
});

test('M-1: CodeMirror is vendored, not pulled from a CDN into the JWT origin', function () {
    $fm = file_get_contents(__DIR__ . '/../../core/assets/fm.js');
    assertTrue(strpos($fm, 'cdnjs.cloudflare.com/ajax/libs/codemirror') === false,
        'no cdnjs script tags remain');
    assertTrue(is_file(__DIR__ . '/../../core/assets/vendor/codemirror/codemirror.min.js'),
        'the vendored core bundle is present');
    // Both proxies have to be able to serve assets/vendor/* or the lazy loaders 404.
    $wp = file_get_contents(__DIR__ . '/../includes/FluxFilesApi.php');
    assertTrue(strpos($wp, 'vendor/[A-Za-z0-9._/-]+') !== false, 'the WP asset route reaches vendor/');
    $sp = file_get_contents(__DIR__ . '/../../laravel/src/FluxFilesServiceProvider.php');
    assertTrue(strpos($sp, '(?:/[a-zA-Z0-9._') !== false, 'the Laravel asset route spans slashes');
    $build = file_get_contents(__DIR__ . '/../../../scripts/build-wordpress.sh');
    assertTrue(strpos($build, 'assets/vendor') !== false, 'the plugin build bundles assets/vendor');
});

test('lazy UI chunks (assets/ui, FM_CHUNK_VER) are reachable through the WP asset route and shipped by the build', function () {
    $api = (string) file_get_contents(__DIR__ . '/../includes/FluxFilesApi.php');
    assertTrue(preg_match("#'/assets/\\(\\?P<file>(.+?)\\)'#", $api, $rm) === 1, 'asset route found');
    $re = '#^(?:' . str_replace('#', '\\#', $rm[1]) . ')$#';
    $main = (string) file_get_contents(__DIR__ . '/../../core/assets/src/main.js');
    assertTrue(preg_match('/^const FM_CHUNK_VER = \\{(.*)\\}; \\/\\/ chunk-ver$/m', $main, $cm) === 1, 'FM_CHUNK_VER found');
    assertTrue(preg_match_all("/'([a-z0-9-]+)': '[0-9a-f]{10}'/", $cm[1], $names) > 0, 'at least one chunk');
    foreach ($names[1] as $n) {
        assertTrue(preg_match($re, "ui/$n.min.js") === 1 && preg_match($re, "ui/$n.js") === 1, "route admits ui/{$n}[.min].js");
    }
    foreach (['ui/../fm.js', 'ui/a.js.map', 'ui/x/y.js', 'ui/A.js', 'ui/.min.js.php'] as $bad) {
        assertTrue(preg_match($re, $bad) !== 1, "route rejects $bad");
    }
    $build = (string) file_get_contents(__DIR__ . '/../../../scripts/build-wordpress.sh');
    assertTrue(strpos($build, 'assets/ui') !== false, 'the plugin build bundles assets/ui');
    $dist = (string) file_get_contents(__DIR__ . '/../../../scripts/check-wp-dist.php');
    assertTrue(strpos($dist, 'FM_CHUNK_VER') !== false, 'check-wp-dist.php verifies the shipped chunks');
});

// The plugin version lives in three places WordPress and wordpress.org read
// independently, and they have to agree — including with the wordpress-vX.Y.Z
// tag, which the release workflow checks. They drifted once: the header sat at
// 0.2.43 through eight tagged releases, which would have made an update channel
// offer the same "update" forever (WordPress compares the advertised version
// against this header, so installing never advances it).
test('plugin version agrees across header, constant and readme.txt', function () {
    $main   = file_get_contents(__DIR__ . '/../fluxfiles.php');
    $readme = file_get_contents(__DIR__ . '/../readme.txt');

    preg_match('/^ \* Version: *(.+)$/m', $main, $h);
    preg_match("/define\('FLUXFILES_VERSION', '([^']*)'\);/", $main, $c);
    preg_match('/^Stable tag: *(.+)$/m', $readme, $r);

    $header = trim($h[1] ?? '');
    $const  = trim($c[1] ?? '');
    $stable = trim($r[1] ?? '');

    assertTrue($header !== '', 'plugin header carries a Version:');
    assertTrue(preg_match('/^\d+\.\d+\.\d+$/', $header) === 1, "header version is X.Y.Z (got '{$header}')");
    assertEqual($header, $const, 'FLUXFILES_VERSION matches the plugin header');
    assertEqual($header, $stable, 'readme.txt Stable tag matches the plugin header');
});

// The PHP floor lives in four places WordPress and Composer each read separately;
// one left behind lets a site update into a release its PHP can't run, or keeps
// advertising an end-of-life PHP.
test('Requires PHP agrees across header, readme.txt, composer.json and FLUXFILES_MIN_PHP', function () {
    $main     = file_get_contents(__DIR__ . '/../fluxfiles.php');
    $readme   = file_get_contents(__DIR__ . '/../readme.txt');
    $composer = json_decode((string) file_get_contents(__DIR__ . '/../composer.json'), true);

    preg_match('/^ \* Requires PHP: *(.+)$/m', $main, $h);
    preg_match('/^Requires PHP: *(.+)$/m', $readme, $r);
    $header = trim($h[1] ?? '');

    assertTrue(preg_match('/^\d+\.\d+\.\d+$/', $header) === 1, "header Requires PHP is X.Y.Z (got '{$header}')");
    assertEqual($header, trim($r[1] ?? ''), 'readme.txt Requires PHP matches the plugin header');
    assertEqual('^' . $header, $composer['require']['php'] ?? null, 'composer.json php floor matches');
    assertEqual($header, $composer['config']['platform']['php'] ?? null, 'composer platform pin matches');
    preg_match("/define\('FLUXFILES_MIN_PHP', '([^']*)'\);/", $main, $m);
    assertEqual($header, $m[1] ?? null, 'FLUXFILES_MIN_PHP (the runtime guard) matches');
});

// The ZIP is the only artifact a wordpress-v* tag produces (the plugin is not
// split to a Composer repo like core/laravel), so the release path has to stay
// wired: the build must accept the tag's version and stamp it into the built
// copy, or a ZIP would ship whatever number the sources happened to carry.
test('the release path can stamp a version into the built plugin', function () {
    $build = file_get_contents(__DIR__ . '/../../../scripts/build-wordpress.sh');
    assertTrue(strpos($build, 'PLUGIN_VERSION') !== false, 'build script takes a version argument');
    assertTrue(strpos($build, 'stamp-wp-version.py') !== false, 'build script invokes the stamper');
    assertTrue(is_file(__DIR__ . '/../../../scripts/stamp-wp-version.py'), 'the stamper exists');

    $wf = __DIR__ . '/../../../.github/workflows/wordpress-release.yml';
    assertTrue(is_file($wf), 'a wordpress-v* release workflow exists');
    $yml = file_get_contents($wf);
    assertTrue(strpos($yml, 'wordpress-v*') !== false, 'it triggers on wordpress-v* tags');
    assertTrue(strpos($yml, 'build-wordpress.sh') !== false, 'it builds the plugin ZIP');
});

// The updater is only as useful as the catalogue behind it: with no `wordpress`
// entry the update server answers `404 unknown module` and a site never learns a
// new version exists — including a security release.
test('the release workflow writes the catalogue entry the update server needs', function () {
    $yml = (string) file_get_contents(__DIR__ . '/../../../.github/workflows/wordpress-release.yml');
    assertTrue(strpos($yml, 'wordpress-catalogue.json') !== false, 'a catalogue entry is produced');
    // The checksum has to be of the bytes actually attached to the release, because
    // UpdateClient re-hashes the download and refuses a mismatch.
    assertTrue(strpos($yml, '"sha256": "${SHA}"') !== false, 'it carries the ZIP sha256');
    assertTrue(strpos($yml, '"zip": "fluxfiles-${VERSION}.zip"') !== false,
        'it names the ZIP actually attached');
});

test('pack-modules keeps the wordpress entry instead of overwriting it', function () {
    // The plugin cannot be packaged by pack-modules (no src/, no repo of its own, and
    // its artifact is a bundled ZIP rather than a git archive), so it must never be
    // added to ModuleRegistry::$map to force it through — that would also gate a free
    // MIT product behind ModuleRegistry::require(). It writes its own entry, which a
    // plain catalogue rewrite would silently delete.
    $pack = (string) file_get_contents(__DIR__ . '/../../../scripts/pack-modules.php');
    assertTrue(strpos($pack, 'EXTERNALLY_BUILT') !== false, 'externally built artifacts are known');
    assertTrue(strpos($pack, "'wordpress' =>") !== false, 'wordpress is one of them');
    assertTrue(strpos($pack, '$existing[$extId]') !== false, 'an existing entry is preserved');

    $reg = (string) file_get_contents(__DIR__ . '/../../../packages/core/api/ModuleRegistry.php');
    assertTrue(strpos($reg, "'wordpress'") === false,
        'the MIT plugin is NOT registered as a gated paid module');
});

test('the update server serves the MIT plugin without demanding a paid licence', function () {
    // No plan in services/license-server/Plans.php grants 'wordpress', so
    // LicenseManager::licensed('wordpress') is false for every key that exists — a
    // licence gate here would withhold security updates from a free product forever.
    // The manifest is still signed and the download still re-hashed; only entitlement
    // is skipped.
    $srv = (string) file_get_contents(__DIR__ . '/../../../docs/update-server.example.php');
    assertTrue(strpos($srv, '$FREE_MODULES') !== false, 'free modules are recognised');
    assertTrue(strpos($srv, "\$FREE_MODULES = ['wordpress']") !== false, 'the plugin is one');
    assertTrue(strpos($srv, 'in_array($module, $FREE_MODULES, true)') !== false,
        'the licence gate is skipped for them');
    assertTrue(strpos($srv, 'sodium_crypto_sign_detached') !== false,
        'the manifest is still signed either way');
});

// ── Adapter audit 2026-10-23 (A-H1 … A-N6, versioning B2) ────────────────────
// Each test below fails on the pre-fix code; the comment on each names the finding.

if (!function_exists('wp_set_current_user')) {
    function wp_set_current_user($id) { $GLOBALS['WP_OPTIONS']['_test_user_id'] = (int) $id; return null; }
}
if (!function_exists('esc_html')) { function esc_html($s) { return htmlspecialchars((string) $s, ENT_QUOTES); } }
if (!function_exists('esc_html__')) { function esc_html__($s, $d = null) { return htmlspecialchars((string) $s, ENT_QUOTES); } }
if (!function_exists('wp_parse_url')) { function wp_parse_url($u, $c = -1) { return parse_url($u, $c); } }
// A request whose multipart file part is settable (the shared stub returns none).
if (!class_exists('FfUploadRequest')) {
    class FfUploadRequest extends WP_REST_Request
    {
        private array $f;
        public function __construct(array $q, array $f) { parent::__construct([], $q); $this->f = $f; }
        public function get_file_params() { return $this->f; }
    }
}
if (!function_exists('home_url')) { function home_url($p = '') { return 'http://wp.test/' . ltrim((string) $p, '/'); } }
if (!function_exists('site_url')) { function site_url($p = '') { return 'http://wp.test/' . ltrim((string) $p, '/'); } }

$ffUploads = FluxFilesPlugin::storagePath() . '/uploads';
$ffPut = function (string $rel, string $bytes = 'x') use ($ffUploads): string {
    $abs = $ffUploads . '/' . $rel;
    @mkdir(dirname($abs), 0777, true);
    file_put_contents($abs, $bytes);
    return $abs;
};
$ffMetaRepo = function (): \FluxFiles\StorageMetadataHandler {
    return new \FluxFiles\StorageMetadataHandler(new \FluxFiles\DiskManager(FluxFilesPlugin::diskConfigs()));
};
$ffAuditRows = function () use ($ffUploads): array {
    $rows = [];
    foreach (array_filter(explode("\n", (string) @file_get_contents($ffUploads . '/_fluxfiles/audit.jsonl'))) as $line) {
        $r = json_decode($line, true);
        if (is_array($r)) { $rows[] = $r; }
    }
    return $rows;
};
$ffAsUser = function (int $uid, array $claims, callable $fn) {
    $keep = $_SERVER['HTTP_AUTHORIZATION'];
    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . FluxFilesPlugin::generateToken($uid, $claims);
    try { return $fn(); } finally { $_SERVER['HTTP_AUTHORIZATION'] = $keep; }
};

test('A-H1: the Bearer filter never clears a nonce error for a route outside /fluxfiles/v1 (URI/query substring trick)', function () {
    $keep = [$_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REQUEST_URI'] ?? null, $_GET, $GLOBALS['WP_OPTIONS']['_test_user_id'] ?? null];
    try {
        $GLOBALS['WP_OPTIONS']['_test_user_id'] = 1;          // the cookie user (an admin)
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer x';
        $_SERVER['REQUEST_URI'] = '/wp-json/wp/v2/users?_wpnonce=bad&z=/fluxfiles/v1/';
        $_SERVER['QUERY_STRING'] = '_wpnonce=bad&z=/fluxfiles/v1/';
        $GLOBALS['wp'] = (object) ['query_vars' => ['rest_route' => '/wp/v2/users']];
        $err = new WP_Error('rest_cookie_invalid_nonce', 'Cookie check failed', ['status' => 403]);
        assertTrue(FluxFilesApi::bypassCookieAuthForBearer($err) === $err, 'wp/v2 keeps its CSRF error');
        assertEqual(1, get_current_user_id(), 'cookie user untouched outside our namespace');

        // ?rest_route= naming our namespace does not count when WP dispatches another route.
        $_GET['rest_route'] = '/fluxfiles/v1/api/fm/list';
        assertTrue(FluxFilesApi::bypassCookieAuthForBearer($err) === $err, 'the dispatched route (query var) is authoritative');
        // Look-alike namespaces are not ours.
        $GLOBALS['wp']->query_vars['rest_route'] = '/fluxfiles/v10/x';
        assertTrue(FluxFilesApi::bypassCookieAuthForBearer($err) === $err, '/fluxfiles/v10 is not /fluxfiles/v1');
    } finally {
        [$_SERVER['HTTP_AUTHORIZATION'], $uri, $_GET, $uid] = $keep;
        $_SERVER['REQUEST_URI'] = $uri;
        $GLOBALS['WP_OPTIONS']['_test_user_id'] = $uid;
        unset($GLOBALS['wp'], $_SERVER['QUERY_STRING']);
    }
});

test('A-H1: on our route only rest_cookie_invalid_nonce is neutralised, and the request is downgraded to user 0', function () {
    $keep = [$_SERVER['HTTP_AUTHORIZATION'], $GLOBALS['WP_OPTIONS']['_test_user_id'] ?? null];
    try {
        $GLOBALS['wp'] = (object) ['query_vars' => ['rest_route' => '/fluxfiles/v1/api/fm/list']];
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer abc.def.ghi';
        $GLOBALS['WP_OPTIONS']['_test_user_id'] = 1;

        $other = new WP_Error('jwt_auth_invalid_token', 'another plugin');
        assertTrue(FluxFilesApi::bypassCookieAuthForBearer($other) === $other, "another plugin's error is never cleared");
        assertTrue(FluxFilesApi::bypassCookieAuthForBearer(null) === null, 'no error → untouched');

        $r = FluxFilesApi::bypassCookieAuthForBearer(new WP_Error('rest_cookie_invalid_nonce', 'x'));
        assertTrue($r === true, 'stale nonce + Bearer on our route → proceeds');
        assertEqual(0, get_current_user_id(), 'and never as the cookie user');

        $GLOBALS['WP_OPTIONS']['_test_user_id'] = 1;
        $_SERVER['HTTP_AUTHORIZATION'] = '';
        $err = new WP_Error('rest_cookie_invalid_nonce', 'x');
        assertTrue(FluxFilesApi::bypassCookieAuthForBearer($err) === $err, 'no Bearer → WP decides');
    } finally {
        [$_SERVER['HTTP_AUTHORIZATION'], $GLOBALS['WP_OPTIONS']['_test_user_id']] = $keep;
        unset($GLOBALS['wp']);
    }
});

test('A-H2: metadata save/delete/get refuse system paths (_fluxfiles/) like core', function () {
    $api = new FluxFilesApi();
    $save = $api->handleSaveMetadata(new WP_REST_Request(['disk' => 'local', 'key' => '_fluxfiles/audit.jsonl', 'title' => 't']));
    assertEqual(403, $save->get_status(), 'save on _fluxfiles/ refused');
    assertEqual('system_path', $save->get_data()['error_code'] ?? null);
    $del = $api->handleDeleteMetadata(new WP_REST_Request(['disk' => 'local', 'key' => '_variants/x.jpg_thumb.webp']));
    assertEqual(403, $del->get_status(), 'delete on _variants/ refused');
    $get = $api->handleGetMetadata(new WP_REST_Request([], ['disk' => 'local', 'key' => '_fluxfiles/trash.json']));
    assertEqual(403, $get->get_status(), 'get on _fluxfiles/ refused');
});

test('PUT /metadata refuses non-text fields (422 invalid_metadata) and joins a tags list', function () {
    // The check ships with core >= the release that added MetadataFields; the floor core lacks it.
    if (!class_exists(\FluxFiles\MetadataFields::class)) {
        return;
    }
    $api = new FluxFilesApi();
    $r = $api->handleSaveMetadata(new WP_REST_Request(['disk' => 'local', 'key' => 'docs/meta-types.txt', 'title' => 5]));
    assertEqual(422, $r->get_status(), 'a number title is refused');
    assertEqual('invalid_metadata', $r->get_data()['error_code'] ?? null, 'invalid_metadata');
    assertEqual('title', $r->get_data()['error_params']['field'] ?? null, 'names the field');
    $r = $api->handleSaveMetadata(new WP_REST_Request(['disk' => 'local', 'key' => 'docs/meta-types.txt', 'title' => 't', 'tags' => ['a', 'b']]));
    assertEqual(200, $r->get_status(), 'a tags list is accepted');
    $r = $api->handleGetMetadata(new WP_REST_Request([], ['disk' => 'local', 'key' => 'docs/meta-types.txt']));
    assertEqual('a, b', $r->get_data()['data']['tags'] ?? null, 'tags stored joined with ", "');
});

test('PUT /metadata is a partial update: an omitted field is kept, "" clears it', function () {
    $api = new FluxFilesApi();
    $key = ['disk' => 'local', 'key' => 'docs/meta-partial.txt'];
    $put = fn (array $fields) => $api->handleSaveMetadata(new WP_REST_Request($key + $fields))->get_status();
    $stored = fn () => $api->handleGetMetadata(new WP_REST_Request([], $key))->get_data()['data'];
    $all = ['title' => 'T', 'alt_text' => 'A', 'caption' => 'C', 'tags' => 'x, y'];
    assertEqual(200, $put($all), 'full save');
    assertEqual(200, $put(['title' => 'T2']), 'partial save');
    foreach (['title' => 'T2'] + $all as $field => $value) {
        assertEqual($value, $stored()[$field] ?? null, "partial: {$field}");
    }
    assertEqual(200, $put(['caption' => '']), 'clear');
    foreach (['title' => 'T2', 'caption' => ''] + $all as $field => $value) {
        assertEqual($value, $stored()[$field] ?? null, "clear: {$field}");
    }
    $put($all);
    assertEqual(200, $put(['title' => '']), 'clear the title alone');
    foreach (['title' => ''] + $all as $field => $value) {
        assertEqual($value, $stored()[$field] ?? null, "title alone: {$field}");
    }
});

test('round 4: a metadata read of a dotfile path needs show_hidden, like listing it', function () use ($ffAsUser) {
    $ffAsUser(7871, ['show_hidden' => false], function () {
        $r = (new FluxFilesApi())->handleGetMetadata(new WP_REST_Request([], ['disk' => 'local', 'key' => '.env']));
        assertEqual(403, $r->get_status(), 'hidden path refused without show_hidden');
        $r = (new FluxFilesApi())->handleGetMetadata(new WP_REST_Request([], ['disk' => 'local', 'key' => 'docs/.private/a.txt']));
        assertEqual(403, $r->get_status(), 'hidden folder segment refused too');
        $r = (new FluxFilesApi())->handleGetMetadata(new WP_REST_Request([], ['disk' => 'local', 'key' => 'docs/a.txt']));
        assertEqual(200, $r->get_status(), 'a visible path still reads');
    });
    $ffAsUser(7872, ['show_hidden' => true], function () {
        $r = (new FluxFilesApi())->handleGetMetadata(new WP_REST_Request([], ['disk' => 'local', 'key' => '.env']));
        assertEqual(200, $r->get_status(), 'show_hidden allows it');
    });
});

test('round 4: hold status refuses dotfiles and system paths', function () use ($ffAsUser) {
    $ffAsUser(7873, ['show_hidden' => false], function () {
        $api = new FluxFilesApi();
        assertEqual(403, $api->handleHoldStatus(new WP_REST_Request([], ['disk' => 'local', 'path' => '.env']))->get_status(), 'dotfile refused');
        assertEqual(403, $api->handleHoldStatus(new WP_REST_Request([], ['disk' => 'local', 'path' => '_fluxfiles/holds.json']))->get_status(), 'system path refused');
        assertEqual(200, $api->handleHoldStatus(new WP_REST_Request([], ['disk' => 'local', 'path' => 'docs/a.txt']))->get_status(), 'visible path answers');
    });
});

test('round 4: the usage cache key names the storage, not only the disk name', function () {
    $a = FluxFilesApi::storageIdentity(['driver' => 's3', 'bucket' => 'tenant-a', 'region' => 'auto', 'key' => 'K1', 'secret' => 'S1']);
    $b = FluxFilesApi::storageIdentity(['driver' => 's3', 'bucket' => 'tenant-b', 'region' => 'auto', 'key' => 'K1', 'secret' => 'S1']);
    $c = FluxFilesApi::storageIdentity(['region' => 'auto', 'bucket' => 'tenant-a', 'driver' => 's3', 'key' => 'K2', 'secret' => 'S2']);
    $d = FluxFilesApi::storageIdentity(['driver' => 's3', 'bucket' => 'tenant-a', 'region' => 'auto', 'endpoint' => 'https://other.example']);
    assertTrue($a !== $b, 'another bucket under the same disk name gets another key');
    assertTrue($a === $c, 'credentials and key order do not change the identity');
    assertTrue($a !== $d, 'another endpoint gets another key');
    $e = FluxFilesApi::storageIdentity(['driver' => 's3', 'bucket' => 'tenant-a', 'region' => 'auto', '_pinned_ip' => '203.0.113.9']);
    assertTrue($a === $e, 'a BYOB pinned IP (changes per DNS answer) does not change the key');
    $f1 = FluxFilesApi::storageIdentity(['driver' => 'sftp', 'host' => 'h', 'username' => 'u', 'private_key' => 'K', 'private_key_passphrase' => 'p1']);
    $f2 = FluxFilesApi::storageIdentity(['driver' => 'sftp', 'host' => 'h', 'username' => 'u', 'private_key' => 'K2', 'private_key_passphrase' => 'p2']);
    assertTrue($f1 === $f2, 'no SFTP key or passphrase goes into the hash');
    $src = (string) file_get_contents(__DIR__ . '/../includes/FluxFilesApi.php');
    assertTrue(strpos($src, 'self::storageIdentity($this->diskManager->config($disk))') !== false, 'handleUsage keys its transient with it');
});

test('round 4: lock files live under the storage folder in uploads, never the plugin folder or temp dir', function () {
    $plug = (string) file_get_contents(__DIR__ . '/../includes/FluxFilesPlugin.php');
    assertTrue(strpos($plug, "FluxFilesStorage::onFallback() || !is_dir(FluxFilesStorage::base())\n            ? null : FluxFilesStorage::base() . '/locks');") !== false,
        'the plugin registers base()/locks as the lock host (none on a fallback or missing base)');
    // The registered shape, exercised: <storagePath>/locks/<purpose>, outside the plugin folder.
    if (!method_exists(\FluxFiles\TempDir::class, 'useLockHost')) {
        return; // the adapter floor check runs this against an older core
    }
    \FluxFiles\TempDir::useLockHost(static fn (): ?string => FluxFilesStorage::base() . '/locks');
    try {
        $d = \FluxFiles\TempDir::lockDir('locks');
        assertEqual(FluxFilesStorage::base() . '/locks/locks', $d, 'metadata locks under base()/locks');
        assertTrue(strpos((string) $d, dirname(__DIR__) . '/') !== 0, 'not inside the plugin folder');
    } finally {
        \FluxFiles\TempDir::useLockHost(null);
    }
    $build = (string) file_get_contents(__DIR__ . '/../../../scripts/build-wordpress.sh');
    assertTrue(strpos($build, '@fluxfiles-dev-only') !== false, 'the build strips dev-only lines (corePath monorepo fallback)');
    assertTrue(!method_exists(FluxFilesPlugin::class, 'basePath'), 'basePath() (wp-content via plugin-dir math) is gone');
});

test('round 4: the admin nginx notice never derives a storage URL from ABSPATH', function () {
    $src = (string) file_get_contents(__DIR__ . '/../includes/FluxFilesAdmin.php');
    $src = str_replace("defined('ABSPATH') || exit;", '', $src);   // the standard direct-access guard
    assertTrue(preg_match('/\bABSPATH\b/', $src) !== 1, 'FluxFilesAdmin.php does not use ABSPATH');
});

test("A-H2: an owner_only token cannot rewrite or wipe another user's metadata", function () use ($ffPut, $ffMetaRepo, $ffAsUser) {
    $key = 'meta-own-' . uniqid() . '.txt';
    $ffPut($key);
    $ffMetaRepo()->save('local', $key, ['uploaded_by' => 'alice', 'title' => 'Alice’s']);
    $ffAsUser(7811, ['owner_only' => true], function () use ($key) {
        $api = new FluxFilesApi();
        $r = $api->handleSaveMetadata(new WP_REST_Request(['disk' => 'local', 'key' => $key, 'title' => 'pwned']));
        assertEqual(403, $r->get_status(), 'save refused');
        assertEqual('owner_only', $r->get_data()['error_code'] ?? null);
        $d = $api->handleDeleteMetadata(new WP_REST_Request(['disk' => 'local', 'key' => $key]));
        assertEqual(403, $d->get_status(), 'delete refused');
    });
    assertEqual('Alice’s', $ffMetaRepo()->get('local', $key)['title'] ?? null, 'metadata untouched');
});

test('A-M3: audit + webhook keys are tenant-scoped (a prefixed tenant can find its own entries)', function () use ($ffAuditRows, $ffAsUser) {
    $dir = 'aud-' . uniqid();
    $ffAsUser(7821, ['prefix' => 'tenant-a'], function () use ($dir) {
        $r = (new FluxFilesApi())->handleMkdir(new WP_REST_Request(['disk' => 'local', 'path' => $dir]));
        assertEqual(200, $r->get_status(), 'mkdir ok');
    });
    $hit = null;
    foreach ($ffAuditRows() as $row) {
        if (($row['action'] ?? '') === 'mkdir' && ($row['context']['user_id'] ?? '') === '7821') { $hit = $row; }
    }
    assertTrue($hit !== null, 'mkdir audited');
    assertEqual('tenant-a/' . $dir, $hit['context']['file_key'] ?? null, 'key carries the tenant prefix');
    $src = (string) file_get_contents(__DIR__ . '/../includes/FluxFilesApi.php');
    assertTrue(strpos($src, "\$context['path'] = \$this->auditKey(\$claims, \$context['path']);") !== false, 'webhook path scoped too');
});

test('A-M4: URL import checks write perm BEFORE any outbound fetch', function () use ($ffAsUser) {
    $ffAsUser(7831, ['perms' => ['read'], 'allow_url_import' => true], function () {
        $r = (new FluxFilesApi())->handleImportUrl(new WP_REST_Request(['disk' => 'local', 'url' => 'http://127.0.0.1:9/x.jpg']));
        assertEqual(403, $r->get_status());
        assertEqual('permission_denied', $r->get_data()['error_code'] ?? null, 'refused on perms, not by the SSRF guard after resolving');
    });
});

test('A-M4: URL import has its own bucket and honours import_rate_limit', function () use ($ffAsUser) {
    $ffAsUser(7832, ['allow_url_import' => true, 'import_rate_limit' => 1], function () {
        $api = new FluxFilesApi();
        $req = new WP_REST_Request(['disk' => 'local', 'url' => 'http://127.0.0.1:9/x.jpg']);
        $first = $api->handleImportUrl($req);
        assertTrue($first->get_status() !== 429, 'first import attempt is not throttled');
        assertEqual(429, $api->handleImportUrl($req)->get_status(), 'second attempt in the window → 429');
    });
});

test('A-N3: presign and c2pa verify spend the WRITE bucket, as core counts them', function () use ($ffAsUser) {
    $ffAsUser(7841, ['rate_write' => 1], function () {
        $api = new FluxFilesApi();
        $req = new WP_REST_Request(['disk' => 'local', 'path' => 'p.txt', 'method' => 'GET', 'ttl' => 60]);
        $api->handlePresign($req);
        assertEqual(429, $api->handlePresign($req)->get_status(), 'presign throttled at rate_write');
    });
    $ffAsUser(7842, ['rate_write' => 1], function () {
        $api = new FluxFilesApi();
        $req = new WP_REST_Request(['disk' => 'local', 'path' => 'p.jpg']);
        $api->handleC2pa($req);
        assertEqual(429, $api->handleC2pa($req)->get_status(), 'c2pa verify throttled at rate_write');
    });
});

test('A-M2: /duplicates and /usage?refresh=true use the dedicated 2/min bucket; plain /usage is cached', function () use ($ffAsUser) {
    $ffAsUser(7851, [], function () {
        $api = new FluxFilesApi();
        $req = new WP_REST_Request([], ['disk' => 'local']);
        $api->handleDuplicates($req);
        $api->handleDuplicates($req);
        assertEqual(429, $api->handleDuplicates($req)->get_status(), '3rd duplicate scan in a minute → 429');
    });
    $ffAsUser(7852, [], function () {
        $api = new FluxFilesApi();
        $refresh = new WP_REST_Request([], ['disk' => 'local', 'refresh' => 'true']);
        assertEqual(200, $api->handleUsage($refresh)->get_status());
        assertEqual(200, $api->handleUsage($refresh)->get_status());
        assertEqual(429, $api->handleUsage($refresh)->get_status(), '3rd forced recompute → 429');
        $plain = $api->handleUsage(new WP_REST_Request([], ['disk' => 'local']));
        assertEqual(200, $plain->get_status(), 'a plain view still works (cache)');
        assertTrue(array_key_exists('cache_age_seconds', $plain->get_data()['data'] ?? []), 'cache age reported');
    });
});

test('the storage meter counts trashed files, as the quota check does', function () use ($ffAsUser) {
    $ffAsUser(7863, ['prefix' => 'q-' . uniqid(), 'dedupe_uploads' => false], function () {
        $api = new FluxFilesApi();
        $tmp = tempnam(sys_get_temp_dir(), 'ffq');
        file_put_contents($tmp, str_repeat('x', 50000));
        $r = $api->handleUpload(new FfUploadRequest(['disk' => 'local', 'path' => ''], ['file' => ['name' => 'q.txt', 'type' => 'text/plain', 'tmp_name' => $tmp, 'error' => 0, 'size' => 50000]]));
        assertEqual(200, $r->get_status(), json_encode($r->get_data()));
        $t = $api->handleTrash(new WP_REST_Request(['disk' => 'local', 'path' => 'q.txt']));
        assertEqual(200, $t->get_status(), json_encode($t->get_data()));
        // First meter read of this prefix, so nothing is cached (120 s) from before the trashing.
        $d = (new FluxFilesApi())->handleQuota(new WP_REST_Request([], ['disk' => 'local']))->get_data()['data'];
        assertEqual(false, $d['cached'] ?? null, 'fresh figure');
        assertTrue($d['used_bytes'] >= 50000, 'used_bytes after trashing: ' . $d['used_bytes']);
    });
});

test('A-N4: force_upload="false" is false (FILTER_VALIDATE_BOOLEAN), so it does not bypass dedupe', function () use ($ffAsUser) {
    // (bool) "false" === true: the multipart field used to force EVERY upload that
    // sent it, skipping the dedupe (and, on older cores, the collision policy).
    $dir = 'force-' . uniqid();
    $bytes = 'same-bytes-' . uniqid();
    $mk = function () use ($bytes) {
        $tmp = tempnam(sys_get_temp_dir(), 'ffup');
        file_put_contents($tmp, $bytes);
        return ['name' => 'same.txt', 'type' => 'text/plain', 'tmp_name' => $tmp, 'error' => 0, 'size' => filesize($tmp)];
    };
    $ffAsUser(7871, ['dedupe_uploads' => true], function () use ($dir, $mk) {
        $api = new FluxFilesApi();
        $a = $api->handleUpload(new FfUploadRequest(['disk' => 'local', 'path' => $dir, 'force_upload' => 'false'], ['file' => $mk()]));
        $b = $api->handleUpload(new FfUploadRequest(['disk' => 'local', 'path' => $dir, 'force_upload' => 'false'], ['file' => $mk()]));
        assertEqual(200, $a->get_status(), 'first upload ok');
        assertEqual(200, $b->get_status(), 'second upload ok');
        assertEqual(true, $b->get_data()['data']['duplicate'] ?? false, 'identical bytes reported as a duplicate, not force-stored');
        $c = $api->handleUpload(new FfUploadRequest(['disk' => 'local', 'path' => $dir, 'force_upload' => 'true'], ['file' => $mk()]));
        assertTrue(empty($c->get_data()['data']['duplicate']), '"true" still forces');
    });
});

test('A-N5: search / search-folders results are unscoped like core', function () use ($ffAsUser) {
    $name = 'findme' . bin2hex(random_bytes(4));
    $ffAsUser(7861, ['prefix' => 'tenant-s'], function () use ($name) {
        $api = new FluxFilesApi();
        assertEqual(200, $api->handleMkdir(new WP_REST_Request(['disk' => 'local', 'path' => $name]))->get_status());
        $rows = $api->handleSearchFolders(new WP_REST_Request([], ['disk' => 'local', 'q' => $name]))->get_data()['data'] ?? [];
        assertTrue(count($rows) >= 1, 'folder found');
        assertEqual($name, $rows[0]['dir_key'] ?? null, 'dir_key relative to the tenant root');
    });
});

test('the UI page carries the escaped fluxfiles-codemirror meta (WordPress CodeMirror + dark theme)', function () {
    if (!function_exists('includes_url')) { function includes_url($p = '') { return 'http://wp.test/wp-includes/' . ltrim($p, '/'); } }
    if (!function_exists('esc_attr')) { function esc_attr($v) { return htmlspecialchars((string) $v, ENT_QUOTES); } }
    $meta = FluxFilesApi::codeMirrorMeta('http://wp.test/wp-json/fluxfiles/v1/assets', '?', fn ($f) => 'abc12345');
    assertTrue(strpos($meta, '<meta name="fluxfiles-codemirror" content="') === 0, 'meta tag');
    assertTrue(strpos($meta, '"') !== false && substr_count($meta, '"') === 4, 'JSON quotes are escaped inside the attribute');
    $json = json_decode(html_entity_decode(preg_replace('/^.*content="(.*)">$/', '$1', $meta)), true);
    assertEqual(['http://wp.test/wp-includes/js/codemirror/codemirror.min.js'], $json['js'], 'WordPress codemirror.min.js');
    assertEqual(2, count($json['css']), 'core css + dark theme');
    assertTrue(strpos($json['css'][1], 'codemirror-theme-material-darker.css?v=abc12345') !== false, 'theme linked with a content hash');
});

test('A-N6: the iframe UI sends Referrer-Policy: no-referrer and frame-ancestors', function () {
    $h = FluxFilesApi::uiHtmlHeaders('en');
    assertTrue(in_array('Referrer-Policy: no-referrer', $h, true), 'no-referrer');
    $csp = array_values(array_filter($h, fn ($x) => strpos($x, 'Content-Security-Policy: ') === 0 && strpos($x, 'frame-ancestors') !== false));
    assertEqual(1, count($csp), 'frame-ancestors present');
    assertTrue(strpos($csp[0], "'self'") !== false && strpos($csp[0], 'http://wp.test') !== false, 'self + site origin');
    add_filter('fluxfiles_frame_ancestors', fn () => "'self'; script-src *");
    $h2 = FluxFilesApi::uiHtmlHeaders('en');
    assertTrue(count(array_filter($h2, fn ($x) => strpos($x, 'frame-ancestors') !== false || strpos($x, 'script-src') !== false)) === 0, 'an injected directive is dropped');
    assertTrue(in_array("Content-Security-Policy: base-uri 'none'; form-action 'self'", $h2, true), 'the UI page keeps the base-uri/form-action hardening');
    $mod = FluxFilesApi::uiHtmlHeaders('en', false);
    assertTrue(count(array_filter($mod, fn ($x) => strpos($x, 'form-action') !== false)) === 0, 'module pages only ask for frame-ancestors');
    $GLOBALS['WP_FILTERS'] = [];
    $src = (string) file_get_contents(__DIR__ . '/../includes/FluxFilesApi.php');
    assertTrue(strpos($src, "self::uiHtmlHeaders(\$locale)") !== false, 'serveUiHtml() uses them');
});

test('B2: version purger + mover + keeper wiring is core\'s FileManagerFactory (purger/mover NOT behind allow_versioning)', function () {
    $src = (string) file_get_contents(__DIR__ . '/../includes/FluxFilesApi.php');
    assertTrue(strpos($src, 'setVersionKeeper') === false && strpos($src, 'setVersionPurger') === false && strpos($src, 'setVersionMover') === false,
        'the proxy keeps no hand-wired copy of the version hooks');
    $fac = (string) file_get_contents(__DIR__ . '/../../core/api/FileManagerFactory.php');
    $claimGate = strpos($fac, 'if ($claims->allowVersioning) {');
    assertTrue($claimGate !== false, 'the factory keeps the keeper claim-gated');
    $block = substr($fac, $claimGate, strpos($fac, 'setVersionPurger', $claimGate) - $claimGate);
    assertTrue(strpos($block, 'setVersionKeeper') !== false, 'keeper inside the claim gate; purger/mover follow outside it');
});

test('A-H4: /attach resolves the key through the user\'s token — system path / missing file / foreign owner refused', function () use ($ffPut, $ffMetaRepo) {
    $GLOBALS['WP_OPTIONS']['_test_user_id'] = 9101;
    $GLOBALS['WP_POSTS'] = [];
    $api = new FluxFilesApi();
    try {
        $r = $api->handleAttach(new WP_REST_Request(['url' => 'https://x/y', 'key' => '_fluxfiles/audit.jsonl', 'disk' => 'local']));
        assertEqual(403, $r->get_status(), 'system path refused');
        $r = $api->handleAttach(new WP_REST_Request(['url' => 'https://x/y', 'key' => 'nope-' . uniqid() . '.jpg', 'disk' => 'local']));
        assertEqual(404, $r->get_status(), 'non-existent file refused');
        $hidden = 'att-' . uniqid() . '/.env';
        $ffPut($hidden);
        assertEqual(403, $api->handleAttach(new WP_REST_Request(['key' => $hidden, 'disk' => 'local']))->get_status(), 'hidden file refused');

        $foreign = 'att-' . uniqid() . '/theirs.jpg';
        $ffPut($foreign);
        $ffMetaRepo()->save('local', $foreign, ['uploaded_by' => 'someone-else']);
        add_filter('fluxfiles_token_overrides', function ($o) { $o['owner_only'] = true; return $o; });
        $r = $api->handleAttach(new WP_REST_Request(['key' => $foreign, 'disk' => 'local']));
        assertEqual(403, $r->get_status(), "owner_only: no delete handle on someone else's file");
        assertEqual('owner_only', $r->get_data()['error_code'] ?? null);
        $GLOBALS['WP_FILTERS'] = [];

        add_filter('fluxfiles_token_overrides', function ($o) { $o['prefix'] = 'tenant-x'; return $o; });
        $outside = 'att-' . uniqid() . '/outside.jpg';
        $ffPut($outside);   // exists at the disk root, i.e. OUTSIDE tenant-x
        $r = $api->handleAttach(new WP_REST_Request(['key' => $outside, 'disk' => 'local']));
        assertEqual(404, $r->get_status(), 'a key outside the tenant prefix resolves inside it (and is not there)');
        assertEqual(0, count($GLOBALS['WP_POSTS']), 'no attachment created by any refused call');
    } finally {
        $GLOBALS['WP_FILTERS'] = [];
    }
});

test('/attach under owner_only refuses when the owner cannot be read (strict, not get())', function () use ($ffPut) {
    // A failed HEAD makes get() answer null, which read as "no owner". Core tells the two apart since 1.14.
    if (!interface_exists(\FluxFiles\Metadata\StrictRead::class)) {
        return;
    }
    $GLOBALS['WP_OPTIONS']['_test_user_id'] = 9101;
    $GLOBALS['WP_POSTS'] = [];
    $key = 'att-' . uniqid() . '/unreadable.jpg';
    $ffPut($key);
    $api = new FluxFilesApi();
    $ref = new ReflectionClass($api);
    $disks = $ref->getProperty('diskManager');
    $disks->setAccessible(true);
    $repo = $ref->getProperty('metaRepo');
    $repo->setAccessible(true);
    $repo->setValue($api, new class ($disks->getValue($api)) extends \FluxFiles\StorageMetadataHandler {
        public function get(string $disk, string $key): ?array
        {
            return null;
        }

        public function getStrict(string $disk, string $key): ?array
        {
            throw new \RuntimeException('HeadObject failed');
        }
    });
    try {
        add_filter('fluxfiles_token_overrides', function ($o) { $o['owner_only'] = true; return $o; });
        $r = $api->handleAttach(new WP_REST_Request(['key' => $key, 'disk' => 'local']));
        assertTrue($r->get_status() >= 400, 'refused: ' . json_encode($r->get_data()));
        assertEqual(0, count($GLOBALS['WP_POSTS']), 'no attachment created');
    } finally {
        $GLOBALS['WP_FILTERS'] = [];
    }
});

test('N11: renaming a missing file is a 404 not_found envelope (core parity)', function () {
    $GLOBALS['WP_OPTIONS']['_test_user_id'] = 9101;
    $r = (new FluxFilesApi())->handleRename(new WP_REST_Request(['disk' => 'local', 'path' => 'ghost-' . uniqid() . '.txt', 'name' => 'x.txt']));
    assertEqual(404, $r->get_status(), 'status');
    assertEqual('not_found', $r->get_data()['error_code'] ?? null, 'code');
});

test('N1: /attach refuses with download_forbidden when the token cannot download originals (a watermark forces that)', function () use ($ffPut) {
    $GLOBALS['WP_OPTIONS']['_test_user_id'] = 9101;
    $GLOBALS['WP_POSTS'] = [];
    $key = 'att-' . uniqid() . '/nodl.jpg';
    $ffPut($key);
    try {
        foreach ([['allow_download' => false], ['watermark_enabled' => true]] as $over) {
            $GLOBALS['WP_FILTERS'] = [];
            add_filter('fluxfiles_token_overrides', function ($o) use ($over) { return $over + $o; });
            $r = (new FluxFilesApi())->handleAttach(new WP_REST_Request(['key' => $key, 'disk' => 'local']));
            assertEqual(403, $r->get_status(), json_encode($over) . ' status');
            assertEqual('download_forbidden', $r->get_data()['error_code'] ?? null, json_encode($over) . ' code');
        }
        assertEqual(0, count($GLOBALS['WP_POSTS']), 'no attachment created');
        $GLOBALS['WP_FILTERS'] = [];
        $r = (new FluxFilesApi())->handleAttach(new WP_REST_Request(['key' => $key, 'disk' => 'local']));
        assertEqual(200, $r->get_status(), 'a normal token still attaches: ' . json_encode($r->get_data()));
    } finally {
        $GLOBALS['WP_FILTERS'] = [];
    }
});

test('A-H4: /attach derives the URL (and srcset) server-side; client url/variants are not trusted', function () use ($ffPut) {
    $GLOBALS['WP_OPTIONS']['_test_user_id'] = 9101;
    $GLOBALS['WP_POSTS'] = [];
    $dir = 'att-' . uniqid();
    $ffPut($dir . '/pic.jpg');
    $ffPut($dir . '/_variants/pic.jpg_thumb.webp');
    $base = content_url('uploads/fluxfiles/uploads');
    $r = (new FluxFilesApi())->handleAttach(new WP_REST_Request([
        'url' => 'https://evil.example/x.jpg', 'key' => $dir . '/pic.jpg', 'disk' => 'local', 'width' => 1000, 'height' => 800,
        'variants' => [
            'thumb'  => ['url' => $base . '/' . $dir . '/_variants/pic.jpg_thumb.webp'],
            'medium' => ['url' => 'https://evil.example/m.webp'],
            'large'  => ['url' => $base . '/' . $dir . '/_variants/missing_large.webp'],
        ],
    ]));
    assertEqual(200, $r->get_status(), 'attach ok');
    $id = $r->get_data()['data']['id'];
    $meta = $GLOBALS['WP_POSTS'][$id]['meta'];
    assertEqual($base . '/' . $dir . '/pic.jpg', $meta['_fluxfiles_url'], 'URL from the disk config, not the body');
    assertEqual($dir . '/pic.jpg', $meta['_fluxfiles_key'], 'scoped key stored');
    $srcset = json_decode((string) ($meta['_fluxfiles_variants'] ?? '[]'), true);
    assertEqual([150, 1000], array_map('intval', array_keys($srcset)), 'only the real, existing variant (+ original) kept');
    assertTrue(strpos(json_encode($srcset), 'evil.example') === false, 'no foreign URL in the srcset');
});

test("A-H4: re-picking a file never rewrites alt text on someone else's attachment", function () {
    $GLOBALS['WP_POSTS'] = [];
    $first = FluxFilesAttachments::findOrCreate(['url' => 'https://cdn/a/b.jpg', 'key' => 'a/b.jpg', 'disk' => 'local', 'alt' => 'original']);
    $keepCaps = $GLOBALS['WP_CAPS'];
    try {
        $GLOBALS['WP_CAPS']['edit_post'] = false;
        FluxFilesAttachments::findOrCreate(['url' => 'https://cdn/a/b.jpg', 'key' => 'a/b.jpg', 'disk' => 'local', 'alt' => 'pwned']);
        assertEqual('original', $GLOBALS['WP_POSTS'][$first['id']]['meta']['_wp_attachment_image_alt'], 'alt kept for a non-editor');
        $GLOBALS['WP_CAPS']['edit_post'] = true;
        FluxFilesAttachments::findOrCreate(['url' => 'https://cdn/a/b.jpg', 'key' => 'a/b.jpg', 'disk' => 'local', 'alt' => 'edited']);
        assertEqual('edited', $GLOBALS['WP_POSTS'][$first['id']]['meta']['_wp_attachment_image_alt'], 'an editor may refresh it');
    } finally {
        $GLOBALS['WP_CAPS'] = $keepCaps;
    }
});

test('A-H4: onDelete refuses system/hidden paths and legal holds, and audits a real delete', function () use ($ffPut, $ffMetaRepo, $ffAuditRows) {
    $GLOBALS['WP_OPTIONS']['_test_user_id'] = 9102;
    $GLOBALS['WP_OPTIONS']['fluxfiles_default_perms'] = ['read', 'write', 'delete'];
    $GLOBALS['WP_OPTIONS']['fluxfiles_delete_storage'] = '1';
    $mkPost = function (string $key): int {
        $id = $GLOBALS['WP_NEXT_ID']++;
        $GLOBALS['WP_POSTS'][$id] = ['post' => [], 'meta' => ['_fluxfiles_url' => 'u', '_fluxfiles_key' => $key, '_fluxfiles_disk' => 'local']];
        return $id;
    };
    try {
        $sys = '_fluxfiles/probe-' . uniqid() . '.json';
        $sysAbs = $ffPut($sys, '{}');
        FluxFilesAttachments::onDelete($mkPost($sys));
        assertTrue(is_file($sysAbs), 'a _fluxfiles/ file is never deleted via an attachment');

        $hid = 'odh-' . uniqid() . '/.secret';
        $hidAbs = $ffPut($hid);
        FluxFilesAttachments::onDelete($mkPost($hid));
        assertTrue(is_file($hidAbs), 'a hidden file is never deleted via an attachment');

        $heldDir = 'held-' . uniqid();
        $heldAbs = $ffPut($heldDir . '/a.txt');
        $ffMetaRepo()->addHold('local', 'h-' . uniqid(), ['hold_id' => 'h1', 'path' => $heldDir, 'reason' => 'litigation',
            'placed_by' => 'legal', 'placed_at' => time(), 'released_at' => null]);
        FluxFilesAttachments::onDelete($mkPost($heldDir . '/a.txt'));
        assertTrue(is_file($heldAbs), 'a file under legal hold survives');

        $ok = 'odn-' . uniqid() . '/a.txt';
        $okAbs = $ffPut($ok);
        $GLOBALS['WP_OPTIONS']['_test_user_id'] = 0;   // cron / CLI: no user → no token → file stays
        FluxFilesAttachments::onDelete($pid = $mkPost($ok));
        assertTrue(is_file($okAbs), 'no WP user → nothing deleted');
        $GLOBALS['WP_OPTIONS']['_test_user_id'] = 9102;
        FluxFilesAttachments::onDelete($pid);
        assertTrue(!is_file($okAbs), 'a normal file is deleted when opted in');
        $hit = null;
        foreach ($ffAuditRows() as $row) {
            if (($row['action'] ?? '') === 'delete' && ($row['context']['file_key'] ?? '') === $ok) { $hit = $row; }
        }
        assertTrue($hit !== null, 'the storage delete is audited');
        assertTrue(strpos((string) ($hit['context']['detail'] ?? ''), 'wp_attachment_delete') === 0, 'with its origin');
    } finally {
        $GLOBALS['WP_OPTIONS']['fluxfiles_delete_storage'] = '0';
    }
});

test('A-N2: an unknown role refuses to mint; an unknown edition is ignored (and noted under WP_DEBUG)', function () {
    $threw = false;
    try { FluxFilesPlugin::generateToken(1, ['role' => 'veiwer']); } catch (\InvalidArgumentException $e) { $threw = true; }
    assertTrue($threw, 'generateToken refuses an unknown role');
    $threw = false;
    try { FluxFilesPlugin::generateByobToken(1, [], ['role' => 'veiwer']); } catch (\InvalidArgumentException $e) { $threw = true; }
    assertTrue($threw, 'generateByobToken refuses an unknown role');

    // No add-on registered any edition: the free plugin ignores the name, never throws.
    $GLOBALS['WP_DOING_IT_WRONG'] = [];
    $secret = $GLOBALS['WP_OPTIONS']['fluxfiles_secret'];
    foreach (['enterprize', 'pro'] as $ed) {
        $p = \FluxFiles\JwtCompat::decode(FluxFilesPlugin::generateToken(1, ['edition' => $ed]), $secret);
        assertTrue(!isset($p->allow_share), "edition '{$ed}' without an add-on grants nothing");
        FluxFilesPlugin::generateByobToken(1, [], ['edition' => $ed]);   // no throw
    }
    assertTrue(count($GLOBALS['WP_DOING_IT_WRONG']) >= 2, 'each ignored edition is reported via _doing_it_wrong under WP_DEBUG');

    // Registered by an add-on: applied; a name still absent from the map stays ignored.
    $GLOBALS['WP_FILTERS']['fluxfiles_edition_presets'] = [fn () => require __DIR__ . '/fixtures/edition-presets.php'];
    try {
        $p = \FluxFiles\JwtCompat::decode(FluxFilesPlugin::generateToken(1, ['role' => 'Viewer', 'edition' => 'PRO']), $secret);
        assertEqual(['read'], (array) $p->perms, 'known names still work, case-insensitively');
        assertEqual(true, $p->allow_share ?? null, 'a registered edition applies');
        $p = \FluxFiles\JwtCompat::decode(FluxFilesPlugin::generateToken(1, ['edition' => 'enterprize']), $secret);
        assertTrue(!isset($p->allow_virus_scan), 'a typo is still ignored when presets exist');
        $GLOBALS['WP_FILTERS']['fluxfiles_edition_presets'] = [fn () => ['PRO' => ['allow_share' => true]]];
        $p = \FluxFiles\JwtCompat::decode(FluxFilesPlugin::generateToken(1, ['edition' => 'pro']), $secret);
        assertEqual(true, $p->allow_share ?? null, 'map keys match case-insensitively');
        $GLOBALS['WP_FILTERS']['fluxfiles_edition_presets'] = [fn () => 'garbage'];
        FluxFilesPlugin::generateToken(1, ['edition' => 'pro']);   // a malformed map never throws
    } finally {
        unset($GLOBALS['WP_FILTERS']['fluxfiles_edition_presets']);
    }
    FluxFilesPlugin::generateToken(1, ['role' => '', 'edition' => '']);   // empty = unset, no throw
});

test('pro_hints is false by default and an explicit override still wins', function () {
    $secret = $GLOBALS['WP_OPTIONS']['fluxfiles_secret'];
    $p = \FluxFiles\JwtCompat::decode(FluxFilesPlugin::generateToken(1), $secret);
    assertEqual(false, $p->pro_hints ?? null, 'minted with pro_hints=false (core would decode an absent claim as true)');
    $p = \FluxFiles\JwtCompat::decode(FluxFilesPlugin::generateToken(1, ['pro_hints' => true]), $secret);
    assertEqual(true, $p->pro_hints ?? null, 'an add-on / override can turn it back on');
    $p = \FluxFiles\JwtCompat::decode(FluxFilesPlugin::generateByobToken(1, [], []), $secret);
    assertEqual(false, $p->pro_hints ?? null, 'BYOB tokens too');
});

// A-M7 needs WordPress's capability + MIME APIs; defined last so every earlier
// token keeps the unrestricted behaviour it was written against.
if (!function_exists('user_can')) {
    function user_can($user, $cap) { return !empty($GLOBALS['WP_CAPS'][$cap]); }
}
if (!function_exists('get_allowed_mime_types')) {
    // What a site with an "allow SVG" plugin returns: WP's own list never offers
    // html/js to a user without unfiltered_html, but plugins widen upload_mimes.
    function get_allowed_mime_types($user = null) {
        return ['jpg|jpeg|jpe' => 'image/jpeg', 'png' => 'image/png', 'txt|asc|c|cc|h|srt' => 'text/plain',
            'pdf' => 'application/pdf', 'svg' => 'image/svg+xml', 'htm|html' => 'text/html', 'xml' => 'application/xml',
            'js' => 'application/javascript', 'php' => 'application/x-php'];
    }
}

test('A-M7: a user without unfiltered_html never gets html/svg/xml/js/php in allowed_ext', function () use ($secret) {
    $keepCaps = $GLOBALS['WP_CAPS'];
    try {
        $GLOBALS['WP_CAPS'] = ['upload_files' => true, 'read' => true];   // an Author
        $p = \FluxFiles\JwtCompat::decode(FluxFilesPlugin::generateToken(31), $secret);
        $ext = (array) ($p->allowed_ext ?? null);
        assertTrue($ext !== [] && isset($p->allowed_ext), 'unrestricted default becomes an explicit list');
        foreach (['html', 'htm', 'svg', 'xml', 'js', 'php'] as $bad) {
            assertTrue(!in_array($bad, $ext, true), "{$bad} withheld");
        }
        foreach (['jpg', 'png', 'txt', 'pdf'] as $good) {
            assertTrue(in_array($good, $ext, true), "{$good} still allowed");
        }
        $p = \FluxFiles\JwtCompat::decode(FluxFilesPlugin::generateToken(31, ['allowed_ext' => ['JPG', 'svg', 'exe', 'html']]), $secret);
        assertEqual(['jpg'], (array) $p->allowed_ext, 'an explicit list is intersected with WP and the deny-list');
        $p = \FluxFiles\JwtCompat::decode(FluxFilesPlugin::generateToken(31, ['claims' => ['allowed_ext' => ['svg']]]), $secret);
        assertEqual([], (array) $p->allowed_ext, 'the claims escape hatch cannot re-open it (empty = nothing allowed)');

        $GLOBALS['WP_CAPS']['unfiltered_html'] = true;                     // an Administrator
        $p = \FluxFiles\JwtCompat::decode(FluxFilesPlugin::generateToken(32), $secret);
        assertTrue(!isset($p->allowed_ext), 'unfiltered_html keeps the unrestricted default');
    } finally {
        $GLOBALS['WP_CAPS'] = $keepCaps;
    }
});

test('A-M7: nginx sites get an admin notice that the uploads dir must not run PHP / serve active content', function () {
    require_once __DIR__ . '/../includes/FluxFilesAdmin.php';
    $keep = [$_SERVER['SERVER_SOFTWARE'] ?? null, $GLOBALS['pagenow'] ?? null];
    try {
        $GLOBALS['WP_OPTIONS']['fluxfiles_disks'] = ['local'];
        $_SERVER['SERVER_SOFTWARE'] = 'nginx/1.25.3';
        $GLOBALS["is_nginx"] = true;
        $GLOBALS['pagenow'] = 'plugins.php';
        $admin = (new ReflectionClass('FluxFilesAdmin'))->newInstanceWithoutConstructor();
        ob_start();
        $admin->renderNginxStorageNotice();
        $out = (string) ob_get_clean();
        assertTrue(strpos($out, 'nginx') !== false && strpos($out, 'deny all') !== false, 'notice + rules shown on nginx');
        assertTrue(strpos($out, '/wp-content/uploads/fluxfiles/uploads/') !== false, 'names the uploads location');

        $_SERVER['SERVER_SOFTWARE'] = 'Apache/2.4';
        $GLOBALS["is_nginx"] = false;
        ob_start();
        $admin->renderNginxStorageNotice();
        assertEqual('', (string) ob_get_clean(), 'no notice on Apache (.htaccess applies)');
    } finally {
        [$_SERVER['SERVER_SOFTWARE'], $GLOBALS['pagenow']] = $keep; $GLOBALS["is_nginx"] = false;
    }
});

// ── Paid modules through the proxy (found by tests/modules-live/wordpress) ──────
// The LIVE WordPress rig (real plugin + 13 real modules + a licence pasted into the
// Settings screen) turned up two plugin bugs; these lock both without Docker.

test('public share/intake routes: the filter-supplied licence reaches the module via PublicContext', function () {
    // The gate in PublicRoutes::dispatch() and the module both consult $ctx->license, so
    // it must be built from the plugin OPTION (FluxFilesPlugin::license()), never from
    // env-only LicenseManager::fromEnv() — else every recipient of a share link / portal
    // on a licensed shared host got `402 license_required`. publicLink() exits after the
    // module, so this runs it in a child process with a fake licence verifier (records
    // the key it was built from, entitles everything) and a fake PublicModuleInterface
    // share module that reports what its context carried.
    $child = <<<'CHILD'
<?php
[$self, $autoload, $wpDir, $optKey] = $argv;
define('ABSPATH', sys_get_temp_dir() . '/');
define('WP_CONTENT_DIR', sys_get_temp_dir() . '/ff-wp-lic-' . getmypid());
define('FLUXFILES_PLUGIN_FILE', $wpDir . '/fluxfiles.php');
define('FLUXFILES_PLUGIN_DIR', $wpDir . '/');
$GLOBALS['WP_OPTIONS'] = ['fluxfiles_secret' => 'wp-smoke-secret-key-0123456789abcdef'];
function get_option($k, $d = false) { return $GLOBALS['WP_OPTIONS'][$k] ?? $d; }
function wp_mkdir_p($d) { return is_dir($d) || mkdir($d, 0777, true); }
function content_url($p = '') { return 'http://wp.test/wp-content/' . ltrim($p, '/'); }
function plugins_url($p = '', $f = '') { return 'http://wp.test/wp-content/plugins/fluxfiles/' . ltrim($p, '/'); }
function rest_url($p = '') { return 'http://wp.test/wp-json/' . ltrim($p, '/'); }
function add_query_arg($a, $u) { return $u . '?' . http_build_query($a); }
function wp_unslash($v) { return $v; }
function sanitize_text_field($v) { return trim(strip_tags((string) $v)); }
function wp_parse_url($u, $c = -1) { return parse_url($u, $c); }
function status_header($c) {}
function wp_send_json($d, $c = 200) { echo json_encode($d); exit; }
function add_action(...$a) {} function add_filter(...$a) {} function do_action(...$a) {}
// An add-on supplies the licence through the filter; no key given -> no filter value (NoLicense).
function apply_filters($t, $v, ...$a) { return $t === 'fluxfiles_license' && $GLOBALS['optKey'] !== '' ? new \FluxFiles\WpSmokeLicense($GLOBALS['optKey']) : $v; }
$GLOBALS['optKey'] = $optKey;
class WP_REST_Request {
    public function get_method() { return 'GET'; }
    public function get_route() { return '/fluxfiles/v1/api/fm/share/info'; }
}
require $autoload;
class_exists(\FluxFiles\LicenseCheckInterface::class);
eval('namespace FluxFiles; class WpSmokeLicense implements LicenseCheckInterface {
    public ?string $key;
    public function __construct(?string $key = null) { $this->key = $key; }
    public function licensed(string $module): bool { return true; }
    public function status(): string { return "active"; }
    public function info(): array { return []; }
}');
eval('namespace FluxFiles; class WpSmokeShare implements ModuleInterface, PublicModuleInterface {
    public static function id(): string { return "share"; }
    public static function claim(): string { return "allow_share"; }
    public function handlePublic(string $method, string $uri, PublicContext $ctx): void {
        echo json_encode(["uri" => $uri, "licence_key" => $ctx->license->key ?? null, "host" => $ctx->hostInjected, "secret_ok" => $ctx->secretConfigured()]);
    }
    public static function pages(): array { return []; }
}');
\FluxFiles\ModuleRegistry::register('share', \FluxFiles\WpSmokeShare::class);
require $wpDir . '/includes/FluxFilesPlugin.php';
require $wpDir . '/includes/FluxFilesApi.php';
$m = new ReflectionMethod('FluxFilesApi', 'publicLink');
$m->invoke(new FluxFilesApi(), 'share', new WP_REST_Request());
CHILD;
    $file = tempnam(sys_get_temp_dir(), 'ffwplic') . '.php';
    file_put_contents($file, $child);
    $autoload = getenv('FLUXFILES_CORE_AUTOLOAD') ?: __DIR__ . '/../../core/vendor/autoload.php';
    $run = static function (string $opt) use ($file, $autoload): string {
        $cmd = [PHP_BINARY, $file, realpath($autoload), realpath(__DIR__ . '/..'), $opt];
        $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        proc_close($p);
        return (string) $out;
    };
    try {
        $out = $run('key-from-filter');
        assertTrue(strpos($out, '"uri":"\/api\/fm\/share\/info"') !== false, 'the module was dispatched: ' . substr($out, 0, 300));
        assertTrue(strpos($out, '"licence_key":"key-from-filter"') !== false,
            'the context licence came from the fluxfiles_license filter: ' . substr($out, 0, 300));
        assertTrue(strpos($out, '"host":true') !== false && strpos($out, '"secret_ok":true') !== false, 'host-injected context with the WP secret');
        // No licence anywhere → the context carries none; nothing is invented.
        $out = $run('');
        assertTrue(strpos($out, '"error_code":"license_required"') !== false, 'no add-on licence -> NoLicense -> 402 license_required: ' . substr($out, 0, 300));
    } finally {
        @unlink($file);
    }
});

test('public recipient page: the REST page routes inject the WP REST base, with the gate and headers', function () {
    // PublicRoutes::dispatch() hard-codes `/api/fm` for pages (right for standalone), so a
    // page served through it would call the wrong API under /wp-json/. Run both entry
    // points (the REST route) in a child with a fake page module and a fake
    // verifier, and read the served HTML. Args: autoload wpDir entry mode secret licensed
    // (comma list of blog ids licensed; "-" none) blog.
    $child = <<<'CHILD'
<?php
[$self, $autoload, $wpDir, $entry, $multi, $secret, $licensed, $blog, $method] = $argv;
$tree = sys_get_temp_dir() . '/ff-wp-page-' . getmypid();
define('ABSPATH', $tree . '/');
define('WP_CONTENT_DIR', $tree . '/wp-content');
define('FLUXFILES_PLUGIN_FILE', $wpDir . '/fluxfiles.php');
define('FLUXFILES_PLUGIN_DIR', $wpDir . '/');
$GLOBALS['CUR'] = 1;
$GLOBALS['LIC'] = $licensed === '-' ? [] : array_map('intval', explode(',', $licensed));
$GLOBALS['OPT'] = [1 => ['fluxfiles_secret' => $secret], 2 => ['fluxfiles_secret' => $secret . '-two']];
function get_option($k, $d = false) { return $GLOBALS['OPT'][$GLOBALS['CUR']][$k] ?? $d; }
function wp_mkdir_p($d) { return is_dir($d) || mkdir($d, 0777, true); }
function content_url($p = '') { return 'http://wp.test/wp-content/' . ltrim($p, '/'); }
function plugins_url($p = '', $f = '') { return 'http://wp.test/wp-content/plugins/fluxfiles/' . ltrim($p, '/'); }
function rest_url($p = '') { return 'http://wp.test/wp-json/' . ltrim($p, '/'); }
function get_rest_url($id, $p = '') { return 'http://wp.test/' . ((int) $id === 2 ? 'two/' : '') . 'wp-json/' . ltrim($p, '/'); }
function home_url($p = '') { return 'http://wp.test' . $p; }
function site_url($p = '') { return 'http://wp.test' . $p; }
function add_query_arg($a, $u) { return $u . '?' . http_build_query($a); }
function wp_unslash($v) { return $v; }
function sanitize_text_field($v) { return trim(strip_tags((string) $v)); }
function wp_parse_url($u, $c = -1) { return parse_url($u, $c); }
function status_header($c) { http_response_code($c); }
function wp_safe_redirect($l, $s = 302) { http_response_code($s); header("Location: " . $l); return true; }
function wp_send_json($d, $c = 200) { echo json_encode($d); exit; }
function wp_json_encode($d, $f = 0) { return json_encode($d, $f); }
function add_action(...$a) {} function add_filter(...$a) {} function do_action(...$a) {}
function apply_filters($t, $v, ...$a) { return $t === 'fluxfiles_license' ? new \FluxFiles\WpSmokeLicense() : $v; }
function is_multisite() { return $GLOBALS['MULTI']; }
function get_current_blog_id() { return $GLOBALS['CUR']; }
function get_site($id) { return in_array((int) $id, [1, 2], true) ? (object) ['blog_id' => (string) $id, 'deleted' => 0, 'archived' => 0, 'spam' => 0] : null; }
function switch_to_blog($id) { $GLOBALS['STACK'][] = $GLOBALS['CUR']; $GLOBALS['CUR'] = (int) $id; return true; }
function restore_current_blog() { $GLOBALS['CUR'] = array_pop($GLOBALS['STACK']); return true; }
$GLOBALS['MULTI'] = $multi === '1';
$GLOBALS['STACK'] = [];
class WP_REST_Request {
    public function __construct(public string $m = 'GET', public string $r = '') {}
    public function get_method() { return $this->m; }
    public function get_route() { return $this->r; }
    public function get_param($k) { return $_GET[$k] ?? null; }
}
require $autoload;
class_exists(\FluxFiles\LicenseCheckInterface::class);
eval('namespace FluxFiles; class WpSmokeLicense implements LicenseCheckInterface {
    public ?string $key;
    public function __construct(?string $key = null) { $this->key = $key; }
    public function licensed(string $module): bool { return in_array($GLOBALS["CUR"], $GLOBALS["LIC"], true); }
    public function status(): string { return in_array($GLOBALS["CUR"], $GLOBALS["LIC"], true) ? "active" : "free"; }
    public function info(): array { return []; }
}');
file_put_contents($tree . '/share.html', "<!doctype html><html><head><title>t</title></head><body>page</body></html>");
eval('namespace FluxFiles; class WpSmokePageShare implements ModuleInterface, PublicModuleInterface {
    public static function id(): string { return "share"; }
    public static function claim(): string { return "allow_share"; }
    public function handlePublic(string $method, string $uri, PublicContext $ctx): void {}
    public static function pages(): array { return ["share" => ABSPATH . "share.html"]; }
}');
@mkdir($tree, 0777, true);
file_put_contents($tree . '/share.html', "<!doctype html><html><head><title>t</title></head><body>page</body></html>");
\FluxFiles\ModuleRegistry::register('share', \FluxFiles\WpSmokePageShare::class);
require $wpDir . '/includes/FluxFilesPlugin.php';
require $wpDir . '/includes/FluxFilesApi.php';
register_shutdown_function(static function () { echo "\nSTATUS=" . http_response_code() . "\nHEADERS=" . json_encode(headers_list()); });
$_GET = ['token' => 'x'] + ($blog !== '' ? ['blog' => $blog] : []);
$m = new ReflectionMethod('FluxFilesApi', 'publicLink');
$m->invoke(new FluxFilesApi(), 'share', new WP_REST_Request($method, '/fluxfiles/v1/api/fm/share/page'));
CHILD;
    $file = tempnam(sys_get_temp_dir(), 'ffwppage') . '.php';
    file_put_contents($file, $child);
    $autoload = getenv('FLUXFILES_CORE_AUTOLOAD') ?: __DIR__ . '/../../core/vendor/autoload.php';
    $run = static function (string $entry, string $multi, string $secret, string $licensed, string $blog = '', string $method = 'GET') use ($file, $autoload): string {
        $cmd = [PHP_BINARY, $file, realpath($autoload), realpath(__DIR__ . '/..'), $entry, $multi, $secret, $licensed, $blog, $method];
        $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        proc_close($p);
        return (string) $out;
    };
    $good = 'wp-smoke-secret-key-0123456789abcdef';
    $base = 'http://wp.test/wp-json/fluxfiles/v1/api/fm';
    // header() is a no-op under the CLI SAPI (headers_list() stays empty), so the header
    // set is asserted on the shared helper's source: one implementation serves both entries.
    $plug = (string) file_get_contents(__DIR__ . '/../includes/FluxFilesPlugin.php');
    $helper = substr($plug, (int) strpos($plug, 'function servePublicPage('));
    $helper = substr($helper, 0, (int) strpos($helper, 'Locate a core asset path'));
    assertEqual(2, substr_count($helper, "header('Referrer-Policy: no-referrer')"), 'page and error path both send no-referrer');
    assertEqual(2, substr_count($helper, "header('X-Content-Type-Options: nosniff')"), 'page and error path both send nosniff');
    assertTrue(strpos($helper, "header('Cache-Control: private, no-store')") !== false, 'never cached by a shared proxy');
    assertTrue(strpos($helper, 'FluxFilesApi::uiHtmlHeaders(') !== false && strpos($helper, 'FrameAncestors::policy') === false, 'frame-ancestors comes from the WP UI policy, not core\'s env-only one');
    $csp = array_values(array_filter(FluxFilesApi::uiHtmlHeaders('en'), static fn ($h) => stripos($h, 'Content-Security-Policy:') === 0));
    assertTrue(count($csp) === 1 && strpos($csp[0], "frame-ancestors 'self'") !== false, 'the UI policy yields a frame-ancestors CSP');
    try {
        $out = $run('rest', '0', $good, '1');
        assertTrue(strpos($out, '<meta name="fm-api-base" content="' . $base . '">') !== false, "page carries the WP REST api base: " . substr($out, 0, 300));
        assertTrue(strpos($out, 'content="/api/fm"') === false, "not the standalone base");
        assertTrue(strpos($out, 'STATUS=200') !== false, "200");
        // Gate failures: JSON envelope + hardening headers, no page.
        $out = $run('rest', '0', $good, '-');
        assertTrue(strpos($out, '"error_code":"license_required"') !== false && strpos($out, 'STATUS=402') !== false, "unlicensed -> 402 envelope: " . substr($out, 0, 300));
        assertTrue(strpos($out, 'fm-api-base') === false, "no page when unlicensed");
        // The placeholder secret counts as "not configured" (as in PublicContext).
        $out = $run('rest', '0', \FluxFiles\PublicContext::DEFAULT_SECRET, '1');
        assertTrue(strpos($out, 'STATUS=500') !== false && strpos($out, '"error_code":"server_error"') !== false, "default secret refused");
        $out = $run('rest', '0', '', '1');
        assertTrue(strpos($out, 'STATUS=500') !== false, "empty secret refused");
        // HEAD is answered like GET; other verbs are not a page.
        $out = $run('rest', '0', $good, '1', '', 'HEAD');
        assertTrue(strpos($out, 'STATUS=200') !== false && strpos($out, 'fm-api-base') !== false, 'HEAD served like GET');
        $out = $run('rest', '0', $good, '1', '', 'POST');
        assertTrue(strpos($out, 'STATUS=404') !== false && strpos($out, 'fm-api-base') === false, 'POST is not a page');

        // The REST page route resolves the hint itself: another blog -> 302 (no page served),
        // a bad blog -> 404 envelope, the booted blog or no hint -> the page.
        $out = $run('rest', '1', $good, '1,2', '2');
        assertTrue(strpos($out, 'STATUS=302') !== false && strpos($out, 'fm-api-base') === false, 'REST page: blog 2 hint from blog 1 -> 302: ' . substr($out, 0, 300));
        $out = $run('rest', '1', $good, '1,2', '99');
        assertTrue(strpos($out, 'STATUS=404') !== false && strpos($out, '"error_code":"not_found"') !== false && strpos($out, 'fm-api-base') === false, 'REST page: unknown blog -> 404');
        $out = $run('rest', '1', $good, '1,2', '1');
        assertTrue(strpos($out, 'STATUS=200') !== false && strpos($out, 'fm-api-base') !== false, 'REST page: own blog hint -> page');
        $out = $run('rest', '1', $good, '1,2', '');
        assertTrue(strpos($out, 'STATUS=200') !== false, 'REST page: no hint -> page');
        $out = $run('rest', '0', $good, '1', '2');
        assertTrue(strpos($out, 'STATUS=200') !== false, 'REST page: single site ignores the hint');
    } finally {
        @unlink($file);
    }
});

test('settings: `audit` can be granted as a default permission (else no embed token ever carries it)', function () use ($secret) {
    // tokenForCurrentUser() intersects the capability-derived role's perms with the
    // `fluxfiles_default_perms` option. The admin role carries `audit`, but the
    // Settings screen could only ever store read/write/delete, so not even an
    // Administrator's shortcode token had it: Activity log, audit export/verify,
    // fixity, legal hold and retention all answered 403 through the plugin.
    require_once __DIR__ . '/../includes/FluxFilesAdmin.php';
    if (!function_exists('esc_attr')) { function esc_attr($v) { return htmlspecialchars((string) $v, ENT_QUOTES); } }
    if (!function_exists('esc_html')) { function esc_html($v) { return htmlspecialchars((string) $v, ENT_QUOTES); } }
    $admin = (new ReflectionClass('FluxFilesAdmin'))->newInstanceWithoutConstructor();
    assertEqual(['read', 'write', 'audit'], $admin->sanitizePerms(['read', 'write', 'audit', 'root']), 'audit survives the sanitizer, junk does not');
    $keep = $GLOBALS['WP_OPTIONS']['fluxfiles_default_perms'] ?? null;
    $GLOBALS['WP_OPTIONS']['fluxfiles_default_perms'] = ['read', 'audit'];
    ob_start();
    try { $admin->renderPermsField(); } finally { $html = (string) ob_get_clean(); }
    assertTrue(strpos($html, 'value="audit" checked') !== false, 'an "Audit" checkbox is rendered (and reflects the option)');

    $keepUser = $GLOBALS['WP_OPTIONS']['_test_user_id'] ?? null;
    $keepCaps = $GLOBALS['WP_CAPS'];
    try {
        $GLOBALS['WP_OPTIONS']['_test_user_id'] = 1;
        $GLOBALS['WP_CAPS'] = ['manage_options' => true, 'upload_files' => true, 'read' => true, 'unfiltered_html' => true];
        $GLOBALS['WP_OPTIONS']['fluxfiles_default_perms'] = ['read', 'write', 'delete', 'audit'];
        $p = \FluxFiles\JwtCompat::decode(FluxFilesPlugin::tokenForCurrentUser(), $secret);
        assertTrue(in_array('audit', $p->perms, true), 'an Administrator gets audit once it is ticked');
        $GLOBALS['WP_OPTIONS']['fluxfiles_default_perms'] = ['read', 'write', 'delete'];
        $p = \FluxFiles\JwtCompat::decode(FluxFilesPlugin::tokenForCurrentUser(), $secret);
        assertTrue(!in_array('audit', $p->perms, true), 'and not when it is unticked (the option stays the ceiling)');
        $GLOBALS['WP_CAPS'] = ['upload_files' => true, 'read' => true];
        $GLOBALS['WP_OPTIONS']['fluxfiles_default_perms'] = ['read', 'write', 'delete', 'audit'];
        $p = \FluxFiles\JwtCompat::decode(FluxFilesPlugin::tokenForCurrentUser(), $secret);
        assertTrue(!in_array('audit', $p->perms, true), 'an Author never gets audit, ticked or not (role still caps)');
    } finally {
        $GLOBALS['WP_OPTIONS']['_test_user_id'] = $keepUser;
        $GLOBALS['WP_CAPS'] = $keepCaps;
        $GLOBALS['WP_OPTIONS']['fluxfiles_default_perms'] = $keep;
    }
});

test('settings: the stored secrets are never echoed into the page; a blank save keeps them', function () {
    require_once __DIR__ . '/../includes/FluxFilesAdmin.php';
    foreach (['esc_attr' => 'htmlspecialchars((string) $v, ENT_QUOTES)', 'esc_html' => 'htmlspecialchars((string) $v, ENT_QUOTES)'] as $fn => $body) {
        if (!function_exists($fn)) { eval("function {$fn}(\$v) { return {$body}; }"); }
    }
    if (!function_exists('esc_url')) { function esc_url($u) { return $u; } }
    if (!function_exists('admin_url')) { function admin_url($p = '') { return 'http://wp.test/wp-admin/' . $p; } }
    if (!function_exists('add_settings_section')) { function add_settings_section(...$a) {} }
    if (!function_exists('add_settings_error')) { function add_settings_error($setting, $code, $msg, $type = 'error') { $GLOBALS['WP_SETTINGS_ERRORS'][] = [$setting, $code]; } }
    if (!function_exists('add_settings_field')) { function add_settings_field($id, $title, $cb, ...$a) { $GLOBALS['WP_FIELDS'][$id] = $cb; } }
    if (!function_exists('register_setting')) { function register_setting($g, $name, $args = []) { $GLOBALS['WP_SETTINGS'][$name] = $args; } }
    $GLOBALS['WP_FIELDS'] = []; $GLOBALS['WP_SETTINGS'] = [];
    $keep = [$GLOBALS['WP_OPTIONS']['fluxfiles_s3_secret'] ?? null, $GLOBALS['WP_OPTIONS']['fluxfiles_r2_secret'] ?? null, $_POST];
    $jwt = (string) $GLOBALS['WP_OPTIONS']['fluxfiles_secret'];
    try {
        $GLOBALS['WP_OPTIONS']['fluxfiles_s3_secret'] = 'S3-SECRET-VALUE-XYZ';
        $GLOBALS['WP_OPTIONS']['fluxfiles_r2_secret'] = 'R2-SECRET-VALUE-XYZ';
        $admin = (new ReflectionClass('FluxFilesAdmin'))->newInstanceWithoutConstructor();
        $admin->registerSettings();
        $render = static function (string $id): string { ob_start(); try { ($GLOBALS['WP_FIELDS'][$id])(); } catch (\Throwable $e) { echo 'EXC: ' . $e->getMessage(); } finally { return (string) ob_get_clean(); } };
        $html = $render('fluxfiles_secret');
        assertTrue(strpos($html, $jwt) === false, 'the JWT secret is not in the HTML');
        assertTrue(preg_match('/<input[^>]*type="password"[^>]*value=""/', $html) === 1, 'empty password input');
        assertTrue(strpos($html, 'fluxfiles-secret-eye') !== false && strpos($html, 'aria-pressed="false"') !== false, 'a show/hide toggle (reveals only what is typed)');
        assertTrue(strpos($html, 'fluxfiles-secret-gen') !== false && strpos($html, 'minlength="32"') !== false, 'the JWT secret has a Generate button and a 32-char minimum');
        assertTrue(strpos($html, 'invalidates') !== false, 'the hint warns what changing it does');
        assertTrue(strpos($html, substr($jwt, -4)) !== false, 'only the last 4 characters are hinted');
        foreach (['fluxfiles_s3_secret' => 'S3-SECRET-VALUE-XYZ', 'fluxfiles_r2_secret' => 'R2-SECRET-VALUE-XYZ'] as $id => $val) {
            $html = $render($id);
            assertTrue(strpos($html, $val) === false && strpos($html, 'XYZ') === false, "{$id} not echoed");
            assertTrue(strpos($html, $id . '_clear') !== false, "{$id} can be removed explicitly");
        }
        // Sanitizers: blank keeps, a value replaces, the JWT secret can never be blanked.
        $san = static fn (string $o, $v) => ($GLOBALS['WP_SETTINGS'][$o]['sanitize_callback'])($v);
        $_POST = [];
        assertEqual($jwt, $san('fluxfiles_secret', ''), 'blank keeps the JWT secret');
        assertEqual($jwt, $san('fluxfiles_secret', '   '), 'whitespace keeps it too');
        assertEqual('a-brand-new-secret-0123456789abcdef', $san('fluxfiles_secret', ' a-brand-new-secret-0123456789abcdef '), 'a typed value replaces it');
        assertEqual('pa%41ss<x>word-0123456789abcdefghijklm', $san('fluxfiles_secret', 'pa%41ss<x>word-0123456789abcdefghijklm'), 'a secret is trimmed only, never mangled');
        $GLOBALS['WP_SETTINGS_ERRORS'] = [];
        assertEqual($jwt, $san('fluxfiles_secret', 'too-short'), 'a secret under 32 characters is refused, the stored one kept');
        assertEqual([['fluxfiles_secret', 'fluxfiles_secret_short']], $GLOBALS['WP_SETTINGS_ERRORS'], 'with a settings error');
        $_POST = ['fluxfiles_secret_clear' => '1'];
        assertEqual($jwt, $san('fluxfiles_secret', ''), 'the JWT secret has no clear switch');
        assertEqual('S3-SECRET-VALUE-XYZ', $san('fluxfiles_s3_secret', ''), 'blank keeps the S3 secret');
        $_POST = ['fluxfiles_s3_secret_clear' => '1'];
        assertEqual('S3-SECRET-VALUE-XYZ', $san('fluxfiles_s3_secret', ''), 'a clear flag without the settings nonce is ignored');
        $_POST = ['fluxfiles_s3_secret_clear' => '1', '_wpnonce' => 'nonce-wrong'];
        assertEqual('S3-SECRET-VALUE-XYZ', $san('fluxfiles_s3_secret', ''), 'a clear flag with a bad nonce is ignored');
        $_POST = ['fluxfiles_s3_secret_clear' => '1', '_wpnonce' => 'nonce-fluxfiles-options'];
        assertEqual('', $san('fluxfiles_s3_secret', ''), 'the clear checkbox removes it');
        // The private-local switch is a real setting now (README/nginx notice point at it).
        assertTrue(isset($GLOBALS['WP_SETTINGS']['fluxfiles_local_private'], $GLOBALS['WP_FIELDS']['fluxfiles_local_private']), 'private local storage is registered with a field');
        assertEqual('1', $san('fluxfiles_local_private', '1'));
        assertEqual('0', $san('fluxfiles_local_private', 'yes'), 'anything but 1 is off');
        $html = $render('fluxfiles_local_private');
        assertTrue(strpos($html, 'name="fluxfiles_local_private"') !== false && strpos($html, 'type="checkbox"') !== false, 'checkbox rendered');
        // Unconfigured site: the admin sees where to fix it; others see nothing.
        $GLOBALS['WP_OPTIONS']['fluxfiles_secret'] = '';
        $keepCaps = $GLOBALS['WP_CAPS'];
        $GLOBALS['WP_CAPS'] = ['manage_options' => true];
        $keepPage = $GLOBALS['pagenow'] ?? null;
        $GLOBALS['pagenow'] = 'index.php';
        ob_start(); $admin->renderUnconfiguredNotice(); assertEqual('', (string) ob_get_clean(), 'not shown on the dashboard');
        $GLOBALS['pagenow'] = 'plugins.php';
        ob_start(); $admin->renderUnconfiguredNotice(); $n = (string) ob_get_clean();
        $GLOBALS['pagenow'] = $keepPage;
        assertTrue(strpos($n, 'page=fluxfiles') !== false && strpos($n, 'is-dismissible') !== false, 'admin notice links to the settings page and is dismissible');
        $GLOBALS['WP_CAPS'] = ['upload_files' => true];
        ob_start(); $admin->renderUnconfiguredNotice(); assertEqual('', (string) ob_get_clean(), 'not shown to non-admins');
        $GLOBALS['WP_CAPS'] = $keepCaps;
    } finally {
        $GLOBALS['WP_OPTIONS']['fluxfiles_secret'] = $jwt;
        [$GLOBALS['WP_OPTIONS']['fluxfiles_s3_secret'], $GLOBALS['WP_OPTIONS']['fluxfiles_r2_secret'], $_POST] = $keep;
    }
});

test('SFTP + AI settings: registered, secrets write-only, sanitizers validate, uninstall covers them', function () {
    require_once __DIR__ . '/../includes/FluxFilesAdmin.php';
    $opts = ['sftp_host', 'sftp_port', 'sftp_username', 'sftp_password', 'sftp_private_key', 'sftp_private_key_passphrase', 'sftp_root', 'sftp_host_fingerprint', 'sftp_require_host_key', 'sftp_strict_algorithms', 'ai_provider', 'ai_api_key', 'ai_model', 'ai_base_url', 'ai_auto_tag'];
    if (!function_exists('wp_kses_post')) { function wp_kses_post($s) { return $s; } }
    if (!function_exists('selected')) { function selected($a, $b, $echo = true) { return (string) $a === (string) $b ? ' selected="selected"' : ''; } }
    $keepOpts = $GLOBALS['WP_OPTIONS']; $keepPost = $_POST;
    $GLOBALS['WP_FIELDS'] = []; $GLOBALS['WP_SETTINGS'] = []; $GLOBALS['WP_SETTINGS_ERRORS'] = [];
    try {
        $GLOBALS['WP_OPTIONS']['fluxfiles_sftp_password'] = 'SFTP-PW-XYZ';
        $GLOBALS['WP_OPTIONS']['fluxfiles_sftp_private_key'] = "-----BEGIN OPENSSH PRIVATE KEY-----\nKEYBODY-XYZ\n-----END OPENSSH PRIVATE KEY-----";
        $GLOBALS['WP_OPTIONS']['fluxfiles_sftp_private_key_passphrase'] = 'PASSPHRASE-XYZ';
        $GLOBALS['WP_OPTIONS']['fluxfiles_ai_api_key'] = 'AI-KEY-XYZ';
        $admin = (new ReflectionClass('FluxFilesAdmin'))->newInstanceWithoutConstructor();
        $admin->registerSettings();
        $render = static function (string $id): string { ob_start(); try { ($GLOBALS['WP_FIELDS'][$id])(); } catch (\Throwable $e) { echo 'EXC: ' . $e->getMessage(); } finally { return (string) ob_get_clean(); } };
        $san = static fn (string $o, $v) => ($GLOBALS['WP_SETTINGS'][$o]['sanitize_callback'])($v);

        $uninstall = (string) file_get_contents(__DIR__ . '/../uninstall.php');
        foreach ($opts as $o) {
            assertTrue(isset($GLOBALS['WP_SETTINGS']['fluxfiles_' . $o], $GLOBALS['WP_FIELDS']['fluxfiles_' . $o]), "{$o} is registered with a field");
            assertTrue(strpos($uninstall, "'fluxfiles_{$o}'") !== false, "{$o} is removed on uninstall");
            $html = $render('fluxfiles_' . $o);
            assertTrue(strpos($html, 'EXC:') === false, "{$o} renders: {$html}");
        }
        // Secrets never reach the page; each can be removed explicitly.
        foreach (['sftp_password' => 'SFTP-PW-XYZ', 'sftp_private_key' => 'KEYBODY-XYZ', 'sftp_private_key_passphrase' => 'PASSPHRASE-XYZ', 'ai_api_key' => 'AI-KEY-XYZ'] as $o => $val) {
            $html = $render('fluxfiles_' . $o);
            assertTrue(strpos($html, 'XYZ') === false, "{$o} is not echoed");
            assertTrue(strpos($html, 'fluxfiles_' . $o . '_clear') !== false, "{$o} can be removed explicitly");
            $_POST = [];
            assertEqual($GLOBALS['WP_OPTIONS']['fluxfiles_' . $o], $san('fluxfiles_' . $o, ''), "blank keeps {$o}");
            $_POST = ['fluxfiles_' . $o . '_clear' => '1', '_wpnonce' => 'nonce-fluxfiles-options'];
            assertEqual('', $san('fluxfiles_' . $o, ''), "the clear box removes {$o}");
        }
        $_POST = [];
        $pem = "-----BEGIN OPENSSH PRIVATE KEY-----\r\nNEW\r\n-----END OPENSSH PRIVATE KEY-----\r\n";
        assertEqual("-----BEGIN OPENSSH PRIVATE KEY-----\nNEW\n-----END OPENSSH PRIVATE KEY-----", $san('fluxfiles_sftp_private_key', $pem), 'a pasted key has its line endings normalised');
        $GLOBALS['WP_SETTINGS_ERRORS'] = [];
        assertEqual($GLOBALS['WP_OPTIONS']['fluxfiles_sftp_private_key'], $san('fluxfiles_sftp_private_key', 'not a key'), 'garbage keeps the stored key');
        assertEqual([['fluxfiles_sftp_private_key', 'fluxfiles_sftp_private_key_format']], $GLOBALS['WP_SETTINGS_ERRORS'], 'with an error');
        // The stored values drive the disk, but blank fields/other options stay out of the HTML.
        $GLOBALS['WP_OPTIONS']['fluxfiles_sftp_host'] = 'sftp.example.com';
        assertTrue(strpos($render('fluxfiles_sftp_host'), 'value="sftp.example.com"') !== false, 'the host is shown (not a secret)');

        // Port / root.
        assertEqual(22, $san('fluxfiles_sftp_port', ''), 'blank port -> 22');
        assertEqual(22, $san('fluxfiles_sftp_port', '70000'), 'out-of-range port -> 22');
        assertEqual(2222, $san('fluxfiles_sftp_port', '2222'), 'valid port kept');
        assertEqual('/', $san('fluxfiles_sftp_root', ''), 'blank root -> /');
        assertEqual('/var/www', $san('fluxfiles_sftp_root', 'var/www'), 'root is made absolute');

        // Host: SSRF-checked against the submitted port; refusal keeps the stored host.
        $GLOBALS['WP_SETTINGS_ERRORS'] = [];
        \FluxFiles\SsrfGuard::setAllowHosts('');
        $_POST = ['fluxfiles_sftp_port' => '22', '_wpnonce' => 'nonce-fluxfiles-options'];
        assertEqual('93.184.216.34', $san('fluxfiles_sftp_host', ' 93.184.216.34 '), 'a public address is accepted');
        assertEqual('sftp.example.com', $san('fluxfiles_sftp_host', '10.0.0.5'), 'a private address is refused, stored host kept');
        assertEqual('sftp.example.com', $san('fluxfiles_sftp_host', 'localhost'), 'localhost is refused');
        assertEqual('sftp.example.com', $san('fluxfiles_sftp_host', 'sftp://93.184.216.34/x'), 'a URL is refused');
        assertEqual(3, count($GLOBALS['WP_SETTINGS_ERRORS']), 'each refusal is reported');
        assertEqual('fluxfiles_sftp_host_refused', $GLOBALS['WP_SETTINGS_ERRORS'][0][1]);
        \FluxFiles\SsrfGuard::setAllowHosts('10.0.0.5');
        assertEqual('10.0.0.5', $san('fluxfiles_sftp_host', '10.0.0.5'), 'FLUXFILES_SSRF_ALLOW_HOSTS lets a private host through');
        \FluxFiles\SsrfGuard::setAllowHosts('10.0.0.5:2222');
        $_POST = ['fluxfiles_sftp_port' => '22', '_wpnonce' => 'nonce-fluxfiles-options'];
        assertEqual('sftp.example.com', $san('fluxfiles_sftp_host', '10.0.0.5'), 'a host:port allow entry is port-specific');
        $_POST = ['fluxfiles_sftp_port' => '2222', '_wpnonce' => 'nonce-fluxfiles-options'];
        assertEqual('10.0.0.5', $san('fluxfiles_sftp_host', '10.0.0.5'), 'the submitted port is the one checked');
        \FluxFiles\SsrfGuard::setAllowHosts('');
        assertEqual('', $san('fluxfiles_sftp_host', ''), 'blank host disables the disk');

        // Fingerprint pinning.
        $GLOBALS['WP_SETTINGS_ERRORS'] = []; $_POST = [];
        assertEqual('aa:bb:0c,01:02:03', $san('fluxfiles_sftp_host_fingerprint', 'MD5:aa:bb:0c, 01:02:03'), 'colon-hex list is normalised');
        $GLOBALS['WP_OPTIONS']['fluxfiles_sftp_host_fingerprint'] = 'de:ad:be:ef';
        assertEqual('de:ad:be:ef', $san('fluxfiles_sftp_host_fingerprint', 'SHA256:abcd'), 'a malformed fingerprint keeps the stored one');
        assertEqual('fluxfiles_sftp_host_fingerprint_format', $GLOBALS['WP_SETTINGS_ERRORS'][0][1]);
        $GLOBALS['WP_SETTINGS_ERRORS'] = [];
        $_POST = ['fluxfiles_sftp_host_fingerprint' => '', '_wpnonce' => 'nonce-fluxfiles-options'];
        assertEqual('1', $san('fluxfiles_sftp_require_host_key', '1'), 'require host key can be switched on');
        assertEqual('fluxfiles_sftp_require_host_key_nofp', $GLOBALS['WP_SETTINGS_ERRORS'][0][1] ?? '', 'but warns when no fingerprint is set');
        $GLOBALS['WP_SETTINGS_ERRORS'] = [];
        $_POST = ['fluxfiles_sftp_host_fingerprint' => 'aa:bb', '_wpnonce' => 'nonce-fluxfiles-options'];
        assertEqual('1', $san('fluxfiles_sftp_require_host_key', '1'));
        assertEqual([], $GLOBALS['WP_SETTINGS_ERRORS'], 'no warning with a fingerprint');
        assertEqual('0', $san('fluxfiles_sftp_require_host_key', 'yes'), 'anything but 1 is off');
        assertEqual('1', $san('fluxfiles_sftp_strict_algorithms', '1'));

        // AI: provider limited to AiTagger's, base URL SSRF-checked, key write-only.
        $options = $render('fluxfiles_ai_provider');
        foreach (['anthropic', 'openai', 'gemini', 'openrouter', 'groq', 'mistral', 'xai', 'ollama', 'compatible'] as $prov) {
            assertTrue(in_array($prov, \FluxFiles\AiTagger::supportedProviders(), true), "{$prov} is a real AiTagger provider");
            assertTrue(strpos($options, 'value="' . $prov . '"') !== false, "{$prov} is offered");
        }
        assertEqual('openai', $san('fluxfiles_ai_provider', ' OpenAI '), 'provider is normalised');
        assertEqual('claude', $san('fluxfiles_ai_provider', 'claude'), 'an AiTagger alias stays valid');
        assertEqual('', $san('fluxfiles_ai_provider', 'skynet'), 'an unknown provider is dropped');
        $GLOBALS['WP_SETTINGS_ERRORS'] = [];
        $GLOBALS['WP_OPTIONS']['fluxfiles_ai_base_url'] = 'https://old.example.com/v1';
        assertEqual('https://93.184.216.34/v1', $san('fluxfiles_ai_base_url', 'https://93.184.216.34/v1'), 'a public base URL is accepted');
        assertEqual('https://old.example.com/v1', $san('fluxfiles_ai_base_url', 'http://169.254.169.254/latest'), 'a metadata address is refused, stored URL kept');
        assertEqual('https://old.example.com/v1', $san('fluxfiles_ai_base_url', 'http://localhost:11434/v1'), 'localhost is refused without an allow-list entry');
        assertEqual(['fluxfiles_ai_base_url_blocked', 'fluxfiles_ai_base_url_blocked'], array_column($GLOBALS['WP_SETTINGS_ERRORS'], 1), 'with errors');
        \FluxFiles\SsrfGuard::setAllowHosts('localhost:11434');
        assertEqual('http://localhost:11434/v1', $san('fluxfiles_ai_base_url', 'http://localhost:11434/v1'), 'an allow-listed local Ollama works');
        \FluxFiles\SsrfGuard::setAllowHosts('');
        assertEqual('', $san('fluxfiles_ai_base_url', ''), 'blank base URL = provider default');
        assertEqual('1', $san('fluxfiles_ai_auto_tag', '1'));
        assertEqual('0', $san('fluxfiles_ai_auto_tag', 'on'), 'anything but 1 is off');
    } finally {
        $GLOBALS['WP_OPTIONS'] = $keepOpts; $_POST = $keepPost;
        \FluxFiles\SsrfGuard::setAllowHosts('');
    }
});

test('diskConfigs + enabledDisks + status: sftp', function () {
    require_once __DIR__ . '/../includes/FluxFilesAdmin.php';
    $keep = $GLOBALS['WP_OPTIONS'];
    try {
        assertTrue(!isset(FluxFilesPlugin::diskConfigs()['sftp']), 'no sftp disk without a host');
        $GLOBALS['WP_OPTIONS']['fluxfiles_sftp_host'] = 'sftp.example.com';
        $GLOBALS['WP_OPTIONS']['fluxfiles_sftp_username'] = 'deploy';
        $GLOBALS['WP_OPTIONS']['fluxfiles_sftp_password'] = 'pw';
        $d = FluxFilesPlugin::diskConfigs()['sftp'] ?? [];
        assertEqual('sftp', $d['driver'] ?? '', 'sftp driver');
        assertEqual(22, $d['port'] ?? 0, 'port defaults to 22');
        assertEqual('/', $d['root'] ?? '', 'root defaults to /');
        assertEqual('deploy', $d['username'] ?? '');
        assertEqual(false, $d['require_host_key'] ?? null, 'host-key requirement is off by default');
        assertEqual(false, $d['strict_algorithms'] ?? null);
        $GLOBALS['WP_OPTIONS'] += ['fluxfiles_sftp_port' => 2222, 'fluxfiles_sftp_root' => '/srv', 'fluxfiles_sftp_host_fingerprint' => 'aa:bb', 'fluxfiles_sftp_require_host_key' => '1', 'fluxfiles_sftp_strict_algorithms' => '1', 'fluxfiles_sftp_private_key' => 'PEM', 'fluxfiles_sftp_private_key_passphrase' => 'pp'];
        $d = FluxFilesPlugin::diskConfigs()['sftp'];
        assertEqual([2222, '/srv', 'aa:bb', true, true, 'PEM', 'pp'], [$d['port'], $d['root'], $d['host_fingerprint'], $d['require_host_key'], $d['strict_algorithms'], $d['private_key'], $d['private_key_passphrase']], 'every setting reaches the disk config');
        // enabledDisks keeps sftp (and still drops junk).
        $GLOBALS['WP_OPTIONS']['fluxfiles_disks'] = ['local', 'sftp', 'ftp'];
        assertEqual(['local', 'sftp'], FluxFilesPlugin::enabledDisks(), 'sftp is an enabled disk');
        $admin = (new ReflectionClass('FluxFilesAdmin'))->newInstanceWithoutConstructor();
        assertEqual(['local', 'sftp'], $admin->sanitizeDisks(['local', 'sftp', 'ftp']), 'the Access checkboxes accept sftp');
        ob_start(); $admin->renderDisksField(); $html = (string) ob_get_clean();
        assertTrue(strpos($html, 'value="sftp"') !== false, 'an SFTP checkbox is rendered');
        assertTrue(strpos($html, 'no bucket or host') === false, 'a configured SFTP disk is not flagged');
        $GLOBALS['WP_OPTIONS']['fluxfiles_sftp_host'] = '';
        ob_start(); $admin->renderDisksField(); $html = (string) ob_get_clean();
        assertTrue(strpos($html, 'SFTP is enabled but has no bucket or host') !== false, 'an enabled SFTP disk without a host is flagged');
        assertTrue(!FluxFilesAdmin::diskIsConfigured('sftp') && FluxFilesAdmin::diskIsConfigured('local'), 'diskIsConfigured follows the host');
        // Token: chmod stays forced off even with an SFTP disk enabled.
        $GLOBALS['WP_OPTIONS']['fluxfiles_sftp_host'] = 'sftp.example.com';
        $payload = (array) \FluxFiles\JwtCompat::decode(FluxFilesPlugin::generateToken(1), $GLOBALS['WP_OPTIONS']['fluxfiles_secret']);
        assertTrue(($payload['allow_chmod'] ?? null) === false, 'allow_chmod is still false');
        assertTrue(in_array('sftp', (array) ($payload['disks'] ?? []), true), 'the token carries the sftp disk');
    } finally {
        $GLOBALS['WP_OPTIONS'] = $keep;
    }
});

test('Media > FluxFiles page: stable slug, upload_files, URL helper, same embed as the shortcode', function () {
    require_once __DIR__ . '/../includes/FluxFilesAdmin.php';
    if (!function_exists('add_media_page')) { function add_media_page(...$a) { $GLOBALS['WP_MEDIA_PAGE'] = $a; return 'media_page_' . $a[3]; } }
    if (!function_exists('admin_url')) { function admin_url($p = '') { return 'http://wp.test/wp-admin/' . $p; } }
    $admin = (new ReflectionClass('FluxFilesAdmin'))->newInstanceWithoutConstructor();
    $admin->addManagerPage();
    $a = $GLOBALS['WP_MEDIA_PAGE'];
    assertEqual('fluxfiles-manager', $a[3], 'slug');
    assertEqual('upload_files', $a[2], 'capability');
    assertTrue($a[3] !== 'fluxfiles', 'not the settings slug (parent lookup collision)');
    assertEqual('http://wp.test/wp-admin/upload.php?page=fluxfiles-manager', FluxFilesPlugin::managerUrl(), 'managerUrl()');
    $src = (string) file_get_contents(__DIR__ . '/../includes/FluxFilesAdmin.php');
    assertTrue(strpos($src, "do_shortcode('[fluxfiles mode=\"browser\"") !== false, 'the page renders the shortcode (one-embed guard included)');
});

test('AI auto-tag setting becomes the ai_auto_tag claim unless a token overrides it', function () {
    $keep = $GLOBALS['WP_OPTIONS'];
    $claim = static function (array $o = []): ?bool {
        $p = (array) \FluxFiles\JwtCompat::decode(FluxFilesPlugin::generateToken(1, $o), $GLOBALS['WP_OPTIONS']['fluxfiles_secret']);
        return array_key_exists('ai_auto_tag', $p) ? (bool) $p['ai_auto_tag'] : null;
    };
    try {
        assertEqual(null, $claim(), 'unset by default (inherits the server default)');
        $GLOBALS['WP_OPTIONS']['fluxfiles_ai_auto_tag'] = '1';
        assertEqual(true, $claim(), 'the setting turns it on');
        assertEqual(false, $claim(['ai_auto_tag' => false]), 'an explicit override wins');
    } finally {
        $GLOBALS['WP_OPTIONS'] = $keep;
    }
});

test('private local storage keeps the nginx warning (it only stops plain URLs; the server must still deny the folder)', function () {
    require_once __DIR__ . '/../includes/FluxFilesAdmin.php';
    $keep = [$_SERVER['SERVER_SOFTWARE'] ?? null, $GLOBALS['pagenow'] ?? null, $GLOBALS['WP_OPTIONS']['fluxfiles_local_private'] ?? null];
    try {
        $GLOBALS['WP_OPTIONS']['fluxfiles_disks'] = ['local'];
        $_SERVER['SERVER_SOFTWARE'] = 'nginx/1.25.3';
        $GLOBALS["is_nginx"] = true;
        $GLOBALS['pagenow'] = 'plugins.php';
        $GLOBALS['WP_OPTIONS']['fluxfiles_local_private'] = '1';
        $admin = (new ReflectionClass('FluxFilesAdmin'))->newInstanceWithoutConstructor();
        ob_start(); $admin->renderNginxStorageNotice(); $out = (string) ob_get_clean();
        assertTrue(strpos($out, 'deny all;') !== false && strpos($out, 'allow all') === false, 'a plain deny rule is shown');
        assertTrue(strpos($out, '/wp-content/uploads/fluxfiles/') !== false && strpos($out, '_fluxfiles/') !== false, 'names the folder and the bookkeeping');
    } finally {
        [$_SERVER['SERVER_SOFTWARE'], $GLOBALS['pagenow'], $GLOBALS['WP_OPTIONS']['fluxfiles_local_private']] = $keep; $GLOBALS["is_nginx"] = false;
    }
});

test('multisite + private local storage: the nginx deny rule names only THIS site\'s folder', function () {
    require_once __DIR__ . '/../includes/FluxFilesAdmin.php';
    $keep = [$_SERVER['SERVER_SOFTWARE'] ?? null, $GLOBALS['pagenow'] ?? null, $GLOBALS['WP_OPTIONS']['fluxfiles_local_private'] ?? null, $GLOBALS['WP_MULTISITE'] ?? null];
    try {
        $GLOBALS['WP_OPTIONS']['fluxfiles_disks'] = ['local'];
        $_SERVER['SERVER_SOFTWARE'] = 'nginx/1.25.3';
        $GLOBALS["is_nginx"] = true;
        $GLOBALS['pagenow'] = 'plugins.php';
        $GLOBALS['WP_OPTIONS']['fluxfiles_local_private'] = '1';
        $GLOBALS['WP_MULTISITE'] = true;
        if (!function_exists('get_current_blog_id')) { function get_current_blog_id() { return 4; } }
        $admin = (new ReflectionClass('FluxFilesAdmin'))->newInstanceWithoutConstructor();
        ob_start(); $admin->renderNginxStorageNotice(); $out = (string) ob_get_clean();
        assertTrue(preg_match('#location \^~ /wp-content/uploads/fluxfiles/sites/\d+/ \{#', $out) === 1, 'per-site path: ' . substr($out, 0, 600));
        assertTrue(strpos($out, 'location ^~ /wp-content/uploads/fluxfiles/ {') === false, 'never the network-wide folder');
    } finally {
        [$_SERVER['SERVER_SOFTWARE'], $GLOBALS['pagenow'], $GLOBALS['WP_OPTIONS']['fluxfiles_local_private'], $GLOBALS['WP_MULTISITE']] = $keep; $GLOBALS["is_nginx"] = false;
    }
});

test('nginx notice: loads with the warning + a background check; a verified result hides it', function () {
    require_once __DIR__ . '/../includes/FluxFilesAdmin.php';
    $keep = [$_SERVER['SERVER_SOFTWARE'] ?? null, $GLOBALS['pagenow'] ?? null, $GLOBALS['WP_OPTIONS']['fluxfiles_local_private'] ?? null, $GLOBALS['WP_TRANSIENTS'] ?? []];
    try {
        $GLOBALS['WP_OPTIONS']['fluxfiles_disks'] = ['local'];
        $GLOBALS['WP_OPTIONS']['fluxfiles_local_private'] = '';
        $_SERVER['SERVER_SOFTWARE'] = 'nginx/1.25.3';
        $GLOBALS["is_nginx"] = true;
        $GLOBALS['pagenow'] = 'plugins.php';
        $GLOBALS['WP_TRANSIENTS'] = [];
        $admin = (new ReflectionClass('FluxFilesAdmin'))->newInstanceWithoutConstructor();
        ob_start(); $admin->renderNginxStorageNotice(); $out = (string) ob_get_clean();
        assertTrue(strpos($out, 'id="fluxfiles-nginx-notice"') !== false && isset($GLOBALS['WP_ENQUEUED']['fluxfiles-nginx-notice']) && ($GLOBALS['WP_LOCALIZED']['fluxfiles-nginx-notice'][1]['nonce'] ?? '') !== '', 'warning renders at once and enqueues the background probe script with its nonce');
        // A previous successful check (cached) → no warning on plugins.php.
        $r = FluxFilesAdmin::probeNginxProtection('/wp-content/uploads/fluxfiles/uploads/', 'http://wp.test/wp-content/uploads/fluxfiles', '/wp-content/uploads/fluxfiles/uploads/', false, true);
        add_filter('fluxfiles_nginx_probe', function () { return ['state' => 'ok', 'missing' => []]; }, 10, 3);
        $r = FluxFilesAdmin::probeNginxProtection('/wp-content/uploads/fluxfiles/uploads/', 'http://wp.test/wp-content/uploads/fluxfiles', '/wp-content/uploads/fluxfiles/uploads/', false, true);
        assertEqual('ok', $r['state'], 'verified when the server denies every probe');
        ob_start(); $admin->renderNginxStorageNotice(); $out = (string) ob_get_clean();
        assertEqual('', $out, 'a verified setup shows nothing on plugins.php');
        $GLOBALS['pagenow'] = 'options-general.php'; $_GET['page'] = 'fluxfiles';
        ob_start(); $admin->renderNginxStorageNotice(); $out = (string) ob_get_clean();
        assertEqual('', $out, 'no notice on the settings page either (its status header shows the verified state)');
        $chip = array_values(array_filter(FluxFilesAdmin::statusSummary(), static function ($s) { return ($s['id'] ?? '') === 'ff-status-nginx'; }));
        assertTrue($chip && $chip[0]['state'] === 'ok', 'the status header reports nginx as verified');
    } finally {
        [$_SERVER['SERVER_SOFTWARE'], $GLOBALS['pagenow'], $GLOBALS['WP_OPTIONS']['fluxfiles_local_private'], $GLOBALS['WP_TRANSIENTS']] = $keep; $GLOBALS["is_nginx"] = false;
        unset($_GET['page']);
    }
});

test('every picker host uses the user\'s language (determine_locale), not the site\'s', function () {
    $dir = __DIR__ . '/../';
    foreach (['includes/FluxFilesBlock.php', 'includes/FluxFilesMediaButton.php', 'includes/FluxFilesMediaIntegration.php', 'includes/FluxFilesShortcode.php'] as $f) {
        $src = (string) file_get_contents($dir . $f);
        assertTrue(strpos($src, 'get_locale(') === false, "{$f} does not read the site locale");
        assertTrue(strpos($src, 'FluxFilesPlugin::uiLocale()') !== false, "{$f} uses uiLocale()");
    }
    $GLOBALS['__fx_locale'] = 'en_US';
    if (!function_exists('determine_locale')) { eval('function determine_locale() { return $GLOBALS["__fx_locale"]; }'); }
    assertEqual('en', FluxFilesPlugin::uiLocale(), 'profile language wins');
    $GLOBALS['__fx_locale'] = 'vi';
    assertEqual('vi', FluxFilesPlugin::uiLocale());
});

test('every picker host hands the enabled disks to the UI (else only LOCAL is offered)', function () {
    $dir = __DIR__ . '/../';
    foreach (['includes/FluxFilesBlock.php', 'includes/FluxFilesMediaButton.php', 'includes/FluxFilesMediaIntegration.php', 'includes/FluxFilesShortcode.php'] as $f) {
        $src = (string) file_get_contents($dir . $f);
        assertTrue(strpos($src, "'disks'") !== false && strpos($src, 'enabledDisks()') !== false, "{$f} passes disks");
    }
    foreach (['assets/block.js', 'assets/media-integration.js'] as $f) {
        assertTrue(strpos((string) file_get_contents($dir . $f), 'disks: cfg.disks') !== false, "{$f} forwards disks to FluxFiles.open");
    }
    $keep = $GLOBALS['WP_OPTIONS']['fluxfiles_disks'] ?? null;
    try {
        $GLOBALS['WP_OPTIONS']['fluxfiles_disks'] = ['s3', 'bogus', 'local'];
        assertEqual(['s3', 'local'], FluxFilesPlugin::enabledDisks(), 'order kept, unknown dropped');
        $GLOBALS['WP_OPTIONS']['fluxfiles_disks'] = [];
        assertEqual(['local'], FluxFilesPlugin::enabledDisks(), 'never empty');
    } finally {
        $GLOBALS['WP_OPTIONS']['fluxfiles_disks'] = $keep;
    }
});

test('Plugin Check: the settings template enqueues, never prints a <script> tag (WordPress.WP.EnqueuedResources)', function () {
    $tpl = (string) file_get_contents(__DIR__ . '/../templates/settings.php');
    assertTrue(stripos($tpl, '<script') === false, 'templates/settings.php must not contain a literal <script> tag, not even in a code sample');
    assertTrue(strpos($tpl, 'wp_add_inline_script') !== false, 'the theme sample shows the enqueue way');
});

test('Plugin Check: every register_rest_route call carries a literal permission_callback in its own args', function () {
    // The scanner reads each call's own argument list, so a callback hidden in a shared
    // array (array_merge($readArgs, ...)) is flagged as missing.
    $files = array_merge(glob(__DIR__ . '/../includes/*.php') ?: [], [__DIR__ . '/../fluxfiles.php']);
    $calls = 0;
    foreach ($files as $file) {
        $src = (string) file_get_contents($file);
        $off = 0;
        while (($at = strpos($src, 'register_rest_route(', $off)) !== false) {
            $off = $at + 20;
            // The preceding text decides whether this is a call (not a comment/definition).
            if (preg_match('/(function\s+|\*\s*|\/\/\s*)$/', substr($src, max(0, $at - 12), 12)) === 1) {
                continue;
            }
            $depth = 1; $i = $off; $len = strlen($src); $q = '';
            for (; $i < $len && $depth > 0; $i++) {
                $c = $src[$i];
                if ($q !== '') { if ($c === '\\') { $i++; } elseif ($c === $q) { $q = ''; } continue; }
                if ($c === "'" || $c === '"') { $q = $c; } elseif ($c === '(') { $depth++; } elseif ($c === ')') { $depth--; }
            }
            $call = substr($src, $at, $i - $at);
            $calls++;
            $where = basename($file) . ':' . (substr_count(substr($src, 0, $at), "\n") + 1);
            assertTrue(strpos($call, 'array_merge') === false, "$where: route args are a literal array, not array_merge()");
            $handlers = preg_match_all("/'callback'\\s*=>/", $call);
            $perms = preg_match_all("/'permission_callback'\\s*=>/", $call);
            assertTrue($handlers > 0 && $perms === $handlers, "$where: each handler has its own literal 'permission_callback' ($perms/$handlers)");
        }
    }
    assertTrue($calls >= 85, "scanned the route registrations ($calls)");
});

test('Plugin Check: FluxFilesAdmin enqueues its scripts and names every sanitize_callback', function () {
    $src = (string) file_get_contents(__DIR__ . '/../includes/FluxFilesAdmin.php');
    assertTrue(stripos($src, '<script') === false && stripos($src, '<style') === false, 'no inline <script>/<style> in FluxFilesAdmin.php');
    foreach (['nginx-notice.js', 'secret-field.js', 'notice-dismiss.js'] as $f) {
        assertTrue(is_file(__DIR__ . '/../assets/' . $f), "assets/$f exists");
        assertTrue(strpos($src, "assets/$f") !== false, "assets/$f is enqueued");
    }
    assertTrue(strpos($src, '$opt ===') === false && strpos($src, 'fieldSanitizer') === false, 'no dynamic sanitize_callback');
    assertTrue(substr_count($src, 'register_setting(') === substr_count($src, "'sanitize_callback'"), 'every register_setting declares a sanitize_callback');
    assertTrue(substr_count($src, "'type' => 'string'") + substr_count($src, "'type' => 'integer'") + substr_count($src, "'type' => 'array'") >= substr_count($src, 'register_setting('), 'every register_setting declares a type');
    assertEqual('private', FluxFilesAdmin::sanitizeVisibility('x'), 'visibility falls back to private');
    assertEqual('public', FluxFilesAdmin::sanitizeVisibility('public'), 'visibility public kept');
    assertEqual('https://x.test/a', FluxFilesAdmin::sanitizeUrlOption(' https://x.test/a '), 'http(s) URL kept, trimmed');
    assertEqual('', FluxFilesAdmin::sanitizeUrlOption('   '), 'blank URL stays blank');
});

test('Plugin Check prefixing: every global class the plugin declares starts with FluxFiles', function () {
    // WordPress.NamingConventions.PrefixAllGlobals (Plugin Check's plugin_repo "Prefixing" check)
    // flags any non-prefixed class in the global namespace; WordPress.org reviewers act on it.
    $bad = [];
    foreach (array_merge(glob(__DIR__ . '/../includes/*.php') ?: [], [__DIR__ . '/../fluxfiles.php', __DIR__ . '/../uninstall.php']) as $f) {
        $src = (string) file_get_contents($f);
        if (preg_match('/^\s*namespace\s+/m', $src)) {
            continue; // namespaced: not global
        }
        if (preg_match_all('/^\s*(?:final\s+|abstract\s+)?(?:class|interface|trait)\s+([A-Za-z_][A-Za-z0-9_]*)/m', $src, $m)) {
            foreach ($m[1] as $cls) {
                if (stripos($cls, 'FluxFiles') !== 0) {
                    $bad[] = basename($f) . ': ' . $cls;
                }
            }
        }
        if (preg_match_all('/^function\s+([A-Za-z_][A-Za-z0-9_]*)/m', $src, $m)) {
            foreach ($m[1] as $fn) {
                if (stripos($fn, 'fluxfiles') !== 0) {
                    $bad[] = basename($f) . ': function ' . $fn;
                }
            }
        }
    }
    assertEqual([], $bad, 'non-prefixed globals');
});

test('WordPress.org polish: translatable strings, block API v3, keyed toolbar buttons, shortcode instance guard', function () {
    $dir = __DIR__ . '/../';
    $sc = (string) file_get_contents($dir . 'includes/FluxFilesShortcode.php');
    assertTrue(strpos($sc, "'<p class=\"fluxfiles-login-required\">Please") === false && strpos($sc, "FluxFiles: Unable to generate token.</p>'") === false, 'no hard-coded English left in the shortcode');
    assertTrue(substr_count($sc, "'fluxfiles')") >= 5, 'shortcode strings use the plugin text domain');
    assertTrue(strpos($sc, 'window.fluxfilesShortcodeOpen') !== false, 'a second [fluxfiles] on a page gets a notice instead of replacing the first');
    $adm = (string) file_get_contents($dir . 'includes/FluxFilesAdmin.php');
    foreach (['General Settings', 'JWT Secret', 'Storage', 'Danger zone', 'Media Library', 'Enabled Disks', 'Bucket'] as $label) {
        assertTrue(strpos($adm, "esc_html__('" . $label . "', 'fluxfiles')") !== false, "{$label} is translatable");
    }
    assertTrue(strpos((string) file_get_contents($dir . 'includes/FluxFilesBlock.php'), "'api_version' => 3") !== false, 'PHP block registration is API v3');
    $js = (string) file_get_contents($dir . 'assets/block.js');
    assertTrue(strpos($js, 'apiVersion: 3') !== false, 'JS block registration is API v3');
    assertEqual(2, substr_count($js, "key: '"), 'toolbar buttons carry React keys');
    // Never persist an expiring token URL (private local disk).
    foreach (['block.js', 'media-button.js'] as $f) {
        $src = (string) file_get_contents($dir . 'assets/' . $f);
        assertTrue(strpos($src, 'FluxFilesPickerUrl') !== false, "{$f} resolves the URL through picker-url.js");
        assertTrue(preg_match('/onPick\(\{ url: file\.url|emit\(file, 0\)\s*;?\s*\}\)\s*;?\s*$/', $src) === 0, "{$f} no longer falls back to the raw file.url");
    }
    assertTrue(strpos((string) file_get_contents($dir . 'includes/FluxFilesBlock.php'), "'fluxfiles-picker-url'") !== false
        && strpos((string) file_get_contents($dir . 'includes/FluxFilesMediaButton.php'), "'fluxfiles-picker-url'") !== false, 'both screens enqueue the helper');
});

// (module-engine settings moved to the FluxFiles Pro plugin; see the extension-API tests below)

// ── 1.x proxy-parity fixes: X-Accel encoding, audit action names, 403 codes, asset caching ──
test('the content-write and chmod routes are closed (403) even for a token that claims otherwise', function () {
    $keepAuth = $_SERVER['HTTP_AUTHORIZATION'];
    // Minted by hand with the site secret, bypassing generateToken()'s forced-off claims.
    $now = time();
    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . \FluxFiles\JwtCompat::encode([
        'sub' => '7710', 'iat' => $now, 'exp' => $now + 600, 'jti' => bin2hex(random_bytes(8)),
        'perms' => ['read', 'write', 'delete'], 'disks' => ['local'], 'prefix' => 'cu-' . uniqid(),
        'allow_code_edit' => true, 'allow_chmod' => true,
    ], (string) get_option('fluxfiles_secret'));
    try {
        $api = new FluxFilesApi();
        $dir = 'cu-dir-' . uniqid();
        $api->handleMkdir(new WP_REST_Request(['disk' => 'local', 'path' => $dir]));
        $root = FluxFilesPlugin::storagePath() . '/uploads';
        $claims = (new ReflectionProperty(FluxFilesApi::class, 'lastClaims'))->getValue($api);
        $abs = $root . '/' . $claims->scopePath($dir) . '/conf.txt';
        file_put_contents($abs, 'old');
        $resp = $api->handlePutContent(new WP_REST_Request(['disk' => 'local', 'path' => $dir . '/conf.txt', 'content' => 'new']));
        assertEqual(403, $resp->get_status(), 'PUT /content refused');
        assertEqual('edit_forbidden', $resp->get_data()['error_code'] ?? null, 'error code');
        assertEqual('old', file_get_contents($abs), 'file untouched');
        $resp = $api->handleSetChmod(new WP_REST_Request(['disk' => 'local', 'path' => $dir . '/conf.txt', 'mode' => '0777']));
        assertEqual(403, $resp->get_status(), 'POST /chmod refused');
        assertEqual('chmod_forbidden', $resp->get_data()['error_code'] ?? null, 'error code');
        // Reading stays possible (preview only).
        $resp = $api->handleGetContent(new WP_REST_Request(['disk' => 'local', 'path' => $dir . '/conf.txt']));
        assertEqual(200, $resp->get_status(), 'read-only preview still works');
        assertEqual('old', $resp->get_data()['data']['content'] ?? null, 'preview content');
    } finally {
        $_SERVER['HTTP_AUTHORIZATION'] = $keepAuth;
    }
});

test('403s carry the error codes core uses (disk_denied / permission_denied) and none is codeless', function () {
    $keepAuth = $_SERVER['HTTP_AUTHORIZATION'];
    try {
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . FluxFilesPlugin::generateToken(7711, ['perms' => ['read'], 'disks' => ['local']]);
        $api = new FluxFilesApi();
        $r = $api->handleSaveMetadata(new WP_REST_Request(['disk' => 'local', 'key' => 'a.txt', 'title' => 't']));
        assertEqual(403, $r->get_status(), 'write needed');
        assertEqual('permission_denied', $r->get_data()['error_code'] ?? null, 'permission_denied');
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . FluxFilesPlugin::generateToken(7712, ['perms' => ['read', 'write'], 'disks' => ['local']]);
        $r = $api->handleSearch(new WP_REST_Request(['disk' => 'nope', 'q' => 'x']));
        assertEqual(403, $r->get_status(), 'disk refused');
        assertEqual('disk_denied', $r->get_data()['error_code'] ?? null, 'disk_denied');
    } finally {
        $_SERVER['HTTP_AUTHORIZATION'] = $keepAuth;
    }
    // Guard: every 403 ApiException names a code (the UI localises by code; a bare one shows raw English).
    $src = (string) file_get_contents(__DIR__ . '/../includes/FluxFilesApi.php');
    assertTrue(preg_match_all('/new ApiException\((?:[^;]*?),\s*403\s*\)/s', $src, $m) === 0, 'codeless 403 left: ' . json_encode($m[0] ?? []));
});

test('assetVersionMatches(): only a v naming the served file (or its vendor tree) may be immutable', function () {
    $dir = sys_get_temp_dir() . '/ffav-' . bin2hex(random_bytes(3));
    mkdir($dir . '/vendor/codemirror', 0775, true);
    file_put_contents($dir . '/fm.js', 'js!');
    file_put_contents($dir . '/vendor/codemirror/x.js', 'X');
    file_put_contents($dir . '/vendor/codemirror/y.css', 'Y');
    $real = realpath($dir);
    try {
        assertTrue(FluxFilesApi::assetVersionMatches("$real/fm.js", $real, substr(md5('js!'), 0, 8)), '8-hex prefix of the file md5');
        assertTrue(FluxFilesApi::assetVersionMatches("$real/fm.js", $real, substr(md5('js!'), 0, 10)), '10-hex prefix');
        assertTrue(!FluxFilesApi::assetVersionMatches("$real/fm.js", $real, '0123456789'), 'unrelated hash');
        assertTrue(!FluxFilesApi::assetVersionMatches("$real/fm.js", $real, 'abc'), 'too short / junk');
        $tree = substr(md5("x.js\0X\0y.css\0Y\0"), 0, 10);
        assertTrue(FluxFilesApi::assetVersionMatches("$real/vendor/codemirror/x.js", $real, $tree), 'vendor tree hash');
        assertTrue(!FluxFilesApi::assetVersionMatches("$real/fm.js", $real, $tree), 'a tree hash only counts for vendor files');
    } finally {
        array_map('unlink', glob("$dir/vendor/codemirror/*")); @unlink("$dir/fm.js");
        @rmdir("$dir/vendor/codemirror"); @rmdir("$dir/vendor"); @rmdir($dir);
    }
});

test('assetCaching(): ?v= is immutable; otherwise a cheap ETag with a real 304', function () {
    $f = tempnam(sys_get_temp_dir(), 'ffa');
    file_put_contents($f, 'body{}');
    try {
        [$h, $nm] = FluxFilesApi::assetCaching($f, true, '');
        assertTrue(in_array('Cache-Control: public, max-age=31536000, immutable', $h, true), 'immutable when versioned');
        assertEqual(false, $nm, 'versioned is not a 304');
        [$h, $nm] = FluxFilesApi::assetCaching($f, false, '');
        assertEqual(false, $nm, 'no validator -> 200');
        assertTrue(in_array('Cache-Control: public, max-age=300, must-revalidate', $h, true), 'revalidating cache');
        $etagHeader = array_values(array_filter($h, fn ($x) => strpos($x, 'ETag: ') === 0))[0] ?? '';
        $etag = substr($etagHeader, 6);
        assertTrue($etag !== '', 'ETag sent');
        [, $nm] = FluxFilesApi::assetCaching($f, false, $etag);
        assertEqual(true, $nm, 'matching If-None-Match -> 304');
        [, $nm] = FluxFilesApi::assetCaching($f, false, 'W/' . $etag);
        assertEqual(true, $nm, 'weak validator matches');
        [, $nm] = FluxFilesApi::assetCaching($f, false, '"other"');
        assertEqual(false, $nm, 'different ETag -> 200');
    } finally {
        @unlink($f);
    }
});

// ── 1.0.0: shared core classes (MediaEndpoint, FileManagerFactory, RateLimiterFactory …) ──
if (!function_exists('status_header')) {
    function status_header($code) { $GLOBALS['WP_STATUS'][] = (int) $code; }
}

/** Call a private method of a FluxFilesApi. */
$ffPriv = function (FluxFilesApi $api, string $method, array $args = []) {
    $m = new ReflectionMethod($api, $method);
    $m->setAccessible(true);
    return $m->invokeArgs($api, $args);
};
$ffProp = function (object $o, string $name) {
    // wiring() exists from the core that introduced FileContext; older cores (adapter-core-floor) keep the hooks in private properties.
    if ($o instanceof \FluxFiles\FileManager && method_exists($o, 'wiring') && array_key_exists($name, $o->wiring())) {
        return $o->wiring()[$name];
    }
    for ($c = new ReflectionClass($o); $c; $c = $c->getParentClass() ?: null) {   // private props live on the declaring class
        if ($c->hasProperty($name) && $c->getProperty($name)->getDeclaringClass()->getName() === $c->getName()) {
            $p = $c->getProperty($name);
            $p->setAccessible(true);
            return $p->getValue($o);
        }
    }
    throw new RuntimeException("no property {$name}");
};
class FileManagerHolder { public function __construct(public FluxFilesApi $api, public \FluxFiles\FileManager $fm) {} }
$ffFileManager = function (array $claims) use ($ffAsUser, $ffPriv): FileManagerHolder {
    return $ffAsUser(9300, $claims, function () use ($ffPriv) {
        $api = new FluxFilesApi();
        $c = $ffPriv($api, 'claims');
        return new FileManagerHolder($api, $ffPriv($api, 'fileManager', [$c]));
    });
};

test('fileManager() wires core\'s hooks only on the claim, and virus/DLP stay fail-closed', function () use ($ffFileManager, $ffProp) {
    $plain = $ffFileManager([])->fm;
    foreach (['virusScanner', 'dlpScanner', 'uploadOptimizer', 'aiTagger', 'versionKeeper'] as $p) {
        assertTrue($ffProp($plain, $p) === null, "{$p} not wired for a plain token");
    }
    assertTrue($ffProp($plain, 'quotaManager') !== null, 'quota always wired');
    assertEqual((string) get_option('fluxfiles_secret'), $ffProp($plain, 'streamSecret'), 'stream secret always wired');
    assertEqual('http://wp.test/wp-json/fluxfiles/v1/api/fm', $ffProp($plain, 'apiBasePath'), 'WordPress-only API base path');

    $fm = $ffFileManager(['allow_virus_scan' => true, 'allow_dlp_scan' => true, 'auto_optimize' => true])->fm;
    assertTrue($ffProp($fm, 'virusScanner') !== null && $ffProp($fm, 'dlpScanner') !== null, 'scanners wired on the claim');
    assertTrue($ffProp($fm, 'uploadOptimizer') !== null, 'auto_optimize wires the optimizer');

    // Fail-closed: no installed+licensed module -> the callback THROWS (501/402/403) rather than returning "clean".
    foreach (['virusScanner' => ['/tmp/x'], 'dlpScanner' => ['/tmp/x', 'x.txt']] as $prop => $args) {
        $threw = false;
        try { ($ffProp($fm, $prop))(...$args); }
        catch (\FluxFiles\ApiException $e) { $threw = in_array($e->getHttpCode(), [501, 402, 403], true); }
        assertTrue($threw, "{$prop} refuses (module gate inside the callback) instead of passing the file");
    }
});

test('fileManager(): the AI tagger is wired only for ai_auto_tag AND a configured provider', function () use ($ffFileManager, $ffProp) {
    $keep = $GLOBALS['WP_OPTIONS']['fluxfiles_ai_provider'] ?? null;
    try {
        unset($GLOBALS['WP_OPTIONS']['fluxfiles_ai_provider']);
        assertTrue($ffProp($ffFileManager(['ai_auto_tag' => true])->fm, 'aiTagger') === null, 'claim without a provider: none');
        $GLOBALS['WP_OPTIONS']['fluxfiles_ai_provider'] = 'claude';
        $GLOBALS['WP_OPTIONS']['fluxfiles_ai_api_key'] = 'k';
        assertTrue($ffProp($ffFileManager([])->fm, 'aiTagger') === null, 'provider without the claim: none (stricter than core)');
        assertTrue($ffProp($ffFileManager(['ai_auto_tag' => true])->fm, 'aiTagger') !== null, 'claim + provider: wired');
    } finally {
        foreach (['fluxfiles_ai_provider' => $keep[0], 'fluxfiles_ai_api_key' => $keep[1]] as $k => $v) {
            if ($v === null) { unset($GLOBALS['WP_OPTIONS'][$k]); } else { $GLOBALS['WP_OPTIONS'][$k] = $v; }
        }
    }
});

// ── AI connection test (docs/design/CONNECTION-TEST-DESIGN.md §8) ──
require_once __DIR__ . '/../includes/FluxFilesSiteHealth.php';
class AjaxDone extends RuntimeException { public function __construct(public bool $ok, public array $payload, public int $http = 200) { parent::__construct('ajax'); } }
if (!function_exists('wp_send_json_success')) {
    function wp_send_json_success($d = null, $c = 200) { throw new AjaxDone(true, (array) $d, $c); }
    function wp_send_json_error($d = null, $c = 200) { throw new AjaxDone(false, (array) $d, $c); }
}
if (!function_exists('check_ajax_referer')) {
    function check_ajax_referer($a = -1) { if (($_REQUEST['_wpnonce'] ?? '') !== 'nonce-' . $a) { throw new AjaxDone(false, ['message' => 'bad nonce'], 403); } return 1; }
}
if (!function_exists('wp_remote_request')) {
    function wp_remote_request($url, $args = []) { $GLOBALS['WP_REMOTE_CALL'] = [$url, $args]; $r = $GLOBALS['WP_REMOTE']; if ($r instanceof Throwable) { throw $r; } return $r; }
}
if (!function_exists('is_wp_error')) { function is_wp_error($v) { return $v instanceof WP_Error; } }
if (!function_exists('wp_remote_retrieve_headers')) { function wp_remote_retrieve_headers($r) { return $r['headers'] ?? []; } }
if (!function_exists('wp_remote_retrieve_response_code')) { function wp_remote_retrieve_response_code($r) { return $r['response']['code'] ?? ''; } }
if (!function_exists('wp_remote_retrieve_body')) { function wp_remote_retrieve_body($r) { return $r['body'] ?? ''; } }
$ffAiWith = function (array $opts, callable $fn) {
    $keep = $GLOBALS['WP_OPTIONS'];
    $GLOBALS['WP_OPTIONS'] = $opts + $keep;
    $GLOBALS['wpdb'] instanceof FxRateWpdb && $GLOBALS['wpdb']->reset();
    try { return $fn(); } finally { $GLOBALS['WP_OPTIONS'] = $keep; }
};
if (!function_exists('remove_action')) {
    function remove_action($tag, $cb = null, ...$a) {
        $GLOBALS['WP_ADDED_ACTIONS'][$tag] = array_values(array_filter($GLOBALS['WP_ADDED_ACTIONS'][$tag] ?? [], fn ($c) => $c !== $cb));
        return true;
    }
}
$ffAiOk = ['response' => ['code' => 200], 'headers' => [], 'body' => '{"content":[{"type":"text","text":"OK"}]}'];
$ffAjax = function (callable $fn): AjaxDone { try { $fn(); } catch (AjaxDone $d) { return $d; } throw new RuntimeException('handler did not answer'); };

test('/ai/test is proxied and answers for a write token whose ai_auto_tag is off (gate parity with /ai-tag)', function () use ($ffAsUser, $ffAiWith, $ffAiOk) {
    $src = (string) file_get_contents(__DIR__ . '/../includes/FluxFilesApi.php');
    assertTrue(strpos(wpRouteSource(), "'/ai/test'") !== false, 'route registered');
    $GLOBALS['WP_REMOTE'] = $ffAiOk;
    $n = 9410;
    $call = function (array $claims, array $body = ['disk' => 'local']) use ($ffAsUser, &$n) { return $ffAsUser(++$n, $claims, fn () => (new FluxFilesApi())->handleAiTest(new WP_REST_Request($body))); };
    $ffAiWith(['fluxfiles_ai_provider' => 'claude', 'fluxfiles_ai_api_key' => 'sk-ant-SECRET-KEY-ABCDEF', 'fluxfiles_ai_base_url' => ''], function () use ($call) {
        foreach ([['ai_auto_tag' => false], []] as $claims) {
            $r = $call(['perms' => ['read', 'write']] + $claims);
            assertEqual(200, $r->get_status(), 'write + provider = 200 regardless of ai_auto_tag: ' . json_encode($r->get_data()));
            $d = $r->get_data();
            assertEqual(true, $d['data']['ok'] ?? null);
            assertEqual('claude', $d['data']['provider'] ?? null);
            assertTrue(strpos(json_encode($d), 'sk-ant-SECRET-KEY-ABCDEF') === false, 'the key is never in the response');
        }
        $r = $call(['perms' => ['read']]);
        assertEqual(403, $r->get_status(), 'read-only token refused: ' . json_encode($r->get_data()));
        assertEqual('permission_denied', $r->get_data()['error_code'] ?? null);
        $r = $call(['perms' => ['read', 'write'], 'disks' => ['local']], ['disk' => 's3']);
        assertEqual('disk_denied', $r->get_data()['error_code'] ?? null, 'a disk outside the token');
    });
    // N2: provider text only for a site administrator.
    $GLOBALS['WP_REMOTE'] = ['response' => ['code' => 401], 'headers' => [], 'body' => '{"error":{"type":"authentication_error","message":"org Acme billing"}}'];
    $ffAiWith(['fluxfiles_ai_provider' => 'claude', 'fluxfiles_ai_api_key' => 'k'], function () use ($call) {
        assertTrue(strpos((string) ($call(['perms' => ['read', 'write']])->get_data()['data']['detail'] ?? ''), 'Acme') !== false, 'admin sees detail');
        $GLOBALS['WP_CAPS']['manage_options'] = false;
        try { $d = $call(['perms' => ['read', 'write']])->get_data()['data']; } finally { $GLOBALS['WP_CAPS']['manage_options'] = true; }
        assertEqual(null, $d['detail'], 'a non-admin gets no detail');
    });
    $ffAiWith(['fluxfiles_ai_provider' => ''], function () use ($call) {
        $r = $call(['perms' => ['read', 'write']]);
        assertEqual(400, $r->get_status());
        assertEqual('ai_not_configured', $r->get_data()['error_code'] ?? null);
    });
});

test('/ai/test is limited to 2 per minute per user', function () use ($ffAsUser, $ffAiWith, $ffAiOk) {
    $GLOBALS['WP_REMOTE'] = $ffAiOk;
    $ffAiWith(['fluxfiles_ai_provider' => 'claude', 'fluxfiles_ai_api_key' => 'k'], function () use ($ffAsUser) {
        $codes = [];
        for ($i = 0; $i < 3; $i++) {
            $codes[] = $ffAsUser(9402, ['perms' => ['read', 'write']], fn () => (new FluxFilesApi())->handleAiTest(new WP_REST_Request(['disk' => 'local'])))->get_status();
        }
        assertEqual([200, 200, 429], $codes);
    });
});

test('a failing provider is a 200 diagnosis with the classified code; /ai-tag-style handler returns ai_not_configured coded', function () use ($ffAsUser, $ffAiWith) {
    $GLOBALS['WP_REMOTE'] = ['response' => ['code' => 401], 'headers' => [], 'body' => '{"error":{"type":"authentication_error","message":"invalid x-api-key"}}'];
    $ffAiWith(['fluxfiles_ai_provider' => 'claude', 'fluxfiles_ai_api_key' => 'sk-ant-SECRET-KEY-ABCDEF'], function () use ($ffAsUser) {
        $r = $ffAsUser(9403, ['perms' => ['read', 'write']], fn () => (new FluxFilesApi())->handleAiTest(new WP_REST_Request(['disk' => 'local'])));
        assertEqual(200, $r->get_status());
        assertEqual('ai_auth', $r->get_data()['data']['code'] ?? null);
    });
    $ffAiWith(['fluxfiles_ai_provider' => ''], function () use ($ffAsUser) {
        $r = $ffAsUser(9404, ['perms' => ['read', 'write']], fn () => (new FluxFilesApi())->handleAiTag(new WP_REST_Request(['disk' => 'local', 'path' => 'a.jpg'])));
        assertEqual(400, $r->get_status());
        assertEqual('ai_not_configured', $r->get_data()['error_code'] ?? null, 'handleAiTag carries a code');
    });
});

test('savedAiTagger(): a base URL is SSRF-checked at call time (private host -> ai_blocked_host), redirects refused', function () use ($ffAiWith) {
    \FluxFiles\SsrfGuard::setAllowHosts('');
    $GLOBALS['WP_REMOTE'] = ['response' => ['code' => 200], 'headers' => [], 'body' => '{}'];
    $GLOBALS['WP_REMOTE_CALL'] = null;
    $ffAiWith(['fluxfiles_ai_provider' => 'compatible', 'fluxfiles_ai_api_key' => 'k', 'fluxfiles_ai_model' => 'm', 'fluxfiles_ai_base_url' => 'http://10.0.0.5:8080/v1'], function () {
        $r = FluxFilesApi::savedAiTagger()->testConnection();
        assertEqual('ai_blocked_host', $r['code']);
        assertTrue($GLOBALS['WP_REMOTE_CALL'] === null, 'wp_remote_request never reached');
    });
    // A 3xx is refused (never followed) with its own, non-"blocked host" classification: an
    // allowlisted host (not pinned) and a public one (pinned on cURL) alike.
    foreach (['llm.internal' => 'http://llm.internal/v1', '' => 'https://93.184.216.34/v1'] as $allow => $base) {
        \FluxFiles\SsrfGuard::setAllowHosts((string) $allow);
        $GLOBALS['WP_REMOTE'] = ['response' => ['code' => 301], 'headers' => ['location' => 'https://llm.example.com/v1'], 'body' => ''];
        try {
            $ffAiWith(['fluxfiles_ai_provider' => 'compatible', 'fluxfiles_ai_api_key' => 'k', 'fluxfiles_ai_model' => 'm', 'fluxfiles_ai_base_url' => $base], function () use ($base) {
                $r = FluxFilesApi::savedAiTagger()->testConnection();
                assertEqual('ai_network', $r['code'], $base);
                assertTrue(strncmp((string) $r['detail'], 'redirect refused (HTTP 301)', 27) === 0, 'detail: ' . $r['detail']);
                assertEqual(0, $GLOBALS['WP_REMOTE_CALL'][1]['redirection'], 'the transport never follows');
            });
        } finally {
            \FluxFiles\SsrfGuard::setAllowHosts('');
        }
    }
});

/** Scripted inner transport for FluxFilesAiTransport: $script($hooks) runs while the request is "in flight". */
class FfScriptedTransport implements \FluxFiles\HttpTransportInterface
{
    public $calls = 0;
    public $hooksSeen = 0;
    public function __construct(public $script = null, public array $res = ['status' => 200, 'headers' => [], 'body' => '{}']) {}
    public function request(string $method, string $url, array $headers = [], ?string $body = null, int $timeout = 30): array
    {
        $this->calls++;
        $hooks = $GLOBALS['WP_ADDED_ACTIONS']['http_api_curl'] ?? [];
        $this->hooksSeen = count($hooks);
        if ($this->script) { ($this->script)($hooks); }
        return $this->res;
    }
}
/** FluxFilesAiTransport whose "connected address" is whatever the test says. */
class FfAiTransportIp extends FluxFilesAiTransport
{
    public $ip = '93.184.216.34';
    protected function connectedIp($handle): ?string { return $this->ip; }
}

test('FluxFilesAiTransport: request-scoped pin hook, a changed target and a second firing are refused', function () {
    if (!extension_loaded('curl')) { return; }
    \FluxFiles\SsrfGuard::setAllowHosts('');
    $GLOBALS['WP_ADDED_ACTIONS']['http_api_curl'] = [];
    $url = 'https://93.184.216.34/v1/x';

    $inner = new FfScriptedTransport(function ($hooks) { $h = curl_init(); $hooks[0]($h, [], 'https://93.184.216.34/v1/x'); });
    $res = (new FfAiTransportIp($inner))->request('POST', $url, [], '{}', 5);
    assertEqual(1, $inner->hooksSeen, 'one hook while the request runs');
    assertEqual([], $GLOBALS['WP_ADDED_ACTIONS']['http_api_curl'], 'removed afterwards');
    assertEqual(200, $res['status'], 'pinned and verified');

    $threw = null;
    $inner = new FfScriptedTransport(function ($hooks) use (&$threw) {
        try { $hooks[0](curl_init(), [], 'https://169.254.169.254/v1/x'); } catch (\FluxFiles\ApiException $e) { $threw = $e->getErrorCode(); }
    });
    (new FfAiTransportIp($inner))->request('POST', $url, [], '{}', 5);
    assertEqual('ssrf_blocked', $threw, 'a different target is refused before it is sent');

    $threw = null;
    $inner = new FfScriptedTransport(function ($hooks) use (&$threw) {
        $h = curl_init();
        $hooks[0]($h, [], 'https://93.184.216.34/v1/x');
        try { $hooks[0]($h, [], 'https://93.184.216.34/v1/x'); } catch (\FluxFiles\ApiException $e) { $threw = $e->getMessage(); }
    });
    (new FfAiTransportIp($inner))->request('POST', $url, [], '{}', 5);
    assertTrue($threw !== null && strpos($threw, 'second request') !== false, 'a redirect hop (second firing) is refused: ' . json_encode($threw));
});

test('FluxFilesAiTransport: a post-connect address that is private empties the answer (rebinding backstop)', function () {
    if (!extension_loaded('curl')) { return; }
    \FluxFiles\SsrfGuard::setAllowHosts('');
    $fire = function ($hooks) { $hooks[0](curl_init(), [], 'https://93.184.216.34/v1/x'); };
    $t = new FfAiTransportIp(new FfScriptedTransport($fire, ['status' => 200, 'headers' => [], 'body' => 'secret-answer']));
    $t->ip = '10.0.0.5';
    $res = $t->request('POST', 'https://93.184.216.34/v1/x', [], '{}', 5);
    assertEqual(0, $res['status']);
    assertEqual('', $res['body'], 'no body leaks');
    assertTrue(strncmp($res['error'], 'blocked_host:', 13) === 0, $res['error']);
    $t->ip = '';   // unreadable after a real answer: fail closed
    assertEqual(0, $t->request('POST', 'https://93.184.216.34/v1/x', [], '{}', 5)['status'], 'unverifiable address fails closed');
});

test('FluxFilesAiTransport: no pin on a proxied URL; a private literal never reaches the inner transport; allowlisted hosts are not pinned', function () {
    \FluxFiles\SsrfGuard::setAllowHosts('');
    $GLOBALS['WP_ADDED_ACTIONS']['http_api_curl'] = [];
    if (!class_exists('WP_HTTP_Proxy')) {
        eval('class WP_HTTP_Proxy { public static $on = false; public function is_enabled() { return self::$on; } public function send_through_proxy($u) { return true; } }');
    }
    WP_HTTP_Proxy::$on = true;
    try {
        $inner = new FfScriptedTransport();
        $res = (new FluxFilesAiTransport($inner))->request('POST', 'https://93.184.216.34/v1/x', [], '{}', 5);
        assertEqual(0, $inner->hooksSeen, 'no http_api_curl hook (the proxy would be dropped by a pin)');
        assertEqual(200, $res['status'], 'the call still goes out (call-time check only)');
    } finally {
        WP_HTTP_Proxy::$on = false;
    }
    $inner = new FfScriptedTransport();
    $res = (new FluxFilesAiTransport($inner))->request('POST', 'http://10.0.0.5/v1', [], '{}', 5);
    assertEqual(0, $res['status']);
    assertTrue(strncmp($res['error'], 'blocked_host:', 13) === 0, $res['error']);
    assertEqual(0, $inner->calls, 'inner not called');
    \FluxFiles\SsrfGuard::setAllowHosts('llm.internal');
    try {
        $inner = new FfScriptedTransport();
        (new FluxFilesAiTransport($inner))->request('POST', 'http://llm.internal/v1', [], '{}', 5);
        assertEqual(0, $inner->hooksSeen, 'an allowlisted host is not pinned');
    } finally {
        \FluxFiles\SsrfGuard::setAllowHosts('');
    }
});

test('Settings AI test (ajaxTestAi): nonce, capability, limit, not-configured, ok and classified failure; never the key', function () use ($ffAiWith, $ffAiOk, $ffAjax) {
    require_once __DIR__ . '/../includes/FluxFilesAdmin.php';
    $admin = (new ReflectionClass('FluxFilesAdmin'))->newInstanceWithoutConstructor();
    $keepReq = $_REQUEST; $keepCaps = $GLOBALS['WP_CAPS']; $keepUid = $GLOBALS['WP_OPTIONS']['_test_user_id'] ?? null;
    $GLOBALS['WP_OPTIONS']['_test_user_id'] = 9501;
    $key = 'sk-ant-SECRET-KEY-ABCDEF';
    try {
        $_REQUEST = ['_wpnonce' => 'nonce-fluxfiles_test_ai'];
        $ffAiWith(['fluxfiles_ai_provider' => 'claude', 'fluxfiles_ai_api_key' => $key, 'fluxfiles_ai_base_url' => ''], function () use ($admin, $ffAiOk, $ffAjax) {
            $_REQUEST['_wpnonce'] = 'wrong';
            assertEqual(403, $ffAjax(fn () => $admin->ajaxTestAi())->http, 'bad nonce');
            $_REQUEST['_wpnonce'] = 'nonce-fluxfiles_test_ai';
            $GLOBALS['WP_CAPS']['manage_options'] = false;
            $d = $ffAjax(fn () => $admin->ajaxTestAi());
            assertTrue(!$d->ok && $d->http === 403, 'non-admin refused');
            $GLOBALS['WP_CAPS']['manage_options'] = true;

            $GLOBALS['WP_REMOTE'] = $ffAiOk;
            $d = $ffAjax(fn () => $admin->ajaxTestAi());
            assertTrue($d->ok, json_encode($d->payload));
            assertTrue(strpos($d->payload['message'], 'claude') !== false && strpos($d->payload['message'], 'ms') !== false, 'provider and latency: ' . $d->payload['message']);

            $GLOBALS['WP_REMOTE'] = ['response' => ['code' => 401], 'headers' => [], 'body' => '{"error":{"type":"authentication_error","message":"invalid x-api-key ' . $GLOBALS['WP_OPTIONS']['fluxfiles_ai_api_key'] . '"}}'];
            $d = $ffAjax(fn () => $admin->ajaxTestAi());
            assertTrue(!$d->ok && ($d->payload['code'] ?? '') === 'ai_auth', json_encode($d->payload));
            assertTrue(($d->payload['hint'] ?? '') !== '', 'hint present');
            assertTrue(strpos(json_encode($d->payload), 'SECRET-KEY') === false, 'the key is redacted from message/hint/detail');

            $d = $ffAjax(fn () => $admin->ajaxTestAi());
            assertEqual(429, $d->http, 'third run in a minute is limited');
        });
        $ffAiWith(['fluxfiles_ai_provider' => ''], function () use ($admin, $ffAjax) {
            $GLOBALS['WP_OPTIONS']['_test_user_id'] = 9502;
            $d = $ffAjax(fn () => $admin->ajaxTestAi());
            assertTrue(!$d->ok && strpos($d->payload['message'], 'save first') !== false, 'not configured: ' . json_encode($d->payload));
        });
    } finally {
        $_REQUEST = $keepReq; $GLOBALS['WP_CAPS'] = $keepCaps; $GLOBALS['WP_OPTIONS']['_test_user_id'] = $keepUid;
    }
});

test('Settings page: the AI card has the test button and enqueued JS carries the nonce (no inline script)', function () {
    $tpl = (string) file_get_contents(__DIR__ . '/../templates/settings.php');
    assertTrue(strpos($tpl, 'ff-test-ai') !== false, 'button');
    assertTrue(strpos($tpl, '<script') === false, 'no inline script');
    $js = (string) file_get_contents(__DIR__ . '/../assets/settings.js');
    assertTrue(strpos($js, 'fluxfiles_test_ai') !== false && strpos($js, 'cfg.aiNonce') !== false, 'JS posts the AI nonce');
    assertTrue(strpos($js, 'innerHTML') === false, 'renders with textContent only');
    require_once __DIR__ . '/../includes/FluxFilesAdmin.php';
    $admin = (new ReflectionClass('FluxFilesAdmin'))->newInstanceWithoutConstructor();
    $GLOBALS['WP_LOCALIZED'] = [];
    if (!function_exists('wp_enqueue_style')) { function wp_enqueue_style(...$a) {} }
    if (!function_exists('get_current_screen')) { function get_current_screen() { return null; } }
    try { $admin->enqueueAssets('settings_page_fluxfiles'); } catch (\Throwable $e) { /* stubs: only the localized data matters */ }
    $loc = $GLOBALS['WP_LOCALIZED']['fluxfiles-settings'][1] ?? null;
    assertTrue($loc !== null, 'settings script data was localized');
    assertEqual('nonce-fluxfiles_test_ai', $loc['aiNonce'] ?? null);
});

// ── Cloud tab test on BucketDoctor + Site Health (docs/design/CONNECTION-TEST-DESIGN.md §8) ──
if (!function_exists('sanitize_key')) { function sanitize_key($k) { return preg_replace('/[^a-z0-9_\-]/', '', strtolower((string) $k)); } }
if (!function_exists('register_rest_route')) { function register_rest_route($ns, $route, $args = []) { $GLOBALS['WP_REST_ROUTES'][] = [$ns, $route, $args]; return true; } }
if (!function_exists('esc_url')) { function esc_url($u) { return $u; } }
if (!function_exists('esc_html_e')) { function esc_html_e($s, $d = null) { echo $s; } }
class FfHealthDisks extends \FluxFiles\DiskManager
{
    public function __construct(public \Aws\S3\S3Client $client) { parent::__construct([]); }
    public function s3Client(string $name): \Aws\S3\S3Client { return $this->client; }
}
/** An S3 client whose listObjectsV2 is scripted; $log collects the commands. */
$ffHealthClient = function (array $responses, array &$log): \Aws\S3\S3Client {
    $mock = new \Aws\MockHandler($responses);
    return new \Aws\S3\S3Client([
        'region' => 'us-east-1', 'version' => 'latest', 'credentials' => ['key' => 'k', 'secret' => 's'],
        'handler' => function ($command, $request) use ($mock, &$log) { $log[] = [$command->getName(), $command->toArray()]; return $mock($command, $request); },
    ]);
};
$ffHealthWith = function (array $opts, callable $fn) {
    $keep = $GLOBALS['WP_OPTIONS']; $keepT = $GLOBALS['WP_TRANSIENTS'];
    $GLOBALS['WP_OPTIONS'] = $opts + $keep;
    $GLOBALS['WP_TRANSIENTS'] = [];
    $GLOBALS['wpdb'] instanceof FxRateWpdb && $GLOBALS['wpdb']->reset();
    try { return $fn(); } finally { $GLOBALS['WP_OPTIONS'] = $keep; $GLOBALS['WP_TRANSIENTS'] = $keepT; FluxFilesSiteHealth::$diskManagerFactory = null; }
};

test('Cloud test (ajaxTestDisk): runs BucketDoctor on a saved but UNTICKED disk, no token, checklist shape, nonce/cap/limit', function () use ($ffHealthWith, $ffAjax) {
    require_once __DIR__ . '/../includes/FluxFilesAdmin.php';
    $admin = (new ReflectionClass('FluxFilesAdmin'))->newInstanceWithoutConstructor();
    $keepReq = $_REQUEST; $keepPost = $_POST; $keepCaps = $GLOBALS['WP_CAPS'];
    $root = sys_get_temp_dir() . '/ff-health-' . uniqid();
    try {
        // Saved bucket, but `local` is the only ticked disk, and there is NO secret: minting a token would throw.
        $ffHealthWith(['fluxfiles_s3_bucket' => 'b', 'fluxfiles_s3_key' => 'K', 'fluxfiles_s3_secret' => 'S', 'fluxfiles_disks' => ['local'], 'fluxfiles_secret' => '', '_test_user_id' => 9601], function () use ($admin, $ffAjax, $root) {
            $built = [];
            FluxFilesSiteHealth::$diskManagerFactory = function (array $cfg) use ($root, &$built) {
                $built[] = $cfg;
                return new \FluxFiles\DiskManager(['s3' => ['driver' => 'local', 'root' => $root]]);
            };
            $_REQUEST = ['_wpnonce' => 'wrong']; $_POST = ['disk' => 's3'];
            assertEqual(403, $ffAjax(fn () => $admin->ajaxTestDisk())->http, 'bad nonce');
            $_REQUEST['_wpnonce'] = 'nonce-fluxfiles_test_disk';
            $GLOBALS['WP_CAPS']['manage_options'] = false;
            assertEqual(403, $ffAjax(fn () => $admin->ajaxTestDisk())->http, 'non-admin');
            $GLOBALS['WP_CAPS']['manage_options'] = true;
            $_POST = ['disk' => 'bogus'];
            assertEqual(400, $ffAjax(fn () => $admin->ajaxTestDisk())->http, 'unknown disk');
            $_POST = ['disk' => 'r2'];
            $d = $ffAjax(fn () => $admin->ajaxTestDisk());
            assertTrue(!$d->ok && strpos($d->payload['message'], 'save first') !== false, 'unsaved disk: ' . json_encode($d->payload));

            $_POST = ['disk' => 's3'];
            $d = $ffAjax(fn () => $admin->ajaxTestDisk());
            assertTrue($d->ok, json_encode($d->payload));
            assertEqual('ok', $d->payload['summary']);
            assertEqual(['s3'], array_keys($built[0]), 'the doctor ran on the saved config of that disk only');
            assertEqual('b', $built[0]['s3']['bucket']);
            $c = $d->payload['checks'][0];
            assertEqual(['id', 'status', 'label', 'message', 'fix'], array_keys($c));
            assertEqual('write', $c['id']);
            assertEqual('Write', $c['label'], 'localized label');
            assertEqual('ok', $c['status']);
            assertEqual([], glob($root . '/_fluxfiles/.doctor/*') ?: [], 'the probe object is cleaned up');

            // A failing doctor run is still a completed test with a fail summary and a fix hint.
            $bad = $root . '-ro';
            mkdir($bad); chmod($bad, 0555);
            FluxFilesSiteHealth::$diskManagerFactory = fn (array $cfg) => new \FluxFiles\DiskManager(['s3' => ['driver' => 'local', 'root' => $bad]]);
            $d = $ffAjax(fn () => $admin->ajaxTestDisk());
            chmod($bad, 0755);
            if (function_exists('posix_geteuid') && posix_geteuid() !== 0) {
                assertTrue($d->ok && $d->payload['summary'] === 'fail', json_encode($d->payload));
                assertTrue($d->payload['checks'][0]['fix'] !== '', 'fix hint present');
            }

            // A construction error (e.g. SFTP host refused) is reported, not thrown.
            FluxFilesSiteHealth::$diskManagerFactory = function () { throw new \RuntimeException('host not allowed'); };
            $d = $ffAjax(fn () => $admin->ajaxTestDisk());
            assertTrue(!$d->ok && $d->payload['message'] === 'host not allowed', json_encode($d->payload));

            // 5 per minute per user (this was run 4 times past the config checks; 2 more cross it).
            FluxFilesSiteHealth::$diskManagerFactory = fn (array $cfg) => new \FluxFiles\DiskManager(['s3' => ['driver' => 'local', 'root' => $root]]);
            $codes = [];
            for ($i = 0; $i < 3; $i++) { $codes[] = $ffAjax(fn () => $admin->ajaxTestDisk())->http; }
            assertEqual(429, end($codes), 'the 6th run in a minute is limited: ' . json_encode($codes));
        });
    } finally {
        $_REQUEST = $keepReq; $_POST = $keepPost; $GLOBALS['WP_CAPS'] = $keepCaps;
    }
});

test('Cloud test UI: per-check list rendered with textContent, probe write disclosed, no REST call or token in ajaxTestDisk', function () {
    $js = (string) file_get_contents(__DIR__ . '/../assets/settings.js');
    assertTrue(strpos($js, 'renderChecks') !== false && strpos($js, 'ff-check-fix') !== false, 'checklist renderer');
    assertTrue(strpos($js, 'innerHTML') === false, 'textContent only');
    $tpl = (string) file_get_contents(__DIR__ . '/../templates/settings.php');
    assertTrue(strpos($tpl, '_fluxfiles/.doctor/') !== false && strpos($tpl, 'ff-test-checks') !== false, 'help text + list container');
    $src = (string) file_get_contents(__DIR__ . '/../includes/FluxFilesAdmin.php');
    $m = substr($src, (int) strpos($src, 'public function ajaxTestDisk'), 3200);
    $m = substr($m, 0, (int) strpos($m, 'private static function siteOrigin'));
    assertTrue(strpos($m, 'tokenForCurrentUser') === false && strpos($m, 'rest_do_request') === false, 'no token, no REST dispatch');
    assertTrue(strpos($m, 'fluxfiles_disks') === false, 'the enabled-disks tick is not required');
});

test('Site Health: two async tests registered (storage always, AI only with a provider) with REST + direct callback', function () use ($ffHealthWith) {
    $GLOBALS['WP_FILTERS']['site_status_tests'] = [];
    $GLOBALS['WP_ADDED_ACTIONS']['rest_api_init'] = [];
    FluxFilesSiteHealth::register();
    assertTrue(in_array([FluxFilesSiteHealth::class, 'registerRoutes'], $GLOBALS['WP_ADDED_ACTIONS']['rest_api_init'], true), 'routes hooked');
    foreach (['added_option', 'updated_option', 'deleted_option'] as $h) {
        assertTrue(in_array([FluxFilesSiteHealth::class, 'onOptionChange'], $GLOBALS['WP_ADDED_ACTIONS'][$h] ?? [], true), $h);
    }
    $ffHealthWith(['fluxfiles_ai_provider' => ''], function () {
        $t = apply_filters('site_status_tests', ['async' => []])['async'];
        assertEqual(['fluxfiles_storage'], array_keys($t));
        assertTrue($t['fluxfiles_storage']['has_rest'] === true && !isset($t['fluxfiles_storage']['async_direct_test']), 'storage test shape: REST only, never run from cron');
        assertEqual('http://wp.test/wp-json/fluxfiles/v1/health/storage', $t['fluxfiles_storage']['test']);
    });
    $ffHealthWith(['fluxfiles_ai_provider' => 'claude'], function () {
        $t = apply_filters('site_status_tests', ['async' => []])['async'];
        assertEqual(['fluxfiles_storage', 'fluxfiles_ai'], array_keys($t));
        assertTrue($t['fluxfiles_ai']['has_rest'] === true && !isset($t['fluxfiles_ai']['async_direct_test']), 'ai test shape: REST only, never run from cron');
        assertEqual('http://wp.test/wp-json/fluxfiles/v1/health/ai', $t['fluxfiles_ai']['test']);
    });
    // REST routes gate on view_site_health_checks.
    $GLOBALS['WP_REST_ROUTES'] = [];
    FluxFilesSiteHealth::registerRoutes();
    $routes = array_column($GLOBALS['WP_REST_ROUTES'], 2, 1);
    assertEqual(['/health/storage', '/health/ai'], array_keys($routes));
    $keep = $GLOBALS['WP_CAPS'];
    try {
        $GLOBALS['WP_CAPS'] = ['view_site_health_checks' => true];
        assertTrue(call_user_func($routes['/health/ai']['permission_callback']) === true, 'view_site_health_checks allows');
        $GLOBALS['WP_CAPS'] = ['manage_options' => true, 'read' => true];
        assertTrue(call_user_func($routes['/health/ai']['permission_callback']) === false, 'manage_options alone is not enough');
    } finally { $GLOBALS['WP_CAPS'] = $keep; }
});

test('Site Health: legacy wp-content/fluxfiles storage gets a direct, read-only note with the manual move steps; uploads installs get none', function () {
    $rp = new ReflectionProperty(FluxFilesStorage::class, 'decided');
    $rp->setAccessible(true);
    $keep = $rp->getValue();
    try {
        $rp->setValue(null, [WP_CONTENT_DIR . '/fluxfiles', 'option', 'uploads']);
        $t = apply_filters('site_status_tests', ['async' => [], 'direct' => []]);
        assertTrue(!isset($t['direct']['fluxfiles_legacy_storage']), 'uploads token: no test registered');
        $rp->setValue(null, [WP_CONTENT_DIR . '/fluxfiles', 'option', 'content']);
        $t = apply_filters('site_status_tests', ['async' => [], 'direct' => []]);
        assertEqual([FluxFilesSiteHealth::class, 'testLegacyStorage'], $t['direct']['fluxfiles_legacy_storage']['test'], 'content token: direct test');
        assertTrue(!isset($t['async']['fluxfiles_legacy_storage']), 'never async');
        $r = FluxFilesSiteHealth::testLegacyStorage();
        assertEqual('recommended', $r['status']);
        assertEqual('fluxfiles_legacy_storage', $r['test']);
        foreach (['mv fluxfiles uploads/fluxfiles', 'fluxfiles_storage_base', 'wp search-replace', '--dry-run', '/wp-content/uploads/fluxfiles/', 'nginx', 'Back up'] as $needle) {
            assertTrue(strpos($r['description'], $needle) !== false, "recipe mentions {$needle}");
        }
        assertTrue(strpos($r['description'], 'update_site_option') !== false, 'token command present');
        $rp->setValue(null, [WP_CONTENT_DIR . '/x', 'option', 'uploads']);
        assertEqual('good', FluxFilesSiteHealth::testLegacyStorage()['status'], 'direct call on an uploads install is good');
    } finally { $rp->setValue(null, $keep); }
});

test('Site Health storage: good / critical / recommended / local-only, read-only list of one item, cached and cleared on save', function () use ($ffHealthWith, $ffHealthClient) {
    $ok = new \Aws\Result(['Contents' => []]);
    // 1. S3 + R2 enabled, both answer: good; the call is a ListObjectsV2 with MaxKeys=1 and nothing else.
    $ffHealthWith(['fluxfiles_disks' => ['local', 's3', 'r2'], 'fluxfiles_s3_bucket' => 'b', 'fluxfiles_r2_bucket' => 'c', 'fluxfiles_r2_account_id' => 'acc'], function () use ($ffHealthClient, $ok) {
        $log = [];
        $client = $ffHealthClient([$ok, $ok], $log);
        $builds = 0;
        FluxFilesSiteHealth::$diskManagerFactory = function () use ($client, &$builds) { $builds++; return new FfHealthDisks($client); };
        $r = FluxFilesSiteHealth::testStorage();
        assertEqual('good', $r['status']);
        assertEqual(['ListObjectsV2', 'ListObjectsV2'], array_column($log, 0), 'only listings, never a write');
        assertEqual([1, 1], array_map(fn ($c) => $c[1]['MaxKeys'], $log));
        assertEqual([5, 5], array_map(fn ($c) => $c[1]['@http']['connect_timeout'] ?? null, $log), 'bounded connect timeout');
        assertEqual([10, 10], array_map(fn ($c) => $c[1]['@http']['timeout'] ?? null, $log), 'bounded total timeout');
        assertEqual([0, 0], array_map(fn ($c) => $c[1]['@retries'] ?? null, $log), 'no retries');
        assertEqual('fluxfiles_storage', $r['test']);
        assertEqual('green', $r['badge']['color']);
        assertTrue(strpos($r['description'], 'S3 is reachable') !== false && strpos($r['description'], 'R2 is reachable') !== false, 'both disks listed');
        assertEqual('', $r['actions'], 'nothing to fix');
        // 2. Cached: a second call does not touch the storage.
        FluxFilesSiteHealth::testStorage();
        assertEqual(2, $builds, 'second call served from the transient');
        assertTrue(isset($GLOBALS['WP_TRANSIENTS']['fluxfiles_health_storage']), 'cached');
        // 3. Saving a disk setting clears it; an unrelated option does not.
        FluxFilesSiteHealth::onOptionChange('blogname');
        FluxFilesSiteHealth::onOptionChange('fluxfiles_ai_model');
        assertTrue(isset($GLOBALS['WP_TRANSIENTS']['fluxfiles_health_storage']), 'unrelated options keep the cache');
        foreach (['fluxfiles_disks', 'fluxfiles_s3_secret', 'fluxfiles_r2_endpoint', 'fluxfiles_sftp_host'] as $opt) {
            $GLOBALS['WP_TRANSIENTS']['fluxfiles_health_storage'] = ['x'];
            FluxFilesSiteHealth::onOptionChange($opt);
            assertTrue(!isset($GLOBALS['WP_TRANSIENTS']['fluxfiles_health_storage']), $opt . ' clears it');
        }
    });
    // 4. One disk fails: critical, with the error and a link to the Cloud tab.
    $ffHealthWith(['fluxfiles_disks' => ['local', 's3'], 'fluxfiles_s3_bucket' => 'b'], function () use ($ffHealthClient) {
        $log = [];
        $fail = new \Aws\S3\Exception\S3Exception('x', new \Aws\Command('ListObjectsV2'), ['code' => 'InvalidAccessKeyId', 'message' => 'The AWS Access Key Id you provided does not exist']);
        $client = $ffHealthClient([$fail], $log);
        FluxFilesSiteHealth::$diskManagerFactory = fn () => new FfHealthDisks($client);
        $r = FluxFilesSiteHealth::testStorage();
        assertEqual('critical', $r['status']);
        assertEqual('red', $r['badge']['color']);
        assertTrue(strpos($r['description'], 'InvalidAccessKeyId') !== false, $r['description']);
        assertTrue(strpos($r['actions'], 'options-general.php?page=fluxfiles#cloud') !== false, 'link to the Cloud tab');
    });
    // 5. Enabled but nothing saved: recommended, and no storage call at all.
    $ffHealthWith(['fluxfiles_disks' => ['local', 'sftp'], 'fluxfiles_sftp_host' => ''], function () {
        FluxFilesSiteHealth::$diskManagerFactory = function () { throw new \RuntimeException('must not connect'); };
        $r = FluxFilesSiteHealth::testStorage();
        assertEqual('recommended', $r['status']);
        assertEqual('orange', $r['badge']['color']);
    });
    // 6. Local only: good, nothing to check.
    $ffHealthWith(['fluxfiles_disks' => ['local']], function () {
        FluxFilesSiteHealth::$diskManagerFactory = function () { throw new \RuntimeException('must not connect'); };
        $r = FluxFilesSiteHealth::testStorage();
        assertEqual('good', $r['status']);
        assertTrue(strpos($r['description'], 'Only local storage') !== false, 'local only text');
    });
    // 7. An SFTP disk lists the root through the filesystem (no S3 client).
    $ffHealthWith(['fluxfiles_disks' => ['local', 'sftp'], 'fluxfiles_sftp_host' => 'sftp.example.com'], function () {
        $root = sys_get_temp_dir() . '/ff-health-sftp-' . uniqid();
        $seen = null;
        FluxFilesSiteHealth::$diskManagerFactory = function (array $cfg) use ($root, &$seen) { $seen = $cfg; return new \FluxFiles\DiskManager(['sftp' => ['driver' => 'local', 'root' => $root]]); };
        // diskConfigs() hands the real sftp config; the factory stands in for the SFTP connection.
        assertEqual('good', FluxFilesSiteHealth::testStorage()['status']);
        assertEqual(5, $seen['sftp']['timeout'], 'SFTP connect timeout is bounded');
    });
});

test('Site Health AI: model lookup only (never a vision call), status mapping, TTL by verdict, cleared on save, no key in output', function () use ($ffHealthWith) {
    $key = 'sk-ant-SECRET-KEY-ABCDEF';
    $opts = ['fluxfiles_ai_provider' => 'claude', 'fluxfiles_ai_api_key' => $key, 'fluxfiles_ai_model' => 'claude-x', 'fluxfiles_ai_base_url' => ''];
    $remote = fn (int $code, string $body) => ['response' => ['code' => $code], 'headers' => [], 'body' => $body];
    $run = function ($remoteRes) use ($ffHealthWith, $opts, $key) {
        return $ffHealthWith($opts, function () use ($remoteRes, $key) {
            $GLOBALS['WP_REMOTE'] = $remoteRes;
            $GLOBALS['WP_REMOTE_CALL'] = null;
            $r = FluxFilesSiteHealth::testAi();
            [$url, $args] = $GLOBALS['WP_REMOTE_CALL'];
            assertTrue(strpos($url, '/models/') !== false && $args['method'] === 'GET' && !isset($args['body']), 'a GET model lookup, no body: ' . $url);
            assertTrue(strpos($url, '/messages') === false, 'never the vision endpoint');
            assertTrue(strpos($url . json_encode($r), 'SECRET-KEY') === false, 'no key in the URL or the output');
            return [$r, FluxFilesSiteHealth::probeAi()['ttl']];
        });
    };
    // ok -> good, 12 h
    [$r, $ttl] = $run($remote(200, '{"id":"claude-x","capabilities":{"image_input":{"supported":true}}}'));
    assertEqual('good', $r['status'], $r['description']); assertEqual(43200, $ttl); assertEqual('fluxfiles_ai', $r['test']);
    // deprecated -> recommended with the date
    [$r, $ttl] = $run($remote(200, '{"id":"claude-x","lifecycle":{"status":"deprecated","retires_at":"2027-02-01"}}'));
    assertEqual('recommended', $r['status']);
    assertTrue(strpos($r['description'], 'deprecated') !== false && strpos($r['description'], '2027-02-01') !== false, $r['description']);
    assertTrue(strpos($r['actions'], 'page=fluxfiles#ai') !== false, 'link to the AI tab');
    // retired -> critical, 12 h
    [$r, $ttl] = $run($remote(200, '{"id":"claude-x","lifecycle":{"status":"retired"}}'));
    assertEqual('critical', $r['status']); assertEqual(43200, $ttl);
    // bad key -> critical
    [$r, $ttl] = $run($remote(401, '{"error":{"type":"authentication_error","message":"invalid x-api-key ' . $key . '"}}'));
    assertEqual('critical', $r['status']);
    assertTrue(strpos($r['description'], 'rejected the API key') !== false, $r['description']);
    // rate limit / network -> recommended, 15 min
    [$r, $ttl] = $run($remote(429, '{"error":{"type":"rate_limit_error","message":"slow down"}}'));
    assertEqual('recommended', $r['status']); assertEqual(900, $ttl);
    [$r, $ttl] = $run(new RuntimeException('cURL error 28: timed out'));
    assertEqual('recommended', $r['status']); assertEqual(900, $ttl);
    // no model lookup on a custom endpoint -> good with the "cannot confirm" note
    $ffHealthWith(array_merge($opts, ['fluxfiles_ai_base_url' => 'https://93.184.216.34/v1']), function () {
        $GLOBALS['WP_REMOTE'] = ['response' => ['code' => 404], 'headers' => [], 'body' => 'nope'];
        $r = FluxFilesSiteHealth::testAi();
        assertEqual('good', $r['status'], $r['description']);
        assertTrue(strpos($r['description'], 'Test connection') !== false, $r['description']);
    });
    // cached, and dropped when the AI settings change (and only those)
    $ffHealthWith($opts, function () {
        $GLOBALS['WP_REMOTE'] = ['response' => ['code' => 200], 'headers' => [], 'body' => '{"id":"claude-x"}'];
        FluxFilesSiteHealth::testAi();
        $GLOBALS['WP_REMOTE'] = ['response' => ['code' => 401], 'headers' => [], 'body' => '{}'];
        assertEqual('good', FluxFilesSiteHealth::testAi()['status'], 'served from the transient');
        FluxFilesSiteHealth::onOptionChange('fluxfiles_s3_bucket');
        FluxFilesSiteHealth::onOptionChange('fluxfiles_ai_auto_tag');
        assertTrue(isset($GLOBALS['WP_TRANSIENTS']['fluxfiles_health_ai']), 'unrelated options keep the cache');
        foreach (['fluxfiles_ai_provider', 'fluxfiles_ai_api_key', 'fluxfiles_ai_model', 'fluxfiles_ai_base_url'] as $opt) {
            $GLOBALS['WP_TRANSIENTS']['fluxfiles_health_ai'] = ['x'];
            FluxFilesSiteHealth::onOptionChange($opt);
            assertTrue(!isset($GLOBALS['WP_TRANSIENTS']['fluxfiles_health_ai']), $opt . ' clears it');
        }
        assertEqual('critical', FluxFilesSiteHealth::testAi()['status'], 're-checked after the save');
    });
});

test('Site Health: a pending marker stops concurrent probes; manual tests drop the cached verdict and audit disk_doctor', function () use ($ffHealthWith, $ffAjax) {
    $ffHealthWith(['fluxfiles_disks' => ['local', 's3'], 'fluxfiles_s3_bucket' => 'b'], function () {
        $calls = 0;
        FluxFilesSiteHealth::$diskManagerFactory = function () use (&$calls) { $calls++; throw new \RuntimeException('down'); };
        $GLOBALS['WP_TRANSIENTS'][FluxFilesSiteHealth::STORAGE_PENDING] = 1;
        $r = FluxFilesSiteHealth::testStorage();
        assertEqual(0, $calls, 'no probe while another request is probing');
        assertEqual('recommended', $r['status']);
        assertTrue(!isset($GLOBALS['WP_TRANSIENTS'][FluxFilesSiteHealth::STORAGE_TRANSIENT]), 'nothing cached from the pending answer');
        unset($GLOBALS['WP_TRANSIENTS'][FluxFilesSiteHealth::STORAGE_PENDING]);
        assertEqual('critical', FluxFilesSiteHealth::testStorage()['status']);
        assertEqual(1, $calls);
        assertTrue(!isset($GLOBALS['WP_TRANSIENTS'][FluxFilesSiteHealth::STORAGE_PENDING]), 'pending marker released');
    });
    require_once __DIR__ . '/../includes/FluxFilesAdmin.php';
    $admin = (new ReflectionClass('FluxFilesAdmin'))->newInstanceWithoutConstructor();
    $keepReq = $_REQUEST; $keepPost = $_POST;
    $root = sys_get_temp_dir() . '/ff-health-aud-' . uniqid();
    try {
        $ffHealthWith(['fluxfiles_s3_bucket' => 'b', 'fluxfiles_disks' => ['local'], '_test_user_id' => 9611], function () use ($admin, $ffAjax, $root) {
            FluxFilesSiteHealth::$diskManagerFactory = fn (array $cfg) => new \FluxFiles\DiskManager(['s3' => ['driver' => 'local', 'root' => $root]]);
            $GLOBALS['WP_TRANSIENTS'][FluxFilesSiteHealth::STORAGE_TRANSIENT] = ['status' => 'critical', 'disks' => []];
            $_REQUEST = ['_wpnonce' => 'nonce-fluxfiles_test_disk']; $_POST = ['disk' => 's3'];
            assertTrue($ffAjax(fn () => $admin->ajaxTestDisk())->ok, 'test ran');
            assertTrue(!isset($GLOBALS['WP_TRANSIENTS'][FluxFilesSiteHealth::STORAGE_TRANSIENT]), 'verdict dropped');
            $api = new FluxFilesApi();
            $prop = new ReflectionProperty($api, 'metaRepo');
            $prop->setAccessible(true);
            $entries = array_values(array_filter($prop->getValue($api)->readAudit('local', '9611'), fn ($e) => ($e['action'] ?? '') === 'disk_doctor'));
            assertTrue(count($entries) >= 1, 'disk_doctor audited for the WP user id');
            assertTrue(strpos(json_encode($entries[0]), 'disk=s3') !== false, json_encode($entries[0]));
        });
    } finally { $_REQUEST = $keepReq; $_POST = $keepPost; }
    $ffHealthWith(['fluxfiles_ai_provider' => 'claude', 'fluxfiles_ai_api_key' => 'k', 'fluxfiles_ai_base_url' => '', '_test_user_id' => 9612], function () use ($admin, $ffAjax) {
        $GLOBALS['WP_TRANSIENTS'][FluxFilesSiteHealth::AI_TRANSIENT] = ['status' => 'critical'];
        $GLOBALS['WP_REMOTE'] = ['response' => ['code' => 200], 'headers' => [], 'body' => '{"content":[{"type":"text","text":"ok"}]}'];
        $_REQUEST = ['_wpnonce' => 'nonce-fluxfiles_test_ai'];
        $ffAjax(fn () => $admin->ajaxTestAi());
        assertTrue(!isset($GLOBALS['WP_TRANSIENTS'][FluxFilesSiteHealth::AI_TRANSIENT]), 'AI verdict dropped');
    });
    $_REQUEST = $keepReq;
});

test('S3 endpoint is SSRF-checked on save (allowlist honoured, stored value kept); R2 account id is 32 hex; Cloud test hides raw connection errors', function () use ($ffHealthWith) {
    require_once __DIR__ . '/../includes/FluxFilesAdmin.php';
    $admin = (new ReflectionClass('FluxFilesAdmin'))->newInstanceWithoutConstructor();
    \FluxFiles\SsrfGuard::setAllowHosts('');
    try {
        $ffHealthWith(['fluxfiles_s3_endpoint' => 'https://old.example.com', 'fluxfiles_r2_account_id' => str_repeat('a', 32)], function () use ($admin) {
            $GLOBALS['WP_SETTINGS_ERRORS'] = [];
            assertEqual('https://old.example.com', $admin->sanitizeS3Endpoint('http://10.0.0.5:9000'), 'private IP refused, stored kept');
            assertEqual('https://old.example.com', $admin->sanitizeS3Endpoint('http://127.0.0.1:6379'), 'loopback refused');
            assertEqual('https://old.example.com', $admin->sanitizeS3Endpoint('http://localhost:9000'), 'localhost refused');
            assertEqual(3, count($GLOBALS['WP_SETTINGS_ERRORS']), 'one notice per refusal');
            assertEqual('fluxfiles_s3_endpoint', $GLOBALS['WP_SETTINGS_ERRORS'][0][0]);
            assertEqual('', $admin->sanitizeS3Endpoint(''), 'blank clears (AWS)');
            assertEqual('https://93.184.216.34:9000', $admin->sanitizeS3Endpoint('https://93.184.216.34:9000'), 'public address accepted');
            \FluxFiles\SsrfGuard::setAllowHosts('minio.internal');
            assertEqual('http://minio.internal:9000', $admin->sanitizeS3Endpoint('http://minio.internal:9000'), 'allow-listed host accepted');
            \FluxFiles\SsrfGuard::setAllowHosts('');
            // R2 account id
            $GLOBALS['WP_SETTINGS_ERRORS'] = [];
            $good = '0123456789abcdef0123456789ABCDEF';
            assertEqual(strtolower($good), $admin->sanitizeR2AccountId($good));
            foreach (['x@127.0.0.1:6379/#', 'abc', str_repeat('g', 32), str_repeat('a', 33)] as $bad) {
                assertEqual(str_repeat('a', 32), $admin->sanitizeR2AccountId($bad), 'refused: ' . $bad);
            }
            assertEqual(4, count($GLOBALS['WP_SETTINGS_ERRORS']));
            assertEqual('', $admin->sanitizeR2AccountId(''));
        });
    } finally { \FluxFiles\SsrfGuard::setAllowHosts(''); }
    $src = (string) file_get_contents(__DIR__ . '/../includes/FluxFilesAdmin.php');
    assertTrue(strpos($src, "'fluxfiles_s3_endpoint', ['type' => 'string', 'sanitize_callback' => [\$this, 'sanitizeS3Endpoint']") !== false, 'S3 endpoint sanitizer registered');
    assertTrue(strpos($src, "'sanitizeR2AccountId'") !== false, 'R2 account id sanitizer registered');
    // Raw cURL text never reaches the browser.
    $m = new ReflectionMethod('FluxFilesAdmin', 'publicError'); $m->setAccessible(true);
    $out = $m->invoke(null, 'cURL error 7: Failed to connect to 10.0.0.5 port 6379 after 3 ms: Connection refused');
    assertTrue(strpos($out, '10.0.0.5') === false && strpos($out, 'Could not connect') !== false, $out);
    assertEqual('Cannot write to the bucket.', $m->invoke(null, 'Cannot write to the bucket.'));
});

test('the media endpoint is core\'s MediaEndpoint with status_header() and X-Accel from the plugin\'s source', function () use ($ffPriv, $ffProp) {
    $api = new FluxFilesApi();
    $ep = $ffPriv($api, 'mediaEndpoint');
    assertTrue($ep instanceof FluxFilesMediaEndpoint && $ep instanceof \FluxFiles\MediaEndpoint, 'subclass of the core class');
    assertEqual('', $ffProp($ep, 'xaccelBase'), 'no X-Accel by default');
    putenv('FLUXFILES_XACCEL=/protected/');
    try {
        assertEqual('/protected/', $ffProp($ffPriv($api, 'mediaEndpoint'), 'xaccelBase'), 'FLUXFILES_XACCEL reaches the endpoint');
    } finally {
        putenv('FLUXFILES_XACCEL');
    }
    $GLOBALS['WP_STATUS'] = [];
    $m = new ReflectionMethod($ep, 'status');
    $m->setAccessible(true);
    $m->invoke($ep, 429);
    assertEqual([429], $GLOBALS['WP_STATUS'], 'status() goes through status_header()');
});

test('media rate limits default to core\'s (stream 300/min, img 120/min); env and the plugin filter override', function () use ($ffPriv, $ffProp) {
    $limit = $ffProp($ffPriv(new FluxFilesApi(), 'mediaEndpoint'), 'rateLimit');
    $burn = function (string $bucket, int $n) use ($limit): int {
        $sub = 'rl-' . $bucket . '-' . uniqid();
        $ok = 0;
        for ($i = 0; $i < $n; $i++) { if ($limit($sub, $bucket, $bucket === 'stream' ? 300 : 120)) { $ok++; } }
        return $ok;
    };
    assertEqual(300, $burn('stream', 305), 'stream: 300 allowed, then limited');
    assertEqual(120, $burn('img', 125), 'img: 120 allowed, then limited');

    $_ENV['FLUXFILES_IMG_RATE_LIMIT'] = '3';
    try {
        assertEqual(3, $burn('img', 6), 'FLUXFILES_IMG_RATE_LIMIT overrides the default');
        add_filter('fluxfiles_rate_limit_img', fn ($v) => 2);
        assertEqual(2, $burn('img', 6), 'the plugin filter wins over the env');
        $GLOBALS['WP_FILTERS'] = [];
        add_filter('fluxfiles_rate_limit_img', fn ($v) => 0);
        assertEqual(6, $burn('img', 6), '<= 0 disables');
    } finally {
        unset($_ENV['FLUXFILES_IMG_RATE_LIMIT']);
        $GLOBALS['WP_FILTERS'] = [];
    }
});

test('/img composites the preview watermark overlay through the proxy (and a preview-only token never gets the clean original)', function () use ($secret, $ffPut, $ffPriv) {
    $dir = 'wm-' . uniqid();
    $img = imagecreatetruecolor(400, 300);
    imagefill($img, 0, 0, imagecolorallocate($img, 30, 120, 200));
    ob_start(); imagepng($img); $png = (string) ob_get_clean();
    $ffPut($dir . '/a.png', $png);

    $ep = $ffPriv(new FluxFilesApi(), 'mediaEndpoint');
    $serve = function (string $token, array $q = [], string $accept = 'image/webp') use ($ep): string {
        // The test's own output already started, so header() warns — irrelevant to the bytes.
        set_error_handler(static fn ($no, $str) => str_contains($str, 'headers already sent'));
        ob_start();
        try { $ep->image(['token' => $token] + $q, ['accept' => $accept]); }
        finally { $out = (string) ob_get_clean(); restore_error_handler(); }
        return $out;
    };
    $sub = 'wm-user-' . uniqid();
    $plain = $serve(\FluxFiles\ImageToken::mint('local', $dir . '/a.png', $sub, 60, $secret, 2000, 80), ['format' => 'webp']);
    $marked = $serve(\FluxFiles\ImageToken::mint('local', $dir . '/a.png', $sub, 60, $secret, 2000, 80,
        ['enabled' => true, 'type' => 'text', 'text' => 'CONFIDENTIAL', 'position' => 'center', 'opacity' => 0.8, 'font_size' => 40], false), ['format' => 'webp']);
    assertTrue(strncmp($plain, 'RIFF', 4) === 0 && strncmp($marked, 'RIFF', 4) === 0, 'both are WebP (no 415)');
    assertTrue($plain !== $marked, 'the overlay changed the pixels');

    // Accept: */* would be served the clean original by an unprotected endpoint; a watermarked token is forced to WebP.
    $wild = $serve(\FluxFiles\ImageToken::mint('local', $dir . '/a.png', $sub, 60, $secret, 2000, 80,
        ['enabled' => true, 'type' => 'text', 'text' => 'CONFIDENTIAL'], false), [], '*/*');
    assertTrue(strncmp($wild, 'RIFF', 4) === 0 && $wild !== $png, 'wildcard Accept never returns the clean original to a watermarked token');
    $dlOff = $serve(\FluxFiles\ImageToken::mint('local', $dir . '/a.png', $sub, 60, $secret, 2000, 80, null, false), [], '*/*');
    assertTrue(strncmp($dlOff, 'RIFF', 4) === 0, 'a no-download token is forced to WebP too');
});

test('a watermark_enabled plugin token arrives as a watermark config and forces preview-only', function () use ($ffAsUser) {
    $ffAsUser(9301, ['watermark_enabled' => true, 'watermark_text' => 'DRAFT'], function () {
        $c = \FluxFiles\JwtMiddleware::handle(substr($_SERVER['HTTP_AUTHORIZATION'], 7), (string) get_option('fluxfiles_secret'));
        assertTrue(is_array($c->watermark) && ($c->watermark['text'] ?? '') === 'DRAFT', 'watermark config arrives in Claims');
        assertTrue($c->allowDownload === false, 'core forces a watermarked token preview-only');
    });
});

test('the rate limiter lives in the database in BOTH storage modes (GET_LOCK, START TRANSACTION … COMMIT); never a file', function () use ($ffPriv) {
    global $wpdb;
    $keepDb = $wpdb ?? null;
    $wpdb = new FxRateWpdb();
    $api = new FluxFilesApi();
    $json = $ffPriv($api, 'limiter', [5, 5]);
    assertTrue($json instanceof FluxFilesRateLimiterStorage, 'json mode: the DB-backed limiter too (WordPress.org: no rate state on disk)');
    assertTrue(!class_exists(\FluxFiles\RateLimiterFileStorage::class, false), 'the file limiter class is never loaded by the plugin');
    for ($i = 0; $i < 5; $i++) { $json->check('u-json', 'read'); }
    try { $json->check('u-json', 'read'); $threw = null; } catch (\FluxFiles\ApiException $e) { $threw = $e->getHttpCode(); }
    assertEqual(429, $threw, 'json mode: the 6th read in the window is refused by the table limiter');

    $GLOBALS['WP_OPTIONS']['fluxfiles_storage_backend'] = 'db';
    $GLOBALS['WP_OPTIONS']['fluxfiles_db_version'] = FluxFilesDbSchema::VERSION;
    try {
        $wpdb = new WpdbSpy();
        $wpdb->passRate = false;
        $lim = $ffPriv($api, 'limiter', [5, 2]);
        assertTrue($lim instanceof FluxFilesRateLimiterStorage, 'db mode: the DB-backed limiter');
        $live = time();
        $wpdb->varQueue = [1];   // GET_LOCK granted
        $wpdb->resultsQueue = [[]];
        $lim->check('u1', 'write');
        $q = $wpdb->queries;
        assertTrue(str_contains($q[0] ?? '', 'GET_LOCK'), 'per-key named lock taken first');
        assertTrue(str_contains($q[1] ?? '', 'SELECT id, ts FROM `wp_fluxfiles_rate_limits`') && !str_contains($q[1], 'FOR UPDATE'), 'non-locking read of the key\'s hits, before the transaction');
        assertEqual('START TRANSACTION', $q[2] ?? null, 'transaction opened');
        assertTrue(str_contains($q[3] ?? '', 'INSERT INTO `wp_fluxfiles_rate_limits`'), 'hit recorded');
        assertEqual('COMMIT', $q[4] ?? null, 'committed');
        assertTrue(str_contains($q[5] ?? '', 'RELEASE_LOCK'), 'named lock released');
        assertTrue(!array_filter($q, fn ($x) => str_contains($x, 'ISOLATION')), 'no isolation-level change (unsupported under binlog_format=STATEMENT)');

        // expired hits are deleted by primary key, not counted
        $wpdb->queries = [];
        $wpdb->varQueue = [1];
        $wpdb->resultsQueue = [[['id' => 7, 'ts' => $live - 500], ['id' => 8, 'ts' => $live]]];
        $lim->check('u1', 'write');
        assertTrue(count(array_filter($wpdb->queries, fn ($x) => str_contains($x, 'DELETE FROM `wp_fluxfiles_rate_limits` WHERE id IN (7, 7, 7') && substr_count($x, '7') >= 50)) === 1, 'expired rows deleted by id in one chunked IN query');

        $wpdb->varQueue = [1];   // already at the write limit (2)
        $wpdb->resultsQueue = [[['id' => 1, 'ts' => $live], ['id' => 2, 'ts' => $live]]];
        try { $lim->check('u1', 'write'); $threw = null; }
        catch (\FluxFiles\ApiException $e) { $threw = [$e->getHttpCode(), $e->getErrorCode()]; }
        assertEqual([429, 'rate_limited'], $threw, 'over the limit -> 429 rate_limited');

        $wpdb->queries = [];
        $wpdb->varQueue = [0];   // GET_LOCK timed out: busy, not "schema missing"
        try { $lim->check('u1', 'write'); $threw = null; }
        catch (\FluxFiles\ApiException $e) { $threw = [$e->getHttpCode(), $e->getErrorCode()]; }
        assertEqual([429, 'rate_limited'], $threw, 'lock timeout -> 429, no fallback');
        assertTrue(!array_filter($wpdb->queries, fn ($x) => str_contains($x, 'START TRANSACTION')), 'no transaction after a lock timeout');

        $wpdb->varQueue = [1];   // reads have their own, higher limit (5)
        $wpdb->resultsQueue = [[['id' => 1, 'ts' => $live]]];
        $lim->check('u1', 'read');
    } finally {
        $wpdb = $keepDb;
        unset($GLOBALS['WP_OPTIONS']['fluxfiles_storage_backend'], $GLOBALS['WP_OPTIONS']['fluxfiles_db_version']);
    }
});

test('a missing/unusable rate_limits table degrades to transients (throttled log), never to a file, instead of a 500 on every call', function () {
    global $wpdb;
    $keepDb = $wpdb ?? null;
    $heal = new \ReflectionProperty(FluxFilesRateLimiterStorage::class, 'healTried');
    $heal->setValue(null, true); // skip the dbDelta self-heal
    $broken = new class extends WpdbSpy {
        public bool $passRate = false;
        public function query(string $sql)
        {
            $this->queries[] = $sql;
            return str_starts_with($sql, 'INSERT INTO `wp_fluxfiles_rate_limits`') ? false : 1;
        }

        public function get_var(string $sql)
        {
            $this->queries[] = $sql;
            return str_contains($sql, 'GET_LOCK') ? 1 : null;   // lock granted, table unusable
        }
    };
    $dir = sys_get_temp_dir() . '/ff-wp-rl-' . uniqid();
    @mkdir($dir, 0777, true);
    $errLog = ini_set('error_log', $dir . '/err.log');
    $keepT = $GLOBALS['WP_TRANSIENTS'];
    try {
        $wpdb = $broken;
        $lim = FluxFilesRateLimiterStorage::make(5, 1, 60);
        $lim->check('u-fb', 'write');                      // served by transients, no exception
        try { $lim->check('u-fb', 'write'); $threw = null; }
        catch (\FluxFiles\ApiException $e) { $threw = $e->getHttpCode(); }
        assertEqual(429, $threw, 'still rate limited through the fallback');
        assertTrue((bool) array_filter(array_keys($GLOBALS['WP_TRANSIENTS']), fn ($k) => str_starts_with((string) $k, 'fluxfiles_rl_')), 'the fallback counts in a transient');
        $log = (string) @file_get_contents($dir . '/err.log');
        assertEqual(1, substr_count($log, 'DB rate limiter unavailable'), 'logged once, not per request');
        $strict = new FluxFilesRateLimiterStorage(5, 1, 60);       // no fallback: fail closed as before
        try { $strict->check('u-fb', 'write'); $code = null; }
        catch (\FluxFiles\ApiException $e) { $code = $e->getHttpCode(); }
        assertEqual(500, $code, 'without a fallback it still fails closed');
    } finally {
        $wpdb = $keepDb;
        $GLOBALS['WP_TRANSIENTS'] = $keepT;
        ini_set('error_log', (string) $errLog);
        $heal->setValue(null, false);
    }
});

test('core\'s own limiters (share/intake pages, notice caps) are routed to the plugin table via RateLimiterFactory::useHost()', function () {
    $src = (string) file_get_contents(__DIR__ . '/../includes/FluxFilesPlugin.php');
    assertTrue(str_contains($src, 'RateLimiterFactory::useHost(') && str_contains($src, 'FluxFilesRateLimiterStorage::make('), 'registered in the plugin constructor');
    if (!method_exists(\FluxFiles\RateLimiterFactory::class, 'useHost')) {
        return; // run against an older core (the adapter floor guard): nothing to route
    }
    \FluxFiles\RateLimiterFactory::useHost(static fn (int $r, int $w, int $win) => FluxFilesRateLimiterStorage::make($r, $w, $win));
    try {
        assertTrue(\FluxFiles\RateLimiterFactory::make(3, 3, 86400) instanceof FluxFilesRateLimiterStorage, 'make() hands out the host limiter');
    } finally {
        \FluxFiles\RateLimiterFactory::useHost(null);
    }
});

test('the schema creates the rate_limits table', function () {
    $src = (string) file_get_contents(__DIR__ . '/../includes/FluxFilesDbSchema.php');
    assertTrue(strpos($src, 'fluxfiles_rate_limits') !== false && strpos($src, 'KEY identifier_bucket_ts (identifier(150),bucket,ts)') !== false && strpos($src, 'KEY bucket_ts (bucket,ts)') !== false, 'table + indexes');
    assertEqual('1.7.0', FluxFilesDbSchema::VERSION, 'schema version bumped so existing installs dbDelta it');
});

test('upgrading from schema 1.5.0 drops the re-prefixed indexes for dbDelta and removes the legacy rate-limit files', function () {
    global $wpdb;
    $keepDb = $wpdb;
    $keepOpt = $GLOBALS['WP_OPTIONS'];
    try {
        $root = FluxFilesPlugin::storagePath();
        @mkdir($root . '/rate_limit.d', 0777, true);
        file_put_contents($root . '/rate_limit.json', '{"epoch":1}');
        file_put_contents($root . '/rate_limit.d/abc.json', '{}');
        file_put_contents($root . '/keep-me.txt', 'user');
        $wpdb = new class extends FxRateWpdb {
            public array $log = [];
            public function query(string $sql) { $this->log[] = $sql; return parent::query($sql); }
            public function get_var(string $sql) { return str_starts_with($sql, 'SHOW INDEX') ? 'x' : parent::get_var($sql); }
        };
        $GLOBALS['WP_OPTIONS']['fluxfiles_db_version'] = '1.5.0';
        assertTrue(FluxFilesDbSchema::install(), 'upgrade succeeds');
        $drops = array_values(array_filter($wpdb->log, fn ($q) => str_contains($q, 'DROP INDEX')));
        assertTrue(in_array('ALTER TABLE `wp_fluxfiles_file_metadata` DROP INDEX `disk_owner`', $drops, true) && in_array('ALTER TABLE `wp_fluxfiles_rate_limits` DROP INDEX `identifier_bucket_ts`', $drops, true), 'old indexes dropped: ' . json_encode($drops));
        assertEqual(7, count($drops), 'exactly the re-prefixed indexes');
        assertTrue(!file_exists($root . '/rate_limit.json') && !file_exists($root . '/rate_limit.d'), 'legacy limiter files removed');
        assertTrue(is_file($root . '/keep-me.txt'), 'nothing else touched');

        $wpdb->log = [];
        FluxFilesDbSchema::install();
        assertEqual([], array_values(array_filter($wpdb->log, fn ($q) => str_contains($q, 'DROP INDEX'))), 'a current schema drops nothing');
        @unlink($root . '/keep-me.txt');
    } finally {
        $wpdb = $keepDb;
        $GLOBALS['WP_OPTIONS'] = $keepOpt;
    }
});

test('the schema is portable to every MySQL/MariaDB WordPress supports, and records its version only when the tables exist', function () {
    global $wpdb;
    $keepDb = $wpdb;
    $keepOpt = $GLOBALS['WP_OPTIONS'];
    $keepT = $GLOBALS['WP_TRANSIENTS'];
    try {
        $GLOBALS['FX_DBDELTA'] = [];
        $wpdb = new FxRateWpdb();
        $wpdb->charset = 'utf8';
        unset($GLOBALS['WP_OPTIONS']['fluxfiles_db_version']);
        assertTrue(FluxFilesDbSchema::install() === true, 'install reports success');
        $sql = implode("\n", $GLOBALS['FX_DBDELTA']);
        assertTrue(stripos($sql, ' JSON') === false, 'no JSON columns (MySQL < 5.7.8 / MariaDB < 10.2.7)');
        assertTrue(stripos($sql, 'utf8mb4_bin') === false && str_contains($sql, 'COLLATE utf8_bin'), 'binary collation follows the site charset');
        // Every index under 767 bytes at 4 bytes a character (no large-prefix MySQL 5.6).
        $cols = [];
        foreach (preg_split('/CREATE TABLE /', $sql) as $table) {
            preg_match_all('/^  (\w+) (?:varchar|char)\((\d+)\)/m', $table, $m, PREG_SET_ORDER);
            $len = [];
            foreach ($m as $c) { $len[$c[1]] = (int) $c[2]; }
            preg_match_all('/^  (?:PRIMARY|UNIQUE )?KEY\s+(?:\w+\s+)?\(([^)]*(?:\(\d+\))?[^)]*)\)/m', $table, $k);
            foreach ($k[1] as $def) {
                $bytes = 0;
                foreach (explode(',', $def) as $part) {
                    $part = trim($part);
                    if (preg_match('/^(\w+)\((\d+)\)$/', $part, $pm)) { $bytes += 4 * (int) $pm[2]; }
                    elseif (isset($len[$part])) { $bytes += 4 * $len[$part]; }
                    else { $bytes += 8; }
                }
                $cols[] = [$def, $bytes];
                assertTrue($bytes <= 767, "index ($def) is $bytes bytes");
            }
        }
        assertTrue(count($cols) >= 15, 'every index was checked');
        assertEqual(FluxFilesDbSchema::VERSION, $GLOBALS['WP_OPTIONS']['fluxfiles_db_version'] ?? null, 'version recorded');

        // A table that does not exist afterwards: no version, the reason kept, a retry throttle.
        $wpdb = new class extends FxRateWpdb {
            public function get_var(string $sql) { return str_starts_with($sql, 'SHOW TABLES LIKE') && str_contains($sql, 'trash') ? null : parent::get_var($sql); }
        };
        unset($GLOBALS['WP_OPTIONS']['fluxfiles_db_version']);
        assertTrue(FluxFilesDbSchema::install() === false, 'install reports the failure');
        assertTrue(!isset($GLOBALS['WP_OPTIONS']['fluxfiles_db_version']), 'version NOT recorded, so it is tried again');
        assertTrue(str_contains((string) ($GLOBALS['WP_OPTIONS']['fluxfiles_db_error'] ?? ''), 'wp_fluxfiles_trash'), 'the missing table is named for the admin notice');
        $GLOBALS['FX_DBDELTA'] = [];
        FluxFilesDbSchema::maybeUpgrade();
        assertEqual([], $GLOBALS['FX_DBDELTA'], 'no dbDelta on every request while the retry throttle is set');

        // The install mutex: a fresh lock makes a concurrent request skip; a stale one is taken over; it is always released.
        $GLOBALS['WP_TRANSIENTS'] = [];
        unset($GLOBALS['WP_OPTIONS']['fluxfiles_db_version']);
        $GLOBALS['WP_OPTIONS']['fluxfiles_db_installing'] = time();
        $GLOBALS['FX_DBDELTA'] = [];
        FluxFilesDbSchema::maybeUpgrade();
        assertEqual([], $GLOBALS['FX_DBDELTA'], 'a fresh install lock: no second dbDelta');
        $GLOBALS['WP_OPTIONS']['fluxfiles_db_installing'] = time() - 300;
        FluxFilesDbSchema::maybeUpgrade();
        assertTrue($GLOBALS['FX_DBDELTA'] !== [], 'a stale lock is taken over');
        assertTrue(!isset($GLOBALS['WP_OPTIONS']['fluxfiles_db_installing']), 'the lock is released');
    } finally {
        $wpdb = $keepDb;
        $GLOBALS['WP_OPTIONS'] = $keepOpt;
        $GLOBALS['WP_TRANSIENTS'] = $keepT;
    }
});

test('FluxFilesDbMetadataHandler is core\'s handler on FluxFilesWpdbExecutor, with no SQL of its own (docs/design/ONE-SQL-HANDLER-DESIGN.md)', function () {
    assertTrue(is_subclass_of(FluxFilesDbMetadataHandler::class, \FluxFiles\Db\DbMetadataHandler::class), 'extends core\'s handler');
    $own = [];
    foreach ((new ReflectionClass(FluxFilesDbMetadataHandler::class))->getMethods() as $m) {
        if ($m->getDeclaringClass()->getName() === FluxFilesDbMetadataHandler::class) { $own[] = $m->getName(); }
    }
    assertEqual(['__construct'], $own, 'only a constructor');
    $src = (string) file_get_contents(__DIR__ . '/../includes/FluxFilesDbMetadataHandler.php');
    assertTrue(str_contains($src, 'new FluxFilesWpdbExecutor(), $diskManager, false'), 'the $wpdb executor, no S3 breadcrumb');
    assertTrue(!preg_match('/\$wpdb|\bSELECT\b|\bINSERT\b|\bUPDATE\b|\bDELETE\b/', $src), 'no SQL or $wpdb left in the handler');
});

test('readAuditWindow(): SQL narrowed by actor/since/limit through the trait, rows mapped and re-ordered', function () {
    $spy = new WpdbSpy();
    $spy->resultsQueue[] = [   // newest first, as ORDER BY id DESC returns them
        ['owner' => 'u', 'action' => 'b', 'file_key' => 'k2', 'ip' => null, 'user_agent' => null, 'detail' => null, 'created_at' => '200', 'prev_hash' => null, 'entry_hash' => null],
        ['owner' => 'u', 'action' => 'a', 'file_key' => 'k1', 'ip' => null, 'user_agent' => null, 'detail' => null, 'created_at' => '150', 'prev_hash' => null, 'entry_hash' => null],
    ];
    $h = makeWpDbHandler($spy);
    $rows = $h->readAuditWindow('local', 100, 5, 'u');
    $sql = $spy->queries[0];
    assertTrue(str_contains($sql, "disk = 'local'") && str_contains($sql, "owner = 'u'") && str_contains($sql, 'created_at >= 100')
        && str_contains($sql, 'ORDER BY id DESC LIMIT 5'), 'SQL: ' . $sql);
    assertEqual(['a', 'b'], array_column($rows, 'action'), 'limit query is flipped back to chronological order');
    assertEqual(150, $rows[0]['created_at'], 'created_at cast to int');

    $spy2 = new WpdbSpy();
    makeWpDbHandler($spy2)->readAudit('local');
    assertTrue(str_contains($spy2->queries[0], 'ORDER BY id ASC') && !str_contains($spy2->queries[0], 'LIMIT'), 'readAudit() = the whole window, oldest first');
});

test('refused writes / 403s are audited through core\'s AuditPolicy and the plugin keeps no copy', function () {
    $src = (string) file_get_contents(__DIR__ . '/../includes/FluxFilesApi.php');
    assertTrue(strpos($src, 'AuditPolicy::recordRefusedWrite(') !== false && strpos($src, 'AuditPolicy::recordDenied(') !== false, 'delegates');
    assertTrue(strpos($src, 'function auditDenied(') === false && strpos($src, 'function auditRefusedWrite(') === false, 'hand-written duplicates deleted');
    assertTrue(strpos($src, 'AuditPolicy::successEntry(') !== false, 'success entries come from AuditPolicy too');
});

test('multisite: each blog gets its own storage root + url; blog 1 cannot address blog 2', function () {
    // Single site: layout unchanged.
    $single = FluxFilesPlugin::diskConfigs()['local'];
    assertEqual(WP_CONTENT_DIR . '/uploads/fluxfiles/uploads', $single['root'], 'single-site root');
    assertEqual('http://wp.test/wp-content/uploads/fluxfiles/uploads', $single['url'], 'single-site url');
    assertEqual(WP_CONTENT_DIR . '/uploads/fluxfiles', FluxFilesPlugin::storagePath(), 'single-site storage path');

    $GLOBALS['WP_MULTISITE'] = true;
    try {
        $cfg = [];
        foreach ([1, 2] as $b) {
            $GLOBALS['WP_BLOG_ID'] = $b;
            $cfg[$b] = FluxFilesPlugin::diskConfigs()['local'];
            assertEqual(WP_CONTENT_DIR . "/uploads/fluxfiles/sites/{$b}", FluxFilesPlugin::storagePath(), "blog {$b} storage path");
            assertEqual(WP_CONTENT_DIR . "/uploads/fluxfiles/sites/{$b}/uploads", $cfg[$b]['root'], "blog {$b} root");
            assertEqual("http://wp.test/wp-content/uploads/fluxfiles/sites/{$b}/uploads", $cfg[$b]['url'], "blog {$b} url");
        }
        assertTrue($cfg[1]['root'] !== $cfg[2]['root'], 'roots differ');
        assertTrue(strpos($cfg[2]['root'] . '/', $cfg[1]['root'] . '/') !== 0, 'blog 2 root is not inside blog 1 root');
        assertTrue(strpos($cfg[1]['root'] . '/', $cfg[2]['root'] . '/') !== 0, 'blog 1 root is not inside blog 2 root');

        // Address blog 2's file through blog 1's disk: not reachable.
        $tmp = sys_get_temp_dir() . '/ffms-' . uniqid();
        $c1 = $cfg[1];
        $c1['root'] = $tmp . '/sites/1/uploads';
        mkdir($c1['root'], 0777, true);
        mkdir($tmp . '/sites/2/uploads', 0777, true);
        file_put_contents($tmp . '/sites/2/uploads/secret.txt', 'blog2');
        $d1 = (new \FluxFiles\DiskManager(['local' => $c1]))->disk('local');
        assertTrue(!$d1->fileExists('secret.txt'), 'blog 1 cannot see blog 2 file');
        $reachable = false;
        try { $reachable = $d1->fileExists('../../2/uploads/secret.txt'); } catch (\Throwable $e) { $reachable = false; }
        assertTrue(!$reachable, 'traversal into blog 2 is refused');
    } finally {
        $GLOBALS['WP_MULTISITE'] = false;
        $GLOBALS['WP_BLOG_ID'] = 1;
    }
});

test('multisite public links: a link resolves to the blog that minted it', function () {
    // Single site: no blog id in the URL, REST base is this site's, old links keep working.
    $u = FluxFilesPlugin::publicLinkUrl('share.html', 'tok');
    assertEqual('http://wp.test/wp-json/fluxfiles/v1/api/fm/share/page?token=tok', $u, 'single-site link is the REST page route');
    assertTrue(strpos($u, 'blog=') === false, 'single-site link carries no blog id');
    assertEqual('http://wp.test/wp-json/fluxfiles/v1/api/fm', FluxFilesPlugin::publicLinkRestBase(null), 'single-site base');
    assertEqual('http://wp.test/wp-json/fluxfiles/v1/api/fm', FluxFilesPlugin::publicLinkRestBase('2'), 'single-site ignores a blog param');

    $GLOBALS['WP_MULTISITE'] = true;
    try {
        $GLOBALS['WP_BLOG_ID'] = 2;
        foreach (['share.html' => 'share', 'intake.html' => 'intake'] as $page => $w) {
            $link = FluxFilesPlugin::publicLinkUrl($page, 'tok');
            // The REST URL is per blog, so the link needs no blog hint: it lands on blog
            // 2's own namespace, where blog 2's secret and storagePath() (sites/2) apply.
            assertEqual("http://wp.test/two/wp-json/fluxfiles/v1/api/fm/{$w}/page?token=tok", $link, "{$w} link minted on blog 2 is blog 2's REST page");
        }
        // The base-URL claim is the same link without a token.
        $base = FluxFilesPlugin::publicLinkUrl('share.html');
        assertEqual('http://wp.test/two/wp-json/fluxfiles/v1/api/fm/share/page', $base, 'base claim: blog 2 page, no token');

        // Request arrives at the main site (blog 1) for a blog-2 link: still blog 2.
        $GLOBALS['WP_BLOG_ID'] = 1;
        assertEqual('http://wp.test/two/wp-json/fluxfiles/v1/api/fm', FluxFilesPlugin::publicLinkRestBase('2'), 'resolved from the id, not the booted blog');
        // No blog param (a pre-1.0.4 link): the booted blog, as before.
        assertEqual('http://wp.test/wp-json/fluxfiles/v1/api/fm', FluxFilesPlugin::publicLinkRestBase(null), 'missing id = current blog');

        // Tampered / forged ids fail closed.
        foreach (['99', '0', '-1', '2 ', '2.0', '02', '2;3', 'abc', '1e1', '99999999999', '3' /* archived */] as $bad) {
            assertTrue(FluxFilesPlugin::publicLinkRestBase($bad) === null, "refused blog id '{$bad}'");
        }
        assertTrue(FluxFilesPlugin::publicLinkRestBase(['2']) === null, 'array id refused');
        // A host in the URL is never consulted: the base is derived from the site record.
        $_GET = ['blog' => '2', 'host' => 'evil.test'];
        assertTrue(strpos((string) FluxFilesPlugin::publicLinkRestBase('2'), 'evil.test') === false, 'host param has no effect');
        // Forging blog 1 on a blog-2 link only points the page at blog 1, whose own
        // secret rejects the signature; storage stays per site.
        $GLOBALS['WP_BLOG_ID'] = 2;
        $s2 = FluxFilesPlugin::storagePath();
        $GLOBALS['WP_BLOG_ID'] = 1;
        assertTrue($s2 !== FluxFilesPlugin::storagePath(), 'storage roots stay per-site');
    } finally {
        $_GET = [];
        $GLOBALS['WP_MULTISITE'] = false;
        $GLOBALS['WP_BLOG_ID'] = 1;
    }
});

test('public links: plain permalinks use ?rest_route= and the token is appended with &', function () {
    // rest_url() already carries a query string on plain permalinks; a naive "?token="
    // would corrupt the URL, so the token must be added with add_query_arg semantics.
    $GLOBALS['WP_PLAIN_PERMALINKS'] = true;
    try {
        $u = FluxFilesPlugin::publicLinkUrl('intake.html', 'tok');
        assertEqual('http://wp.test/?rest_route=/fluxfiles/v1/api/fm/intake/page&token=tok', $u, 'plain-permalink link');
        assertEqual('http://wp.test/?rest_route=/fluxfiles/v1/api/fm/share/page', FluxFilesPlugin::publicLinkUrl('share.html'), 'plain-permalink base has no token');
        assertEqual(1, substr_count($u, '?'), 'exactly one query string');
    } finally {
        unset($GLOBALS['WP_PLAIN_PERMALINKS']);
    }
});

test('public page redirect: a validated other blog -> 302 to its own REST page, bad blogs -> 404', function () {
    assertEqual([200, null], FluxFilesPlugin::publicPageRedirect('share', '2', 'tok'), 'single site ignores the hint');
    $GLOBALS['WP_MULTISITE'] = true;
    try {
        $GLOBALS['WP_BLOG_ID'] = 1;
        assertEqual([200, null], FluxFilesPlugin::publicPageRedirect('share', null, 'tok'), 'no hint serves here');
        assertEqual([200, null], FluxFilesPlugin::publicPageRedirect('share', '', 'tok'), 'empty hint serves here');
        assertEqual([200, null], FluxFilesPlugin::publicPageRedirect('share', '1', 'tok'), 'own blog serves here (no loop)');
        assertEqual([302, 'http://wp.test/two/wp-json/fluxfiles/v1/api/fm/share/page?token=a%2Bb'],
            FluxFilesPlugin::publicPageRedirect('share', '2', 'a+b'), 'other blog -> its REST page, token re-encoded');
        assertEqual([302, 'http://wp.test/two/wp-json/fluxfiles/v1/api/fm/intake/page'],
            FluxFilesPlugin::publicPageRedirect('intake', '2', ''), 'no token, intake');
        foreach (['99', '0', '-1', 'abc', '3' /* archived */, '2;3'] as $bad) {
            assertEqual([404, null], FluxFilesPlugin::publicPageRedirect('share', $bad, 'tok'), "bad blog '{$bad}' -> 404");
        }
        assertEqual([404, null], FluxFilesPlugin::publicPageRedirect('share', ['2'], 'tok'), 'array hint -> 404');
    } finally {
        $GLOBALS['WP_MULTISITE'] = false;
        $GLOBALS['WP_BLOG_ID'] = 1;
    }
});

test('licence seam: core resolves the plugin licence, NoLicense unless the filter supplies one', function () {
    $src = (string) file_get_contents(__DIR__ . '/../includes/FluxFilesPlugin.php');
    assertTrue(strpos($src, "ModuleRegistry::setLicenseResolver([self::class, 'license'])") !== false, 'resolver installed in the constructor');

    \FluxFiles\ModuleRegistry::setLicenseResolver([FluxFilesPlugin::class, 'license']);
    $GLOBALS['WP_FILTERS']['fluxfiles_license'] = [];
    try {
        $lic = \FluxFiles\ModuleRegistry::license();
        assertTrue($lic instanceof \FluxFiles\NoLicense, 'no add-on -> NoLicense, even with a stray key option or env');
        assertTrue(!$lic->licensed('share'), 'NoLicense entitles nothing');
        assertTrue(FluxFilesPlugin::license()->info() === (new \FluxFiles\NoLicense())->info(), 'info() is the NoLicense report');

        // The filter wins, but only for a real LicenseCheckInterface.
        $fake = new class implements \FluxFiles\LicenseCheckInterface {
            public function licensed(string $module): bool { return true; }
            public function status(): string { return 'active'; }
            public function info(): array { return ['status' => 'active', 'edition' => 'pro']; }
        };
        add_filter('fluxfiles_license', fn ($v) => $fake);
        assertTrue(FluxFilesPlugin::license() === $fake, 'filter result is used');
        assertTrue(\FluxFiles\ModuleRegistry::license() === $fake, 'and core sees it through the resolver');
        $GLOBALS['WP_FILTERS']['fluxfiles_license'] = [fn ($v) => 'nope'];
        assertTrue(FluxFilesPlugin::license() instanceof \FluxFiles\NoLicense, 'a non-checker filter value is ignored');
        $GLOBALS['WP_FILTERS']['fluxfiles_license'] = [function ($v) { throw new \RuntimeException('boom'); }];
        assertTrue(FluxFilesPlugin::license() instanceof \FluxFiles\NoLicense, 'a throwing filter fails closed');
    } finally {
        $GLOBALS['WP_FILTERS']['fluxfiles_license'] = [];
        \FluxFiles\ModuleRegistry::setLicenseResolver(null);
    }
});

test('first request on a site that never ran activation: uploads/ is created before protectStorage()', function () {
    // The API constructor must create <storagePath>/uploads itself: protectStorage()
    // returns early without it, so the deny files would only appear after the first write.
    $src = file_get_contents(__DIR__ . '/../includes/FluxFilesApi.php');
    $mk = strpos($src, "wp_mkdir_p(\$storagePath . '/uploads')");
    $pr = strpos($src, 'FluxFilesPlugin::protectStorage()');
    assertTrue($mk !== false && $pr !== false && $mk < $pr, 'uploads/ is created before protectStorage()');

    // And with uploads/ present, a fresh sub-site root gets its deny files at once.
    $GLOBALS['WP_MULTISITE'] = true;
    $GLOBALS['WP_BLOG_ID'] = 7;
    try {
        $root = FluxFilesPlugin::storagePath();
        assertTrue(!is_dir($root . '/uploads'), 'fresh site: nothing yet');
        wp_mkdir_p($root . '/uploads');
        FluxFilesPlugin::protectStorage();
        assertTrue(is_file($root . '/.htaccess') && is_file($root . '/uploads/.htaccess'), 'deny .htaccess written');
        assertTrue(is_file($root . '/uploads/index.php'), 'index.php written');
    } finally {
        $GLOBALS['WP_MULTISITE'] = false;
        $GLOBALS['WP_BLOG_ID'] = 1;
    }
});

test('the plugin build denies direct web access to the bundled public/ pages', function () {
    $build = file_get_contents(__DIR__ . '/../../../scripts/build-wordpress.sh');
    // No hidden .htaccess in the build (WordPress.org rejects hidden files); the directory
    // request is answered by public/index.php, which keeps its 403 for a direct hit.
    assertTrue(strpos($build, 'public/.htaccess') === false, 'no .htaccess is written into public/');
    assertTrue(strpos($build, '"$PLUGIN_DIR/public/index.php"') !== false && strpos($build, 'http_response_code(403)') !== false, '403 index.php');
    assertTrue(strpos($build, "defined('ABSPATH')") !== false, 'index.php has the ABSPATH guard');
    assertTrue(strpos($build, 'templates/ui-index.php') !== false && strpos($build, 'rm -f "$PLUGIN_DIR"/public/*.html') !== false,
        'the build turns the UI page into a guarded PHP template and removes public/*.html');
    // A direct HTTP hit on the template (ABSPATH undefined) must print nothing; the guard line
    // is the first line uiPageHtml() checks before it includes the template.
    $guard = (new ReflectionClassConstant(FluxFilesApi::class, 'UI_TEMPLATE_GUARD'))->getValue();
    $tpl = tempnam(sys_get_temp_dir(), 'ffui') . '.php';
    file_put_contents($tpl, $guard . "<html><body>SECRET-PAGE</body></html>");
    $out = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($tpl) . ' 2>&1');
    @unlink($tpl);
    assertEqual('', $out, 'the template exits without output when hit directly');
    // The REST page still renders (source tree: falls back to core/public/index.html).
    if (!defined('FLUXFILES_PLUGIN_DIR')) { define('FLUXFILES_PLUGIN_DIR', realpath(__DIR__ . '/..') . '/'); }
    // The printed handles: stand-ins that echo what WordPress would print.
    if (!function_exists('wp_print_inline_script_tag')) { function wp_print_inline_script_tag($js) { echo "<!--inline-script-->\n"; } }
    if (!function_exists('wp_print_styles')) { function wp_print_styles($h = false) { echo "<!--styles-->\n"; } }
    if (!function_exists('wp_print_scripts')) { function wp_print_scripts($h = false) { echo "<!--scripts-->\n"; } }
    $html = (new ReflectionMethod(FluxFilesApi::class, 'uiPageHtml'))->invoke(null);
    assertTrue(is_string($html) && stripos($html, '<html') !== false && strpos($html, 'ABSPATH') === false, 'uiPageHtml() returns the page without the guard');
    assertTrue(stripos($html, '<script') === false && stripos($html, 'rel="stylesheet"') === false && strpos($html, '<!--scripts-->') !== false && strpos($html, '<!--styles-->') !== false,
        'the page prints registered handles instead of literal script/stylesheet tags');
    // serveUiHtml() still reads the page from disk.
    $api = file_get_contents(__DIR__ . '/../includes/FluxFilesApi.php');
    assertTrue(strpos($api, "corePath('public')") !== false, 'serveUiHtml() still reads public/ from disk');
});

test('the build\'s template transform produces a page uiPageHtml() can include; RTL locales get dir on <html>', function () {
    $build = (string) file_get_contents(__DIR__ . '/../../../scripts/build-wordpress.sh');
    assertTrue(preg_match("/python3 - \"\\\$PLUGIN_DIR\\/public\\/index.html\".*?<<'PY'\n(.*?)\nPY\n/s", $build, $m) === 1, 'transform found in build-wordpress.sh');
    $core = __DIR__ . '/../../core/public/index.html';
    $tmp = sys_get_temp_dir() . '/ffui-' . bin2hex(random_bytes(4));
    mkdir($tmp);
    file_put_contents("$tmp/t.py", $m[1]);
    $out = shell_exec('python3 ' . escapeshellarg("$tmp/t.py") . ' ' . escapeshellarg($core) . ' ' . escapeshellarg("$tmp/ui-index.php") . ' 2>&1');
    assertTrue(is_file("$tmp/ui-index.php"), 'transform ran: ' . $out);
    if (!defined('FLUXFILES_PLUGIN_DIR')) { define('FLUXFILES_PLUGIN_DIR', realpath(__DIR__ . '/..') . '/'); }
    if (!function_exists('wp_print_inline_script_tag')) { function wp_print_inline_script_tag($js) { echo "<!--inline-script-->\n"; } }
    if (!function_exists('wp_print_styles')) { function wp_print_styles($h = false) { echo "<!--styles-->\n"; } }
    if (!function_exists('wp_print_scripts')) { function wp_print_scripts($h = false) { echo "<!--scripts-->\n"; } }
    $html = (new ReflectionMethod(FluxFilesApi::class, 'uiPageHtml'))->invoke(null, "$tmp/ui-index.php");
    assertTrue(is_string($html) && strpos($html, '<!--scripts-->') !== false && strpos($html, '<!--styles-->') !== false && strpos($html, '<!--inline-script-->') !== false && strpos($html, 'ABSPATH') === false, 'the built template includes and prints the handles');
    assertTrue(stripos($html, '<script') === false, 'no literal script tag in the included page');
    @unlink("$tmp/t.py"); @unlink("$tmp/ui-index.php"); @rmdir($tmp);
    // The lang route: `?ns=` answers only those namespaces (core's I18n::subset).
    $lang = static fn(array $query) => (new FluxFilesApi())->serveLangMessages(new WP_REST_Request([], $query));
    $some = $lang(['locale' => 'vi', 'ns' => 'retention'])->get_data()['data']['messages'] ?? [];
    assertTrue(isset($some['retention']['rule_delete']), 'the asked namespace, whole');
    assertTrue(isset($lang(['locale' => 'vi'])->get_data()['data']['messages']['common']), 'no ns → the whole file');
    assertEqual('no-cache, must-revalidate', $lang(['locale' => 'vi', 'ns' => 'retention'])->get_headers()['Cache-Control'] ?? null, 'revalidated on every use');
    if (method_exists(\FluxFiles\I18n::class, 'parseNs')) {   // a core at the floor knows whole files only
        assertEqual(['retention', '_meta'], array_keys($some), 'only the asked namespace');
        assertEqual(400, $lang(['locale' => 'vi', 'ns' => '../en'])->get_status(), 'a path is refused');
    }
    // N6: core's tag is <html lang="en" translate="no">; the locale must land on it.
    $i18n = new \FluxFiles\I18n(FluxFilesPlugin::corePath('lang'), 'ar');
    assertEqual('rtl', $i18n->direction(), 'ar is RTL');
    $page = FluxFilesApi::applyUiLocale('<html lang="en" translate="no"><head>', $i18n->locale(), $i18n->direction());
    assertEqual('<html lang="ar" dir="rtl" translate="no"><head>', $page, 'lang + dir land on core\'s real <html> tag');
    $core = (string) file_get_contents($core);
    assertTrue(strpos(FluxFilesApi::applyUiLocale($core, 'ar', 'rtl'), 'dir="rtl"') !== false, 'dir applied to core\'s actual page');
});

test('UI page: our loader handles survive other plugins\' src/tag filters, other handles and other pages do not', function () {
    $saved = $GLOBALS['WP_FILTERS'];
    $base = [];
    foreach (['script_loader_src', 'style_loader_src', 'script_loader_tag', 'style_loader_tag'] as $h) { $base[$h] = count($saved[$h] ?? []) + 1; }
    // A hostile optimiser: strips the query string, forces async, rewrites the tag.
    $strip = static fn($src, $handle = '') => explode('?', (string) $src)[0];
    $mangle = static fn($tag, $handle = '') => str_replace(' defer', ' async', '[opt]' . $tag);
    foreach (['script_loader_src', 'style_loader_src'] as $h) { add_filter($h, $strip, PHP_INT_MAX, 2); }
    foreach (['script_loader_tag', 'style_loader_tag'] as $h) { add_filter($h, $mangle, PHP_INT_MAX, 2); }
    // Stand-in for WP's printer: filter src, build a tag from it, filter the tag.
    $print = static function (string $handle, string $kind): string {
        $src = apply_filters($kind . '_loader_src', 'http://wp.test/assets/fm.js?ver=abc123', $handle);
        return apply_filters($kind . '_loader_tag', '<x defer src="' . $src . '">', $handle, $src);
    };
    $guard = new ReflectionMethod(FluxFilesApi::class, 'withUiLoaderGuards');
    $inside = $guard->invoke(null, static fn() => [
        $print('fluxfiles-ui-fm', 'script'), $print('fluxfiles-ui-alpine', 'script'), $print('fluxfiles-ui', 'style'),
        $print('other-plugin', 'script'),
    ]);
    foreach ([0, 1, 2] as $i) {
        assertTrue(strpos($inside[$i], '?ver=abc123') !== false && strpos($inside[$i], ' defer') !== false && strpos($inside[$i], 'async') === false && strpos($inside[$i], '[opt]') === false,
            'our handle keeps src ?ver= and defer: ' . $inside[$i]);
    }
    assertTrue(strpos($inside[3], '?ver') === false && strpos($inside[3], 'async') !== false, 'another plugin\'s handle is still optimised: ' . $inside[3]);
    // After the page is printed, nothing of ours is left registered and the hostile filter still applies to everything.
    $after = $print('fluxfiles-ui-fm', 'script');
    assertTrue(strpos($after, '?ver') === false && strpos($after, 'async') !== false, 'outside the UI page the filters are not touched: ' . $after);
    foreach (['script_loader_src', 'style_loader_src', 'script_loader_tag', 'style_loader_tag'] as $h) {
        assertEqual($base[$h], count($GLOBALS['WP_FILTERS'][$h]), "$h back to just the hostile filter");
    }
    // Filters are removed even when printing throws.
    try { $guard->invoke(null, static function () { throw new RuntimeException('boom'); }); } catch (RuntimeException $e) {}
    assertEqual($base['script_loader_tag'], count($GLOBALS['WP_FILTERS']['script_loader_tag']), 'filters removed after an exception');
    $GLOBALS['WP_FILTERS'] = $saved;
});

test('Site Health adds a FluxFiles section, escaped, with sensitive rows private and no secrets', function () use ($secret) {
    $GLOBALS['WP_OPTIONS']['fluxfiles_s3_bucket'] = 'leaky-bucket-name';
    $GLOBALS['WP_OPTIONS']['fluxfiles_s3_secret'] = 'LEAKY-S3-SECRET';
    $info = FluxFilesPlugin::siteHealthInfo(['wp-core' => ['label' => 'WordPress', 'fields' => []]]);
    assertTrue(isset($info['wp-core'], $info['fluxfiles']), 'existing sections kept, ours added');
    assertEqual('FluxFiles', $info['fluxfiles']['label']);
    $fields = $info['fluxfiles']['fields'];
    assertTrue(isset($fields['plugin_version']), 'plugin version row');
    foreach ($fields as $f) {
        assertTrue(isset($f['label'], $f['value']) && is_bool($f['private']), 'field shape');
        assertTrue(strpos($f['value'], '<') === false, 'values are escaped');
    }
    if (class_exists(\FluxFiles\AboutInfo::class)) {
        $private = array_filter($fields, static fn ($f) => $f['private']);
        $labels = array_column($private, 'label');
        assertTrue(in_array('Disks', $labels, true) && in_array('SSRF allow-hosts', $labels, true), 'disks + SSRF rows are private');
    }
    $blob = json_encode($info);
    foreach ([$secret, 'leaky-bucket-name', 'LEAKY-S3-SECRET'] as $needle) {
        assertTrue(strpos($blob, $needle) === false, "leaked {$needle}");
    }
    unset($GLOBALS['WP_OPTIONS']['fluxfiles_s3_bucket'], $GLOBALS['WP_OPTIONS']['fluxfiles_s3_secret']);
});

test('the plugin hooks Site Health debug_information', function () {
    $src = file_get_contents(__DIR__ . '/../includes/FluxFilesPlugin.php');
    assertTrue(strpos($src, "add_filter('debug_information', [self::class, 'siteHealthInfo'])") !== false, 'filter registered');
});

// ── Extension API (FLUXFILES_EXT_API = 1, packages/wordpress/HOOKS.md) ───────────

test('extension API: level constant, documented hooks and boot order', function () {
    $main = (string) file_get_contents(__DIR__ . '/../fluxfiles.php');
    assertTrue(preg_match("/define\('FLUXFILES_EXT_API', 1\);/", $main) === 1, 'FLUXFILES_EXT_API = 1 defined by fluxfiles.php');
    $hooks = (string) file_get_contents(__DIR__ . '/../HOOKS.md');
    foreach (['FLUXFILES_EXT_API', 'fluxfiles_loaded', 'fluxfiles_module_paths', 'fluxfiles_license', 'fluxfiles_api_boot',
              'fluxfiles_admin_sections', 'fluxfiles_edition_presets', 'fluxfiles_rest_routes'] as $h) {
        assertTrue(strpos($hooks, $h) !== false, "HOOKS.md documents {$h}");
    }
    $plug = (string) file_get_contents(__DIR__ . '/../includes/FluxFilesPlugin.php');
    assertTrue(strpos($plug, "add_action('plugins_loaded', [self::class, 'loaded'], 1)") !== false, 'booted at plugins_loaded priority 1');

    // Order: fluxfiles_module_paths (filter) -> autoloader registered -> fluxfiles_loaded (action).
    $dir = sys_get_temp_dir() . '/ffext-order-' . uniqid();
    mkdir($dir . '/ocr/src', 0777, true);
    $dir = (string) realpath($dir);   // module paths are canonicalised (macOS /var -> /private/var)
    $log = [];
    $ffInstance = new ReflectionProperty(FluxFilesPlugin::class, 'instance');
    $ffKeep = $ffInstance->getValue();
    $ffInstance->setValue(null, (new ReflectionClass(FluxFilesPlugin::class))->newInstanceWithoutConstructor());
    $GLOBALS['ffext_dir'] = $dir;
    $GLOBALS['WP_FILTERS']['fluxfiles_module_paths'] = [function ($paths) use (&$log, $dir) { $log[] = 'paths'; $paths[] = $dir; $paths[] = '/no/such/dir'; $paths[] = 42; return $paths; }];
    $GLOBALS['WP_ACTIONS']['fluxfiles_loaded'] = [function ($plugin) use (&$log) {
        $log[] = 'loaded:' . get_class($plugin);
        $log[] = in_array($GLOBALS['ffext_dir'] . '/', \FluxFiles\ModuleAutoloader::bases(), true) ? 'registered' : 'NOT-registered';
    }];
    try {
        FluxFilesPlugin::loaded();
        assertEqual(['paths', 'loaded:FluxFilesPlugin', 'registered'], $log, 'filter first, autoloader registered, then the action with the plugin instance');
        $bases = \FluxFiles\ModuleAutoloader::bases();
        assertTrue(in_array($dir . '/', $bases, true), 'a valid path is registered with the module autoloader');
        assertTrue(!in_array('/no/such/dir/', $bases, true), 'a missing directory is dropped');
        // Relative paths are refused; real paths are canonicalised.
        $rel = 'tests/../' . basename($dir);
        $GLOBALS['WP_FILTERS']['fluxfiles_module_paths'] = [fn () => [$rel, 'relative/dir', $dir . '/../' . basename($dir)]];
        \FluxFiles\ModuleAutoloader::reset();
        FluxFilesPlugin::loaded();
        $b = \FluxFiles\ModuleAutoloader::bases();
        assertEqual([rtrim((string) realpath($dir), '/') . '/'], $b, 'only the absolute path is registered, canonicalised');
        // No add-on: nothing registered, the action still fires.
        $GLOBALS['WP_FILTERS']['fluxfiles_module_paths'] = [];
        \FluxFiles\ModuleAutoloader::reset();
        $log = [];
        FluxFilesPlugin::loaded();
        assertEqual([], \FluxFiles\ModuleAutoloader::bases(), 'no add-on -> no module bases');
    } finally {
        $ffInstance->setValue(null, $ffKeep);
        $GLOBALS['WP_FILTERS']['fluxfiles_module_paths'] = [];
        $GLOBALS['WP_ACTIONS']['fluxfiles_loaded'] = [];
        \FluxFiles\ModuleAutoloader::reset();
        @rmdir($dir . '/ocr/src'); @rmdir($dir . '/ocr'); @rmdir($dir);
    }
});

test('extension API: fluxfiles_api_boot and fluxfiles_rest_routes fire with the documented arguments', function () {
    $seen = [];
    $GLOBALS['WP_ACTIONS']['fluxfiles_api_boot'] = [function ($api) use (&$seen) { $seen['boot'] = get_class($api); }];
    $GLOBALS['WP_ACTIONS']['fluxfiles_rest_routes'] = [function ($ns, $api) use (&$seen) { $seen['routes'] = [$ns, get_class($api)]; }];
    try {
        new FluxFilesApi();
        assertEqual('FluxFilesApi', $seen['boot'] ?? null, 'api_boot receives the API instance');
        if (!function_exists('register_rest_route')) { function register_rest_route(...$a) { return true; } }
        if (!function_exists('add_filter')) { function add_filter(...$a) { return true; } }
        FluxFilesApi::registerRoutes();
        assertEqual(['fluxfiles/v1', 'FluxFilesApi'], $seen['routes'] ?? null, 'rest_routes receives (namespace, api)');
    } finally {
        $GLOBALS['WP_ACTIONS']['fluxfiles_api_boot'] = [];
        $GLOBALS['WP_ACTIONS']['fluxfiles_rest_routes'] = [];
    }
    // The admin sections hook is the LAST thing registerSettings() does.
    $admin = (string) file_get_contents(__DIR__ . '/../includes/FluxFilesAdmin.php');
    assertTrue(strpos($admin, "do_action('fluxfiles_admin_sections', 'fluxfiles', 'fluxfiles');") !== false, 'admin sections hook present');
    assertTrue(strpos($admin, 'fluxfiles_license_key') === false && strpos($admin, 'MODULE_ENV') === false, 'no licence / engine settings in the free admin');
});

test('extension API: with no add-on a paid route answers 501 module_not_installed', function () {
    $keepAuth = $_SERVER['HTTP_AUTHORIZATION'];
    \FluxFiles\ModuleRegistry::setLicenseResolver([FluxFilesPlugin::class, 'license']);
    \FluxFiles\ModuleRegistry::register('ocr', 'FluxFiles\\Ocr\\DefinitelyMissingModule');
    try {
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . FluxFilesPlugin::generateToken(8801, ['claims' => ['allow_ocr' => true]]);
        $r = (new FluxFilesApi())->handleOcr(new WP_REST_Request(['disk' => 'local', 'path' => 'a.png']));
        assertEqual(501, $r->get_status(), 'paid route without the module -> 501');
        assertEqual('module_not_installed', $r->get_data()['error_code'] ?? null, 'module_not_installed');
    } finally {
        $_SERVER['HTTP_AUTHORIZATION'] = $keepAuth;
        \FluxFiles\ModuleRegistry::reset();
    }
});

test('WP.org review: the REST code reads the request object, not superglobals / php://input / the raw URI', function () {
    $dir = __DIR__ . '/../includes/';
    $api = (string) file_get_contents($dir . 'FluxFilesApi.php');
    assertTrue(strpos($api, 'php://input') === false, 'no php://input');
    assertTrue(!preg_match('/\$_(GET|POST|REQUEST|COOKIE)\b/', $api), 'no $_GET/$_POST/$_REQUEST/$_COOKIE in FluxFilesApi');
    assertTrue(strpos($api, 'REQUEST_URI') === false && strpos($api, 'REQUEST_METHOD') === false, 'no raw URI / method');
    assertTrue(!preg_match('/header\(\s*.Location/', $api), 'no raw Location header');
    assertTrue(strpos($api, 'wp_safe_redirect(') !== false, 'redirects go through wp_safe_redirect()');
    foreach (glob($dir . '*.php') as $f) {
        $src = (string) file_get_contents($f);
        assertTrue(strpos($src, 'sys_get_temp_dir') === false && strpos($src, 'tempnam(') === false, basename($f) . ': no PHP-level temp dir');
        // One sanctioned site: FluxFilesPlugin::emitRaw(), which sends a final document
        // (UI page, module page, JSON) after its Content-Type; no stream handles instead.
        $allowed = basename($f) === 'FluxFilesPlugin.php' ? 1 : 0;
        assertTrue(preg_match_all('/^\s*(echo|print)\s+\$/m', $src) <= $allowed, basename($f) . ': no echo of a bare variable outside emitRaw()');
    }
    $admin = (string) file_get_contents($dir . 'FluxFilesAdmin.php');
    assertTrue(strpos($admin, 'request_multiple') === false && strpos($admin, "'sslverify' => false") === false, 'the nginx self-probe is wp_remote_get with the loopback TLS filter only');
    assertTrue(strpos($admin, "apply_filters('https_local_ssl_verify', false)") !== false, 'TLS verification follows https_local_ssl_verify');
    // The route is whatever WP dispatches; with no query var there is no fallback to $_GET / the URI.
    $keep = [$_GET, $_SERVER['REQUEST_URI'] ?? null, $GLOBALS['wp'] ?? null];
    try {
        $_GET['rest_route'] = '/fluxfiles/v1/api/fm/list';
        $_SERVER['REQUEST_URI'] = '/wp-json/fluxfiles/v1/api/fm/list';
        $GLOBALS['wp'] = (object) ['query_vars' => []];
        assertEqual('', FluxFilesApi::restRoute(), 'no query var -> not a REST dispatch');
        $GLOBALS['wp']->query_vars['rest_route'] = 'fluxfiles/v1/x';
        assertEqual('/fluxfiles/v1/x', FluxFilesApi::restRoute());
    } finally {
        $_GET = $keep[0];
        if ($keep[1] === null) { unset($_SERVER['REQUEST_URI']); } else { $_SERVER['REQUEST_URI'] = $keep[1]; }
        if ($keep[2] === null) { unset($GLOBALS['wp']); } else { $GLOBALS['wp'] = $keep[2]; }
    }
});

test('claims() takes the Bearer from the request object first, then the server variable', function () {
    $keep = $_SERVER['HTTP_AUTHORIZATION'];
    $req = new class extends WP_REST_Request {
        public function get_header($name) { return 'Bearer ' . FluxFilesPlugin::generateToken(8123, ['perms' => ['read']]); }
    };
    try {
        $_SERVER['HTTP_AUTHORIZATION'] = '';
        $api = new FluxFilesApi();
        $m = new ReflectionMethod(FluxFilesApi::class, 'claims');
        $claims = $m->invoke($api, $req);
        assertEqual('8123', (string) $claims->userId, 'identity comes from the request header');
        assertEqual($req, (new ReflectionProperty(FluxFilesApi::class, 'lastRequest'))->getValue($api), 'the request is remembered for the refusal audit');
    } finally {
        $_SERVER['HTTP_AUTHORIZATION'] = $keep;
    }
});

test('the plugin hands core the WordPress temp dir, and boot checks run before vendor/autoload.php', function () {
    $plugin = (string) file_get_contents(__DIR__ . '/../includes/FluxFilesPlugin.php');
    assertTrue(strpos($plugin, 'TempDir::useHost(static fn (): string => untrailingslashit(get_temp_dir()))') !== false, 'TempDir::useHost(get_temp_dir())');
    $boot = (string) file_get_contents(__DIR__ . '/../fluxfiles.php');
    $req = strpos($boot, "require_once \$fluxfiles_autoloader;");
    foreach (['PHP_INT_SIZE !== 8', "extension_loaded", "'fileinfo'", 'FLUXFILES_MIN_PHP'] as $needle) {
        $at = strpos($boot, $needle);
        assertTrue($at !== false && $at < $req, "{$needle} is checked before the autoloader is required");
    }
});

test('public share/intake routes are registered only when their module is installed, each with the literal __return_true', function () {
    $src = wpRouteSource();
    $gate = static function (string $id) use ($src): string {
        $at = strpos($src, "ModuleRegistry::installed('{$id}')");
        assertTrue($at !== false, "{$id} gate exists");
        return substr($src, $at, strpos($src, "\n        }\n", $at) - $at);
    };
    $shareBlock = $gate('share');
    $intakeBlock = $gate('intake');
    assertTrue(strpos($shareBlock . $intakeBlock, "'/stream'") === false && strpos($shareBlock . $intakeBlock, "'/img'") === false, 'the media routes are outside both gates');
    assertEqual(4, substr_count($shareBlock, "'permission_callback' => '__return_true'"), 'share: 4 public routes inside its gate');
    assertEqual(3, substr_count($intakeBlock, "'permission_callback' => '__return_true'"), 'intake: 3 public routes inside its gate');
    assertTrue(strpos($shareBlock, '/intake/') === false && strpos($intakeBlock, '/share/') === false, 'each gate holds only its own routes');
});

test('extension API: a fake module via fluxfiles_module_paths + a fake licence via fluxfiles_license -> the paid route works', function () {
    $keepAuth = $_SERVER['HTTP_AUTHORIZATION'];
    $dir = sys_get_temp_dir() . '/ffext-mod-' . uniqid();
    mkdir($dir . '/ocr/src', 0777, true);
    file_put_contents($dir . '/ocr/src/OcrModule.php', '<?php
namespace FluxFiles\Ocr;
final class OcrModule implements \FluxFiles\ModuleInterface {
    public static function id(): string { return "ocr"; }
    public static function claim(): string { return "allow_ocr"; }
    public function run($fm, $dm, $claims, array $body): array { return ["text" => "hello from the add-on"]; }
}');
    $fake = new class implements \FluxFiles\LicenseCheckInterface {
        public function licensed(string $module): bool { return $module === 'ocr'; }
        public function status(): string { return 'active'; }
        public function info(): array { return ['status' => 'active']; }
    };
    \FluxFiles\ModuleRegistry::setLicenseResolver([FluxFilesPlugin::class, 'license']);
    $GLOBALS['WP_FILTERS']['fluxfiles_module_paths'] = [fn ($p) => array_merge($p, [$dir])];
    $ffInstance = new ReflectionProperty(FluxFilesPlugin::class, 'instance');
    $ffKeep = $ffInstance->getValue();
    try {
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . FluxFilesPlugin::generateToken(8802, ['claims' => ['allow_ocr' => true]]);
        // Module present, but no licence yet -> 402 (the licence gate is the add-on's to open).
        $ffInstance->setValue(null, (new ReflectionClass(FluxFilesPlugin::class))->newInstanceWithoutConstructor());
        FluxFilesPlugin::loaded();
        assertTrue(\FluxFiles\ModuleRegistry::installed('ocr'), 'the module is autoloaded from the add-on path');
        $r = (new FluxFilesApi())->handleOcr(new WP_REST_Request(['disk' => 'local', 'path' => 'a.png']));
        assertEqual(402, $r->get_status(), 'installed but unlicensed -> 402');
        $GLOBALS['WP_FILTERS']['fluxfiles_license'] = [fn ($v) => $fake];
        $r = (new FluxFilesApi())->handleOcr(new WP_REST_Request(['disk' => 'local', 'path' => 'a.png']));
        assertEqual(200, $r->get_status(), 'module + licence from the add-on -> 200: ' . json_encode($r->get_data()));
        assertEqual('hello from the add-on', $r->get_data()['data']['text'] ?? null, 'the add-on module ran');
    } finally {
        $ffInstance->setValue(null, $ffKeep);
        $_SERVER['HTTP_AUTHORIZATION'] = $keepAuth;
        $GLOBALS['WP_FILTERS']['fluxfiles_module_paths'] = [];
        $GLOBALS['WP_FILTERS']['fluxfiles_license'] = [];
        \FluxFiles\ModuleAutoloader::reset();
        \FluxFiles\ModuleRegistry::reset();
        @unlink($dir . '/ocr/src/OcrModule.php'); @rmdir($dir . '/ocr/src'); @rmdir($dir . '/ocr'); @rmdir($dir);
    }
});

// Keep LAST: this defines FLUXFILES_CORE_VERSION process-wide (a constant cannot be
// undefined), and the 'undefined -> null' assertion needs no earlier test to have set it.
test('bundled core version: the stamped constant feeds Site Health, and the build script stamps it', function () {
    assertEqual(null, FluxFilesPlugin::bundledCoreVersion(), 'undefined -> null');
    define('FLUXFILES_CORE_VERSION', '1.1.0');
    assertEqual('1.1.0', FluxFilesPlugin::bundledCoreVersion(), 'stamped value');
    $fields = FluxFilesPlugin::siteHealthInfo([])['fluxfiles']['fields'];
    assertEqual('1.1.0', $fields['bundled_core']['value'] ?? null, 'Site Health shows the bundled core');
    if (class_exists(\FluxFiles\AboutInfo::class)) {
        assertTrue(strpos((string) json_encode(array_column($fields, 'value')), '1.1.0 (env)') !== false, 'AboutInfo reports the stamped core version');
    }

    $main = (string) file_get_contents(__DIR__ . '/../fluxfiles.php');
    assertTrue(preg_match("/define\('FLUXFILES_CORE_VERSION', '[^']*'\);/", $main) === 1, 'placeholder defined in fluxfiles.php');
    $dir = sys_get_temp_dir() . '/ffstamp-' . uniqid();
    mkdir($dir);
    file_put_contents($dir . '/fluxfiles.php', $main);
    file_put_contents($dir . '/readme.txt', "Stable tag: 0.0.0\n");
    $p = proc_open(['python3', '-I', __DIR__ . '/../../../scripts/stamp-wp-version.py', $dir, '9.9.9', '7.8.9'],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    $rc = proc_close($p);
    $out = (string) file_get_contents($dir . '/fluxfiles.php');
    array_map('unlink', glob($dir . '/*'));
    rmdir($dir);
    assertEqual(0, $rc, 'stamp script succeeds');
    assertTrue(strpos($out, "define('FLUXFILES_CORE_VERSION', '7.8.9');") !== false, 'core version stamped');
    assertTrue(strpos($out, "define('FLUXFILES_VERSION', '9.9.9');") !== false, 'plugin version stamped');
});

// ── 1.1.3: no file-content editor, no chmod, no executable output from extraction ──
test('1.1.3: no token FluxFiles mints ever carries allow_code_edit or allow_chmod true', function () use ($secret) {
    $keepFilters = $GLOBALS['WP_FILTERS'];
    $check = function (string $label, string $token) use ($secret) {
        $p = \FluxFiles\JwtCompat::decode($token, $secret);
        assertTrue(empty($p->allow_code_edit), "{$label}: allow_code_edit");
        assertTrue(empty($p->allow_chmod), "{$label}: allow_chmod");
        $c = \FluxFiles\Claims::fromJwtPayload($p);
        assertEqual(false, $c->allowCodeEdit, "{$label}: decoded allowCodeEdit");
        assertEqual(false, $c->allowChmod, "{$label}: decoded allowChmod");
    };
    try {
        foreach ([null, 'viewer', 'editor', 'admin', 'superadmin'] as $role) {
            $o = $role === null ? [] : ['role' => $role];
            $check("role={$role}", FluxFilesPlugin::generateToken(81, $o));
            $check("role={$role} + overrides", FluxFilesPlugin::generateToken(81, $o + ['allow_code_edit' => true, 'allow_chmod' => true]));
            $check("role={$role} + claims", FluxFilesPlugin::generateToken(81, $o + ['claims' => ['allow_code_edit' => true, 'allow_chmod' => true]]));
            $check("role={$role} BYOB", FluxFilesPlugin::generateByobToken(81, [], $o + ['claims' => ['allow_code_edit' => true, 'allow_chmod' => true]]));
        }
        // The documented filter feeds the same overrides; it cannot re-enable either.
        $GLOBALS['WP_FILTERS']['fluxfiles_token_overrides'][] = fn ($o) => array_merge((array) $o, [
            'role' => 'admin', 'allow_code_edit' => true, 'allow_chmod' => true,
            'claims' => ['allow_code_edit' => true, 'allow_chmod' => true],
        ]);
        $check('tokenForCurrentUser + filter', FluxFilesPlugin::tokenForCurrentUser());
    } finally {
        $GLOBALS['WP_FILTERS'] = $keepFilters;
    }
});

test('1.1.3: archive extraction cannot produce php/phtml/.htaccess/.user.ini (core guards every entry)', function () use ($ffFileManager, $ffPut, $ffUploads) {
    if (!class_exists('ZipArchive')) { return; }
    $bad = ['shell.php', 'a.phtml', 'x.phar', '.htaccess', '.user.ini', 'sub/web.config', 'dir/shell.php.jpg', 'dir/.htaccess'];
    $keepCaps = $GLOBALS['WP_CAPS'];
    try {
        // Without unfiltered_html the allowed_ext list applies too; with it, only the built-in deny-lists stand between the archive and the disk.
        foreach ([false, true] as $unfiltered) {
            $GLOBALS['WP_CAPS']['unfiltered_html'] = $unfiltered;
            foreach (['admin', 'editor'] as $role) {
                $h = $ffFileManager(['role' => $role, 'perms' => ['read', 'write', 'delete'], 'owner_only' => false]);
                foreach ($bad as $entry) {
                    $dir = 'zdir-' . uniqid();
                    $abs = $ffPut($dir . '/a.zip', '');
                    $za = new ZipArchive();
                    $za->open($abs, ZipArchive::OVERWRITE);
                    $za->addFromString('ok.txt', 'fine');
                    $za->addFromString($entry, 'payload');
                    $za->close();
                    $threw = null;
                    try { $h->fm->extractZip('local', $dir . '/a.zip', $dir); }
                    catch (\FluxFiles\ApiException $e) { $threw = $e->getErrorCode(); }
                    $label = "{$role}/unfiltered=" . json_encode($unfiltered) . " '{$entry}'";
                    // Refused outright, or (a dotfile for a token without show_hidden) silently skipped: either way it never lands.
                    assertTrue($threw === null || in_array($threw, ['ext_dangerous', 'ext_not_allowed'], true), "{$label} (got " . json_encode($threw) . ')');
                    $landed = [];
                    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($ffUploads . '/' . $dir, FilesystemIterator::SKIP_DOTS)) as $f) {
                        $landed[] = substr($f->getPathname(), strlen($ffUploads . '/' . $dir) + 1);
                    }
                    assertTrue(!in_array($entry, $landed, true), "{$label}: not written (landed: " . json_encode($landed) . ')');
                    if ($threw !== null) {
                        assertEqual(['a.zip'], $landed, "{$label}: nothing extracted (pass 1 validates before any write)");
                    }
                }
            }
        }
    } finally {
        $GLOBALS['WP_CAPS'] = $keepCaps;
    }
});

// ── E-mail notices on WordPress: wp_mail by default ────────────────────────
if (interface_exists(\FluxFiles\Mail\MailTransportInterface::class)) {
    if (!function_exists('remove_action')) { function remove_action(...$a) { return true; } }
    if (!function_exists('remove_filter')) { function remove_filter($tag, $cb, $prio = 10) { foreach ($GLOBALS['WP_FILTERS'][$tag] ?? [] as $i => $f) { if ($f === $cb) { unset($GLOBALS['WP_FILTERS'][$tag][$i]); } } return true; } }
    if (!function_exists('wp_mail')) {
        function wp_mail($to, $subject, $message, $headers = '', $attachments = []) {
            // Like the real one: the From display name goes through the filter.
            $name = apply_filters('wp_mail_from_name', 'WordPress');
            $GLOBALS['WP_MAILS'][] = compact('to', 'subject', 'message', 'headers', 'name');
            return $GLOBALS['WP_MAIL_RESULT'] ?? true;
        }
    }

    test('notices: the default transport is wp_mail (no FluxFiles mail settings needed)', function () {
        $api = new FluxFilesApi();
        $why = null;
        $t = $api->mailer($why);
        assertTrue($t instanceof FluxFilesMailTransport, 'wp_mail transport');
        assertEqual('wp_mail', $t->name());
        assertEqual(null, $why);
    });

    test('notices: wp_mail gets the recipients, plain text, Reply-To, auto-reply suppression; the display name only for this send', function () {
        $GLOBALS['WP_MAILS'] = []; $GLOBALS['WP_MAIL_RESULT'] = true;
        (new FluxFilesMailTransport())->send(new \FluxFiles\Mail\MailMessage(['ops@acme.test', 'boss@acme.test'], 'New files', "a.pdf\nb.pdf", 'Công ty Acme', 'help@acme.test'));
        $m = $GLOBALS['WP_MAILS'][0];
        assertEqual(['ops@acme.test', 'boss@acme.test'], $m['to']);
        assertEqual("a.pdf\nb.pdf", $m['message']);
        assertTrue(in_array('Content-Type: text/plain; charset=UTF-8', $m['headers'], true), 'plain text');
        assertTrue(in_array('Reply-To: help@acme.test', $m['headers'], true), 'reply-to');
        assertTrue(in_array('Auto-Submitted: auto-generated', $m['headers'], true), 'auto-submitted');
        assertTrue(!preg_grep('/^From:/', $m['headers']), 'From left to WordPress / the SMTP plugin');
        assertEqual('Công ty Acme', $m['name'], 'display name applied');
        assertEqual('WordPress', apply_filters('wp_mail_from_name', 'WordPress'), 'filter removed after the send');
    });

    test('notices: FLUXFILES_MAIL_FROM → a bare-address From header; the name always goes through the filter (FROM_NAME is the fallback)', function () {
        $GLOBALS['WP_MAILS'] = []; $GLOBALS['WP_MAIL_RESULT'] = true;
        $t = new FluxFilesMailTransport('Notify@Acme.test', "Acme <Files>\r\nBcc: x@evil.test");
        $t->send(new \FluxFiles\Mail\MailMessage(['ops@acme.test'], 's', 't', 'Công ty Acme'));
        $t->send(new \FluxFiles\Mail\MailMessage(['ops@acme.test'], 's', 't'));
        [$a, $b] = $GLOBALS['WP_MAILS'];
        assertEqual(['From: notify@acme.test'], array_values(preg_grep('/^From:/', $a['headers'])), 'bare address, no folded/encoded name');
        assertEqual('Công ty Acme', $a['name'], 'the notice name wins');
        assertEqual('Acme <Files> Bcc: x@evil.test', $b['name'], 'FROM_NAME fallback, CR/LF flattened');
        assertTrue(!preg_grep('/Bcc/i', $b['headers']), 'nothing injected as a header');
        (new FluxFilesMailTransport('not an address'))->send(new \FluxFiles\Mail\MailMessage(['ops@acme.test'], 's', 't'));
        assertTrue(!preg_grep('/^From:/', $GLOBALS['WP_MAILS'][2]['headers']), 'an invalid FLUXFILES_MAIL_FROM is ignored');
        assertEqual('WordPress', $GLOBALS['WP_MAILS'][2]['name'], 'no name anywhere → the site default');
    });

    test('notices: FLUXFILES_MAIL_FROM as a real env var reaches the wp_mail transport even with $_ENV empty', function () {
        putenv('FLUXFILES_MAIL_FROM=envfrom@acme.test');
        try {
            $GLOBALS['WP_MAILS'] = [];
            (new FluxFilesApi())->mailer()->send(new \FluxFiles\Mail\MailMessage(['ops@acme.test'], 's', 't'));
            assertTrue(in_array('From: envfrom@acme.test', $GLOBALS['WP_MAILS'][0]['headers'], true), json_encode($GLOBALS['WP_MAILS'][0]['headers']));
        } finally {
            putenv('FLUXFILES_MAIL_FROM');
        }
    });

    test('notices: a failed wp_mail becomes a MailException (reported by /notify/test, never a fatal)', function () {
        $GLOBALS['WP_MAIL_RESULT'] = false;
        try {
            (new FluxFilesMailTransport())->send(new \FluxFiles\Mail\MailMessage(['a@acme.test'], 's', 't'));
            throw new \RuntimeException('expected a MailException');
        } catch (\FluxFiles\Mail\MailException $e) {
            assertTrue(str_contains($e->getMessage(), 'wp_mail'), $e->getMessage());
        } finally {
            $GLOBALS['WP_MAIL_RESULT'] = true;
        }
    });

    test('notices: an explicit provider in env / wp-config wins; the filter can replace or disable', function () {
        $api = new FluxFilesApi();
        $_ENV['FLUXFILES_MAIL_TRANSPORT'] = 'log';
        try {
            assertEqual('log', $api->mailer()->name(), 'explicit provider');
        } finally {
            unset($_ENV['FLUXFILES_MAIL_TRANSPORT']);
        }
        $keep = $GLOBALS['WP_FILTERS']['fluxfiles_mail_transport'] ?? null;
        $GLOBALS['WP_FILTERS']['fluxfiles_mail_transport'] = [fn () => null];
        try {
            $why = null;
            assertEqual(null, $api->mailer($why), 'disabled');
            assertTrue(str_contains((string) $why, 'filter'), (string) $why);
            $GLOBALS['WP_FILTERS']['fluxfiles_mail_transport'] = [fn () => 'junk'];
            assertTrue($api->mailer() instanceof FluxFilesMailTransport, 'junk from a filter falls back');
        } finally {
            if ($keep === null) { unset($GLOBALS['WP_FILTERS']['fluxfiles_mail_transport']); } else { $GLOBALS['WP_FILTERS']['fluxfiles_mail_transport'] = $keep; }
        }
    });

    test('notices: the notify routes and the public routes use the site transport, never the env-only factory', function () {
        $api = (string) file_get_contents(__DIR__ . '/../includes/FluxFilesApi.php');
        $notify = substr($api, strpos($api, 'private function notify('), 2500);
        assertEqual(0, substr_count($notify, 'MailTransportFactory::fromEnv'), 'no env-only factory in the notify routes');
        assertEqual(2, substr_count($notify, '$this->mailer('), 'both test and run use mailer()');
    });
}

test('audit 2026-12-06: on multisite only a super admin may change the JWT secret', function () {
    require_once __DIR__ . '/../includes/FluxFilesAdmin.php';
    $GLOBALS['WP_FIELDS'] = []; $GLOBALS['WP_SETTINGS'] = [];
    $keep = [$GLOBALS['WP_MULTISITE'], $GLOBALS['WP_CAPS'], $GLOBALS['WP_OPTIONS']['fluxfiles_secret']];
    $jwt = (string) $GLOBALS['WP_OPTIONS']['fluxfiles_secret'];
    try {
        $admin = (new ReflectionClass('FluxFilesAdmin'))->newInstanceWithoutConstructor();
        $admin->registerSettings();
        $san = static fn ($v) => ($GLOBALS['WP_SETTINGS']['fluxfiles_secret']['sanitize_callback'])($v);
        $new = 'attacker-chosen-secret-0123456789abcdef';

        $GLOBALS['WP_MULTISITE'] = true;
        $GLOBALS['WP_CAPS'] = ['manage_options' => true, 'upload_files' => true, 'read' => true];   // a sub-site admin
        $GLOBALS['WP_SETTINGS_ERRORS'] = [];
        assertEqual($jwt, $san($new), 'a site admin on a network cannot set the secret');
        assertEqual([['fluxfiles_secret', 'fluxfiles_secret_network']], $GLOBALS['WP_SETTINGS_ERRORS'], 'with a settings error');
        ob_start(); ($GLOBALS['WP_FIELDS']['fluxfiles_secret'])(); $html = (string) ob_get_clean();
        assertTrue(strpos($html, '<input') === false && strpos($html, 'super admin') !== false, 'no input field, a note instead');

        $GLOBALS['WP_CAPS']['manage_network_options'] = true;                                          // a super admin
        assertEqual($new, $san($new), 'a super admin can');
        $GLOBALS['WP_MULTISITE'] = false;
        unset($GLOBALS['WP_CAPS']['manage_network_options']);
        assertEqual($new, $san($new), 'single site: manage_options is enough (unchanged)');
    } finally {
        [$GLOBALS['WP_MULTISITE'], $GLOBALS['WP_CAPS'], $GLOBALS['WP_OPTIONS']['fluxfiles_secret']] = $keep;
    }
});

test('audit 2026-12-06: active-content clamp is applied to every incoming Bearer token too', function () {
    $keepCaps = $GLOBALS['WP_CAPS'];
    try {
        $GLOBALS['WP_CAPS'] = ['upload_files' => true, 'read' => true];
        $ext = FluxFilesPlugin::activeContentExtensions(null, 31);
        assertTrue(is_array($ext) && $ext !== [] && !in_array('svg', $ext, true) && !in_array('html', $ext, true), 'null (all) becomes a safe list');
        assertEqual(['jpg'], FluxFilesPlugin::activeContentExtensions(['jpg', 'svg', 'xhtml'], 31), 'an explicit list is clamped');
        assertEqual([], FluxFilesPlugin::activeContentExtensions(['svg'], 0), 'a token whose sub is not a WP user fails closed');
        $GLOBALS['WP_CAPS']['unfiltered_html'] = true;
        assertEqual(false, FluxFilesPlugin::activeContentExtensions(null, 1), 'unfiltered_html: left as is');
        assertEqual([], FluxFilesPlugin::activeContentExtensions(['svg'], 0), 'but never for sub 0, whatever the current user can do');
    } finally {
        $GLOBALS['WP_CAPS'] = $keepCaps;
    }
    $api = (string) file_get_contents(__DIR__ . '/../includes/FluxFilesApi.php');
    $claims = substr($api, strpos($api, 'private function claims('), 1800);
    assertTrue(strpos($claims, 'FluxFilesPlugin::activeContentExtensions($claims->allowedExt') !== false, 'claims() clamps allowedExt per request');
});

test('audit 2026-12-06: an Editor (admin preset) never gets the audit perm', function () use ($secret) {
    $keepUser = $GLOBALS['WP_OPTIONS']['_test_user_id'] ?? null;
    $keepCaps = $GLOBALS['WP_CAPS'];
    $keep = $GLOBALS['WP_OPTIONS']['fluxfiles_default_perms'] ?? null;
    try {
        $GLOBALS['WP_OPTIONS']['_test_user_id'] = 7;
        $GLOBALS['WP_OPTIONS']['fluxfiles_default_perms'] = ['read', 'write', 'delete', 'audit'];
        $GLOBALS['WP_CAPS'] = ['delete_others_posts' => true, 'upload_files' => true, 'read' => true];
        $p = \FluxFiles\JwtCompat::decode(FluxFilesPlugin::tokenForCurrentUser(), $secret);
        assertTrue(in_array('delete', $p->perms, true) && !in_array('audit', $p->perms, true), 'Editor: admin file perms, no audit');
        $GLOBALS['WP_CAPS']['manage_options'] = true;
        $p = \FluxFiles\JwtCompat::decode(FluxFilesPlugin::tokenForCurrentUser(), $secret);
        assertTrue(in_array('audit', $p->perms, true), 'Administrator still gets it');
    } finally {
        $GLOBALS['WP_OPTIONS']['_test_user_id'] = $keepUser;
        $GLOBALS['WP_CAPS'] = $keepCaps;
        $GLOBALS['WP_OPTIONS']['fluxfiles_default_perms'] = $keep;
    }
});

test('assets/fluxfiles.js (enqueued by the media modals) matches packages/sdk', function () {
    // The plugin ships its own copy of the browser SDK. It had drifted behind the SDK
    // (no e.source check, closed embedded managers on select: issue #309).
    $bundled = __DIR__ . '/../assets/fluxfiles.js';
    assertTrue(is_file($bundled), 'plugin ships assets/fluxfiles.js');
    $sdk = __DIR__ . '/../../sdk/fluxfiles.js';
    if (is_file($sdk)) {   // monorepo only
        assertTrue(hash_file('sha256', $sdk) === hash_file('sha256', $bundled), 'packages/wordpress/assets/fluxfiles.js is stale: cp packages/sdk/fluxfiles.js packages/wordpress/assets/');
    }
});

test('notify/test has its own 5/min bucket on top of the write bucket, as core does', function () use ($ffAsUser) {
    $ffAsUser(7861, ['rate_write' => 1000], function () {
        $api = new FluxFilesApi();
        $req = new WP_REST_Request([]);
        for ($i = 0; $i < 5; $i++) {
            assertTrue($api->handleNotifyTest($req)->get_status() !== 429, 'send ' . ($i + 1) . ' is not throttled');
        }
        assertEqual(429, $api->handleNotifyTest($req)->get_status(), 'sixth test send in the window -> 429');
    });
});

test('Bearer JWT: a deleted or demoted WordPress user no longer authenticates (wp_cap tokens only)', function () {
    $GLOBALS['WP_USERS'] = [8101 => true, 8102 => true];
    if (!function_exists('get_userdata')) {
        function get_userdata($id) { return !empty($GLOBALS['WP_USERS'][$id]) ? (object) ['ID' => $id] : false; }
    }
    $prevCaps = $GLOBALS['WP_CAPS'];
    $GLOBALS['WP_CAPS']['upload_files'] = true;
    $check = static function (string $token): mixed {
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
        return FluxFilesApi::checkAuth(new WP_REST_Request());
    };
    $capped = static fn (int $sub): string => FluxFilesPlugin::generateToken($sub, ['claims' => ['wp_cap' => 'upload_files']]);
    assertTrue($check($capped(8101)) === true, 'existing user with the capability passes');
    assertEqual('fluxfiles_user_gone', $check($capped(8999))->get_error_code(), 'deleted user -> fluxfiles_user_gone');
    // An explicit role/perms or BYOB token (no wp_cap) was never tied to the
    // capability: a Subscriber's viewer token, or an external numeric id, keeps working.
    assertTrue($check(FluxFilesPlugin::generateToken(8999, ['role' => 'viewer'])) === true, 'no wp_cap: unknown numeric sub is not re-checked');
    $GLOBALS['WP_CAPS']['upload_files'] = false;
    assertEqual('fluxfiles_user_forbidden', $check($capped(8102))->get_error_code(), 'demoted user -> fluxfiles_user_forbidden');
    assertTrue($check(FluxFilesPlugin::generateToken(8102, ['role' => 'viewer'])) === true, 'no wp_cap: explicit-role token is not re-checked');
    assertTrue($check(\FluxFiles\JwtCompat::encode(['sub' => 'headless-app', 'iat' => time(), 'exp' => time() + 300, 'jti' => bin2hex(random_bytes(4)),
        'disks' => ['local'], 'perms' => ['read']], (string) get_option('fluxfiles_secret', ''))) === true, 'a non-numeric sub (headless token) is left alone');
    $GLOBALS['WP_CAPS']['upload_files'] = true;
    $GLOBALS['WP_CURRENT_USER'] = $GLOBALS['WP_CURRENT_USER'] ?? null;
    $payload = json_decode(base64_decode(strtr(explode('.', FluxFilesPlugin::tokenForCurrentUser())[1], '-_', '+/')), true);
    assertEqual('upload_files', $payload['wp_cap'] ?? null, 'the implicit (shortcode/editor) token carries wp_cap');
    $GLOBALS['WP_CAPS'] = $prevCaps;
    unset($_SERVER['HTTP_AUTHORIZATION']);
});

test('checkAuth: the twin carries a valid Bearer, an invalid twin is refused, a valid Authorization wins over a bad twin', function () {
    $keep = [$_SERVER['HTTP_AUTHORIZATION'] ?? null, $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? null, $_SERVER['HTTP_X_FLUXFILES_AUTHORIZATION'] ?? null];
    unset($_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION']);
    $good = 'Bearer ' . FluxFilesPlugin::generateToken(8999, ['role' => 'viewer']);
    $_SERVER['HTTP_X_FLUXFILES_AUTHORIZATION'] = $good;
    assertTrue(FluxFilesApi::checkAuth(new WP_REST_Request()) === true, 'valid Bearer in the twin only is accepted');
    $_SERVER['HTTP_X_FLUXFILES_AUTHORIZATION'] = 'Bearer not.a.jwt';
    assertTrue(FluxFilesApi::checkAuth(new WP_REST_Request()) === false, 'invalid twin is refused');
    $_SERVER['HTTP_AUTHORIZATION'] = $good;
    assertTrue(FluxFilesApi::checkAuth(new WP_REST_Request()) === true, 'valid Authorization wins over a bad twin');
    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer not.a.jwt';
    $_SERVER['HTTP_X_FLUXFILES_AUTHORIZATION'] = $good;
    assertTrue(FluxFilesApi::checkAuth(new WP_REST_Request()) === false, 'a present (invalid) Authorization is never replaced by the twin');
    foreach (['HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION', 'HTTP_X_FLUXFILES_AUTHORIZATION'] as $i => $k) {
        if ($keep[$i] === null) { unset($_SERVER[$k]); } else { $_SERVER[$k] = $keep[$i]; }
    }
});

test('review 2026-12-11 A4: a token_overrides filter that replaces `claims` cannot drop wp_cap', function () {
    $prevCaps = $GLOBALS['WP_CAPS'] ?? [];
    $GLOBALS['WP_CAPS']['upload_files'] = true;
    $GLOBALS['WP_OPTIONS']['_test_user_id'] = 99;
    $GLOBALS['WP_FILTERS'] = [];
    add_filter('fluxfiles_token_overrides', function (array $o, int $userId) {
        $o['claims'] = ['brand_name' => 'Agency'];          // assigns instead of merging
        return $o;
    }, 10, 2);
    $payload = json_decode(base64_decode(strtr(explode('.', FluxFilesPlugin::tokenForCurrentUser())[1], '-_', '+/')), true);
    assertEqual('upload_files', $payload['wp_cap'] ?? null, 'wp_cap is put back after the filter');
    assertEqual('Agency', $payload['brand_name'] ?? null, 'the filter\'s own claims are kept');
    $GLOBALS['WP_FILTERS'] = [];
    add_filter('fluxfiles_token_overrides', function (array $o, int $userId) {
        $o['claims']['wp_cap'] = 'read';                    // a weaker capability
        return $o;
    }, 10, 2);
    $payload = json_decode(base64_decode(strtr(explode('.', FluxFilesPlugin::tokenForCurrentUser())[1], '-_', '+/')), true);
    assertEqual('upload_files', $payload['wp_cap'] ?? null, 'a filter cannot lower the capability either');
    $GLOBALS['WP_FILTERS'] = [];
    $GLOBALS['WP_CAPS'] = $prevCaps;
});

test('review 2026-12-11 A5: every handler error is the JSON envelope core sends (no fatal on a non-API error)', function () {
    $api = new FluxFilesApi();
    $fail = (new \ReflectionClass($api))->getMethod('failure');
    $fail->setAccessible(true);
    $r = $fail->invoke($api, new \TypeError('array given'));
    assertEqual(400, $r->get_status());
    assertEqual('invalid_param', $r->get_data()['error_code'] ?? null);
    $r = $fail->invoke($api, \League\Flysystem\PathTraversalDetected::forPath('../x'));
    assertEqual([400, 'name_invalid'], [$r->get_status(), $r->get_data()['error_code'] ?? null]);
    $r = $fail->invoke($api, new \RuntimeException('SQLSTATE[HY000] secret at /srv/x.php'));
    assertEqual(500, $r->get_status());
    assertEqual(['data' => null, 'error' => 'Internal server error', 'error_code' => 'server_error'], $r->get_data(), 'no internal detail leaks');
    $r = $fail->invoke($api, new \FluxFiles\ApiException('Nope', 409, 'name_conflict', ['name' => 'a']));
    assertEqual([409, 'name_conflict', ['name' => 'a']], [$r->get_status(), $r->get_data()['error_code'] ?? null, $r->get_data()['error_params'] ?? null]);
    $src = (string) file_get_contents(__DIR__ . '/../includes/FluxFilesApi.php');
    assertEqual(0, preg_match('/catch \(ApiException \$e\) \{\s*return \$this->error\(\$e->getMessage\(\), \$e->getHttpCode\(\), \$e->getErrorCode\(\), \$e->getErrorParams\(\)\);\s*\}(?!\s*catch)/', $src),
        'a handler that only catches ApiException (anything else would escape as a fatal)');
});

test('review 2026-12-11 A2: rate limits use core\'s per-tenant key and honour the env defaults', function () {
    $src = (string) file_get_contents(__DIR__ . '/../includes/FluxFilesApi.php');
    assertTrue(str_contains($src, '->check(\FluxFiles\RateLimiterFactory::keyFor($claims)'), 'generic buckets keyed per tenant');
    assertTrue(str_contains($src, 'self::userBucketLimit(\FluxFiles\RateLimiterFactory::keyFor($claims)'), 'dedicated buckets keyed per tenant');
    assertEqual(0, preg_match('/->check\(\$claims->userId|userBucketLimit\(\(string\) \$claims->userId/', $src), 'no userId-only key left');
    $def = (new \ReflectionClass(FluxFilesApi::class))->getMethod('defaultRateLimit');
    $def->setAccessible(true);
    putenv('FLUXFILES_RATE_LIMIT_READ=123');
    assertEqual(123, $def->invoke(null, 'read', 60), 'FLUXFILES_RATE_LIMIT_READ');
    putenv('FLUXFILES_RATE_LIMIT_READ');
    assertEqual(60, $def->invoke(null, 'read', 60), 'default when unset');
    $GLOBALS['WP_FILTERS'] = [];
    add_filter('fluxfiles_rate_limit_write', fn ($v) => 0);
    assertEqual(1, $def->invoke(null, 'write', 10), 'a filter cannot disable the budget below 1');
    $GLOBALS['WP_FILTERS'] = [];
    $a = \FluxFiles\RateLimiterFactory::keyFor(new \FluxFiles\Claims('1', ['read'], ['local'], 'tenant-a', 10, null, 0));
    $b = \FluxFiles\RateLimiterFactory::keyFor(new \FluxFiles\Claims('1', ['read'], ['local'], 'tenant-b', 10, null, 0));
    assertTrue($a !== $b, 'two tenants with user "1" get two buckets');
});

test('review 2026-12-11: an upload without a file answers no_file (localised in the UI)', function () {
    $src = (string) file_get_contents(__DIR__ . '/../includes/FluxFilesApi.php');
    assertTrue(str_contains($src, "throw new ApiException('No file uploaded', 400, 'no_file');"), 'no_file code');
});

// ══ Module dual path (docs/design/MODULE-CONTRACT-DESIGN.md, Transition step 5) ══
// The same request reaches a level-1 module by name and a level-2 module through its interface
// with a ModuleHost, and both record the same values. The level-1 half also runs against the
// core floor composer.json declares (scripts/check-adapter-core-floor.sh), where there is no
// ModuleHost at all: that is the proof the by-name fallback is intact.
require_once __DIR__ . '/module-dual-path-fixtures.php';

/**
 * The plugin's licence is the `fluxfiles_license` filter (FluxFilesPlugin::license()); core reads it
 * through the resolver. A test sets the filter, never the resolver, so the plugin's own path is the
 * one under test at every core (a core older than RequestLicense calls the plugin per gate).
 */
function dualLicense(?callable $filter): void
{
    $GLOBALS['WP_FILTERS']['fluxfiles_license'] = $filter === null ? [] : [$filter];
    \FluxFiles\ModuleRegistry::setLicenseResolver([FluxFilesPlugin::class, 'license']);
}

/** Run one module route of the plugin with $class registered as that module. */
function dualCall(array $route, string $class, ?array $tokenOver = null, ?callable $license = null): array
{
    global $ffAsUser;
    \FluxFiles\ModuleRegistry::reset();
    \FluxFiles\ModuleRegistry::register($route['id'], $class);
    dualLicense($license ?? static fn () => new \FxDual\LicAll());
    \FxDual\Rec::reset();
    try {
        return $ffAsUser(4242, ($tokenOver ?? $route['tok']) + ['rate_read' => 900, 'rate_write' => 900], function () use ($route) {
            $resp = (new FluxFilesApi())->{$route['wp']}(new WP_REST_Request($route['req']));
            return [$resp->get_status(), $resp->get_data(), \FxDual\Rec::normalized((string) get_option('fluxfiles_secret', ''))];
        });
    } finally {
        \FluxFiles\ModuleRegistry::reset();
        dualLicense(null);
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
        assertTrue(isset($body['data']), "{$r['label']} returns the module's data");
    }
});

test('dual path: a level-2 module gets a ModuleHost for the same request and records the same values', function () {
    if (!interface_exists(\FluxFiles\Module\WebhookEvents::class)) {
        return; // core older than the module API level: the plugin has only the by-name path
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
        assertEqual('4242', \FxDual\Rec::$hostUser, "{$r['label']}: the host carries the request's claims");
        assertEqual(1, \FxDual\Rec::$hostCalls, "{$r['label']}: dispatched through the interface exactly once");
    }
    assertTrue($n >= 20, "walked the level-2 routes ({$n})");
});

test('dual path: an installed module with neither the interface nor the method answers 501 module_update_required', function () {
    foreach (\FxDual\routes() as $r) {
        \FxDual\Bare::$id = $r['id'];
        [$status, $body] = dualCall($r, \FxDual\Bare::class);
        assertEqual(501, $status, "{$r['label']} status");
        assertEqual('module_update_required', $body['error_code'] ?? null, "{$r['label']} code");
        assertEqual($r['id'], $body['error_params']['module'] ?? null, "{$r['label']} names the module");
    }
});

test('dual path: the gate order is unchanged (not installed 501, unlicensed 402, the module never runs)', function () use ($ffAsUser) {
    $req = ['disk' => 'local', 'path' => 'a'];
    \FluxFiles\ModuleRegistry::reset();
    \FluxFiles\ModuleRegistry::register('versioning', 'FxDual\\DefinitelyMissing');
    $resp = $ffAsUser(4243, ['rate_read' => 900], fn () => (new FluxFilesApi())->handleVersions(new WP_REST_Request($req)));
    assertEqual(['module_not_installed', 501], [$resp->get_data()['error_code'] ?? null, $resp->get_status()], 'not installed');
    \FluxFiles\ModuleRegistry::reset();
    \FluxFiles\ModuleRegistry::register('versioning', \FxDual\L1Versioning::class);
    dualLicense(null);
    \FxDual\Rec::reset();
    try {
        $resp = $ffAsUser(4243, ['rate_read' => 900], fn () => (new FluxFilesApi())->handleVersions(new WP_REST_Request($req)));
        assertEqual(402, $resp->get_status(), 'unlicensed');
        assertEqual([], \FxDual\Rec::$calls, 'the module did not run');
    } finally {
        \FluxFiles\ModuleRegistry::reset();
        dualLicense(null);
    }
});

test('dual path: the licence is the plugin\'s own (filter), shared per request when core has RequestLicense', function () use ($ffAsUser) {
    $calls = 0;
    $lic = new \FxDual\LicAll();
    \FluxFiles\ModuleRegistry::reset();
    \FluxFiles\ModuleRegistry::register('versioning', \FxDual\L1Versioning::class);
    dualLicense(static function () use (&$calls, $lic) { $calls++; return $lic; });
    \FxDual\Rec::reset();
    try {
        $resp = $ffAsUser(4244, ['rate_read' => 900], fn () => (new FluxFilesApi())->handleVersions(new WP_REST_Request(['disk' => 'local', 'path' => 'a'])));
        assertEqual(200, $resp->get_status(), json_encode($resp->get_data()));
        // One resolution for the gate and the FileManager's lazy gates together.
        assertTrue($calls >= 1 && (!class_exists(\FluxFiles\RequestLicense::class) || $calls === 1), "resolved {$calls}x");
    } finally {
        \FluxFiles\ModuleRegistry::reset();
        dualLicense(null);
    }
});

test('dual path: a class with the interface but no declared level stays on the by-name path; a future level is refused', function () {
    if (!class_exists(\FxDual\ShareHalf::class)) {
        return; // core without the module interfaces
    }
    $list = ['label' => 'share list', 'id' => 'share', 'wp' => 'handleShareList', 'req' => ['disk' => 'local'], 'tok' => []];
    [$status, , $calls] = dualCall($list, \FxDual\ShareHalf::class);
    assertEqual(200, $status, 'status');
    assertEqual([['listShares', ['local']]], $calls, 'level 1 by name, the *WithHost twin never ran');
    [$status, $body, $calls] = dualCall($list, \FxDual\ShareFuture::class);
    assertEqual([501, 'core_update_required', []], [$status, $body['error_code'] ?? null, $calls], 'a module from the future does not run');
});

test('dual path: the on-demand virus scan takes the same scanPath at both levels, and 501s without it', function () {
    $r = ['label' => 'virus scan', 'id' => 'virus', 'wp' => 'handleVirusScan', 'req' => ['disk' => 'local', 'path' => 'nothing.txt'], 'tok' => ['allow_virus_scan' => true]];
    [$status, $body] = dualCall($r, \FxDual\BareVirus::class);
    assertEqual([501, 'module_update_required'], [$status, $body['error_code'] ?? null], 'bare module');
    foreach (array_filter([\FxDual\L1Virus::class, class_exists(\FxDual\L2Virus::class) ? \FxDual\L2Virus::class : null]) as $class) {
        [$status, $body] = dualCall($r, $class);
        assertTrue(($body['error_code'] ?? '') !== 'module_update_required' && $status !== 501, "{$class} passes the gate: " . json_encode($body));
    }
});

/** An upload of $name under a token that asks for scanning, with $class as the virus module. */
function dualUpload(string $class, string $name): array
{
    global $ffAsUser;
    \FluxFiles\ModuleRegistry::reset();
    \FluxFiles\ModuleRegistry::register('virus', $class);
    dualLicense(static fn () => new \FxDual\LicAll());
    \FxDual\Rec::reset();
    try {
        $tmp = tempnam(sys_get_temp_dir(), 'ffs');
        file_put_contents($tmp, 'scan-me-' . uniqid());
        return $ffAsUser(4245, ['allow_virus_scan' => true, 'prefix' => 'scanned', 'dedupe_uploads' => false, 'rate_write' => 900], function () use ($tmp, $name) {
            $r = (new FluxFilesApi())->handleUpload(new FfUploadRequest(['disk' => 'local', 'path' => ''], ['file' => ['name' => $name, 'type' => 'text/plain', 'tmp_name' => $tmp, 'error' => 0, 'size' => (int) filesize($tmp)]]));
            return [$r->get_status(), $r->get_data(), \FxDual\Rec::normalized('')];
        });
    } finally {
        \FluxFiles\ModuleRegistry::reset();
        dualLicense(null);
    }
}

test('dual path: scanning stays fail-closed through the plugin (a scanner that cannot scan refuses the write)', function () {
    $dir = FluxFilesPlugin::storagePath() . '/uploads/scanned/';
    foreach (array_filter([\FxDual\L1Virus::class, class_exists(\FxDual\L2Virus::class) ? \FxDual\L2Virus::class : null]) as $class) {
        $name = 'ok-' . substr(md5($class), 0, 6) . '.txt';
        [$status, $body, $calls] = dualUpload($class, $name);
        assertEqual(200, $status, "{$class} upload: " . json_encode($body));
        assertEqual(['scanPath'], array_column($calls, 0), "{$class} scanned the file it was handed");
        assertTrue(is_file($dir . $name), "{$class} stored the scanned file");
    }
    [$status, $body] = dualUpload(\FxDual\BareVirus::class, 'unscanned.txt');
    assertTrue($status >= 400, 'a scanner that cannot scan does not let the file through: ' . json_encode($body));
    assertTrue(!is_file($dir . 'unscanned.txt'), 'the file was not stored');
    if (interface_exists(\FluxFiles\Module\WebhookEvents::class)) {
        assertEqual([501, 'module_update_required'], [$status, $body['error_code'] ?? null], 'a clear 501, not a 500');
    }
});

test('dual path: a webhook reaches a level-1 module by name and a level-2 module with its ModuleHost', function () use ($ffAsUser) {
    if (!interface_exists(\FluxFiles\Module\WebhookEvents::class)) {
        return; // an old core names the webhooks class itself
    }
    $run = function (string $class) use ($ffAsUser): array {
        \FluxFiles\ModuleRegistry::reset();
        \FluxFiles\ModuleRegistry::register('webhooks', $class);
        dualLicense(static fn () => new \FxDual\LicAll());
        \FxDual\Rec::reset();
        try {
            return $ffAsUser(4246, ['allow_webhooks' => true, 'webhook_url' => 'https://hooks.acme.com/flux', 'prefix' => 'wh', 'rate_write' => 900], function () {
                $resp = (new FluxFilesApi())->handleMkdir(new WP_REST_Request(['disk' => 'local', 'path' => 'hook-' . uniqid()]));
                return [$resp->get_status(), \FxDual\Rec::normalized(''), \FxDual\Rec::$hostUser];
            });
        } finally {
            \FluxFiles\ModuleRegistry::reset();
            dualLicense(null);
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
    assertEqual('4246', $hostUser, 'the module got a working ModuleHost for this request');
    \FxDual\Bare::$id = 'webhooks';
    [$status] = $run(\FxDual\Bare::class);
    assertEqual(200, $status, 'a too-old webhooks module does not break the write');
});

test('dual path: the level-2 probe is true at the plugin\'s declared core floor', function () {
    $has = FluxFilesModuleBridge::coreHasHost();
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
    $r = ['label' => 'virus scan', 'id' => 'virus', 'wp' => 'handleVirusScan', 'req' => ['disk' => 'local', 'path' => 'nothing.txt'], 'tok' => ['allow_virus_scan' => true]];
    [$status, $body, $calls] = dualCall($r, \FxDual\L1Virus::class, null, static fn () => new \FluxFiles\NoLicense());
    assertEqual([402, []], [$status, $calls], 'unlicensed: ' . json_encode($body));
    [$status, $body, $calls] = dualCall($r, \FxDual\L1Virus::class, ['perms' => ['read', 'write']]);
    assertEqual([403, 'allow_virus_scan_forbidden', []], [$status, $body['error_code'] ?? null, $calls], 'claim missing');
    [$status, $body] = dualCall($r, 'FxDual\\DefinitelyMissing');
    assertEqual([501, 'module_not_installed'], [$status, $body['error_code'] ?? null], 'not installed');
});

test('dual path: the host carries the request\'s claims, the stream secret (as core), the mailer and an audit writer', function () {
    if (!interface_exists(\FluxFiles\Module\WebhookEvents::class)) {
        return;
    }
    $r = array_values(array_filter(\FxDual\routes(), static fn ($x) => $x['label'] === 'intake create'))[0];
    $r['req'] += ['request' => ['send_now' => true]];
    $expect = (new FluxFilesApi())->mailer();
    [$status, $body] = dualCall($r, \FxDual\L2Intake::class);
    assertEqual(200, $status, json_encode($body));
    assertEqual('4242', \FxDual\Rec::$hostUser, 'claims');
    assertEqual((string) get_option('fluxfiles_secret', ''), \FxDual\Rec::$hostSecret, 'secret (core parity: every route host)');
    assertEqual($expect === null ? null : get_class($expect), \FxDual\Rec::$hostMailer, 'mailer only because of request.send_now');
    $log = (string) @file_get_contents(FluxFilesPlugin::storagePath() . '/uploads/_fluxfiles/audit.jsonl');
    $hit = false;
    foreach (array_filter(explode("\n", $log)) as $line) {
        $row = json_decode($line, true);
        $hit = $hit || (($row['action'] ?? '') === 'dual_probe' && ($row['context']['user_id'] ?? '') === '4242');
    }
    assertTrue($hit, 'host audit() lands in the audit log as the request\'s user');
    $r['req'] = ['disk' => 'local', 'path' => 'in'];
    dualCall($r, \FxDual\L2Intake::class);
    assertEqual(null, \FxDual\Rec::$hostMailer, 'no mailer without send_now');
});

test('dual path: a webhook host that cannot be built never fails the write (best-effort)', function () {
    // An ai_auto_tag token with a corrupt AI option (a non-string key) makes fileManager() throw a TypeError.
    $keep = [$GLOBALS['WP_OPTIONS']['fluxfiles_ai_provider'] ?? null, $GLOBALS['WP_OPTIONS']['fluxfiles_ai_api_key'] ?? null];
    $GLOBALS['WP_OPTIONS']['fluxfiles_ai_provider'] = 'openai';
    $GLOBALS['WP_OPTIONS']['fluxfiles_ai_api_key'] = ['not', 'a', 'string'];
    $api = new FluxFilesApi();
    $claims = \FluxFiles\JwtMiddleware::handle(FluxFilesPlugin::generateToken(4247, ['allow_webhooks' => true, 'webhook_url' => 'https://hooks.acme.com/flux', 'ai_auto_tag' => true]), (string) get_option('fluxfiles_secret', ''));
    \FluxFiles\ModuleRegistry::register('webhooks', \FxDual\L1Webhooks::class);
    dualLicense(static fn () => new \FxDual\LicAll());
    try {
        $threw = false;
        try {
            (new ReflectionMethod($api, 'fileManager'))->invoke($api, $claims);
        } catch (\Throwable $e) {
            $threw = true;
        }
        assertTrue($threw, 'sanity: building the FileManager fails with this config');
        if (FluxFilesModuleBridge::coreHasHost()) { // only a core with ModuleHost builds one for the webhook
            (new ReflectionMethod($api, 'dispatchWebhook'))->invoke($api, $claims, 'mkdir', ['disk' => 'local', 'path' => 'a', 'name' => 'a']);
        }
        assertTrue(true, 'dispatchWebhook() did not throw');
    } finally {
        foreach (['fluxfiles_ai_provider' => $keep[0], 'fluxfiles_ai_api_key' => $keep[1]] as $k => $v) {
            if ($v === null) { unset($GLOBALS['WP_OPTIONS'][$k]); } else { $GLOBALS['WP_OPTIONS'][$k] = $v; }
        }
        \FluxFiles\ModuleRegistry::reset();
        dualLicense(null);
    }
});

echo "\n{$cyan}──────────────────────────────────────────────────{$reset}\n";
echo "  Total: " . ($passed + $failed) . "  {$green}Passed: {$passed}{$reset}  {$red}Failed: {$failed}{$reset}\n";
echo "{$cyan}──────────────────────────────────────────────────{$reset}\n\n";

exit($failed > 0 ? 1 : 0);
