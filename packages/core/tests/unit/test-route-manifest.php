<?php

/**
 * Route manifest, stage 1 (docs/design/ROUTE-MANIFEST-DESIGN.md): the table of every
 * `/api/fm/*` route must match what core's router serves (method AND path), what
 * AuditPolicy records for each mutating route, and the dedicated rate-limit buckets in
 * index.php. The adapters compare their own registrations in their smoke tests.
 *
 * Usage: php tests/unit/test-route-manifest.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use FluxFiles\AuditPolicy;
use FluxFiles\Http\Handlers\Registry;
use FluxFiles\Http\Route;
use FluxFiles\Http\RouteManifest;
use FluxFiles\ModuleRegistry;
use FluxFiles\PublicRoutes;

$passed = 0;
$failed = 0;
function test(string $n, callable $f): void
{
    global $passed, $failed;
    try { $f(); echo "  \033[32mPASS\033[0m {$n}\n"; $passed++; }
    catch (\Throwable $e) { echo "  \033[31mFAIL\033[0m {$n}: {$e->getMessage()}\n"; $failed++; }
}
function ok($c, string $m): void { if (!$c) throw new \RuntimeException($m); }

$index = (string) file_get_contents(__DIR__ . '/../../api/index.php');
$manifest = RouteManifest::all();
$key = static fn (Route $r): string => $r->method . ' ' . $r->path;

/**
 * What index.php serves, read from its conditions: `$method === X && $uri === P` (either
 * order), `$method === X && ($uri === P1 || …)`, `in_array($method, […]) && $uri === P`, the
 * lang/{locale} pattern, tus (POST /tus, HEAD|PATCH|DELETE /tus/{id}) and PublicRoutes::ROUTES.
 *
 * @return array<string,true>
 */
function coreRoutes(string $src): array
{
    $set = [];
    preg_match_all("#\\\$method === '([A-Z]+)' && \\\$uri === '(/api/fm/[^']+)'#", $src, $m, PREG_SET_ORDER);
    foreach ($m as $x) { $set[$x[1] . ' ' . $x[2]] = true; }
    preg_match_all("#\\\$uri === '(/api/fm/[^']+)' && \\\$method === '([A-Z]+)'#", $src, $m, PREG_SET_ORDER);
    foreach ($m as $x) { $set[$x[2] . ' ' . $x[1]] = true; }
    preg_match_all("#\\\$method === '([A-Z]+)' && \(([^)]*\\\$uri === '/api/fm/[^)]*)\)#", $src, $m, PREG_SET_ORDER);
    foreach ($m as $x) { preg_match_all("#'(/api/fm/[^']+)'#", $x[2], $ps); foreach ($ps[1] as $p) { $set[$x[1] . ' ' . $p] = true; } }
    preg_match_all("#in_array\(\\\$method, \[([^\]]+)\], true\) && \\\$uri === '(/api/fm/[^']+)'#", $src, $m, PREG_SET_ORDER);
    foreach ($m as $x) { preg_match_all("#'([A-Z]+)'#", $x[1], $ms); foreach ($ms[1] as $meth) { $set[$meth . ' ' . $x[2]] = true; } }
    if (str_contains($src, "preg_match('#^/api/fm/lang/([a-z]{2,5})\$#'")) { $set['GET /api/fm/lang/{locale}'] = true; }
    if (str_contains($src, "\$isTus = \$uri === '/api/fm/tus' || str_starts_with(\$uri, '/api/fm/tus/')")) {
        foreach (['POST /api/fm/tus', 'HEAD /api/fm/tus/{id}', 'PATCH /api/fm/tus/{id}', 'DELETE /api/fm/tus/{id}'] as $t) { $set[$t] = true; }
    }
    // Routes whose area moved to Http\Handlers are served through the Registry (stage 3).
    foreach (RouteManifest::all() as $r) {
        if (isset(Registry::HANDLERS[$r->op])) { $set[$r->method . ' ' . $r->path] = true; }
    }
    $publicMethods = ['info' => 'GET', 'unlock' => 'POST', 'file' => 'GET', 'upload' => 'POST', 'page' => 'GET'];
    foreach (PublicRoutes::ROUTES as $routes) {
        foreach ($routes as $kind => $path) { $set[($publicMethods[$kind] ?? '?') . ' ' . $path] = true; }
    }
    return $set;
}

