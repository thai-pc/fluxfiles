<?php

declare(strict_types=1);

namespace FluxFiles;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- JSON API exceptions: the message travels in the JSON error envelope and is never rendered as HTML

class Claims
{
    /** @var string */
    public $userId;

    /** @var array */
    public $permissions;

    /** @var array */
    public $allowedDisks;

    /** @var string */
    public $pathPrefix;

    /** @var int */
    public $maxUploadMb;

    /** @var array|null */
    public $allowedExt;

    /** @var int */
    public $maxStorageMb;

    /** @var bool When true, write/delete operations are restricted to files uploaded by this user */
    public $ownerOnly;

    /** @var array<string, array> BYOB disk configs (decrypted) — diskName => config */
    public $byobDisks = [];

    /** @var int Max number of files allowed under the prefix (0 = unlimited) */
    public $maxFiles;

    /** @var bool|null Per-tenant AI auto-tag toggle. null = inherit server default (FLUXFILES_AI_AUTO_TAG). */
    public $aiAutoTag;

    /** @var int Per-tenant read rate limit / minute. 0 = inherit server default. */
    public $rateRead;

    /** @var int Per-tenant write rate limit / minute. 0 = inherit server default. */
    public $rateWrite;

    /** @var array<string,int>|null Per-tenant image variant widths (thumb/medium/large). null = inherit defaults. */
    public $variants;

    // ── URL import (Upload from URL) — opt-in per tenant ──────────────────
    /** @var bool Enable URL import for this tenant. Default false (avoid open-proxy abuse). */
    public bool $allowUrlImport = false;
    /** @var int Max size per import, in MB (consistent with max_upload/max_storage). 0 = inherit server default (50). */
    public int $maxImportMb = 0;
    /** @var string[]|null Host glob allowlist for imports (e.g. ["*.unsplash.com"]). null = any public host. */
    public ?array $importUrlAllowlist = null;
    /** @var string|null Force imports into this path, ignoring the request path. null = use request path. */
    public ?string $importPath = null;
    /** @var int Import requests / minute. 0 = inherit default (10). */
    public int $importRateLimit = 0;
    /** @var int Max concurrent imports. 0 = inherit default (3). */
    public int $importConcurrency = 0;

    // ── Media preview (inline video/audio) ────────────────────────────────
    /** @var bool Enable inline video/audio preview for this tenant. Default true. */
    public bool $mediaPreview = true;
    /** @var int Presigned media-URL TTL (seconds) — longer than the default so a
     *           long video doesn't 403 mid-play. 0 = inherit default (7200). */
    public int $previewUrlTtl = 0;
    /** @var int Max file size (MB) eligible for inline preview; larger media shows
     *           a "too large" placeholder + download. 0 = inherit default (500). */
    public int $maxPreviewMb = 0;
    /** @var int TTL (seconds) for the per-file stream token used by gated local
     *           media. 0 = inherit default (3600). */
    public int $streamTokenTtl = 0;

    // ── On-demand WebP transform ──────────────────────────────────────────
    /** @var bool Expose the on-demand WebP endpoint (`/api/fm/img`) for images. Default true. */
    public bool $webpEnabled = true;
    /** @var int Max resize width (px) a transform request may ask for. 0 = inherit default (2000). */
    public int $webpMaxWidth = 0;
    /** @var int Default WebP quality when a request omits it. 0 = inherit default (80). */
    public int $webpDefaultQuality = 0;

    /** @var int[] Responsive `srcset` width ladder (px). Snapped to 100px and
     *            clamped to webp_max_width; list() emits these as `img_srcset`
     *            on image entries that already get an `img_base`. */
    public array $srcsetWidths = [320, 640, 768, 1024, 1366, 1920];
    /** @var string Optional `sizes` attribute, surfaced as `img_sizes` when set
     *            (empty = omit; the host can supply its own `sizes`). */
    public string $srcsetSizes = '';

    // ── Zip / extract ─────────────────────────────────────────────────────
    /** @var bool May this token download a multi-file/-folder selection as a zip
     *            (`POST /api/fm/zip`)? Default true (also requires allow_download). */
    public bool $allowZip = true;
    /** @var bool May this token extract a zip in place (`POST /api/fm/extract`)?
     *            Default true (write perm + ext/dangerous-ext policy still apply). */
    public bool $allowExtract = true;
    /** @var int Max total uncompressed size (MB) for a zip/extract. 0 = inherit (1024). */
    public int $zipMaxMb = 0;
    /** @var int Max file count for a zip/extract. 0 = inherit (10000). */
    public int $zipMaxFiles = 0;

    /** @var bool May this token get clean original download URLs? Default true. When
     *            false (preview-only / watermark), list() withholds `url`/
     *            `permanent_url`/`variants` and GET presign is denied — only the
     *            (watermarked) `img_base` remains for images. */
    public bool $allowDownload = true;

    /** @var bool May this token change Unix file permissions (chmod) on an SFTP
     *            disk? Default true (part of the SFTP file-manager toolkit). */
    public bool $allowChmod = true;

    /** @var string Optional URL of a self-hosted PTY terminal server (ttyd / gotty /
     *            wetty, or any PTY-over-WebSocket service the operator runs on their
     *            own box). When set, the UI shows a terminal entry that embeds it for
     *            a true interactive terminal (vim/top/htop). Empty (default) → no
     *            terminal entry; FluxFiles ships no shell of its own. Free feature —
     *            opt-in config, never gated by a license. Must be http(s) (rejected
     *            otherwise). */
    public string $terminalPtyUrl = '';

