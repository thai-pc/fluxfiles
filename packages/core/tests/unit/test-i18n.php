<?php

/**
 * Test script for FluxFiles i18n — validates all language files.
 *
 * Usage:
 *   php tests/test-i18n.php
 *   php tests/test-i18n.php vi      (test specific locale)
 *   php tests/test-i18n.php --api   (test API endpoints, requires running server)
 */

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use FluxFiles\I18n;

$langDir  = __DIR__ . '/../../lang';
$specific = $argv[1] ?? null;
$testApi  = in_array('--api', $argv, true);

// Colors for terminal
$green  = "\033[32m";
$red    = "\033[31m";
$yellow = "\033[33m";
$cyan   = "\033[36m";
$reset  = "\033[0m";

echo "\n{$cyan}╔══════════════════════════════════════════════════╗{$reset}\n";
echo "{$cyan}║      FluxFiles i18n Test Suite                   ║{$reset}\n";
echo "{$cyan}╚══════════════════════════════════════════════════╝{$reset}\n\n";

// --- 1. Validate all JSON files ---
echo "{$yellow}[1] Validating JSON files...{$reset}\n";

$enData = json_decode(file_get_contents("{$langDir}/en.json"), true);
$enKeys = flattenKeys($enData);
$files  = glob("{$langDir}/*.json");
$errors = 0;

foreach ($files as $file) {
    $locale  = basename($file, '.json');
    $raw     = file_get_contents($file);
    $data    = json_decode($raw, true);

    if ($data === null) {
        echo "  {$red}✗ {$locale}.json — JSON parse error: " . json_last_error_msg() . "{$reset}\n";
        $errors++;
        continue;
    }

    // Check keys match en.json
    $otherKeys = flattenKeys($data);
    $missing   = array_diff($enKeys, $otherKeys);
    $extra     = array_diff($otherKeys, $enKeys);

    if (!empty($missing)) {
        echo "  {$red}✗ {$locale}.json — Missing " . count($missing) . " keys: " . implode(', ', array_slice($missing, 0, 3)) . "{$reset}\n";
        $errors++;
    } elseif (!empty($extra)) {
        echo "  {$yellow}⚠ {$locale}.json — Extra " . count($extra) . " keys: " . implode(', ', array_slice($extra, 0, 3)) . "{$reset}\n";
    } else {
        $dir = $data['_meta']['direction'] ?? 'ltr';
        $name = $data['_meta']['name'] ?? $locale;
        echo "  {$green}✓ {$locale}.json{$reset} — {$name} ({$dir}) — " . count($otherKeys) . " keys\n";
    }

    // Check placeholders preserved
    foreach ($enKeys as $key) {
        $enVal = resolveKey($enData, $key);
        $trVal = resolveKey($data, $key);

        if ($enVal === null || $trVal === null) continue;

        preg_match_all('/\{(\w+)\}/', $enVal, $enPlaceholders);
        preg_match_all('/\{(\w+)\}/', $trVal, $trPlaceholders);

        $enVars = $enPlaceholders[1];
        $trVars = $trPlaceholders[1];
        sort($enVars);
        sort($trVars);

        if ($enVars !== $trVars) {
            echo "  {$red}  ✗ {$locale}.{$key} — placeholder mismatch! EN: {" . implode('}, {', $enVars) . "} vs {" . implode('}, {', $trVars) . "}{$reset}\n";
            $errors++;
        }
    }
}

// --- 2. Test I18n class for each locale ---
echo "\n{$yellow}[2] Testing I18n class...{$reset}\n";

$locales = $specific && $specific !== '--api'
    ? [$specific]
    : array_map(fn($f) => basename($f, '.json'), $files);

$testKeys = [
    'upload.drop_hint'    => [],
    'file.items'          => ['count' => 42],
    'error.upload_too_large' => ['max' => 10],
    'search.results'      => ['count' => 7, 'query' => 'photo'],
    'delete.confirm_file' => ['name' => 'test.jpg'],
    'delete.confirm_bulk' => ['count' => 5],
];

foreach ($locales as $locale) {
    $i18n = new I18n($langDir, $locale);
    $actual = $i18n->locale();

    echo "\n  {$cyan}[{$locale}]{$reset} {$i18n->name()} (dir={$i18n->direction()})\n";

    if ($actual !== $locale) {
        echo "    {$red}✗ Resolved to '{$actual}' instead of '{$locale}'{$reset}\n";
        $errors++;
        continue;
    }

    foreach ($testKeys as $key => $vars) {
        $result = $i18n->t($key, $vars);

        // Translation should not equal the key (means missing)
        if ($result === $key) {
            echo "    {$red}✗ t('{$key}') returned key itself (no translation){$reset}\n";
            $errors++;
        }
        // Variables should be interpolated
        elseif (preg_match('/\{(count|max|name|query|days)\}/', $result)) {
            echo "    {$red}✗ t('{$key}') has unresolved placeholder: {$result}{$reset}\n";
            $errors++;
        } else {
            $preview = mb_strlen($result) > 60 ? mb_substr($result, 0, 57) . '...' : $result;
            echo "    {$green}✓{$reset} {$key} → {$preview}\n";
        }
    }
}

