# FluxFiles — Configuration Reference

**The single source of truth for all FluxFiles configuration.** Two layers:

1. **JWT claims** — *per-token / per-tenant* config the operator mints into each token
   (the token **is** the config; the server is stateless). Listed in §2.
2. **Server env vars** — *server-wide* settings (secret, kill-switches, defaults).
   Listed in §4; the disk credentials in §3.

> Every claim is **sanitized/clamped on decode** by `Claims::fromJwtPayload`, so a bad
> value can never break the server — it falls back to the default.

---

## 1. How to set claims — one options object

The recommended way is **one options array** (no more 16 positional args). Any claim
that doesn't have a friendly option goes in the **`claims`** escape hatch by its raw
(snake_case) name — so nothing is unsettable, and all config lives in one place.

**PHP (standalone):**
```php
$token = fluxfiles_token([
    'user'   => 'user-42',
    'perms'  => ['read', 'write', 'delete'],
    'disks'  => ['sftp'],
    'prefix' => 'sites/acme/',
    'ttl'    => 1800,
    'edition'=> 'pro',                 // optional tier preset (which *paid features* a tier gets)
    'role'   => 'editor',              // optional capability preset (perms/owner-scoping/free power-user toggles)
    'webp'   => ['webp_max_width' => 1500],
    'media'  => ['preview_url_ttl' => 7200],
    'claims' => [                       // ← any claim by its raw name
        'terminal_pty_url' => 'https://term.acme.com/',
        'allow_optimize'   => true,
        'upload_collision' => 'overwrite',
    ],
]);
```
`role` (`viewer`/`editor`/`admin`/`superadmin`) is a mint-time-only preset, orthogonal
to `edition`: it defaults `perms`/`owner_only` and a few free power-user toggles
(`allow_extract`/`allow_chmod`/`allow_code_edit`/`show_hidden`), never a paid-module
claim, and never itself becomes a JWT claim — explicit claims always win. See
`docs/design/ACL-ROLE-PRESETS-DESIGN.md` for the exact per-role table.

The **legacy positional form** still works (backward compatible), with an optional
final `$extra` array as the same escape hatch:
`fluxfiles_token('u', ['read'], ['local'], '', 10, null, 3600, …, $extra)`.

**Node (`@fluxfiles/node`):** `createToken({ userId, perms, …, claims: { … } })`
**Laravel:** `FluxFiles::token($user, ['perms' => …, 'claims' => […]])`
**WordPress:** `FluxFilesPlugin::token($userId, ['claims' => […]])`
**Python (`fluxfiles-token`):** `create_token(secret=..., user_id=..., claims={...})`

All five accept the same `claims` map.

### S3 multipart permissions and compatibility