    /** @var string Optional URL of a self-hosted PDF-tools server (Stirling-PDF, or any
     *            web PDF toolkit the operator runs on their own box). When set, the UI
     *            shows a "PDF tools" action that embeds it (merge/split/OCR/convert/…)
     *            instead of FluxFiles building a competitor. Empty (default) → no button.
     *            Free feature — opt-in config, never gated by a license. Must be http(s). */
    public string $pdfToolsUrl = '';

    /** @var bool `about` claim — false hides the UI's About entry. Default true. */
    public bool $about = true;

    /** @var string `brand_name` claim — white-label product name shown where the UI
     *            says "FluxFiles". Plain text only (tags/control chars stripped, ≤ 60
     *            chars); the UI renders it with textContent. Empty → "FluxFiles". */
    public string $brandName = '';

    /** @var string `brand_logo_url` claim — http(s) logo replacing the header icon.
     *            Anything else (javascript:, data:, …) is dropped. Empty → default icon. */
    public string $brandLogoUrl = '';

    /** @var string `accent_color` claim — strict #RGB / #RRGGBB, applied by the UI as
     *            the `--ff-primary` custom property. Anything else is dropped. */
    public string $accentColor = '';

    /** @var string Optional URL of a self-hosted office suite (Collabora / OnlyOffice)
     *            for opening .docx/.xlsx/.pptx… An office suite opens a SPECIFIC
     *            document, so this may carry a `{url}` placeholder that the UI
     *            substitutes with the selected file's URL (the operator's page does the
     *            WOPI/editor wiring). Empty (default) → no "Open in Office" action.
     *            Free feature — opt-in config, never gated by a license. Must be http(s). */
    public string $officeUrl = '';

    /** @var string Optional URL of a self-hosted e-signature service (DocuSeal, or any
     *            web e-sign tool) for signing PDFs/documents. May carry a `{url}`
     *            placeholder that the UI substitutes with the selected file's URL — the
     *            operator's page builds the signing request. Empty (default) → no "Sign"
     *            action. Free feature — opt-in config, never gated by a license. http(s). */
    public string $esignUrl = '';

    /** @var bool May this token edit a file's text content via /api/fm/content?
     *            Default FALSE — editing config/executable files (wp-config.php,
     *            .env, nginx.conf, deploy.sh) is powerful, so it's opt-in. */
    public bool $allowCodeEdit = false;

    /** @var bool May this token use the free/core Optimization endpoint (/api/fm/optimize)?
     *            Default FALSE — opt-in. Not a paid module: no licence or package gate. */
    public bool $allowOptimize = false;

    /** @var bool Paid module claims (3-layer gate — code installed + licensed + this
     *            claim). All default FALSE (opt-in). See ModuleRegistry. */
    public bool $allowShare = false;       // Branded Share links (fluxfiles/share)
    public bool $allowIntake = false;      // Intake / upload portals (fluxfiles/intake)
    public bool $allowVersioning = false;  // File version history (fluxfiles/versioning)
    public bool $allowWebhooks = false;    // Signed HTTP events on file changes (fluxfiles/webhooks)
    public bool $allowAiVision = false;    // AI Vision: bg-removal/upscale/smart-crop (fluxfiles/ai)
    public bool $allowOcr = false;         // OCR / document text extraction (fluxfiles/ocr)
    public bool $allowVirusScan = false;   // Virus/malware scan on upload (fluxfiles/virus)
    public bool $allowBackup = false;      // Backup Bridge: SFTP↔S3 sync (fluxfiles/backup)
    public bool $allowC2pa = false;        // C2PA content provenance (fluxfiles/c2pa)
    public bool $allowAuditExport = false; // Audit log export/purge (fluxfiles/audit-export)
    public bool $allowDlpScan = false;     // DLP/PII detection on write (fluxfiles/dlp)
    public bool $allowLegalHold = false;   // Legal hold / retention — place/release only (fluxfiles/legal-hold)

    // ── DLP / PII detection-on-write (Enterprise bundle) ──────────────────
    // See fluxfiles-private-docs: design/DLP-PII-REDACTION-DESIGN.md. Mirrors allow_virus_scan's shape: a
    // 3-layer-gated module + a fail-closed FileManager hook. The eligibility
    // pre-filter (extension + size cap) below is checked in CORE, before the
    // module is ever invoked, so an engine outage never blocks a non-text upload.
    /** @var string[]|null Allowlist of Presidio entity-type names that trigger a
     *            block (e.g. ["US_SSN","CREDIT_CARD"]). null/empty = the DLP
     *            module's curated PII default set (DlpModule::DEFAULT_ENTITIES,
     *            language-narrowed; not Presidio's full set; reversed in dlp 1.1.0).
     *            Sanitized: uppercased/trimmed, must match
     *            `^[A-Z_]+$`, else dropped. */
    public ?array $dlpEntityTypes = null;
    /** @var string[] v1 scan-eligibility allowlist — extensions outside this list
     *            are skipped, not blocked, even with allow_dlp_scan on. Lowercase,
     *            no dot, alnum only. Defaults to a built-in text-bearing list when
     *            the claim is absent/empty. */
    public array $dlpScanExtensions = [];
    /** @var int Per-file cap (KB) on bytes read and sent to the engine. A file over
     *            this cap is skipped, not blocked. Clamped [16, 51200]. 0/absent
     *            → default 2048 (2 MB). */
    public int $dlpMaxScanKb = 2048;
    /** @var float Minimum Presidio confidence score (0–1) an entity match must
     *            reach to count as "detected". Clamped [0, 1]. 0/absent → default
     *            0.6 (same "0 means unset, use default" convention as versioningMax). */
    public float $dlpMinScore = 0.6;

