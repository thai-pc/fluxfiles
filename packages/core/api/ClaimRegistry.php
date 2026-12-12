<?php

declare(strict_types=1);

namespace FluxFiles;

/**
 * Every JWT claim `Claims::fromJwtPayload()` reads, defined once: raw name, the
 * `Claims` property it lands in, type, default, sanitizer, owning paid module and
 * whether the UI (fm.js) reads it. See docs/design/CLAIM-REGISTRY-DESIGN.md.
 *
 * `Claims::fromJwtPayload()` decodes each claim of a token through its row (raw()),
 * `Claims::isAllowed()` / `value()` resolve a claim name through it, and `ModuleRegistry::unavailableFor()` / `LicenseStatus` read the module
 * gates from it. tests/unit/test-claim-registry.php pins the table to the `Claims`
 * properties (name, declared type, absent-claim default) and test-claims-golden.php pins
 * the decoder to the frozen pre-registry one. Pure and static, no I/O.
 *
 * Row: [property, type, default, sanitizer, module, ui]
 *  - type: bool|int|float|string|list|map|group. A nullable property has a `null` default.
 *  - default: the property's value when the claim is absent. Not the *effective* default
 *    (e.g. `0` = "inherit 7200" stays with the consumer and in CONFIG.md).
 *  - sanitizer: an id from SANITIZERS, or [id, ...args].
 *  - module: a paid module id, a list of ids, or null for free/core.
 *  - ui: fm.js reads the claim from the token (directly or as a proGate claim).
 * Rules a table cannot express stay in fromJwtPayload(): R1 allow_chmod absent
 * defaults to !owner_only, R2 srcset_widths is clamped to webp_max_width, R3 a
 * watermark forces allow_download off. Several rows may share one property (a group).
 */
final class ClaimRegistry
{
    /** The closed sanitizer vocabulary; Claims::fromJwtPayload() implements each id and throws on any other. */
    public const SANITIZERS = [
        'bool', 'bool_or_null', 'int', 'uint', 'string', 'string_or_null', 'string_trim', 'array_cast',
        'clamp', 'clamp_or', 'enum', 'enum_list', 'http_url', 'hex_color', 'locale', 'zone',
        'email_list', 'domain_list',
        'custom:prefix', 'custom:variants', 'custom:import_allowlist', 'custom:srcset', 'custom:brand_name',
        'custom:logo_url', 'custom:label', 'custom:email', 'custom:notify_app_url', 'custom:webhook_events',
        'custom:dlp_entity_types', 'custom:dlp_scan_extensions', 'custom:retention_rules',
        'group:byob', 'group:watermark', 'group:share_brand', 'group:intake_brand', 'group:webhook_secret',
    ];

    /**
     * Claims documented in CONFIG.md that Claims never decodes: read by JwtMiddleware,
     * WordPress only, or mint-time presets.
     */
    public const NOT_DECODED = ['iat', 'exp', 'jti', 't', 'wp_cap', 'role', 'edition'];

    /**
     * The Claims constructor's arguments, in order (claim name => argument position).
     * They are the first rows of TABLE, and Claims::fromJwtPayload() decodes them first.
     */
    public const CTOR_CLAIMS = [
        'sub' => 0, 'perms' => 1, 'disks' => 2, 'prefix' => 3, 'max_upload' => 4, 'allowed_ext' => 5, 'max_storage' => 6,
        'owner_only' => 7, 'byob_disks' => 8, 'max_files' => 9, 'ai_auto_tag' => 10, 'rate_read' => 11, 'rate_write' => 12, 'variants' => 13,
    ];

    /**
     * Claims whose decoded value is a credential: `byob_disks` (decrypted storage keys, pinned IP)
     * and `webhook_secret_enc` (the plaintext HMAC secret). Claims::value() refuses them.
     * Every other row is exposed, and test-claim-registry.php fails on a new row nobody classified.
     */
    public const SECRET_CLAIMS = ['byob_disks', 'webhook_secret_enc'];

    /**
     * Claims (outside the constructor and the cross-claim rules) whose row default is NOT the
     * property's declared default: fromJwtPayload() assigns the row default when the claim is
     * absent. Every other absent claim simply keeps its declared default. test-claim-registry.php
     * keeps this list exactly equal to the rows where the two differ.
     */
    public const ABSENT_ASSIGNED = ['dlp_scan_extensions'];

