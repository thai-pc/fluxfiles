<?php

declare(strict_types=1);

namespace FluxFiles\Tests;

use FluxFiles\ApiException;
use FluxFiles\Claims;
use FluxFiles\CredentialEncryptor;
use FluxFiles\I18n;
use FluxFiles\ImageOptimizer;
use FluxFiles\Mail\MailMessage;
use FluxFiles\NotifySupport;

// phpcs:disable -- frozen copy of the pre-registry decoder; never edit it to make a test pass

/**
 * FROZEN copy of `Claims::fromJwtPayload()` and every helper it used, taken from
 * core master at the start of the claim-registry program (CLAIM-REGISTRY-DESIGN.md,
 * PR 3). It is the oracle for tests/unit/test-claims-golden.php: when the decoder
 * moves onto ClaimRegistry (PR 4), the new decoder must produce a byte-identical
 * Claims object for every payload. It shares nothing with Claims except the
 * constructor (assertSafePrefix) and the lower-level helpers (CredentialEncryptor,
 * MailMessage, NotifySupport, I18n, ImageOptimizer). Deleted in core 2.0, where the
 * http(s) URL tightening is the one expected difference.
 */
final class LegacyClaimsDecoder
{
    private const DLP_DEFAULT_SCAN_EXTENSIONS = [
        'txt', 'csv', 'tsv', 'json', 'ndjson', 'log', 'md', 'yaml', 'yml', 'xml', 'html', 'htm', 'sql',
    ];

    private const NOTIFY_EVENTS = [
        'intake_received', 'intake_full', 'intake_expiring', 'intake_receipt',
        'share_first_download', 'share_exhausted', 'share_expiring', 'share_expired',
        'intake_request', 'intake_reminder', 'intake_overdue', 'intake_complete',
    ];

    /** The pre-registry per-claim http(s) rule: trim, then the `^https?://` prefix. */
    private static function httpUrl(mixed $v): string
    {
        if (!is_string($v)) {
            return '';
        }
        $v = trim($v);
        return preg_match('#^https?://#i', $v) === 1 ? $v : '';
    }

    /**
     * Sanitize a per-tenant `variants` claim: keep only the known size names with
     * sane positive widths. Returns null when nothing usable remains (= inherit).
     *
     * @return array<string,int>|null
     */
    private static function sanitizeVariants($raw): ?array
    {
        if (!is_array($raw) && !is_object($raw)) {
            return null;
        }
        $out = [];
        foreach (['thumb', 'medium', 'large'] as $name) {
            $v = is_object($raw) ? ($raw->$name ?? null) : ($raw[$name] ?? null);
            if ($v === null) {
                continue;
            }
            $w = (int) $v;
            if ($w >= 16 && $w <= 8000) {
                $out[$name] = $w;
            }
        }
        return $out === [] ? null : $out;
    }

    /**
     * Assemble + clamp the per-tenant watermark config from `watermark_*` claims.
     * Returns null when disabled. Done at decode so the serve endpoint can trust it.
     *
     * @return array<string,mixed>|null
     */
    private static function sanitizeWatermark(object $payload): ?array
    {
        if (empty($payload->watermark_enabled)) {
            return null;
        }
        $type = ($payload->watermark_type ?? 'text') === 'logo' ? 'logo' : 'text';
        $position = in_array($payload->watermark_position ?? '', ImageOptimizer::WM_POSITIONS, true)
            ? (string) $payload->watermark_position : 'bottom-right';
        return [
            'enabled'   => true,
            'type'      => $type,
            'text'      => (string) ($payload->watermark_text ?? ''),
            'logo_path' => (string) ($payload->watermark_logo_path ?? ''),
            'position'  => $position,
            'opacity'   => max(0.0, min(1.0, (float) ($payload->watermark_opacity ?? 0.6))),
            'font_size' => max(8, min(200, (int) ($payload->watermark_font_size ?? 24))),
        ];
    }

