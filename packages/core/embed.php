<?php

declare(strict_types=1);

require __DIR__ . '/autoload.php';

use FluxFiles\JwtCompat;

/**
 * Generate a JWT token for FluxFiles.
 */
/**
 * @param string     $userId       Subject (your app's user id).
 * @param string[]   $perms        Any of: read, write, delete.
 * @param string[]   $disks        Disks this token may use (e.g. ['local','s3']).
 * @param string     $prefix       Path scope — user is sandboxed under this prefix.
 * @param int        $maxUploadMb  Max size PER uploaded file, in MEGABYTES (MB).
 * @param ?string[]  $allowedExt   Allowed extensions (lowercase, no dot, e.g.
 *                                 ['jpg','png']). null = allow all non-dangerous types.
 * @param int        $ttl          Token lifetime in SECONDS (exp = now + ttl).
 * @param bool       $ownerOnly    Restrict delete/rename/move to the uploader.
 * @param int        $maxStorageMb Total storage quota for the prefix, in MEGABYTES
 *                                 (MB). 0 = unlimited.
 * @param int        $maxFiles     Max number of files allowed under the prefix.
 *                                 0 = unlimited.
 */
function fluxfiles_token(
    string|array $userId,
    array $perms = ['read'],
    array $disks = ['local'],
    string $prefix = '',
    int $maxUploadMb = 10,
    ?array $allowedExt = null,
    int $ttl = 3600,
    bool $ownerOnly = false,
    int $maxStorageMb = 0,
    int $maxFiles = 0,
    ?bool $aiAutoTag = null,
    int $rateRead = 0,
    int $rateWrite = 0,
    ?array $variants = null,
    ?array $import = null,
    ?array $media = null,
    ?array $webp = null,
    ?array $usage = null,
    ?string $edition = null,
    ?string $role = null,
    ?array $extra = null
): string {
    // Recommended form: ONE options array (every claim in one place). Pass an array
    // as the first arg, e.g.
    //   fluxfiles_token(['user' => 'u', 'perms' => ['read','write'], 'disks' => ['sftp'],
    //                    'edition' => 'pro', 'role' => 'editor', 'webp' => [...], 'media' => [...],
    //                    'claims' => ['terminal_pty_url' => '…',
    //                                 'allow_optimize' => true, 'upload_collision' => 'overwrite']]);
    // The `claims` map takes ANY of the JWT claims (snake_case) — the single escape
    // hatch so nothing is unsettable. See docs/reference/CONFIG.md for the full claim list.
    // `secret` signs with that key instead of FLUXFILES_SECRET. An unknown option key,
    // an empty `user` or a missing/short (< 32 bytes) secret throws.
    if (is_array($userId)) {
        return _fluxfiles_build_token($userId);
    }
    // Legacy positional form → fold into the same options builder. `$extra` is a raw
    // claims map (snake_case) merged last, so positional callers also have the hatch.
    return _fluxfiles_build_token([
        'user' => $userId, 'perms' => $perms, 'disks' => $disks, 'prefix' => $prefix,
        'maxUploadMb' => $maxUploadMb, 'allowedExt' => $allowedExt, 'ttl' => $ttl,
        'ownerOnly' => $ownerOnly, 'maxStorageMb' => $maxStorageMb, 'maxFiles' => $maxFiles,
        'aiAutoTag' => $aiAutoTag, 'rateRead' => $rateRead, 'rateWrite' => $rateWrite,
        'variants' => $variants, 'import' => $import, 'media' => $media, 'webp' => $webp,
        'usage' => $usage, 'edition' => $edition, 'role' => $role, 'claims' => $extra,
    ]);
}

/**
 * Build + sign a token from ONE options array. Accepts both camelCase option names
 * (maxUploadMb) and snake_case claim aliases (max_upload). The `claims` (or `extra`)
 * key is a raw map of any JWT claims merged last — explicit claims win. Decode-side
 * `Claims::fromJwtPayload` sanitizes/clamps everything, so raw merge is safe.
 *
 * @param array<string,mixed> $o
 */
/**
 * Fail fast on a prefix core would refuse (a `.`/`..` segment, a backslash or a
 * NUL): core answers 401 for such a token, because "users/.." resolves to the
 * disk root. Build prefixes from ids, not from user-typed text.
 */
function fluxfiles_assert_prefix(string $prefix): void
{
    if ($prefix === '') {
        return;
    }
    $bad = strpbrk($prefix, "\\\0") !== false;
    foreach (explode('/', $prefix) as $segment) {
        $bad = $bad || $segment === '.' || $segment === '..';
    }
    if ($bad) {
        throw new \InvalidArgumentException('FluxFiles: the prefix must not contain "." or ".." segments, a backslash or a NUL byte');
    }
}

/**
 * Every option key fluxfiles_token() understands. Anything else is a typo
 * (`maxUplaodMb` would otherwise mint a token with the default 10 MB limit), so
 * it throws instead of being dropped. Raw claim names go in `claims`.
 */
