import { randomBytes } from 'node:crypto';
import { base64url, hmacSha256, encryptByob, encryptSecret } from './crypto';
import { EDITION_ALIASES, EDITION_PRESETS } from './editions.generated';
import type { BaseTokenOptions, ByobDiskConfig, CreateByobTokenOptions, CreateTokenOptions } from './types';

const MIN_SECRET_BYTES = 32;

function resolveSecret(explicit?: string): string {
  const secret = explicit ?? process.env.FLUXFILES_SECRET ?? '';
  if (Buffer.byteLength(secret, 'utf8') < MIN_SECRET_BYTES) {
    throw new Error(
      `FluxFiles: signing secret must be at least ${MIN_SECRET_BYTES} bytes ` +
        '(HS256 key requirement). Set `secret` or FLUXFILES_SECRET.',
    );
  }
  return secret;
}

/** Sign a payload as a compact HS256 JWT. */
function sign(payload: Record<string, unknown>, secret: string): string {
  // The core rejects a token without an integer `exp`; the `claims` escape hatch is
  // merged last and could otherwise overwrite the validated one with NaN/a string.
  if (typeof payload.exp !== 'number' || !Number.isSafeInteger(payload.exp)) {
    throw new TypeError('FluxFiles: `exp` must be an integer unix timestamp.');
  }
  // A JWT is signed, not encrypted: never ship the webhook HMAC key readable. Seal it
  // (also when it arrived via the raw `claims` hatch); the server decrypts at runtime.
  if ('webhook_secret' in payload) {
    const { webhook_secret: wh, ...rest } = payload;
    payload = wh !== undefined && wh !== null && String(wh) !== '' ? { ...rest, webhook_secret_enc: encryptSecret(String(wh), secret) } : rest;
  }
  const header = base64url(JSON.stringify({ alg: 'HS256', typ: 'JWT' }));
  const body = base64url(JSON.stringify(payload));
  const sig = base64url(hmacSha256(`${header}.${body}`, secret));
  return `${header}.${body}.${sig}`;
}

function newJti(): string {
  return randomBytes(12).toString('hex');
}

/**
 * Resolve `ttl` to the seconds added to `iat`. The core rejects a token without a
 * numeric `exp`, and a bad ttl used to slip through silently: `NaN` serialized as
 * `exp: null` (never expires) and a string `'3600'` string-concatenated into a
 * far-future `exp`. So anything but a positive safe integer throws.
 */
function resolveTtl(ttl: unknown, fallback: number): number {
  if (ttl === undefined || ttl === null) return fallback;
  if (typeof ttl !== 'number') {
    throw new TypeError(`FluxFiles: ttl must be a number of seconds, got ${typeof ttl}.`);
  }
  if (!Number.isSafeInteger(ttl) || ttl <= 0) {
    throw new RangeError(`FluxFiles: ttl must be a positive integer number of seconds, got ${ttl}.`);
  }
  return ttl;
}

/**
 * Look up a preset by name (case-insensitive). An unknown/typo'd name throws rather
 * than silently minting a token without the intended bundle. Empty = no preset.
 * `noPreset` names are valid but expand to nothing (edition `free`).
 */
function resolvePreset<T>(
  kind: 'role' | 'edition',
  name: unknown,
  presets: Record<string, T>,
  noPreset: readonly string[] = [],
): T | undefined {
  if (name === undefined || name === null || name === '') return undefined;
  const key = String(name).toLowerCase();
  if (Object.prototype.hasOwnProperty.call(presets, key)) return presets[key];
  if (noPreset.includes(key)) return undefined;
  const valid = [...noPreset, ...Object.keys(presets)].join(', ');
  throw new RangeError(`FluxFiles: unknown ${kind} "${String(name)}" (valid: ${valid}).`);
}

/** An empty `sub` would mint a token core refuses on decode: fail at mint time with a clear message. */
function requireUserId(userId: unknown): string {
  const sub = userId === undefined || userId === null ? '' : String(userId);
  if (sub.trim() === '') throw new RangeError('FluxFiles: userId must not be empty.');
  return sub;
}

/**
 * Mint a standard FluxFiles JWT. The payload mirrors the PHP `fluxfiles_token()`
 * helper exactly, so the FluxFiles core decodes it natively.
 */
