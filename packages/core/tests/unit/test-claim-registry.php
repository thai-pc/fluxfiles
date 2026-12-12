<?php

/**
 * ClaimRegistry (CLAIM-REGISTRY-DESIGN.md, PR 3): the table must agree with `Claims` (every
 * property has a row, declared types and absent-claim defaults match), with the deprecated
 * LicenseStatus::MODULE_CLAIMS, the frozen module -> UI-claim list and Claims::isAllowed().
 * The decoder, isAllowed(), ModuleRegistry::unavailableFor() and LicenseStatus now read it.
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
// The module -> UI-claim list ModuleRegistry::UI_CLAIMS held before the registry replaced it (order matters: it is the order unavailableFor() reports).
$ui = [
    'share' => 'allow_share', 'intake' => 'allow_intake', 'versioning' => 'allow_versioning', 'ai' => 'allow_ai_vision', 'ocr' => 'allow_ocr',
    'virus' => 'allow_virus_scan', 'backup' => 'allow_backup', 'audit-export' => 'allow_audit_export', 'legal-hold' => 'allow_legal_hold',
];
check('uiModuleGates() equals the frozen former UI_CLAIMS', ClaimRegistry::uiModuleGates() === $ui);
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

// Decoder wiring.
$ctorParams = array_map(static fn (ReflectionParameter $p) => $p->getName(), (new ReflectionMethod(Claims::class, '__construct'))->getParameters());
$ctorClaims = ClaimRegistry::CTOR_CLAIMS;
check('CTOR_CLAIMS are the first table rows, in constructor-argument order',
    array_keys($ctorClaims) === array_slice($names, 0, count($ctorClaims))
    && array_values($ctorClaims) === range(0, count($ctorClaims) - 1)
    && array_map(static fn ($n) => $rows[$n]['property'], array_keys($ctorClaims)) === $ctorParams);
check('position() is the row index; raw() and property() agree with get()',
    ClaimRegistry::position('sub') === 0 && ClaimRegistry::position($names[120]) === 120 && ClaimRegistry::position('nope') === null
    && ClaimRegistry::raw('allow_share')[0] === 'allowShare' && ClaimRegistry::raw('nope') === null
    && ClaimRegistry::property('share_url_ttl') === 'shareUrlTtl' && ClaimRegistry::property('shareUrlTtl') === null);
// An absent claim keeps the property's declared default, except where the row says otherwise: ABSENT_ASSIGNED must be exactly those rows
// (the constructor rows and srcset_widths, which has its own rule, are decoded separately).
$declared = $ref->getDefaultProperties();
$differs = [];
foreach ($rows as $n => $r) {
    if (isset($ctorClaims[$n]) || $n === 'srcset_widths' || $r['type'] === 'group') {
        continue;
    }
    if (array_key_exists($r['property'], $declared) && $declared[$r['property']] !== $r['default']) {
        $differs[] = $n;
    }
}
check('ABSENT_ASSIGNED lists exactly the rows whose default differs from the declared one (' . implode(',', $differs) . ')', $differs === ClaimRegistry::ABSENT_ASSIGNED);
$groupDeclared = [];
foreach ($rows as $n => $r) {
    if ($r['type'] === 'group' && !isset($ctorClaims[$n]) && (!array_key_exists($r['property'], $declared) || $declared[$r['property']] !== $r['default'])) {
        $groupDeclared[] = $n;
    }
}
check('group rows keep their declared default when absent (' . implode(',', $groupDeclared) . ')', $groupDeclared === []);
$mr = new ReflectionClass(ModuleRegistry::class);
check('ModuleRegistry has no private UI_CLAIMS copy any more', !$mr->hasConstant('UI_CLAIMS'));
$derived = [];
foreach (ModuleRegistry::ids() as $id) {
    $derived[$id] = ClaimRegistry::moduleGate($id);
}
check('every module has an entry in the derived map and in the deprecated MODULE_CLAIMS', $derived === LicenseStatus::MODULE_CLAIMS);

echo "\n";
if ($failed > 0) {
    echo "\033[31m$failed check(s) failed.\033[0m\n";
    exit(1);
}
echo "\033[32mAll $passed checks passed!\033[0m\n";
