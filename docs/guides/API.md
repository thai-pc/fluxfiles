# API Reference

Full HTTP route reference for the core standalone server. The Laravel and
WordPress proxy adapters expose every route below **except** `/tus` (resumable
upload — the UI falls back to a plain upload), `/metadata/export` + `/metadata/import`
(DB-backend tooling) and the SSO bridge (`/sso/*`); WordPress serves them under
`/wp-json/fluxfiles/v1/`. The [`.claude/api-map.md`](../../.claude/api-map.md)
file carries the same information at implementation depth for anyone working
on the core itself.

Base path: `/api/fm/`

All responses follow the format: `{ "data": { ... }, "error": null }`
On error: `{ "data": null, "error": "Error message" }` with appropriate HTTP status
(plus `error_code` when available). File downloads (`/zip`, `/audit/export`),
`/stream`, `/img` and `/tus` are the exceptions.

## Public Endpoints (no main JWT)

| Method | Path | Description |
|--------|------|-------------|
| `GET` | `/api/fm/lang` | List available locales → `[{code, name, dir}]` |
| `GET` | `/api/fm/lang/{code}` | Get translation messages for a locale |
| `GET` | `/api/fm/share/info?token=` · `POST /api/fm/share/unlock` · `GET /api/fm/share/file?token=` | Share recipient landing, authenticated by the share link itself; page at `GET /api/fm/share/page` (`/public/share.html` is a redirect stub) — `share` module installed + licensed |
| `GET` | `/api/fm/intake/info?token=` · `POST /api/fm/intake/upload` | Upload-portal recipient page at `GET /api/fm/intake/page` (`/public/intake.html` is a redirect stub) — `intake` module installed + licensed |

## File Operations (JWT required)

