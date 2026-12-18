<?php

/**
 * Pure helpers for scripts/pack-modules.php, split out so the catalogue
 * history/backfill logic is testable without any module repo (see
 * packages/core/tests/integration/test-update-client.php).
 */

declare(strict_types=1);

/**
 * The `require["fluxfiles/fluxfiles"]` constraint of a composer.json, or null when the
 * JSON is invalid, the key is missing, or the constraint does not parse. A parseable
 * floor is mandatory: an entry without one would be offered to every core.
 */
function fluxfiles_pack_requires_core(?string $composerJson): ?string
{
    if ($composerJson === null) {
        return null;
    }
    $decoded = json_decode($composerJson, true);
    $rc = is_array($decoded) ? ($decoded['require']['fluxfiles/fluxfiles'] ?? null) : null;
    if (!is_string($rc) || trim($rc) === '') {
        return null;
    }
    $rc = trim($rc);
    return \FluxFiles\CoreVersion::isValid($rc) ? $rc : null;
}

/**
 * The core release a module's floor names must exist: a floor above every released core
 * (a typo, or "raise the floor first, tag core later") makes the module uninstallable for
 * everyone, and the catalogue would still advertise it.
 *
 * @param list<string> $coreTags tag names, e.g. ['core-v1.16.0', 'core-v1.17.0']
 * @return string|null the problem, or null when the floor names a released core
 */
function fluxfiles_pack_floor_problem(string $constraint, array $coreTags): ?string
{
    if (!preg_match('/\d+\.\d+\.\d+/', $constraint, $m)) {
        return "its core floor '{$constraint}' has no X.Y.Z version";
    }
    return in_array('core-v' . $m[0], $coreTags, true)
        ? null
        : "its core floor {$m[0]} names core-v{$m[0]}, which has not been released (tag core first, then raise the floor)";
}

/**
 * Build the `releases` history for a module's new catalogue entry.
 *
 * Starts from the prior catalogue entry (demoted to history when its version differs)
 * plus its own `releases`. Every kept entry must carry a zip and a sha256 and a
 * parseable `requires_core`; one lacking the floor (built before it was recorded) is
 * backfilled via $backfill(version) -> composer.json text of that release, and DROPPED
 * when that fails, so an old build can never become "compatible with everyone".
 *
 * @param array<string,mixed>      $entry    the entry just built
 * @param array<string,mixed>|null $prior    the entry in the existing catalogue
 * Every kept entry also carries `released` (unix seconds the tag was cut). The update
 * server uses it to serve a lapsed annual key the newest build released inside its window,
 * so an entry built before the field existed is dated via $backfillReleased(version) and
 * simply left undated when that fails (an undated release is never served to a lapsed key).
 *
 * @param callable(string):?string $backfill returns the release's composer.json, or null
 * @param (callable(string):?int)|null $backfillReleased returns the release tag's unix time, or null
 * @return list<array<string,mixed>> newest first, max 10
 */
function fluxfiles_pack_history(array $entry, ?array $prior, callable $backfill, ?callable $backfillReleased = null): array
{
    $history = is_array($prior) ? array_values($prior['releases'] ?? []) : [];
    if (is_array($prior) && ($prior['version'] ?? $entry['version']) !== $entry['version']) {
        unset($prior['releases']);
        array_unshift($history, $prior);
    }
    $kept = [];
    $seen = [(string) $entry['version'] => true];
    foreach ($history as $r) {
        if (!is_array($r)
            || ($r['version'] ?? '') === '' || isset($seen[(string) $r['version']])
            || ($r['sha256'] ?? '') === '' || ($r['zip'] ?? '') === '') {
            continue;
        }
        $need = is_string($r['requires_core'] ?? null) ? trim($r['requires_core']) : '';
        if ($need === '' || !\FluxFiles\CoreVersion::isValid($need)) {
            $need = fluxfiles_pack_requires_core($backfill((string) $r['version']));
            if ($need === null) {
                continue;
            }
        }
        $r['requires_core'] = $need;
        if (!is_int($r['released'] ?? null) || $r['released'] <= 0) {
            unset($r['released']);
            $when = $backfillReleased !== null ? $backfillReleased((string) $r['version']) : null;
            if ($when !== null && $when > 0) {
                $r['released'] = $when;
            }
        }
        $seen[(string) $r['version']] = true;
        $kept[] = $r;
    }
    return array_slice($kept, 0, 10);
}

/**
 * Unix time an ANNOTATED tag was cut, from `git for-each-ref --format=%(taggerdate:unix)`,
 * or null when the output is not a positive integer. A lightweight tag has no tagger date
 * (git prints nothing), so it stays undated and is never served to a lapsed key: its commit
 * date can predate the real release, which would let an old window reach a newer build.
 */
function fluxfiles_pack_parse_released(string $gitOutput): ?int
{
    $t = trim($gitOutput);
    return ctype_digit($t) && (int) $t > 0 ? (int) $t : null;
}

/**
 * A re-pack of the same build (same version + sha256) keeps the `released` the catalogue
 * already recorded, instead of whatever the tag says now (a tag moved or re-created later
 * must not change when an existing build counts as released).
 *
 * @param array<string,mixed>      $entry the entry just built
 * @param array<string,mixed>|null $prior the entry in the existing catalogue
 * @return array<string,mixed>
 */
function fluxfiles_pack_carry_released(array $entry, ?array $prior): array
{
    if (is_array($prior)
        && ($prior['version'] ?? null) === ($entry['version'] ?? false)
        && ($prior['sha256'] ?? null) === ($entry['sha256'] ?? false)
        && is_int($prior['released'] ?? null) && $prior['released'] > 0) {
        $entry['released'] = $prior['released'];
    }
    return $entry;
}