    /** @var array<string,int>|null claim name => its row's position in TABLE */
    private static ?array $positions = null;
    /** @var array<string,string>|null gate claim => Claims property */
    private static ?array $gateProps = null;
    /** @var array<string,string|null>|null module id => gate claim */
    private static ?array $moduleGates = null;
    /** @var array<string,string>|null */
    private static ?array $uiGates = null;

    private const PRESETS = ['screen', 'ebook', 'printer', 'prepress', 'default'];
    private const COLLISIONS = ['rename', 'overwrite', 'reject'];
    /** What an absent `srcset_widths` decodes to: the declared ladder, snapped to 100 px (the /img cache grain). */
    private const SRCSET = [300, 600, 800, 1000, 1400, 1900];

    /** @var array<string, array{0:string,1:string,2:mixed,3:string|array,4:string|array|null,5:bool}> */
    private const TABLE = [
        // ── Identity, access, storage ────────────────────────────────
        'sub'                  => ['userId', 'string', '0', 'string', null, false],
        'perms'                => ['permissions', 'list', ['read'], 'array_cast', null, true],
        'disks'                => ['allowedDisks', 'list', ['local'], 'array_cast', null, true],
        'prefix'               => ['pathPrefix', 'string', '', 'custom:prefix', null, true],
        'max_upload'           => ['maxUploadMb', 'int', 10, 'int', null, true],
        'allowed_ext'          => ['allowedExt', 'list', null, 'array_cast', null, false],
        'max_storage'          => ['maxStorageMb', 'int', 0, 'int', null, false],
        'owner_only'           => ['ownerOnly', 'bool', false, 'bool', null, true],
        'byob_disks'           => ['byobDisks', 'group', [], 'group:byob', null, false],
        'max_files'            => ['maxFiles', 'int', 0, 'int', null, false],
        'ai_auto_tag'          => ['aiAutoTag', 'bool', null, 'bool_or_null', null, false],
        'rate_read'            => ['rateRead', 'int', 0, 'uint', null, false],
        'rate_write'           => ['rateWrite', 'int', 0, 'uint', null, false],
        'variants'             => ['variants', 'map', null, 'custom:variants', null, false],
        // ── URL import ───────────────────────────────────────────────
        'allow_url_import'     => ['allowUrlImport', 'bool', false, 'bool', null, true],
        'max_import_mb'        => ['maxImportMb', 'int', 0, 'uint', null, false],
        'import_url_allowlist' => ['importUrlAllowlist', 'list', null, 'custom:import_allowlist', null, false],
        'import_path'          => ['importPath', 'string', null, 'string_or_null', null, false],
        'import_rate_limit'    => ['importRateLimit', 'int', 0, 'uint', null, false],
        'import_concurrency'   => ['importConcurrency', 'int', 0, 'uint', null, false],
        // ── Media preview, WebP, srcset ──────────────────────────────
        'media_preview'        => ['mediaPreview', 'bool', true, 'bool', null, true],
        'preview_url_ttl'      => ['previewUrlTtl', 'int', 0, 'uint', null, true],
        'max_preview_mb'       => ['maxPreviewMb', 'int', 0, 'uint', null, true],
        'stream_token_ttl'     => ['streamTokenTtl', 'int', 0, 'uint', null, false],
        'webp_enabled'         => ['webpEnabled', 'bool', true, 'bool', null, false],
        'webp_max_width'       => ['webpMaxWidth', 'int', 0, 'uint', null, false],
        'webp_default_quality' => ['webpDefaultQuality', 'int', 0, 'uint', null, false],
        'srcset_widths'        => ['srcsetWidths', 'list', self::SRCSET, 'custom:srcset', null, false], // R2
        'srcset_sizes'         => ['srcsetSizes', 'string', '', 'string_trim', null, false],
        // ── Zip, download, chmod, embeds, white-label ────────────────
        'allow_zip'            => ['allowZip', 'bool', true, 'bool', null, true],
        'allow_extract'        => ['allowExtract', 'bool', true, 'bool', null, true],
        'zip_max_mb'           => ['zipMaxMb', 'int', 0, 'uint', null, false],
        'zip_max_files'        => ['zipMaxFiles', 'int', 0, 'uint', null, false],
        'allow_download'       => ['allowDownload', 'bool', true, 'bool', null, true], // R3
        'allow_chmod'          => ['allowChmod', 'bool', true, 'bool', null, true], // R1
        'terminal_pty_url'     => ['terminalPtyUrl', 'string', '', 'http_url', null, true],
        'pdf_tools_url'        => ['pdfToolsUrl', 'string', '', 'http_url', null, true],
        'about'                => ['about', 'bool', true, 'bool', null, true],
        'brand_name'           => ['brandName', 'string', '', 'custom:brand_name', null, true],
        'brand_logo_url'       => ['brandLogoUrl', 'string', '', 'custom:logo_url', null, true],
        'accent_color'         => ['accentColor', 'string', '', 'hex_color', null, true],
        'office_url'           => ['officeUrl', 'string', '', 'http_url', null, true],
        'esign_url'            => ['esignUrl', 'string', '', 'http_url', null, true],
        'allow_code_edit'      => ['allowCodeEdit', 'bool', false, 'bool', null, true],
        'allow_optimize'       => ['allowOptimize', 'bool', false, 'bool', null, true],
        // ── Share ────────────────────────────────────────────────────
        'allow_share'          => ['allowShare', 'bool', false, 'bool', 'share', true],
        'share_url_ttl'        => ['shareUrlTtl', 'int', 60, ['clamp_or', 10, 300, 60], 'share', false],
        'share_base_url'       => ['shareBaseUrl', 'string', '', 'http_url', 'share', false],
        'share_preview'        => ['sharePreview', 'bool', true, 'bool', 'share', false],
        'share_analytics'      => ['shareAnalytics', 'bool', false, 'bool', 'share', false],
        'share_brand_name' => ['shareBrand', 'group', null, 'group:share_brand', 'share', false],
        'share_brand_logo_url' => ['shareBrand', 'group', null, 'group:share_brand', 'share', false],
        'share_brand_color' => ['shareBrand', 'group', null, 'group:share_brand', 'share', false],
        'share_brand_link_url' => ['shareBrand', 'group', null, 'group:share_brand', 'share', false],
        // ── Intake ───────────────────────────────────────────────────
        'allow_intake'         => ['allowIntake', 'bool', false, 'bool', 'intake', true],
        'intake_base_url'      => ['intakeBaseUrl', 'string', '', 'http_url', 'intake', false],
        'intake_analytics'     => ['intakeAnalytics', 'bool', false, 'bool', 'intake', false],
        'intake_brand_name' => ['intakeBrand', 'group', null, 'group:intake_brand', 'intake', false],
        'intake_brand_logo_url' => ['intakeBrand', 'group', null, 'group:intake_brand', 'intake', false],
        'intake_brand_color' => ['intakeBrand', 'group', null, 'group:intake_brand', 'intake', false],
        'intake_brand_link_url' => ['intakeBrand', 'group', null, 'group:intake_brand', 'intake', false],
        // ── Versioning, Webhooks ─────────────────────────────────────
        'allow_versioning'     => ['allowVersioning', 'bool', false, 'bool', 'versioning', true],
        'versioning_max'       => ['versioningMax', 'int', 0, 'uint', 'versioning', false],
        'versioning_max_mb'    => ['versioningMaxMb', 'int', 0, 'uint', 'versioning', false],
        'allow_webhooks'       => ['allowWebhooks', 'bool', false, 'bool', 'webhooks', false],
        'webhook_url'          => ['webhookUrl', 'string', '', 'http_url', 'webhooks', false],
        'webhook_events'       => ['webhookEvents', 'list', [], 'custom:webhook_events', 'webhooks', false],
        'webhook_secret_enc'   => ['webhookSecret', 'string', '', 'group:webhook_secret', 'webhooks', false],
        'webhook_secret'       => ['webhookSecretPlaintext', 'bool', false, 'group:webhook_secret', 'webhooks', false],
        // ── E-mail notices (Intake + Share) ──────────────────────────
        'notify_to'                => ['notifyTo', 'list', [], ['email_list', 5], ['share', 'intake'], true],
        'notify_recipient_domains' => ['notifyRecipientDomains', 'list', [], ['domain_list', 10], ['share', 'intake'], true],
        'notify_events'            => ['notifyEvents', 'list', [], ['enum_list', 'NOTIFY_EVENTS'], ['share', 'intake'], false],
        'notify_locale'            => ['notifyLocale', 'string', '', 'locale', ['share', 'intake'], false],
        'notify_from_name'         => ['notifyFromName', 'string', '', ['custom:label', 80], ['share', 'intake'], false],
        'notify_reply_to'          => ['notifyReplyTo', 'string', '', 'custom:email', ['share', 'intake'], false],
        'notify_app_url'           => ['notifyAppUrl', 'string', '', 'custom:notify_app_url', ['share', 'intake'], false],
        'notify_timezone'          => ['notifyTimezone', 'string', '', 'zone', ['share', 'intake'], false],
        'notify_batch_window'      => ['notifyBatchWindow', 'int', 600, ['clamp', 60, 3600], ['share', 'intake'], false],
        'notify_include_names'     => ['notifyIncludeNames', 'bool', true, 'bool', ['share', 'intake'], false],
        'intake_notify_receipt'    => ['intakeNotifyReceipt', 'bool', false, 'bool', 'intake', false],
        'intake_request_any_recipient' => ['intakeRequestAnyRecipient', 'bool', false, 'bool', 'intake', false],
        // ── AI, OCR, virus, backup, C2PA ─────────────────────────────
        'allow_ai_vision'      => ['allowAiVision', 'bool', false, 'bool', 'ai', true],
        'allow_ocr'            => ['allowOcr', 'bool', false, 'bool', 'ocr', true],
        'allow_virus_scan'     => ['allowVirusScan', 'bool', false, 'bool', 'virus', true],
        'allow_backup'         => ['allowBackup', 'bool', false, 'bool', 'backup', true],
        'allow_c2pa'           => ['allowC2pa', 'bool', false, 'bool', 'c2pa', false],
        // ── Audit export, DLP, legal hold ────────────────────────────
        'allow_audit_export'   => ['allowAuditExport', 'bool', false, 'bool', 'audit-export', true],
        'audit_retention_days' => ['auditRetentionDays', 'int', 0, 'uint', 'audit-export', false],
        'allow_dlp_scan'       => ['allowDlpScan', 'bool', false, 'bool', 'dlp', false],
        'dlp_entity_types'     => ['dlpEntityTypes', 'list', null, 'custom:dlp_entity_types', 'dlp', false],
        'dlp_scan_extensions'  => ['dlpScanExtensions', 'list', Claims::DLP_DEFAULT_SCAN_EXTENSIONS, 'custom:dlp_scan_extensions', 'dlp', false],
        'dlp_max_scan_kb'      => ['dlpMaxScanKb', 'int', 2048, ['clamp_or', 16, 51200, 2048], 'dlp', false],
        'dlp_min_score'        => ['dlpMinScore', 'float', 0.6, ['clamp_or', 0.0, 1.0, 0.6], 'dlp', false],
        'allow_legal_hold'     => ['allowLegalHold', 'bool', false, 'bool', 'legal-hold', true],
        'retention_rules'      => ['retentionRules', 'list', [], 'custom:retention_rules', 'legal-hold', true],
        // ── Optimization, uploads, listing ───────────────────────────
        'auto_optimize'        => ['autoOptimize', 'bool', false, 'bool', null, false],
        'optimize_quality'     => ['optimizeQuality', 'int', 0, ['clamp', 0, 95], null, false],
        'optimize_keep_original' => ['optimizeKeepOriginal', 'bool', false, 'bool', null, false],
        'optimize_max_mb'      => ['optimizeMaxMb', 'int', 0, 'uint', null, false],
        'pdf_level'            => ['pdfLevel', 'string', 'ebook', ['enum', self::PRESETS, 'ebook'], null, false],
        'upload_collision'     => ['uploadCollision', 'string', 'rename', ['enum', self::COLLISIONS, 'rename'], null, false],
        'show_hidden'          => ['showHidden', 'bool', false, 'bool', null, false],
        'pro_hints'            => ['proHints', 'bool', false, 'bool', null, true],
        'dedupe_uploads'       => ['dedupeUploads', 'bool', false, 'bool', null, false],
        'audit_reads'          => ['auditReads', 'bool', false, 'bool', null, false],
        'strip_exif'           => ['stripExif', 'bool', false, 'bool', null, false],
        'allow_presign_put'    => ['allowPresignPut', 'bool', true, 'bool', null, false],
        'allow_chunk_upload'   => ['allowChunkUpload', 'bool', true, 'bool', null, true],
        'media_posters'        => ['mediaPosters', 'bool', false, 'bool', null, false],
        // ── Watermark (assembled into one `watermark` array) ─────────
        'watermark_enabled'    => ['watermark', 'group', null, 'group:watermark', null, true],
        'watermark_type'       => ['watermark', 'group', null, 'group:watermark', null, false],
        'watermark_text'       => ['watermark', 'group', null, 'group:watermark', null, false],
        'watermark_logo_path'  => ['watermark', 'group', null, 'group:watermark', null, false],
        'watermark_position'   => ['watermark', 'group', null, 'group:watermark', null, false],
        'watermark_opacity'    => ['watermark', 'group', null, 'group:watermark', null, false],
        'watermark_font_size'  => ['watermark', 'group', null, 'group:watermark', null, false],
        // ── Usage dashboard ──────────────────────────────────────────
        'usage_cache_ttl'          => ['usageCacheTtl', 'int', 0, 'uint', null, false],
        'usage_warning_threshold'  => ['usageWarningThreshold', 'int', 0, ['clamp', 0, 100], null, false],
        'usage_critical_threshold' => ['usageCriticalThreshold', 'int', 0, ['clamp', 0, 100], null, false],
        'usage_top_folders_count'  => ['usageTopFoldersCount', 'int', 0, 'uint', null, false],
        'usage_folder_depth'       => ['usageFolderDepth', 'int', 0, 'uint', null, false],
    ];