const FLUXFILES_TOKEN_OPTIONS = [
    'user', 'userId', 'sub', 'secret', 'perms', 'disks', 'prefix', 'ttl',
    'maxUploadMb', 'max_upload', 'allowedExt', 'allowed_ext',
    'ownerOnly', 'owner_only', 'maxStorageMb', 'max_storage', 'maxFiles', 'max_files',
    'aiAutoTag', 'ai_auto_tag', 'rateRead', 'rate_read', 'rateWrite', 'rate_write',
    'variants', 'import', 'media', 'webp', 'usage', 'edition', 'role', 'claims', 'extra',
];

/**
 * The signing secret: an explicit one (the `secret` option) wins, else
 * FLUXFILES_SECRET from $_ENV (a loaded .env) or the real environment (PHP leaves
 * $_ENV empty under the production variables_order = GPCS). Throws a clear
 * error instead of firebase/php-jwt's bare "Provided key is too short".
 */
function fluxfiles_resolve_secret(?string $explicit = null): string
{
    $secret = $explicit;
    if ($secret === null || $secret === '') {
        $env = $_ENV['FLUXFILES_SECRET'] ?? null;
        $secret = is_string($env) && $env !== '' ? $env : (string) getenv('FLUXFILES_SECRET');
    }
    if ($secret === '') {
        throw new \RuntimeException(
            'FluxFiles: no signing secret. Set FLUXFILES_SECRET (e.g. FLUXFILES_SECRET=$(openssl rand -hex 32)) '
            . 'in the environment or .env, or pass the `secret` option.'
        );
    }
    if (strlen($secret) < 32) {
        throw new \RuntimeException(
            'FluxFiles: the signing secret must be at least 32 bytes (HS256); got ' . strlen($secret)
            . '. Generate one with: openssl rand -hex 32'
        );
    }
    return $secret;
}

function _fluxfiles_build_token(array $o): string
{
    $unknown = array_diff(array_map('strval', array_keys($o)), FLUXFILES_TOKEN_OPTIONS);
    if ($unknown !== []) {
        throw new \InvalidArgumentException(
            'FluxFiles: unknown fluxfiles_token() option(s): ' . implode(', ', $unknown)
            . '. Put raw JWT claims under `claims`; see docs/reference/CONFIG.md.'
        );
    }
    $secretOpt = $o['secret'] ?? null;
    if ($secretOpt !== null && !is_string($secretOpt)) {
        throw new \InvalidArgumentException('FluxFiles: the `secret` option must be a string');
    }
    $secret = fluxfiles_resolve_secret($secretOpt);
    $now = time();
    $pick = static function (array $keys, $default) use ($o) {
        foreach ($keys as $k) {
            if (array_key_exists($k, $o)) { return $o[$k]; }
        }
        return $default;
    };

    $sub = $pick(['user', 'userId', 'sub'], '');
    if (!is_scalar($sub) || trim((string) $sub) === '') {
        throw new \InvalidArgumentException('FluxFiles: `user` (the token subject) must be a non-empty id');
    }
    $sub = (string) $sub;

    $ttl = (int) $pick(['ttl'], 3600);
    // Role preset (DX sugar, docs/design/ACL-ROLE-PRESETS-DESIGN.md): resolved BEFORE the base
    // payload array, because `perms` already has an unconditional default baked into
    // that array below — a plain "set if not present" guard would never fire for it.
    fluxfiles_assert_prefix((string) $pick(['prefix'], ''));
    $roleDefaults = fluxfiles_role_preset($pick(['role'], null));
    $payload = [
        'sub'         => $sub,
        'iat'         => $now,
        'exp'         => $now + $ttl,
        'jti'         => bin2hex(random_bytes(12)),
        'perms'       => $pick(['perms'], $roleDefaults['perms'] ?? ['read']),
        'disks'       => $pick(['disks'], ['local']),
        'prefix'      => (string) $pick(['prefix'], ''),
        'max_upload'  => (int) $pick(['maxUploadMb', 'max_upload'], 10),
        'allowed_ext' => $pick(['allowedExt', 'allowed_ext'], null),
        'max_storage' => (int) $pick(['maxStorageMb', 'max_storage'], 0),
        'max_files'   => (int) $pick(['maxFiles', 'max_files'], 0),
    ];

    if ($pick(['ownerOnly', 'owner_only'], $roleDefaults['owner_only'] ?? false)) {
        $payload['owner_only'] = true;
    }
    // Edition preset (DX sugar): turns on a tier's claims; explicit claims still win.
    fluxfiles_apply_edition_preset($payload, $pick(['edition'], null));
    // Role preset: sets owner_only (already resolved above) + the behavioral allow_*
    // claims below, not already present. `perms`/`owner_only` are deliberately excluded
    // from this function's claim map — see fluxfiles_apply_role_preset()'s doc comment.
    fluxfiles_apply_role_preset($payload, $roleDefaults);

    $aiAutoTag = $pick(['aiAutoTag', 'ai_auto_tag'], null);
    if ($aiAutoTag !== null) {
        $payload['ai_auto_tag'] = (bool) $aiAutoTag;
    }
    $rateRead = (int) $pick(['rateRead', 'rate_read'], 0);
    if ($rateRead > 0) {
        $payload['rate_read'] = $rateRead;
    }
    $rateWrite = (int) $pick(['rateWrite', 'rate_write'], 0);
    if ($rateWrite > 0) {
        $payload['rate_write'] = $rateWrite;
    }
    $cleanVariants = \FluxFiles\Claims::sanitizeVariants($pick(['variants'], null));
    if ($cleanVariants !== null) {
        $payload['variants'] = $cleanVariants;
    }
    // Themed claim groups (Claims::fromJwtPayload sanitizes/clamps these on decode).
    $grp = static fn ($v): array => is_array($v) ? $v : [];
    fluxfiles_apply_import_claims($payload, $grp($pick(['import'], [])));
    fluxfiles_apply_media_claims($payload, $grp($pick(['media'], [])));
    fluxfiles_apply_webp_claims($payload, $grp($pick(['webp'], [])));
    fluxfiles_apply_usage_claims($payload, $grp($pick(['usage'], [])));

    // Generic escape hatch — ANY claim by its raw (snake_case) name. Merged last so
    // an explicit claim overrides a preset/group default. Null values are skipped.
    $claims = $pick(['claims', 'extra'], null);
    if (is_array($claims)) {
        foreach ($claims as $k => $v) {
            if ($v !== null) { $payload[(string) $k] = $v; }
        }
    }

    return JwtCompat::encode(\FluxFiles\CredentialEncryptor::sealWebhookSecret($payload, (string) $secret), $secret);
}

