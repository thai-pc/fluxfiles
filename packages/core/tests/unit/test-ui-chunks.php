<?php
declare(strict_types=1);

/**
 * Lazy UI chunks (assets/ui/<name>.min.js, loader in assets/src/lib/loader.js): the names
 * the loader may request (FM_CHUNK_VER), the files that exist, what index.html reserves
 * for them and what the proxies and the WordPress zip serve must all agree, otherwise the
 * feature 404s at the first click. The hashes themselves are test-vendor-ver.php's job.
 * Recipe for a new chunk: .claude/architecture.md ("Lazy UI chunks").
 */

$core = dirname(__DIR__, 2);
$repo = dirname($core, 2);
$assets = $core . '/assets';
$pass = 0;
$fail = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    if ($ok) { $pass++; echo "  \033[32m✓\033[0m {$name}\n"; }
    else { $fail++; echo "  \033[31m✗\033[0m {$name} {$detail}\n"; }
}

$main = (string) file_get_contents($assets . '/src/main.js');
preg_match("/^const FM_CHUNK_VER = \\{ (.*) \\}; \\/\\/ chunk-ver\$/m", $main, $m);
preg_match_all("/([a-z0-9-]+): '[0-9a-f]{10}'/", $m[1] ?? '', $names);
$chunks = $names[1];

echo "chunk files\n";
check('at least one chunk is stamped', $chunks !== []);
$sources = array_map('basename', glob($assets . '/src/features/*', GLOB_ONLYDIR) ?: []);
sort($sources);
$sorted = $chunks;
sort($sorted);
check('every stamped chunk has a src/features/<name>/index.js, and vice versa', $sorted === $sources, '(stamped ' . implode(',', $sorted) . ' / sources ' . implode(',', $sources) . ')');
foreach ($chunks as $n) {
    check("{$n}: ui/{$n}.min.js and the readable ui/{$n}.js exist", is_file("$assets/ui/$n.min.js") && is_file("$assets/ui/$n.js"));
    $min = (string) @file_get_contents("$assets/ui/$n.min.js");
    check("{$n}: registers itself under its own name", str_contains($min, "__define(\"$n\"") || str_contains($min, "__define('$n'"));
    check("{$n}: plain script (no import/export, no source map)", preg_match('/^(import|export) |sourceMappingURL/m', $min) !== 1);
    check("{$n}: no eval / new Function", preg_match('/\beval\s*\(|new Function\b/', $min) !== 1);
}
$stray = array_diff(array_map('basename', glob($assets . '/ui/*') ?: []), array_merge(...array_map(fn ($n) => ["$n.js", "$n.min.js"], $chunks)));
check('no stray file in assets/ui', $stray === [], '(' . implode(',', $stray) . ')');

echo "\nloader call sites\n";
$ref = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($assets . '/src', FilesystemIterator::SKIP_DOTS)) as $f) {
    if ($f->getExtension() === 'js') {
        preg_match_all("/ensureFeature\\('([^']+)'\\)/", (string) file_get_contents($f->getPathname()), $mm);
        foreach ($mm[1] as $n) { $ref[$n] = true; }
    }
}
foreach (array_keys($ref) as $n) {
    check("ensureFeature('{$n}') names a stamped chunk", in_array($n, $chunks, true));
}
$html = (string) file_get_contents($core . '/public/index.html');
preg_match_all('/data-ff-host="([^"]+)"/', $html, $hosts);
foreach ($chunks as $n) {
    check("index.html reserves exactly one host for {$n}", count(array_keys($hosts[1], $n, true)) === 1);
}
foreach ($hosts[1] as $h) {
    check("host '{$h}' is a stamped chunk", in_array($h, $chunks, true));
}
// A chunk's template is rendered into the host, so its opening tag must not also stay in index.html.
foreach ($chunks as $n) {
    $tpl = (string) @file_get_contents("$assets/src/features/$n/template.html");
    $open = strtok(ltrim($tpl), "\n");
    check("{$n}: its template is no longer inline in index.html", $open !== false && $open !== '' && !str_contains($html, trim($open)));
}

echo "\nserving\n";
$wp = (string) file_get_contents($repo . '/packages/wordpress/includes/FluxFilesApi.php');
check('WordPress asset route has the ui/ alternative', preg_match("#'/assets/\\(\\?P<file>(.+?)\\)'#", $wp, $rm) === 1);
$re = '#^(?:' . str_replace('#', '\\#', $rm[1] ?? '') . ')$#';
foreach ($chunks as $n) {
    check("WordPress route admits ui/{$n}[.min].js", preg_match($re, "ui/$n.min.js") === 1 && preg_match($re, "ui/$n.js") === 1);
}
check('WordPress route rejects ui/ traversal and source maps', preg_match($re, 'ui/../fm.js') !== 1 && preg_match($re, 'ui/a.js.map') !== 1);
$laravel = (string) file_get_contents($repo . '/packages/laravel/src/FluxFilesServiceProvider.php');
check('Laravel asset route spans slashes', str_contains($laravel, "(?:/[a-zA-Z0-9._\\\\-]+)*"));
$build = (string) file_get_contents($repo . '/scripts/build-wordpress.sh');
check('build-wordpress.sh copies assets/ui', str_contains($build, 'assets/ui'));
$dist = (string) file_get_contents($repo . '/scripts/check-wp-dist.php');
check('check-wp-dist.php verifies every stamped chunk ships', str_contains($dist, 'FM_CHUNK_VER') && str_contains($dist, 'assets/ui/$name.min.js'));
$ci = (string) file_get_contents($repo . '/.github/workflows/test.yml');
check('the ui-min-fresh job diffs assets/ui (it diffs all of packages/core/assets)', str_contains($ci, 'git diff --exit-code -- packages/core/assets'));

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail > 0 ? 1 : 0);