export function createToken(opts: CreateTokenOptions): string {
  const secret = resolveSecret(opts.secret);
  const now = Math.floor(Date.now() / 1000);
  // Role preset (DX sugar, docs/design/ACL-ROLE-PRESETS-DESIGN.md): resolved BEFORE the base
  // payload object, because `perms` already has an unconditional default baked into
  // that object below — a plain "set if absent" guard would never fire for it.
  const rolePreset = resolvePreset('role', opts.role, ROLE_PRESETS);
  const payload: Record<string, unknown> = {
    sub: requireUserId(opts.userId),
    iat: now,
    exp: now + resolveTtl(opts.ttl, 3600),
    jti: newJti(),
    perms: opts.perms ?? (rolePreset?.perms as string[] | undefined) ?? ['read'],
    disks: opts.disks ?? ['local'],
    prefix: opts.prefix ?? '',
    max_upload: opts.maxUploadMb ?? 10,
    allowed_ext: opts.allowedExt ?? null,
    max_storage: opts.maxStorageMb ?? 0,
    max_files: opts.maxFiles ?? 0,
  };
  if (opts.ownerOnly ?? (rolePreset?.owner_only as boolean | undefined)) payload.owner_only = true;
  applyTenantOverrides(payload, opts, rolePreset);
  return sign(payload, secret);
}

/**
 * Mint a BYOB token. Each disk's S3-compatible credentials are AES-256-GCM
 * encrypted into the token (decrypted only at runtime by the server). Mirrors
 * the PHP `fluxfiles_byob_token()` helper.
 */
export function createByobToken(opts: CreateByobTokenOptions): string {
  const secret = resolveSecret(opts.secret);
  const now = Math.floor(Date.now() / 1000);

  const encrypted: Record<string, string> = {};
  const names: string[] = [];
  for (const [name, config] of Object.entries(opts.byobDisks)) {
    validateByobDisk(name, config);
    encrypted[name] = encryptByob(config, secret);
    names.push(name);
  }

  // Role preset (docs/design/ACL-ROLE-PRESETS-DESIGN.md): resolved BEFORE the base payload
  // object, same early-resolution reason as createToken() above — `perms`/`ownerOnly`
  // already have an unconditional default baked in (BYOB's own ['read','write'], not
  // plain tokens' ['read']), so a post-hoc "set if absent" guard could never fire.
  const rolePreset = resolvePreset('role', opts.role, ROLE_PRESETS);
  const payload: Record<string, unknown> = {
    sub: requireUserId(opts.userId),
    iat: now,
    exp: now + resolveTtl(opts.ttl, 1800),
    jti: newJti(),
    perms: opts.perms ?? (rolePreset?.perms as string[] | undefined) ?? ['read', 'write'],
    disks: names,
    prefix: opts.prefix ?? '',
    max_upload: opts.maxUploadMb ?? 10,
    allowed_ext: opts.allowedExt ?? null,
    byob_disks: encrypted,
  };
  if (opts.ownerOnly ?? (rolePreset?.owner_only as boolean | undefined)) payload.owner_only = true;
  applyTenantOverrides(payload, opts, rolePreset);
  return sign(payload, secret);
}

/** Sanitize the per-tenant `variants` claim — matches PHP `Claims::sanitizeVariants`. */
function sanitizeVariants(v: BaseTokenOptions['variants']): Record<string, number> | null {
  if (!v || typeof v !== 'object') return null;
  const out: Record<string, number> = {};
  for (const name of ['thumb', 'medium', 'large'] as const) {
    const w = Math.trunc(Number((v as Record<string, unknown>)[name]));
    if (Number.isFinite(w) && w >= 16 && w <= 8000) out[name] = w;
  }
  return Object.keys(out).length ? out : null;
}

/** Edition preset (DX sugar): default a tier's claims; explicit opts below win. The presets
 * are generated from packages/core/data/editions.json (editions.generated.ts). */
const warnedAliases = new Set<string>();
function resolveEdition(name: unknown): Record<string, boolean> | undefined {
  if (name === undefined || name === null || name === '') return undefined;
  const key = String(name).toLowerCase().trim();
  const target = Object.prototype.hasOwnProperty.call(EDITION_ALIASES, key) ? EDITION_ALIASES[key] : undefined;
  if (target !== undefined && !warnedAliases.has(key)) {
    warnedAliases.add(key);
    console.warn(`FluxFiles: edition "${key}" is deprecated, use "${target}".`);
  }
  return resolvePreset('edition', target ?? name, EDITION_PRESETS);
}

