<?php

declare(strict_types=1);

namespace FluxFiles;

// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- operator configuration read from the environment/server (not user input); core is a WordPress-independent library
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- JSON API exceptions: the message travels in the JSON error envelope and is never rendered as HTML

/**
 * The part of minting a token that every PHP host shares: which per-call options become
 * claims, and how each is coerced. Laravel and WordPress used to keep their own ~250-line
 * copy of this list, so a claim added to one was silently missing from the other.
 *
 * The rules come from {@see ClaimRegistry}: a claim's registry type says how its option is
 * forwarded. `Claims::fromJwtPayload()` still sanitizes and clamps every value on decode, so
 * forwarding is a coercion step and never a validation step.
 *
 *   bool    forwarded when the option is present (and not null), cast to bool
 *   int     forwarded when non-zero (a few claims accept 0, see ZERO_OK), cast to int
 *   string  forwarded when non-empty, cast to string
 *   list    forwarded when a non-empty array (re-indexed); STRING_OK claims also take a string
 *   map     forwarded when a non-empty array
 *
 * Not forwarded here: the claims the host's base payload sets itself (BASE_CLAIMS), the two
 * credential claims, the `watermark_*` group unless `watermark_enabled` is on, and the raw
 * `claims` map (mergeRawClaims(), applied last so it can override anything).
 *
 * Host-specific work (a default `intake_base_url`, a timezone fallback, a WordPress option)
 * is passed to applyOverrides() as ordered post-processors, run after the shared forwarding
 * and before the raw `claims` map.
 *
 * Design: docs/design/EDITIONS-DESIGN.md (token builder section).
 */
final class TokenBuilder
{
    /**
     * The site-wide default edition (`FLUXFILES_DEFAULT_EDITION`), or null when unset. A token
     * minted by FluxFiles code with no explicit `edition` takes this preset, so an operator
     * who bought a plan turns every module on once instead of adding claims to each token.
     * It only fills claims the token does not already carry, and the licence stays the gate.
     * Tokens already issued are never changed: core reads claims, not this variable.
     */
    public static function defaultEdition(): ?string
    {
        $v = $_ENV['FLUXFILES_DEFAULT_EDITION'] ?? getenv('FLUXFILES_DEFAULT_EDITION');
        $v = is_string($v) ? strtolower(trim($v)) : '';

        return $v === '' ? null : $v;
    }

    /** Claims the host writes into its base payload; an override of the same name is read there. */
    public const BASE_CLAIMS = [
        'sub', 'perms', 'disks', 'prefix', 'max_upload', 'allowed_ext', 'max_storage',
        'max_files', 'owner_only', 'byob_disks',
    ];

    /** Integer claims where 0 is a real value and must not be dropped. */
    private const ZERO_OK = [
        'notify_batch_window', 'usage_cache_ttl', 'usage_warning_threshold',
        'usage_critical_threshold', 'usage_top_folders_count', 'usage_folder_depth',
    ];

    /** List claims that also take one comma-separated string (the decoder splits it). */
    private const STRING_OK = ['notify_to', 'notify_recipient_domains', 'notify_events', 'webhook_events'];

    /** The leaf type of each member of a `group` claim (the registry gives only the group). */
    private const GROUP_TYPES = [
        'watermark_enabled' => 'bool', 'watermark_opacity' => 'float', 'watermark_font_size' => 'int',
    ];

    /** @var array<string,string>|null claim name => bool|int|float|string|list|map */
    private static ?array $types = null;

    /**
     * Role presets (docs/design/ACL-ROLE-PRESETS-DESIGN.md): a role expands, at mint time, into
     * ordinary claims. `role` itself is never a claim.
     *
     * @return array<string,array<string,mixed>>
     */
    public static function rolePresets(): array
    {
        $admin = ['perms' => ['read', 'write', 'delete', 'audit'], 'owner_only' => false,
            'allow_extract' => true, 'allow_chmod' => true, 'allow_code_edit' => true, 'show_hidden' => true];
        return [
            'viewer'     => ['perms' => ['read'], 'owner_only' => true, 'allow_extract' => false, 'allow_chmod' => false],
            'editor'     => ['perms' => ['read', 'write'], 'owner_only' => true, 'allow_extract' => true, 'allow_chmod' => false],
            'admin'      => $admin,
            'superadmin' => $admin,
        ];
    }

    /**
     * One role's claim map. An empty/null name is "no role"; an unknown one throws, because
     * a typo ('viewr') used to fall back to the config defaults, the opposite of what the
     * caller meant.
     *
     * @return array<string,mixed>
     */
    public static function rolePreset(?string $role): array
    {
        $key = strtolower(trim((string) $role));
        if ($key === '') {
            return [];
        }
        $presets = self::rolePresets();
        if (!isset($presets[$key])) {
            throw new \InvalidArgumentException(sprintf(
                "Unknown role '%s' — expected one of: %s",
                (string) $role,
                implode(', ', array_keys($presets))
            ));
        }
        return $presets[$key];
    }

