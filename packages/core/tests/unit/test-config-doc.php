<?php

/**
 * Config-doc coverage guard, both ways. Every JWT claim Claims decodes (the ClaimRegistry
 * rows, plus any literal `$payload->X` read still in Claims.php) MUST be documented in
 * docs/reference/CONFIG.md (the single config reference), and every claim row in CONFIG.md §2
 * must be a decoded claim or one of ClaimRegistry::NOT_DECODED, so the docs can't drift in
 * either direction. Mirrors the i18n guard (test-i18n.php).
 *
 * Usage: php packages/core/tests/unit/test-config-doc.php
 */

declare(strict_types=1);

$green = "\033[32m"; $red = "\033[31m"; $cyan = "\033[36m"; $reset = "\033[0m";

require_once __DIR__ . '/../../vendor/autoload.php';

use FluxFiles\ClaimRegistry;

$claimsFile = __DIR__ . '/../../api/Claims.php';
$configDoc  = __DIR__ . '/../../../../docs/reference/CONFIG.md';

echo "\n{$cyan}══ Config-doc coverage (docs/reference/CONFIG.md) ══{$reset}\n\n";

if (!is_file($configDoc)) {
    fwrite(STDERR, "  {$red}FAIL{$reset} docs/reference/CONFIG.md not found at {$configDoc}\n");
    exit(1);
}

$src = (string) file_get_contents($claimsFile);
$doc = (string) file_get_contents($configDoc);

// Every claim key read off the JWT payload.
preg_match_all('/\$payload->([a-z_0-9]+)/', $src, $m);
$literal = array_values(array_unique($m[1]));
$claims = array_values(array_unique(array_merge(ClaimRegistry::names(), $literal)));
sort($claims);

$missing = [];
foreach ($claims as $claim) {
    // CONFIG.md documents every claim as `claim` (backtick-wrapped). Accept that or a
    // bare word-boundary mention, so the guard is about presence, not formatting.
    if (strpos($doc, '`' . $claim . '`') === false
        && !preg_match('/\b' . preg_quote($claim, '/') . '\b/', $doc)) {
        $missing[] = $claim;
    }
}

echo '  Claims checked (registry + literal reads in Claims.php): ' . count($claims) . "\n";

// Reverse: a CONFIG.md §2 claim row that no longer exists (or never did) is drift too.
// §2.14 lists static SFTP disk keys, not claims, so the scan stops before it.
$from = (int) strpos($doc, '## 2. JWT claims');
$to = strpos($doc, '### 2.14');
$section = substr($doc, $from, $to === false ? null : $to - $from);
preg_match_all('/^\|\s*`([a-z_0-9]+)`\s*\|/m', $section, $rows);
$known = array_merge(ClaimRegistry::names(), ClaimRegistry::NOT_DECODED);
$stale = array_values(array_diff(array_unique($rows[1]), $known));
if ($stale !== []) {
    echo "  {$red}✗ CONFIG.md §2 documents claims Claims never decodes (remove them, or add to ClaimRegistry::NOT_DECODED):{$reset} " . implode(', ', $stale) . "\n";
    echo "\n{$red}1 error(s) found.{$reset}\n";
    exit(1);
}
echo '  ' . count(array_unique($rows[1])) . " claim rows in CONFIG.md §2, all known\n";

if ($missing !== []) {
    echo "  {$red}✗ undocumented claims (add them to docs/reference/CONFIG.md §2):{$reset} " . implode(', ', $missing) . "\n";
    echo "\n{$red}1 error(s) found.{$reset}\n";
    exit(1);
}

echo "  {$green}✓ every claim is documented in docs/reference/CONFIG.md{$reset}\n";
echo "\n{$green}All tests passed!{$reset}\n";
exit(0);
