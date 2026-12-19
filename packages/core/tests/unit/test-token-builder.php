<?php

/**
 * FluxFiles\TokenBuilder — the claim forwarding every PHP host shares (docs/design/EDITIONS-DESIGN.md).
 *
 *   - every claim the registry knows is either forwarded or deliberately excluded (a new claim
 *     must not be silently dropped by the hosts);
 *   - each registry type coerces the way its docs say (bool/int/string/list/map, ZERO_OK, the
 *     watermark gate, the comma-string lists);
 *   - credentials and the host's base claims are never taken from the options;
 *   - applyOverrides() runs post-processors in order and merges the raw `claims` map last;
 *   - the role presets match fluxfiles_role_preset() and an unknown role throws.
 *
 * Usage: php packages/core/tests/unit/test-token-builder.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../../embed.php';

use FluxFiles\ClaimRegistry;
use FluxFiles\TokenBuilder;

$errors = 0;
$n = 0;
$check = static function (bool $ok, string $what) use (&$errors, &$n): void {
    $n++;
    if ($ok) { echo "  \033[32m✓\033[0m {$what}\n"; return; }
    echo "  \033[31m✗ {$what}\033[0m\n";
    $errors++;
};
$fwd = static function (array $ov): array {
    $p = [];
    TokenBuilder::forwardClaims($p, $ov);
    return $p;
};

// ── coverage ────────────────────────────────────────────────────────
$excluded = array_merge(TokenBuilder::BASE_CLAIMS, ClaimRegistry::SECRET_CLAIMS, ClaimRegistry::NOT_DECODED, ['webhook_secret']);
$sample = static function (string $name) {
    $row = ClaimRegistry::get($name);
    $type = $row['type'];
    if ($type === 'group') {
        return match ($name) {
            'watermark_opacity' => 0.5, 'watermark_font_size' => 24, 'watermark_enabled' => true, default => 'x',
        };
    }
    return match ($type) { 'bool' => true, 'int' => 7, 'string' => 'x', 'list' => ['a'], 'map' => ['a' => 1], default => 'x' };
};
$missed = [];
foreach (ClaimRegistry::names() as $name) {
    if (in_array($name, $excluded, true)) { continue; }
    $got = $fwd([$name => $sample($name), 'watermark_enabled' => true]);
    if (!array_key_exists($name, $got)) { $missed[] = $name; }
}
$check($missed === [], 'every registry claim outside the exclusions is forwarded' . ($missed ? ': ' . implode(', ', $missed) : ''));

foreach (TokenBuilder::BASE_CLAIMS as $name) {
    $check($fwd([$name => 'x']) === [], "base claim '{$name}' is not read from the options");
}
$check($fwd(['byob_disks' => ['a' => 'b'], 'webhook_secret_enc' => 'x']) === [], 'credential claims are never taken from the options');
$check($fwd(['not_a_claim' => 1, 'role' => 'admin', 'edition' => 'pro']) === [], 'unknown keys, `role` and `edition` are not forwarded');

// ── coercion ────────────────────────────────────────────────────────
$check($fwd(['allow_zip' => 0]) === ['allow_zip' => false], 'bool: 0 is forwarded as false (present, not empty)');
$check($fwd(['allow_zip' => null]) === [], 'bool: null is skipped');
$check($fwd(['allow_zip' => 'yes']) === ['allow_zip' => true], 'bool: a truthy string becomes true');
$check($fwd(['zip_max_mb' => '25']) === ['zip_max_mb' => 25], 'int: a numeric string is cast');
$check($fwd(['zip_max_mb' => 0]) === [], 'int: 0 is dropped (inherit the server default)');
$check($fwd(['usage_cache_ttl' => 0]) === ['usage_cache_ttl' => 0], 'int: ZERO_OK claims keep 0');
$check($fwd(['usage_cache_ttl' => '']) === [], 'int: ZERO_OK claims still drop an empty string');
$check($fwd(['notify_batch_window' => 0]) === ['notify_batch_window' => 0], 'int: notify_batch_window keeps 0');
$check($fwd(['pdf_tools_url' => 'https://a.test']) === ['pdf_tools_url' => 'https://a.test'], 'string: forwarded');
$check($fwd(['pdf_tools_url' => '']) === [], 'string: empty is dropped');
$check($fwd(['pdf_tools_url' => ['x']]) === [], 'string: an array is dropped, never cast to "Array"');
$check($fwd(['notify_to' => ['a@b.co', 'c@d.co']]) === ['notify_to' => ['a@b.co', 'c@d.co']], 'list: an array is forwarded');
$check($fwd(['notify_to' => [3 => 'a@b.co']]) === ['notify_to' => ['a@b.co']], 'list: re-indexed');
$check($fwd(['notify_to' => 'a@b.co,c@d.co']) === ['notify_to' => 'a@b.co,c@d.co'], 'list: a STRING_OK claim takes a comma string');
$check($fwd(['import_url_allowlist' => 'x']) === [], 'list: other list claims drop a bare string');
$check($fwd(['webhook_events' => []]) === [], 'list: an empty array is dropped');
$check($fwd(['srcset_widths' => ['300', '600']]) === ['srcset_widths' => [300, 600]], 'list: srcset_widths is cast to ints');
$check($fwd(['variants' => ['thumb' => ['w' => 100]]]) === ['variants' => ['thumb' => ['w' => 100]]], 'map: forwarded');
$check($fwd(['variants' => []]) === [], 'map: empty is dropped');
$check($fwd(['webhook_secret' => 'k']) === ['webhook_secret' => 'k'], 'the plaintext webhook key is forwarded (sealed before signing)');
$check($fwd(['webhook_secret' => '']) === [], 'an empty webhook key is dropped');

// ── watermark gate ──────────────────────────────────────────────────
$check($fwd(['watermark_text' => 'x', 'watermark_opacity' => 0.4]) === [], 'watermark_*: ignored while watermark_enabled is off');
$check(
    $fwd(['watermark_enabled' => true, 'watermark_text' => 'x', 'watermark_opacity' => '0.4', 'watermark_font_size' => '18'])
        === ['watermark_enabled' => true, 'watermark_text' => 'x', 'watermark_opacity' => 0.4, 'watermark_font_size' => 18],
    'watermark_*: forwarded and typed once watermark_enabled is on'
);

// ── applyOverrides ordering ─────────────────────────────────────────
$p = ['sub' => 'u'];
$order = [];
TokenBuilder::applyOverrides(
    $p,
    ['allow_zip' => false, 'claims' => ['allow_zip' => true, 'custom_x' => 1, 'gone' => null]],
    [
        static function (array &$pl, array $ov) use (&$order): void { $order[] = 'a:' . json_encode($pl['allow_zip'] ?? null); $pl['seen'] = 'a'; },
        static function (array &$pl, array $ov) use (&$order): void { $order[] = 'b:' . ($pl['seen'] ?? ''); $pl['seen'] = 'b'; },
    ]
);
$check($order === ['a:false', 'b:a'], 'post-processors run in order, after the forwarding');
$check(($p['allow_zip'] ?? null) === true && ($p['custom_x'] ?? null) === 1 && !array_key_exists('gone', $p), 'the raw `claims` map is merged last and skips nulls');
$check($p['seen'] === 'b', 'a later post-processor sees the earlier one');

// ── role presets ────────────────────────────────────────────────────
$check(array_keys(TokenBuilder::rolePresets()) === ['viewer', 'editor', 'admin', 'superadmin'], 'the four role presets');
foreach (['viewer', 'Editor', ' admin ', 'superadmin'] as $r) {
    $check(fluxfiles_role_preset($r) === TokenBuilder::rolePreset($r), "fluxfiles_role_preset('{$r}') is the shared preset");
}
$check(TokenBuilder::rolePreset(null) === [] && TokenBuilder::rolePreset('') === [], 'no role = no preset');
$threw = false;
try { TokenBuilder::rolePreset('editer'); } catch (\InvalidArgumentException $e) { $threw = str_contains($e->getMessage(), 'viewer, editor, admin, superadmin'); }
$check($threw, 'an unknown role throws and lists the valid ones');
$pl = ['allow_chmod' => true];
TokenBuilder::applyRoleDefaults($pl, TokenBuilder::rolePreset('viewer'));
$check($pl === ['allow_chmod' => true, 'allow_extract' => false], 'role defaults fill gaps, skip perms/owner_only and never overwrite');

// ── Site default edition (FLUXFILES_DEFAULT_EDITION) ──
unset($_ENV['FLUXFILES_DEFAULT_EDITION']); putenv('FLUXFILES_DEFAULT_EDITION');
$check(TokenBuilder::defaultEdition() === null, 'no default edition when the variable is unset');
$_ENV['FLUXFILES_DEFAULT_EDITION'] = '  ';
$check(TokenBuilder::defaultEdition() === null, 'a blank value is no default');
$_ENV['FLUXFILES_DEFAULT_EDITION'] = ' Pro ';
$check(TokenBuilder::defaultEdition() === 'pro', 'the value is trimmed and lower-cased');
$pl = ['allow_share' => false];
fluxfiles_apply_edition_preset($pl, null);
$proPreset = \FluxFiles\Editions::preset('pro');
$check(($pl['allow_share'] ?? null) === false, 'the default edition never overwrites a claim the token sets');
$check(array_diff_key($proPreset, ['allow_share' => 1]) === array_diff_key($pl, ['allow_share' => 1]), 'a call with no edition takes the site default preset');
$pl = [];
fluxfiles_apply_edition_preset($pl, 'free');
$check($pl === (\FluxFiles\Editions::preset('free') ?? []), 'an explicit edition wins over the default');
$_ENV['FLUXFILES_DEFAULT_EDITION'] = 'enterprize';
$threw = false;
try { $pl = []; fluxfiles_apply_edition_preset($pl, null); } catch (\InvalidArgumentException $e) { $threw = true; }
$check($threw, 'a typo in the default edition fails at mint time');
unset($_ENV['FLUXFILES_DEFAULT_EDITION']);

echo "\n" . ($errors === 0 ? "\033[32mAll {$n} checks passed\033[0m" : "\033[31m{$errors} of {$n} checks failed\033[0m") . "\n";
exit($errors === 0 ? 0 : 1);