    /** Built-in text-bearing extension allowlist used when `dlp_scan_extensions`
     *  is absent/empty (§3 of the design doc). */
    public const DLP_DEFAULT_SCAN_EXTENSIONS = [
        'txt', 'csv', 'tsv', 'json', 'ndjson', 'log', 'md', 'yaml', 'yml', 'xml', 'html', 'htm', 'sql',
    ];

    /** @var int Days of audit history a purge call should keep, resolved server-side
     *           by the /api/fm/audit/purge route when the request body omits `before`.
     *           0 = no default cutoff (the route requires an explicit `before` then). */
    public int $auditRetentionDays = 0;

    // ── Share landing page (read at create time, baked into the share record) ──
    /** @var int TTL (seconds) of the presigned S3/R2 URL a share download redirects
     *           to. Clamped to [10, 300]; bounds the "a handed-out presigned URL
     *           stays fetchable" window (on S3/R2 the cap counts grants, not GETs). */
    public int $shareUrlTtl = 60;
    /** @var string Public base the create response builds the recipient link from
     *            (e.g. https://files.acme.com/public/share.html). http(s) only —
     *            anything else is dropped so it can never become a javascript: link.
     *            Empty (default) → the request origin + /public/share.html. */
    public string $shareBaseUrl = '';
    /** @var bool May the landing page render an inline preview (images via
     *            /api/fm/img, PDFs on uncapped shares)? false = download-only. */
    public bool $sharePreview = true;
    /** @var bool Log a per-event view/download/unlock_fail record (timestamp + IP +
     *            user-agent) for a share, alongside the existing aggregate counters.
     *            Off by default — persists visitor IPs (privacy/compliance footprint).
     *            Baked into the share record at create time, like sharePreview. */
    public bool $shareAnalytics = false;
    /** @var array{name:string,logo_url:string,color:string,link_url:string}|null
     *            Sanitized Share brand config (null = no branding). Baked into
     *            the share record at create time (ShareModule::createShare) —
     *            a public request has no claims to read live. */
    public ?array $shareBrand = null;

    /** @var string Public base the intake create response builds the portal link from
     *            (e.g. https://files.acme.com/public/intake.html). http(s) only —
     *            anything else is dropped so it can never become a javascript: link.
     *            Empty (default) → the request origin + /public/intake.html.
     *            Mirrors shareBaseUrl. */
    public string $intakeBaseUrl = '';

    /** @var array{name:string,logo_url:string,color:string,link_url:string}|null
     *            Sanitized Intake brand config (null = no branding). Baked into
     *            the portal record at create time (IntakeModule::createPortal) —
     *            a public request has no claims to read live. Mirrors shareBrand. */
    public ?array $intakeBrand = null;

    /** @var bool Log a per-event received/rejected record (timestamp + IP +
     *            user-agent + filename + rejection reason) for a portal,
     *            alongside the existing aggregate `received`/`rejected`
     *            counters. Off by default — persists visitor IPs (privacy/
     *            compliance footprint). Baked into the portal record at create
     *            time, like intakeBrand. */
    public bool $intakeAnalytics = false;

    /** @var int Max prior versions to keep per file (Versioning module). 0 = inherit
     *            the module default (10). Oldest beyond this are pruned on each snapshot. */
    public int $versioningMax = 0;
    /** @var int Skip versioning a file larger than this many MB (0 = module default, 25).
     *            Avoids snapshotting huge videos on every overwrite. */
    public int $versioningMaxMb = 0;

    /** @var string Webhook endpoint URL (Webhooks module) — signed HTTP POST fired on
     *            file events. '' = no webhook. http(s) only (validated on decode). */
    public string $webhookUrl = '';
    /** @var string[] Event filter — only these events fire the webhook. [] = all events. */
    public array $webhookEvents = [];
    /** @var string Secret used to HMAC-sign the webhook payload (X-FluxFiles-Signature).
     *            Decrypted at runtime from the `webhook_secret_enc` claim; server-side only,
     *            never serialized back to a client. '' = the derived key (see CONFIG.md). */
    public string $webhookSecret = '';
    /** @var bool The token carried a PLAINTEXT `webhook_secret` claim. A JWT is signed, not
     *            encrypted, so that key is readable by the token holder: it is ignored (never
     *            used to sign) and the Webhooks module refuses to dispatch (fail closed). */
    public bool $webhookSecretPlaintext = false;

    /** E-mail notice events (Intake + Share modules), one vocabulary shared with Webhooks. */
    public const NOTIFY_EVENTS = [
        'intake_received', 'intake_full', 'intake_expiring', 'intake_receipt',
        'share_first_download', 'share_exhausted', 'share_expiring', 'share_expired',
        // Intake document requests (fluxfiles-private-docs: design/INTAKE-DOCUMENT-REQUESTS-DESIGN.md).
        'intake_request', 'intake_reminder', 'intake_overdue', 'intake_complete',
    ];

