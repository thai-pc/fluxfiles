<?php
declare(strict_types=1);

/**
 * Translation split: the page carries only the boot strings (I18n::LAZY_NAMESPACES), and a
 * lazy chunk's namespaces (assets/src/lib/namespaces.js) are fetched with it. A key missing
 * from either list is painted as a raw key on a first open, so both are checked against the
 * UI sources. Also covers the `?ns=` value and what it answers, in every locale.
 */

$core = dirname(__DIR__, 2);
require $core . '/api/I18n.php';

use FluxFiles\I18n;

$pass = 0;
$fail = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    if ($ok) { $pass++; echo "  \033[32m✓\033[0m {$name}\n"; }
    else { $fail++; echo "  \033[31m✗\033[0m {$name} {$detail}\n"; }
}

$en = json_decode((string) file_get_contents("$core/lang/en.json"), true);
$lazy = I18n::LAZY_NAMESPACES;

/** Translation keys written as literals: `ns.key`, or `ns.prefix.` before a concatenation. */
function keys(array $files, array $namespaces): array
{
    $out = [];
    foreach ($files as $f) {
        $src = preg_replace(['/<!--.*?-->/s', '#/\*.*?\*/#s', '#^\s*//.*$#m', '#(?<=[;,{})])\s+//.*$#m'], '', (string) file_get_contents($f));
        preg_match_all('/[\'"`]([a-z_]+)\.([A-Za-z0-9_.]*)/', (string) $src, $m, PREG_SET_ORDER);
        foreach ($m as $k) {
            if (in_array($k[1], $namespaces, true)) {
                $out[$k[1]][$k[2]] = basename(dirname($f)) . '/' . basename($f);
            }
        }
    }
    return $out;
}

$namespaces = array_values(array_diff(array_keys($en), ['_meta']));

echo "boot lists\n";
foreach ($lazy as $ns => $boot) {
    $missing = array_diff($boot, array_keys($en[$ns] ?? []));
    check("{$ns}: deferred namespace and its boot keys exist in en.json", isset($en[$ns]) && $missing === [], implode(',', $missing));
}
check('`error` is never deferred (any route can answer any code)', !isset($lazy['error']) && !isset($lazy['common']));

echo "\ncore sources use only boot keys\n";
$coreFiles = array_merge(
    glob("$core/assets/src/core/*.js"),
    glob("$core/assets/src/actions/*.js"),
    ["$core/assets/src/lib/loader.js", "$core/assets/src/lib/modules.js", "$core/assets/src/main.js", "$core/public/index.html"]
);
$used = keys($coreFiles, array_keys($lazy));
check('the scan found keys', $used !== []);
foreach ($used as $ns => $found) {
    foreach ($found as $key => $file) {
        check("{$ns}.{$key} is carried by the page ({$file})", in_array($key, $lazy[$ns], true), '→ add it to I18n::LAZY_NAMESPACES');
    }
}

echo "\nchunk namespaces\n";
$map = [];
preg_match_all("/^\\s*'([a-z0-9-]+)': \\[([^\\]]*)\\],/m", (string) file_get_contents("$core/assets/src/lib/namespaces.js"), $m, PREG_SET_ORDER);
foreach ($m as $row) {
    preg_match_all("/'([a-z_]+)'/", $row[2], $n);
    $map[$row[1]] = $n[1];
}
$chunks = array_map('basename', glob("$core/assets/src/features/*", GLOB_ONLYDIR));
check('every CHUNK_NS entry is a chunk', array_diff(array_keys($map), $chunks) === [], implode(',', array_diff(array_keys($map), $chunks)));
foreach ($chunks as $chunk) {
    $needs = array_keys(keys(glob("$core/assets/src/features/$chunk/*"), array_keys($lazy)));
    // A key the page already carries needs no fetch.
    $needs = array_filter($needs, static function (string $ns) use ($core, $chunk, $lazy): bool {
        $found = keys(glob("$core/assets/src/features/$chunk/*"), [$ns])[$ns];
        return array_diff(array_keys($found), $lazy[$ns]) !== [];
    });
    $have = $map[$chunk] ?? [];
    $missing = array_diff($needs, $have);
    check("{$chunk}: lists every deferred namespace it uses", $missing === [], '→ missing ' . implode(',', $missing));
    $extra = array_diff($have, $needs);
    check("{$chunk}: fetches nothing it does not need", $extra === [], implode(',', $extra));
}

