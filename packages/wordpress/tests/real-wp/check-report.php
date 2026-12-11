<?php
/**
 * Summarise a Plugin Check or PHPCS JSON report and decide pass/fail.
 *
 *   php check-report.php plugin-check <output-file> [--expect-errors]
 *   php check-report.php phpcs <report.json> [--expect-errors]
 *
 * `wp plugin check --format=json` prints `FILE: <path>` followed by a JSON array of
 * findings per file, or "Success: Checks complete. No errors found." It exits 0 even
 * when it finds errors, so its output is parsed here. Prints every ERROR and WARNING,
 * then exits 1 on any ERROR (or on output it does not recognise, so a checker that did
 * not run never reads as clean). With --expect-errors (the sentinel plugin) it exits 0
 * only when there is at least one ERROR.
 */

declare(strict_types=1);

[$kind, $file] = [$argv[1] ?? '', $argv[2] ?? ''];
$expectErrors = in_array('--expect-errors', $argv, true);
if (!in_array($kind, ['plugin-check', 'phpcs'], true) || !is_file($file)) {
    fwrite(STDERR, "usage: php check-report.php plugin-check|phpcs <file> [--expect-errors]\n");
    exit(2);
}

$raw = (string) file_get_contents($file);
$findings = [];   // [type, file, line, code, message]
$recognised = false;

if ($kind === 'plugin-check') {
    if (str_contains($raw, 'Checks complete. No errors found.')) {
        $recognised = true;
    }
    $current = null;
    foreach (preg_split('/\R/', $raw) as $line) {
        if (str_starts_with($line, 'FILE: ')) {
            $current = substr($line, 6);
            continue;
        }
        if ($current !== null && str_starts_with(ltrim($line), '[')) {
            $rows = json_decode($line, true);
            if (!is_array($rows)) {
                continue;
            }
            $recognised = true;
            foreach ($rows as $r) {
                $findings[] = [(string) ($r['type'] ?? '?'), $current, (int) ($r['line'] ?? 0),
                    (string) ($r['code'] ?? ''), html_entity_decode((string) ($r['message'] ?? ''), ENT_QUOTES)];
            }
            $current = null;
        }
    }
} else {
    // PHPCS may print warnings (e.g. about the PHP version) before the JSON object.
    $start = strpos($raw, '{"totals"');
    $report = $start === false ? null : json_decode(substr($raw, $start), true);
    if (is_array($report) && isset($report['files'])) {
        $recognised = true;
        foreach ($report['files'] as $path => $f) {
            foreach ($f['messages'] ?? [] as $m) {
                $findings[] = [(string) $m['type'], (string) $path, (int) $m['line'],
                    (string) $m['source'], (string) $m['message']];
            }
        }
    }
}

if (!$recognised) {
    echo "Unrecognised {$kind} output (the checker did not run?):\n", substr($raw, 0, 4000), "\n";
    exit(1);
}

$errors = $warnings = 0;
foreach ($findings as [$type, $path, $line, $code, $message]) {
    $type === 'ERROR' ? $errors++ : $warnings++;
    echo "{$type} {$path}:{$line} [{$code}] {$message}\n";
}
echo "{$kind}: {$errors} error(s), {$warnings} warning(s)\n";

if ($expectErrors) {
    if ($errors === 0) {
        echo "The sentinel plugin produced no ERROR: the checker is not checking.\n";
        exit(1);
    }
    exit(0);
}
exit($errors > 0 ? 1 : 0);
