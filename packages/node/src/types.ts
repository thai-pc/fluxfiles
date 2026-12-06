/** A FluxFiles permission. `audit` gates reading the activity log. */
export type FluxPermission = 'read' | 'write' | 'delete' | 'audit';

/**
 * A BYOB (Bring Your Own Bucket) disk config. Encrypted into the JWT and
 * decrypted only at runtime by the FluxFiles server. Only S3-compatible
 * storage is allowed — the server rejects the `local` driver.
 */
export interface ByobS3DiskConfig {
  driver: 's3';
  key: string;
  secret: string;
  bucket: string;
  region?: string;
  /** Custom S3 endpoint (R2, MinIO, Spaces, …). Omit for native AWS S3. */
  endpoint?: string;
  visibility?: 'private' | 'public';
  /** Public base URL for direct (unsigned) object links on a public disk. */
  public_url?: string;
}

/**
 * A BYOB SFTP disk — a user's own SFTP server (e.g. a VPS). Auth is a password OR
 * a private key. The server SSRF-checks the host (no loopback/private/metadata
 * targets). SFTP files are streamed through the app (no static/presigned URL).
 */
export interface ByobSftpDiskConfig {
  driver: 'sftp';
  host: string;
  username: string;
  password?: string;
  private_key?: string;
  private_key_passphrase?: string;
  port?: number;
  root?: string;
}

export type ByobDiskConfig = ByobS3DiskConfig | ByobSftpDiskConfig;