/**
 * Apply an edition preset's default claims onto $payload (DX sugar). Only sets a
 * claim when it's not already present, so explicit overrides win. The license is
 * still the real gate — a preset just defaults the per-tenant claims for a tier.
 *
 * free → nothing · pro → optimize + share · agency → pro + (future) ·
 * studio → pro + versioning/webhooks + AI/OCR BYO-key throw-ins · enterprise → all.
 *
 * @param array<string,mixed> $payload
 */
function fluxfiles_apply_edition_preset(array &$payload, ?string $edition): void
{
    $presets = [
        'pro'        => ['allow_optimize' => true, 'allow_share' => true, 'allow_intake' => true],
        'agency'     => ['allow_optimize' => true, 'allow_share' => true, 'allow_intake' => true],
        'studio'     => ['allow_optimize' => true, 'allow_share' => true, 'allow_intake' => true, 'allow_versioning' => true, 'allow_webhooks' => true, 'allow_ai_vision' => true, 'allow_ocr' => true],
        'enterprise' => ['allow_optimize' => true, 'allow_share' => true, 'allow_intake' => true, 'allow_versioning' => true, 'allow_webhooks' => true, 'allow_ai_vision' => true, 'allow_ocr' => true, 'allow_virus_scan' => true, 'allow_c2pa' => true, 'allow_backup' => true, 'allow_audit_export' => true, 'allow_dlp_scan' => true, 'allow_legal_hold' => true],
    ];
    $key = strtolower(trim((string) $edition));
    if ($key === '' || $key === 'free') {
        return;
    }
    if (!isset($presets[$key])) {
        // A typo ('enterprize') used to mint a token with none of the tier's
        // claims and no hint why — fail at mint time instead.
        throw new \InvalidArgumentException(sprintf(
            "Unknown edition '%s' — expected one of: free, %s",
            (string) $edition,
            implode(', ', array_keys($presets))
        ));
    }
    $claims = $presets[$key];
    foreach ($claims as $k => $v) {
        if (!array_key_exists($k, $payload)) {
            $payload[$k] = $v;
        }
    }
}

/**
 * Look up a role preset's raw claim map (DX sugar, docs/design/ACL-ROLE-PRESETS-DESIGN.md).
 * `role` never itself becomes a JWT claim — it only ever expands, at mint time, into
 * ordinary claims Claims::fromJwtPayload already decodes. Zero decode-side changes.
 *
 * @return array<string,mixed>
 */
function fluxfiles_role_preset(?string $role): array
{
    $presets = [
        'viewer'     => ['perms' => ['read'], 'owner_only' => true,
                          'allow_extract' => false, 'allow_chmod' => false],
        'editor'     => ['perms' => ['read', 'write'], 'owner_only' => true,
                          'allow_extract' => true, 'allow_chmod' => false],
        'admin'      => ['perms' => ['read', 'write', 'delete', 'audit'], 'owner_only' => false,
                          'allow_extract' => true, 'allow_chmod' => true, 'allow_code_edit' => true, 'show_hidden' => true],
        'superadmin' => ['perms' => ['read', 'write', 'delete', 'audit'], 'owner_only' => false,
                          'allow_extract' => true, 'allow_chmod' => true, 'allow_code_edit' => true, 'show_hidden' => true],
    ];

    $key = strtolower(trim((string) $role));
    if ($key === '') {
        return [];
    }
    if (!isset($presets[$key])) {
        // Silently ignoring a typo ('editer') fell back to the builder's default
        // perms instead of the role the caller asked for — fail at mint time.
        throw new \InvalidArgumentException(sprintf(
            "Unknown role '%s' — expected one of: %s",
            (string) $role,
            implode(', ', array_keys($presets))
        ));
    }
    return $presets[$key];
}