// --- 3. Test API endpoints (optional) ---
if ($testApi) {
    echo "\n{$yellow}[3] Testing API endpoints (http://localhost:8080)...{$reset}\n";

    $baseUrl = 'http://localhost:8080/api/fm';

    // List locales
    $response = @file_get_contents("{$baseUrl}/lang");
    if ($response === false) {
        echo "  {$red}✗ Server not running at localhost:8080{$reset}\n";
        echo "  {$yellow}  Start with: php -S localhost:8080 -t .{$reset}\n";
    } else {
        $json = json_decode($response, true);
        if ($json && isset($json['data'])) {
            echo "  {$green}✓ GET /api/fm/lang{$reset} — " . count($json['data']) . " locales available\n";
            foreach ($json['data'] as $loc) {
                echo "    • {$loc['code']} — {$loc['name']} ({$loc['dir']})\n";
            }
        }

        // Test each locale endpoint
        foreach ($locales as $locale) {
            $resp = @file_get_contents("{$baseUrl}/lang/{$locale}");
            if ($resp !== false) {
                $data = json_decode($resp, true);
                if ($data && isset($data['data']['messages'])) {
                    $msgCount = count(flattenKeys($data['data']['messages']));
                    echo "  {$green}✓ GET /api/fm/lang/{$locale}{$reset} — {$msgCount} keys, dir={$data['data']['dir']}\n";
                }
            } else {
                echo "  {$red}✗ GET /api/fm/lang/{$locale}{$reset} — failed\n";
                $errors++;
            }
        }
    }
}

// --- 4. Security: locale resolution must reject path traversal ---
echo "\n{$yellow}[sec] Locale resolution rejects path traversal{$reset}\n";
$malicious = ['../composer', '../../etc/passwd', 'en/../../secret', '<script>', '..%2ffoo'];
foreach ($malicious as $bad) {
    // (a) forceLocale path
    $i = new I18n($langDir, $bad);
    if ($i->locale() === 'en') {
        echo "  {$green}✓{$reset} forceLocale '{$bad}' → rejected (en)\n";
    } else {
        echo "  {$red}✗ forceLocale '{$bad}' resolved to '{$i->locale()}'{$reset}\n";
        $errors++;
    }
    // (b) ?lang= path (consulted only when forceLocale is null)
    $_GET['lang'] = $bad;
    $i2 = new I18n($langDir, null);
    if ($i2->locale() === 'en') {
        echo "  {$green}✓{$reset} ?lang='{$bad}' → rejected (en)\n";
    } else {
        echo "  {$red}✗ ?lang='{$bad}' resolved to '{$i2->locale()}'{$reset}\n";
        $errors++;
    }
    unset($_GET['lang']);
}
// Sanity: a real locale still resolves
$okI18n = new I18n($langDir, 'vi');
if ($okI18n->locale() === 'vi') {
    echo "  {$green}✓{$reset} valid locale 'vi' still resolves\n";
} else {
    echo "  {$red}✗ valid 'vi' broke → '{$okI18n->locale()}'{$reset}\n";
    $errors++;
}
// toJson() must be safe to embed in an inline <script> (HEX-escaped angle brackets)
$jsonOut = $okI18n->toJson();
if (strpos($jsonOut, '<') === false && strpos($jsonOut, '>') === false) {
    echo "  {$green}✓{$reset} toJson() has no literal < or > (no </script> breakout)\n";
} else {
    echo "  {$red}✗ toJson() contains a literal angle bracket{$reset}\n";
    $errors++;
}

// --- Every error_code thrown by the core must have an `error.<code>` key, or
//     non-English users see the raw English message. Scan api/*.php for the 3rd
//     argument of `new ApiException(msg, httpCode, 'code')` and check en.json. ---
$apiDir = __DIR__ . '/../../api';
$thrown = [];
// api/*.php plus its subfolders (Db/, Mail/): db_pdo_missing lived in Db/ and was never checked.
foreach (array_merge(glob($apiDir . '/*.php'), glob($apiDir . '/*/*.php')) as $php) {
    $src = (string) file_get_contents($php);
    if (preg_match_all("/ApiException\\([^,]+,\\s*\\d{3},\\s*'([a-z_]+)'/", $src, $m)) {
        foreach ($m[1] as $code) {
            $thrown[$code] = true;
        }
    }
    // A code passed as an EXPRESSION rather than a literal is invisible to the scan
    // above. That blind spot hid `license_expired` and every `<claim>_forbidden` for
    // as long as the module gate has existed — the guard reported green the whole
    // time. So: find those call sites and REQUIRE each to be declared below, rather
    // than trying to evaluate PHP with a regex.
    if (preg_match_all("/ApiException\\([^;]*?,\\s*\\d{3},\\s*([^,)\\s][^,)]*)/", $src, $m2, PREG_OFFSET_CAPTURE)) {
        foreach ($m2[1] as $hit) {
            if ($hit[0][0] === "'" || $hit[0][0] === '"') {
                continue;   // a literal — already collected above
            }
            $dynamicSites[] = basename($php) . ':' . (substr_count(substr($src, 0, $hit[1]), "\n") + 1);
        }
    }
}