    /** @var string[] Recipients the operator vouches for (≤ 5, validated, lower-cased).
     *            [] = e-mail notices off. Read only at portal/share create and baked
     *            into the record's sealed `notify` block; never forwarded to a link token. */
    public array $notifyTo = [];
    /** @var string[] Domains whose addresses the create body may add as extra recipients (≤ 10). */
    public array $notifyRecipientDomains = [];
    /** @var string[] Filter over NOTIFY_EVENTS. [] = all. */
    public array $notifyEvents = [];
    /** @var string One of the 16 locales, or '' (the create body's locale, else en). */
    public string $notifyLocale = '';
    /** @var string Display name on notices (≤ 80 chars). The address is FLUXFILES_MAIL_FROM. */
    public string $notifyFromName = '';
    /** @var string Reply-To on submitter receipts, so a sender can reply to the operator. */
    public string $notifyReplyTo = '';
    /** @var string Optional http(s) "open in your file manager" link; `{path}` is replaced. Rendered, never fetched. */
    public string $notifyAppUrl = '';
    /** @var string Zone notice times are written in (IANA name or +HH:MM); '' = FLUXFILES_NOTIFY_TIMEZONE, else UTC. */
    public string $notifyTimezone = '';
    /** @var int Quiet period (s) before an intake digest is sent, 60–3600. */
    public int $notifyBatchWindow = 600;
    /** @var bool Filenames in owner notices (false = counts and sizes only). */
    public bool $notifyIncludeNames = true;
    /** @var bool Offer "e-mail me a receipt" on the portal page and send `intake_receipt`. */
    public bool $intakeNotifyReceipt = false;
    /** @var bool A document request may e-mail ANY client address the operator types at create
     *  (otherwise only addresses passing notify_to / notify_recipient_domains). Default off. */
    public bool $intakeRequestAnyRecipient = false;

    /** @var bool Auto-optimize images on upload (recompress to WebP in the pipeline)?
     *            Default FALSE. Like allow_optimize, only effective when the module
     *            is installed + licensed (the core wires the upload hook then). */
    public bool $autoOptimize = false;
    /** @var int WebP quality for optimization (40–95). 0 = inherit default (82). */
    public int $optimizeQuality = 0;
    /** @var bool Keep the original file when optimizing via /api/fm/optimize (the
     *            request body can still override). Default FALSE (replace in place). */
    public bool $optimizeKeepOriginal = false;
    /** @var int Skip optimizing a file larger than this many MB (0 = no limit). */
    public int $optimizeMaxMb = 0;
    /** @var string Ghostscript preset for PDF optimization:
     *            screen|ebook|printer|prepress|default. Default 'ebook'. */
    public string $pdfLevel = 'ebook';

    /** @var string How an upload whose NAME collides with an existing different file
     *            (content dedup is separate, by hash) is handled:
     *              'rename'    — keep both; write `<name>-1.<ext>`, `-2`… (default, like
     *                            Google Drive / Dropbox / WordPress).
     *              'overwrite' — replace the existing file in place.
     *              'reject'    — refuse with 409 so the host can prompt the user.
     *            Invalid values fall back to 'rename'. */
    public string $uploadCollision = 'rename';

    /** @var bool Show dotfiles (names starting with '.', e.g. .env / .gitignore) in
     *            listings AND search? Default FALSE — dotfiles are hidden, matching
     *            Finder / cPanel / Nextcloud (a `.env` must not surface in search). */
    public bool $showHidden = false;

    /** @var bool Show the locked "Pro" affordance for a paid module this token may not
     *            use? **UI-only — no endpoint behaviour depends on it.** Opt-in (default
     *            FALSE since core 1.8.2): the affordance renders only on an *unlicensed*
     *            server viewed *unframed* (the standalone/Docker evaluation) AND when the
     *            token sets this TRUE, so it can never put an upsell inside a paying
     *            operator's product. */
    public bool $proHints = false;

    /** @var bool Block re-uploading identical CONTENT (SHA-256 dedup)? Default FALSE
     *            — like Finder / Google Drive / Dropbox, an identical upload is kept
     *            as a copy (via the upload_collision policy), not refused. Set TRUE to
     *            save storage by refusing byte-for-byte duplicates. */
    public bool $dedupeUploads = false;

    /** @var bool Also audit READS of a file's bytes (`content_read` for the code
     *            editor's GET /content, `stream_read` for the first request of a
     *            gated-local/SFTP /stream). Default FALSE: a busy gallery/player
     *            would otherwise dominate the log. Writes, zip downloads, presigns
     *            and denied attempts are always audited regardless. */
    public bool $auditReads = false;

    /** @var bool Strip embedded metadata (EXIF incl. GPS position, XMP, IPTC, PNG
     *            text chunks) from JPEG/PNG/WebP uploads, losslessly, keeping only
     *            the Orientation tag. Default FALSE. See ExifStripper. */
    public bool $stripExif = false;

    /** @var bool May this token mint a presigned PUT? Default TRUE (back-compat).
     *            A PUT URL can't bind the body size, so its `size` is advisory;
     *            set FALSE to leave clients only the size-enforcing POST policy. */
    public bool $allowPresignPut = true;

    /** @var bool May this token use the chunked (S3 multipart) upload routes? Default
     *            TRUE (back-compat). A part's presigned PUT cannot bind its size, so a
     *            client can park bytes in an unfinished upload that quota never sees;
     *            set FALSE where that matters (or add a bucket lifecycle rule). */
    public bool $allowChunkUpload = true;

    /** @var bool Render a poster thumbnail (page 1 / a frame at 1s) for uploaded
     *            PDFs and videos when Ghostscript / ffmpeg are installed. Default
     *            FALSE (opt-in): it runs two large parsers on every uploaded
     *            PDF/video from whoever can upload. See MediaPoster. */
    public bool $mediaPosters = false;

    /** @var array<int,array{path:string,days:int,action:string}> Retention rules:
     *            files under `path` (relative to the tenant root, '' = everything)
     *            not modified for `days` days are moved to trash (`trash`) or
     *            permanently deleted (`delete`) by POST /api/fm/retention/run.
     *            Legal holds always win. Sanitized by sanitizeRetentionRules(). */
    public array $retentionRules = [];