    /**
     * Assemble a per-tenant "brand" config, shared by Share (`share_brand_*`) and
     * Intake (`intake_brand_*`) — the two are byte-for-byte identical apart from
     * the claim prefix. Returns null when every field is empty — no explicit
     * enabled flag needed (unlike watermark) since this is cosmetic display data
     * with no serve-time cost. Done at decode so {Share,Intake}Module::create*()
     * can bake a sanitized copy into the record.
     *
     * The per-prefix reads below are literal property accesses on $payload
     * (not a dynamic lookup built from $prefix) so the config-doc coverage
     * guard (tests/unit/test-config-doc.php, which greps this file for a
     * literal `$payload->` property access) keeps catching every claim this
     * reads.
     *
     * @param string $prefix 'share_brand' or 'intake_brand'
     * @return array{name:string,logo_url:string,color:string,link_url:string}|null
     */
    private static function sanitizeBrandFields(object $payload, string $prefix): ?array
    {
        if ($prefix === 'share_brand') {
            $rawName = $payload->share_brand_name ?? '';
            $rawLogo = $payload->share_brand_logo_url ?? '';
            $rawColor = $payload->share_brand_color ?? '';
            $rawLink = $payload->share_brand_link_url ?? '';
        } else {
            $rawName = $payload->intake_brand_name ?? '';
            $rawLogo = $payload->intake_brand_logo_url ?? '';
            $rawColor = $payload->intake_brand_color ?? '';
            $rawLink = $payload->intake_brand_link_url ?? '';
        }
        $name = mb_substr(trim((string) $rawName), 0, 80);
        $logo = self::httpUrl($rawLogo);
        $color = trim((string) $rawColor);
        $color = preg_match('/^#([0-9a-f]{3}|[0-9a-f]{6})$/i', $color) ? $color : '';
        $link = self::httpUrl($rawLink);
        if ($name === '' && $logo === '' && $color === '' && $link === '') {
            return null;
        }
        return ['name' => $name, 'logo_url' => $logo, 'color' => $color, 'link_url' => $link];
    }

    /**
     * Assemble the per-tenant Share "brand" config from `share_brand_*` claims.
     * See sanitizeBrandFields() — zero behavior change from before the refactor.
     *
     * @return array{name:string,logo_url:string,color:string,link_url:string}|null
     */
    private static function sanitizeShareBrand(object $payload): ?array
    {
        return self::sanitizeBrandFields($payload, 'share_brand');
    }

    /**
     * Assemble the per-tenant Intake "brand" config from `intake_brand_*` claims.
     * See sanitizeBrandFields() — identical shape to sanitizeShareBrand().
     *
     * @return array{name:string,logo_url:string,color:string,link_url:string}|null
     */
    private static function sanitizeIntakeBrand(object $payload): ?array
    {
        return self::sanitizeBrandFields($payload, 'intake_brand');
    }

    /**
     * Normalize a responsive `srcset` width ladder: positive ints only, snapped to
     * 100px (the /api/fm/img cache grain) and clamped to webp_max_width (default
     * 2000), deduped, sorted ascending, capped at 12. A missing/empty/all-invalid
     * ladder falls back to the default (itself clamped to the max).
     *
     * @param mixed $raw
     * @return int[]
     */
    private static function sanitizeSrcsetWidths($raw, int $webpMaxWidth): array
    {
        $default = [320, 640, 768, 1024, 1366, 1920];
        $max = $webpMaxWidth > 0 ? $webpMaxWidth : 2000;
        $snap = static fn (int $w): int => min($max, max(100, (int) round($w / 100) * 100));

        $clean = [];
        foreach ((is_array($raw) ? $raw : []) as $w) {
            if (is_int($w) || (is_string($w) && ctype_digit($w))) {
                $w = (int) $w;
                if ($w > 0) {
                    $clean[$snap($w)] = true;
                }
            }
        }
        if ($clean === []) {
            foreach ($default as $w) {
                $clean[$snap($w)] = true;
            }
        }
        $clean = array_keys($clean);
        sort($clean);
        return array_slice($clean, 0, 12);
    }

    /**
     * Sanitize `dlp_entity_types`: uppercase/trim each entry, keep only ones matching
     * Presidio's entity-type naming convention (`^[A-Z_]+$`), drop the rest. Returns
     * null when nothing usable remains — null means the DLP module's curated PII default set
     * (DlpModule::DEFAULT_ENTITIES, language-narrowed; not Presidio's full set; reversed in
     * dlp 1.1.0 — see fluxfiles-private-docs: design/DLP-PII-REDACTION-DESIGN.md), so an all-garbage input is NOT the same
     * as an empty allowlist (which would block nothing).
     *
     * @return string[]|null
     */
    private static function sanitizeDlpEntityTypes($raw): ?array
    {
        if (!is_array($raw)) {
            return null;
        }
        $out = [];
        foreach ($raw as $v) {
            $t = strtoupper(trim((string) $v));
            if ($t !== '' && preg_match('/^[A-Z_]+$/', $t)) {
                $out[$t] = true;
            }
        }
        return $out === [] ? null : array_keys($out);
    }