/**
 * Apply a role preset's default claims onto $payload. Only sets a claim when it's not
 * already present, so explicit overrides win. Deliberately excludes `perms` and
 * `owner_only` — both are already resolved earlier, in the base $payload array itself
 * (see _fluxfiles_build_token()), because unlike these claims they already have an
 * unconditional default baked into that array and this guard would never fire for them.
 *
 * @param array<string,mixed> $payload
 * @param array<string,mixed> $roleDefaults
 */
function fluxfiles_apply_role_preset(array &$payload, array $roleDefaults): void
{
    foreach ($roleDefaults as $k => $v) {
        if ($k !== 'perms' && $k !== 'owner_only' && !array_key_exists($k, $payload)) {
            $payload[$k] = $v;
        }
    }
}

/**
 * Generate a BYOB (Bring Your Own Bucket) JWT token.
 *
 * Users provide their own S3/R2 credentials, which are AES-256-GCM encrypted
 * inside the JWT. The FluxFiles server decrypts them at runtime to access
 * the user's own storage bucket.
 *
 * @param string $userId
 * @param array  $byobDisks Map of disk name => config array.
 *                          Each config: ['driver'=>'s3', 'key'=>..., 'secret'=>..., 'bucket'=>..., 'region'=>..., 'endpoint'=>...]
 * @param array|null $perms Permissions (read, write, delete). null = not provided —
 *                          falls back to the role preset's perms, then BYOB's own
 *                          ['read','write'] default (see the early-resolution note below).
 * @param string $prefix    Path prefix scope
 * @param int    $maxUploadMb
 * @param array|null $allowedExt
 * @param int    $ttl       Token TTL (default 1800s — shorter for security)
 * @param bool|null $ownerOnly null = not provided — falls back to the role preset,
 *                             then false. Same early-resolution reasoning as $perms.
 * @param ?string $edition   Edition preset (DX sugar) — same as fluxfiles_token()'s.
 * @param ?string $role      Role preset (DX sugar) — same as fluxfiles_token()'s.
 *                           Included on BYOB tokens too (docs/design/ACL-ROLE-PRESETS-DESIGN.md's
 *                           "BYOB scope" note, matching Laravel/WordPress's existing behavior).
 * @return string JWT token
 */
function fluxfiles_byob_token(
    string $userId,
    array $byobDisks,
    ?array $perms = null,
    string $prefix = '',
    int $maxUploadMb = 10,
    ?array $allowedExt = null,
    int $ttl = 1800,
    ?bool $ownerOnly = null,
    ?array $import = null,
    ?array $media = null,
    ?array $webp = null,
    ?array $usage = null,
    ?string $edition = null,
    ?string $role = null
): string {
    fluxfiles_assert_prefix($prefix);
    $secret = fluxfiles_resolve_secret();
    $now = time();

    // Encrypt each BYOB disk config
    $encryptedDisks = [];
    $diskNames = [];
    foreach ($byobDisks as $name => $config) {
        // Validate before encrypting
        \FluxFiles\CredentialEncryptor::validate($name, $config);
        $encryptedDisks[$name] = \FluxFiles\CredentialEncryptor::encrypt($config, $secret);
        $diskNames[] = $name;
    }

    // Role preset (docs/design/ACL-ROLE-PRESETS-DESIGN.md, docs/design/PYTHON-TOKEN-SDK-DESIGN.md §5.1):
    // resolved BEFORE `perms`/`owner_only` below, for the same early-resolution reason as
    // the plain-token path in _fluxfiles_build_token() — both already have an unconditional
    // default baked in (BYOB's own ['read','write'], not plain tokens' ['read']), so a
    // post-hoc "set if absent" guard could never fire for them.
    $roleDefaults = fluxfiles_role_preset($role);

    $payload = [
        'sub'         => $userId,
        'iat'         => $now,
        'exp'         => $now + $ttl,
        'jti'         => bin2hex(random_bytes(12)),
        'perms'       => $perms ?? ($roleDefaults['perms'] ?? ['read', 'write']),
        'disks'       => $diskNames,
        'prefix'      => $prefix,
        'max_upload'  => $maxUploadMb,
        'allowed_ext' => $allowedExt,
        'byob_disks'  => $encryptedDisks,
    ];

    if ($ownerOnly ?? ($roleDefaults['owner_only'] ?? false)) {
        $payload['owner_only'] = true;
    }
    // Edition preset, then role preset (excluding perms/owner_only, already resolved
    // above) — identical merge order and helpers as the plain-token path.
    fluxfiles_apply_edition_preset($payload, $edition);
    fluxfiles_apply_role_preset($payload, $roleDefaults);

    fluxfiles_apply_import_claims($payload, $import ?? []);
    fluxfiles_apply_media_claims($payload, $media ?? []);
    fluxfiles_apply_webp_claims($payload, $webp ?? []);
    fluxfiles_apply_usage_claims($payload, $usage ?? []);

    return JwtCompat::encode(\FluxFiles\CredentialEncryptor::sealWebhookSecret($payload, (string) $secret), $secret);
}

