# Deployment (self-host)

Web server config, directory permissions, and upload-size limits for running
FluxFiles yourself. Nothing about selling FluxFiles (Polar, the licence server,
module hosting) applies here.

Requires PHP **8.1 or newer** (8.1–8.5 tested; keep your PHP on a security-patched release) with `gd`, `curl`, `json`,
`openssl`, `mbstring`, `fileinfo`. Optional binaries: Ghostscript **≥ 10.05.0** (PDF
optimize, PDF posters — an older `gs` is treated as absent), ffmpeg (video posters),
ClamAV / tesseract / c2patool for the matching paid modules. All of them run with a
minimal environment, never the PHP process's own.

## Nginx

```nginx
server {
    listen 443 ssl http2;
    server_name fm.yourdomain.com;
    root /var/www/fluxfiles/packages/core;

    # SSL
    ssl_certificate     /etc/ssl/certs/fm.yourdomain.com.pem;
    ssl_certificate_key /etc/ssl/private/fm.yourdomain.com.key;

    # Max request body — must be >= the largest `max_upload` (MB) you issue in a
    # JWT, or nginx rejects big uploads with 413 BEFORE the request reaches PHP.
    # Set this a bit above your biggest per-file limit (here: 100 MB).
    client_max_body_size 100M;

    # API — everything under /api/ goes to the ONE PHP entrypoint. Never use
    # `try_files $uri ...` here and never a generic `location ~ \.php$`: either lets a
    # request name another script (tests/generate-token.php prints a full-privilege JWT;
    # scripts/*.php, vendor/**/*.php, embed.php and config/disks.php are not web endpoints).
    location /api/ {
        rewrite ^ /api/index.php last;
    }

    # Public HTML — MUST go through PHP so the resolved locale (messages + dir)
    # is injected before the UI boots. A plain `try_files $uri ...` would serve
    # the static index.html first and skip PHP, causing a flash of raw i18n keys.
    location = /public           { rewrite ^ /api/index.php last; }
    location = /public/          { rewrite ^ /api/index.php last; }
    location = /public/index.html { rewrite ^ /api/index.php last; }

    # Static assets (JS, CSS)
    location /assets/ {
        expires 30d;
        add_header Cache-Control "public, immutable";
    }

    # SDK file (core ships fluxfiles.js and fluxfiles.min.js in its root)
    location ~ ^/fluxfiles(\.min)?\.js$ {
        expires 7d;
        add_header Cache-Control "public";
    }

    # Never expose storage-resident bookkeeping (metadata, audit and trash).
    # A regex location (it guards every non-`^~` location; the `^~`
    # /storage/uploads/ block below repeats it as a nested rule) because a path-scoped token keeps its bookkeeping at
    # `<prefix>/_fluxfiles/…`, so the directory is usually NESTED — a
    # `^~ /storage/uploads/_fluxfiles/` prefix rule only covers the unscoped
    # layout. Case-insensitive (`~*`) since on a case-insensitive filesystem
    # `_FLUXFILES/` resolves to the same directory. `_variants/` is deliberately
    # not blocked: variant URLs are public by design.
    location ~* /_fluxfiles/ { deny all; }

    # Everything else under storage/ is server runtime state, not public content:
    # tus/ (partial resumable uploads), rate-limit state, locks, caches. `^~` stops the `\.php$` regex
    # from claiming a file in there.
    # /storage/uploads/ below is a longer prefix, so public uploads still serve.
    location ^~ /storage/ { deny all; }

    # Uploaded files (local disk only).
    # Security: stop MIME-sniffing and neutralize active content (e.g. <script>
    # inside an uploaded SVG/HTML) so user files can't run as same-origin XSS.
    location ^~ /storage/uploads/ {
        alias /var/www/fluxfiles/packages/core/storage/uploads/;
        expires 7d;
        add_header Cache-Control "public";
        add_header X-Content-Type-Options "nosniff" always;
        add_header Content-Security-Policy "sandbox" always;
        # `^~` above means nginx does NOT consult the server-level regex locations
        # for anything under here — so the `\.php$` FastCGI rule can never execute
        # an uploaded file, and the deny rules must be repeated as nested locations.
        location ~* /_fluxfiles/ { deny all; }
        location ~ /\. { deny all; }
        # Belt-and-braces: never hand a script-shaped upload to any handler.
        location ~* \.(php[0-9]?|pht|phtml?|phar|phps|pgif|shtml?|stm|cgi|pl|py|jsp|aspx?)$ { deny all; }
        # HTML/SVG are never safe to render inline — force download.
        location ~* \.(html?|xht(ml)?|shtml?|xml|xslt?|svgz?)$ {
            add_header X-Content-Type-Options "nosniff" always;
            add_header Content-Security-Policy "sandbox" always;
            add_header Content-Disposition "attachment" always;
        }
    }

    # PHP-FPM: api/index.php is the only script that ever runs (exact match wins
    # over every regex location).
    location = /api/index.php {
        fastcgi_pass unix:/run/php/php8.2-fpm.sock;
        fastcgi_param SCRIPT_FILENAME $document_root/api/index.php;
        include fastcgi_params;
        fastcgi_read_timeout 300;
    }

    # Any other script-shaped path: 404, never a handler and never raw source.
    location ~* \.(php[0-9]?|pht|phtml?|phar|phps|inc)$ { return 404; }

    # Block dotfiles and sensitive paths
    location ~ /\. { deny all; }
    location /storage/rate_limit { deny all; }   # rate_limit.json + rate_limit.d/ shards
    location /_fluxfiles/ { deny all; }

    # Default-deny: composer.json/lock, vendor/, bin/, scripts/, tests/, config/, db/,
    # lang/ and embed.php are not public; only the locations above are served.
    location /public/ { }
    location / { return 404; }
}
```

