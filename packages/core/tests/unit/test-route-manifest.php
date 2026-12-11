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

test('the dedicated rate-limit buckets in index.php are exactly the rows that declare one', function () use ($manifest, $index) {
    $start = strpos($index, '$rlKey = ');
    $end = strpos($index, '$auditLog = new AuditLogStorage(');
    ok($start !== false && $end !== false && $end > $start, 'rate-limit section not found');
    $section = substr($index, $start, $end - $start);
    preg_match_all("#\\\$uri === '(/api/fm/[^']+)'#", $section, $m);
    $inCode = array_values(array_unique(array_diff($m[1], ['/api/fm/tus'])));
    sort($inCode);
    $declared = [];
    foreach ($manifest as $r) {
        if ($r->bucket !== null && $r->bucket !== 'tus') {
            $declared[] = $r->path;
            ok(str_contains($section, "'" . $r->bucket . "')"), "{$r->path}: bucket '{$r->bucket}' is not checked in index.php");
        }
    }
    $declared = array_values(array_unique($declared));
    sort($declared);
    ok($inCode === $declared, 'index.php buckets ' . json_encode($inCode) . ' vs manifest ' . json_encode($declared));
    ok(str_contains($section, "->check(\$rlKey, 'tus')"), 'the tus bucket');
});

test('the paid module of each route is the one its handler gates on', function () use ($manifest, $key, $index) {
    foreach ($manifest as $r) {
        if ($r->auth !== 'bearer' || str_starts_with($r->path, '/api/fm/tus')) {
            continue;
        }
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
        $gated = preg_match("#ModuleRegistry::(?:require|requireCapability|requireServer)\(\s*'([a-z0-9-]+)'#", $block, $mm) === 1 ? $mm[1] : null;
        ok($gated === $r->module, $key($r) . ': manifest module ' . json_encode($r->module) . ', handler gates on ' . json_encode($gated));
    }
});

echo "\n  {$passed} passed, {$failed} failed\n\n";
exit($failed > 0 ? 1 : 0);
