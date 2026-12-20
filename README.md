# FluxFiles

<p align="center">
  <img src="docs/assets/fluxfiles-demo.gif" alt="FluxFiles: browsing folders, uploading a photo and opening its details" width="900">
</p>

<p align="center">
  <a href="https://packagist.org/packages/fluxfiles/fluxfiles"><img alt="Core on Packagist" src="https://img.shields.io/packagist/v/fluxfiles/fluxfiles?label=core&color=f28d1a"></a>
  <a href="https://packagist.org/packages/fluxfiles/laravel"><img alt="Laravel adapter" src="https://img.shields.io/packagist/v/fluxfiles/laravel?label=laravel&color=ff2d20"></a>
  <a href="https://github.com/thai-pc/fluxfiles/releases?q=wordpress"><img alt="WordPress plugin" src="https://img.shields.io/github/v/tag/thai-pc/fluxfiles?filter=wordpress-v*&label=wordpress&color=21759b"></a>
  <a href="https://www.npmjs.com/package/fluxfiles"><img alt="JS SDK on npm" src="https://img.shields.io/npm/v/fluxfiles?label=sdk&color=cb3837"></a>
  <a href="https://www.npmjs.com/package/@fluxfiles/react"><img alt="React adapter on npm" src="https://img.shields.io/npm/v/@fluxfiles/react?label=react&color=61dafb"></a>
  <a href="https://www.npmjs.com/package/@fluxfiles/vue"><img alt="Vue adapter on npm" src="https://img.shields.io/npm/v/@fluxfiles/vue?label=vue&color=42b883"></a>
  <a href="https://www.npmjs.com/package/@fluxfiles/node"><img alt="Node token SDK on npm" src="https://img.shields.io/npm/v/@fluxfiles/node?label=node&color=339933"></a>
  <a href="https://pypi.org/project/fluxfiles-token/"><img alt="Python token SDK on PyPI" src="https://img.shields.io/pypi/v/fluxfiles-token?label=python&color=3776ab"></a>
  <a href="https://www.npmjs.com/package/@fluxfiles/mcp"><img alt="MCP server on npm" src="https://img.shields.io/npm/v/@fluxfiles/mcp?label=mcp&color=7c3aed"></a>
</p>
<p align="center">
  <a href="https://github.com/thai-pc/fluxfiles/actions/workflows/test.yml"><img alt="Tests" src="https://github.com/thai-pc/fluxfiles/actions/workflows/test.yml/badge.svg?branch=master"></a>
  <a href="https://packagist.org/packages/fluxfiles/fluxfiles"><img alt="PHP version" src="https://img.shields.io/packagist/dependency-v/fluxfiles/fluxfiles/php?color=777bb4"></a>
  <a href="LICENSE"><img alt="License" src="https://img.shields.io/github/license/thai-pc/fluxfiles"></a>
  <a href="https://github.com/thai-pc/fluxfiles/pkgs/container/fluxfiles"><img alt="Docker image" src="https://img.shields.io/badge/ghcr.io-fluxfiles-2496ed?logo=docker&logoColor=white"></a>
</p>

**An embeddable file manager for PHP 8.1+.** Files stay on your own storage: local disk, AWS S3, Cloudflare R2 or SFTP. Your backend signs a JWT (1 hour by default) that decides what each user can see and do, so FluxFiles keeps no user database of its own.

- **Drop it into any app** with an iframe and a small JS SDK, or use the adapters for **Laravel**, **WordPress**, **React**, **Vue / Nuxt**, **CKEditor 4/5**, **TinyMCE** and **Summernote**.
- **Scoped per token:** disks, folder prefix, permissions, upload size, file types and quota are claims in the token, enforced on every request.
- **MIT core:** folders, trash, search, WebP/AVIF images, crop, zip, cross-disk copy and more. Paid add-ons are optional and separate.
- **No phoning home:** the server makes no calls to the vendor. Only the CLI commands `fluxfiles license refresh` and `fluxfiles update`, which you run yourself, contact vendor hosts.