    /**
     * At most 20 rules; each needs days >= 1 (capped at 100 years) and an action
     * of `trash` (default) or `delete`. The path is normalized like any user path
     * (dot segments dropped) — it is resolved under the tenant prefix at run time.
     *
     * @param mixed $raw
     * @return array<int,array{path:string,days:int,action:string}>
     */
    private static function sanitizeRetentionRules($raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach (array_slice($raw, 0, 20) as $r) {
            $r = is_object($r) ? (array) $r : $r;
            if (!is_array($r)) {
                continue;
            }
            $days = (int) ($r['days'] ?? 0);
            if ($days < 1) {
                continue;
            }
            $action = strtolower((string) ($r['action'] ?? 'trash'));
            $out[] = [
                'path'   => self::stripDotSegments((string) ($r['path'] ?? '')),
                'days'   => min($days, 36500),
                'action' => $action === 'delete' ? 'delete' : 'trash',
            ];
        }
        return $out;
    }

    /**
     * Sanitize `dlp_scan_extensions`: lowercase, strip a leading dot, alnum only —
     * same normalization as `allowed_ext`. Falls back to the built-in text-bearing
     * default list when the claim is absent or nothing usable remains.
     *
     * @return string[]
     */
    private static function sanitizeDlpScanExtensions($raw): array
    {
        $out = [];
        if (is_array($raw)) {
            foreach ($raw as $v) {
                $e = strtolower(ltrim(trim((string) $v), '.'));
                if ($e !== '' && ctype_alnum($e)) {
                    $out[$e] = true;
                }
            }
        }
        return $out === [] ? self::DLP_DEFAULT_SCAN_EXTENSIONS : array_keys($out);
    }

