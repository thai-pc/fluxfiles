# FluxFiles for WordPress

WordPress plugin that embeds [FluxFiles](https://github.com/thai-pc/fluxfiles) — a
multi-storage file manager (Local, AWS S3, Cloudflare R2, SFTP) — directly in your site
via a **Media → FluxFiles** page, a shortcode, an editor media button, and a JWT-bridged REST proxy.

Unlike the JS/framework wrappers, this plugin **bundles the FluxFiles core**, so it
runs entirely inside your WordPress install — no separate backend to host.

## Requirements

- WordPress 6.5+
- PHP 8.1+ (matches `fluxfiles/fluxfiles`; 8.1–8.5 tested)
- A build that includes the Composer `vendor/` directory (release ZIP, or run
  `composer install --no-dev --optimize-autoloader` in the plugin dir before zipping)

## Installation

1. Download the release ZIP (`fluxfiles-<version>.zip`, it includes `vendor/`) from GitHub Releases.
2. **Plugins → Add New → Upload Plugin**, choose the ZIP, install, and activate —
   or unzip into `wp-content/plugins/fluxfiles/` and activate from **Plugins**.
3. Go to **Settings → FluxFiles** to set your JWT secret and storage options.
4. Drop the `[fluxfiles]` shortcode into any page or post.

> **Developers (monorepo):** run `composer install -d packages/core` next to
> `packages/wordpress`, or `composer install --no-dev` inside the plugin dir.

## Usage

### Shortcode

```text
[fluxfiles]
[fluxfiles disk="s3" mode="picker" height="600px" multiple="1"]
```

**One file manager per page.** The browser SDK drives a single iframe, so only the first
`[fluxfiles]` on a page loads; any further one shows a short notice instead of silently replacing
the first. Use separate pages, or one shortcode with the disk switcher.

**Private local storage** (Settings → FluxFiles) streams local files through short-lived signed
links. Such files have no permanent URL, so the block and the editor button refuse to insert
them into a post (the link would stop working after an hour); use a public disk, or an S3/R2 disk
with a public URL, for content you embed.

| Attribute  | Default   | Description                                   |
|------------|-----------|-----------------------------------------------|
| `disk`     | `local`   | Storage disk to open                          |
| `mode`     | `picker`  | `picker` (select files) or `browser` (free browse) |
| `width`    | `100%`    | Iframe width                                  |
| `height`   | `600px`   | Iframe height                                 |
| `multiple` | `0`       | `1` to allow selecting multiple files         |

### Editor media button + Gutenberg block

The plugin adds a **FluxFiles** button to the classic editor and a **FluxFiles Image**
block to the block editor. Both open the picker and insert the chosen file(s).

### Media offload (3-in-1 media manager)

With **Media offload** enabled (Settings → FluxFiles, on by default), a picked file is
registered as a real **WordPress attachment** whose URL points at your FluxFiles storage
(public S3 / R2 or public local) — the file is *not* copied into `wp-content/uploads`.
`wp_get_attachment_url()` / `wp_get_attachment_image_src()` are filtered to serve from
your bucket, so the file shows in the **Media Library** and works in posts, themes and
blocks exactly like a native attachment — but offloaded to your storage.

This makes one plugin do what usually takes three — **folders** (the FluxFiles UI) +
**cloud storage** (S3/R2/SFTP) + **offload/URL-rewrite**. It is not a drop-in clone of
FileBird (which adds folders to the native Media Library grid) or WP Offload Media (which
mirrors every Media Library upload): you organise files in the FluxFiles UI and they are
registered as attachments. Disable it with the `fluxfiles_enable_offload`
filter or the settings checkbox. The attachment endpoint (`POST
/wp-json/fluxfiles/v1/api/fm/attach`) requires the `upload_files` capability.

The endpoint takes only the picked file's `key` + `disk` (plus display hints:
width/height/alt/caption). The key is resolved through the **requesting user's own
FluxFiles token** — disk allow-list, read permission, tenant prefix, system/hidden
paths, existence and `owner_only` all apply — and the attachment URL (and srcset
variants) are derived server-side from the disk config; a `url` in the body is
ignored. Only disks with a **stable public URL** can be attached (public S3/R2 or
a non-private local disk); private buckets, gated local storage and SFTP return
422, and the picker falls back to inserting the plain URL. Re-picking a file that
already has an attachment only refreshes its alt text if the user may edit that
attachment.

