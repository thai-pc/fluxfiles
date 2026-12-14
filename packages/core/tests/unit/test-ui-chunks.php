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
preg_match_all("/'([a-z0-9-]+)': '[0-9a-f]{10}'/", $m[1] ?? '', $names);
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
        preg_match_all("/ensureFeature\\('([^']+)'[,)]/", (string) file_get_contents($f->getPathname()), $mm);
        foreach ($mm[1] as $n) { $ref[$n] = true; }
    }
}
foreach (array_keys($ref) as $n) {
    check("ensureFeature('{$n}') names a stamped chunk", in_array($n, $chunks, true));
}
preg_match_all("/\\bchunk: '([^']+)'/", (string) file_get_contents($assets . '/src/core/modules.js'), $reg);
check('at least one UI module is registered', $reg[1] !== []);
foreach ($reg[1] as $n) {
    check("registered module chunk '{$n}' is stamped", in_array($n, $chunks, true));
}
$html = (string) file_get_contents($core . '/public/index.html');
preg_match_all('/data-ff-host="([^"]+)"/', $html, $hosts);
// A chunk without a template.html (methods only: large-upload, zip-optimize) renders nothing,
// so index.html must not reserve a host for it.
$templated = array_values(array_filter($chunks, fn ($n) => is_file("$assets/src/features/$n/template.html")));
foreach ($chunks as $n) {
    $want = in_array($n, $templated, true) ? 1 : 0;
    check("index.html reserves {$want} host(s) for {$n}", count(array_keys($hosts[1], $n, true)) === $want);
}
foreach ($hosts[1] as $h) {
    check("host '{$h}' is a stamped chunk", in_array($h, $chunks, true));
}
// A chunk's template is rendered into the host, so its opening tag must not also stay in index.html.
foreach ($templated as $n) {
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

echo "\nhyphenated chunk names (stamp-ver, loader allow-list, dist guard)\n";
// UI-8+ add names like audit-export: an unquoted `audit-export: '…'` key is a syntax error.
$tmp = sys_get_temp_dir() . '/ff-stamp-' . bin2hex(random_bytes(4));
mkdir($tmp . '/src', 0777, true);
mkdir($tmp . '/ui', 0777, true);
mkdir($tmp . '/vendor/codemirror', 0777, true);
file_put_contents($tmp . '/vendor/codemirror/x.js', 'x');
file_put_contents($tmp . '/ui/my-chunk.min.js', 'a');
file_put_contents($tmp . '/ui/about.min.js', 'b');
file_put_contents($tmp . '/src/main.js', "const FM_VENDOR_VER = { codemirror: 'x' }; // vendor-ver\nconst FM_CHUNK_VER = {}; // chunk-ver\n");
$node = trim((string) @shell_exec('command -v node'));
if ($node === '') {
    check('node available for the stamp-ver fixture', true, '(skipped: no node)');
} else {
    exec(escapeshellarg($node) . ' ' . escapeshellarg($repo . '/scripts/stamp-ver.mjs') . ' ' . escapeshellarg($tmp) . ' 2>&1', $o, $rc);
    $stamped = (string) file_get_contents($tmp . '/src/main.js');
    check('stamp-ver accepts a synthetic assets dir', $rc === 0, implode(' ', $o));
    check('a hyphenated name is emitted quoted', str_contains($stamped, "'my-chunk': '" . substr(md5('a'), 0, 10) . "'"));
    preg_match('/^const FM_CHUNK_VER = (.*); \/\/ chunk-ver$/m', $stamped, $lm);
    $js = 'const o = ' . ($lm[1] ?? '{}') . '; process.stdout.write(JSON.stringify(Object.keys(o)));';
    $keys = json_decode((string) shell_exec(escapeshellarg($node) . ' -e ' . escapeshellarg($js) . ' 2>&1'), true);
    check('the stamped line is valid JavaScript with both keys', $keys === ['about', 'my-chunk'], json_encode($keys));
}
// the readable bundle esbuild writes quotes only the keys that need it
$distSrc = (string) file_get_contents($repo . '/scripts/check-wp-dist.php');
preg_match('/preg_match_all\("(.+?)", \$cm\[1\]/', $distSrc, $dm);
$distRe = stripcslashes($dm[1] ?? '');
preg_match_all($distRe, 'var FM_CHUNK_VER = { about: "0123456789", "my-chunk": "abcdef0123" };', $dc, PREG_SET_ORDER);
check('check-wp-dist.php reads quoted and unquoted keys', array_column($dc, 1) === ['about', 'my-chunk']);
$loader = (string) file_get_contents($assets . '/src/lib/loader.js');
check("loader allow-list is a string-valued lookup (no name pattern to trip on '-')", str_contains($loader, "typeof ver[name] === 'string'"));
check('WordPress route admits ui/my-chunk.min.js', preg_match($re, 'ui/my-chunk.min.js') === 1);
foreach (glob($tmp . '/{src,ui,vendor/codemirror}/*', GLOB_BRACE) ?: [] as $f) { @unlink($f); }
foreach (['/src', '/ui', '/vendor/codemirror', '/vendor', ''] as $d) { @rmdir($tmp . $d); }

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail > 0 ? 1 : 0);