    /**
     * Fill the claims of a role's bundle that the payload does not already hold. `perms` and
     * `owner_only` are excluded: the host resolves them while building the base payload,
     * because they already carry an unconditional default there.
     *
     * @param array<string,mixed> $payload
     * @param array<string,mixed> $roleDefaults
     */
    public static function applyRoleDefaults(array &$payload, array $roleDefaults): void
    {
        foreach ($roleDefaults as $k => $v) {
            if ($k !== 'perms' && $k !== 'owner_only' && !array_key_exists($k, $payload)) {
                $payload[$k] = $v;
            }
        }
    }

    /**
     * Forward the per-call options onto the payload, then run the host's post-processors and
     * merge the raw `claims` map last.
     *
     * @param array<string,mixed> $payload
     * @param array<string,mixed> $overrides
     * @param list<callable(array<string,mixed>&, array<string,mixed>):void> $post
     */
    public static function applyOverrides(array &$payload, array $overrides, array $post = []): void
    {
        self::forwardClaims($payload, $overrides);
        foreach ($post as $fn) {
            $fn($payload, $overrides);
        }
        self::mergeRawClaims($payload, $overrides['claims'] ?? null);
    }

    /**
     * @param array<string,mixed> $payload
     * @param array<string,mixed> $overrides
     */
    public static function forwardClaims(array &$payload, array $overrides): void
    {
        $watermark = !empty($overrides['watermark_enabled']);
        foreach (self::types() as $name => $type) {
            if (!array_key_exists($name, $overrides)) {
                continue;
            }
            if (str_starts_with($name, 'watermark_') && !$watermark) {
                continue;
            }
            $v = $overrides[$name];
            if ($v === null) {
                continue;
            }
            switch ($type) {
                case 'bool':
                    $payload[$name] = (bool) $v;
                    break;
                case 'int':
                    if (self::keepZero($name) ? $v !== '' : !empty($v)) {
                        $payload[$name] = (int) $v;
                    }
                    break;
                case 'float':
                    if ($v !== '') {
                        $payload[$name] = (float) $v;
                    }
                    break;
                case 'string':
                    if (!empty($v) && is_scalar($v)) {
                        $payload[$name] = (string) $v;
                    }
                    break;
                case 'list':
                    if (is_array($v)) {
                        if ($v !== []) {
                            $payload[$name] = $name === 'srcset_widths'
                                ? array_values(array_map('intval', $v))
                                : array_values($v);
                        }
                    } elseif (is_string($v) && $v !== '' && in_array($name, self::STRING_OK, true)) {
                        $payload[$name] = $v;
                    }
                    break;
                case 'map':
                    if (is_array($v) && $v !== []) {
                        $payload[$name] = $v;
                    }
                    break;
            }
        }
        // The plaintext webhook key is sealed into `webhook_secret_enc` right before signing.
        if (isset($overrides['webhook_secret']) && is_scalar($overrides['webhook_secret'])
            && (string) $overrides['webhook_secret'] !== '') {
            $payload['webhook_secret'] = (string) $overrides['webhook_secret'];
        }
    }

    /**
     * The raw `claims` map: ANY claim by its snake_case name, merged last so an explicit
     * claim overrides a preset or a group default. Null values are skipped.
     *
     * @param array<string,mixed> $payload
     */
    public static function mergeRawClaims(array &$payload, mixed $claims): void
    {
        if (!is_array($claims)) {
            return;
        }
        foreach ($claims as $k => $v) {
            if ($v !== null) {
                $payload[(string) $k] = $v;
            }
        }
    }

    private static function keepZero(string $name): bool
    {
        return in_array($name, self::ZERO_OK, true);
    }

    /** @return array<string,string> */
    private static function types(): array
    {
        if (self::$types !== null) {
            return self::$types;
        }
        $skip = array_merge(self::BASE_CLAIMS, ClaimRegistry::SECRET_CLAIMS, ClaimRegistry::NOT_DECODED, ['webhook_secret']);
        $types = [];
        foreach (ClaimRegistry::names() as $name) {
            if (in_array($name, $skip, true)) {
                continue;
            }
            $row = ClaimRegistry::get($name);
            if ($row === null) {
                continue;
            }
            $type = (string) $row['type'];
            if ($type === 'group') {
                $type = self::GROUP_TYPES[$name] ?? 'string';
            }
            $types[$name] = $type;
        }
        return self::$types = $types;
    }
}