    /**
     * One claim's row, or null for an unknown name.
     *
     * @return array{property:string,type:string,default:mixed,sanitizer:string|array,module:string|array|null,ui:bool}|null
     */
    public static function get(string $name): ?array
    {
        $r = self::TABLE[$name] ?? null;
        return $r === null ? null : self::row($r);
    }

    /** The `Claims` property a raw claim name lands in, or null for an unknown name. */
    public static function property(string $name): ?string
    {
        return (self::TABLE[$name] ?? null)[0] ?? null;
    }

    /** @return list<string> every decoded raw claim name */
    public static function names(): array
    {
        return array_keys(self::TABLE);
    }

    /** @return list<string> the claims a module reads (rows whose `module` is it or lists it) */
    public static function forModule(string $id): array
    {
        $out = [];
        foreach (self::TABLE as $name => $r) {
            if ($r[4] === $id || (is_array($r[4]) && in_array($id, $r[4], true))) {
                $out[] = $name;
            }
        }
        return $out;
    }

    /** The one `allow_*` gate claim of a module, or null (SSO is switched on server-side). */
    public static function moduleGate(string $id): ?string
    {
        if (self::$moduleGates === null) {
            $m = [];
            foreach (self::TABLE as $name => $r) {
                if (is_string($r[4]) && self::isGateRow($name, $r) && !isset($m[$r[4]])) {
                    $m[$r[4]] = $name;
                }
            }
            self::$moduleGates = $m;
        }
        return self::$moduleGates[$id] ?? null;
    }