// Codes the scanner cannot read, and where they come from. A new dynamic site fails
// the check below until it is added here, so the hole cannot silently reopen.
$declaredDynamic = [
    'ModuleRegistry.php' => [
        'license_required',   // :92 — ternary on the licence status
        'license_expired',    // :92 — same ternary, past the grace period
        'module_forbidden',   // :99 — actually `$claim . '_forbidden'` per module;
                              //       fm.js falls back to this generic key, so one
                              //       translation covers all nine and any future one.
    ],
    'AiError.php' => [
        'ai_not_configured',   // AiException passes the code AiError::classify() chose
        'ai_auth',
        'ai_model_not_found',
        'ai_no_vision',
        'ai_quota',
        'ai_rate_limited',
        'ai_unavailable',
        'ai_network',
        'ai_blocked_host',
        'ai_bad_response',
        'ai_provider_error',
    ],
    'WriteGuard.php' => [
        'virus_failed',   // the staging helpers moved here from FileManager: same
        'dlp_failed',     // dynamic code, picked by whichever scanner is active.
    ],
];
foreach ($declaredDynamic as $codes) {
    foreach ($codes as $code) {
        $thrown[$code] = true;
    }
}
$undeclared = array_values(array_filter(
    $dynamicSites ?? [],
    static fn ($site) => !isset($declaredDynamic[explode(':', $site)[0]])
));
if ($undeclared !== []) {
    echo "  {$red}✗ ApiException with a non-literal error_code at " . implode(', ', $undeclared)
        . " — add its codes to \$declaredDynamic in this file so they get i18n-checked{$reset}\n";
    $errors++;
}
$enErr = $enData['error'] ?? [];
$missingErr = array_values(array_filter(array_keys($thrown), static fn ($c) => !array_key_exists($c, $enErr)));
sort($missingErr);
if ($missingErr === []) {
    echo "  {$green}✓{$reset} every thrown error_code has an error.* i18n key (" . count($thrown) . " codes)\n";
} else {
    echo "  {$red}✗ error_codes thrown without an error.* key (raw English leaks to i18n users): " . implode(', ', $missingErr) . "{$reset}\n";
    $errors++;
}

// --- The UI's language menus list exactly the shipped languages ---
preg_match('/\blocales:\s*\[([^\]]*)\]/', (string) file_get_contents(__DIR__ . '/../../assets/src/core/state.js'), $m);
preg_match_all("/'([a-z-]+)'/", $m[1] ?? '', $uiList);
$uiLocales = $uiList[1];
$shipped = array_map(static fn ($f) => basename($f, '.json'), $files);
sort($uiLocales);
sort($shipped);
if ($uiLocales === $shipped) {
    echo "  {$green}✓{$reset} UI language list matches lang/*.json (" . count($shipped) . " languages)\n";
} else {
    echo "  {$red}✗ `locales` in assets/src/core/state.js differs from lang/*.json{$reset}\n";
    $errors++;
}

// --- Summary ---
echo "\n{$cyan}══════════════════════════════════════════════════{$reset}\n";
if ($errors === 0) {
    echo "{$green}All tests passed!{$reset} (" . count($files) . " languages, " . count($enKeys) . " keys each)\n";
} else {
    echo "{$red}{$errors} error(s) found.{$reset}\n";
}
echo "\n";

exit($errors > 0 ? 1 : 0);

// --- Helper functions ---

function flattenKeys(array $arr, string $prefix = ''): array
{
    $keys = [];
    foreach ($arr as $k => $v) {
        $full = $prefix !== '' ? "{$prefix}.{$k}" : $k;
        if (is_array($v)) {
            $keys = array_merge($keys, flattenKeys($v, $full));
        } else {
            $keys[] = $full;
        }
    }
    return $keys;
}

function resolveKey(array $arr, string $key): ?string
{
    $parts = explode('.', $key);
    $current = $arr;
    foreach ($parts as $part) {
        if (!is_array($current) || !array_key_exists($part, $current)) {
            return null;
        }
        $current = $current[$part];
    }
    return is_string($current) ? $current : null;
}
