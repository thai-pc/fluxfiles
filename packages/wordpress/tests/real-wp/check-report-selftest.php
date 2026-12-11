<?php
/**
 * Self-test for check-report.php: the report must fail closed. Feeds it outputs that
 * Plugin Check really produces when something goes wrong (a truncated array, a PHP
 * fatal, an empty line after a header, ...) and asserts the exit code.
 *
 *   php packages/wordpress/tests/real-wp/check-report-selftest.php
 */

declare(strict_types=1);

$script = __DIR__ . '/check-report.php';
$warn = '[{"line":1,"column":1,"type":"WARNING","code":"w","message":"a warning","docs":""}]';
$err = '[{"line":2,"column":1,"type":"ERROR","code":"e","message":"an error","docs":""}]';
$ok = 'Success: Checks complete. No errors found.';

// [label, kind, output, extra args, expected exit code]
$cases = [
    ['clean run', 'plugin-check', "$ok\n", [], 0],
    ['warnings only', 'plugin-check', "FILE: a.php\n$warn\n\n", [], 0],
    ['an error', 'plugin-check', "FILE: a.php\n$warn\n\nFILE: b.php\n$err\n", [], 1],
    ['truncated array after a parsed block', 'plugin-check',
        "FILE: a.php\n$warn\n\nFILE: b.php\n[{\"line\":2,\"type\":\"ERROR\",\"code\":\"e\",\"mess\n", [], 1],
    ['PHP fatal instead of an array', 'plugin-check',
        "FILE: a.php\n$warn\n\nFILE: b.php\nPHP Fatal error:  Allowed memory size of 134217728 bytes exhausted\n", [], 1],
    ['PHP fatal after a success line', 'plugin-check',
        "$ok\nPHP Fatal error:  Uncaught Error in x.php:1\n", [], 1],
    ['empty line after a header (json_encode failed)', 'plugin-check',
        "FILE: a.php\n$warn\n\nFILE: b.php\n\n", [], 1],
    ['header at EOF', 'plugin-check', "FILE: a.php\n$warn\n\nFILE: b.php", [], 1],
    ['success string plus a garbled block', 'plugin-check', "$ok\nFILE: b.php\n[{\"type\":\n", [], 1],
    ['success string plus a parsed block', 'plugin-check', "$ok\nFILE: a.php\n$warn\n", [], 1],
    ['array with no header', 'plugin-check', "$err\n", [], 1],
    ['row with an unknown type', 'plugin-check', "FILE: a.php\n[{\"line\":1,\"type\":\"INFO\"}]\n", [], 1],
    ['nothing at all', 'plugin-check', '', [], 1],
    ['sentinel with errors', 'plugin-check', "FILE: a.php\n$err\n", ['--expect-errors'], 0],
    ['sentinel without errors', 'plugin-check', "FILE: a.php\n$warn\n", ['--expect-errors'], 1],
    ['sentinel, unrecognised output', 'plugin-check', "FILE: a.php\n\n", ['--expect-errors'], 1],
    ['phpcs clean', 'phpcs', '{"totals":{"errors":0,"warnings":0,"fixable":0},"files":{}}', [], 0],
    ['phpcs error', 'phpcs', '{"totals":{"errors":1,"warnings":0,"fixable":0},"files":{"a.php":{"errors":1,"warnings":0,'
        . '"messages":[{"message":"m","source":"s","severity":5,"fixable":false,"type":"ERROR","line":1,"column":1}]}}}', [], 1],
    ['phpcs truncated', 'phpcs', '{"totals":{"errors":1,"warnings":0,"fixable":0},"files":{"a.php":{"err', [], 1],
    ['phpcs fatal', 'phpcs', "PHP Fatal error:  Allowed memory size exhausted\n", [], 1],
];

$tmp = tempnam(sys_get_temp_dir(), 'fxcr');
$failed = 0;
foreach ($cases as [$label, $kind, $output, $extra, $want]) {
    file_put_contents($tmp, $output);
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' ' . $kind . ' ' . escapeshellarg($tmp);
    foreach ($extra as $arg) {
        $cmd .= ' ' . escapeshellarg($arg);
    }
    exec($cmd . ' 2>&1', $out, $code);
    $out = [];
    $pass = $code === $want;
    $failed += $pass ? 0 : 1;
    printf("%s %s (exit %d, want %d)\n", $pass ? 'ok  ' : 'FAIL', $label, $code, $want);
}
unlink($tmp);
echo $failed === 0 ? "check-report self-test: all passed\n" : "check-report self-test: {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