Multipart completion validates the actual selected part sizes and ETags before
publishing the object. In addition to upload/abort permissions, the bucket policy
must allow `s3:ListMultipartUploadParts`. Non-overwrite collision policies use
`If-None-Match: *` on completion; S3-compatible providers must support conditional
multipart completion. A policy rejection leaves the previous object intact and
the multipart upload uncompleted; clients should abort it, and operators should
configure an incomplete-multipart lifecycle rule as a cleanup fallback.
See AWS [ListParts](https://docs.aws.amazon.com/AmazonS3/latest/API/API_ListParts.html)
and [CompleteMultipartUpload](https://docs.aws.amazon.com/AmazonS3/latest/API/API_CompleteMultipartUpload.html).

---

## 2. JWT claims

### 2.1 Identity & token (set automatically by the helpers)
| Claim | Type | Default | Notes |
|---|---|---|---|
| `sub` | string | `"0"` | User id (from `user`/`userId`). |
| `iat` | int (unix s) | now | Issued-at. |
| `exp` | int (unix s) | `iat + ttl` | Expiry; `ttl` is a helper param (seconds), not a claim. |
| `jti` | string | random | Token id. |
| `perms` | string[] | `["read"]` | `read`, `write`, `delete`, `audit`. `audit` (off unless granted — the `admin`/`superadmin` role presets include it) gates the activity log, compliance scorecard, legal-hold management, retention runs, fixity check and audit export/verify/purge. |
| `disks` | string[] | `["local"]` | Allowed disk names. |
| `prefix` | string | `""` | Path scope — all access sandboxed under this. |
| `wp_cap` | string | — | **WordPress plugin only, set by the plugin.** The capability a token minted for the logged-in user (shortcode, block, media button) was issued under; the plugin re-checks on every request that the user still exists and still holds it. Tokens minted with an explicit `role`/`perms`, BYOB tokens and tokens minted outside WordPress carry none and are not re-checked. Core ignores it. |

### 2.2 Access & permissions
| Claim | Type | Default | Notes |
|---|---|---|---|
| `owner_only` | bool | `false` | Restrict delete/rename/move to the uploader. A file with no owner metadata (uploaded before owner tracking, or written outside FluxFiles) is **not** protected: it is treated as legacy and allowed. Backfill owners with `fluxfiles index --disk=<disk> --path=<prefix> --owner=<user-id>` (`--readonly` assigns an owner no normal user matches; `--overwrite` re-indexes files that already have entries). |
| `allow_download` | bool | `true` | `false` = preview-only (withholds `url`/`variants`; original presign, ZIP download and `GET /content` → 403). `/img` also refuses to fall through to the untransformed source: a client accepting neither AVIF nor WebP gets WebP anyway, and an untransformable image (SVG, animated GIF) → 415 instead of the original bytes. Only as private as the disk: on a web-served local root or a public bucket the original stays fetchable at its public URL. |
| `allow_chmod` | bool | `true`; `false` when `owner_only` is set and `allow_chmod` is absent | Allow `POST /api/fm/chmod` on SFTP disks. The WordPress plugin forces it `false` (see `allow_code_edit`) and answers the route with 403. An `owner_only` token gets it only by setting `allow_chmod: true` explicitly (the role presets already set it either way). A folder target also needs the caller to own everything inside it, and the tenant root itself is never a target (`403 chmod_root_forbidden`). |
| `allow_code_edit` | bool | `false` | Allow editing file text via `PUT /api/fm/content` (config/code editor). Unlike an upload, this skips the dangerous-extension block: with this claim on, an EXISTING `.php`/`.sh`/`.env` can be edited (the point on a server you manage), and without it every edit is `403 edit_forbidden`. The editor never creates a file, and `allowed_ext` still applies. **The WordPress plugin forces `allow_code_edit`, `allow_chmod` and `terminal_pty_url` off on every token and answers `PUT /content` with 403**; read-only preview (`GET /content`) stays. |
| `allow_zip` | bool | `true` | Allow `POST /api/fm/zip`; also needs `allow_download`. |
| `allow_extract` | bool | `true` | Allow `POST /api/fm/extract`. |
| `zip_max_mb` | int (MB) | `1024` | Max total uncompressed size for a zip/extract (bomb cap). |
| `zip_max_files` | int | `10000` | Max file count for a zip/extract. |
| `terminal_pty_url` | string (http/s) | `""` | Embed a self-hosted PTY server (ttyd/gotty/wetty) in a terminal modal. This claim alone enables the toolbar's terminal entry; empty → no terminal entry (FluxFiles ships no terminal of its own). Free. The WordPress plugin removes it from every token. |
| `pdf_tools_url` | string (http/s) | `""` | Embed a self-hosted PDF toolkit (Stirling-PDF) — shows a "PDF tools" button. Empty → no button. Free BYO-embed. |
| `office_url` | string (http/s) | `""` | Embed a self-hosted office suite (Collabora/OnlyOffice) for .docx/.xlsx/.pptx…; may carry a `{url}` placeholder substituted with the selected file's URL. Empty → no action. Free BYO-embed. |
| `esign_url` | string (http/s) | `""` | Embed a self-hosted e-signature tool (DocuSeal) for signing PDFs/docs; may carry a `{url}` placeholder substituted with the selected file's URL. Empty → no action. Free BYO-embed. |
| `about` | bool | `true` | `false` hides the UI's About entry (a sidebar-footer link opening a dialog with licence, third-party notices and docs links; it never shows a version number). Free. |
| `brand_name` | string | `""` | White-label product name shown instead of "FluxFiles" in the title, header, sign-in screen and About dialog. Plain text: tags/control chars stripped, trimmed, ≤ 60 chars, rendered via `textContent`. Free. |
| `brand_logo_url` | string (https) | `""` | Logo shown instead of the header icon (and in About). `https` only (`http` is mixed content inside an https UI), ≤ 2048 chars; `http:`/`javascript:`/`data:` etc. are dropped. The UI sends no `img-src` CSP, so it loads as-is. Free. |
| `accent_color` | string | `""` | Accent colour, strict `#RGB`/`#RRGGBB` (anything else dropped), applied as the `--ff-primary` CSS custom property. Free. |
| `show_hidden` | bool | `false` | Show dotfiles / hidden entries in listings. With `false`, any path with a dot-segment is refused (`403 path_denied`) everywhere a path is taken: list-by-path, `/content`, `/meta`, `/presign`, `/zip`, `/chmod`, upload (incl. tus/chunk), copy/move/rename (source **and** target), crop/watermark, restore, and every paid module (share, OCR, AI, C2PA, backup, versioning); zip extract skips dot-entries (e.g. `__MACOSX/._*`). Tenants that edit `.htaccess`/`.env` or deploy dotfiles need it on. |
| `pro_hints` | bool | `false` | Opt-in: show the locked "Pro" affordance for paid modules the token isn't allowed to use. Only ever renders when the server is **unlicensed** *and* the app is **not framed** (top-level `/public/`); on a licensed server the feature is hidden entirely instead, so an operator who deliberately withheld it is never advertised against. Default `false` since core 1.8.2 (it was `true` before), so the MIT standalone UI shows no upsell unless the operator asks for it. The WordPress plugin mints `false` (override via `fluxfiles_token_overrides`). UI-only; no endpoint behaviour changes. |

### 2.3 Storage, quota & upload
| Claim | Type | Unit | Default | Notes |
|---|---|---|---|---|
| `max_upload` | int | MB | `10` | Max size per uploaded file. |
| `max_storage` | int | MB | `0` | Total quota under the prefix. `0` = unlimited. The quota is checked before a write, without a lock, so N concurrent uploads can overshoot it by up to about (N-1) x `max_upload` (accepted: FluxFiles keeps no server-side state to serialise writers). Abandoned chunked uploads on S3/R2 are invisible to the quota until the multipart upload is aborted; see the bucket lifecycle rule in [DEPLOYMENT.md](../guides/DEPLOYMENT.md#quota-and-abandoned-uploads). |
| `max_files` | int | count | `0` | Total file count under the prefix. `0` = unlimited. |
| `allowed_ext` | string[]\|null | — | `null` | Lowercase, no dot. `null` = all non-dangerous types (dangerous always blocked). |
| `upload_collision` | enum | — | `rename` | `rename` (keep both) / `reject` (409) / `overwrite`. The only way to overwrite on upload: `force_upload=1` only skips the duplicate-content check, and `/import-url`'s `overwrite` follows this policy too. |
| `allow_presign_put` | bool | — | `true` | May this token mint a presigned **PUT** (`POST /api/fm/presign` with `method: "PUT"`)? A PUT URL cannot bind the body size, so its `size` is advisory. Set `false` to leave clients only `method: "POST"` — a form-upload policy the **bucket** enforces (`content-length-range`, exact key, extension-pinned `Content-Type`). Refused → `403 presign_put_disabled`. A PUT cannot sign `Content-Type` either, so every PUT-uploaded object is stored with a signed `Content-Disposition: attachment`; the client must send every entry of the returned `headers` verbatim. |
| `allow_chunk_upload` | bool | — | `true` | May this token use the chunked S3/R2 multipart routes (`/api/fm/chunk/*`)? A part's presigned PUT cannot bind its size, so core bounds the part numbers by the size declared at init and aborts the upload once the stored parts exceed it; an unfinished upload still holds its parts until it is completed or aborted, and quota never sees them. Set `false` to refuse the routes (`403 chunk_upload_disabled`), and add a bucket lifecycle rule `AbortIncompleteMultipartUpload`. `/chunk/presign` takes that `size` (without it, `max_upload` is the bound). |
| `media_posters` | bool | — | `false` | **Opt-in** (it runs Ghostscript/ffmpeg on every uploaded PDF/video). Render a poster thumbnail for uploaded **PDFs** (page 1, via Ghostscript) and **videos** (a frame ~1s in, via ffmpeg — mp4/m4v/mov/webm/mkv/avi) into the usual `_variants/<name>_thumb.webp`; listed as `poster` on the item. A no-op when the binaries aren't installed — and Ghostscript older than 10.05.0 counts as not installed (published `-dSAFER` bypasses). Both run with a minimal environment (no inherited secrets). ffmpeg runs with the demuxer forced from the extension and `-protocol_whitelist file`, so a disguised HLS/concat playlist can't make it fetch URLs or read local files. Not generated for direct-to-bucket uploads; withheld from preview-only (`allow_download=false`) tokens. |
| `strip_exif` | bool | — | `false` | Strip embedded metadata — EXIF (incl. **GPS position**, camera serial, timestamps), XMP, IPTC, PNG text chunks — from JPEG/PNG/WebP uploads. **Lossless** (container-level, pixels untouched, ICC colour profile kept) and keeps only the Orientation tag so photos don't display rotated. For JPEGs it also cuts everything after the main image's end-of-image marker (phone MPF secondary images such as HDR gain/depth maps, vendor trailers — each can carry its own GPS) and drops the MPF index. Vendor APPn blocks, JFXX thumbnails, FlashPix data and embedded C2PA/JUMBF manifests go too (stripping breaks a manifest's hash binding anyway, and it can carry its own EXIF assertion); JPEG keeps only JFIF, the ICC profile and Adobe APP14. PNG bytes after `IEND` and WebP bytes past the declared RIFF size are cut, and WebP keeps only its image chunks (`VP8`/`VP8L`/`VP8X`/`ALPH`/`ANIM`/`ANMF`/`ICCP`). Applies to `/upload`, `/import-url`, resumable `/tus` uploads, images inside a zip unpacked with `/extract`, and Intake portal uploads (the portal token forwards the claim — intake module ≥ v1.3.0); not to chunked/presigned direct-to-S3 uploads (the bytes never reach the server). HEIC/AVIF/TIFF are stored as-is. Files > 64 MB are skipped. The upload result carries `exif_stripped: true` when something was removed. Forced on in demo mode. |
| `dedupe_uploads` | bool | — | `false` | Refuse byte-identical re-uploads (SHA-256). Off = keep as a copy. |
| `variants` | object | px | — | Per-tenant WebP variant widths `{thumb,medium,large}` (16–8000). |

### 2.4 Rate limiting
| Claim | Type | Unit | Default | Notes |
|---|---|---|---|---|
| `rate_read` | int | req/min | `0` | `0` = inherit `FLUXFILES_RATE_LIMIT_READ`. |
| `rate_write` | int | req/min | `0` | `0` = inherit `FLUXFILES_RATE_LIMIT_WRITE`. |

### 2.5 On-demand images — WebP / AVIF / srcset (free; `GET /api/fm/img`)
| Claim | Type | Default | Notes |
|---|---|---|---|
| `webp_enabled` | bool | `true` | Expose `/api/fm/img` (image entries gain `img_base`). Requires a stream secret. Proxied by the Laravel/WordPress adapters too. |
| `webp_max_width` | int (px) | `2000` | Max resize width (clamped); bounds the cache-variant count. |
| `webp_default_quality` | int | `80` | Quality when omitted (snaps to 60/75/80/90). |
| `srcset_widths` | int[] (px) | `[320,640,768,1024,1366,1920]` | Responsive `srcset` ladder → `img_srcset`. |
| `srcset_sizes` | string | _(unset)_ | Emitted as `img_sizes` to pair with `img_srcset`. |

> Request-time params (not claims): `width`, `height`, `fit` (cover/contain), `dpr`
> (1/2/3), `quality`, `format` (`auto`→AVIF/WebP/original, or `avif`/`webp`).

### 2.6 Watermark — overlay (serve-time; free)
| Claim | Type | Default | Notes |
|---|---|---|---|
| `watermark_enabled` | bool | `false` | Overlay on `/api/fm/img`; forces preview-only. Source never modified. Only as private as the disk: on a web-served local root or a public bucket the original stays fetchable at its public URL. |
| `watermark_type` | enum | `text` | `text` or `logo`. |
| `watermark_text` | string | — | Text for `type=text`. |
| `watermark_logo_path` | string | — | Storage path to logo PNG for `type=logo` (missing → text fallback). |
| `watermark_position` | enum | `bottom-right` | `top-left`/`top-right`/`bottom-left`/`bottom-right`/`center`. |
| `watermark_opacity` | float | `0.6` | 0–1. |
| `watermark_font_size` | int (px) | `24` | 8–200 (text). |

> The **burn-in** watermark editor (`POST /api/fm/watermark`, permanent, with backup) is
> a separate free feature with no claim — it just needs `write`.

### 2.7 Media preview & streaming (free)
| Claim | Type | Unit | Default | Notes |
|---|---|---|---|---|
| `media_preview` | bool | — | `true` | Inline video/audio preview (else download link). |
| `preview_url_ttl` | int | s | `7200` | Presigned TTL for media (longer, so long videos don't 403). Cap 24h. |
| `max_preview_mb` | int | MB | `500` | Max media size eligible for inline preview. |
| `stream_token_ttl` | int | s | `3600` | TTL of the per-file stream token (gated local media, `FLUXFILES_LOCAL_PRIVATE`) and of the `/img` token in a listing's `img_base`. An `/img` token expires up to a quarter of the TTL (at most 15 min) early, never late: its start is rounded down so re-listing a folder returns the same URL. Proxied by the Laravel/WordPress adapters too. `0` or absent = `3600`. Core applies no other upper bound, so keep it as short as playback needs (the token is a bearer secret inside a URL). A token for a BYOB disk is capped at `1800` because it carries the encrypted disk config. |

### 2.8 Optimization (free/core; `POST /api/fm/optimize`)
| Claim | Type | Unit | Default | Notes |
|---|---|---|---|---|
| `allow_optimize` | bool | — | `false` | Opt-in (it replaces/deletes originals). 403 `optimize_forbidden` without it. |
| `auto_optimize` | bool | — | `false` | Recompress images → WebP on upload. |
| `optimize_quality` | int | 40–95 | `0` | WebP quality for `auto_optimize` and for `POST /optimize` when the request names none (lower values are raised to 40). `0` = default (82). |
| `optimize_keep_original` | bool | — | `false` | Keep the source (else replaced, needs `delete`). |
| `optimize_max_mb` | int | MB | `0` | Skip files larger than this. `0` = no limit. |
| `pdf_level` | enum | — | `ebook` | Ghostscript preset: `screen`/`ebook`/`printer`/`prepress`/`default`. Needs `gs` ≥ 10.05.0 on the server — absent or older → `501 pdf_unavailable`. |

> **External tools run with a minimal environment.** Ghostscript, ffmpeg,
> tesseract, c2patool and clamdscan are started with only `PATH`/`HOME`/`TMPDIR`/`LANG`
> (`ProcessEnv::minimal()`), never the PHP process's full environment — so
> `FLUXFILES_SECRET`, cloud keys and DB passwords are not visible to a tool that parses
> an untrusted upload.

### 2.9 AI auto-tag (free; BYO provider key)
| Claim | Type | Default | Notes |
|---|---|---|---|
| `ai_auto_tag` | bool\|null | `null` | `null` = inherit `FLUXFILES_AI_AUTO_TAG`; `true`/`false` overrides. |

### 2.10 URL import (free; off by default; `POST /api/fm/import-url`)
| Claim | Type | Unit | Default | Notes |
|---|---|---|---|---|
| `allow_url_import` | bool | — | `false` | Enable import-from-URL (SSRF-guarded). |
| `max_import_mb` | int | MB | `0` | Per-import size cap. `0` = default (50). |
| `import_url_allowlist` | string[] | host globs | — | Restrict to these hosts (e.g. `*.unsplash.com`). |
| `import_path` | string | path | — | Force imports into this path. |
| `import_rate_limit` | int | /min | `0` | `0` = inherit server default. |
| `import_concurrency` | int | — | `0` | Imports one user may run at the same time (per server); one more answers `429 rate_limited`. `0` = `FLUXFILES_IMPORT_CONCURRENCY`, else 3; at most 50. |

### 2.11 Usage dashboard (free; `GET /api/fm/usage`)
| Claim | Type | Unit | Default | Notes |
|---|---|---|---|---|
| `usage_cache_ttl` | int | s | `900` | Cache lifetime. `0` = default (900); `?refresh=true` bypasses the cache. |
| `usage_warning_threshold` | int | % | `70` | Quota % → `warning`. |
| `usage_critical_threshold` | int | % | `90` | Quota % → `critical`. |
| `usage_top_folders_count` | int | — | `10` | Largest folders returned. |
| `usage_folder_depth` | int | — | `1` | Folder grouping depth. |

The duplicate finder (`GET /api/fm/duplicates`, free) has no claim of its own — it needs `read` and shares the 2/min usage-refresh rate bucket.

### 2.12 BYOB (Bring Your Own Bucket)
| Claim | Type | Notes |
|---|---|---|
| `byob_disks` | object | AES-256-GCM-encrypted per-disk S3/SFTP credentials; decrypted only at runtime. Use `fluxfiles_byob_token()`. An `s3` disk's custom `endpoint` is SSRF-checked on **every** decode (`CredentialEncryptor::validate()`), and the resulting IP is pinned to the actual S3 connection (`CURLOPT_RESOLVE`) to close a DNS-rebinding TOCTOU window. This is **fail-closed**: an endpoint host that fails to resolve at all is rejected (`403 endpoint_unresolved`) rather than let through unpinned — an attacker can't bypass the pin by making DNS resolution fail on purpose. An `s3`/`sftp` disk's `public_url`, when set, may not use a scheme other than `http`/`https` (`400`). |

### 2.13 Paid-module gates (inert unless the module is installed + licensed)
| Claim | Type | Default | Module |
|---|---|---|---|
| `allow_share` | bool | `false` | Branded Share. WordPress: FluxFiles Pro sets it per role (Settings > FluxFiles > Paid features); a `fluxfiles_token_overrides` filter at the default priority wins. |
| `share_url_ttl` | int (s) | `60` | Lifetime of the presigned S3/R2 URL a share download redirects to. Clamped `[10, 300]`. On S3/R2 `max_downloads` counts **grants, not downloads** — a handed-out presigned URL stays fetchable until it expires, and this value bounds that window. Read at create time and baked into the share record. |
| `share_base_url` | string (http/s) | — | Public base the create response builds the recipient link from (e.g. `https://files.acme.com/public/share.html`). Non-http(s) dropped. Empty = the request origin + `/public/share.html` — i.e. derived from the `Host` header, so **set this explicitly behind a proxy/CDN** rather than trusting the forwarded host. The canonical recipient page is `GET /api/fm/share/page` (served by the `share` module, API base injected as `<meta name="fm-api-base">`); `/public/share.html` stays valid as a redirect stub to that page (query and hash are kept). |
| `share_preview` | bool | `true` | Allow the landing page to render an inline preview (images via `/api/fm/img`; PDFs only on uncapped shares — an `<iframe>` of the real bytes *is* a download). `false` = download-only. |
| `share_analytics` | bool | `false` | Log a per-event record (timestamp, view/download/unlock_fail, IP, user-agent) for a share, in addition to the existing `views`/`downloads`/`unlock_fails` counters. The IP is stored truncated (the /24 of an IPv4 address, the /48 of an IPv6 one). Off by default — it still persists visitor network data (privacy/compliance footprint), unlike the plain counters. Baked into the share record at create time, like `share_url_ttl`. |
| `share_brand_name` | string | — | Branded Share: display name shown on the landing page (and password-lock screen). Max 80 chars. Baked into the share record at create time, like `share_url_ttl`. |
| `share_brand_logo_url` | string (http/s) | — | Branded Share: logo image URL rendered on the landing page. Non-http(s) dropped. Operator hosts the file themselves (same BYO-embed model as `office_url`). |
| `share_brand_color` | string (hex) | — | Branded Share: accent color, e.g. `#7c3aed`. Must match `^#([0-9a-f]{3}\|[0-9a-f]{6})$`; anything else dropped. |
| `share_brand_link_url` | string (http/s) | — | Branded Share: link behind the brand name/logo on the landing page. Non-http(s) dropped. |
| `allow_intake` | bool | `false` | Intake / Upload Portals (public "send us your files" links). Portal uploads are bound by the operator token's `max_storage`/`max_files` and DLP-scanned when `allow_dlp_scan` is on. WordPress: FluxFiles Pro sets it per role, like `allow_share`. |
| `intake_base_url` | string (http/s) | — | Public base the intake create response builds the portal link from (e.g. `https://files.acme.com/public/intake.html`). Non-http(s) dropped. Empty = the request origin + `/public/intake.html` — i.e. derived from the `Host` header, so **set this explicitly behind a proxy/CDN**. Mirrors `share_base_url`: the canonical page is `GET /api/fm/intake/page` (served by the `intake` module); `/public/intake.html` stays valid as a redirect stub to that page. |
| `intake_analytics` | bool | `false` | Log a per-event record (timestamp, type `received`/`rejected`, IP, user-agent, reason, filename) for a portal, in addition to the existing `received`/`rejected` counters. Off by default — persists visitor IP addresses (privacy/compliance footprint), unlike the plain counters. Baked into the portal record at create time, like `intake_base_url`. |
| `intake_brand_name` | string | — | Intake branding: display name shown on the upload-portal landing page. Max 80 chars. Baked into the portal record at create time, like `intake_base_url`. |
| `intake_brand_logo_url` | string (http/s) | — | Intake branding: logo image URL rendered on the landing page. Non-http(s) dropped. Operator hosts the file themselves (same BYO-embed model as `office_url`). |
| `intake_brand_color` | string (hex) | — | Intake branding: accent color, e.g. `#7c3aed`. Must match `^#([0-9a-f]{3}\|[0-9a-f]{6})$`; anything else dropped. |
| `intake_brand_link_url` | string (http/s) | — | Intake branding: link behind the brand name/logo on the landing page. Non-http(s) dropped. |
| `allow_versioning` | bool | `false` | File version history (keep prior versions on overwrite; list/restore). |
| `versioning_max` | int | `10` | Prior versions kept per file (hard cap 100). `0` = default. Version bytes live in the disk's `_fluxfiles/versions/` store, **outside** the tenant's `prefix` and **not counted** against `max_storage` — the extra storage per file is bounded by `versioning_max` × `versioning_max_mb`, so keep both modest for quota-limited tenants. |
| `versioning_max_mb` | int (MB) | `25` | Skip versioning files bigger than this. `0` = default. |
| `allow_webhooks` | bool | `false` | Signed HTTP events on file changes (upload/delete/move…). |
| `webhook_url` | string (http/s) | — | Endpoint the signed event POST is sent to. Non-http dropped. |
| `webhook_events` | string[] | _(all)_ | Only these event names fire the webhook. Empty = all. |
| `webhook_secret_enc` | string | — | Per-tenant HMAC signing key (`X-FluxFiles-Signature`), **sealed**: AES-256-GCM under a key HKDF-derived from `FLUXFILES_SECRET` (info `fluxfiles-webhook-secret-enc`), exactly like BYOB credentials. Mint it by passing `webhook_secret` (option or `claims` map) to any builder: they all seal it into this claim; never write it by hand. The server decrypts at runtime. Empty = a key **derived** from `FLUXFILES_SECRET` (HMAC-SHA256 with a fixed info string, `WebhooksModule::effectiveSecret()`), never the raw server secret, since that also signs the main auth JWTs and the webhook receiver sees the signature by design. |
| `webhook_secret` | string | — | **Legacy, rejected.** A JWT is signed, not encrypted, so a plaintext key here is readable by the token holder (the browser), who could forge signed events. The core never uses it and the Webhooks module **fails closed**: no event is sent (logged) and `POST /api/fm/webhooks/test` answers `400 webhook_secret_insecure`. Re-mint with an up-to-date builder (it seals the key into `webhook_secret_enc`), or drop the claim to use the derived key. Receivers keep verifying `sha256=HMAC(body, key)` unchanged. |
| `notify_to` | string[] (or comma string) | `[]` | E-mail notices (Intake + Share modules): recipients the operator vouches for. At most 5; each must pass `FILTER_VALIDATE_EMAIL`, no CR/LF, ≤ 254 chars; lower-cased and de-duplicated, invalid entries dropped. **Empty = notices off.** Read only on the operator token at `POST /api/fm/intake` / `POST /api/fm/share` and sealed into the record (AES-256-GCM, bound to the record); never forwarded into a portal or share token. Needs a mail transport (`FLUXFILES_MAIL_TRANSPORT`). |
| `notify_recipient_domains` | string[] | `[]` | Domains (≤ 10) whose addresses the create body's `notify.to` may add as extra per-record recipients. Empty = the body may only pick a subset of `notify_to`. |
| `notify_events` | string[] | _(all)_ | Filter over `intake_received`, `intake_full`, `intake_expiring`, `intake_receipt`, `share_first_download`, `share_exhausted`, `share_expiring`, `share_expired`, and for document requests `intake_request`, `intake_reminder`, `intake_overdue`, `intake_complete`. Unknown names dropped. Empty = all (like `webhook_events`). |
| `notify_locale` | string | — | Notice language, one of the 16 shipped locales. Else the create body's `locale`, else `en`. |
| `notify_from_name` | string | `FLUXFILES_MAIL_FROM_NAME` | Display name on notices, max 80 chars, control chars stripped. The **address** is `FLUXFILES_MAIL_FROM` (a domain verified with the provider); through `wp_mail` / Laravel mail it is the site's / app's own sender unless `FLUXFILES_MAIL_FROM` is set. |
| `notify_reply_to` | string (e-mail) | — | Reply-To on submitter receipts, so a sender can reply to the operator. Validated like `notify_to`. |
| `notify_app_url` | string (http/s) | — | Optional "open in your file manager" link in owner notices; `{path}` is replaced with the URL-encoded tenant-relative folder or file. Non-http(s) dropped. Rendered only, never fetched. |
| `notify_timezone` | string | — | Time zone the times in notices are written in, shown as `(GMT+7)`: an IANA name (`Asia/Ho_Chi_Minh`) or a fixed offset (`+07:00`). Invalid dropped. Sealed into the record with the other notice settings. Else `FLUXFILES_NOTIFY_TIMEZONE`, else UTC. WordPress and Laravel send the site / app zone themselves. |
| `notify_batch_window` | int (s) | `600` | Quiet period before an intake digest is sent (a multi-file drop is one e-mail). Clamped `[60, 3600]`. |
| `notify_include_names` | bool | `true` | `false` = owner notices carry counts and sizes only (filenames can be personal data and pass through a third-party mail provider). |
| `intake_notify_receipt` | bool | `false` | Show an optional "e-mail me a receipt" field on the portal page and send `intake_receipt` to the submitter: count, size and time only, never filenames or links. |
| `intake_request_any_recipient` | bool | `false` | Document requests (Intake): the operator may enter **any** client e-mail at create, and that client receives the request link, reminders before the due date and a "received everything" note. Off: the client address must pass `notify_to` / `notify_recipient_domains`. Capped per address and per portal; never stranger-triggered. |
| `allow_ai_vision` | bool | `false` | AI Vision (BYO-key): bg-remove/upscale/smart-crop, with an operator UI (detail panel + context menu + action sheet). Gates `POST /api/fm/ai-vision`. Proxied by the Laravel/WordPress adapters too. |
| `allow_ocr` | bool | `false` | OCR. Gates `POST /api/fm/ocr` (needs `read` and `allow_download`), with an operator UI panel (language picker, copy, "save as caption"). Images only (no PDF); bounded by `max_upload` and by `FLUXFILES_OCR_MAX_MEGAPIXELS` before tesseract runs. Proxied by the Laravel/WordPress adapters too. |
| `allow_virus_scan` | bool | `false` | Virus scan (Enterprise). Scans **upload** (incl. `/import-url` and resumable `/tus`), **code-editor save**, **each zip-extract entry** and **copy / cross-disk copy / cross-disk move** (the stored source is scanned, then written from the scanned bytes) before the bytes are written; infected → `422 virus_detected` (audited as `virus_blocked`), nothing stored. **Fail-closed:** with the claim on, a missing/unlicensed module or an unreachable engine refuses the write (`501`/`402`/`403`) rather than storing unscanned — so only set it where a scanner is actually configured. Also gates the on-demand `POST /api/fm/virus/scan` (scan an already-stored file; read-only, never deletes) and its operator UI. Engine: local ClamAV, else `FLUXFILES_VIRUSTOTAL_KEY` (SHA-256 lookup, bytes never leave). **Not covered:** S3 multipart chunk upload and presigned PUT/POST — those bytes go browser→S3 and never reach the app, so those routes return `409 virus_unscannable` while the claim is on. |
| `allow_backup` | bool | `false` | Backup Bridge. Gates `POST /api/fm/backup`, with an operator UI (folder → another of the token's disks). Proxied by the Laravel/WordPress adapters too. |
| `allow_c2pa` | bool | `false` | C2PA provenance (Enterprise). Gates `POST /api/fm/c2pa` (verify) and `POST /api/fm/c2pa/sign`. c2patool runs with network access disabled (no remote-manifest or OCSP fetch — an uploaded asset could otherwise make the server request an internal URL); signing keeps only the manifest's `ta_url` timestamp host reachable. Needs a c2patool with `--settings` (else `501`), and the operator's `~/.config/c2pa/c2pa.toml` is not read. Proxied by the Laravel/WordPress adapters too. |
| `allow_audit_export` | bool | `false` | Audit Export (Enterprise). Gates `GET /api/fm/audit/export` (streams NDJSON/CSV), `GET /api/fm/audit/verify` (HMAC-chain tamper check — unscoped token only), `POST /api/fm/fixity/check` (SHA-256 integrity baseline in `_fluxfiles/fixity.json`) and `POST /api/fm/audit/purge` (also requires an unscoped/admin token — see below). All need the `audit` perm. Proxied by the Laravel/WordPress adapters too. `/audit/verify` and `/fixity/check` are implemented by the `audit-export` module; core routes, gates and audits them, and carries no implementation of its own: an `audit-export` older than 1.1.0 answers `501 module_update_required`. |
| `audit_retention_days` | int (days) | `0` | Default cutoff for `/api/fm/audit/purge` when the request body omits an explicit `before`. `0` = no default — purge then requires an explicit `before`, or it returns `400 audit_purge_no_cutoff`. Purely a default; never triggers an automatic/background purge. |
| `audit_reads` | bool | `false` | Also audit file **reads**: `content_read` (code-editor `GET /api/fm/content`) and `stream_read` (first request of a gated-local/SFTP `/api/fm/stream` playback — seeks are not logged). Off by default because a busy gallery/player would dominate the log. Writes, `zip_download`, `presign_get`/`presign_put` and `access_denied` are **always** audited. Not covered: bytes fetched straight from a static/presigned URL (public local disk, S3/R2) — use the bucket's own access logs. |
| `allow_dlp_scan` | bool | `false` | DLP / PII detection on write (Enterprise). Scans **upload**, **code-editor save**, **each zip-extract entry** and **copy / cross-disk copy / cross-disk move** before the bytes are written; a detected entity above `dlp_min_score` → `422 pii_detected` (audited as `dlp_blocked`), nothing stored. **Fail-closed** like `allow_virus_scan`: with the claim on, a missing/unlicensed module or an unreachable engine refuses the write (`501`/`402`/`403`) rather than storing unscanned. Engine: self-hosted [Microsoft Presidio](https://microsoft.github.io/presidio/) (`FLUXFILES_DLP_ENDPOINT`); 501 `dlp_unconfigured` when unset. **Not covered:** S3 multipart chunk upload and presigned PUT/POST — those routes return `409 dlp_unscannable` while this claim is on, since those bytes go browser→S3 and can never be scanned. Never leaks raw matched text/offsets/counts — only deduped entity-type names reach the error response and the audit log. Proxied by the Laravel/WordPress adapters too. Zero-width/format characters are stripped and text is NFKC-normalised before scanning (DLP module >= 1.1.0). |
| `dlp_entity_types` | string[] or null | _(PII set)_ | Allowlist of Presidio entity types (e.g. `US_SSN`, `CREDIT_CARD`, `EMAIL_ADDRESS`, or `PERSON` if you want names blocked) that trigger a block. Uppercased, `[A-Z_]+`-filtered. Unset/empty = the DLP module's default PII set: `EMAIL_ADDRESS`, `PHONE_NUMBER`, `CREDIT_CARD`, `IBAN_CODE`, `US_SSN`, `US_ITIN`, `US_PASSPORT`, `US_DRIVER_LICENSE`, `US_BANK_NUMBER`, `UK_NHS`, `UK_NINO`, `IP_ADDRESS`, `CRYPTO`, `MEDICAL_LICENSE` (narrowed to what the analyzer supports for `FLUXFILES_DLP_LANGUAGE`, via `/supportedentities`; if nothing overlaps the write is refused with `502`, fail-closed; not Presidio's full set, so prose such as PERSON/LOCATION/DATE_TIME is not blocked; DLP module >= 1.1.0). |
| `dlp_scan_extensions` | string[] | `txt,csv,tsv,json,ndjson,log,md,yaml,yml,xml,html,htm,sql` | Extensions eligible for scanning (dot/case stripped). Anything else is **skipped, not blocked** — checked in core before the module is invoked, so an engine outage never blocks an ineligible upload (e.g. a `.jpg`). |
| `dlp_max_scan_kb` | int (KB) | `2048` | Files larger than this are **skipped, not blocked** (same eligibility pre-filter as above). Clamped `[16, 51200]`. `0` = default. |
| `dlp_min_score` | float | `0.6` | Minimum Presidio confidence score (0–1) for a match to count as a detection. Clamped `[0, 1]`. `0` = default. |
| `retention_rules` | `{path, days, action}[]` | `[]` | Retention policy (legal-hold module). Each rule: files under `path` (relative to the tenant root, `''` = everything) not modified for `days` days are moved to trash (`action: "trash"`, default, restorable) or permanently deleted (`"delete"`) by `POST /api/fm/retention/run` (`dry_run` defaults to true — report only; only an explicit false (`false`, `0`, or the string `0`/`false`/`no`/`off`, trimmed, any case; floats like `0.0` do not count) runs live, anything else, including a missing, empty or unrecognised value, is a dry run). Up to 20 rules; **legal holds always win** (held files are reported, never touched, and do not count toward the cap, legal-hold 1.2.2+); needs the `audit` + `delete` permissions; ≤ 500 files acted on per call. Nothing runs on its own — call it from your scheduler. `/retention/run` is implemented by the `legal-hold` module; core only routes and audits it, and carries no sweep of its own: a `legal-hold` older than 1.2.0 answers `501 module_update_required`. |
| `allow_legal_hold` | bool | `false` | Legal hold / retention (Enterprise) — gates **placing/releasing** a hold: `POST /api/fm/hold` (place, requires `audit` perm + a non-empty `reason`), `POST /api/fm/hold/release`, `GET /api/fm/hold/list`, and `POST /api/fm/retention/run`. **Enforcement is free/core and license-independent**: once a hold exists, `delete`/`trash`/`rename`/`move`/`cross-move`/`trash/purge`/`trash/empty` on the held path (or an ancestor/descendant of it) are blocked with `403 legal_hold_active` even if this module is uninstalled or unlicensed — see `FileManager::assertNoActiveHold()` — and so is every in-place mutation of an existing held file (overwrite upload, chunk/presign/tus onto an existing key, `/content` PUT, `/chmod`, watermark burn/remove, extract-overwrite, `/optimize`, metadata edits, module writes). A new file inside a held folder is still allowed. Visibility (`on_hold` in `/list`, `GET /api/fm/hold/status`) is also free/core, gated only by the ordinary `read` perm; the hold's `reason`/`placed_by`/`placed_at` are additionally hidden from a caller without the `audit` perm. `copy`/`cross-copy` are NOT blocked (a hold protects the original, not derivative copies). A hold on the disk root (`path` `""`, `"/"` or `"."`) covers the whole disk, and a scoped token's hold on its own prefix root covers that prefix; only a token whose scope is at least as broad can release it. Delete/trash/rename/move/cross-move of the disk root itself is refused (`403 root_forbidden`) regardless of holds; any active hold also blocks an operation on the root. Proxied by the Laravel/WordPress adapters too. |

> The `edition` preset (`pro`/`studio`/`enterprise`; the `agency` alias of `pro` was removed in 2.0, an unknown edition throws) defaults some of these on;
> an explicit claim always wins. The **license** still gates the actual code — and for
> the two **fail-closed** claims (`allow_virus_scan`, `allow_dlp_scan`) a missing module
> or engine means writes are *refused*, not silently unscanned. For that reason **no
> edition preset turns them on** (not even `enterprise`): enable them explicitly with
> their own option or the `claims` map, only where the engine is configured. (Earlier
> releases had the `enterprise` preset include both, so every upload was refused without
> ClamAV/Presidio or after a licence lapse.)

### 2.14 Static SFTP disk config keys (`config/disks.php` / BYOB `byob_disks`)

Not JWT claims — set per disk, either in the static `config/disks.php` SFTP
block (env-var-driven) or inside an encrypted BYOB `byob_disks` entry (same
fields, `CredentialEncryptor` doesn't allowlist config keys).

In the WordPress plugin these are the *Settings → FluxFiles → Cloud → SFTP* fields (`fluxfiles_sftp_*` options); the host is SSRF-checked on save and `allow_chmod` stays forced `false`.

| Key | Type | Default | Notes |
|---|---|---|---|
| `host_fingerprint` | string | `""` | Colon-hex fingerprint(s) (comma-separated) pinning the expected host key. Empty = trust any host key. |
| `require_host_key` | bool | `false` | Fail closed (`sftp_host_key_required`) if `host_fingerprint` isn't also set. |
| `strict_algorithms` | bool | `false` | Modern-only KEX/cipher/MAC/host-key allowlist (`DiskManager::modernSshAlgorithmLists()`). |

Generic disk key (any disk type, set by a host adapter in its disk config):

| Key | Type | Default | Notes |
|---|---|---|---|
| `hidden_files` | string[] | unset | Exact, case-sensitive disk-root keys the adapter wrote itself (the WordPress plugin lists `.htaccess` and `index.php`). They are never listed, searched, counted in quota/usage or walked by the indexer, while a same-named file in a subfolder stays a normal file. |

---

## 3. Static disk environment

These server-side values define the built-in `local`, `s3`, `r2`, and optional
`sftp` disks in `packages/core/config/disks.php`; they are not JWT claims. Treat
credentials and private keys as secrets. A token still needs to grant the disk
name through `disks` before a user can access it.

| Disk | Environment variables | Defaults / notes |
|---|---|---|
| Local | `FLUXFILES_LOCAL_PRIVATE` | `false`. The local root is `storage/uploads`; private mode requires that root not be static-served. |
| S3 / S3-compatible | `AWS_DEFAULT_REGION`, `AWS_BUCKET`, `AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY`, `AWS_ENDPOINT`, `AWS_VISIBILITY`, `AWS_PUBLIC_URL`, `AWS_URL_TTL` | Region defaults to `ap-southeast-1`; visibility defaults to `private`; URL TTL defaults to 3600 seconds. Set `AWS_ENDPOINT` for MinIO/Spaces-compatible storage. |
| Cloudflare R2 | `R2_ACCOUNT_ID`, `R2_BUCKET`, `R2_ACCESS_KEY_ID`, `R2_SECRET_ACCESS_KEY`, `R2_VISIBILITY`, `R2_PUBLIC_URL`, `R2_URL_TTL` | Uses R2's S3-compatible endpoint; visibility defaults to `private`; URL TTL defaults to 3600 seconds. |
| SFTP | `SFTP_HOST`, `SFTP_PORT`, `SFTP_USERNAME`, `SFTP_PASSWORD`, `SFTP_PRIVATE_KEY`, `SFTP_PRIVATE_KEY_PASSPHRASE`, `SFTP_ROOT`, `SFTP_HOST_FINGERPRINT`, `SFTP_REQUIRE_HOST_KEY`, `SFTP_STRICT_ALGORITHMS` | The disk exists only when `SFTP_HOST` is set. Prefer a pinned host fingerprint and enable `SFTP_REQUIRE_HOST_KEY` once configured. Key auth wins if both key and password are supplied. |
| Disk config location | `FLUXFILES_DISKS_CONFIG` | Unset/empty = the package's `config/disks.php`. Set to an **absolute path** to a PHP file that returns the disks array (e.g. `/home/web/fluxfiles-config/disks.php`) and that file **replaces** the package's one entirely (it does not merge); `require` the package's own `config/disks.php` from yours if you want the defaults and then adjust them. Use it for `composer require` installs, where edits to `vendor/fluxfiles/fluxfiles/config/disks.php` are lost on `composer update`. A path that is missing, unreadable or does not return an array is an error (API: HTTP 500; CLI: message on stderr and exit 1), never a silent fallback to the default `local` disk. Server environment only: no JWT claim or request can set it. Read by the API, `bin/fluxfiles` and `scripts/*.php`; the Laravel and WordPress adapters keep their own disk config. |

See [`DEPLOYMENT.md`](../guides/DEPLOYMENT.md) for web-server rules, especially the
private-local-media requirement.

---

## 4. Server env vars (server-wide)

> **Where values come from.** The standalone app and the CLI tools (`api/index.php`, `bin/fluxfiles`, `scripts/*.php`) read both real environment variables (php-fpm `env[...]`, Kubernetes, systemd, `php -S`) and the `.env` file. A non-empty real env var wins over `.env`, and `.env` fills in whatever the environment doesn't set. Only names starting with `FLUXFILES_`, `AWS_`, `R2_` or `SFTP_` are read from the environment. This works whatever PHP's `variables_order` is set to (`\FluxFiles\EnvBootstrap`, since core 0.2.112).

> **WordPress:** the module engine variables below (`FLUXFILES_AIVISION_*`, `FLUXFILES_DLP_*`, `FLUXFILES_C2PA_MANIFEST`, `FLUXFILES_VIRUSTOTAL_*`, `FLUXFILES_CLAMSCAN_TIMEOUT`, `FLUXFILES_OCR_MAX_MEGAPIXELS`, `FLUXFILES_WEBHOOK_ALLOW_INTERNAL`, `FLUXFILES_LEGAL_HOLD_MAX_ACTIVE`) have no settings screen in the free WordPress plugin or in FluxFiles Pro, and are not read from `wp-config.php` constants. Set them as real environment variables.

| Env var | Default | Notes |
|---|---|---|
| `FLUXFILES_SECRET` | — | **Required.** HS256 signing secret (**≥ 32 bytes**) — also used for stream/img per-file tokens and (HKDF-derived) the audit-log HMAC chain. |
| `FLUXFILES_STORAGE_PATH` | — | Runtime-state dir for server-local state that is NOT per-disk: the rate-limit counters (`rate_limit.d/`, with `rate_limit.json` as their reset marker), resumable-upload staging (`tus/`), metadata write locks (`locks/`), the refreshed licence key (`license/`), and the SSO OIDC discovery/JWKS cache (`fluxfiles-sso-cache/`). When **unset**, all but the last default to `packages/core/storage/`, while the SSO cache defaults to the system temp dir (`sys_get_temp_dir()`), because `packages/core/storage` sits inside the served document root. When set, everything lives under it — keep it outside the web root. **Not** the local disk root, which `config/disks.php` sets separately (`FLUXFILES_LOCAL_ROOT`, default `storage/uploads/`). On a multi-node deployment, `tus/` must be shared (or use sticky sessions). **Composer install:** when core runs from `vendor/`, this and `FLUXFILES_LOCAL_ROOT` must resolve outside `vendor/` (`composer update` replaces the package folder); otherwise `fluxfiles serve`, `fluxfiles doctor` and the API refuse to start (`storage_inside_vendor`). |
| `FLUXFILES_HIDDEN_NAMES` | — | Comma-separated file or folder names to hide, e.g. `_thumbs,Thumbs.db,__MACOSX`. Exact name at any depth, case-insensitive, no wildcards. They are left out of listings, search and the usage folders; upload, new folder, rename, move and copy to such a name are refused (`name_hidden`); zip extraction skips them. Applies to every token, whatever `show_hidden` says. **Not access control:** the files stay reachable by path or URL, count against the quota, go into folder zips and move or are deleted with their folder. A token's own path prefix is never judged. In WordPress set it as a real environment variable. |
| `FLUXFILES_LOCAL_ROOT` | `packages/core/storage/uploads` | Folder of the `local` disk in the package's `config/disks.php`, and the folder core's demo-mode sandbox purge sweeps. The Laravel adapter reads it too (its own default is under `storage_path()`). A custom `FLUXFILES_DISKS_CONFIG` file decides the root itself. When core runs from Composer's `vendor/`, the root of every `local` disk must lie outside `vendor/` (see `FLUXFILES_STORAGE_PATH`). |
| `FLUXFILES_LOCAL_URL` | `/storage/uploads` | Public URL base of the `local` disk in the package's `config/disks.php` (path or absolute URL). Set it together with `FLUXFILES_LOCAL_ROOT` and make the web server serve that folder there (deny `_fluxfiles/`). `router.php` (`fluxfiles serve` / `php -S`) serves a path-only URL from the disk's configured root, with `_fluxfiles/` denied, unless `FLUXFILES_LOCAL_PRIVATE=true`; it never serves an absolute URL or a path under `/api`, `/public`, `/assets` or `/tests`. Not read by the Laravel or WordPress adapters. |
| `FLUXFILES_LOCK_PATH` | `<FLUXFILES_STORAGE_PATH>/locks` | Directory for the host-local lock files that order metadata writes on S3/R2/SFTP disks (one per storage location). Falls back to the system temp dir. `off` disables these locks. A host that registers its own lock directory (`TempDir::useLockHost()`; the WordPress plugin uses `<storage>/locks` under `wp_upload_dir()`) takes precedence over this path. A request waits at most 30 s for a lock, then writes without it and logs a warning. It orders the workers of ONE app server; several servers writing one bucket need `FLUXFILES_STORAGE_BACKEND=db` (see DEPLOYMENT.md). |
| `FLUXFILES_STORAGE_BACKEND` | `json` | `json` (unchanged default — metadata/search/folder-index/audit/trash live per-disk in `_fluxfiles/*.json`, which travels with user storage) or `db` (that per-disk data lives in the configured database instead — one switch drives `MetadataRepositoryInterface`). **Rate limits are the one exception**: they always live server-side under `rate_limit.d/` (one small file per user and action) at `FLUXFILES_STORAGE_PATH` (not per-disk, not under `_fluxfiles/`) when `json`, or via `RateLimiterStorageInterface`'s DB implementation when `db` — this switch affects both. Quota **enforcement** always uses a live storage scan regardless of this setting: one walk per write yields both the `max_storage` and `max_files` figures, and no cached value is ever consulted. Only the `/quota` storage meter may show a figure up to 120 s old (`<prefix>/_fluxfiles/quota.json`, refreshed by the meter and the usage dashboard walks, and by each successful write that a `max_storage`/`max_files` limit already walked for; never read by enforcement). |
| `FLUXFILES_INDEX_WARN_MB` | `5` | JSON backend only: when the disk-wide metadata index (`_fluxfiles/index.json`) passes this size, the server logs a warning (at most once an hour per disk) and the standalone usage dashboard shows unscoped (operator) tokens a banner suggesting `FLUXFILES_STORAGE_BACKEND=db` (the Laravel/WordPress proxies log only). Every list page reads the whole index and every write rewrites it — see *Large libraries* in `docs/guides/DEPLOYMENT.md`. `0` turns the warning off. |
| `FLUXFILES_DB_DSN` | — | PDO DSN for the `db` backend, e.g. `sqlite:/var/www/fluxfiles/storage/fluxfiles.sqlite3`, `mysql:host=127.0.0.1;dbname=fluxfiles;charset=utf8mb4`, `pgsql:host=127.0.0.1;dbname=fluxfiles`. Required when `FLUXFILES_STORAGE_BACKEND=db`. |
| `FLUXFILES_DB_USER` / `FLUXFILES_DB_PASSWORD` | — | Credentials for `FLUXFILES_DB_DSN` (ignored for SQLite). |
| `FLUXFILES_DB_AUTO_MIGRATE` | `false` | `true` runs pending core migrations automatically on boot (dev convenience). Production should run `php scripts/fluxfiles-migrate.php` explicitly during deploy. |
| `FLUXFILES_DB_S3_BREADCRUMB` | `true` | On an S3/R2 disk with `backend=db`, write the `x-amz-meta-fluxfiles-id` breadcrumb (`docs/design/DB-STORAGE-MIGRATION-DESIGN.md` §8) on first save. `false` skips the extra `CopyObject` entirely, accepting the full raw-tooling migration risk. |
| `FLUXFILES_ALLOWED_ORIGINS` | — | CORS allow-list for the embed. |
| `FLUXFILES_FRAME_ANCESTORS` | — | CSP `frame-ancestors` source list for `/public/` (clickjacking). The same `Content-Security-Policy` header always carries `base-uri 'none'; form-action 'self'`. Falls back to `'self' <FLUXFILES_ALLOWED_ORIGINS>` when unset; **when neither is set no header is sent and any site may frame the UI** — set one of the two in production. `X-Frame-Options` is not sent alongside (it has no multi-origin form). Exception: when the page carries a demo token (`FLUXFILES_DEMO`) or an SSO login (`FLUXFILES_SSO_ENABLED`) and neither is set, `frame-ancestors 'self'` is sent. |
| `FLUXFILES_DEV_TOKEN_URL` | `false` | **Local testing only.** Lets the standalone `/public/index.html?token=<JWT>` boot from the query string (the token is then in access logs and browser history). Unset, the page ignores and strips `?token=` and shows the auth screen; embeds (SDK/adapters, `postMessage`) and the server-injected boot are unaffected. `FLUXFILES_DEBUG=1` implies it. |
| `FLUXFILES_DEBUG` | `false` | Serve the readable `fm.js` / `fm.css` instead of the pre-minified `fm.min.js` / `fm.min.css` (core, Laravel, WordPress). Rebuild the minified pair with `bash scripts/build-ui.sh`. |
| `FLUXFILES_LOCALE` | `en` | Default UI locale. |
| `FLUXFILES_RATE_LIMIT_READ` / `_WRITE` | 60 / 10 | Per-user req/min defaults (claims override). A scoped token's bucket is its user plus a hash of its `prefix`, so two tenants that both have user "1" do not share one; the same key in core, Laravel and WordPress (`RateLimiterFactory::keyFor()`). WordPress also reads the `fluxfiles_rate_limit_read` / `_write` filters (at least 1). |
| `FLUXFILES_OPTIMIZE_BUDGET_SECONDS` | `25` | Wall-clock budget for one batch `POST /api/fm/optimize`. Once spent, no further file is started; the response carries `truncated: true` and `remaining` (the paths not yet done) for the client to send again. `0` = no budget. |
| `FLUXFILES_TUS_RATE_LIMIT` | `600` | Resumable-upload (`/api/fm/tus`) PATCH/HEAD requests/min per user — its own bucket, since one large file is hundreds of chunks and the general write limit (10/min) would stall it. Creating an upload still counts against the write bucket. |
| `FLUXFILES_IMG_RATE_LIMIT` | `120` | `/api/fm/img` requests/min that resize an image or send the original, keyed on the image token's `sub`. Answers from the cache count against `FLUXFILES_THUMB_RATE_LIMIT` only. Its own bucket because `/img` authenticates on a per-file token, not the main JWT, so it never reaches the read limiter above — and its width/height/quality/format/dpr axes would otherwise let a caller fill a tenant's `_variants/` cache. `0` disables the bucket. |
| `FLUXFILES_THUMB_RATE_LIMIT` | `1200` | Every `/api/fm/img` request, and `/api/fm/stream` requests for a stored thumbnail (`_variants/*.webp`), per minute and `sub`. High because a grid page shows up to 200 of them. `0` disables the bucket. |
| `FLUXFILES_STREAM_RATE_LIMIT` | `300` | `/api/fm/stream` requests/min (stored thumbnails excluded), keyed on the stream token's `sub`. Higher than `/img` because a seeking `<video>` fires one Range request per seek. `0` disables the bucket. |
| `FLUXFILES_LOCAL_PRIVATE` | `false` | Serve local media through `/api/fm/stream` (token-gated) instead of static URLs. |
| `FLUXFILES_XACCEL` | — | nginx `X-Accel-Redirect` internal location for the stream fast-path. WordPress: define it as a `wp-config.php` constant; FluxFiles Pro seeds it (as it does the `FLUXFILES_SHARE_*` / `FLUXFILES_INTAKE_*` limits). |
| `FLUXFILES_AI_PROVIDER` | — | AI vision/tagging provider (server-side; BYO key). `claude`/`anthropic`, `gemini`/`google`, `openai`, `openrouter`, `groq`, `mistral`, `xai`/`grok`, `ollama`, or `compatible` for any other OpenAI-compatible endpoint. Empty = disabled. |
| `FLUXFILES_AI_API_KEY` | — | Key for that provider. Empty is fine for a keyless local endpoint (Ollama). |
| `FLUXFILES_AI_MODEL` | provider default | Vision model override. Required with `compatible`. |
| `FLUXFILES_AI_BASE_URL` | provider default | API base-URL override — self-hosted Ollama/LiteLLM/vLLM or a corporate gateway. Required with `compatible`. |
| `FLUXFILES_AI_AUTO_TAG` | `false` | Default for `ai_auto_tag` (claim overrides). |
| `FLUXFILES_AIVISION_PROVIDER` | `removebg` | AI Vision (paid) provider: `removebg` (bg-removal only) or `http` (generic self-hosted endpoint). |
| `FLUXFILES_AIVISION_KEY` | — | API key for the AI Vision provider (BYO key). |
| `FLUXFILES_AIVISION_ENDPOINT` | — | Endpoint URL, required when `FLUXFILES_AIVISION_PROVIDER=http`. Operator-trusted (server env, not user input) — no SSRF guard. |
| `FLUXFILES_AIVISION_TIMEOUT` | `60` | AI Vision provider request timeout (seconds, clamped to 1-300; 0 or invalid = 60). |
| `FLUXFILES_AIVISION_MAX_RESPONSE_MB` | `64` | AI Vision (paid) cap on the provider response body, in MB (`0` = default). A larger body aborts the transfer with `502 aivision_provider_error`. A JSON base64 reply is about 1.33x the image. PHP `memory_limit` should be about 2x the response for a raw image reply, or about 4x the image for a JSON base64 reply, plus about 20 MB (the source image is streamed from disk, not held in memory). |
| `FLUXFILES_AIVISION_MAX_MEGAPIXELS` | `100` | AI Vision (paid) refuses a returned image larger than this many megapixels (checked from the header, before it is written). A x4 upscale of a 2000x1500 photo is 48 MP. |
| `FLUXFILES_AIVISION_MAX_SIDE_PX` | `16384` | AI Vision (paid) refuses a returned image wider or taller than this many pixels. |
| `FLUXFILES_DLP_ENDPOINT` | — | DLP/PII scanner endpoint for the paid DLP module. Required when DLP scanning is enabled for a token. |
| `FLUXFILES_DLP_LANGUAGE` | `en` | Language code sent to the DLP scanner with each analyze request. |
| `FLUXFILES_DLP_TIMEOUT` | `10` | DLP scanner request timeout (seconds, minimum 1). |
| `FLUXFILES_DLP_TOTAL_TIMEOUT` | `45` | Overall time budget (seconds, minimum 1) for one DLP scan across all of its engine calls (the `/supportedentities` lookup plus every analyze chunk). Each call is limited to the smaller of `FLUXFILES_DLP_TIMEOUT` and the time left; when the budget runs out the write is refused with `502 dlp_engine_unavailable` (fail-closed). Keep it below your web server's request timeout (e.g. a 60 s fastcgi timeout). DLP module >= 1.1.0. |
| `FLUXFILES_C2PA_MANIFEST` | — | Path to the C2PA (paid) signing manifest JSON (claim_generator + cert/key). Empty → `501 c2pa_unconfigured`. |
| `FLUXFILES_VIRUSTOTAL_KEY` | — | VirusTotal API key — cloud fallback for the Virus module (paid) when local ClamAV isn't installed. SHA-256 lookup only; bytes never leave the server. |
| `FLUXFILES_VIRUSTOTAL_TIMEOUT` | `20` | VirusTotal request timeout (seconds). |
| `FLUXFILES_CLAMSCAN_TIMEOUT` | `60` | Local ClamAV (`clamdscan`) subprocess timeout (seconds). An unresponsive engine is killed and the write refused (fail-closed) rather than hanging the request forever. `clamdscan` is called with `--fdpass`; set `AlertExceedsMax yes` and `AlertEncrypted yes` in clamd.conf so oversized/encrypted archives are not reported clean. |
| `FLUXFILES_CLAMAV_MAX_MB` | `0` (off) | Virus (paid): refuse files over this size with `413 virus_unscannable`. ClamAV reports a file over its own `MaxFileSize` as clean unless `AlertExceedsMax` is on; set this to clamd's `MaxFileSize` when you cannot turn that on. |
| `FLUXFILES_OCR_MAX_MEGAPIXELS` | `40` | OCR (paid) refuses images larger than this many megapixels (`413 ocr_too_large`) before tesseract runs. |
| `FLUXFILES_IMPORT_ALLOW_SVG` | `false` | Allow SVG via URL import. |
| `FLUXFILES_IMPORT_MAX_MB` / `_RATE_LIMIT` / `_TIMEOUT` / `_CONCURRENCY` | `50` / `10` / `30` / `3` | URL-import server defaults: MB per import, imports/min, seconds per fetch, imports one user may run at the same time. |
| `FLUXFILES_SSRF_ALLOW_HOSTS` | — | SSRF allow-list (BYOB + import), comma-separated `host` or `host:port`. Read by core and both adapters (WordPress also accepts it as a `wp-config.php` constant). A `host:port` entry matches that port only, and a listed name bypasses the `.local`/`.internal` block for SFTP and BYOB S3 endpoints. Waives the **pre-connect** public-IP requirement for those hosts only — the legit case is an SFTP/S3 endpoint on the operator's own private network. The post-connect DNS-rebinding backstop stays on for every fetch and is scoped to the addresses the allowlisted host actually resolved to, so listing one private host does not disarm SSRF protection for other tenants or other URLs. |
| `FLUXFILES_WEBHOOK_ALLOW_INTERNAL` | `false` | Opt out of the Webhooks (paid) SSRF policy — allows loopback/RFC1918/cloud-metadata targets, for a self-hosted receiver (e.g. n8n) on the same box. Also skips the post-connect DNS-rebinding re-check. |
| `FLUXFILES_MAIL_TRANSPORT` | _(off)_ | E-mail notices (Intake + Share modules): `smtp` \| `resend` \| `postmark` \| `mailgun` \| `ses` \| `log` (development: writes to the error log, addresses masked). Unknown value or incomplete settings = off, with one logged warning. When this is unset, WordPress sends through `wp_mail()` (so an SMTP plugin applies; this plugin ships no raw SMTP client, so `smtp` is not available there) and Laravel through the app's own mailer (`Mail::raw`, `config/mail.php`). On WordPress the mail variables may also be `wp-config.php` constants. |
| `FLUXFILES_MAIL_FROM` | — | Sender address, required when a transport is set. Must be on a domain verified with the provider. With `wp_mail` / Laravel mail it is optional and overrides the site's / app's own From (on WordPress an SMTP plugin set to force its own From address still wins). |
| `FLUXFILES_LARAVEL_MAILER` | _(the default mailer)_ | Laravel only: the `config/mail.php` mailer notices go through (e.g. `ses`), when `FLUXFILES_MAIL_TRANSPORT` is unset. |
| `FLUXFILES_MAIL_FROM_NAME` | `FluxFiles` | Fallback display name (a token's `notify_from_name` wins). Through `wp_mail` / Laravel mail, unset falls back to the site's / app's own From name instead. |
| `FLUXFILES_SMTP_HOST` / `_PORT` / `_USER` / `_PASS` / `_TLS` | — / `587` / — / — / `tls` | SMTP. `_TLS` is `tls` (STARTTLS, refused if the server doesn't offer it), `ssl` (implicit TLS) or `none`; `none` with a user is refused unless the host is loopback. Same names as the licence server's mailer. |
| `FLUXFILES_RESEND_API_KEY` | — | Resend API key. |
| `FLUXFILES_POSTMARK_TOKEN` / `FLUXFILES_POSTMARK_STREAM` | — / `outbound` | Postmark server token and message stream. |
| `FLUXFILES_MAILGUN_API_KEY` / `_DOMAIN` / `_REGION` | — / — / `us` | Mailgun; `_REGION` `us` or `eu`. |
| `FLUXFILES_SES_REGION` | — | Amazon SES v2 region (e.g. `eu-west-1`). Credentials come from the standard AWS chain (`AWS_*`, instance profile); on WordPress they are never read from `wp-config.php` constants, only from real env vars or the instance profile. |
| `FLUXFILES_NOTIFY_MAX_PER_HOUR` | `6` | Owner notices per portal/share record per hour; the excess is coalesced into the next digest, never dropped. |
| `FLUXFILES_NOTIFY_TIMEZONE` | _(UTC)_ | Zone for notice times when the token has no `notify_timezone` (IANA name or `+HH:MM`). Read at send time, so it also covers records sealed earlier. |
| `FLUXFILES_NOTIFY_ADDRESS_DAILY` | `100` | Notices per recipient address per day, across all records (the limiter key is a hash, no address is stored). |
| `FLUXFILES_NOTIFY_RECEIPT_LIMIT` | `10` | Submitter receipts per portal per hour. |
| `FLUXFILES_NOTIFY_RECEIPT_ADDRESS_DAILY` | `3` | Submitter receipts per address per day; also caps document-request mails (request, reminders, complete) per client address per day. |
| `FLUXFILES_SHARE_RATE_LIMIT` | `60` | Public share requests/min per share and client IP |
| `FLUXFILES_SHARE_RATE_TOTAL` | `300` | Public share requests/min per share, all clients together |
| `FLUXFILES_SHARE_UNLOCK_LIMIT` | `5` | Share password attempts/min per share id **+ client IP**. Stops one guesser; an attacker can rotate `REMOTE_ADDR`, so it is never the only limit. |
| `FLUXFILES_SHARE_UNLOCK_TOTAL` | `30` | Share password attempts/min per share id, **no IP component** — the ceiling IP rotation can't escape. Keep it comfortably above a shared-office NAT (all recipients behind one IP share the per-IP bucket); lower it for high-value links. The Share module also locks a link for an hour after 50 wrong passwords (30 from one network lock out that network only); those two numbers are fixed. |
| `FLUXFILES_INTAKE_RATE_LIMIT` | `60` | Public intake requests/min per portal id (`intake/info`). |
| `FLUXFILES_INTAKE_UPLOAD_LIMIT` | `10` | Intake upload attempts/min per portal id **+ client IP** — the portal's password brute-force surface (when one is set) and per-uploader flood limit. |
| `FLUXFILES_INTAKE_UPLOAD_TOTAL` | `60` | Intake upload attempts/min per portal id, **no IP component** — the ceiling IP rotation can't escape. Keep it above the number of legitimate concurrent contributors a portal expects. A portal is also locked for an hour after 50 wrong passwords (fixed). |
| `FLUXFILES_CORE_VERSION` | — | The running core's version (`1.0.6`), for installs where Composer cannot tell (git checkout, release zip, Docker: the root package is `dev-*`). The published Docker image sets it to its own release since core 1.22.1. `fluxfiles update <module>` sends it as `core_version` and refuses a module whose `requires_core` it fails; unset on such an install, the update is refused unless `--force`. Ignored when not a valid version. |
| `FLUXFILES_LICENSE_KEY` | — | Signed license for paid modules (offline-verified). WordPress: entered in FluxFiles Pro (Settings > FluxFiles > Licence; Network Admin > Settings > FluxFiles Pro on multisite) and stored in the `fluxfiles_license_key` option, or set as a `wp-config.php` constant (wins). The free plugin never reads it. When unset, the key stored by `fluxfiles activate` (if any) is used; a set env key always wins over it. |
| `FLUXFILES_UPDATE_URL` | `https://fluxfiles-updates.thai-pc.com` | Vendor update server for `fluxfiles update <module>` (paid). WordPress: used only by FluxFiles Pro (`/update/fluxfiles-pro`, must be https); the free plugin has no updater of its own (install a newer release ZIP). The CLI requires https (the licence key is sent as a Bearer token); plain http is accepted only for a loopback host or with `FLUXFILES_UPDATE_ALLOW_HTTP=true`. |
| `FLUXFILES_UPDATE_ALLOW_HTTP` | `false` | Let `fluxfiles update` / `activate` use a plain-http `FLUXFILES_UPDATE_URL` on a non-loopback host (a trusted internal mirror). Off by default. |
| `FLUXFILES_MODULES_PATH` | — | Absolute directory that holds paid modules as `<path>/<module>/`. `fluxfiles update <module>` installs there and the module autoloader searches it first, so it can be a persistent volume that survives a Docker image upgrade or a `composer install`. Unset: the data dir's `modules/` (`<FLUXFILES_STORAGE_PATH>/modules`, or `<project>/storage/fluxfiles/modules` when core is a Composer dependency in a project with a `storage/` directory such as Laravel, or core's own `storage/modules` for a standalone or Docker install), so a redeploy does not remove modules. A Composer project with neither falls back to its `vendor/fluxfiles/<module>` (the CLI then says to set `FLUXFILES_STORAGE_PATH`). The old `vendor/fluxfiles/` locations are still searched, after these, so a module installed there by an older release keeps working. A relative path, a UNC path or a filesystem root (`/`) is ignored (`fluxfiles update` and `fluxfiles about` warn about it, and about a directory that does not exist), and the WordPress build never honours it. Must be writable by the user who runs `fluxfiles update` and readable by PHP-FPM. |
| `FLUXFILES_LICENSE_FILE` | `<FLUXFILES_STORAGE_PATH>/license/license-refresh.json` (else `packages/core/storage/license/license-refresh.json`) | Absolute path of the server-local file where `fluxfiles license refresh` stores the newest key of your subscription (JSON; 0600, or 0640 with the storage directory's group when the CLI runs as another group than PHP-FPM; its directory is created 0750 with a deny-all `.htaccess`). Used instead of `FLUXFILES_LICENSE_KEY` only when it was derived from that exact key and is newer. Delete it to revert. Keep it outside `vendor/` on Composer installs. Never web-served (`/storage/` is denied). The same file holds the key stored by `fluxfiles activate` (`"anchor": "self"`). Its default directory follows the data dir: `FLUXFILES_STORAGE_PATH`, else `<project>/storage/fluxfiles` for a Composer project with `storage/`, else core's `storage/`. |
| `FLUXFILES_LICENSE_REFRESH` | `true` | `false` stops `fluxfiles update` (and FluxFiles Pro's updater/cron, as a `wp-config.php` constant) from fetching a renewed key automatically. An explicit `fluxfiles license refresh` still runs. For air-gapped installs. |
| `FLUXFILES_LICENSE_AUTO_REFRESH` | `false` | Opt-in in-process key refresh for **monthly** (`subscription`) keys, for installs without the `fluxfiles license refresh` cron. When on, a standalone API request that finds the effective key within 7 days of `expires` (or past it) refreshes it **after the response is sent** (only on a SAPI that can flush early: `fastcgi_finish_request()` under PHP-FPM or `litespeed_finish_request()`; on mod_php and CGI the same attempt runs with a 3 s call timeout, so the one visitor who opens the window waits at most that long; `php -S` and the CLI never run it, so use the cron there), at most once per 6 h per installation, behind a lock, swallowing and logging (once per 6 h) every error. It waits 24 h after an `invalid`/`unavailable`/`rejected` answer and stops once the key is 21 days past `expires`. Same verify-then-store rules as the CLI. It phones home to the vendor licence server (`FLUXFILES_LICENSE_SERVER_URL`) only when on and near expiry. `FLUXFILES_LICENSE_REFRESH=false` still wins. Not in the WordPress plugin (FluxFiles Pro has its own cron). It stays **off by default** because it phones home. Instead, the operator licence panel reports a monthly key with 14 days or fewer left (or lapsed) when neither this nor `FLUXFILES_LICENSE_REFRESH=false` is set, and names the two fixes. |
| `FLUXFILES_LICENSE_UI_ACTIVATE` | `true` | Lets an operator paste a licence key in the usage dashboard's licence panel (`POST /api/fm/license/activate`; standalone and Laravel; the WordPress plugin has its own screen). Needs a token with the `audit` permission and no `prefix`. The key is verified offline and stored exactly as `fluxfiles activate` stores it; it is never echoed or written to the audit log. Modules are still installed with `fluxfiles update --all`. Set `false` to require a shell on the server for activation. |
| `FLUXFILES_DEFAULT_EDITION` | — | Site-wide default `edition` preset (`free`, `pro`, `studio`, `enterprise`) for tokens minted by FluxFiles code: the PHP `fluxfiles_token()` helpers and the Laravel adapter. A mint with no `edition` of its own takes this preset, so a buyer turns every licensed module's claim on once instead of adding claims to each token. It only fills claims the token does not set, an explicit `edition` or claim wins, and the licence is still the gate. A typo fails at mint time. It never changes a token already issued, and core does not read it when it validates a request. Node, Python and WordPress mint through their own options and ignore it. |
| `FLUXFILES_LICENSE_SERVER_URL` | `https://fluxfiles-license.thai-pc.com` | Vendor licence server used for key refresh (`POST /refresh`, key sent as a Bearer header). https only (http to loopback for tests). WordPress: `wp-config.php` constant read by FluxFiles Pro. |
| `FLUXFILES_DEMO` | `false` | Public "try it live" mode: `/public/` mints a hardened per-visitor token (own `demo/<id>/` sandbox, images only, small caps, owner-only, dangerous claims off) injected as `window.__FM_BOOT__` — safe to embed by iframe on a marketing site. |
| `FLUXFILES_DEMO_ALLOWED_EXT` | `jpg,jpeg,png,gif,webp,avif` | Comma list of extensions demo visitors may upload (e.g. `jpg,png,pdf,txt,md`). Sanitized to `[a-z0-9]`; active/dangerous types (`svg`, `html`, `htm`, `xml`, `js`, `php`, ...) are always dropped, and an empty result falls back to the image default. SVG is deliberately not in the default: it is a stored-XSS vector on a public stranger-upload instance. |
| `FLUXFILES_DEMO_TTL_HOURS` | `6` | Demo sandbox lifetime + token TTL; older sandboxes auto-purge. |
| `FLUXFILES_DEMO_MAX_MB` / `_QUOTA_MB` / `_MAX_FILES` | `5` / `50` / `30` | Demo per-file size / total quota / file-count caps. |
| `FLUXFILES_DEMO_TOTAL_MB` | `2000` | Global demo disk budget across ALL sandboxes; purge deletes oldest first when over. |
| `FLUXFILES_DEMO_IP_MINTS` | `100` | Max NEW sandboxes one IP may mint per hour (anti sandbox-spam; the sandbox cookie is HMAC-signed with a `FLUXFILES_SECRET`-derived key, so only a visitor holding a cookie this server issued skips the throttle - invented/forged cookies are treated as new visitors and counted). Demo mode also **hard-strips S3/R2/SFTP** disks → local-only, zero egress cost. The expiry sweep runs after the response is flushed (at most every 5 min, under a lock); schedule `fluxfiles demo:purge` from cron on a busy demo. |
| `FLUXFILES_DEMO_TRUSTED_PROXIES` | _(empty)_ | Comma-separated IPs/CIDRs of the reverse proxy / CDN in front of the demo (e.g. Cloudflare's ranges, or `127.0.0.1` for a local nginx). `CF-Connecting-IP` / `X-Forwarded-For` are used for the `FLUXFILES_DEMO_IP_MINTS` throttle **only** when the direct peer is in this list; empty → `REMOTE_ADDR` (spoofed headers ignored). **Set this on a demo behind a CDN**, or every visitor shares the CDN edge's IP budget. |
| `FLUXFILES_SSO_ENABLED` | `false` | Server kill-switch for the SSO Bridge (paid). `true` turns on the three pre-auth routes (`/api/fm/sso/login\|callback\|exchange`) and the `window.__FM_SSO__` injection on `/public/index.html`. Not a claim — this gates the standalone UI's own login screen, for deployments with no host app minting tokens; it never travels inside a JWT. |
| `FLUXFILES_SSO_OIDC_ISSUER` | — | OIDC issuer base URL. `{issuer}/.well-known/openid-configuration` is fetched (and cached) to discover the authorization/token/JWKS endpoints. **Must be `https`**; plain `http` is accepted only for `localhost`, `127.0.0.1` and `::1` (dev). The discovered `jwks_uri`, `token_endpoint`, `authorization_endpoint` (and `userinfo`/`end_session` if present) are held to the same rule; a violation is refused with `500 sso_misconfigured`. Operator-trusted (server env, not user input) — no SSRF guard, same posture as `FLUXFILES_AIVISION_ENDPOINT`. |
| `FLUXFILES_SSO_OIDC_CLIENT_ID` | — | OIDC client id registered with the IdP. |
| `FLUXFILES_SSO_OIDC_CLIENT_SECRET` | — | OIDC client secret. Server-side only — never sent to the browser. |
| `FLUXFILES_SSO_OIDC_REDIRECT_URI` | — | Must exactly match the redirect URI registered with the IdP, e.g. `https://files.acme.com/api/fm/sso/callback`. |
| `FLUXFILES_SSO_CLAIMS_MAP` | — | JSON object: IdP group/role name → a `fluxfiles_token()` options object (`perms`/`disks`/`prefix`/`claims`/etc). Exactly one entry applies: the first entry **in the order the map is written** whose group the user holds — precedence is yours, never the IdP's (group order in an `id_token` is unspecified), so list the most-privileged group first. Which group claim is read is set by `FLUXFILES_SSO_GROUPS_CLAIM`. Values are used literally — there is no per-user placeholder substitution in `prefix`. |
| `FLUXFILES_SSO_DEFAULT_CLAIMS` | — | Fallback options object used when no group in `FLUXFILES_SSO_CLAIMS_MAP` matches. Empty = fail closed (`403 sso_no_mapping`) rather than granting a silent default. |
| `FLUXFILES_SSO_GROUPS_CLAIM` | `groups` | Dot-path into the decoded `id_token` for the group/role list, e.g. Keycloak's `realm_access.roles`. |
| `FLUXFILES_SSO_USER_CLAIM` | `sub` | Which `id_token` claim becomes the FluxFiles user id (the access JWT's `sub` — what `owner_only`, the audit log and per-user prefixes key on). `sub` is the only claim OIDC guarantees stable + unique per issuer. `email` is honoured **only when `email_verified` is true** (bool, or the string `"true"`); an unverified email falls back to `sub`, never to the email — on IdPs where users set their own address (Keycloak self-registration, Auth0 social, Google external accounts) an unverified email is attacker-chosen and would be an `owner_only` bypass. `preferred_username` is opt-in only (OIDC says it may change and is not guaranteed unique; stability is IdP-dependent). Any other value → `500 sso_misconfigured`. |
| `FLUXFILES_SSO_TOKEN_TTL` | `28800` | TTL (seconds) of the real access JWT minted after a successful SSO login (8 hours). |
| `FLUXFILES_SSO_LOGIN_LIMIT` | `20` | `/api/fm/sso/login` requests/min per client IP. There's no token/id to bucket by yet at this pre-auth stage, so IP is the only key. |
| `FLUXFILES_SSO_CALLBACK_LIMIT` | `10` | `/api/fm/sso/callback` requests/min per client IP — the tightest of the three, since each hit triggers a real outbound cURL to the IdP's token endpoint. |
| `FLUXFILES_SSO_EXCHANGE_LIMIT` | `30` | `/api/fm/sso/exchange` requests/min per client IP. |
| `FLUXFILES_LEGAL_HOLD_MAX_ACTIVE` | `1000` | Hard cap on simultaneously active (non-released) legal holds per token path scope (paid; an unscoped admin's scope is the whole disk), with a disk-wide ceiling of 10× this value. Not a JWT claim — a system-integrity cap. `0` disables the cap. |

---

> **Keeping this in sync:** a guard test (`tests/unit/test-config-doc.php`) fails if a
> claim parsed in `Claims.php` is missing from §2 here — so this reference can't drift.