/** Options shared by all token builders. */
export interface BaseTokenOptions {
  /** HS256 signing secret. Defaults to `process.env.FLUXFILES_SECRET`. Must be ≥ 32 bytes. */
  secret?: string;
  /** Subject — your application's user id. */
  userId: string;
  perms?: FluxPermission[];
  /** Path prefix the user is scoped to (e.g. `users/42`). */
  prefix?: string;
  maxUploadMb?: number;
  /** Allowed extensions (lowercase, no dot). `null`/omitted = all non-dangerous types. */
  allowedExt?: string[] | null;
  /** Time-to-live in seconds — a positive integer (anything else throws). */
  ttl?: number;
  /** Restrict destructive ops to files the user uploaded. */
  ownerOnly?: boolean;
  /** Per-tenant AI auto-tag toggle. Omit to inherit the server default. */
  aiAutoTag?: boolean;
  /** Per-tenant read rate limit (requests/min). `0`/omitted = inherit server default. */
  rateRead?: number;
  /** Per-tenant write rate limit (requests/min). `0`/omitted = inherit server default. */
  rateWrite?: number;
  /** Per-tenant image variant widths, e.g. `{ thumb: 150, medium: 768, large: 1920 }`. Omit to inherit. */
  variants?: Partial<Record<'thumb' | 'medium' | 'large', number>> | null;
  /** Enable Import-from-URL for this tenant (`POST /api/fm/import-url`). Default off. */
  allowUrlImport?: boolean;
  /** Max size per URL import, in MB (same unit as `maxUploadMb`). `0`/omitted = inherit (50). */
  maxImportMb?: number;
  /** Restrict imports to these host globs, e.g. `['*.unsplash.com']`. Omit = any public host. */
  importUrlAllowlist?: string[];
  /** Force imports into this path, ignoring the request path. */
  importPath?: string;
  /** Import-specific rate limit (req/min) and max concurrent imports. `0`/omitted = inherit. */
  importRateLimit?: number;
  importConcurrency?: number;
  /** Enable inline video/audio preview for this tenant. Omit to inherit the default (true). */
  mediaPreview?: boolean;
  /** Presigned media-URL TTL (seconds) — longer so a long video doesn't expire mid-play. `0`/omitted = inherit (7200). */
  previewUrlTtl?: number;
  /** Max file size (MB) eligible for inline preview; larger media shows a download placeholder. `0`/omitted = inherit (500). */
  maxPreviewMb?: number;
  /** TTL (seconds) for per-file gated-local stream tokens. `0`/omitted = inherit (3600). */
  streamTokenTtl?: number;
  /** Expose the on-demand WebP endpoint (`/api/fm/img`) for images. Omit to inherit the default (true). */
  webpEnabled?: boolean;
  /** Max resize width (px) a transform request may ask for. `0`/omitted = inherit (2000). */
  webpMaxWidth?: number;
  /** Default WebP quality when a request omits it. `0`/omitted = inherit (80). */
  webpDefaultQuality?: number;
  /** Responsive `srcset` width ladder (px); list() emits these as `img_srcset` on images.
   *  Snapped to 100px and clamped to webpMaxWidth on decode. Omit to inherit the default
   *  `[320, 640, 768, 1024, 1366, 1920]`. */
  srcsetWidths?: number[];
  /** Optional `sizes` attribute surfaced as `img_sizes` (omit to let the host supply its own). */
  srcsetSizes?: string;
  /** May this token mint clean original download URLs? Default true. `false` = preview-only
   *  (list withholds url/permanent_url/variants; GET presign is denied — only watermarked img_base). */
  allowDownload?: boolean;
  /** Allow chmod (POST /api/fm/chmod) on an SFTP disk. Default true; `false` = read-only permissions. */
  allowChmod?: boolean;
  /** Allow editing a file's text content (GET/PUT /api/fm/content). Default **false** — editing
   *  config/executable files (wp-config.php, .env, nginx.conf, deploy.sh) is powerful, so it's opt-in. */
  allowCodeEdit?: boolean;
  /** Optional self-hosted PTY terminal URL (ttyd / gotty / wetty, or any PTY-over-WebSocket
   *  server the operator runs). When set, the UI embeds it for a true interactive terminal.
   *  Free; must be http(s). */
  terminalPtyUrl?: string;
  /** Optional self-hosted PDF-tools URL (Stirling-PDF, or any web PDF toolkit). When set, the
   *  UI shows a "PDF tools" action that embeds it (merge/split/OCR/convert/…). Free; http(s). */
  pdfToolsUrl?: string;
  /** Optional self-hosted office suite URL (Collabora/OnlyOffice) for .docx/.xlsx/.pptx…. May
   *  carry a `{url}` placeholder the UI substitutes with the selected file's URL. Free; http(s). */
  officeUrl?: string;
  /** Optional self-hosted e-signature URL (DocuSeal) for signing PDFs/docs. May carry a `{url}`
   *  placeholder the UI substitutes with the selected file's URL. Free; http(s). */
  esignUrl?: string;
  /** `false` hides the UI's About entry (default true). Free. */
  about?: boolean;
  /** White-label product name shown instead of "FluxFiles" (plain text, <= 60 chars). Free. */
  brandName?: string;
  /** White-label logo (http/https only). Free. */
  brandLogoUrl?: string;
  /** Accent colour, strict `#RGB` / `#RRGGBB`. Free. */
  accentColor?: string;
  /** Allow the Optimization feature (POST /api/fm/optimize) — recompress images to WebP +
   *  compress PDFs. **Free/core**; default **false** because it replaces/deletes originals, so
   *  it's an opt-in capability. */
  allowOptimize?: boolean;
  /** Auto-optimize images on upload (recompress to WebP in the pipeline). Default false.
   *  Free/core. */
  autoOptimize?: boolean;
  /** WebP quality for optimization, 40–95. `0`/omitted = inherit the server default (82). */
  optimizeQuality?: number;
  /** Keep the original file when optimizing (default false = replace in place). */
  optimizeKeepOriginal?: boolean;
  /** Skip optimizing a file larger than this many MB (0/omitted = no limit). */
  optimizeMaxMb?: number;
  /** Ghostscript preset for PDF optimization. Default `'ebook'`. */
  pdfLevel?: 'screen' | 'ebook' | 'printer' | 'prepress' | 'default';
  /** How an upload whose NAME collides with an existing different file is handled
   *  (content dedup is separate, by hash): `'rename'` keep both `<name>-1.<ext>`
   *  (default), `'overwrite'` replace in place, `'reject'` 409 for the host to prompt. */
  uploadCollision?: 'rename' | 'overwrite' | 'reject';
  /** Show dotfiles (.env, .gitignore, …) in listings + search. Default **false** —
   *  dotfiles are hidden, matching Finder / cPanel / Nextcloud. */
  showHidden?: boolean;
  /** Refuse byte-for-byte duplicate uploads (SHA-256). Default **false** — an
   *  identical re-upload is kept as a copy (like Finder / Drive / Dropbox); set true
   *  to save storage by blocking duplicates. */
  dedupeUploads?: boolean;
  /** Edition preset that defaults a tier's claims (`free`/`pro`/`agency`/`studio`/
   *  `enterprise`; `free` adds nothing). An unknown name throws a `RangeError`.
   *  DX sugar — explicit claim options still win, and the license gates the code. */
  edition?: 'free' | 'pro' | 'agency' | 'studio' | 'enterprise';
  /** Role preset that defaults a person's capability level (perms, owner-scoping,
   *  and free power-user toggles) — orthogonal to `edition`, which defaults which
   *  *paid features* a tier gets. DX sugar — explicit claim options still win, and
   *  `role` never itself becomes a JWT claim. See docs/design/ACL-ROLE-PRESETS-DESIGN.md.
   *  Supported on `createByobToken()` too, same as `edition` — both apply alongside
   *  the encrypted `byobDisks` claim (matches Laravel/WordPress's existing behavior). */
  role?: 'viewer' | 'editor' | 'admin' | 'superadmin';
  /** Paid-module claims (3-layer gate: code installed + licensed + this claim).
   *  All default off; inert unless the module is installed & licensed on the server. */
  allowShare?: boolean;
  /** Share landing: TTL (seconds) of the presigned S3/R2 URL a download redirects to.
   *  Clamped to [10, 300] by the core; `0`/omitted = 60. On S3/R2 the download cap
   *  counts **grants**, not GETs — this bounds that window. */
  shareUrlTtl?: number;
  /** Public base the share create response builds the recipient link from
   *  (e.g. `https://files.acme.com/public/share.html`). http(s) only; empty = the
   *  request origin. */
  shareBaseUrl?: string;
  /** Allow the share landing to render an inline preview (images via /api/fm/img;
   *  PDFs only on uncapped shares). Default true; false = download-only. */
  sharePreview?: boolean;
  /** Opt-in per-event analytics on a share link (visitor IP/user-agent persisted
   *  to `_fluxfiles/share-events/<jti>.jsonl`) — kept separate from `allowShare`
   *  since it's a real privacy footprint. Default false. */
  shareAnalytics?: boolean;
  /** Share landing branding — organisation name shown on the public page. Read at
   *  create time and baked into the share record, so changing the token later never
   *  rewrites an already-published link. */
  shareBrandName?: string;
  /** Logo shown on the share landing. http(s) only; dropped on decode otherwise. */
  shareBrandLogoUrl?: string;
  /** Accent colour for the share landing (hex, e.g. `#0b5fff`). Clamped on decode. */
  shareBrandColor?: string;
  /** Where the share-landing logo/name links to. http(s) only. */
  shareBrandLinkUrl?: string;
  allowIntake?: boolean;
  /** Public base the intake create response builds the portal link from
   *  (e.g. `https://files.acme.com/public/intake.html`). http(s) only; empty = the
   *  request origin + `/public/intake.html`. Mirrors `shareBaseUrl`. */
  intakeBaseUrl?: string;
  /** Opt-in per-event analytics on an intake portal, mirroring `shareAnalytics`
   *  (same privacy footprint, same separate opt-in). Default false. */
  intakeAnalytics?: boolean;
  /** E-mail notices (Intake/Share modules): recipients the operator vouches for (≤ 5).
   *  Empty = off. Read at portal/share create and sealed into the record. */
  notifyTo?: string[] | string;
  /** Domains whose addresses a create body may add as extra recipients (≤ 10). */
  notifyRecipientDomains?: string[] | string;
  /** Filter over the notice events (`intake_received`, `share_first_download`, …). Empty = all. */
  notifyEvents?: string[] | string;
  /** Notice language, one of the 16 shipped locales. */
  notifyLocale?: string;
  /** Display name on notices (≤ 80 chars); the address is the server's FLUXFILES_MAIL_FROM. */
  notifyFromName?: string;
  /** Reply-To on submitter receipts. */
  notifyReplyTo?: string;
  /** "Open in your file manager" link in owner notices; `{path}` is replaced. http(s) only. */
  notifyAppUrl?: string;
  /** Zone for times in notices: IANA name or `+HH:MM`. Default UTC. */
  notifyTimezone?: string;
  /** Quiet period (s) before an intake digest is sent, 60–3600. Default 600. */
  notifyBatchWindow?: number;
  /** Filenames in owner notices. Default true. */
  notifyIncludeNames?: boolean;
  /** Offer "e-mail me a receipt" on the portal page. Default false. */
  intakeNotifyReceipt?: boolean;
  /** A document request may e-mail any client address typed at create. Default false. */
  intakeRequestAnyRecipient?: boolean;
  /** Intake portal branding — same four fields and same decode-time sanitizing as
   *  the `shareBrand*` options above, applied to the upload portal instead. */
  intakeBrandName?: string;
  /** Logo shown on the intake portal. http(s) only. */
  intakeBrandLogoUrl?: string;
  /** Accent colour for the intake portal (hex). Clamped on decode. */
  intakeBrandColor?: string;
  /** Where the intake-portal logo/name links to. http(s) only. */
  intakeBrandLinkUrl?: string;
  allowVersioning?: boolean;
  allowAiVision?: boolean;
  allowOcr?: boolean;
  allowVirusScan?: boolean;
  allowBackup?: boolean;
  allowC2pa?: boolean;
  /** Audit Export (Enterprise): gates `GET /api/fm/audit/export` and `POST /api/fm/audit/purge`. */
  allowAuditExport?: boolean;
  /** Default cutoff (days) for `/api/fm/audit/purge` when the request omits `before`.
   *  `0`/omitted = no default — purge then requires an explicit `before`. */
  auditRetentionDays?: number;
  /** Also audit file READS (`content_read`, `stream_read`). Default false. */
  auditReads?: boolean;
  /** Strip EXIF/GPS/XMP from JPEG/PNG/WebP uploads (lossless, keeps orientation). Default false. */
  stripExif?: boolean;
  /** Allow presigned PUT (size is advisory). Default true; false leaves only the size-enforcing POST policy. */
  allowPresignPut?: boolean;
  /** Allow the chunked S3/R2 multipart routes (`/chunk/*`). Default true. */
  allowChunkUpload?: boolean;
  /** Render a poster thumbnail for uploaded PDFs/videos (needs gs/ffmpeg on the server). Default false — opt in. */
  mediaPosters?: boolean;
  /** Retention rules (legal-hold module): files under `path` untouched for `days` → trash/delete. */
  retentionRules?: Array<{ path?: string; days: number; action?: 'trash' | 'delete' }>;
  /** DLP / PII detection on write (Enterprise) — scans upload, code-editor save, and
   *  each zip-extract entry before the bytes are written. Default false. */
  allowDlpScan?: boolean;
  /** Allowlist of Presidio entity types (e.g. `US_SSN`, `CREDIT_CARD`) that trigger a
   *  block. Omit/empty = the engine's own full default set. */
  dlpEntityTypes?: string[];
  /** Extensions eligible for DLP scanning. Omit = the server default set. */
  dlpScanExtensions?: string[];
  /** Files larger than this (KB) are skipped, not blocked. `0`/omitted = inherit (2048). */
  dlpMaxScanKb?: number;
  /** Minimum Presidio confidence score (0–1) for a match to count. `0`/omitted = inherit (0.6). */
  dlpMinScore?: number;
  /** Legal hold / retention (Enterprise) — gates placing/releasing a hold
   *  (`POST /api/fm/hold`, `/hold/release`). Enforcement itself is free/core. */
  allowLegalHold?: boolean;
  /** Prior versions kept per file (Versioning module). `0`/omitted = default (10, cap 100). */
  versioningMax?: number;
  /** Skip versioning files bigger than this many MB. `0`/omitted = default (25). */
  versioningMaxMb?: number;
  /** Webhooks module: fire a signed HTTP POST on file events. */
  allowWebhooks?: boolean;
  /** Endpoint the signed event is POSTed to (http/s only). */
  webhookUrl?: string;
  /** Only these event names fire the webhook (e.g. `['upload','delete']`). Empty = all. */
  webhookEvents?: string[];
  /** HMAC signing secret for the payload (`X-FluxFiles-Signature`). Sealed into the token
   *  (`webhook_secret_enc`, AES-GCM) — never readable by the token holder. Empty = derived key. */
  webhookSecret?: string;
  /** Allow downloading a multi-file/-folder selection as a zip (POST /api/fm/zip). Default true. */
  allowZip?: boolean;
  /** Allow extracting a zip in place (POST /api/fm/extract). Default true. */
  allowExtract?: boolean;
  /** Max total uncompressed size (MB) for a zip/extract. `0`/omitted = inherit (1024). */
  zipMaxMb?: number;
  /** Max file count for a zip/extract. `0`/omitted = inherit (10000). */
  zipMaxFiles?: number;
  /** Enable on-the-fly watermark on `/api/fm/img` (source file is never modified). Default off. */
  watermarkEnabled?: boolean;
  /** Watermark kind: 'text' or 'logo' (a PNG path in storage). Default 'text'. */
  watermarkType?: 'text' | 'logo';
  /** Watermark text (for type 'text'). */
  watermarkText?: string;
  /** Storage path to the logo PNG (for type 'logo'); missing → text fallback. */
  watermarkLogoPath?: string;
  /** Position: top-left / top-right / bottom-left / bottom-right / center. Default bottom-right. */
  watermarkPosition?: 'top-left' | 'top-right' | 'bottom-left' | 'bottom-right' | 'center';
  /** Opacity 0.0–1.0. Default 0.6. */
  watermarkOpacity?: number;
  /** Font size for text watermark. Default 24. */
  watermarkFontSize?: number;
  /** Usage-summary cache TTL (seconds). `0`/omitted = inherit (900). */
  usageCacheTtl?: number;
  /** Percent at which quota status becomes "warning". `0`/omitted = inherit (70). */
  usageWarningThreshold?: number;
  /** Percent at which quota status becomes "critical". `0`/omitted = inherit (90). */
  usageCriticalThreshold?: number;
  /** Number of largest folders the usage dashboard returns. `0`/omitted = inherit (10). */
  usageTopFoldersCount?: number;
  /** Folder grouping depth for the usage breakdown. `0`/omitted = inherit (1). */
  usageFolderDepth?: number;
  /** Show the UI's upsell hints for paid modules that aren't installed/licensed.
   *  Defaults to **true** on decode, so leave it unset to inherit; set `false` to
   *  hide every "Pro" affordance from this tenant. */
  proHints?: boolean;
  /** Generic escape hatch: any JWT claim by its raw snake_case name (e.g.
   *  `{ terminal_pty_url: '…', upload_collision: 'overwrite' }`).
   *  Merged last so explicit claims win; the server sanitizes on decode. The single
   *  place to set claims that don't have a typed option here. See docs/reference/CONFIG.md. */
  claims?: Record<string, unknown>;
}

export interface CreateTokenOptions extends BaseTokenOptions {
  /** Disk names the token may access. */
  disks?: string[];
  maxStorageMb?: number;
  /** Total file count cap under the prefix. `0` = unlimited. */
  maxFiles?: number;
}

export interface CreateByobTokenOptions extends BaseTokenOptions {
  /** Map of disk name → S3-compatible credentials, encrypted into the token. */
  byobDisks: Record<string, ByobDiskConfig>;
}

/** Decoded JWT payload (snake_case, as emitted by the PHP core). */
export interface FluxClaims {
  sub: string;
  iat: number;
  exp: number;
  /** Optional activation time (Unix seconds), validated by verifyToken. */
  nbf?: number;
  jti: string;
  perms: string[];
  disks: string[];
  prefix: string;
  max_upload: number;
  allowed_ext: string[] | null;
  max_storage?: number;
  max_files?: number;
  owner_only?: boolean;
  byob_disks?: Record<string, string>;
}