Picks also **sync alt text + caption** onto the attachment, and the Gutenberg block can
**set the featured image** from a FluxFiles file.

### Native picker integration (experimental)

Enable **Native picker** (Settings → FluxFiles, off by default) to add a *From FluxFiles*
button to WordPress's own media modal — so **Featured Image**, the **core Image block**,
the **Customizer** and third-party pickers can pull from FluxFiles too (each pick becomes
an offloaded attachment). It's opt-in because extending `wp.media` across every context is
fragile; the FluxFiles button + Gutenberg block work without it. Toggle via the setting or
the `fluxfiles_replace_picker` filter. Test on staging first.

**Responsive srcset.** Offloaded images get a real `srcset` built from FluxFiles'
upload-time WebP variants (thumb 150w / medium 768w / large 1920w + the original), so a
`<img>` serves the right size per viewport. Images without stored variants fall back to
the full-size URL with correct dimensions.

**Featured image** can be set from the Gutenberg block, and — with the native-picker
integration on — from the classic-editor featured-image panel and everywhere else the
`wp.media` modal appears.

> **One constraint:** offload needs a disk with **stable public URLs** — a public S3/R2
> bucket (or CDN) or a public local disk. Private buckets, SFTP and gated local serve
> expiring URLs, so they aren't supported for offload (migration rejects them). Everything
> else — Media Library visibility, insert, alt/caption, featured image, srcset, blocks —
> behaves like a native attachment.

### Migrate an existing site + housekeeping (WP-CLI)

```bash
# Move existing local Media Library attachments into a FluxFiles disk (offload them).
# Target must be a public S3/R2 or public local disk.
wp fluxfiles migrate --disk=s3 --path=wp-media --dry-run   # preview
wp fluxfiles migrate --disk=s3 --path=wp-media             # apply
wp fluxfiles migrate --disk=s3 --limit=200 --delete-local  # batch + reclaim local disk

# Verify FluxFiles-backed attachments still point at existing files; remove dead ones.
wp fluxfiles verify            # report
wp fluxfiles verify --delete   # remove attachments whose file is gone
```

**Delete sync.** Deleting an attachment leaves the file safe in your bucket by default;
enable **Delete from storage** (Settings → FluxFiles, or the `fluxfiles_delete_storage`
filter) to also remove it. The storage delete runs as the WordPress user deleting
the attachment, through their own FluxFiles token: it needs the `delete`
permission and honours the tenant prefix, `owner_only` and legal holds, and it is
written to the audit log (`delete`, detail `wp_attachment_delete post=<id>`; a
refusal is logged as `access_denied`). `_fluxfiles/`, `_variants/` and hidden
(dot) paths are never deleted this way, and with no logged-in user (cron, WP-CLI)
the file is kept. The reverse direction (a file deleted in FluxFiles) is handled
on demand by `wp fluxfiles verify`.

## Who gets a token

The shortcode, block editor, media button and media-library integration only
mint a token for users holding the REST routes' capability (`upload_files` by
default — Author and up). The bundle then follows the user's capabilities:
`manage_options` / `delete_others_posts` (Administrator, Editor) → admin, where
only `manage_options` also gets the `audit` permission (activity log, legal holds,
retention) when it is ticked in Settings; `upload_files` (Author) → editor
(read/write, owner-only); anyone else → viewer.
To let Subscribers browse via `[fluxfiles]`, lower the bar deliberately:

```php
add_filter('fluxfiles_required_capability', fn () => 'read');
```

**Upload types follow WordPress.** For a user without `unfiltered_html` (everyone
but Administrators/Editors on a single site, everyone but Super Admins on
multisite) the minted `allowed_ext` is the intersection of the requested list (or
"everything" when none was set) with the extensions `get_allowed_mime_types()`
grants that user, and never includes `html`/`htm`/`xhtml`/`svg`/`svgz`/`xml`/`js`/
`mjs`/`php*`/`phtml` — whatever the override, the `fluxfiles_token_overrides` filter
or the raw `claims` map says. Those files would otherwise render as active content
in the same origin as wp-admin. An empty result means *nothing* may be uploaded.

