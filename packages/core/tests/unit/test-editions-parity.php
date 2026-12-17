<?php

/**
 * The edition presets have ONE definition, packages/core/data/editions.json
 * (docs/design/EDITIONS-DESIGN.md). This guard keeps everything that reads or mirrors it honest:
 *
 *   - the generated copies (core, Laravel, node, python, the WordPress smoke fixture) are fresh;
 *   - a preset only turns on claims that exist, and each module claim belongs to a module the
 *     edition includes (a preset must never hand out a claim its licence would not unlock);
 *   - the licence server's plans (services/license-server/Plans.php) unlock exactly the modules
 *     the edition lists, and name no edition that is not defined here;
 *   - every module an edition lists is a real module id.
 *
 * Usage: php packages/core/tests/unit/test-editions-parity.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use FluxFiles\ClaimRegistry;
use FluxFiles\Editions;

$root = dirname(__DIR__, 4);
$errors = 0;
$n = 0;
$check = static function (bool $ok, string $what) use (&$errors, &$n): void {
    $n++;
    if ($ok) { echo "  \033[32m✓\033[0m {$what}\n"; return; }
    echo "  \033[31m✗ {$what}\033[0m\n";
    $errors++;
};

$doc = json_decode((string) file_get_contents($root . '/packages/core/data/editions.json'), true);
$editions = $doc['editions'] ?? [];

exec('php ' . escapeshellarg($root . '/scripts/gen-editions.php') . ' --check 2>&1', $out, $rc);
$check($rc === 0, 'the generated presets are fresh (scripts/gen-editions.php --check)' . ($rc === 0 ? '' : ': ' . implode(' ', $out)));

$check(array_keys($editions) === Editions::names(), 'core Editions lists the same editions in the same order');
$check(isset($editions['free']) && $editions['free']['claims'] === [] && $editions['free']['modules'] === [], '`free` unlocks nothing');

// The 13 paid modules, read from the registry source so a new module cannot slip past.
$moduleIds = array_values(array_unique(array_filter(array_map(
    static fn (string $c) => (ClaimRegistry::get($c)['module'] ?? null),
    ClaimRegistry::names()
), 'is_string')));
$moduleIds[] = 'sso';   // switched on server-side, owns no allow_* claim

foreach ($editions as $name => $e) {
    foreach ($e['claims'] as $claim) {
        $row = ClaimRegistry::get($claim);
        $check($row !== null, "{$name}: claim {$claim} exists in the claim registry");
        $mod = $row['module'] ?? null;
        if (is_string($mod)) {
            $check(in_array($mod, $e['modules'], true), "{$name}: claim {$claim} belongs to module {$mod}, which the edition includes");
        }
    }
    foreach ($e['modules'] as $m) {
        $check(in_array($m, $moduleIds, true), "{$name}: module '{$m}' is a real module id");
    }
    // Editions nest: each paid tier includes the one below it.
}
$order = ['pro', 'studio', 'enterprise'];
for ($i = 1; $i < count($order); $i++) {
    $lo = $editions[$order[$i - 1]]; $hi = $editions[$order[$i]];
    $check(!array_diff($lo['modules'], $hi['modules']) && !array_diff($lo['claims'], $hi['claims']), "{$order[$i]} includes everything {$order[$i - 1]} has");
}

// Aliases resolve to a real edition and do not shadow one.
foreach (($doc['deprecated_aliases'] ?? []) as $alias => $target) {
    $check(isset($editions[$target]) && !isset($editions[$alias]), "alias '{$alias}' -> '{$target}' points at a real edition");
}

// The licence server's plans.
require_once $root . '/services/license-server/Plans.php';
foreach (\FluxFiles\LicenseServer\Plans::all() as $plan => $p) {
    if (!isset($p['edition'])) { continue; }      // renewals copy the buyer's licence
    $ed = (string) $p['edition'];
    if ($ed === 'support') {
        $check(($p['modules'] ?? []) === [], "plan {$plan}: support unlocks no module");
        continue;
    }
    $check(isset($editions[$ed]), "plan {$plan}: edition '{$ed}' is defined in editions.json");
    if (isset($editions[$ed])) {
        $a = $editions[$ed]['modules']; $b = $p['modules'] ?? [];
        sort($a); sort($b);
        $check($a === $b, "plan {$plan}: unlocks exactly the modules of edition '{$ed}'");
    }
}

echo $errors ? "\n\033[31m{$errors} of {$n} checks failed.\033[0m\n" : "\n\033[32mAll {$n} checks passed!\033[0m\n";
exit($errors ? 1 : 0);