**[Live demo](https://fluxfiles-demo.thai-pc.com/)** · **[Documentation](docs/guides/GUIDE.md)** · **[Website](https://fluxfiles.thai-pc.com/)** · **[WordPress plugin](https://fluxfiles.thai-pc.com/wordpress/)** · **[Pro add-ons](https://fluxfiles.thai-pc.com/pricing/)**

---

## Try it in 30 seconds

```bash
# One secret (>= 32 bytes), shared by this server and by whatever backend mints your tokens
echo "FLUXFILES_SECRET=$(openssl rand -hex 32)" >> .env
docker run -d --name fluxfiles -p 127.0.0.1:8080:80 --env-file .env -e FLUXFILES_DEV_TOKEN_URL=1 ghcr.io/thai-pc/fluxfiles:latest
TOKEN=$(docker exec fluxfiles php -r 'require "/app/packages/core/embed.php"; echo fluxfiles_token(["user" => "demo", "perms" => ["read","write","delete"], "disks" => ["local"]]);')
echo "http://localhost:8080/public/index.html?token=$TOKEN"
```

Open the printed URL. The port is bound to loopback on purpose: `-p 8080:80` would publish the app on every network interface. The `?token=` URL is only for trying it locally, and the page accepts it only while `FLUXFILES_DEV_TOKEN_URL=1` is set (leave it unset anywhere else); in a real app the SDK hands the token to the iframe, and it never appears in a URL.

The UI never advertises the paid add-ons unless you opt in: with the `pro_hints` claim set to `true` (`'claims' => ['pro_hints' => true]`), an unlicensed, non-framed standalone UI shows locked "Pro" entries; embedded (framed) UIs never show them. See [CONFIG.md](docs/reference/CONFIG.md).

**Before you embed it in an app, lock down who may use it.** Add your app's exact origin(s) (scheme + host + port, no path, comma-separated) to `.env`:

```bash
# CORS: which sites may call the API
FLUXFILES_ALLOWED_ORIGINS=http://localhost:5173
# CSP: which sites may frame the UI
FLUXFILES_FRAME_ANCESTORS=http://localhost:5173
```

`FLUXFILES_FRAME_ANCESTORS` falls back to `'self'` plus `FLUXFILES_ALLOWED_ORIGINS` when unset, but **if neither is set, no header is sent and any website can frame the FluxFiles UI.** Set them in production. See [CONFIG.md](docs/reference/CONFIG.md#4-server-env-vars-server-wide).

Your token-minting backend (Node, Python or PHP) must use the **same** `FLUXFILES_SECRET`, e.g. `node --env-file=.env server.js`. A token signed with a different secret is rejected.

**No Docker?** Install the package, export a secret in the shell, and start the built-in server from that shell:

```bash
composer require fluxfiles/fluxfiles
export FLUXFILES_SECRET=$(openssl rand -hex 32)   # keep it: your token backend needs the same value
export FLUXFILES_DEV_TOKEN_URL=1                  # local only: lets the page open from ?token=
php vendor/bin/fluxfiles serve &                  # http://127.0.0.1:8080/public/
TOKEN=$(php -r 'require "vendor/fluxfiles/fluxfiles/embed.php"; echo fluxfiles_token(["user" => "demo", "perms" => ["read","write","delete"], "disks" => ["local"]]);')
echo "http://127.0.0.1:8080/public/index.html?token=$TOKEN"
```

The server reads `FLUXFILES_SECRET` from the environment, so you don't need a `.env` inside `vendor/`. Without it, every API call answers "FLUXFILES_SECRET not configured". More in the [install guide](docs/guides/GUIDE.md#quick-start).

## Embed it in your app

Two pieces: your backend mints a token for the signed-in user, and the page opens the picker with it.

```php
// Backend: who may do what, and where (PHP; Node, Python, Laravel and WordPress do the same)
// Uses the same FLUXFILES_SECRET as the FluxFiles server.
require 'vendor/fluxfiles/fluxfiles/embed.php';

$token = fluxfiles_token([
    'user'   => (string) $user->id,
    'perms'  => ['read', 'write'],
    'disks'  => ['s3'],
    'prefix' => "users/{$user->id}/",   // this user sees only their own folder
]);
```

```html
<!-- Page: load the SDK from your FluxFiles server and open the picker -->
<script src="https://files.example.com/fluxfiles.min.js"></script>
<script>
  FluxFiles.open({
    endpoint: 'https://files.example.com',
    token: '<?= $token ?>',
    onSelect: (file) => { document.querySelector('#cover').src = file.permanent_url || file.url; },
  });
</script>
```

<details>
<summary><b>React, Vue, Laravel, WordPress and rich-text editors</b></summary>

```tsx
// React: npm i @fluxfiles/react
// onSelect gets FluxFile | FluxFile[] (an array when `multiple` is set)
<FluxFiles endpoint="https://files.example.com" token={token} disk="s3"
           onSelect={(file) => { if (!Array.isArray(file)) setCover(file.permanent_url || file.url || ''); }}
           style={{ height: 600 }} />
```

```vue
<!-- Vue 3 / Nuxt 3: npm i @fluxfiles/vue -->
<FluxFiles endpoint="https://files.example.com" :token="token" disk="s3" @select="onSelect" />
```

```blade
{{-- Laravel: composer require fluxfiles/laravel --}}
<x-fluxfiles disk="s3" mode="browser" height="600px" />
```

The Laravel component renders "not available" until you register a claims resolver that says which folder and rights each user gets, e.g. `FluxFiles::resolveClaimsUsing(fn ($user) => ['prefix' => 'users/' . $user->id])` in `AppServiceProvider::boot()`. See [per-user token policy](packages/laravel/README.md#per-user-token-policy-claims-resolver).

- **WordPress:** install the plugin ZIP from the [releases page](https://github.com/thai-pc/fluxfiles/releases?q=wordpress-v), then use *Media → FluxFiles*, the `[fluxfiles]` shortcode or the block. See [`packages/wordpress`](packages/wordpress).
- **TinyMCE (4–8), CKEditor 4, CKEditor 5, Summernote:** a toolbar button and the editor's own image-dialog "browse" button. See [Framework adapters](#framework-adapters).

</details>

All SDK options, events, commands and token refresh are covered in the [embedding guide](docs/guides/GUIDE.md#embedding-in-your-app). Moving off Responsive FileManager, RichFilemanager or KCFinder? The [migration guide](docs/guides/MIGRATING.md) maps their settings to token claims.

## Why FluxFiles

| You want… | FluxFiles |
|---|---|
| A different folder and rights per user, without a user table in the file manager | Every request carries a signed token with the user's disks, folder, permissions, quota and file types. Change what a user may do by issuing a different token. |
| Files on S3, R2 or an SFTP server, not on the web server | Local, S3, R2, any S3-compatible store and SFTP, with cross-disk copy and move. A tenant can even bring their own bucket (BYOB), with its credentials encrypted inside the token. |
| One picker across your stack | The same UI and token in the JS SDK, React, Vue, Laravel, WordPress and four rich-text editors. |
| A maintained replacement for an old picker | Responsive FileManager is archived on GitHub and RichFilemanager has had no commits since 2019. FluxFiles runs on PHP 8.1–8.5, with CI on every release. |
| An uploader *and* a manager | Unlike an upload widget (Uppy, FilePond), it also browses, renames, moves, trashes, searches and previews what is already stored. |

## Features

| | Included in the MIT core |
|---|---|
| **Files** | Upload (chunked, resumable tus, presigned), download, move, copy, rename, bulk select, trash with restore, zip and extract, import from URL, search by name and metadata (title, alt, caption, tags), duplicate finder |
| **Images and media** | WebP variants and on-demand WebP/AVIF at any size with `srcset`, crop, watermark editor, optimize at rest, EXIF/GPS stripping, image/video/audio/PDF preview |
| **Access** | JWT claims for disks, folder prefix, permissions, owner-only, quota, file count and file types; `role` presets; rate limits; HMAC-chained audit log |
| **Storage** | Local, AWS S3, Cloudflare R2, S3-compatible, SFTP, BYOB; bookkeeping in JSON files next to your files, or in your own MySQL/PostgreSQL/SQLite |
| **Admin tools** | Code/config editor, SFTP chmod, and bring-your-own terminal, PDF tools, office suite and e-signature in a modal |
| **UI** | 16 languages with RTL, dark mode, mobile layout, usage dashboard |

Pro add-ons, sold separately: share links, upload portals and document requests, versioning, webhooks, AI vision, OCR, virus scan, DLP, legal hold and retention, audit export, SSO, C2PA and backup. See [pricing](https://fluxfiles.thai-pc.com/pricing/). The full feature table, with when to use each feature, is in the [guide](docs/guides/GUIDE.md#features).

## Framework adapters

| Adapter | Install | What it does |
|---|---|---|
| [**Laravel**](packages/laravel) [![laravel on Packagist](https://img.shields.io/packagist/v/fluxfiles/laravel?label=&color=ff2d20)](https://packagist.org/packages/fluxfiles/laravel) | `composer require fluxfiles/laravel` | `<x-fluxfiles>` Blade component, `FluxFiles::token()`, config, route proxy |
| [**WordPress**](packages/wordpress) | plugin ZIP | Media page, shortcode, block, Classic-editor button, settings for S3/R2/SFTP and AI tagging |
| [**React**](packages/react) [![react on npm](https://img.shields.io/npm/v/@fluxfiles/react?label=&color=61dafb)](https://www.npmjs.com/package/@fluxfiles/react) | `npm i @fluxfiles/react` | `<FluxFiles>`, `<FluxFilesModal>`, `useFluxFiles()` (TypeScript) |
| [**Vue 3 / Nuxt 3**](packages/vue) [![vue on npm](https://img.shields.io/npm/v/@fluxfiles/vue?label=&color=42b883)](https://www.npmjs.com/package/@fluxfiles/vue) | `npm i @fluxfiles/vue` | Components, composable, Nuxt plugin |
| [**TinyMCE**](packages/tinymce) [![tinymce on npm](https://img.shields.io/npm/v/@fluxfiles/tinymce?label=&color=2dc26b)](https://www.npmjs.com/package/@fluxfiles/tinymce) | `npm i @fluxfiles/tinymce` | Toolbar button and image-dialog picker, TinyMCE 4–8 |
| [**CKEditor 4**](packages/ckeditor4) [![ckeditor4 on npm](https://img.shields.io/npm/v/@fluxfiles/ckeditor4?label=&color=1eb5ff)](https://www.npmjs.com/package/@fluxfiles/ckeditor4) / [**CKEditor 5**](packages/ckeditor5) [![ckeditor5 on npm](https://img.shields.io/npm/v/@fluxfiles/ckeditor5?label=&color=0ae)](https://www.npmjs.com/package/@fluxfiles/ckeditor5) | `npm i @fluxfiles/ckeditor4` / `@fluxfiles/ckeditor5` | Toolbar button and the editor's image "browse" |
| [**Summernote**](packages/summernote) [![summernote on npm](https://img.shields.io/npm/v/@fluxfiles/summernote?label=&color=73a839)](https://www.npmjs.com/package/@fluxfiles/summernote) | `npm i @fluxfiles/summernote` | Toolbar button that inserts the picked file |
| [**JS SDK**](packages/sdk) [![sdk on npm](https://img.shields.io/npm/v/fluxfiles?label=&color=cb3837)](https://www.npmjs.com/package/fluxfiles) | `npm i fluxfiles` or `/fluxfiles.js` from your server | The iframe + `postMessage` bridge the others build on |
| [**Node**](packages/node) [![node on npm](https://img.shields.io/npm/v/@fluxfiles/node?label=&color=339933)](https://www.npmjs.com/package/@fluxfiles/node) / [**Python**](packages/python) [![python on PyPI](https://img.shields.io/pypi/v/fluxfiles-token?label=&color=3776ab)](https://pypi.org/project/fluxfiles-token/) | `npm i @fluxfiles/node` / `pip install fluxfiles-token` | Mint tokens from a non-PHP backend, byte-compatible with the PHP helper |
| [**MCP server**](packages/mcp) [![mcp on npm](https://img.shields.io/npm/v/@fluxfiles/mcp?label=&color=6b4fbb)](https://www.npmjs.com/package/@fluxfiles/mcp) | `npx -y @fluxfiles/mcp` | Let an AI agent list, search and read files through a scoped token |

## Security in brief

- **Tokens:** HS256 only, short-lived by default (1 hour), refused if they carry no `exp`; the main token travels over `postMessage` and `Authorization: Bearer`, never in a URL. Core does not cap `exp`, so keep TTLs short: a token can't be revoked before it expires except by rotating `FLUXFILES_SECRET`, which invalidates every token.
- **Scope:** every path is normalised and confined to the token's prefix; disks, permissions and file types are checked on every request.
- **Uploads:** dangerous extensions (including double extensions such as `shell.php.jpg`) are refused, an extension can't be changed after upload, and zip extract is guarded against path slip and zip bombs.
- **Network:** CORS and `Origin` allow-lists; BYOB endpoints and URL imports are SSRF-checked and pinned to the resolved IP.
- **Accountability:** an HMAC-chained audit log of every write, and rate limits per user and action.

The full list, token handling and a production checklist are in the [security section](docs/guides/GUIDE.md#security). To report a vulnerability, see [`SECURITY.md`](SECURITY.md).

## What's new in 1.9

- **The `enterprise` preset no longer turns on virus or DLP scanning.** Both scanners are fail-closed. With the preset, every upload was refused when ClamAV or Presidio was missing, or after a licence lapsed. If you rely on scanning, set `allow_virus_scan` / `allow_dlp_scan` yourself, through their own option or the `claims` map. *Behaviour change.*
- **A lapsed annual licence keeps its modules.** The update server gives an annual (perpetual) key the newest build released inside its update window. Rebuilding `vendor/` after the window ends therefore keeps the modules you paid for. `fluxfiles update` labels such a build "Newest build inside your update window".
- **Automatic key refresh is opt-in.** With `FLUXFILES_LICENSE_AUTO_REFRESH=1`, a monthly key close to expiry renews itself after a response has been sent, at most once every 6 hours. It is off by default and is not in the WordPress plugin. Without it, the server never contacts the licence server; only the CLI commands you run yourself (`fluxfiles license refresh`, `fluxfiles update`) do.
- **Offline module install for air-gapped servers.** On a connected host, `fluxfiles update <module> --download=<dir>` saves the module zip and its signed manifest. On the offline host, `fluxfiles install <zip> --manifest=<file>` installs it without network access. It checks the signature, the sha256 and your licence first. See [ACTIVATE.md](docs/guides/ACTIVATE.md#offline-air-gapped-hosts).
- **Clearer module errors and UI.**
  - `fluxfiles update --all` and `fluxfiles license status` are new.
  - `FLUXFILES_MODULES_PATH` keeps modules on a persistent volume.
  - A plan that lacks a module answers `402 module_not_in_plan`.
  - The file manager hides buttons for paid modules the server cannot serve.

The WordPress plugin 1.3.11 bundles core 1.9.1. Full details are in the [CHANGELOG](CHANGELOG.md).

## Documentation

| Read this | For |
|---|---|
| [Guide](docs/guides/GUIDE.md) | Install, configure, embed, storage disks, tokens, multi-tenant setups, API, troubleshooting |
| [Deployment](docs/guides/DEPLOYMENT.md) | nginx and Apache configs, permissions, upload limits, when to switch to the DB backend |
| [Configuration reference](docs/reference/CONFIG.md) | Every token claim and environment variable |
| [API](docs/guides/API.md) | Every route |
| [Integration contract](docs/reference/INTEGRATION-CONTRACT.md) | What stays stable across releases, what is internal, and how breaking changes are announced |
| [Upgrading to 2.0](docs/guides/UPGRADE-2.0.md) | What 2.0 removes (module API level 1, the `agency` alias) and what to do before upgrading |
| [Migrating](docs/guides/MIGRATING.md) | Coming from Responsive FileManager, RichFilemanager, KCFinder, Roxy Fileman, Tiny File Manager or File Browser |
| [All documents](docs/README.md) | Guides, references, design and security records |
| [llms.txt](llms.txt) | For AI assistants (Claude, ChatGPT, Cursor, Copilot): install paths, packages, token example and security rules in one file, with links to the raw docs |

## Contributing

Bug reports and pull requests are welcome; start with [CONTRIBUTING.md](CONTRIBUTING.md). The repository is a monorepo: core in `packages/core`, each adapter in its own package with its own tests. To run the core suite on a fresh clone:

```bash
composer install -d packages/core
echo "FLUXFILES_SECRET=$(openssl rand -hex 32)" > packages/core/.env   # gitignored; the tests sign tokens with it
for f in packages/core/tests/unit/*.php packages/core/tests/integration/*.php; do php "$f"; done
```

More test suites (end-to-end, browser, adapters) are listed in the [guide](docs/guides/GUIDE.md#testing).

## License

[MIT](LICENSE). Created and maintained by **thai-pc**. The MIT licence only asks that you keep its copyright and permission notice in copies of the code. A credit line in your project is appreciated but not required, for example:

```
Based on FluxFiles by thai-pc — https://github.com/thai-pc/fluxfiles
```
