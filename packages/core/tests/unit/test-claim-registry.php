<?php

/**
 * ClaimRegistry (CLAIM-REGISTRY-DESIGN.md, PR 3): the table must agree with `Claims` (every
 * property has a row, declared types and absent-claim defaults match), with the module
 * lists that still live elsewhere (ModuleRegistry::UI_CLAIMS, LicenseStatus::MODULE_CLAIMS)
 * and with Claims::isAllowed(). Nothing in production reads the registry yet.
 *
 * Usage: php tests/unit/test-claim-registry.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use FluxFiles\ClaimRegistry;
use FluxFiles\Claims;
use FluxFiles\LicenseStatus;
use FluxFiles\ModuleRegistry;

$passed = 0;
$failed = 0;
function check(string $label, bool $ok): void
{
    global $passed, $failed;
    if ($ok) {
        $passed++;
        echo "  \033[32mPASS\033[0m $label\n";
    } else {
        $failed++;
        echo "  \033[31mFAIL\033[0m $label\n";
    }
}

$names = ClaimRegistry::names();
$rows = [];
foreach ($names as $n) {
    $rows[$n] = ClaimRegistry::get($n);
}
check('names are unique', count($names) === count(array_unique($names)));
check('121 claims decoded today', count($names) === 121);
$badName = array_filter($names, static fn ($n) => preg_match('/^[a-z][a-z0-9_]*$/', $n) !== 1);
check('names are snake_case', $badName === []);
check('get() of an unknown name is null', ClaimRegistry::get('nope') === null && ClaimRegistry::get('allowShare') === null);
check('NOT_DECODED is disjoint from the decoded names', array_intersect(ClaimRegistry::NOT_DECODED, $names) === []);

// Row shape.
$vocab = ClaimRegistry::SANITIZERS;
$shape = [];
foreach ($rows as $n => $r) {
    $id = is_array($r['sanitizer']) ? $r['sanitizer'][0] : $r['sanitizer'];
    if (!in_array($id, $vocab, true)) {
        $shape[] = "$n sanitizer $id";
    }
    if (!in_array($r['type'], ['bool', 'int', 'float', 'string', 'list', 'map', 'group'], true)) {
        $shape[] = "$n type {$r['type']}";
    }
    if (!is_bool($r['ui'])) {
        $shape[] = "$n ui";
    }
    foreach ((array) $r['module'] as $m) {
        if (!in_array($m, ModuleRegistry::ids(), true)) {
            $shape[] = "$n module $m";
        }
    }
}
check('every sanitizer id is in the vocabulary, type/ui/module are valid' . ($shape ? ' (' . implode(', ', $shape) . ')' : ''), $shape === []);

// Properties.
$ref = new ReflectionClass(Claims::class);
$props = [];
foreach ($ref->getProperties(ReflectionProperty::IS_PUBLIC) as $p) {
    if (!$p->isStatic()) {
        $props[$p->getName()] = $p;
    }
}
$ruleProps = array_unique(array_column($rows, 'property'));
check('every row names an existing Claims property', array_diff($ruleProps, array_keys($props)) === []);
check('every public Claims property has a row (missing: ' . implode(',', array_diff(array_keys($props), $ruleProps)) . ')', array_diff(array_keys($props), $ruleProps) === []);

// Declared type vs row type.
$phpFor = ['bool' => 'bool', 'int' => 'int', 'float' => 'float', 'string' => 'string', 'list' => 'array', 'map' => 'array', 'group' => 'array'];
$mismatch = [];
$byProp = [];
foreach ($rows as $n => $r) {
    $byProp[$r['property']][$n] = $r;
}
foreach ($byProp as $prop => $group) {
    $decl = $props[$prop]->getType();
    $first = reset($group);
    foreach ($group as $n => $r) {
        if ($r['default'] !== $first['default'] || $r['type'] !== $first['type'] || $r['module'] !== $first['module']) {
            $mismatch[] = "$prop rows disagree ($n)";
        }
    }
    if ($decl === null) {
        continue; // untyped property: pinned through the decoded value below
    }
    $want = $phpFor[$first['type']];
    // A group row's property is checked through its decoded value below (watermark/brands/byob are arrays, the webhook secret rows are scalars).
    if ($first['type'] !== 'group' && $decl->getName() !== $want) {
        $mismatch[] = "$prop declared {$decl->getName()}, row {$first['type']}";
    }
    if ($first['default'] === null && !$decl->allowsNull()) {
        $mismatch[] = "$prop default null but not nullable";
    }
}
check('declared property types match the rows' . ($mismatch ? ' (' . implode('; ', $mismatch) . ')' : ''), $mismatch === []);

// Absent-claim defaults: an empty payload decodes to each row's default.
$empty = Claims::fromJwtPayload((object) []);
$wrong = [];
foreach ($byProp as $prop => $group) {
    $row = reset($group);
    if ($empty->$prop !== $row['default']) {
        $wrong[] = $prop . ' = ' . json_encode($empty->$prop) . ' vs row ' . json_encode($row['default']);
    }
    $t = $row['type'];
    $v = $empty->$prop;
    $okType = $v === null || match ($t) {
        'bool' => is_bool($v), 'int' => is_int($v), 'float' => is_float($v), 'string' => is_string($v), default => is_array($v),
    };
    if (!$okType) {
        $wrong[] = "$prop decoded type";
    }
}
check('absent claim decodes to the row default' . ($wrong ? ' (' . implode('; ', $wrong) . ')' : ''), $wrong === []);

// Modules.
$gates = [];
foreach (ModuleRegistry::ids() as $id) {
    $gates[$id] = ClaimRegistry::moduleGate($id);
}
check('moduleGate() equals LicenseStatus::MODULE_CLAIMS (sso is null)', $gates === LicenseStatus::MODULE_CLAIMS && $gates['sso'] === null);
$ui = (new ReflectionClassConstant(ModuleRegistry::class, 'UI_CLAIMS'))->getValue();
check('uiModuleGates() equals ModuleRegistry::UI_CLAIMS', ClaimRegistry::uiModuleGates() === $ui);
$notGate = array_filter($names, static fn ($n) => str_starts_with($n, 'allow_') && ($rows[$n]['type'] !== 'bool'));
check('every allow_* claim is a bool', $notGate === []);
check('isGate() is true for allow_* rows, false for the rest',
    ClaimRegistry::isGate('allow_share') && ClaimRegistry::isGate('allow_url_import') && !ClaimRegistry::isGate('about')
    && !ClaimRegistry::isGate('show_hidden') && !ClaimRegistry::isGate('owner_only') && !ClaimRegistry::isGate('nope'));
$deny = [];
foreach (array_filter($gates) as $id => $gate) {
    $c = Claims::fromJwtPayload((object) [$gate => true]);
    if (!$c->isAllowed($gate) || Claims::fromJwtPayload((object) [])->isAllowed($gate)) {
        $deny[] = $gate;
    }
}
check('isAllowed() honours every module gate (the 3-layer gate would 403 otherwise)' . ($deny ? ' (' . implode(',', $deny) . ')' : ''), $deny === []);
check('forModule(): share/intake read notify_*, legal-hold reads retention_rules, sso reads nothing',
    in_array('notify_to', ClaimRegistry::forModule('share'), true) && in_array('notify_to', ClaimRegistry::forModule('intake'), true)
    && in_array('retention_rules', ClaimRegistry::forModule('legal-hold'), true) && ClaimRegistry::forModule('sso') === []
    && !in_array('about', ClaimRegistry::forModule('share'), true));
$empties = array_filter(array_diff(ModuleRegistry::ids(), ['sso']), static fn ($id) => ClaimRegistry::forModule($id) === []);
check('every module but sso owns at least one claim', $empties === []);

echo "\n";
if ($failed > 0) {
    echo "\033[31m$failed check(s) failed.\033[0m\n";
    exit(1);
}
echo "\033[32mAll $passed checks passed!\033[0m\n";