/**
 * Generate a mixed-mode token: some server disks + some BYOB disks.
 *
 * @param string $userId
 * @param array  $serverDisks Server-side disk names (e.g. ['local'])
 * @param array  $byobDisks  BYOB disk configs (e.g. ['my-s3' => [...]])
 * @param array  $perms
 * @param string $prefix
 * @param int    $maxUploadMb
 * @param array|null $allowedExt
 * @param int    $ttl
 * @return string JWT token
 */
function fluxfiles_mixed_token(
    string $userId,
    array $serverDisks,
    array $byobDisks,
    array $perms = ['read', 'write'],
    string $prefix = '',
    int $maxUploadMb = 10,
    ?array $allowedExt = null,
    int $ttl = 1800,
    bool $ownerOnly = false,
    ?array $import = null,
    ?array $media = null,
    ?array $webp = null,
    ?array $usage = null
): string {
    fluxfiles_assert_prefix($prefix);
    $secret = fluxfiles_resolve_secret();
    $now = time();

    // Encrypt BYOB disks
    $encryptedDisks = [];
    foreach ($byobDisks as $name => $config) {
        \FluxFiles\CredentialEncryptor::validate($name, $config);
        $encryptedDisks[$name] = \FluxFiles\CredentialEncryptor::encrypt($config, $secret);
    }

    // Merge disk names: server disks + BYOB disk names
    $allDisks = array_merge($serverDisks, array_keys($byobDisks));

    $payload = [
        'sub'         => $userId,
        'iat'         => $now,
        'exp'         => $now + $ttl,
        'jti'         => bin2hex(random_bytes(12)),
        'perms'       => $perms,
        'disks'       => $allDisks,
        'prefix'      => $prefix,
        'max_upload'  => $maxUploadMb,
        'allowed_ext' => $allowedExt,
        'byob_disks'  => !empty($encryptedDisks) ? $encryptedDisks : null,
    ];

    if ($ownerOnly) {
        $payload['owner_only'] = true;
    }
    fluxfiles_apply_import_claims($payload, $import ?? []);
    fluxfiles_apply_media_claims($payload, $media ?? []);
    fluxfiles_apply_webp_claims($payload, $webp ?? []);
    fluxfiles_apply_usage_claims($payload, $usage ?? []);

    return JwtCompat::encode(\FluxFiles\CredentialEncryptor::sealWebhookSecret($payload, (string) $secret), $secret);
}

/**
 * Forward URL-import claims from an options array into a token payload, when set.
 * The server (Claims::fromJwtPayload) sanitizes/clamps these on decode, so the
 * mint side only copies them — no hard dependency on a core method.
 *
 * @param array<string,mixed> $payload
 * @param array<string,mixed> $import allow_url_import, max_import_mb,
 *        import_url_allowlist, import_path, import_rate_limit, import_concurrency
 */
function fluxfiles_apply_import_claims(array &$payload, array $import): void
{
    if (!empty($import['allow_url_import'])) {
        $payload['allow_url_import'] = true;
    }
    foreach (['max_import_mb', 'import_rate_limit', 'import_concurrency'] as $k) {
        if (!empty($import[$k])) {
            $payload[$k] = (int) $import[$k];
        }
    }
    if (!empty($import['import_path'])) {
        $payload['import_path'] = (string) $import['import_path'];
    }
    if (!empty($import['import_url_allowlist']) && is_array($import['import_url_allowlist'])) {
        $payload['import_url_allowlist'] = array_values($import['import_url_allowlist']);
    }
}

/**
 * Forward media-preview claims from an options array into a token payload, when set.
 * Claims::fromJwtPayload sanitizes/clamps these on decode.
 *
 * @param array<string,mixed> $payload
 * @param array<string,mixed> $media media_preview (bool), preview_url_ttl (int),
 *        max_preview_mb (int), stream_token_ttl (int)
 */
function fluxfiles_apply_media_claims(array &$payload, array $media): void
{
    // media_preview is a tri-state: only embed it when explicitly provided, so an
    // unset claim inherits the default (true).
    if (array_key_exists('media_preview', $media)) {
        $payload['media_preview'] = (bool) $media['media_preview'];
    }
    foreach (['preview_url_ttl', 'max_preview_mb', 'stream_token_ttl'] as $k) {
        if (!empty($media[$k])) {
            $payload[$k] = (int) $media[$k];
        }
    }
}