    /** @var array<string,mixed>|null Assembled, sanitized watermark config (null = off).
     *            Keys: enabled, type, text, logo_path, position, opacity, font_size.
     *            Applied on the fly by the /api/fm/img endpoint; the source is untouched. */
    public ?array $watermark = null;

    // ── Usage dashboard (/api/fm/usage) ───────────────────────────────────
    /** @var int Usage-summary cache TTL (seconds). 0 = inherit default (900). */
    public int $usageCacheTtl = 0;
    /** @var int Percent at which quota status becomes "warning". 0 = inherit (70). */
    public int $usageWarningThreshold = 0;
    /** @var int Percent at which quota status becomes "critical". 0 = inherit (90). */
    public int $usageCriticalThreshold = 0;
    /** @var int Number of largest folders to return. 0 = inherit (10). */
    public int $usageTopFoldersCount = 0;
    /** @var int Folder grouping depth for the breakdown. 0 = inherit (1). */
    public int $usageFolderDepth = 0;

    public function __construct(
        string $userId,
        array $permissions,
        array $allowedDisks,
        string $pathPrefix,
        int $maxUploadMb,
        ?array $allowedExt,
        int $maxStorageMb,
        bool $ownerOnly = false,
        array $byobDisks = [],
        int $maxFiles = 0,
        ?bool $aiAutoTag = null,
        int $rateRead = 0,
        int $rateWrite = 0,
        ?array $variants = null
    ) {
        $this->userId = $userId;
        $this->permissions = $permissions;
        $this->allowedDisks = $allowedDisks;
        self::assertSafePrefix($pathPrefix);
        $this->pathPrefix = $pathPrefix;
        $this->maxUploadMb = $maxUploadMb;
        $this->allowedExt = $allowedExt;
        $this->maxStorageMb = $maxStorageMb;
        $this->ownerOnly = $ownerOnly;
        $this->byobDisks = $byobDisks;
        $this->maxFiles = $maxFiles;
        $this->aiAutoTag = $aiAutoTag;
        $this->rateRead = max(0, $rateRead);
        $this->rateWrite = max(0, $rateWrite);
        $this->variants = $variants;
    }

    /**
     * Sanitize a per-tenant `variants` claim: keep only the known size names with
     * sane positive widths. Returns null when nothing usable remains (= inherit).
     *
     * @return array<string,int>|null
     */
    public static function sanitizeVariants($raw): ?array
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
    public static function sanitizeWatermark(object $payload): ?array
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
        $logo = ClaimSanitizer::httpUrl($rawLogo);
        $color = trim((string) $rawColor);
        $color = preg_match('/^#([0-9a-f]{3}|[0-9a-f]{6})$/i', $color) ? $color : '';
        $link = ClaimSanitizer::httpUrl($rawLink);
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
    public static function sanitizeShareBrand(object $payload): ?array
    {
        return self::sanitizeBrandFields($payload, 'share_brand');
    }

    /**
     * Assemble the per-tenant Intake "brand" config from `intake_brand_*` claims.
     * See sanitizeBrandFields() — identical shape to sanitizeShareBrand().
     *
     * @return array{name:string,logo_url:string,color:string,link_url:string}|null
     */
    public static function sanitizeIntakeBrand(object $payload): ?array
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
    public static function sanitizeSrcsetWidths($raw, int $webpMaxWidth): array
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
    public static function sanitizeDlpEntityTypes($raw): ?array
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
    public static function sanitizeRetentionRules($raw): array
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
    public static function sanitizeDlpScanExtensions($raw): array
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
    public static function sanitizeEmailList($raw, int $max): array
    {
        $out = [];
        foreach (self::stringList($raw) as $v) {
            $ok = Mail\MailMessage::validAddress($v);
            if ($ok !== null) {
                $out[$ok] = true;
            }
        }
        return array_slice(array_keys($out), 0, $max);
    }

    /** `notify_recipient_domains`: `^[a-z0-9.-]+$` with a dot, at most $max. @return list<string> */
    public static function sanitizeDomainList($raw, int $max): array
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
    public static function sanitizeNotifyAppUrl($v): string
    {
        if (!is_string($v)) {
            return '';
        }
        $v = trim($v);
        return strlen($v) <= 2048 && preg_match('#^https?://[^\s\x00-\x1F\x7F"\'<>\\\\]+$#iD', $v) === 1 ? $v : '';
    }

    /** Plain-text product name: tags and control chars removed, trimmed, ≤ 60 chars. */
    public static function sanitizeBrandName($v): string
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
    public static function sanitizeLogoUrl($v): string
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
    public static function sanitizeAccentColor($v): string
    {
        if (!is_string($v)) {
            return '';
        }
        $v = trim($v);
        return preg_match('/^#(?:[0-9a-f]{3}|[0-9a-f]{6})$/i', $v) ? $v : '';
    }