The same limit is applied again to every incoming token, for the user named in its
`sub`, so a token issued before a demotion (or signed outside the plugin) cannot
upload those types either. A token whose `sub` is not a WordPress user gets the
safe list.

**The secret signs every token.** Whoever knows it can sign a token for any user.
On multisite only a Super Admin can change it (Settings › FluxFiles shows a note
to site administrators instead of the field). Before plugin 1.3.10 a site
administrator could change it, so after upgrading a network, have a Super Admin
generate a new secret on each site.

An unknown `role` override (e.g. a typo like `'veiwer'`) throws
`InvalidArgumentException` instead of silently minting the site-wide default perms.
An unknown `edition` is ignored (the token mints without the extra claims) and raises
`_doing_it_wrong()` under `WP_DEBUG`; editions come from an add-on.

## Testing your connections

* **Settings > FluxFiles > AI > Test connection** makes one tiny real vision call with the
  saved provider and shows the provider, model and latency, or a classified error with a
  fix hint. Administrators only, limited to 2 per minute.
* **Settings > FluxFiles > Cloud > Test connection** runs core's Bucket Doctor on the saved
  disk and lists each check (connection, write, read, presigned link, large uploads, CORS,
  failed-upload clean-up, delete). It writes and deletes one object under
  `_fluxfiles/.doctor/` and works before the disk is enabled. Limited to 5 per minute.
* **Tools > Site Health** gets two asynchronous tests: "FluxFiles storage" (a read-only list
  of one item per enabled cloud disk) and "FluxFiles AI" (a free model lookup that never
  sends an image). Results are cached (1 hour for storage, 12 hours for AI) and cleared when
  you save the settings.

## Storage protection (Apache / nginx)

Files live in `<uploads>/fluxfiles/uploads/` (usually `wp-content/uploads/fluxfiles/uploads/`)
on new installs and in `wp-content/fluxfiles/uploads/` on sites that already had that
folder (nothing is moved on update). The choice is stored once as a location
(`content` or `uploads`, option `fluxfiles_storage_base`) and resolved on every request,
so a moved or cloned site follows its own paths. Override it with the
`FLUXFILES_STORAGE_DIR` constant or the `fluxfiles_storage_base` filter. Your web server
serves the folder directly. On Apache/LiteSpeed the plugin writes `.htaccess` rules there
automatically (deny `_fluxfiles/` bookkeeping and dotfiles, never execute
uploads, serve HTML/SVG as inert downloads). **nginx ignores `.htaccess`** — add
the equivalent yourself:

```nginx
# Adjust the prefix: /wp-content/uploads/fluxfiles/ (new installs) or /wp-content/fluxfiles/
location ^~ /wp-content/uploads/fluxfiles/ {
    location ^~ /wp-content/uploads/fluxfiles/uploads/ {
        allow all;   # the outer `deny all` is inherited otherwise
        add_header X-Content-Type-Options "nosniff" always;
        add_header Content-Security-Policy "sandbox" always;
        location ~* /_fluxfiles/ { deny all; }
        location ~ /\. { deny all; }
        location ~* \.(php[0-9]?|pht|phtml?|phar|phps|pgif|shtml?|stm|cgi|pl|py)$ { deny all; }
        location ~* \.(html?|xht(ml)?|shtml?|xml|xslt?|svgz?)$ {
            add_header X-Content-Type-Options "nosniff" always;
            add_header Content-Security-Policy "sandbox" always;
            add_header Content-Disposition "attachment" always;
        }
    }
    deny all;
}
```

…or enable **private local storage** in the settings: the file manager stops handing
out plain URLs (files stream through the signed REST route) and, on Apache, the folder is
denied by its `.htaccess`. nginx ignores `.htaccess`, so the rule `location ^~ <storage root>/ { deny all; }`
is still needed there (the admin notice shows it, also while private storage is on). Files written
before you switched it on keep their old permissions.

On nginx the plugins screen and Settings → FluxFiles show an admin notice with
these rules (rooted at your real content path) while the local disk is public.
Once the rules are in place, hide it with
`add_filter('fluxfiles_nginx_storage_notice', '__return_false');`.

