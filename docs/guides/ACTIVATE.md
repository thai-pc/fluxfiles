# Activating a paid FluxFiles licence

You bought Pro, Studio or Enterprise and have a licence key. On a standalone, Docker or
Composer (Laravel, Symfony, plain PHP) install, **one command** does the server side:

```bash
php vendor/bin/fluxfiles activate                                     # Composer project
docker exec -it <container> php /app/packages/core/bin/fluxfiles activate   # Docker
php packages/core/bin/fluxfiles activate                              # git clone / release zip
```

Paste the key from your licence e-mail when asked, then press Enter (or pipe it in:
`fluxfiles activate < key.txt`). The command:

1. verifies the key offline;
2. stores it in the data directory (no `.env` edit, no restart);
3. installs every module the licence includes;
4. prints the last step: allowing the features in the token your app mints (see
   [§3](#3-allow-the-feature-in-the-token)).

Check the result any time with `fluxfiles license status`, or in the UI: an operator token
(the `audit` permission, no `prefix`) shows a **Paid modules** panel in the usage dashboard
that names the step each module still needs. Pass `--no-install` to store the
key only. Never pass the key as an argument: it would land in your shell history.

WordPress is different: the free plugin has no licence field; install the **FluxFiles Pro**
add-on and paste the key there (see [WordPress](#wordpress)).

The rest of this page is the manual route (the key in `FLUXFILES_LICENSE_KEY`, modules with
`fluxfiles update`) and the details of each step. Two things have to happen before the
buttons appear:

1. **Install the module** — the paid features are separate packages, not part of the
   free core you already have.
2. **Give the key to your server**, so it will load them.

Then mint a token that allows the feature. All three are below, per platform.

> **`composer require fluxfiles/share` will not work.** The paid packages are private,
> so Packagist has nothing to resolve and Composer fails with "package not found". This
> is the most common wrong first step; use `fluxfiles activate` or `fluxfiles update` instead.

---

## 1. Install the module

### Which command, on which platform

`fluxfiles` is a CLI script. Where it lives depends on how you installed FluxFiles:

| Install | Run |
|---|---|
| **Composer host app** (Laravel, Symfony, plain PHP: `composer require fluxfiles/fluxfiles`) | `php vendor/bin/fluxfiles update share` |
| **Docker** (`docker/Dockerfile.prod` image) | `docker exec <container> php /app/packages/core/bin/fluxfiles update share` |
| **Git clone / release zip** (standalone) | `php packages/core/bin/fluxfiles update share` |

```bash
export FLUXFILES_LICENSE_KEY='eyJhbGciOi…'      # or put it in .env, see step 2
php vendor/bin/fluxfiles update share            # --check to look without installing
php vendor/bin/fluxfiles update --all            # every module your licence includes + every installed one
```

It asks the update server for a **signed** manifest, verifies the signature and the
zip's checksum, and unpacks the module. A failed signature or a mismatched checksum
aborts without writing anything. If the server refuses, the CLI prints the server's
reason (for example `license does not entitle this module`).

**Where the module is written** (first match wins; the autoloader searches the same places):

1. `FLUXFILES_MODULES_PATH`, if you set it: an absolute directory, module goes to `<path>/<module>/`.
2. The data directory's `modules/`, which is **outside `vendor/`** so a redeploy keeps it:
   - `FLUXFILES_STORAGE_PATH/modules`, if you set that variable;
   - Docker image, git clone or release zip: `packages/core/storage/modules`. This is inside the `storage` volume the Docker guide mounts, so mount that volume;
   - Laravel, and any Composer project that has a `storage/` directory: `<project>/storage/fluxfiles/modules`.
3. Only for a Composer project with no `storage/` directory and neither variable set: `vendor/fluxfiles/<module>/`. The CLI then tells you to set `FLUXFILES_STORAGE_PATH`, because the next `composer install` rebuilds `vendor/`.

Modules installed under `vendor/fluxfiles/` by an earlier release are still found, after
these places, so nothing breaks. The next `update` writes the new place, and that copy wins.

`update --all` carries on past a module that fails and exits non-zero if any did, so it
is safe in a deploy script. A module your licence includes but that has no release yet is
skipped. `--check` works with it too (report only).

Module ids: `share`, `intake`, `versioning`, `webhooks`, `ai`, `ocr`, `virus`,
`backup`, `c2pa`, `audit-export`, `sso`, `dlp`, `legal-hold`. Install only the ones your edition includes —
the rest will refuse with `402`. (Optimization used to be a paid module; it is part of
the free core now and needs nothing installed.)

Every module requires PHP 8.1 or newer, like the core, and PHP's `sodium` extension must
be loaded (it verifies the licence signature; without it every key reads as the free
edition). `fluxfiles license status` tells you if it is missing.

You do **not** need `composer dump-autoload`: FluxFiles loads installed modules itself
(`packages/core/modules-autoload.php`), precisely because Composer cannot see a directory that
is not in `composer.json`.

> **Redeploys.** Modules live in the data directory above, not in `vendor/`,
> so `composer install` and a new Docker image no longer remove them (Docker: keep the
> `storage` volume mounted). Running `update --all` as the last step of a deploy is still a
> good habit: it picks up new module releases.
>
> ```bash
> composer install --no-dev --optimize-autoloader
> php vendor/bin/fluxfiles update --all        # needs FLUXFILES_LICENSE_KEY in the deploy environment
> ```

### Docker

Modules install into the image's `storage` directory (`/app/packages/core/storage/modules`).
That is the volume the [Docker guide](GUIDE.md) already mounts for uploads, so they survive an
image upgrade with nothing extra. The key goes in as an environment variable, not baked into
the image.

```bash
docker run -d --name fluxfiles \
  -e FLUXFILES_SECRET=… \
  -e FLUXFILES_LICENSE_KEY='eyJhbGciOi…' \
  -v fluxfiles-data:/app/packages/core/storage \
  fluxfiles-prod

docker exec fluxfiles php /app/packages/core/bin/fluxfiles update --all
docker exec fluxfiles php /app/packages/core/bin/fluxfiles license status
```

To keep modules on a volume of their own, set `FLUXFILES_MODULES_PATH` (for example
`-e FLUXFILES_MODULES_PATH=/data/modules -v fluxfiles-modules:/data/modules`).

PHP-FPM runs as `www-data`: the files `docker exec` creates (as root) are readable by it,
so nothing more is needed. If you run the exec as another user, it must be able to write
to the volume. The image sets `opcache.validate_timestamps=0`, so PHP never re-reads a file
it has already compiled: **reload PHP-FPM or restart the container after EVERY
`fluxfiles update`** (the CLI prints this reminder). A first install of a module needs no
reload, an update of one that is already running does. Because the modules sit on the
volume, a new image only needs the same `-v` and `-e` flags.

### Laravel

1. Put the key in the app's `.env`: `FLUXFILES_LICENSE_KEY=…`
2. Run `php vendor/bin/fluxfiles update --all` (Laravel's own `.env` is read; no extra setup).
3. Modules land in `storage/fluxfiles/modules/`, outside `vendor/`, so `composer install`
   keeps them. With release-per-directory deploys (Capistrano, Deployer, Envoyer), `storage/`
   is normally shared between releases, so install once. Running the command after each deploy
   still picks up new module releases:

   ```bash
   composer install --no-dev --optimize-autoloader
   php vendor/bin/fluxfiles update --all
   php artisan optimize
   ```

   If you moved FluxFiles' storage with `fluxfiles.storage_path` in `config/fluxfiles.php`,
   set `FLUXFILES_STORAGE_PATH` to the same absolute directory, so the CLI writes where the
   app looks.

### Offline (air-gapped) hosts

A server that cannot reach the update server installs from files fetched elsewhere. On any
connected machine with the same key, save the zip and its signed manifest:

```bash
php vendor/bin/fluxfiles update share --download=/tmp/fx      # or: update --all --download=/tmp/fx
# → /tmp/fx/share-1.5.3.zip and /tmp/fx/share-1.5.3.manifest
```

Copy both files to the offline server, then:

```bash
php vendor/bin/fluxfiles install /tmp/fx/share-1.5.3.zip --manifest=/tmp/fx/share-1.5.3.manifest
```

`install` never touches the network. It checks the manifest's signature against the release
key built into core, the zip's sha256 against the manifest, and that the key in
`FLUXFILES_LICENSE_KEY` verifies on this server and includes the module. With an annual key
whose update window has ended, it only accepts a build released inside that window. The
download link in the manifest expires after a few minutes; that does not matter here, because
the bytes are already on disk.

### WordPress

The free WordPress plugin ships no paid modules and has no module installer. Paid modules
come with the separate **FluxFiles Pro** add-on plugin, downloaded from the FluxFiles site
after purchase (never from WordPress.org). Install it next to the free plugin, paste the key
under Settings → FluxFiles → Licence (Network Admin on multisite), and the Share and Intake
modules switch on. Until it is installed, paid routes answer `501 module_not_installed` (or
`402 license_required` if a module is present but unlicensed).

---

## 2. Give the key to your server

The key is verified **offline**, so an air-gapped server works exactly like a connected
one. Only `fluxfiles update` and `fluxfiles license refresh` send it to us (see
[Updates](#updates)).

| Platform | Where the key goes |
|---|---|
| **Any non-WordPress install** | `fluxfiles activate` (stored in the data directory; used when `FLUXFILES_LICENSE_KEY` is empty) |
| **Standalone / Docker** | `FLUXFILES_LICENSE_KEY=…` in `.env`, or a real environment variable |
| **Laravel** | the same, in your app's `.env` |
| **WordPress** | The free plugin has no licence setting. Paste the key into the FluxFiles Pro add-on (Settings → FluxFiles → Licence; one network key on multisite), or define `FLUXFILES_LICENSE_KEY` in `wp-config.php` |

Paste the key whole. It is long and contains dots — a line break in the middle is the
usual cause of "not accepted".

Restart PHP-FPM (or your container) after changing an environment variable. WordPress
needs no restart.

Check it took:

```bash
curl -H "Authorization: Bearer <your-jwt>" https://your-host/api/fm/license
# → {"edition":"pro","status":"active","modules":["share","intake"], …}
```

`"edition":"free"` with a key set means the key did not verify.

The same check from the server's shell, with no token and no key material in the output:

```bash
php vendor/bin/fluxfiles license status          # --json for scripts
```

```
  Edition          studio
  Modules          share, intake, versioning, webhooks, ai, ocr, virus, …
  Enforcement      perpetual
  Expires          2027-11-20
  Updates allowed  yes
  Status           active
  Source           env (FLUXFILES_LICENSE_KEY)
  ext-sodium       loaded
```

`Status` is `active`, `grace` (past `Expires`, inside the grace window) or `expired`
(a perpetual key past its term says so: installed modules keep running, updates are off).
`Source` says whether the key came from the environment or from the refreshed key file
(see [Keeping the key current](#keeping-the-key-current-subscriptions)). It warns when
`ext-sodium` is missing, when a key is set but did not verify, and when no key is set.

---

## 3. Allow the feature in the token

FluxFiles is configured by JWT claims, so installing and licensing a module is not
enough — the **token** has to permit it too. This is what lets you sell one tier to some
of your own users and another to the rest.

```php
$token = fluxfiles_token([
    'user'   => 'user-42',
    'perms'  => ['read', 'write'],
    'claims' => [
        'allow_share'  => true,
        'allow_intake' => true,
    ],
]);
```

Or use the tier preset, which sets the claims an edition includes:

```php
$token = fluxfiles_token(['user' => 'user-42', 'edition' => 'pro']);
```

> **Virus and DLP scanning are fail-closed, so no edition preset turns them on.**
> The `enterprise` preset does *not* include `allow_virus_scan` or `allow_dlp_scan`;
> set them explicitly (own option or the `claims` map). With either claim on, an
> upload is **refused** (not stored unscanned) whenever the scan can't run — module
> not installed, licence missing or lapsed, or the engine (ClamAV/VirusTotal,
> Presidio) unreachable. Only grant them where the engine is configured.

WordPress mints tokens for you. The free plugin has no licence or module-engine settings;
the FluxFiles Pro add-on provides the licence field and per-role toggles for Share and Intake
(Settings → FluxFiles → Paid features). Without Pro, or for any other claim, turn modules on
per token with the `fluxfiles_token_overrides` filter (individual `allow_*` claims, or
`edition` once an add-on registers editions). Engine settings (`FLUXFILES_AIVISION_*`,
`FLUXFILES_DLP_*`, `FLUXFILES_C2PA_MANIFEST`, `FLUXFILES_VIRUSTOTAL_*`,
`FLUXFILES_CLAMSCAN_TIMEOUT`, `FLUXFILES_OCR_MAX_MEGAPIXELS`, `FLUXFILES_WEBHOOK_ALLOW_INTERNAL`,
`FLUXFILES_LEGAL_HOLD_MAX_ACTIVE`) are set as real environment variables on
WordPress (they are not read from `wp-config.php` constants); Pro has no settings screen
for them.

The claim names are in [`CONFIG.md`](../reference/CONFIG.md) — one row per claim, with defaults.

---

## SSO Bridge setup (standalone UI)

`sso` is different from the other modules: it runs **before** an access JWT exists,
so there is no `allow_sso` claim to mint. It puts an OIDC login screen in front of
the standalone `/public/` UI. It is useful when FluxFiles is the login-facing app;
an embed hosted by your own application should normally keep minting tokens there.
It is not available through the Laravel/WordPress proxies.

1. Install the `sso` module and set `FLUXFILES_LICENSE_KEY` as above.
2. Register `https://files.example.com/api/fm/sso/callback` as the exact redirect
   URI with your OIDC provider. Logins use PKCE (S256), so the client must allow it.
3. Configure the server and restart PHP-FPM/container:

```dotenv
FLUXFILES_SSO_ENABLED=true
FLUXFILES_SSO_OIDC_ISSUER=https://id.example.com/realms/acme
FLUXFILES_SSO_OIDC_CLIENT_ID=fluxfiles
FLUXFILES_SSO_OIDC_CLIENT_SECRET=server-side-secret
FLUXFILES_SSO_OIDC_REDIRECT_URI=https://files.example.com/api/fm/sso/callback
FLUXFILES_SSO_CLAIMS_MAP='{"admins":{"perms":["read","write","delete","audit"],"disks":["local"]},"editors":{"perms":["read","write"],"disks":["local"],"prefix":"team/","claims":{"owner_only":true}}}'
```

`FLUXFILES_SSO_CLAIMS_MAP` maps an IdP group/role to the normal
`fluxfiles_token()` options object. Exactly one entry applies: the **first entry in
the order you wrote the map** whose group the user holds — the IdP's own group order
is ignored — so list the most-privileged group first. Values are used as written:
there is no per-user placeholder, so a shared `prefix` plus `owner_only` (as above) is
the way to give a group one folder in which each user manages only their own uploads.
Set `FLUXFILES_SSO_GROUPS_CLAIM` when the IdP uses a different group path, or provide
`FLUXFILES_SSO_DEFAULT_CLAIMS` only when a deliberate fallback is appropriate.
An empty map/default fails closed with `403 sso_no_mapping`.

The FluxFiles user id (what `owner_only`, the audit log and per-user prefixes key on)
is the IdP's `sub` by default. `FLUXFILES_SSO_USER_CLAIM=email` uses the email address
**only when the IdP marks it verified**, falling back to `sub` otherwise; switching it on
an existing install changes every user's id. OIDC is the only protocol; SAML is not
supported. The complete variable reference, including rate limits and token TTL, is in
[`CONFIG.md`](../reference/CONFIG.md#4-server-env-vars-server-wide).

---

## What each error means

The three checks are separate on purpose, so a failure tells you which one to fix.

| Response | Meaning | Fix |
|---|---|---|
| `501 module_not_installed` | the code is not there | step 1 |
| `501 module_update_required` | the module is installed but older than this core needs (core 2.0 only runs module API level 2 builds; a level-1 module is never called) | run `fluxfiles update <module>` |
| `501 core_update_required` | the module was built for a newer FluxFiles core than this one (`error_params`: `module_api`, `core_api`) | update FluxFiles itself (`composer update fluxfiles/fluxfiles`, a new image or release zip), then retry |
| `402 license_required` | installed, but no valid key | step 2 |
| `402 module_not_in_plan` | your licence is valid, but its edition does not include this module (the message names both) | upgrade the plan, or stop minting the claim that enables it |
| `402 license_expired` | a subscription key is past its payment-recovery grace | renew to re-enable paid-module endpoints; files and module records are retained |
| `403 allow_<x>_forbidden` | installed and licensed, but this token does not allow it | step 3 |

---

## Updates

```bash
php vendor/bin/fluxfiles update share --check    # is there a newer build?
php vendor/bin/fluxfiles update share            # install it
php vendor/bin/fluxfiles update --all            # all entitled + installed modules; non-zero exit if any failed
php vendor/bin/fluxfiles update --all --download=/tmp/fx   # save zips + signed manifests for an offline host
```

(Docker: `docker exec <container> php /app/packages/core/bin/fluxfiles ...`.)

`fluxfiles update` first refreshes your licence key (see below), then sends the newest one.
Add `--no-refresh` to skip that for one run.

### Keeping the key current (subscriptions)

A monthly plan mints a new key on every paid renewal. You do not have to paste it:

```bash
php vendor/bin/fluxfiles license refresh            # fetch + store the newest key of your subscription
php vendor/bin/fluxfiles license refresh --check    # ask, write nothing
php vendor/bin/fluxfiles license refresh --print    # print the new key (never stored), for Vault/k8s secrets
```

```cron
17 4 * * * cd /path/to/project && sudo -u www-data php vendor/bin/fluxfiles license refresh
```

**Run it as the web user.** The file must be readable by PHP-FPM, otherwise the refreshed
key is silently ignored and the paid modules switch off at `expires + grace`. A root or
deploy-user CLI creates the file for its own user; FluxFiles then gives it the storage
directory's group (mode 0640) when it can, and warns (also in `fluxfiles about`) when the
web user still cannot read it. The safe pattern is `sudo -u www-data php vendor/bin/fluxfiles ...`
or, in Docker, `docker exec -u www-data <container> php vendor/bin/fluxfiles ...`; or
pre-create the file 0640 with the FPM group. Cron and PHP-FPM must also see the same
`FLUXFILES_STORAGE_PATH` / `FLUXFILES_LICENSE_FILE`. The lock uses `flock()`, which is
unreliable on some NFS mounts: keep the file on a local disk.

The key you pasted stays in `FLUXFILES_LICENSE_KEY`. The new one is kept in a separate
server-local file (`FLUXFILES_LICENSE_FILE`, default `<storage>/license/license-refresh.json` in a directory FluxFiles creates (0750, deny-all `.htaccess`); the file is 0600, or 0640 with the storage directory's group when the CLI runs as another group than PHP-FPM,
never web-served) that is used only while it was derived from that exact key and is newer.
Paste a different key and the file steps aside until the next refresh; delete the file to
revert. On a Composer or Laravel install the default path is inside `vendor/`, which `composer install`
wipes (the CLI warns): set `FLUXFILES_LICENSE_FILE` to a path outside it, for example
`/var/www/app/storage/app/fluxfiles-license.json`. Exit codes: `0` refreshed or current, `1` usage/config,
`2` network/server (retry), `3` not available for this licence (revoked, unknown, too old,
or a plan change that would shorten the term: paste the key from your e-mail).
Refresh never runs inside a web request by default, and `FLUXFILES_LICENSE_REFRESH=false`
stops the automatic call in `fluxfiles update` for air-gapped servers.

**No cron? Opt in to in-process refresh.** Set `FLUXFILES_LICENSE_AUTO_REFRESH=1` (default
off) on the standalone/Composer API and a monthly key that is within 7 days of its `expires`
(or past it, inside the grace) refreshes itself: after a response has been sent, one
request asks the licence server for the newest key and stores it exactly as
`fluxfiles license refresh` would (verified offline, strictly newer, derived from your
`FLUXFILES_LICENSE_KEY`). It tries at most once per 6 hours, never delays a response
(`fastcgi_finish_request()` where PHP-FPM has it), swallows every error and logs a failure
once per 6 hours. The trade-off: with this on, your server contacts the vendor licence
server (the same `POST /refresh` the CLI makes, key in an `Authorization` header) when a
monthly key nears expiry, and only then; annual keys never do. PHP-FPM must be able to write
`FLUXFILES_LICENSE_FILE` (the cron path usually runs as the web user for that reason). It
does nothing in the WordPress plugin: FluxFiles Pro refreshes from its own cron. A working
cron is still the more predictable choice.

The free WordPress plugin has no updater of its own: install a newer ZIP from the
[releases page](https://github.com/thai-pc/fluxfiles/releases?q=wordpress-v). The FluxFiles
Pro add-on updates itself and the paid modules it bundles.

Updates are gated by the support window on your key, not by whether the software runs.
Annual/perpetual terms keep every installed module running indefinitely when the term
ends — renewal only restores new builds and support. Monthly subscriptions have a
seven-day payment-recovery grace; after it ends paid-module endpoints are disabled until
renewal, but FluxFiles never deletes files, module records, versions, audit data, or
shares.

An annual key whose term has ended can still re-download the newest build of a module
**released on or before its end date** (a Composer/CI/Docker rebuild of `vendor/` does not
lose the modules you own); builds released after it need a renewal. That download is marked
`pinned` in the signed manifest, and an annual key never gets a later build than its window.
A **refunded or revoked** key loses updates and support (the update server refuses it);
what is already installed is not removed. Monthly subscription keys stop at expiry (plus the
grace above).

---

## If it still does not work

- `GET /api/fm/license` is the fastest signal: it reports what the server actually
  verified, and needs no module installed.
- `fluxfiles license status` shows the effective licence and whether `ext-sodium` is loaded.
- A module that "installed" but still answers `501 module_not_installed` was written
  somewhere the autoloader does not look, or was wiped by a redeploy: see
  [where the module is written](#which-command-on-which-platform). `FLUXFILES_MODULES_PATH`
  must be set for the web process too, not only for the CLI.
- The module is `<modules dir>/<module>/src/…` — a zip unpacked one directory too
  deep (`vendor/fluxfiles/share/share/src/…`) looks identical in a file listing and
  loads nothing.
- Check the module id matches the feature: Share is `share`, Upload Portals is
  `intake`.
