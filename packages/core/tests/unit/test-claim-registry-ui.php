<?php

/**
 * ClaimRegistry <-> fm.js and its lazy chunks (CLAIM-REGISTRY-DESIGN.md, PR 3): the claims the UI reads from the
 * token (`_tokenPayload().x`, `(_tokenPayload() || {}).x`, `tokenAllows("x")`,
 * `proGate("x", ...)`, a registered UI module's `claim: "x"`) are exactly the rows marked `ui`. The UI keeps its own copy of the
 * list; this keeps the two equal. Reads through a variable (`tokenAllows(claim)`) are
 * invisible to the scan, but the claims they pass are string literals at their callers.
 *
 * Usage: php tests/unit/test-claim-registry-ui.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use FluxFiles\ClaimRegistry;

$js = (string) file_get_contents(__DIR__ . '/../../assets/fm.js');
foreach (glob(__DIR__ . '/../../assets/ui/*.js') as $chunk) {   // lazy chunks read claims too
    if (substr($chunk, -7) !== '.min.js') {
        $js .= (string) file_get_contents($chunk);
    }
}
$read = [];
foreach ([
    '/_tokenPayload\(\)\)?(?: \|\| \{\}\))?\.([a-z_0-9]+)/',
    '/tokenAllows\("([a-z_0-9]+)"/',
    '/proGate\("([a-z_0-9]+)"/',
    '/\bclaim: "([a-z_0-9]+)"/',          // FluxFilesUI.register(): read by proGate(action.claim)
] as $re) {
    preg_match_all($re, $js, $m);
    $read = array_merge($read, $m[1]);
}
$read = array_values(array_unique($read));
sort($read);

$ui = [];
foreach (ClaimRegistry::names() as $n) {
    if (ClaimRegistry::get($n)['ui']) {
        $ui[] = $n;
    }
}
sort($ui);

$errors = [];
foreach (array_diff($read, ClaimRegistry::names()) as $n) {
    $errors[] = "fm.js reads `$n`, which is not a decoded claim";
}
foreach (array_diff($read, $ui) as $n) {
    if (ClaimRegistry::get($n) !== null) {
        $errors[] = "fm.js reads `$n` but its registry row has ui=false";
    }
}
foreach (array_diff($ui, $read) as $n) {
    $errors[] = "registry row `$n` has ui=true but fm.js never reads it";
}

echo "\n  fm.js reads " . count($read) . ' claims; the registry marks ' . count($ui) . " as ui\n";
if ($errors !== []) {
    foreach ($errors as $e) {
        echo "  \033[31mFAIL\033[0m $e\n";
    }
    exit(1);
}
echo "  \033[32m✓ the UI's token reads and the registry's ui flags agree\033[0m\n";
echo "\n\033[32mAll tests passed!\033[0m\n";