On multisite the setting is per site, so the deny rule shown with private storage on names only
that site's folder (`<storage root>/sites/<blog id>/`); add one rule per private site.

### Uninstall

Deleting the plugin always removes its settings and rate-limit counters. The stored files,
their metadata/trash/audit/legal-hold tables and the secret key are **kept** unless you tick
"Delete all FluxFiles data when the plugin is deleted" first. With it on, the trash, variants and
other FluxFiles bookkeeping (`_fluxfiles/`, `_variants/`) in its own folder are removed, but the files in the
folder are never deleted (the plugin cannot tell which ones it wrote, and some may predate it); at a custom location set via
`FLUXFILES_STORAGE_DIR` or the `fluxfiles_storage_base` filter only the rate-limit counters are deleted.

### Multisite layout

On a multisite network every site gets its **own** storage root, so one site's
users can never reach another site's files, index, audit log or trash:

| | Single site | Multisite (blog id `N`) |
|---|---|---|
| Storage root | `<uploads>/fluxfiles/` (existing installs: `wp-content/fluxfiles/`) | `<uploads>/fluxfiles/sites/N/` |
| Local disk | `<uploads>/fluxfiles/uploads/` | `<uploads>/fluxfiles/sites/N/uploads/` |
| Disk URL | `…/uploads/fluxfiles/uploads/` | `…/uploads/fluxfiles/sites/N/uploads/` |

`<uploads>` is the main site's uploads folder. Media-cleaner plugins may list these
files as "unused media" because they live under uploads/; exclude `fluxfiles/`.

Blog 1 uses `sites/1/` too. Rate-limit state and the `_fluxfiles/` bookkeeping
live under the site's root; the DB backend was already per-site (`$wpdb->prefix`).
On nginx the admin notice shows the matching `sites/<id>/uploads/` rule.
Upgrading an existing network: see the next section.

Public Share and Intake links are served from the plugin URL of the site that was active
when they were minted, so on multisite (1.0.4+) they also carry the minting site's blog id (`&blog=N`). The recipient
page then calls that site's own REST API, which verifies the token against that site's
secret and storage. An unknown, deleted, archived or malformed blog id gets a 404, and a
forged id only reaches a site whose signature check rejects the token. Links minted on a
sub-site before 1.0.4 were broken and must be re-created; single-site links are unchanged.
This applies to subdirectory and subdomain networks alike.

### Moving a legacy `wp-content/fluxfiles` folder into uploads

Sites that already had `wp-content/fluxfiles/` keep it: FluxFiles never moves it for you
(Tools > Site Health shows a notice with these steps on such sites). It is optional. A move
changes the public URL of every file, so links already inserted into posts, pages and
page-builder data must be rewritten. On a **single site** (the layout is the same under
`sites/<id>/` on multisite, which moves with the folder), from the site root:

1. Back up `wp-content/fluxfiles/` and activate maintenance mode (`wp maintenance-mode activate`).
2. `[ -e wp-content/uploads/fluxfiles ] || mv wp-content/fluxfiles wp-content/uploads/fluxfiles` (same filesystem, so it is instant;
   if `wp-content/uploads/fluxfiles` already exists FluxFiles has started writing there, so
   inspect it and remove only that empty, freshly generated folder first). On multisite the
   target is the **main site's** uploads folder. If your uploads folder is elsewhere, use its path.
3. `wp eval 'update_site_option("fluxfiles_storage_base", "uploads");'` points FluxFiles at the
   new folder. This stores the `uploads` location token (a site option, network-wide on multisite);
   `FLUXFILES_STORAGE_DIR` is not needed.
4. Rewrite the old URLs, dry run first:
   `wp search-replace '/wp-content/fluxfiles/' '/wp-content/uploads/fluxfiles/' --all-tables --dry-run`,
   then again without `--dry-run`. Repeat both with the JSON-escaped form
   (`'\/wp-content\/fluxfiles\/' '\/wp-content\/uploads\/fluxfiles\/'`) that block and page-builder data store,
   and add `--skip-tables=` with FluxFiles' own tables (`wp db tables 'wp_fluxfiles*'`) if the plugin keeps any.
   If `WP_CONTENT_URL` / `WP_CONTENT_DIR` are customised, use your own URL and paths throughout. Media inserted through the block, the media button and
   attachments is stored the same way. URLs pasted into third-party sites still point at the old path.