/**
 * Forward image-serving claims into a token payload, when set: on-demand WebP
 * (`webp_*`), the download gate (`allow_download`), and watermark (`watermark_*`).
 * The core sanitizes/clamps these on decode.
 *
 * @param array<string,mixed> $payload
 * @param array<string,mixed> $webp webp_enabled, webp_max_width, webp_default_quality,
 *        srcset_widths, srcset_sizes, allow_download, watermark_enabled,
 *        watermark_type, watermark_text, watermark_logo_path, watermark_position,
 *        watermark_opacity, watermark_font_size, share_brand_* / intake_brand_*
 *        (name/logo_url/color/link_url), intake_analytics, pro_hints, notify_* /
 *        intake_notify_receipt / intake_request_any_recipient (e-mail notices, document requests)
 */
function fluxfiles_apply_webp_claims(array &$payload, array $webp): void
{
    if (array_key_exists('webp_enabled', $webp)) {
        $payload['webp_enabled'] = (bool) $webp['webp_enabled'];
    }
    foreach (['webp_max_width', 'webp_default_quality'] as $k) {
        if (!empty($webp[$k])) {
            $payload[$k] = (int) $webp[$k];
        }
    }
    // Responsive srcset ladder + sizes (Claims sanitizes the ladder on decode).
    if (isset($webp['srcset_widths']) && is_array($webp['srcset_widths'])) {
        $payload['srcset_widths'] = array_values(array_map('intval', $webp['srcset_widths']));
    }
    if (!empty($webp['srcset_sizes'])) {
        $payload['srcset_sizes'] = (string) $webp['srcset_sizes'];
    }
    // Paid-module claims (3-layer gate; inert unless the module is installed+licensed).
    foreach (['allow_share', 'allow_intake', 'allow_versioning', 'allow_webhooks', 'allow_ai_vision', 'allow_ocr', 'allow_virus_scan', 'allow_backup', 'allow_c2pa', 'allow_dlp_scan', 'allow_audit_export', 'allow_legal_hold'] as $mc) {
        if (array_key_exists($mc, $webp)) {
            $payload[$mc] = (bool) $webp[$mc];
        }
    }
    // Audit Export tuning: default cutoff for /api/fm/audit/purge when the request
    // body omits `before` (the core clamps this on decode; travels with allow_audit_export).
    if (!empty($webp['retention_rules']) && is_array($webp['retention_rules'])) {
        $payload['retention_rules'] = array_values($webp['retention_rules']);
    }
    if (array_key_exists('media_posters', $webp)) {
        $payload['media_posters'] = (bool) $webp['media_posters'];
    }
    if (array_key_exists('allow_presign_put', $webp)) {
        $payload['allow_presign_put'] = (bool) $webp['allow_presign_put'];
    }
    if (array_key_exists('allow_chunk_upload', $webp)) {
        $payload['allow_chunk_upload'] = (bool) $webp['allow_chunk_upload'];
    }
    if (array_key_exists('strip_exif', $webp)) {
        $payload['strip_exif'] = (bool) $webp['strip_exif'];
    }
    if (array_key_exists('audit_reads', $webp)) {
        $payload['audit_reads'] = (bool) $webp['audit_reads'];
    }
    if (!empty($webp['audit_retention_days'])) {
        $payload['audit_retention_days'] = (int) $webp['audit_retention_days'];
    }
    // DLP tuning claims (travel with allow_dlp_scan; the core sanitizes/clamps these
    // on decode — entity/extension allowlists, size cap, and confidence threshold).
    if (!empty($webp['dlp_entity_types']) && is_array($webp['dlp_entity_types'])) {
        $payload['dlp_entity_types'] = array_values($webp['dlp_entity_types']);
    }
    if (!empty($webp['dlp_scan_extensions']) && is_array($webp['dlp_scan_extensions'])) {
        $payload['dlp_scan_extensions'] = array_values($webp['dlp_scan_extensions']);
    }
    if (!empty($webp['dlp_max_scan_kb'])) {
        $payload['dlp_max_scan_kb'] = (int) $webp['dlp_max_scan_kb'];
    }
    if (!empty($webp['dlp_min_score'])) {
        $payload['dlp_min_score'] = (float) $webp['dlp_min_score'];
    }
    // Share landing config (read at create time and baked into the share record;
    // the core clamps the TTL and drops a non-http(s) base URL on decode).
    if (!empty($webp['share_url_ttl'])) {
        $payload['share_url_ttl'] = (int) $webp['share_url_ttl'];
    }
    if (!empty($webp['share_base_url'])) {
        $payload['share_base_url'] = (string) $webp['share_base_url'];
    }
    if (array_key_exists('share_preview', $webp)) {
        $payload['share_preview'] = (bool) $webp['share_preview'];
    }
    if (array_key_exists('share_analytics', $webp)) {
        $payload['share_analytics'] = (bool) $webp['share_analytics'];
    }
    // Share landing branding — read at create time and baked into the share record,
    // so a later token change never rewrites an already-published link. The core
    // drops a non-http(s) logo/link URL and clamps the colour on decode.
    foreach (['share_brand_name', 'share_brand_logo_url', 'share_brand_color', 'share_brand_link_url'] as $b) {
        if (!empty($webp[$b])) {
            $payload[$b] = (string) $webp[$b];
        }
    }
    // Intake portal link base (same shape as share_base_url; non-http(s) dropped on decode).
    if (!empty($webp['intake_base_url'])) {
        $payload['intake_base_url'] = (string) $webp['intake_base_url'];
    }
    if (array_key_exists('intake_analytics', $webp)) {
        $payload['intake_analytics'] = (bool) $webp['intake_analytics'];
    }
    // E-mail notices (Intake/Share modules): read on the operator token at portal/share
    // create and sealed into the record; the core validates and clamps them on decode.
    foreach (['notify_to', 'notify_recipient_domains', 'notify_events'] as $nk) {
        if (array_key_exists($nk, $webp)) {
            $payload[$nk] = is_array($webp[$nk]) ? array_values($webp[$nk]) : (string) $webp[$nk];
        }
    }
    foreach (['notify_locale', 'notify_from_name', 'notify_reply_to', 'notify_app_url', 'notify_timezone'] as $nk) {
        if (!empty($webp[$nk])) {
            $payload[$nk] = (string) $webp[$nk];
        }
    }
    if (array_key_exists('notify_batch_window', $webp)) {
        $payload['notify_batch_window'] = (int) $webp['notify_batch_window'];
    }
    foreach (['notify_include_names', 'intake_notify_receipt', 'intake_request_any_recipient'] as $nk) {
        if (array_key_exists($nk, $webp)) {
            $payload[$nk] = (bool) $webp[$nk];
        }
    }
    // Intake portal branding — mirrors share_brand_* above, same sanitizing on decode.
    foreach (['intake_brand_name', 'intake_brand_logo_url', 'intake_brand_color', 'intake_brand_link_url'] as $b) {
        if (!empty($webp[$b])) {
            $payload[$b] = (string) $webp[$b];
        }
    }
    // Access gates (download / chmod) + watermark.
    if (array_key_exists('allow_download', $webp)) {
        $payload['allow_download'] = (bool) $webp['allow_download'];
    }
    if (array_key_exists('allow_chmod', $webp)) {
        $payload['allow_chmod'] = (bool) $webp['allow_chmod'];
    }
    if (!empty($webp['terminal_pty_url'])) {
        $payload['terminal_pty_url'] = (string) $webp['terminal_pty_url'];
    }
    if (!empty($webp['pdf_tools_url'])) {
        $payload['pdf_tools_url'] = (string) $webp['pdf_tools_url'];
    }
    if (!empty($webp['office_url'])) {
        $payload['office_url'] = (string) $webp['office_url'];
    }
    if (!empty($webp['esign_url'])) {
        $payload['esign_url'] = (string) $webp['esign_url'];
    }
    // About dialog + light white-label (pure UI; the core sanitizes on decode).
    if (array_key_exists('about', $webp)) {
        $payload['about'] = (bool) $webp['about'];
    }
    foreach (['brand_name', 'brand_logo_url', 'accent_color'] as $brandClaim) {
        if (!empty($webp[$brandClaim])) {
            $payload[$brandClaim] = (string) $webp[$brandClaim];
        }
    }
    if (array_key_exists('allow_code_edit', $webp)) {
        $payload['allow_code_edit'] = (bool) $webp['allow_code_edit'];
    }
    if (array_key_exists('allow_optimize', $webp)) {
        $payload['allow_optimize'] = (bool) $webp['allow_optimize'];
    }
    if (array_key_exists('auto_optimize', $webp)) {
        $payload['auto_optimize'] = (bool) $webp['auto_optimize'];
    }
    if (!empty($webp['optimize_quality'])) {
        $payload['optimize_quality'] = (int) $webp['optimize_quality'];
    }
    if (array_key_exists('optimize_keep_original', $webp)) {
        $payload['optimize_keep_original'] = (bool) $webp['optimize_keep_original'];
    }
    if (!empty($webp['optimize_max_mb'])) {
        $payload['optimize_max_mb'] = (int) $webp['optimize_max_mb'];
    }
    if (!empty($webp['versioning_max'])) {
        $payload['versioning_max'] = (int) $webp['versioning_max'];
    }
    if (!empty($webp['versioning_max_mb'])) {
        $payload['versioning_max_mb'] = (int) $webp['versioning_max_mb'];
    }
    if (!empty($webp['webhook_url'])) {
        $payload['webhook_url'] = (string) $webp['webhook_url'];
    }
    if (!empty($webp['webhook_events'])) {
        $payload['webhook_events'] = $webp['webhook_events'];
    }
    // Plaintext here only until sealed into `webhook_secret_enc` just before the token is
    // encoded (sealWebhookSecret) — a JWT is signed, not encrypted.
    if (isset($webp['webhook_secret']) && (string) $webp['webhook_secret'] !== '') {
        $payload['webhook_secret'] = (string) $webp['webhook_secret'];
    }
    if (isset($webp['pdf_level'])
        && in_array($webp['pdf_level'], ['screen', 'ebook', 'printer', 'prepress', 'default'], true)) {
        $payload['pdf_level'] = (string) $webp['pdf_level'];
    }
    if (isset($webp['upload_collision'])
        && in_array($webp['upload_collision'], ['rename', 'overwrite', 'reject'], true)) {
        $payload['upload_collision'] = (string) $webp['upload_collision'];
    }
    if (array_key_exists('show_hidden', $webp)) {
        $payload['show_hidden'] = (bool) $webp['show_hidden'];
    }
    // pro_hints defaults to true on decode, so only embed it when explicitly set —
    // an absent claim must keep inheriting that default.
    if (array_key_exists('pro_hints', $webp)) {
        $payload['pro_hints'] = (bool) $webp['pro_hints'];
    }
    if (array_key_exists('dedupe_uploads', $webp)) {
        $payload['dedupe_uploads'] = (bool) $webp['dedupe_uploads'];
    }
    if (array_key_exists('allow_zip', $webp)) {
        $payload['allow_zip'] = (bool) $webp['allow_zip'];
    }
    if (array_key_exists('allow_extract', $webp)) {
        $payload['allow_extract'] = (bool) $webp['allow_extract'];
    }
    foreach (['zip_max_mb', 'zip_max_files'] as $k) {
        if (!empty($webp[$k])) {
            $payload[$k] = (int) $webp[$k];
        }
    }
    if (!empty($webp['watermark_enabled'])) {
        $payload['watermark_enabled'] = true;
        foreach (['watermark_type', 'watermark_text', 'watermark_logo_path', 'watermark_position'] as $s) {
            if (!empty($webp[$s])) {
                $payload[$s] = (string) $webp[$s];
            }
        }
        if (isset($webp['watermark_opacity'])) {
            $payload['watermark_opacity'] = (float) $webp['watermark_opacity'];
        }
        if (!empty($webp['watermark_font_size'])) {
            $payload['watermark_font_size'] = (int) $webp['watermark_font_size'];
        }
    }
}

