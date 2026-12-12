# Development Guide For AI Agents

## Environment

- PHP requirement: `>= 8.1` (8.1–8.5 tested in CI; keeping PHP patched is the operator's job). Four places must agree — every `composer.json` `require.php` + `config.platform.php`, the WP plugin header, `readme.txt` `Requires PHP` and `FLUXFILES_MIN_PHP`; `test-wp-smoke.php` guards the WP side. Raising it again = same edits + `composer update --lock`.
- Core PHP dependencies live in `packages/core/composer.json`.
- There is no root `composer.json`; run core package commands with `-d packages/core` or from `packages/core`.
- Node packages:
  - `packages/react`: tsup + TypeScript, React peer dependency.
  - `packages/vue`: Vite + Vue + vue-tsc.
  - `packages/sdk`: plain JS package with type definitions.
  - `packages/node`, `packages/mcp`, `packages/ckeditor5`: TypeScript, tsup, vitest.
  - `packages/ckeditor4`, `packages/tinymce`, `packages/summernote`: plain JS, minified with esbuild.
- Python package: `packages/python` (`fluxfiles-token`, pytest).

Do not print `.env` contents. Use `.env.example` and package config files when documenting settings.

## Useful Commands

Install core dependencies:

```bash
composer install -d packages/core
```

Run standalone core server:

```bash
cd packages/core
php -S localhost:8080 router.php
```

Generate test JWT:

```bash
php packages/core/tests/generate-token.php
```

Core tests/scripts — the canonical run-all is the glob (covers unit + integration,
including `test-claims`, `test-diskmanager`, `test-tenant-config` (per-tenant claims),
`test-stream` + `test-stream-gating` (gated media), `test-image-transform` (on-demand
WebP/AVIF), `test-config-doc` (every claim documented in CONFIG.md), `test-i18n`
(16-locale key parity), etc.):

```bash
for f in packages/core/tests/unit/*.php packages/core/tests/integration/*.php; do php "$f"; done
bash packages/core/tests/e2e/test-api.sh   # HTTP e2e — needs a server on :8080; not idempotent
php packages/wordpress/tests/test-wp-smoke.php
php packages/laravel/tests/test-laravel-smoke.php
```

### Self-booting HTTP e2e (`tests/e2e/*-http.php`)

Each of these boots its own `php -S`, needs the `curl` extension, and either
backs up/restores `packages/core/.env` or runs on its own temp storage — they run sequentially against distinct ports so they
don't collide with each other or with a dev server you already have open. CI runs
**every file matching this glob automatically** in the `selfboot-e2e` job
(`for f in tests/e2e/*-http.php; do php "$f"; done`) — a new file matching
`*-http.php` is picked up with no registration anywhere, just give it an unused
port (or bind an ephemeral one, as `test-write-policy-http.php` does). Current files:

```bash
php packages/core/tests/e2e/test-stream-http.php              # gated local media (/api/fm/stream), Range — port 8099
php packages/core/tests/e2e/test-img-http.php                 # on-demand WebP/AVIF (/api/fm/img), cache + negotiation — port 8101
php packages/core/tests/e2e/test-zip-http.php                 # zip/extract streaming — port 8103
php packages/core/tests/e2e/test-usage-http.php               # usage/quota dashboard endpoint — port 8104
php packages/core/tests/e2e/test-sftp-http.php                # SFTP disk driver over HTTP routes — port 8105
php packages/core/tests/e2e/test-audit-export-http.php        # audit-export module (NDJSON/CSV, purge) — ports 8106-8108
php packages/core/tests/e2e/test-virus-http.php               # virus-scan fail-closed gate — port 8107
php packages/core/tests/e2e/test-compliance-scorecard-http.php # compliance scorecard — port 8109
php packages/core/tests/e2e/test-share-http.php               # share module (public link tokens) — ports 8110-8112
php packages/core/tests/e2e/test-intake-http.php              # intake module (public upload portals) — ports 8113-8115
php packages/core/tests/e2e/test-intake-notify-http.php       # intake notify-on-receipt webhook — ports 8116-8118 (+ receiver 8163)
php packages/core/tests/e2e/test-router-storage-http.php      # router.php never serves storage bookkeeping — port 8119
php packages/core/tests/e2e/test-router-allowlist-http.php    # router.php is an allowlist (/.env, tests/, vendor/ → 404) — ephemeral port
php packages/core/tests/e2e/test-audit-coverage-http.php      # every mutating route has a named audit action — port 8121
php packages/core/tests/e2e/test-tus-http.php                 # resumable tus uploads — port 8123
php packages/core/tests/e2e/test-sso-http.php                 # SSO bridge (OIDC exchange) — ports 8130-8135
php packages/core/tests/e2e/test-dlp-http.php                 # DLP fail-closed gate — port 8151
php packages/core/tests/e2e/test-ai-test-http.php            # POST /ai/test vs a fake provider (own temp storage) — ephemeral ports
php packages/core/tests/e2e/test-update-server-pinned-http.php # docs/update-server.example.php: lapsed annual key gets the newest in-term build (CLI process per request + stub status server) — ephemeral port
php packages/core/tests/e2e/test-write-policy-http.php        # quota/owner policy on writes (DB backend) — ephemeral port
php packages/core/tests/e2e/test-cli-ai-doctor-http.php       # CLI `ai:test` / `doctor` vs a fake provider — ephemeral port
php packages/core/tests/e2e/test-disks-config-http.php        # broken FLUXFILES_DISKS_CONFIG answers a generic 500 — ephemeral port
php packages/core/tests/e2e/test-html-etag-http.php           # /public/index.html ETag — ephemeral port
php packages/core/tests/e2e/test-local-root-outside-http.php  # router serves FLUXFILES_LOCAL_ROOT outside the package (_fluxfiles denied); Composer layout refuses data in vendor/ — ephemeral ports
php packages/core/tests/e2e/test-cli-modules-http.php        # CLI `update` (server reason, --all) + `license status` vs a fake update server — ephemeral port
php packages/core/tests/e2e/test-license-refresh-http.php     # CLI `license refresh` / `update` vs fake servers — ephemeral ports
```

(`test-virus-http.php`'s 8107 and `test-audit-export-http.php`'s 8106-8108 overlap
by one port; harmless since the suites run sequentially, never concurrently.
`scripts/landing-screenshots/capture.mjs` defaults to 8140.)

`test-sftp-live.php` is also self-booting and runs in the same `selfboot-e2e` CI
job, but it's a separate step (not part of the `*-http.php` glob above) because it
drives the live SFTP driver rather than an HTTP route:

```bash
php packages/core/tests/e2e/test-sftp-live.php   # live SFTP driver, needs FXTEST_SFTP_* (CI boots an atmoz/sftp container)
```

### DB-backend tests (`FLUXFILES_STORAGE_BACKEND=db`)

See `docs/design/DB-STORAGE-MIGRATION-DESIGN.md` for the design. The SQLite variant is
ungated and already runs as part of the regular unit-test glob above; MySQL and
PostgreSQL are env-gated and get their own CI jobs against real service
containers:

```bash
php packages/core/tests/unit/test-db-metadata-sqlite.php   # ungated, in-memory SQLite — part of the unit-test glob above, no setup needed

# Env-gated (CI: db-mysql job, real mysql:8 service container)
FXTEST_DB_MYSQL_DSN='mysql:host=127.0.0.1;port=3306;dbname=fluxfiles_test;charset=utf8mb4' \
FXTEST_DB_MYSQL_USER=root FXTEST_DB_MYSQL_PASSWORD=root \
php packages/core/tests/unit/test-db-metadata-mysql.php
FXTEST_DB_MYSQL_DSN='mysql:host=127.0.0.1;port=3306;dbname=fluxfiles_test;charset=utf8mb4' \
FXTEST_DB_MYSQL_USER=root FXTEST_DB_MYSQL_PASSWORD=root \
php packages/wordpress/tests/test-wp-db-metadata-mysql.php

# Env-gated (CI: db-postgres job, real postgres:16 service container)
FXTEST_DB_PGSQL_DSN='pgsql:host=127.0.0.1;port=5432;dbname=fluxfiles_test' \
FXTEST_DB_PGSQL_USER=postgres FXTEST_DB_PGSQL_PASSWORD=postgres \
php packages/core/tests/unit/test-db-metadata-pgsql.php

# Laravel DB adapter (CI: lockfiles-and-laravel-db job; runs on the Laravel lock)
composer install -d packages/laravel && php packages/laravel/tests/test-laravel-db-metadata.php
```

Browser (Playwright; boots `router.php` itself) lives in `packages/core/tests/browser/`
— includes `media-preview.spec.ts` (presigned-URL auto-refresh, claim gating).

Live S3/R2 test (env-gated; skips if no bucket). Works against LocalStack, AWS S3, or R2:

```bash
FXTEST_S3_LABEL=LocalStack FXTEST_S3_ENDPOINT=http://127.0.0.1:4566 \
FXTEST_S3_REGION=us-east-1 FXTEST_S3_BUCKET=fluxfiles-test \
FXTEST_S3_KEY=test FXTEST_S3_SECRET=test \
FXTEST_S3_VISIBILITY=private FXTEST_S3_CREATE_BUCKET=1 \
FXTEST_S3_ANON_NOT_ENFORCED=1 \
php packages/core/tests/e2e/test-s3-live.php
```

React:

```bash
cd packages/react
npm run typecheck
npm run build
```

Vue:

```bash
cd packages/vue
npm run typecheck
npm run build
```

Wrapper tests live inside each package (vitest+jsdom for JS, stubbed PHP for PHP):

```bash
# JS wrappers — postMessage protocol
cd packages/sdk       && npm install && npm test
cd packages/react     && npm install && npm test
cd packages/vue       && npm install && npm test
cd packages/ckeditor4 && npm install && npm test
cd packages/ckeditor5 && npm install && npm test
cd packages/tinymce   && npm install && npm test
cd packages/summernote && npm install && npm test

# Token SDKs + MCP server (node/python include PHP↔language parity tests that need core's vendor/)
cd packages/node   && npm install && npm run typecheck && npm test
cd packages/mcp    && npm install && npm run typecheck && npm run build && npm test
cd packages/python && pip install -e '.[dev]' && pytest

# PHP adapters (need `composer install -d packages/core` first)
php packages/wordpress/tests/test-wp-smoke.php
php packages/laravel/tests/test-laravel-smoke.php

# Browser e2e — boots the PHP server + drives the iframe UI in chromium
cd packages/core/tests/browser
npm install && npx playwright install chromium && npm test

# Published-artifact smoke — pack each wrapper + install its tarball into a
# throwaway consumer and typecheck (verifies dist/types, not just src/)
bash scripts/pack-smoke.sh all
```

Docker (dev/test + production):

```bash
# Run the core suite in a clean container on a given PHP version
make test PHP=8.5         # or: make test-all  (8.1–8.5)

# Dev stack: standalone app (:8080) + LocalStack S3 (:4566)
make up                   # docker compose up --build
make down

# Build + run the production image (nginx + php-fpm)
docker build -f docker/Dockerfile.prod -t fluxfiles/fluxfiles:latest .
docker run -p 127.0.0.1:8080:80 -e FLUXFILES_SECRET=<32+ bytes> fluxfiles/fluxfiles:latest
```

WordPress package:

```bash
composer install -d packages/wordpress
```

Laravel package:

```bash
composer install -d packages/laravel
```

## Change Guidance

- For backend file behavior, start with `packages/core/api/FileManager.php`, then check `StorageMetadataHandler.php`, `Claims.php`, and `api/index.php`.
- For route shape changes, update `api/index.php`, docs/README snippets, `.claude/api-map.md`, `docs/guides/API.md`, SDK/framework callers, both proxy adapters (or their "intentionally unproxied" allowlists), and tests together.
- For storage changes, test at least local disk behavior. S3/R2 behavior can differ for metadata, URL signing, and directory placeholders. If the operator has opted into `FLUXFILES_STORAGE_BACKEND=db`, also check the DB-backend suites above — bookkeeping (metadata/search/audit/etc.) reads/writes through a different code path there even though file bytes still go through the same disk.
- For metadata changes, update both per-file metadata and `_fluxfiles/index.json` behavior.
- For folder behavior, update `_fluxfiles/dirs.json` tracking.
- For upload changes, verify duplicate detection, quota, extension blocking, dangerous filename rules, owner metadata, image variants, `strip_exif`, legal hold, virus/DLP scanning, and audit logging — and that `/tus` (whose last chunk reuses the pipeline) still behaves.
- For copy/move/delete changes, verify variants, metadata and version history are copied/moved/deleted as expected.
- For auth/security changes, add or update claim-focused tests. `prefix`, `owner_only`, `disks`, `perms`, `allowed_ext`, `max_upload`, and `max_storage` are security-sensitive.
- For any new external tool, run it via `proc_open` with an argv array and `ProcessEnv::minimal()` as the environment.
- For UI changes in `packages/core/assets/src/main.js` and `assets/src/core/*.js` (UI behaviour lives there), test through the iframe with a real token; new strings go into all 16 `lang/*.json` files.
- **`fm.js` is GENERATED: edit `packages/core/assets/src/main.js` / `assets/src/core/*.js` (the source; the component is composed from the `core/*` parts, `main.js` keeps the rest and the stamped `FM_VENDOR_VER` / `FM_CHUNK_VER`; lazy chunks in `assets/src/features/<name>/` build into `assets/ui/`) or `fm.css`, then run `bash scripts/build-ui.sh`** and commit the regenerated `fm.js` / `fm.min.js` / `fm.min.css` / `assets/ui/*` (esbuild 0.28.0, IIFE bundle, byte-reproducible). The page serves the `.min` pair whenever it exists, so an edit without a rebuild changes nothing in the browser (set `FLUXFILES_DEBUG=1` to serve the readable `fm.js`). CI's `ui-min-fresh` job rebuilds and fails on any diff. `src/main.js` is not shipped in the WordPress zip. **Adding an action to a context menu / action sheet / bottom bar / toolbar bulk button / "more" menu**: add one entry to `assets/src/actions/registry.js` (its header explains the fields; an icon goes in `ICON` once), rebuild, and extend `tests/browser/action-registry*.snapshot.json` deliberately with `FF_WRITE_SNAPSHOT=1 npx playwright test action-registry` (in CI a missing snapshot fails instead of being rewritten). Alpine is vendored at `assets/vendor/alpine/` (MIT, `LICENSE` beside it).
- **Adding a lazy UI chunk** (recipe; design in `architecture.md`, "Lazy UI chunks"): (1) move the feature's markup into `assets/src/features/<name>/template.html` verbatim (the scope stays the root's, so expressions are unchanged) and leave `<div data-ff-host="<name>"></div>` where it was; (2) write `features/<name>/index.js` that imports the template and calls `window.FluxFilesUI.__define('<name>', {state, methods, getters, template})` (getters as `get x(){}` in the `getters` object; read the assets URL from `FluxFilesUI.assetsBase`); (3) keep in core the `showX` flag, every member that markup outside the host or the boot path reads, and an `openX()` stub that awaits `this.ensureFeature('<name>')`; (4) run `bash scripts/build-ui.sh`: it builds the chunk and stamps `FM_CHUNK_VER` (no hand-written list); (5) update `tests/browser/ui-members.snapshot.json` (members moved out are removals; the stubs stay); nothing else names the chunk: the WP route regex, `build-wordpress.sh`, `check-wp-dist.php` and the nginx/Laravel routes already cover every `assets/ui/<name>[.min].js`; (5b) a stub may be called from a nested `x-data` (the phone More menu; `apply()` resolves the OUTERMOST root), and it must capture the disk and token-derived gates at click time and pass them into the chunk method; (6) a spec that reads lazy state must `await vm.ensureFeature('<name>')` first; run `lazy-chunks.spec.ts`, `test-ui-chunks.php`, `test-vendor-ver.php`. The build fails when a chunk exceeds `CHUNK_BUDGET` or `fm.min.js` exceeds `MAIN_BUDGET` (scripts/build-ui.sh).
- **Quota**: enforcement (`QuotaManager::check()`/`assertQuota()`/`assertFileCount()`) is always a LIVE walk, one per write; never feed it from `_fluxfiles/quota.json`, which is the `/quota` meter's display-only cache.
- For React/Vue wrapper changes, update source files under `src/`; rebuild only when publishing or when the task asks for dist artifacts.