5. nginx: change any custom rule for `/wp-content/fluxfiles/` to the new path (see above).
   Then `wp maintenance-mode deactivate` and reopen the file manager to check.

To go back, move the folder back and run `wp eval 'update_site_option("fluxfiles_storage_base", "content");'`.

### Upgrading to 1.0.3 on multisite

Up to 1.0.2 every site of a network shared `wp-content/fluxfiles/uploads/`. From
1.0.3 each site reads `wp-content/fluxfiles/sites/<id>/uploads/`, so files that were
not moved will look missing. Single-site installs need nothing.

Do **not** simply `mv fluxfiles/uploads fluxfiles/sites/<id>/`: the first request after
the update has already created `sites/<id>/uploads/` (with a generated `.htaccess`,
`index.php` and an empty `_fluxfiles/`), so that `mv` fails with "Directory not empty".
Follow these steps in order, from `wp-content/`:

1. **Pick `<id>`.** It is the blog id of the site that owned the files, normally the
   main site (`1`). `wp site list --fields=blog_id,url` shows the ids. If the shared
   folder held several sites' files, before step 4 move
   each other site's subfolders out of the shared folder into that site's own
   (`rsync -a --remove-source-files fluxfiles/uploads/<subfolder>/ fluxfiles/sites/<other-id>/uploads/<subfolder>/`,
   then clear the emptied source folders), and run step 5 once per site you moved files to.
