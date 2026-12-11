<?php

declare(strict_types=1);

/*
 * Compare two perf runs and flag regressions.
 *
 *   php scripts/perf/compare.php <base results.json> <new results.json> [--threshold=10] [--min-ms=2] [--min-bytes=1024] [--fail]
 *
 * A metric regresses when the new value is worse than the base by more than --threshold percent AND
 * by more than the absolute noise floor (--min-ms for timings, --min-bytes for sizes). With --fail
 * the exit code is 1 when anything regressed, so the script can gate CI as a budget.
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}
$pos = [];
$opt = ['threshold' => '10', 'min-ms' => '2', 'min-bytes' => '1024'];
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--([a-z-]+)(?:=(.*))?$/s', $a, $m)) {
        $opt[$m[1]] = $m[2] ?? '1';
    } else {
        $pos[] = $a;
    }
}
if (count($pos) !== 2) {
    fwrite(STDERR, "usage: compare.php <base results.json> <new results.json> [--threshold=10] [--min-ms=2] [--min-bytes=1024] [--fail]\n");
    exit(2);
}
[$a, $b] = array_map(static function (string $f): array {
    $j = is_file($f) ? json_decode((string) file_get_contents($f), true) : null;
    if (!is_array($j)) {
        fwrite(STDERR, "compare: cannot read {$f}\n");
        exit(2);
    }
    return $j;
}, $pos);

/** Flatten a results.json into metric => [value, unit]. Lower is better for every metric. */
function flatten(array $r): array
{
    $out = [];
    foreach ($r['api'] ?? [] as $backend => $run) {
        foreach ($run['results'] ?? [] as $name => $s) {
            $out["api.{$backend}.{$name}.p50"] = [$s['p50_ms'], 'ms'];
            $out["api.{$backend}.{$name}.p95"] = [$s['p95_ms'], 'ms'];
            $out["api.{$backend}.{$name}.bytes"] = [$s['bytes'], 'B'];
        }
    }
    foreach ($r['ui']['folders'] ?? [] as $f => $s) {
        $out["ui.{$f}.bytes_raw"] = [$s['bytes_raw'], 'B'];
        $out["ui.{$f}.bytes_gzip"] = [$s['bytes_gzip'], 'B'];
        if (isset($s['bytes_all_gzip'])) {
            $out["ui.{$f}.bytes_all_gzip"] = [$s['bytes_all_gzip'], 'B'];
        }
        foreach (['first_row_ms', 'interactive_ms', 'select_all_ms'] as $k) {
            $out["ui.{$f}.{$k}.p50"] = [$s[$k]['p50'], 'ms'];
            $out["ui.{$f}.{$k}.p95"] = [$s[$k]['p95'], 'ms'];
        }
    }
    foreach ($r['payload']['files'] ?? [] as $f => $s) {
        $out["payload.{$f}.gzip"] = [$s['gzip'], 'B'];
    }
    foreach ($r['payload']['lines'] ?? [] as $f => $n) {
        $out["lines.{$f}"] = [$n, 'lines'];
    }
    return $out;
}

$fa = flatten($a);
$fb = flatten($b);
$threshold = (float) $opt['threshold'];
$floor = ['ms' => (float) $opt['min-ms'], 'B' => (float) $opt['min-bytes'], 'lines' => 0.0];
$regressions = 0;
$improvements = 0;
printf("base: %s (%s)  new: %s (%s)  threshold %.0f%%\n\n", $a['machine']['git_describe'] ?? '?', $a['machine']['date'] ?? '?',
    $b['machine']['git_describe'] ?? '?', $b['machine']['date'] ?? '?', $threshold);
if (($a['machine']['cpu'] ?? '') !== ($b['machine']['cpu'] ?? '')) {
    echo "WARNING: different CPUs ({$a['machine']['cpu']} vs {$b['machine']['cpu']}); timings are not comparable.\n\n";
}
printf("%-48s %12s %12s %9s\n", 'metric', 'base', 'new', 'delta');
foreach ($fb as $k => [$nv, $unit]) {
    if (!isset($fa[$k])) {
        printf("%-48s %12s %12s %9s\n", $k, '-', $nv . $unit, 'new');
        continue;
    }
    $ov = $fa[$k][0];
    $abs = $nv - $ov;
    $pct = $ov > 0 ? 100 * $abs / $ov : ($nv > 0 ? 100.0 : 0.0);
    $flag = '';
    if ($pct > $threshold && $abs > $floor[$unit] && $unit !== 'lines') {
        $flag = '  REGRESSION';
        $regressions++;
    } elseif ($pct < -$threshold && -$abs > $floor[$unit]) {
        $flag = '  faster/smaller';
        $improvements++;
    }
    printf("%-48s %12s %12s %+8.1f%%%s\n", $k, $ov . $unit, $nv . $unit, $pct, $flag);
}
foreach (array_diff_key($fa, $fb) as $k => [$ov, $unit]) {
    printf("%-48s %12s %12s %9s\n", $k, $ov . $unit, '-', 'gone');
}
echo "\n{$regressions} regression(s), {$improvements} improvement(s) beyond {$threshold}%.\n";
exit(isset($opt['fail']) && $regressions > 0 ? 1 : 0);