echo "\n\033[36mRoute manifest (stage 1)\033[0m\n\n";

test('every row is well formed', function () use ($manifest, $key) {
    $seen = [];
    $ops = [];
    foreach ($manifest as $r) {
        $k = $key($r);
        ok(!isset($seen[$k]), "duplicate route {$k}");
        $seen[$k] = true;
        ok(!isset($ops[$r->op]), "duplicate op {$r->op}");
        $ops[$r->op] = true;
        ok(in_array($r->method, ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE'], true), "{$k}: method");
        ok(str_starts_with($r->path, '/api/fm/'), "{$k}: path");
        ok(in_array($r->auth, ['bearer', 'public', 'media', 'sso'], true), "{$k}: auth");
        ok($r->bucket === null || in_array($r->bucket, RouteManifest::BUCKETS, true), "{$k}: unknown bucket {$r->bucket}");
        ok($r->module === null || in_array($r->module, ModuleRegistry::ids(), true), "{$k}: unknown module {$r->module}");
        foreach (['laravel', 'wordpress'] as $h) {
            $v = $r->hosts[$h];
            ok($v === true || (is_string($v) && strlen($v) > 20), "{$k}: {$h} must be true or a reason");
        }
    }
});

test('a mutating bearer route always names its audit action', function () use ($manifest, $key) {
    foreach ($manifest as $r) {
        if ($r->auth === 'bearer' && $r->mutating() && !str_starts_with($r->path, '/api/fm/tus')) {
            ok(is_string($r->audit) && $r->audit !== '' && $r->audit !== 'unknown', $key($r) . ': no audit action');
        }
    }
});

test('the manifest is exactly what index.php serves (method and path)', function () use ($manifest, $key, $index) {
    $core = coreRoutes($index);
    $man = [];
    foreach ($manifest as $r) { $man[$key($r)] = true; }
    $missing = array_keys(array_diff_key($core, $man));
    $extra = array_keys(array_diff_key($man, $core));
    sort($missing);
    sort($extra);
    ok($missing === [], 'served by index.php but not in the manifest: ' . implode(', ', $missing));
    ok($extra === [], 'in the manifest but not served by index.php: ' . implode(', ', $extra));
});

test('each mutating route\'s audit action is what AuditPolicy records today', function () use ($manifest, $key) {
    foreach ($manifest as $r) {
        if ($r->auth !== 'bearer' || !$r->mutating() || str_starts_with($r->path, '/api/fm/tus')) {
            continue;
        }
        $policy = AuditPolicy::resolveAction($r->path);
        ok($policy === $r->audit, $key($r) . ": manifest says '{$r->audit}', AuditPolicy records '{$policy}'");
    }
});

test('index.php takes the bucket from the manifest and has a limit for every bucket, no more', function () use ($index) {
    $start = strpos($index, '$rlKey = ');
    $end = strpos($index, '$auditLog = new AuditLogStorage(');
    ok($start !== false && $end !== false && $end > $start, 'rate-limit section not found');
    $section = substr($index, $start, $end - $start);
    ok(str_contains($section, 'RouteManifest::bucket($method, $uri, $_GET)'), 'the bucket is not read from the manifest');
    // ($isTus picks the tus dispatcher below, not a bucket.)
    ok(preg_match_all("#\\\$uri === '/api/fm/(?!tus')#", $section) === 0, 'a route-specific bucket check is back in index.php');
    ok(preg_match('#\\$bucketLimit = match \\(\\$bucket\\) \\{(.*?)\\};#s', $section, $m) === 1, 'the limit match not found');
    preg_match_all("#^\\s*'([a-z_]+)' =>#m", $m[1], $arms);
    $arms = $arms[1];
    $buckets = RouteManifest::BUCKETS;
    sort($arms);
    sort($buckets);
    ok($arms === $buckets, 'limit arms ' . json_encode($arms) . ' vs BUCKETS ' . json_encode($buckets));
});

test('RouteManifest::bucket() answers per request as index.php used to', function () {
    $cases = [
        ['PATCH', '/api/fm/tus/abc123', [], 'tus'],
        ['HEAD', '/api/fm/tus/abc123', [], 'tus'],
        ['DELETE', '/api/fm/tus/abc123', [], null],
        ['POST', '/api/fm/tus', [], null],
        ['POST', '/api/fm/import-url', [], 'import'],
        ['GET', '/api/fm/usage', [], null],
        ['GET', '/api/fm/usage', ['refresh' => 'true'], 'usage_refresh'],
        ['GET', '/api/fm/usage', ['refresh' => '1'], null],
        ['GET', '/api/fm/duplicates', [], 'usage_refresh'],
        ['POST', '/api/fm/notify/test', [], 'notify_test'],
        ['POST', '/api/fm/ai/test', [], 'ai_test'],
        ['POST', '/api/fm/upload', [], null],
        ['GET', '/api/fm/import-url', [], null],
        ['GET', '/api/fm/not-a-route', [], null],
    ];
    foreach ($cases as [$m, $p, $q, $want]) {
        ok(RouteManifest::bucket($m, $p, $q) === $want, "{$m} {$p} " . json_encode($q) . ': got ' . json_encode(RouteManifest::bucket($m, $p, $q)));
    }
});

test('AuditPolicy names a route by exact path, and keeps the old answer for anything else', function () {
    ok(AuditPolicy::resolveAction('/api/fm/share/revoke') === 'share_revoke', 'share/revoke');
    ok(AuditPolicy::resolveAction('/api/fm/share') === 'share_create', 'share');
    ok(AuditPolicy::resolveAction('/api/fm/metadata', 'DELETE') === 'metadata_update', 'DELETE metadata');
    ok(AuditPolicy::resolveAction('/api/fm/metadata', 'put') === 'metadata_update', 'put metadata (case)');
    ok(AuditPolicy::resolveAction('/api/fm/tus/{id}', 'PATCH') === 'upload', 'tus PATCH');
    // Not a manifest route: the deprecated needle table answers as before.
    ok(AuditPolicy::resolveAction('/api/fm/share/xyz') === 'share_create', 'legacy needle');
    ok(AuditPolicy::resolveAction('/api/fm/nothing-like-it') === 'unknown', 'unknown');
});

test('the paid module of each route is the one its handler gates on', function () use ($manifest, $key, $index) {
    foreach ($manifest as $r) {
        if ($r->auth !== 'bearer' || str_starts_with($r->path, '/api/fm/tus')) {
            continue;
        }
        if (isset(Registry::HANDLERS[$r->op])) {
            [$class, $fn] = Registry::HANDLERS[$r->op];
            $m = new \ReflectionMethod($class, $fn);
            $lines = file((string) $m->getFileName());
            $block = implode('', array_slice($lines, $m->getStartLine() - 1, $m->getEndLine() - $m->getStartLine() + 1));
            // A handler that only delegates (`self::xRun($c); exit;`, the audit export, whose exit a unit test
            // cannot cross) is gated by the method it delegates to.
            if (preg_match('#self::(\w+Run)\(\$c\);#', $block, $d) === 1) {
                $dm = new \ReflectionMethod($class, $d[1]);
                $block .= implode('', array_slice($lines, $dm->getStartLine() - 1, $dm->getEndLine() - $dm->getStartLine() + 1));
            }
        } else {
            $needle = "\$method === '{$r->method}' && \$uri === '{$r->path}'";
            $pos = strpos($index, $needle);
            if ($pos === false) {
                continue;   // multi-path or multi-method condition: covered by the parity test
            }
            $open = (int) strpos($index, '{', $pos);
            $depth = 0;
            for ($i = $open, $n = strlen($index); $i < $n; $i++) {
                if ($index[$i] === '{') { $depth++; }
                elseif ($index[$i] === '}' && --$depth === 0) { break; }
            }
            $block = substr($index, $open, $i - $open + 1);
        }
        $gated = preg_match("#(?:ModuleRegistry::(?:require|requireCapability|requireServer)\(|ModuleDispatch::call\(\s*\\\$c,)\s*'([a-z0-9-]+)'#", $block, $mm) === 1 ? $mm[1] : null;
        ok($gated === $r->module, $key($r) . ': manifest module ' . json_encode($r->module) . ', handler gates on ' . json_encode($gated));
    }
});

test('stage 3: every Registry handler serves a core bearer route, exists, and left no branch in index.php', function () use ($index) {
    $ops = [];
    foreach (RouteManifest::all() as $r) { $ops[$r->op] = $r; }
    foreach (Registry::HANDLERS as $op => [$class, $fn]) {
        ok(isset($ops[$op]), "Registry op {$op} is not a manifest route");
        $r = $ops[$op];
        ok($r->auth === 'bearer', "{$op}: only bearer routes go through routeRequest()");
        ok(method_exists($class, $fn) && (new \ReflectionMethod($class, $fn))->isStatic() && (new \ReflectionMethod($class, $fn))->isPublic(), "{$op}: {$class}::{$fn} is not a public static method");
        ok(!str_contains($index, "\$uri === '{$r->path}'") || preg_match("#\\\$method === '{$r->method}' && \\\$uri === '" . preg_quote($r->path, '#') . "'#", $index) === 0,
            "{$op}: {$r->method} {$r->path} is served by the Registry but still has a branch in index.php");
    }
    ok(Registry::for('POST', '/api/fm/trash/restore') === Registry::HANDLERS['trash.restore'], 'for() resolves a moved route');
    ok(Registry::for('POST', '/api/fm/presign') === null || isset(Registry::HANDLERS['presign']), 'for() leaves an unmoved route to index.php');
    ok(Registry::for('GET', '/api/fm/trash') === null, 'for() matches the method too');
});

test('stage 3 complete: the Registry serves every core bearer route, and routeRequest() has no branch of its own', function () use ($index) {
    $missing = [];
    foreach (RouteManifest::all() as $r) {
        if ($r->auth === 'bearer' && !str_starts_with($r->path, '/api/fm/tus') && !isset(Registry::HANDLERS[$r->op])) {
            $missing[] = $r->method . ' ' . $r->path;
        }
    }
    ok($missing === [], 'bearer routes without a Registry handler: ' . implode(', ', $missing));
    $start = strpos($index, 'function routeRequest(');
    $end = strpos($index, "\n}\n", (int) $start);
    ok($start !== false && $end !== false, 'routeRequest() not found');
    $body = substr($index, (int) $start, (int) $end - (int) $start);
    ok(preg_match("#\\$uri === '/api/fm/#", $body) === 0, 'routeRequest() has a route branch again');
});

test('the chunk scan guard runs before any chunk route is dispatched, and in every chunk handler', function () use ($index) {
    $start = (int) strpos($index, 'function routeRequest(');
    $guard = strpos($index, 'ChunkHandlers::refuseUnscannable($claims)', $start);
    $dispatch = strpos($index, 'Registry::for($method, $uri)', $start);
    ok($guard !== false && $dispatch !== false && $guard < $dispatch, 'refuseUnscannable() must run before Registry::for()');
    foreach (Registry::HANDLERS as $op => [$class, $fn]) {
        if (!str_starts_with($op, 'chunk.')) { continue; }
        $m = new \ReflectionMethod($class, $fn);
        $lines = file((string) $m->getFileName());
        $body = implode('', array_slice($lines, $m->getStartLine() - 1, $m->getEndLine() - $m->getStartLine() + 1));
        ok(str_contains($body, 'self::refuseUnscannable($c->claims);'), "{$op} does not refuse unscannable uploads");
    }
});

echo "\n  {$passed} passed, {$failed} failed\n\n";
exit($failed > 0 ? 1 : 0);