2. **Maintenance mode.** Put the network in maintenance mode (`wp maintenance-mode activate`
   or your host's maintenance page) so nobody writes while you copy. Take a backup of
   `wp-content/fluxfiles/`.
3. **Discard the freshly generated bookkeeping, keep the legacy one.** The new root may
   already contain a `_fluxfiles/` created after the update. The legacy index, audit
   log and trash win, so look at it, then remove it:
   `ls -la fluxfiles/sites/<id>/uploads/_fluxfiles`, then
   `rm -rf fluxfiles/sites/<id>/uploads/_fluxfiles`.
   (Anything written to it since the update is only a fresh, empty index; if you let
   users upload before this step, `wp fluxfiles seed` in step 7 re-indexes those files.)
4. **Copy, verify, then delete.**
   ```bash
   rsync -a fluxfiles/uploads/ fluxfiles/sites/<id>/uploads/
   rsync -ain --checksum fluxfiles/uploads/ fluxfiles/sites/<id>/uploads/   # must print nothing
   find fluxfiles/uploads -type f | wc -l; find fluxfiles/sites/<id>/uploads -type f | wc -l  # new >= old
   rm -rf fluxfiles/uploads
   ```
   Only run the last line when the dry run printed nothing and the new count is at
   least the old one. The generated `.htaccess`/`index.php` in the new folder may be
   replaced by the legacy copies; they carry the same protection.
5. **Fix stored attachment URLs, per site.** Media-library attachments created from
   FluxFiles store their URL. Run a dry run first, and only run it for real once the
   files are confirmed at the new path (step 4):
   ```bash
   wp search-replace '/wp-content/fluxfiles/uploads/' '/wp-content/fluxfiles/sites/<id>/uploads/' --url=<site-url> --dry-run
   wp search-replace '/wp-content/fluxfiles/uploads/' '/wp-content/fluxfiles/sites/<id>/uploads/' --url=<site-url>
   ```
   `--url` selects that site's tables (`wp_<id>_posts`, `wp_<id>_postmeta`); do not use
   `--network` or `--all-tables`, which would rewrite other sites' content to the wrong
   folder. Serialized data is handled by WP-CLI.
6. **Check** a few files in Settings → FluxFiles / the media modal of that site, and
   open one attachment URL in a browser.
7. **Re-index and reopen.** `wp fluxfiles seed --url=<site-url>` (existing entries are
   skipped, so the legacy index is kept and only missing files are added), then
   `wp maintenance-mode deactivate`.

Network activation sets up the existing sites in the activation request itself, within a budget
(a large network skips this and every site is then set up on its first request). Tune it with
`add_filter('fluxfiles_activation_max_sites', fn () => 500);` (default 200) and
`add_filter('fluxfiles_activation_budget_seconds', fn () => 20);` (default 10).

## REST API

A proxy is exposed at `/wp-json/fluxfiles/v1/api/fm/*` — `list`, `upload`,
`delete`, `rename`, `move`, `copy`, `mkdir`, `cross-copy`, `cross-move`, `search`,
`metadata`, … . The current WordPress user's identity is bridged into a short-lived
FluxFiles JWT server-side; the signing secret never reaches the browser.

- **Auth.** The iframe calls these routes with `Authorization: Bearer <jwt>` and no
  nonce, which WordPress already treats as a cookie-less request. A Bearer call that
  also carries a *stale* REST nonce (e.g. through `wp.apiFetch`) is let through to
  the JWT check **only** for routes under `/fluxfiles/v1`, and is then run as user 0
  — never as the logged-in cookie user. No other auth error is touched.
  Some hosts never hand `Authorization` to PHP (Apache with CGI/FastCGI, and plain
  permalinks, where WordPress writes no `.htaccess` rewrite block). The UI therefore
  also sends the same token in an `X-FluxFiles-Authorization` header on these routes;
  the plugin reads it only when no `Authorization` value reached PHP, and it goes
  through the identical JWT checks. It is never put in a URL. It carries the same
  token as `Authorization`, so any WAF, CDN or APM log redaction rule for
  `Authorization` must cover `X-FluxFiles-Authorization` too.
- **Rate limits** mirror core: `import-url` has its own bucket (`import_rate_limit`
  claim, else the `fluxfiles_import_rate_limit` filter, default 10/min, checked
  together with the `write` permission before any outbound fetch); `/duplicates`
  and `/usage?refresh=true` share a 2/min bucket (a plain `/usage` is served from a
  cache, `usage_cache_ttl`, default 900 s); `presign` and `c2pa` verify count as
  writes.
- **Audit/webhooks** record tenant-scoped keys, as core does.
- **`/stream` and `/img`** are core's shared `MediaEndpoint`, so they behave exactly
  like standalone: Range requests, the nginx `FLUXFILES_XACCEL` fast path, AVIF/WebP
  negotiation and the preview **watermark overlay**. Mint a token with
  `watermark_enabled` (plus `watermark_type`/`_text`/`_logo_path`/`_position`/
  `_opacity`/`_font_size`) and `/img` composites the mark; a preview-only token is
  never handed the clean original. Their per-sub rate limits default to core's
  (stream 300/min, img 120/min; `FLUXFILES_STREAM_RATE_LIMIT` / `FLUXFILES_IMG_RATE_LIMIT`,
  or the `fluxfiles_rate_limit_{stream,img}` filters; `0` disables). Since 1.3.4 `img` counts only
  images that must be resized; cached images and stored thumbnails use their own bucket (1200/min,
  `FLUXFILES_THUMB_RATE_LIMIT` or the `fluxfiles_rate_limit_thumb` filter).
- **API request limits** default to core's 60 reads / 10 writes per minute
  (`FLUXFILES_RATE_LIMIT_READ` / `FLUXFILES_RATE_LIMIT_WRITE`, or the
  `fluxfiles_rate_limit_read` / `fluxfiles_rate_limit_write` filters, at least 1; a token's
  `rate_read`/`rate_write` claims win). Since 1.3.12 a scoped token's budget is per tenant
  (user plus folder scope), as in core.
- **The UI page** (`/public/index.html`) sends `Referrer-Policy: no-referrer` and
  `Content-Security-Policy: frame-ancestors 'self' <site origins>`. A headless
  front-end on another origin widens it with
  `add_filter('fluxfiles_frame_ancestors', fn ($v) => $v . ' https://app.example.com');`
  (`''` drops the header).

## Updates and add-ons

Updates are new release ZIPs from GitHub Releases (the plugin is submitted to WordPress.org,
not listed there yet). It has no updater, licence key or module-engine settings of its own: those belong to the separate FluxFiles Pro
plugin, which plugs in through the hooks documented in [HOOKS.md](HOOKS.md)
(`fluxfiles_license`, `fluxfiles_module_paths`, `fluxfiles_admin_sections`, ...).
Without it, paid-module routes answer `501 module_not_installed`.

## Enable Import from URL

Import-from-URL is **off by default**. The built-in shortcode, media button and
REST proxy mint tokens through `FluxFilesPlugin::tokenForCurrentUser()`, so the
supported way to turn it on (or set any per-tenant claim) is the
`fluxfiles_token_overrides` filter — add this to your theme or a small plugin:

```php
add_filter('fluxfiles_token_overrides', function (array $overrides, int $userId) {
    $overrides['allow_url_import']     = true;            // required — enables it
    $overrides['max_import_mb']        = 20;             // optional — cap per import (MB)
    $overrides['import_url_allowlist'] = ['*.unsplash.com']; // optional — restrict hosts
    return $overrides;
}, 10, 2);
```

Once enabled, the proxy accepts `POST /wp-json/fluxfiles/v1/api/fm/import-url`
(`{ "url": "…", "path": "…" }`) — SSRF-guarded, sharing the quota/dedup/variants
pipeline. Server-wide defaults come from the `FLUXFILES_IMPORT_*` env vars of the site's
PHP process, except the rate limit: that is the `fluxfiles_import_rate_limit` filter.

## Indexing an existing upload directory

Listing/preview of pre-existing files works out of the box, but **search** relies on
the FluxFiles index files (written when content is created through the API). To make
an existing tree searchable, use the bundled WP-CLI command:

```bash
# Dry run first — report what would be indexed, no writes
wp fluxfiles seed --disk=local --dry-run

# Apply (or target a sub-tree / force re-index)
wp fluxfiles seed --disk=local
wp fluxfiles seed --disk=local --path=user_1
wp fluxfiles seed --disk=local --overwrite

# Existing S3/R2 bucket
wp fluxfiles seed --disk=s3
```

It walks the disk recursively (skipping `_fluxfiles/`, `_variants/`, `*.meta.json`),
creates metadata per file (title from the filename) and tracks folders in
`_fluxfiles/dirs.json`. No WP-CLI? Re-upload through the UI — new uploads register
metadata automatically.

## SFTP disk

The settings page (**Settings → FluxFiles → Cloud**) has an **SFTP** section: host,
port, username, password or a PEM private key (+ passphrase), root folder, and the host
key fingerprint. Pin the fingerprint (and switch on *Require host key*): without it any
host key is trusted. Passwords, keys and passphrases are write-only — the page never
prints them back; leave a field blank to keep it, or tick the box to remove it. Tick
**SFTP** under *Access → Enabled disks* to offer the disk. For per-user servers, a
**BYOB token** still works: mint one in your own code with
`FluxFilesPlugin::generateByobToken()`. `chmod` stays disabled in the plugin.

The host must resolve to a public address. For a server on your own private network,
list it in `define('FLUXFILES_SSRF_ALLOW_HOSTS', 'sftp.internal.example');` in
`wp-config.php` (or as a real env var, comma-separated). Downloads and previews use a
short-lived per-file link that carries the disk config encrypted, capped at 30 minutes.

For the standalone server (or the Docker image) see the
[guide → SFTP disk](https://github.com/thai-pc/fluxfiles/blob/master/docs/guides/GUIDE.md#sftp-disk-vps--shared-hosting).

The plugin has no terminal: `terminal_pty_url` is removed from every token it mints.
(The **burn-in watermark** works in WordPress too.)

## Features

- Multi-storage — Local disk, AWS S3, Cloudflare R2, SFTP (cursor-based pagination)
- Image optimization — automatic WebP variants (thumb / medium / large)
- AI tagging — bring your own key (Anthropic, OpenAI, Gemini, OpenRouter, Groq, Mistral, xAI, Ollama or any OpenAI-compatible endpoint) under Settings → FluxFiles → AI; free, no licence
- Search across file names + metadata (title, alt, caption, tags); folder search
- 16 languages with RTL support; dark mode with auto-detection

## License

MIT — see [LICENSE](LICENSE) for details.

## Links

- Main repository: `https://github.com/thai-pc/fluxfiles`
- Documentation: `https://github.com/thai-pc/fluxfiles#framework-adapters`
- Issues: `https://github.com/thai-pc/fluxfiles/issues`