> **Private local media:** when `FLUXFILES_LOCAL_PRIVATE=true`, do not serve
> `/storage/uploads/` publicly at all — otherwise its static URL bypasses the
> token-gated `/api/fm/stream` route. Remove the uploads `location` above and,
> for nginx's efficient Range handling, add the internal `/_ff_media/` location
> from [`docker/nginx.conf`](../../docker/nginx.conf), then set
> `FLUXFILES_XACCEL=/_ff_media`. The stock Docker nginx config serves public
> local uploads; derive it before enabling private-local mode.

## Apache (.htaccess)

```apache
RewriteEngine On

# API routes
RewriteRule ^api/(.*)$ api/index.php [QSA,L]

# api/index.php is the ONLY PHP script that may run over HTTP. Deny every other .php
# (tests/generate-token.php prints a full-privilege JWT; scripts/, vendor/, embed.php,
# config/disks.php are not endpoints) and the dev/runtime trees outright. This must come
# AFTER the api/ rule above so /api/* still reaches the entrypoint.
RewriteRule ^(vendor|tests|scripts|bin|config|db|lang|docker)/ - [F,L,NC]
RewriteCond %{REQUEST_URI} !^/api/index\.php$
RewriteRule \.php[0-9]?$ - [F,L,NC]

# Public HTML through PHP for locale injection
RewriteRule ^public/(index\.html)?$ api/index.php [QSA,L]

# Never expose storage-resident bookkeeping through the public uploads path.
# `_fluxfiles/` at ANY depth (a path-scoped token keeps its bookkeeping at
# `<prefix>/_fluxfiles/…`) and case-insensitively (NC) — on a case-insensitive
# filesystem `_FLUXFILES/` is the same directory. `_variants/` stays public.
RewriteRule (^|/)_fluxfiles/ - [F,L,NC]

# Block sensitive files
<FilesMatch "^\.env|composer\.(json|lock)">
    Require all denied
</FilesMatch>

# Everything under storage/ except uploads/ is server runtime state
# (rate_limit.json + rate_limit.d/, demo_ip.json, tus/ partial uploads).
RewriteRule ^storage/(?!uploads/) - [F,L,NC]
# Dotfiles anywhere (.env, an uploaded .user.ini/.htaccess, .git/…).
RewriteRule (^|/)\. - [F,L]
```