    /** @return array<string,string> module id => gate claim, for the modules whose UI reads the gate */
    public static function uiModuleGates(): array
    {
        if (self::$uiGates === null) {
            $out = [];
            foreach (self::TABLE as $name => $r) {
                if (is_string($r[4]) && $r[5] && self::isGateRow($name, $r)) {
                    $out[$r[4]] = $name;
                }
            }
            self::$uiGates = $out;
        }
        return self::$uiGates;
    }

    /** Any boolean `allow_*` claim. */
    public static function isGate(string $name): bool
    {
        return self::gateProperty($name) !== null;
    }

    /** The `Claims` property behind a boolean `allow_*` claim, or null when the name is not a gate. */
    public static function gateProperty(string $name): ?string
    {
        if (self::$gateProps === null) {
            $g = [];
            foreach (self::TABLE as $n => $r) {
                if (self::isGateRow($n, $r)) {
                    $g[$n] = $r[0];
                }
            }
            self::$gateProps = $g;
        }
        return self::$gateProps[$name] ?? null;
    }

    /**
     * A claim's row position in TABLE (null for an unknown name). Table order is the order
     * the decoder runs in, which fixes which of two failing claims throws first.
     */
    public static function position(string $name): ?int
    {
        return (self::$positions ??= array_flip(array_keys(self::TABLE)))[$name] ?? null;
    }

    /**
     * The raw table row `[property, type, default, sanitizer, module, ui]` for
     * Claims::fromJwtPayload(), which decodes on every request and wants no array rebuilt.
     *
     * @return array{0:string,1:string,2:mixed,3:string|array,4:string|array|null,5:bool}|null
     */
    public static function raw(string $name): ?array
    {
        return self::TABLE[$name] ?? null;
    }

    /** @param array<int,mixed> $r */
    private static function isGateRow(string $name, array $r): bool
    {
        return $r[1] === 'bool' && strncmp($name, 'allow_', 6) === 0;
    }

    /**
     * @param array<int,mixed> $r
     * @return array{property:string,type:string,default:mixed,sanitizer:string|array,module:string|array|null,ui:bool}
     */
    private static function row(array $r): array
    {
        return ['property' => $r[0], 'type' => $r[1], 'default' => $r[2], 'sanitizer' => $r[3], 'module' => $r[4], 'ui' => $r[5]];
    }
}
