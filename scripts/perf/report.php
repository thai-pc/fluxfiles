<?php

declare(strict_types=1);

/*
 * Merge one run's pieces (api-json.json, api-db.json, ui.json, payload.json) into results.json and
 * results.md, with the machine/state the numbers were taken on.
 *
 *   php scripts/perf/report.php --dir=<run dir> [--elapsed=<seconds>]
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}
$opt = [];
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--([a-z-]+)=(.*)$/s', $a, $m)) {
        $opt[$m[1]] = $m[2];
    }
}
$dir = $opt['dir'] ?? '';
if ($dir === '' || !is_dir($dir)) {
    fwrite(STDERR, "report: --dir=<run dir> required\n");
    exit(1);
}
$repo = realpath(__DIR__ . '/../..');
$read = static fn(string $f) => is_file("{$dir}/{$f}") ? json_decode((string) file_get_contents("{$dir}/{$f}"), true) : null;
$sh = static fn(string $cmd): string => trim((string) @shell_exec($cmd . ' 2>/dev/null'));

$cpu = PHP_OS_FAMILY === 'Darwin'
    ? $sh('sysctl -n machdep.cpu.brand_string')
    : $sh("grep -m1 'model name' /proc/cpuinfo | cut -d: -f2");
$cores = PHP_OS_FAMILY === 'Darwin' ? $sh('sysctl -n hw.ncpu') : $sh('nproc');
$memBytes = PHP_OS_FAMILY === 'Darwin' ? (int) $sh('sysctl -n hw.memsize') : 1024 * (int) $sh("awk '/MemTotal/{print $2}' /proc/meminfo");
$results = [
    'schema' => 1,
    'machine' => [
        'date' => gmdate('c'),
        'git_commit' => $sh("git -C " . escapeshellarg($repo) . " rev-parse --short HEAD"),
        'git_describe' => $sh("git -C " . escapeshellarg($repo) . " describe --tags --match 'core-v*' --always"),
        'os' => php_uname('s') . ' ' . php_uname('r') . ' ' . php_uname('m'),
        'cpu' => trim($cpu),
        'cores' => (int) $cores,
        'memory_gb' => $memBytes > 0 ? round($memBytes / 1073741824, 1) : null,
        'php' => PHP_VERSION,
        'node' => $sh('node -v'),
        'server' => 'php -S (PHP_CLI_SERVER_WORKERS=4), opcache.enable_cli=1, memory_limit=256M',
        'elapsed_s' => isset($opt['elapsed']) ? (int) $opt['elapsed'] : null,
        'load_avg_start' => (string) getenv('PERF_LOAD_START'),
        'load_avg_end' => (string) getenv('PERF_LOAD_END'),
    ],
    'api' => [],
    'ui' => $read('ui.json'),
    'payload' => $read('payload.json'),
];
foreach (['json', 'db'] as $b) {
    $r = $read("api-{$b}.json");
    if ($r) {
        $r['setup'] = $read("setup-{$b}.json");
        $results['api'][$b] = $r;
    }
}
file_put_contents("{$dir}/results.json", json_encode($results, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

// ---- markdown ----------------------------------------------------------------------------------
$m = $results['machine'];
$md = "# FluxFiles core performance run\n\n";
$md .= "| | |\n|---|---|\n";
foreach (['date', 'git_describe', 'git_commit', 'os', 'cpu', 'cores', 'memory_gb', 'php', 'node', 'server', 'elapsed_s', 'load_avg_start', 'load_avg_end'] as $k) {
    $md .= "| {$k} | " . ($m[$k] ?? '') . " |\n";
}

$labels = [
    'floor_static_file' => 'Static file via router.php (no API, floor)',
    'floor_public_api' => 'Public API route `/lang` (bootstrap, no JWT)',
    'trivial_auth' => 'Trivial authed route `/modules/unavailable`',
    'list_1k_p1' => 'List 1k folder, page 1 (UI default: limit 200, date desc)',
    'list_1k_p2' => 'List 1k folder, page 2 (cursor)',
    'list_1k_name' => 'List 1k folder, page 1 sorted by name',
    'list_1k_all' => 'List 1k folder, unpaged (limit=0)',
    'list_10k_p1' => 'List 10k folder, page 1 (UI default)',
    'list_10k_p2' => 'List 10k folder, page 2 (cursor)',
    'list_10k_name' => 'List 10k folder, page 1 sorted by name',
    'list_tree_dirs' => 'Folder tree (root, dirs_only)',
    'search_hit' => 'Search `file-0042` (limit 200)',
    'search_miss' => 'Search, no match',
    'search_folders' => 'Search folders',
    'usage_cached' => 'Usage dashboard (cached)',
    'usage_cold' => 'Usage dashboard (recomputed, 11k files)',
    'metadata_get' => 'Metadata get',
    'meta_stat' => 'File stat `/meta`',
    'upload_10kb' => 'Upload 10 KB',
    'upload_5mb' => 'Upload 5 MB',
    'img_cold_400' => '`/img` thumb width=400, first transform',
    'img_warm_400' => '`/img` thumb width=400, cached variant',
];
if ($results['api']) {
    $bs = array_keys($results['api']);
    $first = $results['api'][$bs[0]];
    $md .= "\n## API (ms, N={$first['runs']} after {$first['warmup']} warmup; p50 / p95)\n\n";
    $md .= '| Scenario | ' . implode(' | ', array_map(fn($b) => "{$b} p50 | {$b} p95", $bs)) . " | resp bytes |\n";
    $md .= '|---|' . str_repeat('---:|---:|', count($bs)) . "---:|\n";
    foreach ($labels as $k => $label) {
        $row = "| {$label} |";
        $bytes = '';
        foreach ($bs as $b) {
            $s = $results['api'][$b]['results'][$k] ?? null;
            $row .= $s ? " {$s['p50_ms']} | {$s['p95_ms']} |" : ' | |';
            $bytes = $bytes ?: ($s ? number_format($s['bytes']) : '');
        }
        $md .= $row . " {$bytes} |\n";
    }
}

if ($results['api']) {
    $md .= "\nSetup (not part of the budget): ";
    $parts = [];
    foreach ($results['api'] as $b => $r) {
        foreach (($r['setup'] ?? []) as $k => $v) {
            $parts[] = "{$b} {$k}={$v}";
        }
    }
    $md .= implode(', ', $parts) . "\n";
}

if ($ui = $results['ui']) {
    $md .= "\n## UI (standalone `/public/`, Chromium headless, cold browser cache, N={$ui['runs']}; p50 / p95)\n\n";
    $md .= "| Folder | to interactive: raw / gzip / requests | to network idle: raw / gzip / requests | first file row ms | interactive ms | select-all ms |\n";
    $md .= "|---|---|---|---|---|---|\n";
    foreach ($ui['folders'] as $f => $r) {
        $md .= sprintf("| %s | %s / %s / %d | %s / %s / %d | %s / %s | %s / %s | %s / %s |\n", $f,
            number_format($r['bytes_raw']), number_format($r['bytes_gzip']), $r['requests'],
            number_format($r['bytes_all_raw'] ?? 0), number_format($r['bytes_all_gzip'] ?? 0), $r['requests_all'] ?? 0,
            $r['first_row_ms']['p50'], $r['first_row_ms']['p95'],
            $r['interactive_ms']['p50'], $r['interactive_ms']['p95'],
            $r['select_all_ms']['p50'], $r['select_all_ms']['p95']);
    }
    if (!empty($ui['first_load_resources'])) {
        $md .= "\nFirst-load resources (1k folder, until interactive; gzip = level 6, what a gzip-enabled server would send):\n\n";
        $md .= "| Resource | raw | gzip |\n|---|---:|---:|\n";
        foreach ($ui['first_load_resources'] as $res) {
            $md .= "| `{$res['url']}` | " . number_format($res['raw']) . ' | ' . number_format($res['gzip']) . " |\n";
        }
    }
}

if ($p = $results['payload']) {
    $md .= "\n## Static payload\n\n| File | raw bytes | gzip -6 |\n|---|---:|---:|\n";
    foreach ($p['files'] as $f => $s) {
        $md .= "| `{$f}` | " . number_format($s['raw']) . ' | ' . number_format($s['gzip']) . " |\n";
    }
    $md .= "\n| File | lines |\n|---|---:|\n";
    foreach ($p['lines'] as $f => $n) {
        $md .= "| `{$f}` | " . number_format($n) . " |\n";
    }
}
file_put_contents("{$dir}/results.md", $md);
echo $md;