/**
 * Forward usage-dashboard claims into a token payload, when set.
 *
 * @param array<string,mixed> $payload
 * @param array<string,mixed> $usage usage_cache_ttl, usage_warning_threshold,
 *        usage_critical_threshold, usage_top_folders_count, usage_folder_depth
 */
function fluxfiles_apply_usage_claims(array &$payload, array $usage): void
{
    foreach ([
        'usage_cache_ttl', 'usage_warning_threshold', 'usage_critical_threshold',
        'usage_top_folders_count', 'usage_folder_depth',
    ] as $k) {
        if (isset($usage[$k]) && $usage[$k] !== '') {
            $payload[$k] = (int) $usage[$k];
        }
    }
}

/**
 * Render the FluxFiles iframe embed tag.
 */
function fluxfiles_embed(
    string $endpoint,
    string $token,
    string $disk = 'local',
    string $mode = 'picker',
    string $width = '100%',
    string $height = '600px'
): string {
    // Two contexts, two encoders. HTML attributes get htmlspecialchars; the
    // values inside <script> get json_encode with every HEX flag, so a quote,
    // `</script>`, `<!--` or `&` can't end the string or the script element
    // (htmlspecialchars there left the JS reading `&quot;` literally and did
    // nothing about a backslash). width/height were not escaped at all.
    $attr = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
    $js = static fn (string $v): string => (string) json_encode(
        $v,
        JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
    );
    // A CSS length (calc() included) — no `;`/`:`/quotes, so the value can't
    // start a second declaration; anything else falls back to the default.
    $cssLen = static fn (string $v, string $fallback): string
        => preg_match('#^[0-9a-z%.() +\-*/]+$#i', trim($v)) ? trim($v) : $fallback;
    $style = $attr('width:' . $cssLen($width, '100%') . ';height:' . $cssLen($height, '600px'));
    $endpointAttr = $attr($endpoint);
    $endpointJs = $js($endpoint);
    $tokenJs = $js($token);
    $diskJs = $js($disk);
    $modeJs = $js($mode);

    return <<<HTML
<div id="fluxfiles-container" style="{$style}">
    <iframe id="fluxfiles-iframe"
            src="{$endpointAttr}/public/index.html"
            style="width:100%;height:100%;border:none;"
            allow="clipboard-write"></iframe>
</div>
<script src="{$endpointAttr}/fluxfiles.js"></script>
<script>
FluxFiles.open({
    endpoint: {$endpointJs},
    token: {$tokenJs},
    disk: {$diskJs},
    mode: {$modeJs},
    container: "#fluxfiles-container"
});
</script>
HTML;
}