    /**
     * A claim that may be a JSON array or a comma-separated string → trimmed, lower-cased,
     * non-empty strings (non-strings dropped).
     *
     * @return list<string>
     */
    private static function stringList($raw): array
    {
        if (is_string($raw)) {
            $raw = explode(',', $raw);
        }
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $v) {
            if (is_string($v) && ($v = strtolower(trim($v))) !== '') {
                $out[$v] = true;
            }
        }
        return array_keys($out);
    }

    /** `notify_to`: valid addresses only, lower-cased, de-duplicated, at most $max. @return list<string> */
    private static function sanitizeEmailList($raw, int $max): array
    {
        $out = [];
        foreach (self::stringList($raw) as $v) {
            $ok = MailMessage::validAddress($v);
            if ($ok !== null) {
                $out[$ok] = true;
            }
        }
        return array_slice(array_keys($out), 0, $max);
    }

    /** `notify_recipient_domains`: `^[a-z0-9.-]+$` with a dot, at most $max. @return list<string> */
    private static function sanitizeDomainList($raw, int $max): array
    {
        $out = [];
        foreach (self::stringList($raw) as $v) {
            $v = ltrim($v, '@');
            if (strlen($v) <= 253 && preg_match('/^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)+$/', $v) === 1) {
                $out[$v] = true;
            }
        }
        return array_slice(array_keys($out), 0, $max);
    }

    /** `notify_app_url`: http(s) only, ≤ 2048 chars, no whitespace / control / quote / angle bracket. */
    private static function sanitizeNotifyAppUrl($v): string
    {
        if (!is_string($v)) {
            return '';
        }
        $v = trim($v);
        return strlen($v) <= 2048 && preg_match('#^https?://[^\s\x00-\x1F\x7F"\'<>\\\\]+$#iD', $v) === 1 ? $v : '';
    }

    /** Plain-text product name: tags and control chars removed, trimmed, ≤ 60 chars. */
    private static function sanitizeBrandName($v): string
    {
        if (!is_string($v)) {
            return '';
        }
        // Identical rules to the UI's brandName getter (fm.js): keep both in sync.
        if (preg_match('//u', $v) !== 1) {
            return '';
        }
        $v = (string) preg_replace('/<[^>]*>/u', '', $v);
        $v = str_replace(['<', '>'], '', $v);
        $v = (string) preg_replace('/[\x00-\x1F\x7F\s\x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}]+/u', ' ', $v);
        return mb_substr(trim($v, " "), 0, 60);
    }

    /** https-only logo URL (http would be mixed content in the UI), ≤ 2048 chars, no whitespace/control chars. Same rules as fm.js brandLogoUrl. */
    private static function sanitizeLogoUrl($v): string
    {
        if (!is_string($v)) {
            return '';
        }
        $v = (string) preg_replace('/^[\s\x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}]+|[\s\x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}]+$/u', '', $v);
        if ($v === '' || strlen($v) > 2048 || preg_match('#^https://[^\s\x00-\x1F\x7F\x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}"\'<>\\\\]+$#iDu', $v) !== 1) {
            return '';
        }
        return $v;
    }

    /** Strict #RGB / #RRGGBB, else ''. */
    private static function sanitizeAccentColor($v): string
    {
        if (!is_string($v)) {
            return '';
        }
        $v = trim($v);
        return preg_match('/^#(?:[0-9a-f]{3}|[0-9a-f]{6})$/i', $v) ? $v : '';
    }

    /**
     * @param object $payload JWT payload
     * @param string $secret  FLUXFILES_SECRET (needed to decrypt BYOB credentials)
     */
    public static function decode(object $payload, #[\SensitiveParameter] string $secret = ''): Claims
    {
        // Decrypt BYOB disk credentials if present
        $byobDisks = [];
        if (isset($payload->byob_disks) && is_object($payload->byob_disks) && $secret !== '') {
            foreach ($payload->byob_disks as $diskName => $encryptedBlob) {
                $byobDisks[(string) $diskName] = CredentialEncryptor::openForDisk((string) $diskName, (string) $encryptedBlob, $secret);
            }
        }

        $c = new Claims(
            (string) ($payload->sub ?? '0'),
            (array) ($payload->perms ?? ['read']),
            (array) ($payload->disks ?? ['local']),
            (string) ($payload->prefix ?? ''),
            (int) ($payload->max_upload ?? 10),
            isset($payload->allowed_ext) ? (array) $payload->allowed_ext : null,
            (int) ($payload->max_storage ?? 0),
            (bool) ($payload->owner_only ?? false),
            $byobDisks,
            (int) ($payload->max_files ?? 0),
            isset($payload->ai_auto_tag) ? (bool) $payload->ai_auto_tag : null,
            (int) ($payload->rate_read ?? 0),
            (int) ($payload->rate_write ?? 0),
            isset($payload->variants) ? self::sanitizeVariants($payload->variants) : null
        );

        // URL-import claims (set on the instance so the constructor signature stays
        // stable for positional callers / adapters).
        $c->allowUrlImport = (bool) ($payload->allow_url_import ?? false);
        $c->maxImportMb = max(0, (int) ($payload->max_import_mb ?? 0));
        if (isset($payload->import_url_allowlist)) {
            $list = array_values(array_filter(array_map(
                static fn ($h) => strtolower(trim((string) $h)),
                (array) $payload->import_url_allowlist
            )));
            $c->importUrlAllowlist = $list === [] ? null : $list;
        }
        $c->importPath = isset($payload->import_path) ? (string) $payload->import_path : null;
        $c->importRateLimit = max(0, (int) ($payload->import_rate_limit ?? 0));
        $c->importConcurrency = max(0, (int) ($payload->import_concurrency ?? 0));

        // Media-preview claims.
        $c->mediaPreview = isset($payload->media_preview) ? (bool) $payload->media_preview : true;
        $c->previewUrlTtl = max(0, (int) ($payload->preview_url_ttl ?? 0));
        $c->maxPreviewMb = max(0, (int) ($payload->max_preview_mb ?? 0));
        $c->streamTokenTtl = max(0, (int) ($payload->stream_token_ttl ?? 0));

        // On-demand WebP claims.
        $c->webpEnabled = isset($payload->webp_enabled) ? (bool) $payload->webp_enabled : true;
        $c->webpMaxWidth = max(0, (int) ($payload->webp_max_width ?? 0));
        $c->webpDefaultQuality = max(0, (int) ($payload->webp_default_quality ?? 0));
        $c->srcsetWidths = self::sanitizeSrcsetWidths($payload->srcset_widths ?? null, $c->webpMaxWidth);
        $c->srcsetSizes = is_string($payload->srcset_sizes ?? null) ? trim((string) $payload->srcset_sizes) : '';
        $c->allowZip = isset($payload->allow_zip) ? (bool) $payload->allow_zip : true;
        $c->allowExtract = isset($payload->allow_extract) ? (bool) $payload->allow_extract : true;
        $c->zipMaxMb = max(0, (int) ($payload->zip_max_mb ?? 0));
        $c->zipMaxFiles = max(0, (int) ($payload->zip_max_files ?? 0));
        $c->allowDownload = isset($payload->allow_download) ? (bool) $payload->allow_download : true;
        // Default-on, EXCEPT under owner_only: chmod acts on whole folders, so a
        // tenant that is restricted to its own uploads gets it only by asking
        // (an explicit allow_chmod:true still wins).
        $c->allowChmod = isset($payload->allow_chmod) ? (bool) $payload->allow_chmod : !$c->ownerOnly;
        // Only accept an http(s) PTY URL — anything else (javascript:, data:, …) is
        // dropped so it can never reach an iframe src.
        $c->terminalPtyUrl = self::httpUrl($payload->terminal_pty_url ?? '');
        // PDF-tools embed URL — http(s) only (so it can never reach a non-HTTP scheme).
        $c->pdfToolsUrl = self::httpUrl($payload->pdf_tools_url ?? '');
        // About dialog + light white-label (all free, pure UI). The UI reads the same
        // claims from the token and re-applies these exact rules (see fm.js brand*).
        $c->about = isset($payload->about) ? (bool) $payload->about : true;
        $c->brandName = self::sanitizeBrandName($payload->brand_name ?? '');
        $c->brandLogoUrl = self::sanitizeLogoUrl($payload->brand_logo_url ?? '');
        $c->accentColor = self::sanitizeAccentColor($payload->accent_color ?? '');
        // Office suite embed URL (Collabora/OnlyOffice) — http(s) only.
        $c->officeUrl = self::httpUrl($payload->office_url ?? '');
        // E-signature embed URL (DocuSeal) — http(s) only.
        $c->esignUrl = self::httpUrl($payload->esign_url ?? '');
        $c->allowCodeEdit = (bool) ($payload->allow_code_edit ?? false);
        $c->allowOptimize = (bool) ($payload->allow_optimize ?? false);
        $c->allowShare = (bool) ($payload->allow_share ?? false);
        // Share landing claims. The TTL clamps to [10, 300] (0/absent → 60); the base
        // URL is http(s)-only like terminal_pty_url so it can never become a
        // javascript: link in a host UI; preview defaults on.
        $shareTtl = (int) ($payload->share_url_ttl ?? 0);
        $c->shareUrlTtl = $shareTtl > 0 ? max(10, min(300, $shareTtl)) : 60;
        $c->shareBaseUrl = self::httpUrl($payload->share_base_url ?? '');
        $c->sharePreview = isset($payload->share_preview) ? (bool) $payload->share_preview : true;
        $c->shareAnalytics = isset($payload->share_analytics) ? (bool) $payload->share_analytics : false;
        $c->shareBrand = self::sanitizeShareBrand($payload);
        $c->allowIntake = (bool) ($payload->allow_intake ?? false);
        // Intake portal link base — same http(s)-only rule as share_base_url.
        $c->intakeBaseUrl = self::httpUrl($payload->intake_base_url ?? '');
        $c->intakeBrand = self::sanitizeIntakeBrand($payload);
        $c->intakeAnalytics = isset($payload->intake_analytics) ? (bool) $payload->intake_analytics : false;
        $c->allowVersioning = (bool) ($payload->allow_versioning ?? false);
        $c->versioningMax = max(0, (int) ($payload->versioning_max ?? 0));
        $c->versioningMaxMb = max(0, (int) ($payload->versioning_max_mb ?? 0));
        $c->allowWebhooks = (bool) ($payload->allow_webhooks ?? false);
        // Only accept an http(s) webhook URL (anything else is dropped so it can never
        // be used to reach a non-HTTP scheme).
        $c->webhookUrl = self::httpUrl($payload->webhook_url ?? '');
        $whEv = $payload->webhook_events ?? null;
        if (is_array($whEv)) {
            $c->webhookEvents = array_values(array_filter(array_map(
                static fn ($e) => strtolower(trim((string) $e)),
                $whEv
            ), 'strlen'));
        } elseif (is_string($whEv) && trim($whEv) !== '') {
            $c->webhookEvents = array_values(array_filter(array_map('trim', explode(',', strtolower($whEv))), 'strlen'));
        }
        // Only the encrypted form is honoured. A plaintext `webhook_secret` is readable by
        // whoever holds the token (JWTs are signed, not encrypted), so it is never used.
        if ($secret !== '' && is_string($payload->webhook_secret_enc ?? null) && $payload->webhook_secret_enc !== '') {
            $c->webhookSecret = CredentialEncryptor::decryptSecret($payload->webhook_secret_enc, $secret);
        }
        $c->webhookSecretPlaintext = isset($payload->webhook_secret) && (string) $payload->webhook_secret !== '';
        // E-mail notices (Intake/Share). Invalid entries are dropped, never fatal.
        $c->notifyTo = self::sanitizeEmailList($payload->notify_to ?? null, 5);
        $c->notifyRecipientDomains = self::sanitizeDomainList($payload->notify_recipient_domains ?? null, 10);
        $c->notifyEvents = array_values(array_intersect(
            self::stringList($payload->notify_events ?? null),
            self::NOTIFY_EVENTS
        ));
        $nl = strtolower(trim(is_string($payload->notify_locale ?? null) ? $payload->notify_locale : ''));
        $c->notifyLocale = in_array($nl, I18n::LOCALES, true) ? $nl : '';
        $c->notifyFromName = is_string($payload->notify_from_name ?? null)
            ? MailMessage::cleanLabel($payload->notify_from_name, 80) : '';
        $c->notifyReplyTo = is_string($payload->notify_reply_to ?? null)
            ? (string) MailMessage::validAddress($payload->notify_reply_to) : '';
        $c->notifyAppUrl = self::sanitizeNotifyAppUrl($payload->notify_app_url ?? null);
        $c->notifyTimezone = NotifySupport::sanitizeZone($payload->notify_timezone ?? null);
        $c->notifyBatchWindow = isset($payload->notify_batch_window)
            ? max(60, min(3600, (int) $payload->notify_batch_window)) : 600;
        $c->notifyIncludeNames = isset($payload->notify_include_names) ? (bool) $payload->notify_include_names : true;
        $c->intakeNotifyReceipt = (bool) ($payload->intake_notify_receipt ?? false);
        $c->intakeRequestAnyRecipient = (bool) ($payload->intake_request_any_recipient ?? false);
        $c->allowAiVision = (bool) ($payload->allow_ai_vision ?? false);
        $c->allowOcr = (bool) ($payload->allow_ocr ?? false);
        $c->allowVirusScan = (bool) ($payload->allow_virus_scan ?? false);
        $c->allowBackup = (bool) ($payload->allow_backup ?? false);
        $c->allowC2pa = (bool) ($payload->allow_c2pa ?? false);
        $c->allowAuditExport = (bool) ($payload->allow_audit_export ?? false);
        $c->auditRetentionDays = max(0, (int) ($payload->audit_retention_days ?? 0));
        $c->allowDlpScan = (bool) ($payload->allow_dlp_scan ?? false);
        $c->dlpEntityTypes = isset($payload->dlp_entity_types) ? self::sanitizeDlpEntityTypes($payload->dlp_entity_types) : null;
        $c->dlpScanExtensions = self::sanitizeDlpScanExtensions($payload->dlp_scan_extensions ?? null);
        $dlpMaxScanKb = (int) ($payload->dlp_max_scan_kb ?? 0);
        $c->dlpMaxScanKb = $dlpMaxScanKb > 0 ? max(16, min(51200, $dlpMaxScanKb)) : 2048;
        $dlpMinScore = (float) ($payload->dlp_min_score ?? 0);
        $c->dlpMinScore = $dlpMinScore > 0 ? max(0.0, min(1.0, $dlpMinScore)) : 0.6;
        // Legal hold: gates PLACING/RELEASING a hold only (module management routes).
        // Enforcement of an already-placed hold (blocking delete/trash/rename/move/
        // purge) is free/core and NEVER checks this claim — see fluxfiles-private-docs: design/RETENTION-LEGAL-HOLD-DESIGN.md §2.
        $c->allowLegalHold = (bool) ($payload->allow_legal_hold ?? false);
        $c->autoOptimize = (bool) ($payload->auto_optimize ?? false);
        $c->optimizeQuality = max(0, min(95, (int) ($payload->optimize_quality ?? 0)));
        $c->optimizeKeepOriginal = (bool) ($payload->optimize_keep_original ?? false);
        $c->optimizeMaxMb = max(0, (int) ($payload->optimize_max_mb ?? 0));
        $pdfLevel = strtolower((string) ($payload->pdf_level ?? 'ebook'));
        $c->pdfLevel = in_array($pdfLevel, ['screen', 'ebook', 'printer', 'prepress', 'default'], true) ? $pdfLevel : 'ebook';
        $collision = strtolower((string) ($payload->upload_collision ?? 'rename'));
        $c->uploadCollision = in_array($collision, ['rename', 'overwrite', 'reject'], true) ? $collision : 'rename';
        $c->showHidden = (bool) ($payload->show_hidden ?? false);
        // Default TRUE (opt-out): the UI only ever renders the affordance on an
        // unlicensed, unframed server, so an absent claim can't upsell a paying tenant.
        $c->proHints = isset($payload->pro_hints) ? (bool) $payload->pro_hints : false;
        $c->dedupeUploads = (bool) ($payload->dedupe_uploads ?? false);
        $c->auditReads = (bool) ($payload->audit_reads ?? false);
        $c->stripExif = (bool) ($payload->strip_exif ?? false);
        $c->allowPresignPut = isset($payload->allow_presign_put) ? (bool) $payload->allow_presign_put : true;
        $c->allowChunkUpload = isset($payload->allow_chunk_upload) ? (bool) $payload->allow_chunk_upload : true;
        $c->mediaPosters = isset($payload->media_posters) ? (bool) $payload->media_posters : false;
        $c->retentionRules = self::sanitizeRetentionRules($payload->retention_rules ?? null);
        $c->watermark = self::sanitizeWatermark($payload);
        // A watermark OVERLAY exists solely to withhold the clean original — serving
        // it alongside (allow_download=true) would defeat the watermark entirely,
        // a contradictory/no-op state. So an overlay watermark IMPLIES preview-only:
        // force allow_download off, and list() then serves only the watermarked
        // img_base (presign of the original → 403, no clean variants/zip). The
        // burn-in editor doesn't use this claim, so it's unaffected. To sell the
        // clean file later, issue a separate token without the watermark.
        if ($c->watermark !== null) {
            $c->allowDownload = false;
        }

        // Usage-dashboard claims.
        $c->usageCacheTtl = max(0, (int) ($payload->usage_cache_ttl ?? 0));
        $c->usageWarningThreshold = max(0, min(100, (int) ($payload->usage_warning_threshold ?? 0)));
        $c->usageCriticalThreshold = max(0, min(100, (int) ($payload->usage_critical_threshold ?? 0)));
        $c->usageTopFoldersCount = max(0, (int) ($payload->usage_top_folders_count ?? 0));
        $c->usageFolderDepth = max(0, (int) ($payload->usage_folder_depth ?? 0));

        return $c;
    }

    /**
     * Strip null bytes and `..`/`.` traversal segments from a path WITHOUT
     * applying/removing the tenant prefix — the shared primitive behind
     * scopePath() and isPathInScope(). A literal dot inside a filename
     * component (e.g. "report.v2.pdf") is untouched; only whole "." / ".."
     * path segments are dropped.
     */
    private static function stripDotSegments(string $path): string
    {
        $path = str_replace(["\0", "\x00"], '', $path);
        // Flysystem's WhitespacePathNormalizer turns "\" into "/" BEFORE it pops
        // ".." segments, so a path must be split the same way here or the two
        // disagree about what it means: "a\..\..\b" looks like one opaque segment
        // to an explode('/') and sails through, then resolves to "b" one level up
        // inside Flysystem. Normalize first so every segment is actually seen.
        $path = str_replace('\\', '/', $path);
        $parts = explode('/', $path);
        $safe = [];
        foreach ($parts as $part) {
            if ($part === '..' || $part === '.') {
                continue;
            }
            if ($part !== '') {
                $safe[] = $part;
            }
        }
        return implode('/', $safe);
    }
}