| Method | Path | Body / Params | Description |
|--------|------|---------------|-------------|
| `GET` | `/list?disk=&path=[&limit=&cursor=&sort=&order=&type=&dirs_only=]` | — | List directory contents. With `limit`, returns `{items, next_cursor, total}` pages. `sort` = `name`/`date`/`size`/`type` (omit for key order), `order` = `asc`/`desc`, `type` = `image`/`video`/`audio`/`document`/`other` (files only; folders always listed). `dirs_only=1` returns folders only (the sidebar tree; on S3/R2 a prefixes-only listing). Sorting and filtering apply to the whole folder before paging; folders come first. |
| `POST` | `/upload` | `multipart: disk, path, file, force_upload?` | Upload file |
| `DELETE` | `/delete` | `{disk, path}` | **Permanently** delete a file or directory (recursive) |
| `POST` | `/trash` | `{disk, path}` | Soft-delete a **file or folder** to trash (move-based, restorable; folders move the whole subtree) |
| `POST` | `/trash/restore` | `{disk, trash_id, path?}` | Restore a trashed file/folder (→ 409 if the target is occupied) |
| `GET` | `/trash/list?disk=` | — | List trash entries (scoped to the token's prefix/owner) |
| `POST` | `/trash/purge` | `{disk, trash_id}` | Permanently delete one trash item |
| `POST` | `/trash/empty` | `{disk}` | Permanently delete all visible trash items (held items are skipped → `{purged, held}`) |
| `POST` | `/rename` | `{disk, path, name}` | Rename file or directory (a file's extension is fixed — base name only) |
| `POST` | `/move` | `{disk, from, to}` | Move within same disk (file extension must not change; `allowedExt` enforced) |
| `POST` | `/copy` | `{disk, from, to}` | Copy a file within same disk (file extension must not change; `allowedExt` enforced; folders → `400 copy_dir_unsupported`) |
| `POST` | `/mkdir` | `{disk, path}` | Create directory |
| `POST` | `/cross-copy` | `{src_disk, src_path, dst_disk, dst_path}` | Copy between disks (file extension must not change; `allowedExt` enforced) |
| `POST` | `/cross-move` | `{src_disk, src_path, dst_disk, dst_path}` | Move between disks (file extension must not change; `allowedExt` enforced) |
| `POST` | `/presign` | `{disk, path, method, ttl, size?}` | Generate a presigned URL. **GET** (max 86400s) → `{url, expires_at}`. **PUT** (max 900s) → `{url, expires_at}`; `size` is required but **advisory only** — S3 cannot sign `ContentLength`, so the size/quota (`max_storage` and `max_files`, counting the new file) checks run at mint time and are not enforced on the PUT body (operators can turn PUT off with `allow_presign_put: false`). **POST** (max 900s) → `{url, fields, expires_at, max_bytes}` — a browser form upload whose policy the **bucket enforces**: body ≤ the declared `size` (`content-length-range`), exact key, and `Content-Type` pinned to the extension's type. Submit `multipart/form-data` to `url` with every `fields` entry first and the file last (field `file`). Not supported by Cloudflare R2 → `400 presign_post_unsupported` (use chunked upload). PUT and POST are refused (`409 virus_unscannable` / `dlp_unscannable`) while scanning is on. **Ownership + collision (PUT/POST):** the upload carries the caller as owner (`fm-uploaded-by`) so `owner_only` works on the object. PUT returns `headers` (`x-amz-meta-fm-*`, a signed `Content-Disposition: attachment`, and the extension's `Content-Type`) that the client **must send verbatim** on the PUT (they are signed in; omitting them makes S3 reject it); POST pins the same values as `x-amz-meta-*` form fields in the policy. The `upload_collision` policy applies at mint time: `reject` → `409 name_conflict`, `rename` (default) → a free name, returned as `path` (use it instead of the requested one), `overwrite` → same key, existing owner/title/alt/tags carried over. Replacing an existing file is `403 owner_only` for another user's file and `409 presign_overwrite_versioned` while the Versioning module is active (the pre-overwrite snapshot cannot be taken for a direct upload; use the standard upload). A name that appears between mint and upload is not detected (`rename`/`reject` are mint-time checks). |
| `POST` | `/crop` | `{disk, path, x, y, width, height, save_path?}` | Crop image |
| `POST` | `/ai-tag` | `{disk, path}` | AI-analyze image (requires AI config). A provider failure is `502` with a classified `error_code`: `ai_auth`, `ai_model_not_found`, `ai_no_vision`, `ai_quota`, `ai_rate_limited`, `ai_unavailable`, `ai_network`, `ai_blocked_host`, `ai_bad_response`, `ai_provider_error` (+ `error_params {provider, model, default_model}`); never 401/403/429 |
| `POST` | `/ai/test` | `{disk?}` | **AI connection test** — one tiny real vision call; same eligibility as `/ai-tag` (`write`, disk in token, provider configured), 2/min per user. Always `200` with `{ok, code, hint, latency_ms, …}` once the gate passes; `detail` only for an operator-grade token (no prefix, no BYOB disk, not `owner_only`); a non-string or unknown `disk` is `403 disk_denied` before any provider call. Audited as `ai_test` |
| `POST` | `/import-url` | `{disk, path, url, filename?, overwrite?}` | Server-side fetch a URL into storage (opt-in via `allow_url_import`; SSRF-guarded) |
| `POST` | `/optimize` | `{disk, path\|paths[], quality?, dest?, keep_original?, pdf_level?}` | Recompress an image to WebP or a PDF via Ghostscript (≥ 10.05.0; else `501 pdf_unavailable`), at rest (**free/core**). Opt-in via `allow_optimize` (needs `write`; without `delete` the original is kept) |

## Archives, editor & permissions

| Method | Path | Body / Params | Description |
|--------|------|---------------|-------------|
| `POST` | `/zip` | `{disk, paths[], name?}` | Stream a **zip** of the selected files/folders (read + `allow_download` + `allow_zip`; pre-flight size caps). Proxied by the Laravel and WordPress adapters too |
| `POST` | `/extract` | `{disk, path, dest?}` | **Extract** a zip in place — zip-slip / zip-bomb / quota / dangerous-ext guarded, all checked before the first write (`allow_extract`). Not transactional: a per-entry scan or storage failure can leave earlier entries written |
| `GET` | `/content?disk=&path=` | — | Read a text file's content (read perm; binary → 415, > 5 MB → 413) |
| `PUT` | `/content` | `{disk, path, content}` | Overwrite a text/config file (`allow_code_edit`, default **false**; existing files only, including an existing `.php`/`.sh`; `allowed_ext` still applies) |
| `GET` | `/chmod?disk=&path=` | — | Read an SFTP file's octal mode (SFTP disks only) |
| `POST` | `/chmod` | `{disk, path, mode}` | Set an SFTP file's mode (write + `allow_chmod`) |
| `POST` | `/watermark` | `{disk, path, type, text?, logo_data?, x, y, scale, font_size?, opacity, color?, dest?}` | Burn-in watermark editor (logo/text), permanent (**free/core**). Non-destructive: snapshots the original on first burn so it can be undone |
| `POST` | `/watermark/remove` | `{disk, path}` | Restore the pre-watermark original (404 if none) |

> **Tokened media endpoints** (query-string token, no `Authorization` header — for `<img>`/`<video>`): `GET /img?token=&width=&height=&fit=&dpr=&quality=&format=` (on-demand WebP/AVIF, see [FEATURES.md](FEATURES.md#on-demand-webp--avif)) and `GET /stream?token=` (gated private media, SFTP serving). Rate limits per token `sub`: `thumb` (1200/min) for every `/img` request and for stored thumbnails through `/stream`, `img` (120/min) only when an image is resized or the original sent, `stream` (300/min) for other media ([CONFIG.md §4](../reference/CONFIG.md#4-server-env-vars-server-wide)). Proxied by core-standalone, Laravel, and WordPress alike.

## Metadata

| Method | Path | Body / Params | Description |
|--------|------|---------------|-------------|
| `GET` | `/meta?disk=&path=` | — | File info: `size`, `mime`, `modified`, `type` (`file` or `dir`). `404 not_found` if nothing exists at the path. Folders answer 200 with `type: "dir"` (`size`/`modified` are `null` on S3/SFTP). The token's root folder always answers 200 `dir`, even when still empty. `type` is `null` if the existence check itself failed (backend error) |
| `GET` | `/metadata?disk=&key=` | — | SEO metadata: title, alt_text, caption, tags |
| `PUT` | `/metadata` | `{disk, key, title, alt_text, caption, tags}` | Save metadata |
| `DELETE` | `/metadata` | `{disk, key}` | Delete metadata |
| `GET` | `/metadata/export?disk=&prefix=&format=ndjson\|csv` | — | Bulk export of DB-backend metadata rows (**free/core**; requires `FLUXFILES_STORAGE_BACKEND=db`, else `501`). Tenant-scoped to the caller's own prefix/owner (read perm). Core-standalone (unproxied) |
| `POST` | `/metadata/import` | `{disk, entries[]}` | Bulk import of DB-backend metadata rows (**free/core**, DB backend only; `501` otherwise). Every entry's path must be in the caller's scope or the whole batch is rejected (write perm). Core-standalone (unproxied) |

## Search, Quota, Audit

| Method | Path | Params | Description |
|--------|------|--------|-------------|
| `GET` | `/search?disk=&q=&limit=` | `limit` default 50 | Search file names + metadata (title, alt text, caption, tags); not file contents |
| `GET` | `/search-folders?disk=&q=&limit=` | `limit` default 50 | Search folder names via the directory index |
| `GET` | `/quota?disk=` | — | Storage usage: used_mb, max_mb, percentage |
| `GET` | `/usage?disk=&refresh=` | — | **Usage dashboard** — quota + per-type and per-folder breakdown (file-cached; `refresh=true` recomputes, tight bucket) |
| `GET` | `/duplicates?disk=&limit=` | — | **Duplicate finder** — byte-identical files under the token's root, grouped `{hash, size, count, wasted, files[{key, modified}]}` (oldest first) + `total_wasted`, `scanned_files`, `truncated`. Size pre-filter, then a streamed SHA-256 of only same-size candidates, capped at 512 MB read per call (`truncated: true` past that). Hidden/reserved paths follow `list()`. `read` perm; shares the 2/min usage-refresh bucket. |
| `GET` | `/audit?limit=&offset=&action=&from=&to=&path=&actor=` | `limit` default 100 | Activity log, **scoped to the token's prefix**. Requires the `audit` permission (403 otherwise). |
| `GET` | `/disk/doctor?disk=&origin=` | — | **Bucket Doctor** — diagnose an S3/R2 disk (credentials, read/write/delete, presign, CORS, multipart, versioning) and return a report + IAM/CORS remediation. Requires `write`. Adds `ai: {configured, provider, model}` when an AI provider is configured (no network call). |
| `GET` | `/license` | — | Server's commercial edition/status: `{edition, status, enforcement, modules, expires, days_left, updates_allowed}`. Free MIT core → `{edition:'free'}` |
| `GET` | `/license/status` | — | **Operator licence panel**: the licence plus, per paid module, `{id, in_plan, licensed, installed, claim, token_allows, next}` where `next` is the missing step (`key`, `plan`, `install`, `token`) or `null` when ready. Needs the `audit` permission and an unscoped token (`403 forbidden` otherwise). Never returns the key. Not on WordPress (use the Pro add-on's licence screen). |
| `POST` | `/license/activate` | `{license_key}` | **Paste a licence key** (operator only: `audit` permission and an unscoped token; `FLUXFILES_LICENSE_UI_ACTIVATE=false` answers `403 license_ui_disabled`). Verified offline, stored like `fluxfiles activate`, answers `{edition, warnings}` and never the key (read `/license/status` again for the new panel). `422 license_invalid` / `license_config` when refused. Does not install modules (`fluxfiles update --all`). |
| `GET` | `/modules/unavailable` | — | Paid modules this token enables but the server cannot serve (not installed or not licensed) → `{unavailable: [...]}`. The UI uses it to hide their buttons; it reveals nothing about the licence itself |
| `GET` | `/compliance/scorecard` | — | **Compliance Readiness Scorecard** (**free/core**) — read-only checklist across virus scan / C2PA / audit export / SSO / DLP / legal hold; every paid row reports `available: false` on an unlicensed server instead of erroring. Requires the `audit` permission |
| `GET` | `/hold/status?disk=&path=` | — | **Legal hold status** (**free/core**) — whether a path is currently on hold. Requires `read`; `reason`/`placed_by`/`placed_at` are only included with the `audit` permission |

## Paid Modules

Gated by a 3-layer check (module installed + licensed + a per-token `allow_*` claim) — absent/unlicensed/not-allowed answers `501`/`402`/`403` respectively. All of these are proxied by the Laravel/WordPress adapters too (see [`CONFIG.md`](../reference/CONFIG.md) for each claim). See [`.claude/api-map.md`](../../.claude/api-map.md) for full behavior.

| Method | Path | Body / Params | Module | Description |
|--------|------|---------------|--------|-------------|
| `POST` | `/share` | `{disk, path, ttl?, label?, password?, max_downloads?}` | `share` | Create a public share link. Token is returned once, never stored. 50 wrong passwords in an hour lock the link, 30 from one network lock out that network. A download that could not be served does not count against `max_downloads`. An expired link and its analytics are removed a week after expiry (a revoked one at expiry), on the next write to the store. |
| `GET` | `/share/list?disk=` | — | `share` | List the caller's own share records |
| `POST` | `/share/revoke` | `{disk, jti}` | `share` | Revoke a share |
| `GET` | `/share/analytics?disk=&jti=&limit=&offset=&event=` | — | `share` | Per-event share log (view/download/unlock_fail; IPs truncated to /24 or /48), opt-in via `share_analytics` |
| `POST` | `/intake` | `{disk, path, ttl?, label?, password?, max_files?, max_mb?, allowed_ext?, request?}` | `intake` | Create a write-only upload portal for a folder (needs `write`). `request` turns it into a document checklist. 50 wrong passwords in an hour lock the portal. An expired portal is removed a week after expiry (a revoked one at expiry), on the next write to the store. |
| `GET` | `/intake/list?disk=` | — | `intake` | List the caller's own intake portals (`has_webhook`, never the signing secret) |
| `POST` | `/intake/revoke` | `{disk, jti}` | `intake` | Revoke an upload portal (needs `write`) |
| `GET` | `/intake/analytics?disk=&jti=&limit=&offset=&event=` | — | `intake` | Per-event portal log (received/rejected), opt-in via `intake_analytics` |
| `GET` | `/versions?disk=&path=` | — | `versioning` | List prior versions of a file |
| `POST` | `/versions/restore` | `{disk, path, version_id}` | `versioning` | Restore a prior version (snapshots current bytes first) |
| `POST` | `/webhooks/test` | — | `webhooks` | Send a one-off ping to the token's configured `webhook_url` |
| `POST` | `/notify/test` | `{to?}` | `intake` or `share` | Send a test e-mail to one of the token's `notify_to` addresses (default the first). Returns `{sent, transport, error}`; a provider failure is reported, not thrown, with credentials scrubbed. The error and `notify_not_configured` message can name the server's mail settings (SMTP host, missing env var), so mint `allow_intake`/`allow_share` only for operators you trust with that, as with `/webhooks/test`. `400 notify_not_configured` when the token has no `notify_to` or the server has no mail transport (`FLUXFILES_MAIL_TRANSPORT`). |
| `POST` | `/notify/run` | `{disk, dry_run?, max_emails?}` | `intake` / `share` | The notice sweep: expiring/expired notices and any intake digest still pending. Live by default (`dry_run` false); ≤ 200 e-mails per call. Returns `{dry_run, sent, coalesced, rate_limited, truncated, items[{module, jti, event, result}], skipped[]}`. Nothing runs on its own — call it from your scheduler, or run `fluxfiles notify:run` (standalone) / `php artisan fluxfiles:notify-run` (Laravel), see DEPLOYMENT.md. Requires `read`. |
| `POST` | `/notify/mute` | `{module, disk, jti, muted}` | `intake` / `share` | Stop (or resume) e-mail notices for one portal or share link. |
| `POST` | `/ai-vision` | `{disk, path, op, dest?}` | `ai` | BYO-key image ops: `bg_remove` / `upscale` / `smart_crop` |
| `POST` | `/ocr` | `{disk, path, lang?}` | `ocr` | Extract text from an image via `tesseract`. Returns `{path, chars, text}` |
| `POST` | `/virus/scan` | `{disk, path}` | `virus` | On-demand scan of an **already stored** file (e.g. uploaded before scanning was enabled, or via a direct-to-bucket path no scan covers). Read-only — reports, never deletes. Returns `{path, clean, threat, scanned_at}`; a malformed engine verdict counts as not clean. Requires `read` + `allow_virus_scan`; files over 512 MB → `413`. Audited as `virus_scan` with the verdict as detail. Uploads themselves carry `virus_scanned: true` when the (fail-closed) upload scan ran. |
| `POST` | `/backup` | `{from_disk, to_disk, path?, overwrite?}` | `backup` | One-way subtree sync between two disks (capped 5000 files/run) |
| `POST` | `/c2pa` | `{disk, path}` | `c2pa` | Verify Content Credentials (C2PA) via `c2patool` |
| `POST` | `/c2pa/sign` | `{disk, path, dest?}` | `c2pa` | Sign a file with Content Credentials |
| `GET` | `/audit/export?format=ndjson\|csv&action=&from=&to=&path=&actor=&disk=` | — | `audit-export` | Stream the full (unpaginated) audit log as a file download — NDJSON (default) or CSV, tenant-scoped like `/audit`. Requires the `audit` permission + `allow_audit_export` |
| `GET` | `/audit/verify?disk=` | — | `audit-export` | **Tamper check** of the disk's audit log (live + archives): every entry is HMAC-chained to the previous one (key derived from `FLUXFILES_SECRET`), so an edited, inserted, reordered or middle-deleted entry is reported. Returns `{ok, configured, entries, chained, unchained, tampered[], gaps, forks, first_ts, last_ts, head}`. Legacy pre-chain entries count as `unchained` without failing; a purge of the oldest entries is not a gap. A chain can't prove the newest entries weren't cut off — copy `head` somewhere external (webhook/SIEM) to anchor it. Requires the `audit` permission, an **unscoped** token (the log is per-disk) and `allow_audit_export`. |
| `POST` | `/retention/run` | `{disk, dry_run?}` | `legal-hold` | Apply the token's `retention_rules`: files under each rule's path not modified for `days` days are moved to trash or deleted. `dry_run` defaults to **true** (report only); only an explicit false (`false`, `0`, or the string `0`/`false`/`no`/`off`, trimmed, any case; floats like `0.0` do not count) runs live, anything else is a dry run. Returns `{dry_run, rules, matched, acted, held, errors, truncated, items[{path, action, age_days, result}]}`; ≤ 500 files acted on per call (held files do not count, legal-hold 1.2.2+). **Legal holds always win** (`result: held`). Every file acted on is audited as `retention_trash` / `retention_delete`. Requires `audit` + `delete`. Nothing runs on its own — call it from your scheduler. |
| `POST` | `/fixity/check` | `{disk, rebaseline?}` | `audit-export` | **Integrity (fixity) check** of the token's root. The first pass stores a SHA-256 baseline in `<prefix>/_fluxfiles/fixity.json`; later passes report files `changed_*` / `missing_*` since the baseline, split into **explained** (a FluxFiles write/delete of that path is in the audit log since the last check) and **unexplained** (edited/removed directly on the storage, or corrupted). Each unexplained item is also audited as `fixity_mismatch`. Up to 1 GB is hashed per call; `complete: false` means run again to continue (a cursor resumes). Requires the `audit` permission + `allow_audit_export`. |
| `POST` | `/audit/purge` | `{disk?, before?}` | `audit-export` | Delete audit entries (live log + rotated archives) older than `before` (unix ts; falls back to the token's `audit_retention_days`, else `400 audit_purge_no_cutoff`). **Admin-only**: requires an unscoped token (empty `pathPrefix`) — `audit.jsonl` is per-disk, not per-tenant |
| `POST` | `/hold` | `{disk, path, reason}` | `legal-hold` | Place a legal hold on a file/folder, blocking delete/trash/rename/move and in-place modification of it (enforcement itself is free/core and stays active even if the module is uninstalled/unlicensed). Requires the `audit` permission |
| `POST` | `/hold/release` | `{disk, hold_id, reason}` | `legal-hold` | Release a hold. Requires the `audit` permission |
| `GET` | `/hold/list?disk=&include_released=` | — | `legal-hold` | List holds on the token's scope. Requires the `audit` permission |

> Besides the on-demand `/virus/scan` above, virus scanning (`virus` module) runs on the write path: when `allow_virus_scan` is on, `/upload`, `/import-url`, `/tus`, `/content` (PUT), and `/extract` scan bytes before they're written (fail-closed). DLP/PII scanning (`dlp` module) works the same way via `allow_dlp_scan` and has no endpoint of its own. `/chunk/*` and presigned PUT/POST are refused outright while either claim is on.

### SSO Bridge (paid module `sso`, pre-auth)

Not gated by a per-token claim (there's no token yet) — a server kill-switch (`FLUXFILES_SSO_ENABLED=true`) plus the module installed + licensed. Exists to put a login screen in front of the **standalone `/public` UI** when there's no host app minting tokens via `fluxfiles_token()`; not proxied by the adapters. OIDC only (no SAML), with PKCE (S256). See the public [SSO Bridge setup](ACTIVATE.md#sso-bridge-setup-standalone-ui) for the flow and configuration.

| Method | Path | Params / Body | Description |
|--------|------|----------------|-------------|
| `GET` | `/sso/login?redirect=` | — | Signs a short-lived state token, 302s to the IdP's `authorization_endpoint`. `redirect` must be a same-origin relative path. |
| `GET` | `/sso/callback?code=&state=` | — | Verifies `state`, exchanges `code` at the IdP's token endpoint, verifies the `id_token` via JWKS, resolves the identity's groups to a claims set (`FLUXFILES_SSO_CLAIMS_MAP`, first match in the map's own order), takes the user id from `FLUXFILES_SSO_USER_CLAIM` (default `sub`), mints the real access JWT, and 302s to `/public/index.html#boot=<boot token, valid 60 s>` — a URL **fragment**, never a query string, carrying the JWT sealed with AES-256-GCM. |
| `POST` | `/sso/exchange` | `{token}` | Trades the short-lived boot token (from the `#boot=` fragment; 60 s, replayable within it) for the real access JWT: `{data: {token, expires_at}, error: null}`. This is the only way the real JWT is ever transmitted. Needs the cookie `callback` set, so it works only in the browser that signed in. |

## Resumable upload (tus 1.0 — local / SFTP / any disk)

The [tus 1.0.0](https://tus.io/protocols/resumable-upload) core protocol with the `creation` and `termination` extensions — any tus client works (e.g. `tus-js-client`); the built-in UI uses it for files > 8 MB on non-S3 disks. Every request carries `Authorization: Bearer <jwt>` and `Tus-Resumable: 1.0.0`.

| Method | Path | Headers | Description |
|--------|------|---------|-------------|
| `POST` | `/tus` | `Upload-Length`, `Upload-Metadata: filename <b64>,path <b64>,disk <b64>` | Create → `201` + `Location: /api/fm/tus/<id>`. The upload rules (write perm, disk, extension/dangerous name, `max_upload`, path scope, quota, file count, name collision, `owner_only`, legal hold) are checked **here**, before any byte is staged. `Upload-Defer-Length` is not supported. |
| `HEAD` | `/tus/<id>` | — | `Upload-Offset` / `Upload-Length` — where to resume. |
| `PATCH` | `/tus/<id>` | `Upload-Offset`, `Content-Type: application/offset+octet-stream` | Append. Wrong offset → `409` (with the real one); a concurrent PATCH → `423`; bytes beyond `Upload-Length` → `413`. The final chunk runs the file through the **normal upload pipeline** (quota, virus/DLP scan, `strip_exif`, variants, ownership) and returns the result base64-JSON in `X-FluxFiles-Result`. |
| `DELETE` | `/tus/<id>` | — | Abandon. |

Uploads belong to the token that created them — same user id, tenant prefix and disk (others get `404`); unfinished ones expire after 24 h (max 20 per user). Partial bytes are staged in the server's storage dir (`<FLUXFILES_STORAGE_PATH>/tus/`) — on a multi-node deployment share that directory or use sticky sessions. PATCH/HEAD use their own rate bucket (`FLUXFILES_TUS_RATE_LIMIT`, 600/min). Core standalone only — the Laravel/WordPress proxies don't route `/tus` (the UI falls back to a plain upload there).

## Chunk Upload (S3 multipart, files > 10MB)

Refused with `409 virus_unscannable` / `dlp_unscannable` while `allow_virus_scan` / `allow_dlp_scan` is on — the parts go browser→S3 and can't be scanned.

| Method | Path | Body | Description |
|--------|------|------|-------------|
| `POST` | `/chunk/init` | `{disk, path, size}` | Initiate → `{upload_id, key, chunk_size}`. With `upload_collision: overwrite`, replacing an existing key is `409 chunk_overwrite_versioned` while the Versioning module is active (the pre-overwrite snapshot cannot be taken for a direct-to-storage upload; use the standard upload). Quota and `max_files` count the new file |
| `POST` | `/chunk/presign` | `{disk, key, upload_id, part_number, size?}` | Presign URL for part. Send the `size` declared at init: part numbers beyond `ceil(size / chunk_size)` are refused (`400 invalid_parts`) and the upload is aborted once its stored parts exceed it (`413 upload_too_large`); without `size` the bound is the token's `max_upload`. Refused with `403 chunk_upload_disabled` when `allow_chunk_upload` is false |
| `POST` | `/chunk/complete` | `{disk, key, upload_id, parts}` | Complete upload (part sizes/ETags and collision/owner/quota/count policy validated first; `409 chunk_overwrite_versioned` when `upload_collision: overwrite` would replace a versioned file) |
| `POST` | `/chunk/abort` | `{disk, key, upload_id}` | Abort upload |

## Upload Response Example

```json
{
    "data": {
        "key": "users/42/photo.jpg",
        "url": "https://bucket.r2.cloudflarestorage.com/photo.jpg",
        "name": "photo.jpg",
        "size": 245760,
        "variants": {
            "thumb":  { "url": "...", "key": "..._thumb.webp",  "width": 150, "height": 100 },
            "medium": { "url": "...", "key": "..._medium.webp", "width": 768, "height": 512 },
            "large":  { "url": "...", "key": "..._large.webp",  "width": 1920, "height": 1280 }
        },
        "ai_tags": {
            "tags": ["landscape", "mountain", "sunset"],
            "title": "Mountain sunset landscape",
            "alt_text": "A mountain range silhouetted against an orange sunset sky",
            "caption": "Beautiful sunset over mountain peaks with warm orange and purple tones."
        }
    },
    "error": null
}
```

Depending on the token, the result may also carry `exif_stripped: true` (`strip_exif`),
`virus_scanned: true` (`allow_virus_scan`) and a `poster` variant (`media_posters`).

## Duplicate Detection

With the `dedupe_uploads` claim on (default off — a byte-identical upload is then
simply kept as a copy), a file whose SHA-256 hash already exists returns:

```json
{
    "data": {
        "key": "existing/path/photo.jpg",
        "url": "...",
        "duplicate": true,
        "message": "File already exists. Use force_upload to override."
    }
}
```

Send `force_upload=true` (in form data) to upload anyway. To find duplicates that
already exist, use `GET /duplicates` above.