echo "\nns value\n";
check('names are split and de-duplicated', I18n::parseNs('boot,audit,audit') === ['boot', 'audit']);
foreach (['', ',', 'audit,', 'a,,b', '../en', 'en.json', 'Audit', 'a b', "audit\n", str_repeat('a', 33), str_repeat('ab,', 64) . 'ab', ['audit'], null, 1] as $bad) {
    check('refused: ' . substr((string) json_encode($bad), 0, 40), I18n::parseNs($bad) === null);
}

echo "\nwhat every locale answers\n";
foreach (I18n::LOCALES as $locale) {
    $pack = new I18n("$core/lang", $locale);
    $full = json_decode((string) file_get_contents("$core/lang/$locale.json"), true);
    $boot = $pack->subset(['boot']);
    $rest = $pack->subset(array_keys($lazy));
    $merged = array_replace($boot, $rest);
    unset($merged['_meta']['partial']);
    ksort($merged);
    ksort($full);
    $ok = $boot['_meta']['partial'] === true
        && $merged == array_replace_recursive($en, $full)
        && !isset($boot['notify']) && array_keys($boot['audit']) === ['title']
        && array_keys($rest) === array_merge(array_keys($lazy), ['_meta']);
    check("{$locale}: boot + deferred = the whole file", $ok);
}
$pack = new I18n("$core/lang", 'en');
check('an unknown name is left out', array_keys($pack->subset(['nope', 'trash'])) === ['trash', '_meta']);
check('`_meta` asked by name keeps the partial flag', $pack->subset(['_meta'])['_meta']['partial'] === true);
check('toBootJson() is script-safe and partial', !str_contains($pack->toBootJson(), '<') && str_contains($pack->toBootJson(), '"partial":true'));

// A locale an operator added with only some strings: English fills the rest, so no raw keys.
$dir = sys_get_temp_dir() . '/ff-lang-' . bin2hex(random_bytes(4));
mkdir($dir);
copy("$core/lang/en.json", "$dir/en.json");
file_put_contents("$dir/xx.json", json_encode(['_meta' => ['locale' => 'xx'], 'trash' => ['title' => 'X']]));
$xx = (new I18n($dir, 'xx'))->subset(['trash']);
check('a partial locale falls back to English per key', $xx['trash']['title'] === 'X' && ($xx['trash']['restore'] ?? null) === ($en['trash']['restore'] ?? false));
// Without its own _meta it is still itself, not English: the UI takes the locale from here.
file_put_contents("$dir/yy.json", json_encode(['trash' => ['title' => 'Y']]));
$yy = (new I18n($dir, 'yy'))->subset(['trash']);
check('a locale without _meta keeps its code', $yy['_meta']['locale'] === 'yy' && $yy['_meta']['direction'] === 'ltr', json_encode($yy['_meta']));
file_put_contents("$dir/en.json", json_encode(['_meta' => ['locale' => 'en', 'direction' => 'rtl']] + $en));
check('nor does it take English\'s direction', (new I18n($dir, 'yy'))->subset(['boot'])['_meta']['direction'] === 'ltr');
file_put_contents("$dir/zz.json", json_encode(['_meta' => ['locale' => 'zz', 'direction' => 'rtl']]));
check('its own _meta wins', array_slice((new I18n($dir, 'zz'))->subset(['boot'])['_meta'], 0, 2) === ['locale' => 'zz', 'direction' => 'rtl']);
unlink("$dir/en.json");
unlink("$dir/xx.json");
unlink("$dir/yy.json");
unlink("$dir/zz.json");
rmdir($dir);

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail === 0 ? 0 : 1);