**Built-in guard on local disks.** Whenever core writes into a `_fluxfiles/`
directory on a LOCAL disk (the disk root and every `<prefix>/_fluxfiles/`), it
also drops a deny-all `.htaccess` (Apache 2.2 and 2.4) and an empty `index.html`
(no autoindex) there, only when missing — an operator-edited file is never
overwritten, and S3/R2/SFTP disks are never touched. Apache honours it when
`AllowOverride` permits `.htaccess`; **nginx ignores it**, so keep the
`location ~* /_fluxfiles/ { deny all; }` rule above. That directory holds the
audit log (user ids, IPs, user agents), the file index, the trashed files
themselves, metadata sidecars, and the fixity/usage/optimize state — never
serve it. This matters most when the disk `root` sits inside the web root
(e.g. Laravel's `public_path('uploads')`).

And in `storage/uploads/.htaccess` (user content — never execute it, never let
it render as same-origin active content):

```apache
# No script handler of any kind for user uploads.
<IfModule mod_php.c>
    php_flag engine off
</IfModule>
<IfModule mod_php7.c>
    php_flag engine off
</IfModule>
RemoveHandler .php .php3 .php4 .php5 .php7 .php8 .pht .phtml .phar .cgi .pl .py .shtml
RemoveType .php .php3 .php4 .php5 .php7 .php8 .pht .phtml .phar
Options -ExecCGI -Includes -Indexes
<FilesMatch "\.(?i:php[0-9]?|pht|phtml?|phar|phps|pgif|shtml?|stm|cgi|pl|py)$">
    Require all denied
</FilesMatch>

<IfModule mod_headers.c>
    Header always set X-Content-Type-Options "nosniff"
    Header always set Content-Security-Policy "sandbox"
    # Apache maps every extension in a name, so `a.html.zz` is text/html: match `(\.|$)`.
    <FilesMatch "\.(?i:html?|xht(ml)?|shtml?|xml|xslt?|svgz?)(\.|$)">
        Header always set Content-Disposition "attachment"
    </FilesMatch>
</IfModule>
<FilesMatch "\.(?i:html?|xht(ml)?|shtml?|xml|xslt?)(\.|$)">
    ForceType application/octet-stream
</FilesMatch>
```

Core also drops a smaller version of this file (nosniff, CSP `sandbox` on every file, `attachment` for the HTML/XML/SVG family including multi-extension names such as `a.html.zz`, deny `.php`-family names) into a **local** disk root on the first write, as a fallback: it never overwrites an `.htaccess` you wrote (or the WordPress plugin's), only an older copy of its own (core 1.8.6 widened it) and is skipped when the root holds an `index.php` (a site docroot). It needs `AllowOverride FileInfo AuthConfig` and does nothing on nginx, so keep the `add_header` rules above there.

## Compression

The page loads the minified `fm.min.js`, ~107 KB raw (~30 KB gzipped); the UI HTML
is ~227 KB (~36 KB). The bundled [`docker/nginx.conf`](../../docker/nginx.conf) enables gzip; on your own
server turn it on too.

nginx (inside `server { }`; `text/html` is compressed by default):

```nginx
gzip on;
gzip_comp_level 6;
gzip_vary on;
gzip_min_length 1024;
gzip_types text/css application/javascript application/json image/svg+xml text/plain;
```

Apache (`mod_deflate`):

```apache
<IfModule mod_deflate.c>
    AddOutputFilterByType DEFLATE text/html text/css text/plain application/javascript application/json image/svg+xml
</IfModule>
```

You can cache `/assets/` for a year instead of the 30 days above, with
`Cache-Control: public, max-age=31536000, immutable`: every asset URL carries a `?v=` content hash, and the lazily loaded
vendor files (CodeMirror) reuse fm.js's hash. The HTML itself is sent
with `no-cache` plus an `ETag` and answers `304` on revalidation (not in demo
mode, whose page embeds a per-visitor token).

> On Laravel/WordPress hosts the host web server (or CDN) decides compression and
> static caching; configure it there, FluxFiles does not compress responses itself.

## Directory Permissions

```bash
# Set ownership
cd /var/www/fluxfiles/packages/core   # the `root` of the nginx block above
chown -R www-data:www-data storage/

# Owner-only: directories 0750, files 0640 (no world access)
find storage -type d -exec chmod 750 {} +
find storage -type f -exec chmod 640 {} +
chmod 600 .env
chmod 600 storage/rate_limit.json   # if exists
chmod -R go-rwx storage/rate_limit.d # if exists (per-user rate-limit shards)
```

Do not use `chmod -R 755 storage/` (or `777`): `storage/` holds the licence key
file, the audit log (with client IPs), tus staging and lock files, none of which
should be readable by other local users. The owner must be the PHP-FPM user. If
nginx/Apache runs as a different user and serves a public disk directly, grant it
read access to that disk root only (a shared group, or the `0755` folders described
below), not to all of `storage/`.

**Folders on a public local disk** (one the web server serves directly, i.e. not
`FLUXFILES_LOCAL_PRIVATE=true`) are created `0755`, so nginx/Apache can read them
even when they run as a different user than PHP. A private disk keeps `0700`.
Before core 0.2.116 every new folder was `0700`, which made files in new folders
404/403 when the web server and php-fpm used different users. Fix folders created
by older versions once:

```bash
find /path/to/public/disk/root -type d -perm 700 -not -path '*/_fluxfiles*' -exec chmod 755 {} +
```

`_fluxfiles/` (audit log, index, trashed and versioned file bytes) stays `0700` on
every disk: core re-tightens it whenever it writes there. That is only a backstop.
The web server must still deny `_fluxfiles/` (see the nginx rule above), and the
`.htaccess` core writes there only covers Apache.

A **private** disk keeps `0700` folders, so it can only be read through PHP. If you
use the nginx `X-Accel-Redirect` fast path for `/api/fm/stream`, nginx must run as
the same user (or group, with the folders opened to it) as php-fpm.

`storage/` also holds `tus/` (partial resumable uploads, swept after 24 h). On a
**multi-node** deployment behind a load balancer, either share
`<FLUXFILES_STORAGE_PATH>/tus/` between the nodes or use sticky sessions — a tus
`PATCH` must reach the node that holds the upload's partial bytes.

## Quota and abandoned uploads

The `max_storage` quota is checked before a write and without a lock (FluxFiles
keeps no server-side state to serialise writers). N concurrent uploads can
therefore overshoot it by up to about (N-1) x `max_upload`. Treat the quota as a
soft limit, not a hard billing boundary.

On S3/R2 disks, chunked uploads that are started and never finished leave
incomplete multipart parts in the bucket. They are invisible to the quota but still
billed. Add a lifecycle rule that aborts them, for example after 1 day:

```json
{"Rules":[{"ID":"abort-incomplete-multipart","Status":"Enabled","Filter":{"Prefix":""},
  "AbortIncompleteMultipartUpload":{"DaysAfterInitiation":1}}]}
```

## Who may frame the UI (`FLUXFILES_FRAME_ANCESTORS`)

`FLUXFILES_FRAME_ANCESTORS` is the source list FluxFiles sends as the CSP
`frame-ancestors` directive on `/public/` and the public module pages, so only your
app can embed the UI (clickjacking). When it is unset the list falls back to
`'self'` plus `FLUXFILES_ALLOWED_ORIGINS`; if neither is set no header is sent and
any site can frame the UI (SSO and demo pages default to `'self'`). Set both in
production, to your app's exact origins. `X-Frame-Options` is deliberately not
sent: it has no multi-origin form.

## Upload size limits (three layers)

A large upload must pass **three** independent limits — the smallest one wins.
The JWT `max_upload` is the only one FluxFiles controls; the other two are your
server/PHP config and must be **≥** your largest `max_upload`, or files are
rejected *before* reaching the app (often as a confusing `413` or
`400 No file uploaded` instead of FluxFiles' own `413 upload_too_large`).

| Layer | Setting | Where | Note |
|-------|---------|-------|------|
| Web server | `client_max_body_size` (nginx) / `LimitRequestBody` (Apache) | nginx `server`/`http` block | Rejects the request body if too big. |
| PHP | `upload_max_filesize` **and** `post_max_size` | `php.ini` (or php-fpm pool) | `post_max_size` must be ≥ `upload_max_filesize`; both ≥ your `max_upload`. |
| FluxFiles | `max_upload` (JWT claim, **MB, per file**) | issued in your token | Returns `413 upload_too_large` when exceeded. |

```ini
; php.ini — example for a 100 MB per-file limit
upload_max_filesize = 100M
post_max_size       = 110M     ; a little above upload_max_filesize
```

> Two paths avoid the PHP limits for big files. **S3/R2 disks:** files larger than
> 10 MB use chunked (multipart) upload, which sends 5 MB parts directly to the bucket,
> bypassing `post_max_size`. **Local/SFTP disks (standalone core):** files larger than
> 8 MB use resumable **tus** upload in small chunks, so only each chunk — not the whole
> file — has to fit the web-server/PHP body limits, and `max_upload` still caps the total.
> Behind the Laravel/WordPress proxies there is no `/tus` route, so local uploads there
> are a single request and the PHP/nginx limits above apply in full.

## Large libraries: when to switch to the database backend

With the default JSON backend (`FLUXFILES_STORAGE_BACKEND=json`), each disk keeps
**one** metadata index, `_fluxfiles/index.json`, covering every file on that disk
across all tenants. Every list page reads and decodes the whole file. Every
upload, rename, move or delete rewrites the whole file while holding a lock.
Cost grows with the number of files on the disk, not the number in the folder
being opened. Measured on a local disk (PHP 8.2, one list page of 200 items):

| Files on the disk | `index.json` | One list page | PHP peak memory |
|---|---|---|---|
| 1,500 | 0.3 MB | 18 ms | 7 MB |
| 20,500 | 5.5 MB | 66 ms | 58 MB |
| 100,500 | 27.7 MB | 299 ms | 269 MB |

On S3/R2 add the transfer of the whole file on each request. Past roughly
20,000 files (or a `memory_limit` under 256 MB), use the database backend:
set `FLUXFILES_DB_DSN`, create the tables with `php scripts/fluxfiles-migrate.php`,
import the existing bookkeeping once with `php scripts/migrate-json-to-db.php --disk=<name>`
(check it with `--verify`), then set `FLUXFILES_STORAGE_BACKEND=db`.
The database backend reads and writes only the rows a request needs instead of
one file covering the whole disk. File bytes stay in your storage either way. See
`docs/design/DB-STORAGE-MIGRATION-DESIGN.md`.

The server warns before this becomes a problem. When the index passes
`FLUXFILES_INDEX_WARN_MB` (default 5), it logs a warning at most once an hour
per disk. The usage dashboard also shows operators (tokens with no `prefix`) a
banner.

### S3, R2 and SFTP with several app servers

With the JSON backend, the bookkeeping files in `_fluxfiles/` (index, folder and
trash manifests, legal holds, the audit log) are rewritten as a whole. On a local
disk a file lock orders the writers. S3, R2 and SFTP have no locks, so FluxFiles
locks on the **app server** instead: one lock file per storage location under
`FLUXFILES_LOCK_PATH` (default `<FLUXFILES_STORAGE_PATH>/locks`, then the system
temp dir). That orders every PHP worker of one server. A request waits at most
30 seconds for the lock, then writes without it and logs a warning;
`FLUXFILES_LOCK_PATH=off` turns the locks off.

It cannot order **two or more app servers** writing the same bucket or SFTP root.
Concurrent writes from different servers can then lose an audit line or a legal
hold without any error. If you run several app servers against one S3/R2/SFTP
disk, use the database backend (`FLUXFILES_STORAGE_BACKEND=db`), which keeps that
bookkeeping in your database with real transactions. This matters most when you
rely on legal holds or the audit log for compliance.

The Share, Intake and Versioning modules keep their own records in `_fluxfiles/` on the
disk with either backend. On S3, R2 and SFTP they are locked the same way, on one app
server only (share 1.6.4, intake 1.9.5, versioning 1.4.4 or newer), so the database
backend does not order writes to them from several servers.

## Repairing the trash manifest

If `_fluxfiles/trash.json` is lost or corrupt, the trashed files are still under
`_fluxfiles/trash/<id>/`. Rebuild the manifest from them (JSON backend only):

```bash
php vendor/bin/fluxfiles trash:reconcile --disk=local --dry-run   # report only
php vendor/bin/fluxfiles trash:reconcile --disk=local             # apply
```

A recovered entry has lost its original location, owner and metadata: a file restores to
the disk root and a folder to `recovered-<id>`. `--prune` also drops manifest entries whose
files are gone.

The trash of every tenant sits at the disk root, so one run covers them all, but **tenants do
not get their entries back**. A recovered entry is outside every `prefix`, and it has no
owner, so tokens with a `prefix` or `owner_only` do not see it. Restore it with a token that
has neither, then move the file to where it belongs. A legal hold placed on the old path no
longer covers a recovered entry, so check your holds before emptying the trash.

## CLI health checks

Two commands check the integrations from the shell (standalone installs; they read the
same `.env` / `FLUXFILES_*` variables as the server, and write no audit entry).

```bash
php bin/fluxfiles doctor [disk] [--origin=https://app.example] [--json]
php bin/fluxfiles ai:test [--cheap] [--json]
```

- `doctor` **writes and deletes a small probe on the real disk** (under `_fluxfiles/.doctor/`;
  on S3 also a probe object and one multipart upload that it opens and aborts). Run it as the
  web server user, never as root or a deploy user: `sudo -u www-data php bin/fluxfiles doctor`,
  or in Docker `docker exec -u www-data <container> php bin/fluxfiles doctor`. Otherwise it can
  leave a root-owned `_fluxfiles/` the web server cannot write to, or report a false failure
  (the CLI warns on stderr when it runs as root or as a non-owner of the disk root).
  It runs the same Bucket Doctor as the UI's Doctor panel on a disk from
  `config/disks.php` (default `local`; per-token BYOB disks are out of scope) and prints
  `OK|WARN|FAIL  <check> - message` with `fix:` lines. `--origin` also checks the bucket's
  CORS for that origin. Exit code 0 is ok or warnings only, 1 a usage/config problem
  (unknown disk, unreadable disk config), 2 a failed check.
- `ai:test` checks the AI provider configured in `FLUXFILES_AI_*`. Without `--cheap` it sends
  one tiny real vision call (a few tokens, billed by the provider). `--cheap` only looks the
  model up at the provider: free, and it catches a retired model, a revoked key or a
  model without vision. It never prints the API key, and the base URL and its host appear as `<base-url>`/`<host>` in error text.
  On an endpoint with no model lookup (a gateway or proxy, `compatible`, `ollama`), `--cheap`
  checks nothing: it prints `not verified` and still exits 0, so schedule the paid test there
  (or watch for that line). Exit code 0 is ok, 1
  not configured/usage, 2 the test failed (the output names the code and the fix).

`--cheap` is the one to schedule, for example daily:

```cron
15 6 * * *  cd /var/www/fluxfiles && php bin/fluxfiles ai:test --cheap || echo "FluxFiles AI check failed" | mail -s "FluxFiles AI" ops@example.com
```

## Scheduled e-mail notices (cron)

Expiry warnings, intake digests and document-request reminders are sent by a sweep, and
nothing runs on its own. On a standalone install, run it hourly from the system cron:

```cron
0 * * * *  cd /var/www/fluxfiles && php bin/fluxfiles notify:run --disk=local --discover
```

```bash
php bin/fluxfiles notify:run [--disk=local] [--prefix=<p>]... [--prefixes-file=<path>] [--discover] [--dry-run] [--max=50]
```

It needs the Intake or Share module (installed and licensed) and a mail transport
(`FLUXFILES_MAIL_TRANSPORT` plus its settings).

**What one run covers.** The sweep reads one tenant store per prefix
(`<prefix>/_fluxfiles/intakes.json` and `shares.json`) and mails only the recipients sealed
in each record: it never reads `notify_*` settings, so there is no env var that redirects
a notice. A run covers exactly the stores you point it at:

- `--prefix=<p>`, repeatable, and `--prefixes-file=<path>` (one prefix per line, `#`
  comments allowed) name tenants explicitly. This is the way for S3 / SFTP disks.
- `--discover` (local disks only) walks the disk root for every
  `*/_fluxfiles/intakes.json` / `shares.json`: depth up to 6, at most 10 000 stores per run,
  `_fluxfiles/trash` and symlinks skipped. It stops at the cap and says so.
- With none of these, only the empty prefix is swept, i.e. portals and links created by
  tokens without a `prefix`. If your tokens carry per-user prefixes, use `--discover` or list
  them; otherwise their reminders and expiry notices never go out.

`--max` is shared by the whole run. The output reports how many stores were swept.
`--dry-run` reports what would be sent without sending. Exit code 0 is success, 1 a
usage/config problem (no module, no transport, short secret, bad option), 2 a failed sweep
(a storage or unexpected error; a store that fails is named and the others still run). The
sweep is at-most-once, so a missed hour loses no mail and a second run never double-sends.
Laravel has `php artisan fluxfiles:notify-run` instead (see the Laravel README) and
WordPress Pro schedules it itself through WP-cron.
