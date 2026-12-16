<?php
declare(strict_types=1);

/**
 * assetsBaseOf() / chunkUrl() (assets/src/lib/loader.js): where fm.js's sibling assets
 * live, from the URL fm.js was served from. The WordPress proxy serves them from a REST
 * route, and without pretty permalinks that route lives in a query
 * (`/?rest_route=/fluxfiles/v1/assets/fm.min.js`), which a plain "strip the query, take
 * the directory" turns into the site root. Runs the real module under Node.
 */

$core = dirname(__DIR__, 2);
$node = trim((string) @shell_exec('command -v node 2>/dev/null'));
if ($node === '') {
    echo "SKIP: node required\n";
    exit(0);
}

$js = <<<'JS'
const fs = require('fs');
globalThis.window = {};
globalThis.document = { baseURI: 'https://example.com/wp/wp-content/page/' };
const src = fs.readFileSync(process.argv[2], 'utf8');
import('data:text/javascript,' + encodeURIComponent(src)).then((m) => {
    const out = {};
    const cases = {
        pretty: 'https://example.com/wp-json/fluxfiles/v1/assets/fm.min.js?ver=abc',
        sub: 'https://example.com/blog/wp-json/fluxfiles/v1/assets/fm.min.js?ver=abc',
        plain: 'https://example.com/?rest_route=/fluxfiles/v1/assets/fm.min.js&ver=abc',
        plainSub: 'https://example.com/blog/index.php?rest_route=/fluxfiles/v1/assets/fm.min.js&ver=abc',
        core: 'https://example.com/assets/fm.js?v=1',
        relative: '../assets/fm.js',
    };
    for (const [k, v] of Object.entries(cases)) {
        out[k] = { base: m.assetsBaseOf(v), chunk: m.chunkUrl('trash', v, 'h1') };
    }
    out.ver = [m.withVer('https://a/x.js', 'q'), m.withVer('https://a/?rest_route=/x.js', 'q')];
    console.log(JSON.stringify(out));
});
JS;
$file = tempnam(sys_get_temp_dir(), 'ff-base-') . '.cjs';
file_put_contents($file, $js);
$raw = (string) shell_exec(escapeshellarg($node) . ' ' . escapeshellarg($file) . ' ' . escapeshellarg($core . '/assets/src/lib/loader.js') . ' 2>&1');
@unlink($file);
$got = json_decode(trim($raw), true);

$pass = 0; $fail = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    if ($ok) { $pass++; echo "  PASS {$name}\n"; } else { $fail++; echo "  FAIL {$name} {$detail}\n"; }
}
if (!is_array($got)) {
    echo "FAIL could not run loader.js: {$raw}\n";
    exit(1);
}
$expect = [
    'pretty'   => 'https://example.com/wp-json/fluxfiles/v1/assets',
    'sub'      => 'https://example.com/blog/wp-json/fluxfiles/v1/assets',
    'plain'    => 'https://example.com/?rest_route=/fluxfiles/v1/assets',
    'plainSub' => 'https://example.com/blog/index.php?rest_route=/fluxfiles/v1/assets',
    'core'     => 'https://example.com/assets',
    'relative' => 'https://example.com/wp/wp-content/assets',
];
foreach ($expect as $k => $base) {
    check("assets base ({$k})", ($got[$k]['base'] ?? null) === $base, json_encode($got[$k]['base'] ?? null));
}
check('plain permalinks: chunk URL stays on the REST route', ($got['plain']['chunk'] ?? '') === 'https://example.com/?rest_route=%2Ffluxfiles%2Fv1%2Fassets%2Fui%2Ftrash.min.js&ver=h1'
    || ($got['plain']['chunk'] ?? '') === 'https://example.com/?rest_route=/fluxfiles/v1/assets/ui/trash.min.js&ver=h1', (string) ($got['plain']['chunk'] ?? ''));
check('withVer picks ? or &', ($got['ver'] ?? null) === ['https://a/x.js?v=q', 'https://a/?rest_route=/x.js&v=q']);

echo "{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