    /**
     * Decode a verified JWT payload. Table-driven: each claim present in the payload is
     * looked up in ClaimRegistry and run through its row's sanitizer; an absent (or null)
     * claim keeps the row's default. Three rules cross claims and stay here: R1
     * `allow_chmod` absent defaults to `!owner_only`, R2 `srcset_widths` is clamped to
     * `webp_max_width`, R3 a watermark forces `allow_download` off.
     * tests/unit/test-claims-golden.php pins the result to the frozen pre-registry decoder.
     *
     * @param object $payload JWT payload
     * @param string $secret  FLUXFILES_SECRET (needed to decrypt BYOB credentials)
     */
    public static function fromJwtPayload(object $payload, #[\SensitiveParameter] string $secret = ''): self
    {
        // Constructor arguments (sub .. variants). BYOB credentials are decrypted before
        // anything else is read, as they always were.
        $args = [];
        $byob = $payload->byob_disks ?? null;
        $args[8] = $byob === null ? [] : self::decodeClaim('byob_disks', ClaimRegistry::raw('byob_disks'), $byob, $payload, $secret);
        foreach (ClaimRegistry::CTOR_CLAIMS as $name => $pos) {
            if ($pos === 8) {
                continue;
            }
            $r = ClaimRegistry::raw($name);
            $v = $payload->{$name} ?? null;
            $args[$pos] = $v === null ? $r[2] : self::decodeClaim($name, $r, $v, $payload, $secret);
        }
        ksort($args);
        $c = new self(...$args);

        // Everything else: walk the payload, not the table (a token carries ~15 of the ~120
        // claims), then decode in table order (which claim throws first on a hostile token is
        // part of the contract). An absent or null claim keeps its declared default;
        // ABSENT_ASSIGNED lists the one whose row default differs. Unknown names are not in
        // the table.
        $todo = [];
        foreach ($payload as $name => $v) {
            $pos = ClaimRegistry::position((string) $name);
            if ($v !== null && $pos !== null && !isset(ClaimRegistry::CTOR_CLAIMS[$name])) {
                $todo[$pos] = [(string) $name, $v];
            }
        }
        ksort($todo);
        $done = null;
        foreach ($todo as [$name, $v]) {
            $r = ClaimRegistry::raw($name);
            $prop = $r[0];
            if ($r[1] === 'group') {
                if (isset($done[$prop])) {
                    continue; // assembled once, from whichever of its claims came first
                }
                $done[$prop] = true;
            }
            if ($name === 'srcset_widths') {
                continue; // R2, below
            }
            $c->{$prop} = self::decodeClaim($name, $r, $v, $payload, $secret);
        }
        foreach (ClaimRegistry::ABSENT_ASSIGNED as $name) {
            if (!isset($payload->{$name})) {
                $c->{ClaimRegistry::raw($name)[0]} = ClaimRegistry::raw($name)[2];
            }
        }

        // R1: default-on, EXCEPT under owner_only: chmod acts on whole folders, so a
        // tenant that is restricted to its own uploads gets it only by asking
        // (an explicit allow_chmod:true still wins).
        if (!isset($payload->allow_chmod)) {
            $c->allowChmod = !$c->ownerOnly;
        }
        // R2: the srcset ladder is clamped to webp_max_width.
        $c->srcsetWidths = self::sanitizeSrcsetWidths($payload->srcset_widths ?? null, $c->webpMaxWidth);
        // R3: a watermark OVERLAY exists solely to withhold the clean original — serving
        // it alongside (allow_download=true) would defeat the watermark entirely,
        // a contradictory/no-op state. So an overlay watermark IMPLIES preview-only:
        // force allow_download off, and list() then serves only the watermarked
        // img_base (presign of the original → 403, no clean variants/zip). The
        // burn-in editor doesn't use this claim, so it's unaffected. To sell the
        // clean file later, issue a separate token without the watermark.
        if ($c->watermark !== null) {
            $c->allowDownload = false;
        }

        return $c;
    }

    /**
     * Run one present claim through its row's sanitizer (an id from ClaimRegistry::SANITIZERS,
     * optionally with arguments: `[id, ...args]`).
     *
     * @param array<int,mixed> $r the claim's ClaimRegistry row
     * @param mixed            $v the claim's value, never null
     * @return mixed
     */
    private static function decodeClaim(string $name, array $r, $v, object $payload, string $secret)
    {
        $spec = $r[3];
        $id = is_array($spec) ? $spec[0] : $spec;
        switch ($id) {
            case 'bool':
            case 'bool_or_null':
                return (bool) $v;
            case 'int':
                return (int) $v;
            case 'uint':
                return max(0, (int) $v);
            case 'string':
            case 'string_or_null':
            case 'custom:prefix':
                return (string) $v;
            case 'array_cast':
                return (array) $v;
            case 'string_trim':
                return is_string($v) ? trim($v) : '';
            case 'clamp':
                return max($spec[1], min($spec[2], (int) $v));
            case 'clamp_or':
                $n = $r[1] === 'float' ? (float) $v : (int) $v;
                return $n > 0 ? max($spec[1], min($spec[2], $n)) : $spec[3];
            case 'enum':
                $x = strtolower((string) $v);
                return in_array($x, $spec[1], true) ? $x : $spec[2];
            case 'enum_list':
                return array_values(array_intersect(self::stringList($v), constant(self::class . '::' . $spec[1])));
            case 'http_url':
                return ClaimSanitizer::httpUrl($v);
            case 'hex_color':
                return self::sanitizeAccentColor($v);
            case 'locale':
                $nl = strtolower(trim(is_string($v) ? $v : ''));
                return in_array($nl, I18n::LOCALES, true) ? $nl : '';
            case 'zone':
                return NotifySupport::sanitizeZone($v);
            case 'email_list':
                return self::sanitizeEmailList($v, $spec[1]);
            case 'domain_list':
                return self::sanitizeDomainList($v, $spec[1]);
            case 'custom:variants':
                return self::sanitizeVariants($v);
            case 'custom:import_allowlist':
                $list = array_values(array_filter(array_map(
                    static fn ($h) => strtolower(trim((string) $h)),
                    (array) $v
                )));
                return $list === [] ? null : $list;
            case 'custom:brand_name':
                return self::sanitizeBrandName($v);
            case 'custom:logo_url':
                return self::sanitizeLogoUrl($v);
            case 'custom:label':
                return is_string($v) ? Mail\MailMessage::cleanLabel($v, $spec[1]) : '';
            case 'custom:email':
                return is_string($v) ? (string) Mail\MailMessage::validAddress($v) : '';
            case 'custom:notify_app_url':
                return self::sanitizeNotifyAppUrl($v);
            case 'custom:webhook_events':
                if (is_array($v)) {
                    return array_values(array_filter(array_map(
                        static fn ($ev) => strtolower(trim((string) $ev)),
                        $v
                    ), 'strlen'));
                }
                if (is_string($v) && trim($v) !== '') {
                    return array_values(array_filter(array_map('trim', explode(',', strtolower($v))), 'strlen'));
                }
                return $r[2];
            case 'custom:dlp_entity_types':
                return self::sanitizeDlpEntityTypes($v);
            case 'custom:dlp_scan_extensions':
                return self::sanitizeDlpScanExtensions($v);
            case 'custom:retention_rules':
                return self::sanitizeRetentionRules($v);
            case 'group:byob':
                $disks = [];
                if (is_object($v) && $secret !== '') {
                    foreach ($v as $diskName => $encryptedBlob) {
                        $disks[(string) $diskName] = CredentialEncryptor::openForDisk((string) $diskName, (string) $encryptedBlob, $secret);
                    }
                }
                return $disks;
            case 'group:watermark':
                return self::sanitizeWatermark($payload);
            case 'group:share_brand':
                return self::sanitizeShareBrand($payload);
            case 'group:intake_brand':
                return self::sanitizeIntakeBrand($payload);
            case 'group:webhook_secret':
                if ($name === 'webhook_secret') {
                    return (string) $v !== ''; // only "was a plaintext secret sent"
                }
                // Only the encrypted form is honoured. A plaintext `webhook_secret` is readable by
                // whoever holds the token (JWTs are signed, not encrypted), so it is never used.
                return $secret !== '' && is_string($v) && $v !== '' ? CredentialEncryptor::decryptSecret($v, $secret) : $r[2];
            case 'custom:srcset':
                return null; // R2: fromJwtPayload() applies it after the loop
        }
        throw new \LogicException("Claim '{$name}' uses unknown sanitizer '{$id}'");
    }

    /**
     * Is this a previewable media file (video/audio)? Mirrors the frontend
     * `isPreviewable()` extension list. Used to grant media files a longer
     * presigned-URL TTL so playback doesn't expire mid-stream.
     */
    public static function isMediaPath(string $path): bool
    {
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        return in_array($ext, ['mp4', 'webm', 'mov', 'mp3', 'wav', 'ogg', 'flac', 'aac'], true);
    }

    /**
     * Check if a disk is a BYOB (user-provided) disk.
     */
    public function isByobDisk(string $disk): bool
    {
        return isset($this->byobDisks[$disk]);
    }

    /**
     * Get the decrypted config for a BYOB disk.
     */
    public function getByobConfig(string $disk): ?array
    {
        return $this->byobDisks[$disk] ?? null;
    }

    public function hasPerm(string $perm): bool
    {
        return in_array($perm, $this->permissions, true);
    }

    public function hasDisk(string $disk): bool
    {
        return in_array($disk, $this->allowedDisks, true);
    }

    /**
     * Throwing twin of hasPerm(): one place that owns the 403 + error_code, so
     * callers (core routes, services, and the Laravel/WordPress proxies) stop
     * hand-writing codeless or differently-coded 403s.
     *
     * @throws ApiException 403 `permission_denied`
     */
    public function requirePerm(string $perm): void
    {
        if (!$this->hasPerm($perm)) {
            throw new ApiException("Permission denied: {$perm}", 403, 'permission_denied');
        }
    }

    /**
     * Throwing twin of hasDisk() — see requirePerm().
     *
     * @throws ApiException 403 `disk_denied`
     */
    public function requireDisk(string $disk): void
    {
        if (!$this->hasDisk($disk)) {
            throw new ApiException("Access denied to disk: {$disk}", 403, 'disk_denied');
        }
    }

    /**
     * Generic check for a named `allow_*` feature claim — used by ModuleRegistry to
     * gate a paid module by its declared claim without hard-coding the property.
     * Answers for every boolean `allow_*` row of ClaimRegistry; any other name (a
     * non-gate, an unknown claim) is denied (fail-closed). Note `allow_presign_put`,
     * `allow_chunk_upload`, `allow_zip`, `allow_extract`, `allow_download` and
     * `allow_chmod` are default-ON gates: an absent claim answers true.
     */
    public function isAllowed(string $claim): bool
    {
        $prop = ClaimRegistry::gateProperty($claim);
        return $prop !== null && $this->{$prop};
    }

    /**
     * A claim's decoded value by its raw JWT name (e.g. `share_url_ttl`), read through
     * ClaimRegistry. A grouped claim (`watermark_text`, `share_brand_name`, …) returns the
     * whole assembled property it feeds; `webhook_secret` is the "a plaintext secret was
     * sent" flag. A null result always means "set, and unrestricted/unset" (`allowed_ext`,
     * `variants`, …), never "no such claim".
     *
     * Never exposes secrets: the sealed claims in ClaimRegistry::SECRET_CLAIMS (decrypted BYOB
     * credentials, the webhook HMAC secret) are refused; read them through their dedicated
     * accessors (getByobConfig(), the webhook dispatcher).
     *
     * @return mixed
     * @throws \InvalidArgumentException for an unknown claim name or a secret claim
     */
    public function value(string $name)
    {
        $prop = ClaimRegistry::property($name);
        if ($prop === null) {
            throw new \InvalidArgumentException("Unknown claim '{$name}'");
        }
        if (in_array($name, ClaimRegistry::SECRET_CLAIMS, true)) {
            throw new \InvalidArgumentException("Claim '{$name}' holds a secret and cannot be read through value()");
        }
        return $this->{$prop};
    }

    /**
     * The `prefix` claim is the tenant's sandbox, so it must name a real folder.
     * A `.`/`..` segment, a backslash or a NUL is resolved by Flysystem when it
     * builds a key ("users/.." is the disk root), so a host that builds the prefix
     * from user text ("users/{$name}" with a name of "..") would hand that user
     * another tenant's tree, or the whole disk. Refuse such a token outright.
     * Empty segments (a leading/trailing or doubled "/") stay allowed: they are
     * dropped when the prefix is trimmed and cannot climb out.
     */
    private static function assertSafePrefix(string $prefix): void
    {
        if ($prefix === '') {
            return;
        }
        if (strpbrk($prefix, "\\\0") !== false) {
            throw new ApiException('Invalid or expired token', 401, 'token_invalid');
        }
        foreach (explode('/', $prefix) as $segment) {
            if ($segment === '.' || $segment === '..') {
                throw new ApiException('Invalid or expired token', 401, 'token_invalid');
            }
        }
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

    /**
     * Canonicalize a storage key: strip traversal segments, no prefix logic.
     * Callers that already hold a full (already-prefixed) key — e.g. the
     * metadata and chunk-upload endpoints in index.php — MUST run it through
     * this before building any filesystem/metadata path from it, and use the
     * RETURNED value downstream (not the original). Idempotent and safe on
     * keys that never had a traversal segment to begin with.
     */
    public function normalizeKey(string $path): string
    {
        return trim(self::stripDotSegments($path), '/');
    }

    /**
     * Check if a path is within the user's allowed scope (pathPrefix).
     *
     * Unlike scopePath() (which silently strips "."/".." for a fresh
     * client-relative path about to be re-prefixed), this method REJECTS
     * outright the moment any raw "."/".." segment is present — this is the
     * gate callers use to decide whether an already-absolute/already-scoped
     * key is safe to build a filesystem/metadata path from. A raw-string
     * prefix match alone is not enough: "user_1/../user_2/x" literally
     * starts with "user_1/" without ever resolving to user_2, but a
     * downstream normalizer (Flysystem's own path resolver, e.g.) DOES pop
     * segments on ".." and can land outside the prefix entirely. Failing
     * closed here — rather than normalizing and re-checking whether the
     * stripped form still looks in-scope — avoids that whole class of
     * "looks safe after my normalization, but a different downstream
     * resolver disagrees" mismatch.
     */
    public function isPathInScope(string $path): bool
    {
        $path = trim(str_replace(["\0", "\x00"], '', $path), '/');
        if ($path !== self::stripDotSegments($path)) {
            return false;
        }
        $prefix = trim($this->pathPrefix, '/');
        if ($prefix === '') {
            return true;
        }
        return $path === $prefix || strpos($path, $prefix . '/') === 0;
    }

    /**
     * Apply path prefix and normalize (remove .. and .).
     */
    public function scopePath(string $path): string
    {
        $relative = self::stripDotSegments($path);
        $prefix = trim($this->pathPrefix, '/');
        if ($prefix !== '') {
            // Idempotent prefixing — see FileManager::scopedPath(). A path already
            // inside the prefix is returned unchanged (`..`/`.` stripped above), and
            // the "/" boundary keeps prefix confusion (user_1 vs user_10) out.
            if ($relative === $prefix || strpos($relative, $prefix . '/') === 0) {
                return $relative;
            }
            // Fail closed on a cross-tenant path that targets a sibling under the
            // prefix's parent (e.g. prefix "users/42" + path "users/99/…").
            $parent = (strpos($prefix, '/') !== false) ? substr($prefix, 0, strrpos($prefix, '/')) : '';
            if ($parent !== '' && strpos($relative, $parent . '/') === 0) {
                throw new ApiException('Access denied to path', 403, 'path_denied');
            }
            return $relative === '' ? $prefix : $prefix . '/' . $relative;
        }
        return $relative;
    }

    /**
     * Inverse of scopePath: strip the tenant prefix from an absolute storage key
     * so the client sees paths relative to ITS root (the prefix is an internal
     * sandbox detail and must stay invisible — the prefix IS the tenant's root).
     *
     * Idempotent: a key that is already relative (not under the prefix) is
     * returned unchanged. The prefix root itself maps to '' (the relative root).
     * URLs are NOT run through this — they must keep the real storage path.
     */
    public function unscopePath(string $key): string
    {
        $prefix = trim($this->pathPrefix, '/');
        if ($prefix === '') {
            return ltrim($key, '/');
        }
        $key = ltrim(str_replace(["\0", "\x00"], '', $key), '/');
        if ($key === $prefix) {
            return '';
        }
        if (strpos($key, $prefix . '/') === 0) {
            return substr($key, strlen($prefix) + 1);
        }
        // Already relative (or outside the prefix — shouldn't happen for scoped
        // storage ops): leave as-is rather than corrupt it.
        return $key;
    }
}
