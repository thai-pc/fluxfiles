<?php

/**
 * First-load budget of the standalone UI (CI job "ui-budget"). Limits: scripts/perf/budget.json.
 *
 *   php scripts/perf/budget.php                    # bytes: gzip -9 of the served page and its two scripts
 *   php scripts/perf/budget.php --ui=path/ui.json  # time to the first file row and to interactive (run.sh)
 *
 * --budget=path reads other limits. Exit 1 when a limit is exceeded.
 */

declare(strict_types=1);

$root = dirname(__DIR__, 2);
$core = $root . '/packages/core';
// Not getopt(): it skips a flag it does not know, and `--ui=` from an unset variable.
$opts = [];
foreach (array_slice($argv, 1) as $arg) {
    if (!preg_match('/\A--(ui|budget)=(.+)\z/s', $arg, $m)) {
        fail("unknown or empty argument '{$arg}' (use --ui=path or --budget=path)");
    }
    $opts[$m[1]] = $m[2];
}
$budgetFile = $opts['budget'] ?? __DIR__ . '/budget.json';
$budget = json_decode((string) @file_get_contents($budgetFile), true);
if (!is_array($budget)) {
    fail("cannot read {$budgetFile}");
}

function fail(string $message): void
{
    fwrite(STDERR, "budget: {$message}\n");
    exit(1);
}

/** A missing or empty file would measure as next to nothing and pass. */
function asset(string $path): string
{
    $body = is_file($path) ? (string) file_get_contents($path) : '';
    if ($body === '') {
        fail("{$path} is missing or empty (bash scripts/build-ui.sh)");
    }
    return $body;
}

/** The `src` of every <script> element that has one, in any quoting, without its query string. */
function scriptSources(string $html): array
{
    preg_match_all('~<script(?=[\s/>])((?:[^>"\']++|"[^"]*+"|\'[^\']*+\')*+)>.*?(?:</script\s*+>|\z)~si', $html, $tags);
    $sources = [];
    foreach ($tags[1] as $attributes) {
        preg_match_all('~([^\s/>"\'=]++)(?:\s*+=\s*+(?|"([^"]*+)"|\'([^\']*+)\'|([^\s>]++)))?~', $attributes, $attrs, PREG_SET_ORDER);
        foreach ($attrs as $attr) {
            if (strtolower($attr[1]) === 'src') {
                $sources[] = explode('?', $attr[2] ?? '')[0];
                break;
            }
        }
    }
    return $sources;
}

/** Prints the table (also into the GitHub job summary) and says whether every row is within its limit. */
function table(string $title, array $rows): bool
{
    $md = "### {$title}\n\n| what | measured | limit | |\n|---|---:|---:|---|\n";
    $ok = true;
    foreach ($rows as [$name, $value, $limit]) {
        $ok = $ok && $value <= $limit;
        $md .= sprintf("| %s | %s | %s | %s |\n", $name, number_format($value), number_format($limit), $value <= $limit ? 'ok' : 'OVER');
    }
    echo $md;
    $summary = getenv('GITHUB_STEP_SUMMARY');
    if (is_string($summary) && $summary !== '') {
        file_put_contents($summary, $md . "\n", FILE_APPEND);
    }
    return $ok;
}

/**
 * The page as core serves it (compacted, hashed asset URLs, English boot strings), from a child
 * PHP running api/index.php. Real env vars win over any .env, so these pin what shapes the body.
 */
function servedPage(string $core): string
{
    $env = [
        'PATH' => (string) getenv('PATH'),
        'FLUXFILES_SECRET' => bin2hex(random_bytes(32)),
        'FLUXFILES_LOCALE' => 'en',
        'FLUXFILES_DEBUG' => '0',
        'FLUXFILES_DEV_TOKEN_URL' => '0',
        'FLUXFILES_DEMO' => '0',
        'FLUXFILES_SSO_ENABLED' => 'false',
        'FLUXFILES_LICENSE_AUTO_REFRESH' => '0',
    ];
    $code = '$_SERVER["REQUEST_METHOD"] = "GET"; $_SERVER["REQUEST_URI"] = "/public/index.html"; require $argv[1];';
    $proc = proc_open(
        [PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'variables_order=EGPCS', '-r', $code, '--', $core . '/api/index.php'],
        [1 => ['pipe', 'w']],
        $pipes,
        null,
        $env
    );
    if (!is_resource($proc)) {
        fail('cannot start PHP');
    }
    $html = (string) stream_get_contents($pipes[1]);
    if (proc_close($proc) !== 0 || strpos($html, 'window.__FM_LOCALE__ = { locale: "en"') === false) {
        fail('core did not serve the UI page (is `composer install -d packages/core` done?)');
    }
    return $html;
}

if (isset($opts['ui'])) {
    $timing = $budget['timing'];
    $ui = json_decode((string) @file_get_contents($opts['ui']), true);
    $base = json_decode((string) file_get_contents(__DIR__ . '/' . $timing['baseline']), true);
    $rows = [];
    foreach (['1k', '10k'] as $folder) {
        foreach (['first_row_ms' => 'first file row', 'interactive_ms' => 'interactive'] as $key => $label) {
            $value = $ui['folders'][$folder][$key]['p50'] ?? null;
            if ($value === null) {
                fail("{$opts['ui']} has no {$key} for the {$folder} folder");
            }
            $rows[] = ["{$label}, {$folder} files (ms, p50)", (int) round($value), (int) round($base['ui']['folders'][$folder][$key]['p50'] * $timing['factor'])];
        }
    }
    if (!table("UI timing: limit = {$timing['baseline']} x {$timing['factor']}", $rows)) {
        fail("the UI got much slower than the 1.12 baseline. Find the regression (bash scripts/perf/run.sh; see scripts/perf/README.md)."
            . " Re-run the job once if the runner was plainly overloaded. The factor is timing.factor in scripts/perf/budget.json.");
    }
    exit(0);
}

$html = servedPage($core);

// The budget names every script of the first load: a new one must not slip past it.
$loaded = scriptSources($html);
$scripts = ['fm.min.js' => 'fm.min.js', 'alpine.min.js' => 'vendor/alpine/alpine.min.js'];
$expected = array_map(static fn(string $f): string => '../assets/' . $f, array_values($scripts));
if ($loaded !== $expected) {
    fail('the page loads ' . implode(', ', $loaded) . ' but the budget covers ' . implode(', ', $expected) . '. Update scripts/perf/budget.php and budget.json.');
}

$sizes = ['index.html' => strlen((string) gzencode($html, 9))];
foreach ($scripts as $name => $file) {
    $sizes[$name] = strlen((string) gzencode(asset("{$core}/assets/{$file}"), 9));
}
$sizes['total'] = array_sum($sizes);

$rows = [];
foreach ($sizes as $name => $size) {
    $limit = $budget['bytes_gzip9'][$name] ?? null;
    if (!is_int($limit)) {
        fail("{$budgetFile} has no bytes_gzip9 limit for {$name}");
    }
    $rows[] = [$name, $size, $limit];
}
if (!table('First load, bytes (gzip -9)', $rows)) {
    fail("the first load is over its budget. Move code behind a lazy chunk or strings into a deferred namespace."
        . " If the growth is wanted, raise the limit in scripts/perf/budget.json to the measured value plus about 2 %,"
        . " in the same pull request, and say why there.");
}