## Release/Package Notes

- Version numbers are mirrored across packages such as `packages/react/package.json`, `packages/vue/package.json`, `packages/mcp/package.json`, Laravel composer constraints, and changelog content. Check all package manifests when doing release work.
- `packages/{vue,react,node,mcp,ckeditor5}/dist` are generated publish artifacts.
- **After changing `packages/core/api/Http/RouteManifest.php` run `php scripts/gen-wp-routes.php`** and commit the regenerated `packages/wordpress/includes/FluxFilesRoutes.generated.php` (the WordPress smoke test fails while it is stale). A new route the manifest gives WordPress also needs its `FluxFilesApi` method in the script's `HANDLERS`; one given to Laravel needs its controller method in `FluxFiles\Laravel\Http\RouteTable::HANDLERS`. Both smoke tests fail until they are there.
- `scripts/build-wordpress.sh` is used for WordPress packaging; `wordpress-release.yml` runs it on a `wordpress-v*` tag, then WordPress.org Plugin Check on that exact zip before publishing.
- **Push release tags with `bash scripts/push-tags.sh [--dry-run] <tag>...`**, never a bare `git push --tags`. It refuses >3 tags per push, a commit not on origin/master, a commit whose master Tests run is not green, version files at the tag that disagree with it (as each publish workflow checks), and a tag without exactly one CHANGELOG entry whose `> Released:` line names it (`scripts/changelog-entry.sh`).
- `github-release.yml` creates the GitHub Release for `core-v*` / `laravel-v*` tags (after the master + green-Tests gates), body = that CHANGELOG entry; only the highest core tag is marked Latest.
- `wordpress-checks.yml` (PRs touching `packages/wordpress`, `packages/core/api`, core's composer files or `scripts/build-wordpress.sh`) runs `packages/wordpress/tests/real-wp/plugin-check.sh` (Plugin Check, default + experimental, and the PrefixAllGlobals sniff; a broken sentinel plugin must fail first) and `activation.sh` (WP_DEBUG activation + upgrade from the latest `wordpress-v*` release on mysql:5.6, mariadb:10.1, mysql:8). Both run locally with Docker: `bash packages/wordpress/tests/real-wp/plugin-check.sh build/fluxfiles.zip`.

## Common Pitfalls

- Roadmap docs can describe planned endpoints that are not implemented. Confirm route existence with `rg "uri ===" packages/core/api/index.php`.
- S3 metadata updates require copy-to-self semantics; do not assume a simple metadata update API.
- Local metadata sidecars should be hidden from normal listings.
- BYOB local disks are intentionally rejected.
- The SDK and framework wrappers rely on a stable `postMessage` protocol. Keep message names compatible unless doing an intentional breaking change.
- A token may expire while the iframe is active. SDK wrappers include token refresh hooks; preserve that flow.