/** Role preset (DX sugar, docs/design/ACL-ROLE-PRESETS-DESIGN.md): default a person's
 * capability level; explicit opts always win. `role` never itself becomes a JWT
 * claim — it only ever expands into ordinary claims decoded server-side already. */
const ROLE_PRESETS: Record<string, Record<string, unknown>> = {
  viewer: { perms: ['read'], owner_only: true, allow_extract: false, allow_chmod: false },
  editor: { perms: ['read', 'write'], owner_only: true, allow_extract: true, allow_chmod: false },
  admin: {
    perms: ['read', 'write', 'delete', 'audit'], owner_only: false,
    allow_extract: true, allow_chmod: true, allow_code_edit: true, show_hidden: true,
  },
  superadmin: {
    perms: ['read', 'write', 'delete', 'audit'], owner_only: false,
    allow_extract: true, allow_chmod: true, allow_code_edit: true, show_hidden: true,
  },
};

/** Copy the optional per-tenant override claims into a payload when set. */
function applyTenantOverrides(
  payload: Record<string, unknown>,
  opts: BaseTokenOptions,
  rolePreset?: Record<string, unknown>,
): void {
  const preset = resolveEdition(opts.edition);
  if (preset) for (const [k, v] of Object.entries(preset)) if (!(k in payload)) payload[k] = v;
  // Role preset: the rest of the bundle, excluding `perms`/`owner_only` — both are
  // already resolved above (in createToken()), before this function ever runs.
  if (rolePreset) {
    for (const [k, v] of Object.entries(rolePreset)) {
      if (k !== 'perms' && k !== 'owner_only' && !(k in payload)) payload[k] = v;
    }
  }
  if (opts.aiAutoTag !== undefined) payload.ai_auto_tag = !!opts.aiAutoTag;
  if (opts.rateRead && opts.rateRead > 0) payload.rate_read = Math.trunc(opts.rateRead);
  if (opts.rateWrite && opts.rateWrite > 0) payload.rate_write = Math.trunc(opts.rateWrite);
  const variants = sanitizeVariants(opts.variants);
  if (variants) payload.variants = variants;

  // URL-import claims (the server sanitizes/clamps these on decode).
  if (opts.allowUrlImport) payload.allow_url_import = true;
  if (opts.maxImportMb && opts.maxImportMb > 0) payload.max_import_mb = Math.trunc(opts.maxImportMb);
  if (opts.importRateLimit && opts.importRateLimit > 0) payload.import_rate_limit = Math.trunc(opts.importRateLimit);
  if (opts.importConcurrency && opts.importConcurrency > 0) payload.import_concurrency = Math.trunc(opts.importConcurrency);
  if (opts.importPath) payload.import_path = String(opts.importPath);
  if (Array.isArray(opts.importUrlAllowlist) && opts.importUrlAllowlist.length) {
    payload.import_url_allowlist = opts.importUrlAllowlist.map((h) => String(h));
  }

  // Media-preview claims (the server sanitizes/clamps these on decode).
  if (opts.mediaPreview !== undefined) payload.media_preview = !!opts.mediaPreview;
  if (opts.previewUrlTtl && opts.previewUrlTtl > 0) payload.preview_url_ttl = Math.trunc(opts.previewUrlTtl);
  if (opts.maxPreviewMb && opts.maxPreviewMb > 0) payload.max_preview_mb = Math.trunc(opts.maxPreviewMb);
  if (opts.streamTokenTtl && opts.streamTokenTtl > 0) payload.stream_token_ttl = Math.trunc(opts.streamTokenTtl);

  // On-demand WebP claims.
  if (opts.webpEnabled !== undefined) payload.webp_enabled = !!opts.webpEnabled;
  if (opts.webpMaxWidth && opts.webpMaxWidth > 0) payload.webp_max_width = Math.trunc(opts.webpMaxWidth);
  if (opts.webpDefaultQuality && opts.webpDefaultQuality > 0) payload.webp_default_quality = Math.trunc(opts.webpDefaultQuality);
  if (Array.isArray(opts.srcsetWidths)) payload.srcset_widths = opts.srcsetWidths.map((w) => Math.trunc(w));
  if (opts.srcsetSizes) payload.srcset_sizes = String(opts.srcsetSizes);

  // Download gate + watermark.
  if (opts.allowDownload !== undefined) payload.allow_download = !!opts.allowDownload;
  if (opts.allowChmod !== undefined) payload.allow_chmod = !!opts.allowChmod;
  if (opts.allowCodeEdit !== undefined) payload.allow_code_edit = !!opts.allowCodeEdit;
  // BYO-embed: the operator's own ttyd/gotty/wetty.
  if (opts.terminalPtyUrl) payload.terminal_pty_url = String(opts.terminalPtyUrl);
  if (opts.pdfToolsUrl) payload.pdf_tools_url = String(opts.pdfToolsUrl);
  if (opts.officeUrl) payload.office_url = String(opts.officeUrl);
  if (opts.esignUrl) payload.esign_url = String(opts.esignUrl);
  // About dialog + light white-label (the core sanitizes on decode).
  if (opts.about !== undefined) payload.about = !!opts.about;
  if (opts.brandName) payload.brand_name = String(opts.brandName);
  if (opts.brandLogoUrl) payload.brand_logo_url = String(opts.brandLogoUrl);
  if (opts.accentColor) payload.accent_color = String(opts.accentColor);
  if (opts.allowOptimize !== undefined) payload.allow_optimize = !!opts.allowOptimize;
  // Other paid-module claims (inert unless the module is installed + licensed).
  if (opts.allowShare !== undefined) payload.allow_share = !!opts.allowShare;
  // Share landing config — read at create time and baked into the share record
  // (the core clamps the TTL and drops a non-http(s) base URL on decode).
  if (opts.shareUrlTtl && opts.shareUrlTtl > 0) payload.share_url_ttl = Math.trunc(opts.shareUrlTtl);
  if (opts.shareBaseUrl) payload.share_base_url = String(opts.shareBaseUrl);
  if (opts.sharePreview !== undefined) payload.share_preview = !!opts.sharePreview;
  if (opts.shareAnalytics !== undefined) payload.share_analytics = !!opts.shareAnalytics;
  // Share landing branding — baked into the share record at create time, so a
  // later token change never rewrites an already-published link. The core drops
  // a non-http(s) logo/link URL and clamps the colour on decode.
  if (opts.shareBrandName) payload.share_brand_name = String(opts.shareBrandName);
  if (opts.shareBrandLogoUrl) payload.share_brand_logo_url = String(opts.shareBrandLogoUrl);
  if (opts.shareBrandColor) payload.share_brand_color = String(opts.shareBrandColor);
  if (opts.shareBrandLinkUrl) payload.share_brand_link_url = String(opts.shareBrandLinkUrl);
  if (opts.allowIntake !== undefined) payload.allow_intake = !!opts.allowIntake;
  // Intake portal link base — same shape as shareBaseUrl (the core drops a
  // non-http(s) value on decode).
  if (opts.intakeBaseUrl) payload.intake_base_url = String(opts.intakeBaseUrl);
  if (opts.intakeAnalytics !== undefined) payload.intake_analytics = !!opts.intakeAnalytics;
  // E-mail notices (Intake/Share modules): read on the operator token at portal/share
  // create and sealed into the record; the core validates and clamps them on decode.
  const notifyList = (v: string[] | string): string[] | string => (Array.isArray(v) ? v.map(String) : String(v));
  if (opts.notifyTo !== undefined) payload.notify_to = notifyList(opts.notifyTo);
  if (opts.notifyRecipientDomains !== undefined) payload.notify_recipient_domains = notifyList(opts.notifyRecipientDomains);
  if (opts.notifyEvents !== undefined) payload.notify_events = notifyList(opts.notifyEvents);
  if (opts.notifyLocale) payload.notify_locale = String(opts.notifyLocale);
  if (opts.notifyFromName) payload.notify_from_name = String(opts.notifyFromName);
  if (opts.notifyReplyTo) payload.notify_reply_to = String(opts.notifyReplyTo);
  if (opts.notifyAppUrl) payload.notify_app_url = String(opts.notifyAppUrl);
  if (opts.notifyTimezone) payload.notify_timezone = String(opts.notifyTimezone);
  if (opts.notifyBatchWindow !== undefined) payload.notify_batch_window = Math.trunc(Number(opts.notifyBatchWindow));
  if (opts.notifyIncludeNames !== undefined) payload.notify_include_names = !!opts.notifyIncludeNames;
  if (opts.intakeNotifyReceipt !== undefined) payload.intake_notify_receipt = !!opts.intakeNotifyReceipt;
  if (opts.intakeRequestAnyRecipient !== undefined) payload.intake_request_any_recipient = !!opts.intakeRequestAnyRecipient;
  // Intake portal branding — mirrors shareBrand* above, same sanitizing on decode.
  if (opts.intakeBrandName) payload.intake_brand_name = String(opts.intakeBrandName);
  if (opts.intakeBrandLogoUrl) payload.intake_brand_logo_url = String(opts.intakeBrandLogoUrl);
  if (opts.intakeBrandColor) payload.intake_brand_color = String(opts.intakeBrandColor);
  if (opts.intakeBrandLinkUrl) payload.intake_brand_link_url = String(opts.intakeBrandLinkUrl);
  if (opts.allowVersioning !== undefined) payload.allow_versioning = !!opts.allowVersioning;
  if (opts.versioningMax && opts.versioningMax > 0) payload.versioning_max = Math.trunc(opts.versioningMax);
  if (opts.versioningMaxMb && opts.versioningMaxMb > 0) payload.versioning_max_mb = Math.trunc(opts.versioningMaxMb);
  if (opts.allowWebhooks !== undefined) payload.allow_webhooks = !!opts.allowWebhooks;
  if (opts.webhookUrl) payload.webhook_url = String(opts.webhookUrl);
  if (opts.webhookEvents && opts.webhookEvents.length) payload.webhook_events = opts.webhookEvents;
  // Plaintext here only until sign() seals it into `webhook_secret_enc`.
  if (opts.webhookSecret !== undefined && opts.webhookSecret !== null && String(opts.webhookSecret) !== '') payload.webhook_secret = String(opts.webhookSecret);
  if (opts.allowAiVision !== undefined) payload.allow_ai_vision = !!opts.allowAiVision;
  if (opts.allowOcr !== undefined) payload.allow_ocr = !!opts.allowOcr;
  if (opts.allowVirusScan !== undefined) payload.allow_virus_scan = !!opts.allowVirusScan;
  if (opts.allowBackup !== undefined) payload.allow_backup = !!opts.allowBackup;
  if (opts.allowC2pa !== undefined) payload.allow_c2pa = !!opts.allowC2pa;
  if (opts.allowAuditExport !== undefined) payload.allow_audit_export = !!opts.allowAuditExport;
  if (opts.auditReads !== undefined) payload.audit_reads = !!opts.auditReads;
  if (opts.stripExif !== undefined) payload.strip_exif = !!opts.stripExif;
  if (opts.allowPresignPut !== undefined) payload.allow_presign_put = !!opts.allowPresignPut;
  if (opts.allowChunkUpload !== undefined) payload.allow_chunk_upload = !!opts.allowChunkUpload;
  if (opts.mediaPosters !== undefined) payload.media_posters = !!opts.mediaPosters;
  if (Array.isArray(opts.retentionRules) && opts.retentionRules.length) {
    payload.retention_rules = opts.retentionRules.map((r) => ({ path: r.path ?? '', days: Math.trunc(r.days), action: r.action ?? 'trash' }));
  }
  if (opts.auditRetentionDays && opts.auditRetentionDays > 0) payload.audit_retention_days = Math.trunc(opts.auditRetentionDays);
  // DLP tuning claims travel with allowDlpScan; the server sanitizes/clamps these on decode.
  if (opts.allowDlpScan !== undefined) payload.allow_dlp_scan = !!opts.allowDlpScan;
  if (Array.isArray(opts.dlpEntityTypes) && opts.dlpEntityTypes.length) {
    payload.dlp_entity_types = opts.dlpEntityTypes.map((t) => String(t));
  }
  if (Array.isArray(opts.dlpScanExtensions) && opts.dlpScanExtensions.length) {
    payload.dlp_scan_extensions = opts.dlpScanExtensions.map((e) => String(e));
  }
  if (opts.dlpMaxScanKb && opts.dlpMaxScanKb > 0) payload.dlp_max_scan_kb = Math.trunc(opts.dlpMaxScanKb);
  if (opts.dlpMinScore !== undefined) payload.dlp_min_score = opts.dlpMinScore;
  if (opts.allowLegalHold !== undefined) payload.allow_legal_hold = !!opts.allowLegalHold;
  if (opts.autoOptimize !== undefined) payload.auto_optimize = !!opts.autoOptimize;
  if (opts.optimizeQuality && opts.optimizeQuality > 0) payload.optimize_quality = Math.trunc(opts.optimizeQuality);
  if (opts.optimizeKeepOriginal !== undefined) payload.optimize_keep_original = !!opts.optimizeKeepOriginal;
  if (opts.optimizeMaxMb && opts.optimizeMaxMb > 0) payload.optimize_max_mb = Math.trunc(opts.optimizeMaxMb);
  if (opts.pdfLevel && ['screen', 'ebook', 'printer', 'prepress', 'default'].includes(opts.pdfLevel)) {
    payload.pdf_level = opts.pdfLevel;
  }
  if (opts.uploadCollision && ['rename', 'overwrite', 'reject'].includes(opts.uploadCollision)) {
    payload.upload_collision = opts.uploadCollision;
  }
  if (opts.showHidden !== undefined) payload.show_hidden = !!opts.showHidden;
  if (opts.dedupeUploads !== undefined) payload.dedupe_uploads = !!opts.dedupeUploads;
  if (opts.allowZip !== undefined) payload.allow_zip = !!opts.allowZip;
  if (opts.allowExtract !== undefined) payload.allow_extract = !!opts.allowExtract;
  if (opts.zipMaxMb && opts.zipMaxMb > 0) payload.zip_max_mb = Math.trunc(opts.zipMaxMb);
  if (opts.zipMaxFiles && opts.zipMaxFiles > 0) payload.zip_max_files = Math.trunc(opts.zipMaxFiles);
  if (opts.watermarkEnabled) {
    payload.watermark_enabled = true;
    if (opts.watermarkType) payload.watermark_type = opts.watermarkType;
    if (opts.watermarkText) payload.watermark_text = String(opts.watermarkText);
    if (opts.watermarkLogoPath) payload.watermark_logo_path = String(opts.watermarkLogoPath);
    if (opts.watermarkPosition) payload.watermark_position = opts.watermarkPosition;
    if (opts.watermarkOpacity !== undefined) payload.watermark_opacity = opts.watermarkOpacity;
    if (opts.watermarkFontSize && opts.watermarkFontSize > 0) payload.watermark_font_size = Math.trunc(opts.watermarkFontSize);
  }

  // Usage-dashboard claims.
  if (opts.usageCacheTtl && opts.usageCacheTtl > 0) payload.usage_cache_ttl = Math.trunc(opts.usageCacheTtl);
  if (opts.usageWarningThreshold && opts.usageWarningThreshold > 0) payload.usage_warning_threshold = Math.trunc(opts.usageWarningThreshold);
  if (opts.usageCriticalThreshold && opts.usageCriticalThreshold > 0) payload.usage_critical_threshold = Math.trunc(opts.usageCriticalThreshold);
  if (opts.usageTopFoldersCount && opts.usageTopFoldersCount > 0) payload.usage_top_folders_count = Math.trunc(opts.usageTopFoldersCount);
  if (opts.usageFolderDepth && opts.usageFolderDepth > 0) payload.usage_folder_depth = Math.trunc(opts.usageFolderDepth);

  // pro_hints defaults to TRUE on decode, so only embed it when explicitly set —
  // an absent claim must keep inheriting that default.
  if (opts.proHints !== undefined) payload.pro_hints = !!opts.proHints;

  // Generic escape hatch: ANY claim by its raw (snake_case) name. Merged last so an
  // explicit claim wins over a preset/group default. The server sanitizes on decode.
  // See docs/reference/CONFIG.md for the full claim list.
  if (opts.claims) for (const [k, v] of Object.entries(opts.claims)) if (v !== undefined && v !== null) payload[k] = v;
}

/**
 * Light client-side validation. The server independently re-validates (incl.
 * SSRF checks on the endpoint), so this only catches obvious mistakes early.
 */
function validateByobDisk(name: string, config: ByobDiskConfig): void {
  if (!config || (config.driver !== 's3' && config.driver !== 'sftp')) {
    throw new Error(`FluxFiles BYOB disk "${name}": driver must be "s3" or "sftp" (the server rejects "local").`);
  }
  if (config.driver === 'sftp') {
    for (const field of ['host', 'username'] as const) {
      if (!config[field]) {
        throw new Error(`FluxFiles BYOB disk "${name}": missing required "${field}".`);
      }
    }
    if (!config.password && !config.private_key) {
      throw new Error(`FluxFiles BYOB disk "${name}": needs a "password" or "private_key".`);
    }
    return;
  }
  for (const field of ['key', 'secret', 'bucket'] as const) {
    if (!config[field]) {
      throw new Error(`FluxFiles BYOB disk "${name}": missing required "${field}".`);
    }
  }
}
