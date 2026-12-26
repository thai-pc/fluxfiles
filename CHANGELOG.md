# Changelog

All notable changes to FluxFiles are documented here. Each released package is
versioned on its own and follows [Semantic Versioning](https://semver.org/) through its
release tag (`core-vX.Y.Z`, `react-vX.Y.Z`, `wordpress-vX.Y.Z`, …). The `[X.Y.Z]`
headings below are this changelog's own entry counter, **not** a package version: each
entry's `> Released:` line names the exact tags it shipped.

## [Unreleased]

## 2026-12-26 — core 2.0.14

> Released: `core-v2.0.14`.

No claim, no storage migration.

- **core:** `HEAD` on the standalone UI page (`/public/index.html`) answered 401, so uptime monitors and `curl -I` saw a broken page. It now sends the same headers as `GET`. In demo mode a `HEAD` creates no visitor sandbox.

## 2026-12-26 — core 2.0.13

> Released: `core-v2.0.13`.

No claim, no storage migration.

- **S3 and R2: a file overwritten while its folder was being renamed or moved keeps the new content.** The old folder was deleted after the copy, taking the newer bytes with it. The file is now copied again; one that is still changing stays in the old folder. A write that lands in the moment between the last check and the delete can still be lost. (core)

## 2026-12-25 — wordpress 2.0.12

> Released: `wordpress-v2.0.12` (bundles core 2.0.12).

No claim, no storage migration.

- **The plugin now includes the core 2.0.10 fix for same-named uploads made at the same moment**, which could replace one another. (wordpress)

## 2026-12-25 — core 2.0.12

> Released: `core-v2.0.12`.

No claim, no storage migration.

- **`fluxfiles trash:reconcile` now replaces a corrupt trash manifest when there is nothing left to recover.** It used to report success and leave the file broken, so moving anything to the trash kept answering `409 metadata_corrupt`. It also no longer prints "refusing to overwrite it" while rebuilding the file. (core)

## 2026-12-25 — core 2.0.11

> Released: `core-v2.0.11`.

No claim, no storage migration.

- **A public share's image preview link no longer contains the file's path or tenant prefix**, and always serves one size. Needs share 1.6.4. (core + share)

## 2026-12-25 — core 2.0.10

> Released: `core-v2.0.10`.

No claim, no storage migration. Laravel gets it with `composer update fluxfiles/fluxfiles`.

- **Fixity check reads rotated audit entries too**, so an edit made before a log rotation is no longer reported as unexplained. **A backup is audited on its destination disk.** (core; used by the audit-export module)

- **Two files with the same name uploaded at the same moment are both kept.** One silently replaced the other while both uploads reported success; with `upload_collision=reject`, every one of them was let through. (core, and so every adapter) Covers uploads handled by one application server, on any disk; direct-to-S3 multipart and presigned uploads still choose their name before the bytes arrive.

## 2026-12-24 — core 2.0.9, wordpress 2.0.9

> Released: `core-v2.0.9`, `wordpress-v2.0.9`.

No claim, no storage migration. Laravel gets it with `composer update fluxfiles/fluxfiles`.

- **Watermark tab: the empty logo box no longer shows before a logo is chosen.** **Crop, right-to-left languages: the size reads `512 x 336px`, not backwards.** (core, and so every adapter)

## 2026-12-24 — summernote 1.0.4

> Released: `summernote-v1.0.4`.

- **Summernote: hovering the FluxFiles button no longer throws.** The button did not pass the editor container to its tooltip, so the tooltip never showed and the console got an error.

## 2026-12-24 — core 2.0.8, wordpress 2.0.8

> Released: `core-v2.0.8`, `wordpress-v2.0.8`.

No claim, no storage migration. Laravel gets it with `composer update fluxfiles/fluxfiles`.

- **BYOB disks: a `public_url` with a scheme other than `http`/`https` is refused** (core, and so Laravel and WordPress). It becomes the link the browser gets for each file. Hardening only: the FluxFiles UI did not run such a link.

## 2026-12-23 — core 2.0.7, wordpress 2.0.7

> Released: `core-v2.0.7`, `wordpress-v2.0.7`.

Security release. No claim, no storage migration. Laravel gets it with `composer update fluxfiles/fluxfiles`.

- **Security: a host name written with `%xx` could slip past the SSRF check (core, WordPress).** curl decodes such a host before looking it up, so the check and the address pin applied to a different name. A user allowed to import from a URL could make the server send a request to an internal address (the response was not returned). Such hosts, and any host with characters other than letters, digits, `.`, `-` and `_` (IPv6 literals aside), are now refused for URL import, webhooks and BYOB S3 endpoints.
- **Security: a compressed response could exceed the URL-import size limit on disk (core, Laravel).** With libcurl 7.x (Debian bookworm and older) the limit counted the bytes received, not the bytes written, so a small gzip response could fill the disk until the import timed out. The official Docker image and the WordPress plugin were not affected.

## 2026-12-23 — core 2.0.6, wordpress 2.0.6, laravel 2.0.1

> Released: `core-v2.0.6`, `wordpress-v2.0.6`, `laravel-v2.0.1`.

No claim, no storage migration.

- **Laravel and WordPress: folders filled by a multipart (chunked) upload now show up in folder search.** Both proxies completed the upload without recording the parent folders in the index, which core does.
- **Bundled library:** `firebase/php-jwt` 7.3.1 (a routine update, not a security fix). Core itself has no code change.

## 2026-12-23 — core 2.0.5, wordpress 2.0.5

> Released: `core-v2.0.5`, `wordpress-v2.0.5`.

Core and the WordPress plugin. No claim, no storage migration. Found by a review of the repository.

- **Security: bundled libraries updated.** `phpseclib` 3.0.60 (SFTP; a BYOB disk may point at any server), `guzzlehttp/guzzle` 8.8.1, `mtdowling/jmespath.php` 2.11.0. All had published advisories. If you installed core with Composer, run `composer update`.
- **S3 and R2: a file uploaded into a folder while it was being renamed or moved is no longer deleted.** The old folder was dropped as a whole after the copy, taking anything that had arrived since it was listed. Late files are now moved too, and the folder is only removed once it holds no file. (A file *overwritten* during the move can still keep its earlier content.)
- **S3 and R2: a cut-off folder move can really be repeated.** The 2.0.3 notes said so, but the public rename/move/restore refused the second call with "already exists". The move now records itself in `_fluxfiles/moves/` and, for 24 hours, the same call continues it when the two sides hold nothing different (same names and sizes).
- **CI:** `composer audit` on the shipped lock files (also weekly), and Dependabot now watches Composer.
- **WordPress 2.0.5:** bundles core 2.0.5.

## 2026-12-22 — core 2.0.4, wordpress 2.0.4

> Released: `core-v2.0.4`, `wordpress-v2.0.4`.

Core UI and the WordPress plugin. No claim, no storage migration. Found by screenshotting the UI in Arabic, Vietnamese and German, light and dark, at desktop and phone widths.

- **Right-to-left:** file sizes no longer read "KB 2.3", and a long Latin file name in the details panel keeps its beginning.
- **The status bar's "1 selected" is translated** (it was hard-coded English).
- **Phones:** the selection action bar no longer runs off the screen with long labels (German), and the details sheet's drag handle sits above the title.
- **WordPress 2.0.4:** bundles core 2.0.4.

## 2026-12-22 — core 2.0.3, wordpress 2.0.3

> Released: `core-v2.0.3`, `wordpress-v2.0.3`.

Core, the Docker image and the WordPress plugin. No claim, no storage migration. Found by running the deep scenarios against a real Cloudflare R2 bucket (LocalStack answers instantly and hid it).

- **Folder rename/move on S3 and R2 is two-phase and concurrent.** `Transfer::moveDirectoryTree` moved the files of an object store one by one (copy, then delete, a round trip each). On R2 that is about one file a second from a distant client: a 1100-file folder ran past the web server's 120 s FastCGI limit, answered 504 and left the folder split between the old and the new name (about 130 files new, 970 old). It now copies EVERY file first (16 `CopyObject` calls at a time through the AWS SDK's `CommandPool`; a copy that fails is retried alone through Flysystem, which raises the real error) and only then drops the sources (`DeleteObjects`, 1000 keys a call). An interruption leaves the source whole plus part of the destination, and the same call again finishes the job. Measured on R2: 1100 files in 41 s, owner metadata kept, source empty. Local and SFTP disks still use one atomic rename. Used by rename, move, trash and restore of folders.
- **Docker image and the DEPLOYMENT guide: `fastcgi_read_timeout` 120 s → 300 s** for `/api/index.php`, as a safety net for the same class of long folder operations.
- **Tests:** `tests/integration/test-dir-move-two-phase.php` (a failing copy deletes nothing and the call can be repeated; a source that cannot be deleted does not fail the move).
- **WordPress 2.0.3:** bundles core 2.0.3.

## 2026-12-20 — core 2.0.2, wordpress 2.0.2

> Released: `core-v2.0.2`, `wordpress-v2.0.2`.

Core and the WordPress plugin. No claim, no storage migration. Found by running the S3 suites against a real Cloudflare R2 bucket (LocalStack hides both items).

- **Cloudflare R2: old non-ASCII titles/captions that mix plain and accented words read correctly.** R2 returns a header written as raw UTF-8 by an older FluxFiles as RFC 2047 words only for the words that need it and leaves the ASCII ones between them (`Report =?utf-8?Q?Ti=E1=BA=BFng?= =?utf-8?Q?_Vi=E1=BB=87t?= final`); AWS S3 returns the whole value as encoded words. `S3MetadataCodec` only understood the second form, so on R2 three of four sample titles showed as raw encoded text (and a long legacy title was not completed from the index). It now decodes both; whitespace between two encoded words is dropped (RFC 2047 §6.2), a plain non-ASCII token still means "typed text, leave it alone". New `tests/unit/test-s3-metadata-mixed-words.php`.
- **Test fix:** the live S3 test's presigned PUT did not send the signed headers back, which R2 rejects with 403 `SignatureDoesNotMatch` (LocalStack lets a bare PUT through). The test now sends them, as the API documents.
- **WordPress 2.0.2:** bundles core 2.0.2.

## 2026-12-20 — core 2.0.1, wordpress 2.0.1

> Released: `core-v2.0.1`, `wordpress-v2.0.1`.

Core and the WordPress plugin. No claim, no storage migration.

- **Zip downloads no longer end in a cut-off archive.** `streamZip` opened each entry after ZipStream had already sent its headers, so a storage read that failed then (seen as an intermittent F21 failure on SFTP in the phase-4 matrix, twice in two runs under load) left a 200 with a truncated zip. The first 16 entries are now opened before the response starts, so a read failure there is an ordinary error response, and a failed read is retried once (150 ms) before giving up.
- **Test harness:** `test-ai-test-http.php` waits for its servers to answer HTTP and notices one that died on boot, instead of a run of 20-second `status 0` timeouts (one red CI run); a fault-injection pair in `test-zip.php` covers the retry and the no-partial-bytes rule.
- **WordPress 2.0.1:** bundles core 2.0.1.

## 2026-12-20 — core 2.0.0, laravel 2.0.0, wordpress 2.0.0, node 2.0.0, python 2.0.0

> Released: `core-v2.0.0`, `laravel-v2.0.0`, `wordpress-v2.0.0`, `node-v2.0.0`, `python-v2.0.0`.

**FluxFiles 2.0.** Two breaking removals; every claim, route, environment variable and storage layout is unchanged. Upgrade guide: `docs/guides/UPGRADE-2.0.md`. From this entry on the headings are dated (`## <date> — <packages>`) instead of the old `[X.Y.Z]` counter, which once produced a wrong module floor; earlier entries stay as they were.

- **Module API level 1 is removed (core, Laravel, WordPress).** A paid module must declare level 2 (`VersionedModuleInterface::coreApi() = 2`) and implement the capability interface of each route it serves; core calls only the `…WithHost` methods. A module without level 2 gets `501 module_update_required` and is never called: on a request, on a scan (`allow_virus_scan` / `allow_dlp_scan` stay fail-closed), and the versioning/webhook hooks are skipped with one log line an hour. `ModuleHost::API_MIN` is 2; `ModuleDispatch::call()` and the adapters' `ModuleBridge` lost the method-name, by-name closure and legacy-interface arguments; `ModuleBridge::sameSignature()` takes only the interface; `webhookDispatcher()` returns null without the request's FileManager and stores (core and both adapters pass them). `LicenseStatus::MODULE_CLAIMS` is removed (`ClaimRegistry::moduleGate()`). All 13 modules have been level-2 builds since 2026-12-17; their update-server releases now name core 2.0 as supported.
- **The `agency` edition alias is removed (core, Laravel, Node, Python).** It never had a plan and equalled `pro`; `edition: 'agency'` now throws like any unknown edition. The shared vector file expects the error.
- **Node and Python SDKs 2.0.0:** the `agency` removal above (the empty-`userId` refusal shipped in 1.4.1).
- **WordPress 2.0.0:** bundles core 2.0.0; no setting changes.
- **New:** `405 method_not_allowed` (all 16 languages) for a verb no public module route uses.

## [1.0.99] — 2026-12-20

> Released: `core-v1.24.0`, `laravel-v1.6.2`, `wordpress-v1.3.20`, `node-v1.4.1`, `python-v1.4.1`.

The rest of the 2026-12-19 audit's LOW findings, in one batch. No claim, no storage migration; PHP floor unchanged (8.1).

- **Core:** `LicenseKeyFile::store()` refuses a symlinked `.lock` file (a planted or dangling link made it create and chmod a file elsewhere). The standalone public module routes answer `405 method_not_allowed` to a verb no recipient route uses (TRACE, CONNECT, …) before any module runs.
- **Laravel 1.6.2:** the refresh ticket rendered into the page seals its overrides (AES-256-GCM under a key derived from the ticket key); until now they were only signed, so a webhook secret passed in `<x-fluxfiles :overrides>` was readable by the end user. A ticket minted by 1.6.1 is still honoured until it expires.
- **WordPress 1.3.20:** chunk-upload part signing is audited (`chunk_upload`), as in core and Laravel; bundles core 1.24.0 (tablet detail panel, licence hint wording).
- **Node and Python SDKs 1.4.1:** an empty or blank `userId` / `user_id` is refused at mint time (core rejected such a token on decode, so the failure surfaced late); a numeric id is still accepted and becomes a string `sub`.

## [1.0.98] — 2026-12-20

> Released: `core-v1.23.0`.

Core only. Hardening from the 2026-12-19 audit (the LOW findings) and two UI polish items. No new claim, no storage migration; PHP floor unchanged (8.1). New env: `FLUXFILES_UPDATE_ALLOW_HTTP` (off).

- **`fluxfiles update` / `activate` require an https update URL.** The licence key goes to that URL as a Bearer token, so a plain-http `FLUXFILES_UPDATE_URL` is refused unless the host is loopback or `FLUXFILES_UPDATE_ALLOW_HTTP=true`.
- **`fluxfiles update --all` retries a rate-limited server.** A 429/503 (or a dropped connection) is retried up to three more times, waiting for `Retry-After` (capped at 10 s), instead of failing the last modules of a 13-module install.
- **Offline `fluxfiles install` refuses a downgrade.** A saved older zip no longer rolls an installed module back; `--force` overrides it.
- **`owner_only` folder checks fail closed.** `assertOwnsTree` (folder delete/rename/move/zip/trash) used to wave the operation through when the tree could not be listed; it now answers `403 owner_only`.
- **More handler-mapped PHP spellings are refused:** `.php2`, `.php6`, `.php9`.
- **Zip extraction with many same-name entries is linear** (it was quadratic: 10 000 colliding entries took minutes).
- **`GET /metadata/export` is audited** (`metadata_export`, with the disk and prefix), like the other bulk reads.
- **UI:** on a tablet (769-1100 px) the open detail panel floats over the list instead of squeezing it to ~200 px; the licence panel points at the key field ("Paste your key in the field above") instead of printing `fluxfiles activate` when that field is there.

## [1.0.97] — 2026-12-19

> Released: `core-v1.22.1`.

Core only (Docker image). No claim, no environment variable to set, no storage migration; PHP floor unchanged (8.1).

- **Docker image: `fluxfiles update` works inside it.** The published image did not set `FLUXFILES_CORE_VERSION`, so the CLI could not tell which core it was running ("unreported, assumed 1.0.3"): it refused every module, or offered old 1.x releases instead of the current ones. The release workflow now passes the core version from the tag into the image, and its smoke test checks it. Until this ships, set `FLUXFILES_CORE_VERSION=<version>` on the container.

## [1.0.96] — 2026-12-19

> Released: `core-v1.22.0`, `laravel-v1.6.1`, `wordpress-v1.3.19`.

Security hardening from the phase-4 audit (2026-12-19). No HIGH findings; every MEDIUM is fixed here.

- **URL import: Unicode hosts are refused.** curl resolves the punycode form of a Unicode host, so the DNS pin (`CURLOPT_RESOLVE`) keyed by the Unicode spelling was skipped, which allowed DNS rebinding to an internal address (a blind GET). `assertSafeUrl` now asks for the ASCII (`xn--`) form and `curlOptionsForIps` refuses a non-ASCII host.
- **The public placeholder secret is refused everywhere.** `FLUXFILES_SECRET=change-me-to-random-32-char-string` (from `.env.example`) was rejected only by standalone core and the media endpoint; the Laravel proxy and WordPress accepted tokens signed with it. `JwtMiddleware::handle` and `fluxfiles_token()` now refuse it.
- **Laravel audit entries for query-string requests:** a write sent as `?disk=…&path=…` was deleted but audited with a blank path and the default disk, because the handler read the query string and the audit read only the JSON body. The audit now reads the same sources.
- **DB backend:** parallel uploads into a new folder no longer fail (and delete their own file) on a unique-key race (`trackDir` is one `INSERT IGNORE`-style statement); metadata export/import use the BYOB storage key, so a BYOB tenant's export is no longer empty and two tenants sharing a disk label no longer share a namespace; the audit list reads the newest rows first and goes deeper only as far as its filters need, instead of loading the whole audit table for a scoped token.
- **WordPress:** `?lang[]=` on the public UI route no longer throws, the shortcode `mode` is limited to `picker|browser` and its config is encoded with `JSON_HEX_TAG`, and the block no longer reads `enabledDisks()[0]` unchecked.

## [1.0.95] — 2026-12-19

> Released: `core-v1.21.0`.

Core only. No new claim or environment variable, no storage migration; PHP floor unchanged (8.1).

- **A monthly key no longer lapses silently:** `GET /license/status` gains `refresh: {subscription, auto, off}`, and the licence panel shows one note when a monthly key has 14 days or fewer left (or has lapsed) while neither the `fluxfiles license refresh` cron nor `FLUXFILES_LICENSE_AUTO_REFRESH` is set. The note names both fixes (16 locales). Auto refresh stays off by default because it phones home.
- **Auto refresh now works on mod_php and CGI:** with `FLUXFILES_LICENSE_AUTO_REFRESH=true` the attempt used to be skipped on a SAPI that cannot flush the response early. It now runs there with a 3 s call timeout, so at most one visitor per 6-hour window waits that long, and only in the last week of a monthly key. `php -S` and the CLI never run it.

## [1.0.94] — 2026-12-19

> Released: `core-v1.20.0`, `laravel-v1.6.0`.

One new environment variable (`FLUXFILES_DEFAULT_EDITION`); no claim, no storage migration; PHP floor unchanged (8.1).

- **One switch for the module claims:** a mint with no `edition` of its own now takes the site default from `FLUXFILES_DEFAULT_EDITION` (`pro`, `studio`, …), so a buyer turns every licensed module's claim on once instead of adding claims to each token. It applies to the PHP `fluxfiles_token()` helpers and to the Laravel adapter (needs core 1.20.0, so Laravel's floor is `^1.20.0`). It only fills claims the token does not set, an explicit `edition` or claim wins, the licence stays the gate, and core never reads it while validating a request. A typo fails at mint time. The licence panel's hint mentions it.
- **Fix: trash reconcile with an all-digit id:** a random 16-hex trash id made only of digits is an integer array key, which `reconcileTrash()` then passed to a typed method and crashed. Rare (about 0.05% per trashed item), and it failed one CI run.

## [1.0.93] — 2026-12-19

> Released: `core-v1.19.0`, `laravel-v1.5.0`.

The licence-key field reaches Laravel: core's route manifest now hands the route to Laravel, and the adapter proxies it. No claim, no storage migration; PHP floor unchanged (8.1).

- **Laravel proxies the licence-key route:** the key field in the licence panel now works on Laravel too (`POST /api/fm/license/activate`, the same rules and rate bucket as core). The field appears only when the installed core serves the route, so an older core shows none instead of one that fails. Laravel requires core 1.18.0 or newer.

## [1.0.92] — 2026-12-19

> Released: `core-v1.18.0`.

Core only. One new route and one new environment variable (`FLUXFILES_LICENSE_UI_ACTIVATE`); no claim, no storage migration; PHP floor unchanged (8.1). Laravel's proxy for the new route follows in its next release.

- **Paste a licence key in the panel (standalone; Laravel follows in its next release):** the licence panel in the usage dashboard now has a key field. It calls the new `POST /api/fm/license/activate`, which does what `fluxfiles activate` does (offline check, stored as the activated key) for an operator token (`audit` permission, no `prefix`), is rate-limited, and never returns the key or writes it to the audit log. It does not install modules: the panel tells you to run `fluxfiles update --all`. `FLUXFILES_LICENSE_UI_ACTIVATE=false` turns it off. New strings in all 16 languages. WordPress is unchanged (Pro has its own screen).

- **`pack-modules.php` refuses a module whose core floor names an unreleased core:** a floor with no matching `core-vX.Y.Z` tag (a typo, or the floor raised before core was tagged) would have produced a catalogue entry nobody can install. Build tooling only; nothing ships.

## [1.0.91] — 2026-12-18

> Released: `wordpress-v1.3.18` (bundles core 1.17.0).

Internal only: the plugin builds tokens through core's shared `TokenBuilder`. No behaviour change, no new setting.

## [1.0.90] — 2026-12-18

> Released: `laravel-v1.4.0`, `node-v1.4.0`, `python-v1.4.0`, `react-v1.0.5`, `vue-v1.0.4`, `sdk-v1.0.7`.

The adapters and SDKs that were waiting on core 1.17.0. WordPress follows separately.

- **Laravel and WordPress mint tokens through core's `TokenBuilder`:** the ~250-line option-to-claim lists they each kept are gone, so a claim is forwarded the same way in both. Tokens are unchanged for real input. Both adapters now require core 1.17.0 or newer (Laravel was 1.11, WordPress 1.13). WordPress keeps its own role table and the rules only it knows (the site's AI auto-tag option, default share/intake page links, `pro_hints` off, no code editing).

## [1.0.89] — 2026-12-18

> Released: `core-v1.17.0`.

Core only; the adapters and SDKs get no release yet. No storage migration, no new claim or environment variable; PHP floor unchanged (8.1).

- **`FM_READY` says what the UI understands:** its payload gains `caps`, the host messages the embedded UI handles (`config`, `command`, `theme`, `token`), so an SDK can tell whether `updateToken()` will be heard before it sends one. Additive: `locale` and `capabilities` are unchanged and an older UI simply omits `caps`. The message envelope's `v` (always `1`) is documented as the version of the message contract. `onReady` in `@fluxfiles/react` and `@fluxfiles/vue` now receives the payload (the Vue components' `ready` event too), and `FluxReadyPayload` is exported. The first-load script budget rises by 30 bytes for this.
- **A shared PHP token builder (core):** `FluxFiles\TokenBuilder` owns the "option becomes claim" forwarding that Laravel and WordPress each kept as a ~250-line hand-written list, driven by the claim registry's types, plus the role presets that three files copied. Core's own `fluxfiles_role_preset()` now reads it. Tokens are unchanged. The adapters switch to it in a later release, once the core tag it ships in exists. New unit test `test-token-builder.php`.
- **One definition of the edition presets:** `packages/core/data/editions.json` now defines what `edition: 'pro' | 'studio' | 'enterprise'` turns on, and `scripts/gen-editions.php` writes it into core (`FluxFiles\Editions`), the Laravel adapter, `@fluxfiles/node`, `fluxfiles-token` and the WordPress test fixture. Until now five hand-kept copies could drift apart. A new guard (`test-editions-parity.php`) also checks that each preset only turns on claims that exist and belong to its modules, and that the licence server's plans unlock exactly the modules of their edition. Tokens are unchanged.
- **Deprecated:** the `agency` edition (it never had a plan and set the same claims as `pro`) still works as an alias of `pro`, with a deprecation notice (`E_USER_DEPRECATED`, `console.warn`, `DeprecationWarning`). It is removed in the 2.0 majors.

## [1.0.88] — 2026-12-16

> Released: `core-v1.16.0`, `wordpress-v1.3.17` (bundles core 1.16.0).

WordPress with plain permalinks on Apache works again, uploads can be cancelled, and the crop and watermark editors follow a finger or pen. No storage migration, no new claim or environment variable; PHP floor unchanged (8.1). The Laravel package and the npm and Python packages are unchanged and get no release.

- **WordPress:** the file manager now works on sites with plain permalinks on hosts that do not pass the `Authorization` header to PHP (Apache with CGI/FastCGI): every call used to answer 401. The UI also sends the token in an `X-FluxFiles-Authorization` header through the plugin's REST routes, which the plugin uses only when `Authorization` is missing. Nothing changes where `Authorization` arrives.
- **Uploads can be cancelled:** the upload bar has a Cancel button for the file being sent and, for a batch, Cancel all. It works for plain, resumable (tus) and S3/R2 multipart uploads: the request stops, no further chunks or files are sent, the partial upload is removed on the server (tus termination, multipart abort), and a cancelled file is reported as cancelled rather than failed. Files that already finished stay. Once a file's last byte is sent and the server is finishing it, only the rest of the queue can be cancelled; a cancel that arrives after the server already finished the file counts the file as uploaded. The buttons wrap onto a second row on narrow screens. Two new `FM_EVENT` names, `upload:start` and `upload:end`, tell an embedding page when a batch runs.
- **Leave warning while uploading:** the browser asks for confirmation before the page is closed or navigated away only while an upload is running.
- **Touch drag in the image editors:** the crop selection and the watermark (move and resize) now follow a finger or pen as well as the mouse, the corner handles are larger on touch screens, and on touch screens the crop image is capped to about half the screen height so the panel can still be scrolled to the Save buttons. Mouse behaviour is unchanged.
- **Core:** a line break or another control character in a title, alt text, caption or tag no longer makes the metadata save fail on S3/R2 (covered over HTTP against LocalStack, with the local sidecar backend alongside). The AI-tag route reads the file's current metadata the same strict way a rewrite does, and a presigned upload that carries cut headers indexes the owner with the text.
- **Core / WordPress:** the UI's base URL for its own assets (the About page's third-party notices link, the vendored code editor files) is now right when WordPress uses plain permalinks (`/?rest_route=...`), as well as with pretty permalinks and in a subdirectory install.
- **Standalone core:** behind Apache's `REDIRECT_` rewriting the `Authorization` header is also read from `REDIRECT_HTTP_AUTHORIZATION`.

## [1.0.87] — 2026-12-16

> Released: `wordpress-v1.3.16` (bundles core 1.15.0).

- **WordPress:** Tools > Site Health now has a note for sites that still keep their files in the older `wp-content/fluxfiles` folder, with the steps to move it into the uploads folder by hand (nothing is moved automatically, and the public URLs of already inserted files change). The same recipe is in the plugin README and readme FAQ.
- **WordPress:** the bundled `vlucas/phpdotenv` is 5.8.1 (the only change in the zip versus 1.3.15; the WordPress and Laravel package locks also moved Guzzle and phpseclib to patched releases, but the zip builds from core's lock, which already had them).

## [1.0.86] — 2026-12-14

> Released: `core-v1.15.0`, `laravel-v1.3.0`, `wordpress-v1.3.15` (bundles core 1.15.0).

**Security fixes, upgrade recommended.**

- **Laravel:** new installs keep the default `local` disk, including FluxFiles' own records, outside the web root. **Existing installs are not changed by the update and need the steps below.**
- Reserved file and folder names, and blocked file types, are matched more strictly.
- Legal holds apply to the file or folder itself and are matched more strictly.

**Laravel: if you already run FluxFiles, do this.** An install whose `local` disk is under `storage/app/public` or `public/` keeps that directory and its file URLs, so its `_fluxfiles/` folder (activity log, file index, metadata, trashed files) **stays downloadable until you act**.

1. Update both packages: `composer update fluxfiles/laravel fluxfiles/fluxfiles`.
2. Run `php artisan fluxfiles:doctor`.
3. Then either [block `_fluxfiles/` at the web server](packages/laravel/README.md#keep-_fluxfiles-off-the-web) (keeps files and URLs as they are), or [move the disk outside the web root](packages/laravel/README.md#moving-an-existing-install-outside-the-web-root) (old `/storage/...` URLs then need the redirect shown there; with a published `config/fluxfiles.php`, also edit the `local` disk as described).
4. Run `fluxfiles:doctor` again until it reports no problem.

**Upgrade notes.**

- **S3/R2 and downgrading:** metadata headers are written in a new ASCII form. **Do not edit metadata on an older core after upgrading**: saving there can permanently cut long non-English text (details under Compatibility).
- On a local disk with an active legal hold, a change that names an existing file with a different letter case or Unicode form is now refused with `path_case_mismatch`.
- Laravel: in your own code read disks with `FluxFiles\Laravel\LocalDisk::disks()`; in a newly published config the `local` disk's `root` and `url` are `null` unless `FLUXFILES_LOCAL_ROOT` is set. New installs must persist `storage/app/fluxfiles`.
- The UI now ships more of itself in `assets/ui/`: deploy the whole `assets/` directory.
- PHP floor unchanged (8.1). No storage migration, no new claim or environment variable.

**Also new:** a much lighter first load (panels, editors and translations are fetched when used), faster legal-hold checks, and fixes for non-English titles and tags on S3/R2 and for switching accounts or disks while something is loading.

### Security
- **Laravel: the default `local` disk exposed `_fluxfiles/`** (audit log, file index, metadata and trashed files) to anonymous requests once `storage:link` had run, on nginx, `php artisan serve` and Apache without `AllowOverride`. New installs now keep the disk outside the web root. **Existing installs are not moved and stay exposed until you act:** run `php artisan fluxfiles:doctor`, then deny `_fluxfiles` at the web server or move the files, both described in the [Laravel README](packages/laravel/README.md#keep-_fluxfiles-off-the-web).
- **Stricter legal-hold path matching.** A hold now applies to the file or folder itself on a local disk, not to one spelling of its path, and held paths are compared the way case-insensitive filesystems compare names (and, with `ext-intl`, in one Unicode form). Existing holds need no change. On a local disk that has an active hold, a change that names an existing file under a different spelling (letter case or Unicode form) is refused with `path_case_mismatch`, even if that file is not held. Links to a held file are treated as held.

### Changed
- **Legal-hold checks are fast again.** With an active hold on a local disk, bulk operations in large folders (delete, trash, retention, unzip over existing files) no longer read the whole folder once per item, matching many holds costs less, and one check reads the hold manifest once instead of up to five times. What is refused is unchanged where a rename updates a file's change time (ext4, XFS, APFS and the like). HFS+, exFAT and FAT32 do not: there, if something other than FluxFiles' file operations renames a file during a request that already listed its folder, the old spelling can still be accepted. Held files stay refused either way. On Windows the folder is still read for every item.
- Laravel, new installs only: the `local` disk defaults to `storage/app/fluxfiles/uploads`, with permanent public URLs under `/fluxfiles-media/` served by the package (no `storage:link` needed). An install with files in `storage/app/public/fluxfiles/uploads`, or whose published config names a root, keeps its directory and URLs. `php artisan fluxfiles:doctor` warns about a leftover web-served `_fluxfiles/` and about files in both default directories. Persist `storage/app/fluxfiles` in deployments. In a config published from now on, `disks.local.root` and `url` are `null` unless `FLUXFILES_LOCAL_ROOT` is set; read `FluxFiles\Laravel\LocalDisk::disks()` if your own code needs the resolved values.
- Stricter reserved-name matching: names that are reserved for FluxFiles, and blocked file types, are now compared the way case-insensitive filesystems compare them. Ordinary non-ASCII names are not affected.
- The OCR panel is the first such module: it moved out of the first-load bundle into `assets/ui/mod-ocr.min.js`. It looks and behaves as before; a second file opened while a text extraction is still running can now be run at once, and switching disks while the panel is loading cancels the opening.
- The AI Vision, virus scan, backup, legal hold and retention panels moved out of the first-load bundle too (`assets/ui/mod-ai-vision`, `mod-virus`, `mod-backup`, `legal-hold`, `retention`): about 3.6 KB less gzip on first load. AI Vision, virus scan and backup are registered UI modules; legal hold and retention load the same way without `register()`. Each panel is bound to the disk it was opened on, and switching disks or users while one is loading cancels the opening. The retention panel now closes on a disk or user switch, like the others.
- UI modules (experimental): an action may also declare `target: 'dir'` (folders), a list of permissions in `perm`, and `needsOtherDisk`.
- The dialog that creates a share link or an upload portal moved out of the first-load bundle into `assets/ui/link-create.min.js`: about 3.4 KB less gzip on first load. It looks and behaves as before, with these additions: the link is created on the disk the dialog was opened on, and switching disks or users while the dialog is loading cancels the opening.
- The Links panel (share links and upload portals: list, revoke, the e-mail bell and the test e-mail) moved out of the first-load bundle into `assets/ui/links.min.js`: about 1.7 KB less gzip on first load. The toolbar and menu entries and the locked "Pro" teaser are unchanged. The panel is bound to the disk it was opened on, and now closes when the host switches disk, user or tenant.
- The "Import from URL" dialog, the crop editor and the watermark editor moved out of the first-load bundle into `assets/ui/url-import.min.js`, `crop.min.js` and `watermark.min.js`: about 3.4 KB less gzip on first load. They look and behave as before. The "Import from URL" dialog shows the running import when it is reopened during one, and a disk switch while it is loading cancels the opening. The crop command of the host API (`FM_COMMAND crop`) does not load a chunk.
- The code for large uploads (resumable tus and S3/R2 multipart) and for zip download, extract and optimize moved out of the first-load bundle into `assets/ui/large-upload.min.js` and `zip-optimize.min.js`: about 1.2 KB less gzip on first load. They work as before. A file over 8 MB whose upload code cannot be loaded fails with a message; it is not sent as a plain upload instead.
- **The page no longer carries every translation.** It holds the strings shown at start; the rest of each panel's strings are fetched with the panel: about 6.7 KB less gzip on first load in English. A panel whose strings cannot be fetched shows the "could not load" message and is retried on the next use; it is never shown with raw keys.
- `GET /api/fm/lang/{locale}` takes an optional `?ns=` (comma-separated namespaces) and answers only those, proxied by Laravel and WordPress as well. Without it the answer is unchanged. The route now sends `Cache-Control: no-cache`. An adapter or plugin older than this core keeps sending the whole language file, which the UI accepts.
- The UI page is served without the source's HTML comments and indentation: about 5 KB less gzip on first load. In core and Laravel, `FLUXFILES_DEBUG=1` serves it as written; this does not apply to WordPress, which always serves the compacted page.
- The legal hold panel names the file or folder it is about.
- CI now holds the first load to a byte budget (served page, `fm.min.js`, Alpine and their total, gzip -9) and checks the time to the first file row and to interactive on folders of 1,000 and 10,000 files. See `scripts/perf/README.md`.
- UI modules (experimental): `register()` logs a console warning for an action label that the page does not carry.
- The language menus and the About dialog read one list of UI languages instead of three copies of it. Nothing looks or behaves differently.

### Added
- **UI modules (experimental): `window.FluxFilesUI.register()`** in the manager UI. The definition may still change and is not part of the stable contract. A module UI is now declared as data (id, module, claim, the name of a UI chunk FluxFiles ships, and per-file actions) and its panel is loaded on first use; the three-state module gate decides whether the actions are offered. It accepts no URL, markup or function, so it cannot load anything from outside the build. Third-party module UIs are not supported yet. See [Integration contract: UI modules](docs/reference/INTEGRATION-CONTRACT.md#ui-modules).

### Fixed
- After a switch of user, tenant or server, a running multipart or resumable upload stops before its next request, a long optimize batch sends no further files, and a zip download, extract, optimize or host-API crop that answers late is ignored. A request or plain upload whose `401` arrives after the switch is no longer repeated under the new token, and neither is the plain upload that stands in for a missing resumable-upload endpoint.
- Replace in the crop editor could use the previous image's size when pressed before the new image had loaded.
- After a switch of user, tenant or server, the watermark editor no longer keeps the previous user's logo and text, the URL import dialog drops the typed URL, and a crop, watermark or import from the editors or the dialog that finishes late shows nothing and sends no event.
- A link that had just been created stayed on screen when the host switched to another user, tenant or server. The dialog is now dropped (a disk switch still keeps it), and a closed dialog no longer keeps anything typed in it (the password is also forgotten once the link is created).
- A host that pushed a token for another user or tenant with `FM_TOKEN_UPDATED` left the previous one's files, selection and dialogs on screen. They are now cleared, the manager goes to the root of a disk the new token grants and loads it; a refresh for the same user changes nothing.
- On a switch of user, tenant or server (also by `FM_CONFIG`) the Trash, Activity, Usage, Version history, New folder, URL import and embedded tool (terminal, PDF, office, e-sign) dialogs close, and the storage meter and integrity-check results are emptied. Files still queued in an upload are not sent under the new token, and a request that was answered `401` is not repeated when the new token belongs to another user.
- The sidebar folder tree kept the cached folder names of the previous disk or account, and showed them under a folder of the same name.
- A slow share or portal list could land in the Links panel after it had been closed and reopened, or end the loading state of the other tab.
- Selecting another file while the "Share link" dialog was still loading opened it for the previous one.
- **S3/R2 metadata: non-ASCII titles, alt text, captions and tags came back as `=?UTF-8?B?...?=`** (JSON metadata backend). Saving the whole form, or restoring from trash, then stored that text in the object and the search index. Headers are now written as plain ASCII (`fm64:` + base64 when needed) and read back exactly, including text that itself looks like an encoded word. Objects written by earlier versions are decoded on read, and polluted index entries are shown as the real text and rewritten by the file's next save. An old non-ASCII owner id is recognised again by `owner_only`, also where an earlier version saved it to the index in encoded form.
- **S3 metadata over 2 KB** (several long fields) made AWS refuse the save. The headers now share the 2 KB; the full text is kept in the search index and returned by reads.
- A caption with a line break could not be saved on S3/R2.

### Compatibility

No migration. Anything else that reads `x-amz-meta-fm-*` directly must decode the `fm64:` prefix. **Do not edit metadata on an older core after upgrading.** It shows `fm64:...` for non-ASCII fields, and only the start of a long one; saving there writes that over the full value in the search index, so the text past the header's cut is **permanently lost**. A short non-ASCII value saved unchanged reads correctly again after upgrading. A move to the database metadata backend copies the JSON index as it is, so open and save polluted files before migrating. The search index is now the only full copy of long text: keep it with the bucket. A presigned upload over an existing file with cut text also signs `x-amz-meta-fm-cut`, so a bucket CORS rule that lists allowed headers one by one needs it.

## [1.0.85] — 2026-12-13

> Released: `core-v1.14.0`, `laravel-v1.2.1`, `sdk-v1.0.6`, `wordpress-v1.3.14` (bundles core 1.14.0).

**Data-loss fixes.** Update: most of these are also in `core-v1.13.0` and earlier.

- Saving a title, alt text or caption no longer erases the file's tags or the other fields you did not send (JSON and S3/R2 storage, and the manager UI).
- The code editor and the permissions dialog can no longer write one file's content or mode into another, and the editor keeps CRLF line endings.
- Switching files, disks or accounts while something is loading or saving no longer applies it to the wrong file or disk.
- "Delete forever" and "Empty trash" now ask before they delete.
- On S3/R2, a failed metadata lookup no longer reads as "no metadata", so an edit, copy or move cannot drop the owner and text.

**Security (dependencies).** The locked `phpseclib/phpseclib` moves from 3.0.58 to 3.0.59 (SFTP disks: GHSA-q4pw-cp3q-jxmp high, GHSA-ppfw-fv95-5g26 and GHSA-24cm-f9f7-mpgm medium) and `guzzlehttp/guzzle` from 8.3.0 to 8.7.0 (GHSA-q8h8-pjjq-cq2h and GHSA-2g6w-c7gx-fxj8 medium, GHSA-gqx6-m769-3x35, GHSA-fhrc-5gm6-wm85 and GHSA-q8xj-qg45-4pvq low). This covers the WordPress zip and installs made from core's own `composer.lock`. An app that installs core through Composer keeps its own locked versions: run `composer update phpseclib/phpseclib guzzlehttp/guzzle --with-dependencies`, then `composer audit`.

**Before you upgrade.**

- **Laravel: update the adapter together with core** (`composer update fluxfiles/laravel fluxfiles/fluxfiles`). Core now declares a Composer conflict with `fluxfiles/laravel` below `1.2.1`.
- PHP floor unchanged (8.1). No storage migration, no new claim or environment variable.
- The UI now loads some features on demand from `assets/ui/`. Deploy the whole `assets/` directory, and allow that path if your web server lists static paths one by one.
- API clients: `PUT /api/fm/metadata` keeps omitted or `null` fields on every backend; send `""` to clear one.
- Stricter and reordered checks: `move`/`copy` now refuse destination names that other writes already refused, a request that breaks several rules may answer a different error code, and a chunked upload that would overwrite a versioned file answers `409 chunk_overwrite_versioned` (details under Changed).
- Paid-module writes now have `owner_only`, hidden-file and file-name rules enforced by core. No module update is required.
- JS SDK `fluxfiles@1.0.6`: the token is never posted to an unknown origin, and `disks` now defaults to the chosen `disk` (it was `['local']`). Pass `disks` explicitly to offer more than one.

### Fixed
- **Core UI, data loss in the code editor and the permissions dialog:** opening file A, closing while it was still loading and opening file B let A's late answer fill B's editor, and Save then wrote A's content into B (the permissions dialog the same way: B showed A's mode and Apply set it on B). Late answers, failures and loading flags of another opening are now dropped; nothing can be typed or saved until the shown file's content has arrived or after a failed load (before, typing into the empty box and saving overwrote the file), the permissions form and Apply only appear once the shown file's mode has been read, text typed while a save is in flight is no longer marked as saved, and a save or Apply that answers after the dialog moved on leaves the new one alone. Both races are present in `core-v1.13.0` and earlier releases, not only since the lazy chunks.
- **Core UI, data loss with the code editor (no timing needed):** every later open mounted one more CodeMirror box and left the earlier file's box in the dialog, because the instance was remembered per calling element. Typing into the stale box made Save write that text, based on the previous file, into the file now open. One instance is now reused and always shows the open file. Also in `core-v1.13.0` and earlier.
- **Core UI, detail panel metadata:** an edit saved after the 0.8 s delay went by whatever was selected when the timer fired (switching files quickly dropped the edit), right-click > Info and a global-search jump kept the previous file's title/alt/caption in the form (so typing wrote them into the new file), and AI tags answering after another file was selected landed in that file's form. The save is now bound to the file, disk and form that were typed into, is sent at once when another file is opened, and every way of opening the panel rebuilds the form. Pre-existing.
- **Core UI, other late answers:** OCR ("Save as caption" could write one image's text to another), virus scan (file B could show file A's "clean"), share/upload-portal creation (A's one-shot URL under B), legal hold place/release (B took A's hold), retention preview, AI vision, backup and rename no longer paint an answer for a closed dialog onto the next one; a failure that arrives late is shown as a toast. Pre-existing.
- **Core UI, editing a title, alt text or caption erased the file's tags** (JSON and S3 metadata storage): the save left `tags` out and the server blanks a text field a save does not send. The UI now sends all four. A failed metadata save no longer leaves the list showing the text as saved, and a trash, move, rename or optimize started within the save delay waits for the save, so it cannot leave a record under the old path. The erasure is also in `core-v1.13.0`; an API client that omits a field still blanks it on those two backends (the database backend keeps it).
- **Core UI, disk switch:** the selection, the detail panel and open menus and dialogs stayed from the previous disk until the new list arrived, and for good when it failed, so Delete sent the old path to the new disk. They are cleared at once (disk button, host `setDisk`, a host `FM_CONFIG` with another disk or user), search results and the permissions dialog included, and a bulk delete or move keeps the disk it started on. Also in `core-v1.13.0`.
- **Core UI, code editor line endings:** a file with CRLF line endings showed "Unsaved changes" on a second open, and any edit and save rewrote it with LF (the latter also in `core-v1.13.0`). The editor now keeps the file's ending; a file with mixed endings is saved with its most common one. A CodeMirror that fails to load is no longer reported as a failure to open the file.
- **Core UI, results that arrive after their dialog was closed** are toasts when they matter: a virus threat, a finished backup or retention run, a failed legal hold, and a created share link or upload portal (pointing to Links, where it can be revoked).
- **Core UI, host config re-sends:** a repeated `FM_CONFIG` with nothing relevant changed (React/Vue send one for a `theme`, `mode` or `multiple` change) reset the folder to the host's `path`, and could reset the disk the user had switched to. It now only updates the appearance and options, and keeps a token refreshed in the meantime; if the current disk was dropped from `disks`, the manager moves to an offered one.
- **Core UI, editor after an account change:** a file opened before the host switched user, tenant prefix or server can no longer be saved into the new one. The text stays in the editor to be copied.
- A metadata save that never answers delays a trash, move, rename or optimize by at most 10 seconds.
- **Core UI, permanent delete:** Trash "Delete forever" and "Empty trash" ran on a single click. Both now ask first (browser confirm, as version Restore does), naming the file or the number of items and the disk; dismissing sends nothing. Three new i18n keys in all 16 languages. Pre-existing.
- **Core UI, small fixes:** right-click > Rename now focuses the name (the menu button was removed by its own click, so the input was never found; pre-existing), and the usage dashboard no longer shows the previous disk's figures under the error when the new disk's request fails.
- **Core UI, PDF viewer:** the full-window viewer opened unconditionally after re-presigning the file URL, so selecting another file (or deselecting) during that wait opened it for the new selection or left the viewer state stuck open. It now opens only if the clicked file is still the selected one. Pre-existing.
- **Laravel adapter, assets:** `GET /fluxfiles/assets/ui/` (or `/assets/vendor`, `/assets/src`, any directory) returned HTTP 500 (`file_get_contents()` on a directory); the asset route now answers 404 for anything that is not a regular file. Pre-existing; the WordPress route and core already returned 404. Pinned in `test-laravel-smoke.php` (L12b) and the Laravel e2e.
- **Core, tests:** `preview-zoom.spec.ts` flaked (~1 in 20 to 3 in 5): its final backdrop click at the corner landed while the image was still shrinking back from 150% (0.12 s transition), hit the image, and zoomed to 200% instead of closing. The spec now waits for the image box to settle, and dispatches the "click while zoomed" on the backdrop element (the zoomed image covers the viewport, so a corner click never reached the backdrop, making that assertion vacuous). Test-only; no product change.
- **Core API, data loss in `PUT /api/fm/metadata` (JSON and S3/R2 storage):** any of title, alt_text, caption or tags that the request did not send (or sent as `null`) was blanked, while the `db` backend kept it. It is now a partial update on every backend: omitted or `null` keeps, `""` clears. Affects `core-v1.13.0` and earlier. The Laravel adapter and the WordPress plugin now pass on only the fields that were sent, so the rule also holds on an older core.
- **Release the Laravel adapter together with core:** core now declares a Composer conflict with `fluxfiles/laravel` below `1.2.1`. An older adapter reads the fields through `input()`, where Laravel's `ConvertEmptyStringsToNull` turns a clearing `""` into `null`, so on this core a user could no longer clear a field (on the `db` backend they never could). Until `laravel-v1.2.1` is published, Composer keeps such an app on the previous core. The new adapter tells the two apart from the raw JSON body; values are still trimmed by the app's `TrimStrings` as before, and a whitespace-only value still clears.
- **Core, `index --overwrite` without `--owner`** (and the WordPress CLI equivalent) now keeps the stored owner on JSON and S3/R2 storage instead of blanking it, as the `db` backend did.
- **Core, S3/R2 metadata headers:** a long title, alt text, caption or tag list was cut at 1024 bytes, possibly inside a multibyte character, and `GET /api/fm/metadata` then answered 200 with an empty body. The cut now falls between characters, objects already written that way read without the broken tail, and a partial save no longer copies the cut value over the full one in the search index. Pre-existing.
- **Core, S3/R2, a failed `HeadObject` (anything but "not found") no longer reads as "no metadata":** a metadata save that carries text fails and writes nothing (it wrote empty headers over the omitted fields and the owner); an editor save, watermark removal, unzip overwrite, copy or move fails before changing any byte (it dropped the owner and the text); and under `owner_only` the action is refused (it was allowed). A multipart completion and a trash restore still finish, updating the index only. For metadata ownership lookups only, a 403 for a key that a listing shows does not exist (a `ListBucket` policy conditioned on a prefix) still counts as "not found"; under such a policy `list`, `mkdir` and `putContent` on a missing file still fail as before. The WordPress Media Library attach now uses the same check. Pre-existing.
- **Core, S3 and non-ASCII metadata, partial save:** AWS and LocalStack return such a header as an RFC 2047 encoded word (`=?UTF-8?B?...?=`), which a partial save copied into the search index over the correct text. A save that does not send the field now leaves the indexed value alone. Pre-existing. **Known limitations:** the encoded word itself is not decoded, so `GET /api/fm/metadata` still returns it (the stores double-encode, so decoding it would corrupt the value on the next rewrite); it is written back unchanged. And a trash restore rebuilds the index from the headers, so after it the search index holds the encoded word instead of the typed text (also on `core-v1.13.0`).

### Changed
- **Laravel adapter and WordPress plugin, module contract step 5 (level-1 modules unchanged, byte-identical):** every module route the two proxies serve themselves (share, intake, versions, webhooks test, AI vision, OCR, backup, C2PA, retention, fixity, audit purge/export, legal hold place/release/list) now takes the same level-aware path as core's `ModuleDispatch`: a module that implements the route's capability interface AND declares level 2 (`VersionedModuleInterface`) is called through `*WithHost` with a request-scoped `ModuleHost`; a level-1 module is still called by name with the old arguments; an installed module with neither is `501 module_update_required` instead of a PHP fatal / 500. The 3-layer gate, permission, disk, scope and rate-limit order is untouched. The webhook dispatcher now receives the request's `FileManager`/`DiskManager`/metadata, so a level-2 `WebhookEvents` module is delivered with a working host (before, a level-2-only module was a once-an-hour warning and no events from these two hosts). Both proxies also share one `RequestLicense` per request with core's `FileManagerFactory::wire()`. Laravel's module gates now resolve the licence through `ModuleRegistry::license()` / `RequestLicense` instead of `LicenseManager::fromEnv()`, so a registered licence resolver is honoured; Laravel registers none, so nothing changes today. A webhook host that cannot be built (a bad AI config on an `ai_auto_tag` token) no longer turns a completed WordPress write into an error: `dispatchWebhook()` is best-effort again. The reused-controller state (`lastFm`, `RequestLicense`) is reset at the top of `claims()`. All of it is feature-detected (`ModuleBridge` in Laravel, `FluxFilesModuleBridge` in the plugin; marked `core < 1.14, remove when the floor passes it`), so the adapters keep working against the floors their `composer.json` declares (Laravel core 1.11.0, WordPress core 1.13.0); no floor moves in this change, and no plugin version bump (a release needs Plugin Check and the old-DB activation test first). Pinned by `module-dual-path-fixtures.php` in both smokes: level-1 vs level-2 recording modules driven through the real controller/handler (same request, same recorded values), the 501 matrix, gate order, fail-closed scanning through an upload, level-2 webhook delivery.
- **Core, one licence per request (no behaviour change):** new `RequestLicense` (an instance on the request's object graph: `RouteContext`, `FileManagerFactory::wire()` / `webhookDispatcher()` / `wireForPublic()` take an optional trailing one; `ModuleHost` is untouched: it is built once and its tests swap the resolver between `forPublic()` calls, so its licence stays resolved per call) resolves the licence once per request and hands the same object to every gate, so the Ed25519 verify is shared. Before, every gate and every scanned file paid one (an extract of 50 files with virus + DLP scanning: 101 verifies, now 1; the licence status route: 3 with versioning and webhooks installed and a webhook token, now 1). `ModuleRegistry::license()` stays uncached and the resolver is consulted on the first `get()` of each request, so a long-lived worker (`php -S`, Octane, RoadRunner) never carries a licence into the next request. Adapters are unchanged (they get one per `wire()` call until they adopt it). Two precisions: `LicenseManager` freezes its clock at construction, so a very long request (a zip extract or scan loop) that crosses the licence expiry now keeps its start-of-request clock, where before each scanned file re-evaluated it (more lenient by at most the request's duration; the next request sees the expiry); and a wired `FileManager` that outlives its request re-uses its first licence (nothing in the repo or the adapters keeps one). Claim-registry step 5 (`docs/design/CLAIM-REGISTRY-DESIGN.md`). Tests: `test-request-license.php` (counted verifies, per-request scope, clock across expiry, wire()/webhookDispatcher()/RouteContext/index.php really use the passed licence, fail-closed pin, guards), `test-request-license-differential.php` (old per-gate path vs shared licence over 23 licence states).
- **Core UI, lazy chunks (no visible change):** the UI can now load a feature on demand: `assets/ui/<name>.min.js` (built by `scripts/build-ui.sh`, stamped as `FM_CHUNK_VER`, served by core, the Laravel proxy and the WordPress route, shipped in the WordPress zip and verified by `check-wp-dist.php`) is fetched once the first time it is used, with a toast and a retry when the fetch fails. The About dialog is the first chunk; one new i18n key (`error.feature_load_failed`, 16 languages). Later features reuse the loader.
- **Core UI, lazy chunks continued (no visible change):** the code editor and the file-permissions (chmod) dialog move out of `fm.min.js` and `index.html` into the lazy chunks `editor` and `chmod` (`assets/src/features/*`), fetched on first use; core keeps `showEditor`/`showChmod`, the `canEditFile`/`canChmod` gates (the detail panel and the action registry read them) and the `openEditor()`/`openChmod()` stubs, which do nothing for a missing item and ignore a second click while the chunk loads. The disk is read at click time and passed to the chunk, so switching disks while it loads cannot send the read or the save to the other disk. CodeMirror still loads from the vendored copy with the same `?v=`. First-load size (gzip, fm.min.js + index.html + fm.min.css) 86.4 to 83.9 KB.
- **Core UI, lazy chunks continued (no visible change):** the four BYO embed dialogs (terminal, PDF tools, office, e-sign) move into one lazy chunk `embeds`, fetched on first use. Core keeps the `show*` flags, the http(s)-validated URL getters (`termPtyUrl`, `pdfToolsUrl`, `officeUrl`, `esignUrl`: the toolbar, the registry and the key handlers read them), `close*()`, and `open*()` stubs that capture the click-time state (the office/e-sign document URL with `{url}` substituted) before loading the chunk; the chunk re-checks that src is http(s). The iframe `sandbox`/`referrerpolicy` attributes are byte-identical. The image lightbox and the full-window PDF viewer stay in `fm.min.js` on purpose: both open often, and a chunk for the viewer would cost a request for no net byte saving. First-load gzip (`fm.min.js` + `index.html` + `fm.min.css`): 83934 B before, 83540 B after (-394 B).
- **Core UI, lazy chunks continued (no visible change except one fix):** the storage usage dashboard (quota meter, by-type and top-folder breakdown, licence banner and operator licence panel, duplicate finder) moves into the lazy chunk `usage`, and the Bucket Doctor panel (disk checks, remediation snippets, AI connection test) into `doctor`; both are fetched on first use (first-load gzip: -3.4 KB; `usage` 3.3 KB, `doctor` 1.7 KB). Core keeps `showUsage`/`showDoctor`, the `canDiagnose` / `canSeeLicensePanel` gates, the licence status the toolbar dot reads (`licenseInfo`, `loadLicense()`, `licenseBadgeVisible`), the storage meter (`loadQuota()`, shown on every load) and `openUsage()`/`openDoctor()` stubs with a pending-load guard that read the disk and the licence-panel gate at click time. Fix (pre-existing): the dashboard and the doctor were bound to whatever disk was current when each request was made, so switching disks while one was open pointed "Re-run", the AI test, the duplicate scan and "move to trash" at the other disk; they now stay on the disk the panel was opened on (a top-folder jump switches back to it). Fix (pre-existing since the embeds chunk): the chunk loader took the nearest `x-data` as the component, so a stub called from a nested scope (the phone "More" menu: Terminal, PDF tools, and now Usage and the Doctor) failed with "Could not load this part of the interface"; it now resolves the outermost `x-data`. The duplicate "Move to trash" button also ignores a second click while its request is in flight. `lazy-chunks.spec.ts` covers both chunks (no request at boot, one chunk and one fetch for a double open, 404 retry, stale chunk, disk capture).
- **Core UI, lazy chunks continued (no visible change except one fix):** the Activity log (filters, table, the audit-export tools: export, integrity check, log verification) and the Compliance scorecard move into one lazy chunk `audit` (`assets/src/features/audit`), fetched on first use (first-load gzip: -2.5 KB; `audit` 13.6 KB minified). Core keeps `showActivity`/`showComplianceScorecard`, the `canAudit` and `auditExportGate` gates the toolbar and the phone menu read, `openRetention()`/`canRetention` and `openActivity()`/`openComplianceScorecard()` stubs with a pending-load guard (the first reads the disk at click time); the DOM visibility of every entry is unchanged (checked token by token at desktop and phone widths against master). Fix (pre-existing): the integrity check and "Verify log" were bound to whatever disk was current when clicked, so switching disks while the Activity panel was open pointed them at the other disk; they now stay on the disk the panel was opened on. `lazy-chunks.spec.ts` covers the chunk (no request at boot, one chunk and one fetch for a double open, 404 retry, stale chunk, disk capture, in-flight guards, phone More menu).
- **Core UI, lazy chunks continued (no visible change except three fixes):** the Trash panel (list, Restore, Delete forever, Empty trash) and the Version history panel of the paid `versioning` module (list, Restore) move into the lazy chunks `trash` and `versions` (`assets/src/features/trash`, `assets/src/features/versions`), fetched the first time each opens (first-load gzip: -0.9 KB, 77.5 to 76.7 KB; `trash` 4.1 KB and `versions` 4.0 KB minified; two chunks because they share no code and `versions` is paid-only). Soft-delete itself (`POST /trash`, the delete actions in every menu and bulk bar) stays in core and never loads a chunk. Core keeps `showTrash`/`showVersions`, the `canManageTrash` / `versionGate` / `canVersionFile` gates, the registry's `openVersionHistory()` action and the `openTrash()` / `openVersionHistory()` stubs with a pending-load guard; the markup moved byte for byte and the DOM visibility of every entry is unchanged (checked token by token at 1280 and 390 px against master). Fixes (pre-existing): both panels read the disk (and, for versions, the file) when they were opened, but every later request used whatever disk was current by then, so switching disks while the panel was open pointed Restore, Delete forever, Empty trash and a version Restore at the other disk; they now stay on the disk (and file) the panel was opened on. A fast double click on Restore, Delete forever, Empty trash or a version's Restore sent two requests; it now sends one. A slow answer to a panel that was closed and reopened meanwhile (another disk, file or filter) painted over the new one, in Trash and Version history and also in the usage dashboard, the duplicate finder, the Doctor and the Activity log: a late Trash list could show one disk's files while "Empty trash" emptied another, and a late duplicate scan could send "Move to trash" to the wrong disk; late answers are now dropped, integrity results are cleared when the Activity log is opened on another disk, and the `version:restored` event names the file that was restored. `lazy-chunks.spec.ts` covers the chunks (no request at boot or when deleting a file, one chunk and one fetch for a double open, 404 retry, stale chunk, disk and file capture, in-flight guards, phone More menu) and the new `trash-versions-ui.spec.ts` pins request bodies, events, refreshes, error toasts and the confirm dialog; `cold-chunk-surfaces.spec.ts` opens features from the context menu, the action sheet and the detail panel while their chunk is still loading, and `stale-responses.spec.ts` covers the late answers.
- **Core, tests:** pin the FM-14 review gaps (all pre-existing): `fileMeta` refuses `_fluxfiles/…` with `system_path` (not only via the dotfile guard); `MediaUrl::s3TypeHeaders` forces `ContentDisposition: attachment` for html/svg/xml/js and leaves media/PDF inline; extract refuses an entry landing on a disk-root guard file (`hidden_files`) through the per-entry `assertNotSystem`, which is reachable. The source-grep guards read comment-stripped code (`tests/unit/_helpers/source.php`), so a commented-out guard line now fails them. Flakes fixed test-side: `test-ratelimiter` backdates the shard instead of sleeping, `test-scan-copy-move` chmods its own disk root instead of globbing the shared temp dir (it hit concurrent runs' files).
- **Core UI, action registry (no visible change):** the desktop context menu is now built from one table of actions (`assets/src/actions/registry.js`: id, i18n label, icon, visibility/enablement predicates reusing the existing gates, handler) instead of 12 hand-written buttons; the entries, their order, labels, disabled state and handlers are unchanged for every token, item type and paid-module gate (pinned by `tests/browser/action-registry.spec.ts`). The other surfaces move over in later steps.
- **Core UI, action registry continued (no visible change except one fix):** the mobile action sheet, the mobile bottom bar, the toolbar's contextual buttons and the selection part of the mobile "more" menu are built from the same registry (the registry carries the icon size per surface), and the hand-written buttons and icons are gone; entries, labels, order, icons, disabled/title state and handlers are unchanged (pinned by `tests/browser/action-registry.spec.ts` and `action-registry-surfaces.snapshot.json`, recorded from the old markup first). Fix: the action sheet closed itself before reading the item, so every action received `null` (Info, Download, Move and Delete threw; Rename and Copy URL silently did nothing); they now get the tapped item, and a second tap while the sheet closes is ignored.
- **Core UI, action registry continued (no visible change):** the detail panel's action rows (select, copy URL, rename, versions, edit, Office, e-sign, AI vision, OCR, virus scan, backup, legal hold, optimize, share, intake, chmod, extract, ZIP, download, delete) are built from the same registry (surface `panel`) instead of 20 hand-written buttons with inline icons; rows, order, labels, tooltips, disabled state, handlers and click order are unchanged, and a row that is not offered is no longer rendered hidden. The registry's `label` can now take the item, and `tip` repeats the label as the tooltip.
- **Core UI, rendering performance (no visible change):** the file list's filter pass is memoised (one pass per change instead of six), folder cards get a render cap like file cards (caps reset on search/filter/sort), selection is tracked per key so a click re-renders only the cards that changed, and file cards use `content-visibility:auto`.
- **Core, module writes (behaviour change):** `writeScopedFile()` / `writeScopedStream()` (the write primitive paid modules use, also `ModuleHost::writeFile()` / `writeStream()`) now run the same guard order as every other write, in one place (`Files\WriteGuard`): disk, permission, scope, reserved paths, `show_hidden`, name rules, `owner_only`, legal hold, quota, scanners. Three checks that used to rely on the calling module are now enforced by core:
  - `owner_only`: a module that wrote over another user's file without calling `assertCanModifyScopedPath()` first now gets `403 owner_only` and nothing is written;
  - `show_hidden`: a write into a dotfile path the token may not see is refused with `403 path_denied`;
  - name rules: a leaf name with `<>:"|?*`, a control character or more than 240 bytes is refused with `400 name_invalid` / `400 name_too_long` (a too-long name used to die in the metadata sidecar with a raw filesystem error).
  `writeScopedStream()` (Backup's copies of objects that already exist elsewhere) skips the name character/length rule only, so legacy names keep copying; all other checks apply. With `owner_only` on, a module write can now also answer `403 path_case_mismatch` (a different spelling of an existing local entry).
  Where a write violates several rules at once, the error returned now follows the documented order (a name error is reported before a legal-hold error). No new error codes, no claim changes.
- **Core, uploads (behaviour change):** `upload()`, `putContent()`, `presign()` and the chunk preflight now judge a write by the documented order before they do anything expensive or stateful. For a request that violates several rules at once the error returned changes, and a refused write now costs less:
  - upload: the virus/DLP scan runs only after the scope, system-path, leaf-name, `show_hidden`, collision (`reject`), `owner_only` and legal-hold checks and the quota; a refused upload is no longer sent to ClamAV/DLP. Its parent folders are indexed only after the file is written, so a refused upload leaves no folder-index entry. (An upload that is refused by `owner_only`, legal hold or `reject` is now refused before the duplicate check, so with `dedupe_uploads` on it no longer answers `duplicate: true` in those cases.)
  - upload with `auto_optimize`: the renamed file (`.jpg` to `.webp` is one byte longer) is judged by the name character/length rules, leaf and `show_hidden` too, not only by `allowed_ext` and the dangerous-extension rule (`400 name_too_long` instead of a raw filesystem error). The collision-renamed key (`name (1).ext`) goes through the same rules.
  - presign PUT/POST: the quota check counts the new file (`max_files`) and no longer depends on `max_storage_mb` being set, so a tenant limited only by `max_files` can no longer exceed it through presign; it runs after the collision, owner and hold checks (`413 too_many_files` / `413 quota_exceeded`).
  - S3 chunk upload: with `upload_collision: overwrite`, replacing an existing file while the Versioning module is active is refused with the new `409 chunk_overwrite_versioned` (the same rule presign already had; the snapshot cannot be taken for bytes that bypass the server). The tus resumable upload is not affected (its finish step snapshots). `/chunk/complete` now also indexes the parent folders like every other write.
  New error code `chunk_overwrite_versioned` (translated in all 16 languages). No claim changes.
- **Core, relocations and edits (behaviour change):** `move()`, `copy()`, `crossCopy()`, `crossMove()`, `cropImage()` and `applyWatermark()` follow the same documented order. Where a request violates several rules at once, the error returned can change:
  - `move`/`copy`/`crossCopy`/`crossMove` now apply the name character/length rule to the destination, as rename, upload, mkdir and extract already did: a destination with `<>:"|?*`, a control character or more than 240 bytes is refused with `400 name_invalid` / `400 name_too_long` instead of being written (or dying with a raw filesystem error). A move/copy that keeps the file's (or folder's) own name only gets the length rule, so a file written out-of-band under a legacy name (`a:b.txt`) can still be relocated, as a restore also allows.
  - `copy()` checks the extension rule before "target exists", like `crossCopy`/`crossMove` (copying `a.txt` onto an existing `taken.png` answers `ext_changed`, not `name_exists`).
  - `move()` refuses a tenant's own root with `403 root_forbidden`, like `rename()` (it used to fail incidentally with `move_into_self`).
  - `cropImage()` and `applyWatermark()` judge the destination ("save as" extension, name, existing target; legal hold for an in-place crop) before reading and decoding the image. An in-place watermark burn now writes its `_fluxfiles/originals/` backup only after the quota and the virus/DLP scan passed, so a refused burn leaves no orphan backup.
  - Editing an existing file with a dangerous extension (`x.php`) through `PUT /content` stays allowed, but is now documented and enforced as an explicit opt-in: it needs `allow_code_edit` (default off), which was already required. No new claim, no new error code.
- **Core, internal (module contract, step 4a):** nine capability interfaces in `api/Module/` (`ShareProvider`, `IntakeProvider`, `VersioningProvider`, `WebhookDispatcher`, `AiVisionProvider`, `OcrProvider`, `VirusScanner`, `BackupProvider`, `C2paProvider`) and `Http/Handlers/ModuleDispatch`: the share, intake, versioning, webhooks test, AI vision, OCR, virus scan, backup and C2PA routes call a module that implements its interface with a request-scoped `ModuleHost`, still call an unchanged level-1 module by name, and answer `501 module_update_required` for an installed module that has neither (was a fatal). The three-layer gate and the API-level check run first, unchanged. Level-2 route methods are named `<name>WithHost` (permanent for API level 2) so a module can keep its level-1 method as a wrapper; the interfaces are frozen once released (new core calls get new small interfaces). A module is called through an interface only when it declares level 2. The Laravel and WordPress adapters stay level-1-only until the adapter step, so modules must keep their level-1 wrappers until then. Pinned by `test-module-dispatch.php`, which checks all 16 routes at both levels.
- **Core, internal (module contract, step 4b-1):** five more capability interfaces in `api/Module/` (`AuditExportProvider`, `LegalHoldProvider`, `SsoProvider`, plus `RetentionProvider` and `FixityProvider`, the level-2 twins of `RetentionProviderInterface` / `FixityProviderInterface`): the audit export and purge, legal-hold place/release/list, retention sweep and fixity check routes call a level-2 module with a request-scoped `ModuleHost`, still call a level-1 module by name (retention and fixity still require the released interface, and fixity still refuses `rebaseline` from a module that predates it), and answer `501 module_update_required` for an installed module with neither. The released `RetentionProviderInterface` / `FixityProviderInterface` are left byte for byte as they are: giving them the `$dryRun` default and the `$rebaseline` argument in place would be a compile-time fatal for every installed module, so level 2 carries the corrected signatures in the new interfaces (`runRetentionWithHost`, `runFixityCheckWithHost`). The three SSO routes (pre-auth, no host) keep their order (`FLUXFILES_SSO_ENABLED`, rate limit, layers 1+2, module) and now answer `501 module_update_required` instead of a 500 `server_error` (the undefined-method `Error`, caught by the generic handler) when the installed `sso` module lacks a method. New `ModuleHost::auditEntries()` gives the export module the rows `GET /api/fm/audit/export` read. Pinned by `test-module-dispatch-4b.php`. The DLP interface and the `FileManagerFactory` hooks followed in 4b-2.
- **Core, internal (module contract, step 4b-2, fail-closed fix):** the by-name `$virus->scanPath()` / `$dlp->scanPath()` calls in `FileManagerFactory`'s scanner callbacks now check the module can scan first. An installed, licensed, claim-on `virus` / `dlp` module that cannot (a class too old or too new for the call) REFUSES the write with `501 module_update_required`; before, it was an undefined-method `Error` (also a refusal, but a 500). A scan is never skipped, and `/chunk/*` and presigned PUT/POST still answer `409 virus_unscannable` while the claim is on. New interface `DlpScanner` (`scanPath`, no host, shared by both levels like `VirusScanner`). The versioning hooks (keep, purge, move) and webhook delivery go through two NEW small interfaces, `VersionHooks` (`keepWithHost`, `purgeWithHost`, `moveWithHost`; `move` is required, the `method_exists` probe is gone for a level-2 module) and `WebhookEvents` (`dispatchWithHost`), detected with their own `instanceof` plus API level 2; the released `VersioningProvider` / `WebhookDispatcher` gain nothing. A level-2 hook receives a `ModuleHost` built on first use for the request (the same `FileManager`, `DiskManager`, `Claims` and metadata repository as level 1) and runs at the same point relative to the write. A level-1 module keeps its by-name hooks unchanged (keep/purge/move/dispatch with their old arguments); `FileManagerFactory::webhookDispatcher()` takes optional trailing `FileManager` / `DiskManager` / metadata arguments (core's `index.php` passes them; the Laravel and WordPress adapters still dispatch by name until step 5). A webhook module that throws is now logged and swallowed at both levels (it used to turn a successful write into a 500 with a doubled JSON body), a level-2-only webhook module reached by an adapter warns once an hour, a level-1 scanner whose `scanPath` needs more arguments than core passes answers `501 module_update_required`, and a level-1 versioning module without `keep()`/`purge()` logs once an hour. Pinned by `test-module-hooks.php` (every malformed scan verdict refuses the write) and `test-webhook-events-http.php`. What remains of the contract: the adapters' dual path (step 5), the module releases and the removal of level 1 in 2.0.
- **Core, internal:** the quota, virus/DLP scan and version-snapshot helpers moved from `FileManager` into `Files\WriteGuard` unchanged; `FileManager` keeps private forwarders.
- **Core, internal (claim registry, step 4; no behaviour change):** `Claims::fromJwtPayload()` now decodes through the `ClaimRegistry` table (each present claim is looked up by name and run through its row's sanitizer; the cross-claim rules R1-R3 stay as code), `Claims::isAllowed()` answers for every boolean `allow_*` row (adds `allow_url_import`, `allow_presign_put`, `allow_chunk_upload`; unknown names stay denied), and `ModuleRegistry::unavailableFor()` / `LicenseStatus` read the module gates from the table (`ModuleRegistry::UI_CLAIMS` is gone; `LicenseStatus::MODULE_CLAIMS` stays through 1.x, `@deprecated`, and a test keeps it equal to the derived map). New `Claims::value(string $name)` reads a decoded claim by its raw JWT name. `tests/unit/test-claims-golden.php` (frozen pre-registry decoder, random payloads in three key orders, `isAllowed()` and `value()`) pins the result.
- **Core, internal:** the write bookkeeping (metadata/index sidecars, the index batch and bulk windows, version-history moves/purges, cached variants, kept pre-watermark originals, `recordModuleWrite`) moved from `FileManager` into `Files\MetaSync` unchanged (no behaviour change); `FileManager` keeps private forwarders and the public `withIndexBatch()`.
- **Core, internal:** the URL-building code (clean-original/stream/presigned GET URLs, the permanent embed URL, the on-demand `/img` endpoint and srcset, cached variants) moved from `FileManager` into `Files\MediaUrl` unchanged (no behaviour change); `FileManager` keeps private forwarders and the public static `presignContentType()`.
- **Core, internal:** the folder listing (`list()` with paging, sort, type filter and the S3 shortcuts, plus `findDuplicates()` and the `visibleFiles()` walk) moved from `FileManager` into `Files\Listing` unchanged (no behaviour change); `FileManager` keeps the public methods and the `LIST_SORTS`/`LIST_TYPES` constants.
- **Core, internal:** delete, trash, restore, the trash listing, purge, empty-trash and `removeKeys()` moved from `FileManager` into `Files\Trash` unchanged (no behaviour change); `FileManager` keeps the public methods and the `ModuleHost` seam.
- **Core, internal:** `rename()`, `move()`, `copy()`, `crossCopy()`, `crossMove()`, `mkdir()` and the directory-tree relocation Trash shares moved from `FileManager` into `Files\Transfer` unchanged (no behaviour change); `FileManager` keeps the public methods, and Trash now calls Transfer directly instead of a closure back into the facade.
- **Core, internal:** `zipManifest()`, `streamZip()` and `extractZip()` (with the zip-slip/bomb guards and the per-entry extract registration) moved from `FileManager` into `Files\Zip` unchanged (no behaviour change); `FileManager` keeps the three public methods, and the private forwarders nobody called any more (`safeRel`, `bulk*`, `isHiddenForToken`) are gone.
- **Core, internal:** `upload()`, `putContent()`, `presign()` (with its PUT/POST helpers), the chunk preflight `validateChunkUpload()` / `chunkInitMetadata()` and the module write primitives (`writeScopedFile()`, `writeScopedStream()`, `attachDerivedFile()`, `attachCopiedFile()`) moved from `FileManager` into `Files\Uploads` unchanged (no behaviour change); `FileManager` keeps every public method with the same signature, and the private forwarders nobody called any more (`uniqueName`, `existingSize`, `assertWriteFits`, `quotaCheck`, `keepVersion`, the scan and name-rule helpers, …) are gone.
- **Core, internal:** `cropImage()`, `applyWatermark()` / `removeWatermark()`, `aiTag()`, `getContent()`, `getMode()` / `setMode()` and `scanForViruses()` moved from `FileManager` into `Files\Edit` unchanged (no behaviour change); `FileManager` keeps every public method with the same signature, and the private forwarders nobody called any more (`copyMetadata`, the watermark-backup, URL and ownership helpers, …) are gone.
- **Core, internal:** the temporary private forwarders are gone: `FileManager` is now a thin public-API delegator (every public method, `wiring()`, `$claims` and the public constants are unchanged) that builds its services lazily, and the services call each other and `AccessPolicy` / `NamePolicy` / `MetaSync` / `MediaUrl` directly instead of through per-class forwarding methods (188 removed). `fileMeta()` moved into `Files\Listing` and `s3TypeHeaders()` into `Files\MediaUrl` (the facade methods delegate); `STRIP_EXIF_MAX` has one owner (`Files\Uploads`). No behaviour change.
- **Core, internal:** `FluxFiles\ClaimRegistry` (`api/ClaimRegistry.php`) lists every JWT claim `Claims` decodes in one table (property, type, absent-claim default, sanitizer id, owning paid module, whether the UI reads it), step 3 of `docs/design/CLAIM-REGISTRY-DESIGN.md`. Nothing reads it yet, so decoding is unchanged: a frozen copy of the old decoder (`tests/fixtures/LegacyClaimsDecoder.php`) and a golden test (every claim at absent/odd/hostile values, the cross-claim rules, 2 000 seeded random payloads) pin `Claims::fromJwtPayload()` byte for byte, and new tests keep the table equal to `Claims`' properties, `ModuleRegistry`/`LicenseStatus`'s module lists and `assets/fm.js`'s token reads. `test-config-doc.php` now also fails on a CONFIG.md claim row that no longer exists. Two stale docblocks fixed (`pro_hints` is opt-in, `allow_optimize` is free). No claim, route or behaviour change.
- **Core, internal:** `ModuleHost` now calls the `Files\*` services (AccessPolicy, Uploads, Listing, Trash, MetaSync) directly through `@internal` accessors on `FileManager` instead of going through the facade methods, so the facade can shrink without touching a paid module. The module-facing contract (method names, signatures, `API`/`API_MIN`, same-`Claims` check, guard order) is unchanged, and `FileManager` keeps all its public methods. `test-module-host.php` pins the signatures and fails if a method stops reaching its owning service.
- **Core, tests:** `tests/unit/test-upload-guards.php` pins the `Files\Uploads` guards that no test used to cover (owner_only and legal hold on an overwrite reached through the auto-optimize rename, the `presign()` permission/system-path/hold/TTL checks, the chunk preflight, the module stream-write virus/DLP scan, the `strip_exif` / `auto_optimize` size caps, and the cleanup of a failed new upload); the two dead private forwarders `FileManager::existingSize()` / `assertWriteFits()` were removed.

## [1.0.84] — 2026-12-11

> Released: `core-v1.13.0`, `wordpress-v1.3.13` (bundles core 1.13.0).

### Changed
- WordPress: the plugin bundles core 1.13.0 (composer floor `^1.13.0`).
- **Upgrade note (Composer standalone):** if you installed core with `composer require fluxfiles/fluxfiles` and kept the default storage, your files lived inside `vendor/` and a version change replaced them. This release refuses to start in that layout until `FLUXFILES_STORAGE_PATH` and `FLUXFILES_LOCAL_ROOT` point outside `vendor/` (see the GUIDE). Move your data out **before** you update, and keep a backup.

### Fixed
- **Core, Composer install: uploads no longer live inside `vendor/`.** With `composer require fluxfiles/fluxfiles`, the default `local` disk root and the runtime state (`_fluxfiles/` index, trash, metadata, audit log) resolved to `vendor/fluxfiles/fluxfiles/storage/`, which the next `composer update` replaced, deleting every file. When core runs from Composer's `vendor/` and `FLUXFILES_STORAGE_PATH` or the root of a `local` disk resolves inside it, `fluxfiles serve` and `fluxfiles doctor` now refuse to start and print what to set, and the API answers `500 storage_inside_vendor` (translated, no path in the response; the detail goes to the server log). A git clone, the release zip, Docker, Laravel and WordPress are not affected. Move existing files out of `vendor/fluxfiles/fluxfiles/storage/uploads` (including `_fluxfiles/`) and set both variables outside `vendor/`; the GUIDE quick start and the core README now do this.
- **Core, `fluxfiles doctor` (behaviour change):** it now exits 1 with the same message when core sits in Composer's `vendor/` and the storage path or a local root is still inside it (default env), before it checks any disk.
- **Core, `router.php` (`fluxfiles serve` / `php -S`):** file URLs are served from the configured `FLUXFILES_LOCAL_ROOT` at `FLUXFILES_LOCAL_URL` instead of always from the package's `storage/uploads`, so a root outside the package no longer answers `403` for every file and thumbnail. Same rules as before: the resolved file must stay inside the root, `_fluxfiles/` is denied at any depth (also through a symlink), nothing is executed, and the `nosniff`/`CSP: sandbox` headers are sent. A disk with `FLUXFILES_LOCAL_PRIVATE=true` is no longer served statically at all (its files go through `/api/fm/stream`), and a local URL cannot shadow `/api`, `/public`, `/assets` or `/tests`. Files under a served root follow the asset-tree rules: no dot-prefixed path segment and no script extension (`php`, `phtml`, `phar`, `inc`, `sh`, ...), and a root that is or contains the runtime-state dir is not served at all.
- **WordPress, DB backend:** the plugin now runs core's own DB metadata handler, so its behaviour matches core and Laravel:
  - a failed database statement is reported instead of being silently lost, and a folder rename that fails halfway is rolled back instead of half-committed;
  - search and folder search leave out `FLUXFILES_HIDDEN_NAMES` entries;
  - sizes and dimensions come back as numbers;
  - a directory imported without a creation time keeps it empty instead of storing 0;
  - audit entries imported without a content hash are all kept.
- **Core, metadata field types:** `PUT /api/fm/metadata` stored whatever JSON type it was sent, so `"tags": ["a","b"]` was kept as an array and every later search on that disk failed with "Array to string conversion": a PHP warning in the response on Docker and Composer installs, a `500` on Laravel, a `400` on WordPress. `title`, `alt_text`, `caption` and `tags` must now be text or null; `tags` may also be a list of strings, stored joined with `", "` as the UI writes it. Anything else (a number, a bool, an object, a list holding a non-string) is `422 invalid_metadata`; before this fix such a `PUT` returned `200` and stored the value (new i18n key in all 16 languages). The same check runs in the Laravel and WordPress proxies and on each row of `POST /api/fm/metadata/import` (a batch with only type errors answers `invalid_metadata`; otherwise `metadata_import_rejected`, now worded "out of scope or invalid"). Search, `GET /metadata` and listings on the JSON and DB backends read a bad value stored before this fix as text instead of warning, and both backends store any other caller's non-string value as text.
- **Docker production image:** PHP errors are no longer printed into HTTP responses. The image had no production error settings, so `display_errors` was `STDOUT` and any warning reached the client with absolute server paths. `docker/php.ini` now sets `display_errors=Off`, `display_startup_errors=Off`, `log_errors=On` (php-fpm sends worker output to the container log) and `expose_php=Off`. The test image (`docker/Dockerfile`) is unchanged.

### Internal
- **Core, ModuleHost** (`docs/design/MODULE-CONTRACT-DESIGN.md` §2, §4): `FluxFiles\ModuleHost::for($fm, $claims, $disks, $meta, $audit, $mailer, $streamSecret)` is the request-scoped object paid modules will get instead of `FileManager`, `DiskManager`, `Claims` and the metadata repository. Its methods are thin delegates to today's owners (paths, storage, module writes, metadata, `retentionRules()`, audit, licence, mailer, stream secret), and it carries the values modules used to copy (`INTERNAL_WRITE`, `DANGEROUS_EXTENSIONS`, `AUDIT_MAX_LIST`). `forPublic($owner)` gives a recipient request (an Intake drop) a file manager from the new `FileManagerFactory::wireForPublic()`, with quota, stream secret, version hooks and the fail-closed virus/DLP scanners wired exactly like `wire()`, which now shares that code; its audit lines name the owner as the actor. `ModuleHost::for()` refuses a `FileManager` the factory did not wire. `FileManagerFactory` resolves versioning and webhooks through `ModuleRegistry::classFor()` instead of naming their classes, so `ModuleRegistry::register()` holds there too; the gating is unchanged. No module uses it yet. `test-module-host.php` checks each delegate and constant and pins the design's list of module-facing statics.
- **Release automation:** `scripts/push-tags.sh` pushes release tags only when every publish workflow would accept them (at most 3 per push, on origin/master, Tests green, version files agree with the tag, one CHANGELOG entry whose `> Released:` line names it). The new `github-release.yml` writes the GitHub Release for `core-v*` and `laravel-v*` tags from that CHANGELOG entry and marks the highest core tag Latest. The new `wordpress-checks.yml` runs WordPress.org Plugin Check (default and experimental checks, plus the PrefixAllGlobals sniff, proven live by a sentinel plugin that must fail) and a WP_DEBUG activation and upgrade test on MySQL 5.6, MariaDB 10.1 and MySQL 8 in a real WordPress; `wordpress-release.yml` runs Plugin Check on the release zip before publishing it.
- **One SQL handler, stage 3 (WordPress):** `FluxFilesDbMetadataHandler` is core's handler on `FluxFilesWpdbExecutor` (one small class, every value through `$wpdb->prepare()`), replacing 1054 lines of hand-kept SQL. `check-wp-dist.php` refuses any PDO name in the zip. The shared contract suite runs in the WordPress MySQL test (on the real `FluxFilesDbSchema`) and inside a real WordPress (`tests/real-wp/db-contract.sh`, CI on MySQL 8). The plugin requires core ^1.11.0.
- **Route manifest, stage 3 (WordPress):** the plugin's core routes are generated from the manifest (`scripts/gen-wp-routes.php` → `includes/FluxFilesRoutes.generated.php`), still one literal `register_rest_route` call with a literal `permission_callback` per route, as WordPress.org review requires. The smoke test fails when the file is stale or a served route has no handler. The registered REST routes are unchanged (same 86 endpoints, callbacks and permission callbacks); Plugin Check 0 errors / 0 warnings.

## [1.0.83] — 2026-12-11

> Released: `core-v1.12.0`.

Groundwork for 2.0. Paid modules get a module API level, so a version mismatch between a module and core is refused with a clear error. The metadata backends expose narrow capability interfaces, and the reserved-path rule has one home. The DB backend's folder index now treats `_fluxfiles/` spellings case-insensitively, like the JSON backend.

### Added
- **Core, module API level** (`docs/design/MODULE-CONTRACT-DESIGN.md` §1): core now states which module API levels it runs (`ModuleHost::API` = 2, still accepting level 1 until 2.0). A paid module can declare the level it was built for (`VersionedModuleInterface::coreApi()`). The module gate refuses a mismatch with a clear error instead of failing inside a request: `501 module_update_required` when the module is too old, and the new `501 core_update_required` when it needs a newer core. `fluxfiles about`, `fluxfiles license status` and the operator licence panel show each module's level and name the step to take.

### Fixed
- **Core, reserved paths:** the DB backend's folder index used its own case-sensitive copy of the `_fluxfiles/` / `_variants/` rule, so it accepted spellings such as `_FLUXFILES/…`, `_fluxfiles./…` and `_FLUXF~1/…`, which a case-insensitive filesystem resolves to the internal directory. Writes to these paths were already refused. The index now uses the same case-insensitive rule as the JSON backend. The folder listing and the JSON `dirs.json` reader use that rule too, so a planted case-variant `_FLUXFILES` folder is hidden like the real one.

### Internal
- **Core, metadata capabilities** (`docs/design/METADATA-CAPABILITIES-DESIGN.md`): `copyIndexEntry()`, `s3WriteMetadata()` and `readAuditWindow()` are now part of `MetadataRepositoryInterface`, which removes their `method_exists()` probes. The abilities only the JSON backend has are now the interfaces `FluxFiles\Metadata\{IndexBatching, TrashPreflight, IndexOwnerLookup, IndexSizeReport, OwnerInObjectHeaders}`, replacing six `instanceof StorageMetadataHandler` checks. Behaviour is unchanged. A grep guard in `test-metadata-capabilities.php` keeps both patterns out of `api/`.
- **Core, `ReservedPaths`:** the reserved-path rule (`isReservedKey`, `isReserved`, `isGuardKey`) moved out of `FileManager` into `FluxFiles\ReservedPaths`, its single home. `FileManager::isReservedKey()`, `isReservedSystemPath()` and `isGuardKey()` stay as deprecated delegates for modules built against an older core. A guard in `test-reserved-path.php` requires every `isReserved*`/`isInternal*`/`isSystem*` helper under `api/` to go through it.

## [1.0.82] — 2026-12-11

> Released: `laravel-v1.2.0`.

The Laravel adapter now runs core's own DB metadata handler and registers its routes from core's route manifest. It needs core 1.11.0. The DB backend's search behaves as on core, and a migration bug on prefixed connections and MariaDB is fixed (run `php artisan migrate`).

### Fixed
- **Laravel, DB backend:** the `2026_09_01` migration failed on a connection with a table prefix (its raw index and collation statements ignored the prefix). On the `mariadb` driver it skipped the case-sensitive collation and the index on `path`, and on MySQL it made `path` nullable. It is fixed for new installs, and the new migration `2026_12_11_000000_repair_fluxfiles_path_columns` repairs existing MySQL/MariaDB installs (run `php artisan migrate`).
- **Laravel, DB backend:** the Laravel handler now behaves like core's. Search and folder search leave out `FLUXFILES_HIDDEN_NAMES` entries (and file search the disk's guard files), as everywhere else; the first write of a row no longer fails with a duplicate-key error when two requests race; large audit imports no longer hit the database's bind-parameter limit.

### Changed
- **Laravel requires `fluxfiles/fluxfiles` ^1.11.0.**

### Internal
- **One SQL handler, stage 2 (Laravel):** `LaravelDbMetadataHandler` is core's handler on a `LaravelSqlExecutor` (26 lines instead of 813). The shared contract suite runs on the package's own migrations on SQLite (plain and prefixed), MySQL and PostgreSQL.
- **Route manifest, stage 3 (Laravel):** the adapter registers its core routes from the manifest (`FluxFiles\Laravel\Http\RouteTable`: the manifest says which routes Laravel serves and their auth posture, `RouteTable::HANDLERS` names the controller method). A new core route given to Laravel without a method fails the smoke test. `php artisan route:list` is unchanged (same 98 routes, actions and middleware), and `route:cache` still works. The old path-only parity test is removed.

## [1.0.81] — 2026-12-11

> Released: `core-v1.11.0`.

Groundwork for 2.0: the standalone router serves every route from handler classes chosen by the route manifest, and the DB metadata handler runs its SQL through an executor, so the Laravel and WordPress adapters can share it. One fix for the DB backend on PostgreSQL. No API or behaviour change otherwise.

### Fixed
- **Audit chain on PostgreSQL:** with the DB backend on PostgreSQL, the first audit entry of every disk failed to verify, because the `CHAR(64)` column pads its empty `prev_hash` to 64 spaces. Hashes are now trimmed on read.

### Internal
- **One SQL handler, WordPress groundwork:** `Db\BinaryCompareDialect` lets a dialect ask `PrefixMatch` for explicit byte comparisons, and `Connection::executor()` keeps `DbMetadataHandler` free of PDO class names, so the WordPress plugin can ship it.
- **One SQL handler, stage 1** (`docs/design/ONE-SQL-HANDLER-DESIGN.md`): `Db\DbMetadataHandler` runs its SQL through a `Db\SqlExecutor` (`PdoExecutor` on core) instead of PDO directly, ready for the Laravel and WordPress executors. A host-neutral contract suite (`tests/support/db-metadata-contract.php`) runs on SQLite, MySQL and PostgreSQL. No behaviour change.
- **Route manifest, stage 3 (core, part 1):** the standalone router serves the file and trash routes (15) from handler classes in `api/Http/Handlers/`, looked up by the route's manifest op; the other routes still use `index.php`'s branches until their area moves. JSON body parsing has one implementation (`Http\Handlers\Input`). The WordPress plugin does not ship these handlers. No behaviour change.
- **Route manifest, stage 3 (core, part 2):** metadata (`/meta`, `/metadata` GET/PUT/DELETE, export, import), editing (presign, crop, watermark and its removal, AI tags) and file tools (content read/save, zip, extract, chmod, search, folder search, optimize) move to `MetadataHandlers`, `EditHandlers` and `ToolHandlers`, with the helper functions only they used. `index.php`: 1939 → 1520 lines. No behaviour change.
- **Route manifest, stage 3 (core, part 3):** every remaining bearer route moves to `Http\Handlers` (licence, share/intake operator side, paid-module tools and connection tests, usage, audit/compliance/retention/legal hold/disk doctor, chunk uploads). `routeRequest()` is now the chunk scan guard, one Registry lookup and the 404; `index.php`: 1520 → about 1000 lines. The fail-closed refusal of `/chunk/*` while virus or DLP scanning is on moves to `ChunkHandlers::refuseUnscannable()`, still checked before any chunk route is looked up and again in each chunk handler; CI checks both. No behaviour change.

## [1.0.80] — 2026-12-11

> Released: `laravel-v1.1.9`.

### Changed
- Laravel: requires core `^1.10.0`. The licence panel route (`GET /api/fm/license/status`) no longer needs the temporary `501 module_update_required` answer for an older core, so that check is removed.

## [1.0.79] — 2026-12-11

> Released: `core-v1.10.0`.

Paid-module activation in one step. Buyers paste the key once with `fluxfiles activate`; modules install outside `vendor/`, so a redeploy no longer removes them; and operators see what each module still needs in a new licence panel.

### Added
- **Operator licence panel** in the usage dashboard, from the new route `GET /api/fm/license/status` (`LicenseStatus::build()`, design §3).
  - For each paid module it shows the one step still missing: no licence key (`fluxfiles activate`), not in the plan, not installed (`fluxfiles update <module>`), or off in this token (the claim to add). Otherwise it shows "Ready".
  - It also warns when modules would install into `vendor/` or `ext-sodium` is missing.
  - Only the `audit` permission with an unscoped token gets an answer (`403 forbidden` otherwise), so a tenant or an embedded end user never sees it.
  - Laravel proxies the route; WordPress does not register it (the Pro add-on has its own licence screen).
  - `fluxfiles license status --json` adds `module_status`, and the text output lists the modules still to install.
  - Translated in all 16 locales. The missing `license.edition.studio` label is added too.
- Core CLI: **`fluxfiles activate`**, one step from a pasted key to installed modules (design: `docs/design/ACTIVATION-UX-DESIGN.md` §2).
  - It reads the key from stdin: a prompt on a terminal, or `< key.txt`. A key given as an argument is refused, because it would land in the shell history.
  - It verifies the key offline. A key that does not verify, a free edition and a subscription past its grace window are refused. A perpetual key past its term is accepted with a warning.
  - It stores the key as the **activated key** in the licence file (`"anchor": "self"`) in the data directory. No `.env` edit and no restart are needed.
  - It installs every module the licence includes (`update --all`) and prints the token step for PHP, Laravel, Node and Python.
  - `--no-install` stores the key only.
- An activated key is used only when `FLUXFILES_LICENSE_KEY` is empty; a set env key always wins, and `activate` warns when they differ.
- `license refresh` and the opt-in auto refresh work from an activated key.
- `license status` and `about` report `Source: activated`. `update` and `install` accept the activated key, and without any key they point at `fluxfiles activate`.

### Changed
- The licence key file's default directory follows the data directory (`FLUXFILES_STORAGE_PATH`, else `<project>/storage/fluxfiles` for a Composer project with `storage/`, else core's `storage/`). For a Composer project with `storage/`, a key refreshed before this release lived in `vendor/` and is no longer read; the env key is used until the next refresh, as with any lost overlay.
- Core: paid modules install into a **data directory outside `vendor/`**, so `composer install` and a new Docker image no longer remove them (they used to answer `501 module_not_installed` after a redeploy). The data directory is chosen by `DataDir`, the first that applies:
  - `FLUXFILES_STORAGE_PATH`;
  - `<project>/storage/fluxfiles` for a Composer project with a `storage/` directory, such as Laravel;
  - core's own `storage/` for Docker, a git clone or a release zip. On Docker this is the volume the guide already mounts.

  Modules go to `<data dir>/modules/<module>`. `FLUXFILES_MODULES_PATH` still wins. Modules installed in `vendor/fluxfiles/` by earlier releases are still found, after the new location, so nothing breaks. A Composer project with neither a `storage/` directory nor the variable keeps the vendor location, and the CLI says what to set. The Laravel provider also searches `<fluxfiles.storage_path>/modules`. Design: `docs/design/ACTIVATION-UX-DESIGN.md` §1.

### Security
- Docker build context: `.dockerignore` now excludes `storage/license/` (a refreshed licence key) and `storage/modules/` (paid module code). Before, a dev checkout that had run `fluxfiles license refresh` would copy its key into an image built with `docker/Dockerfile` (`COPY . .`). `.gitignore` excludes `packages/core/storage/modules/` too, and `test-dockerignore-private.php` requires both entries.

### Internal
- **Route manifest, stage 1** (`FluxFiles\Http\RouteManifest`, design `docs/design/ROUTE-MANIFEST-DESIGN.md`): one table of all 96 `/api/fm` routes with their auth, dedicated rate bucket, audit action, paid module and the hosts that serve them. Nothing reads it at runtime yet; CI checks it against core's router, `AuditPolicy`, the rate-limit buckets and both adapters (method + path), so a route can no longer drift between hosts unnoticed.
- **Route manifest, stage 2:** the audit action of a write now comes from the manifest by exact path (`AuditPolicy::resolveAction()`; the substring table is a deprecated fallback for non-route URIs), and core picks the dedicated rate bucket from it. Both adapter smoke tests check that each bucketed route's handler applies that bucket and nothing else does. No behaviour change.

## [1.0.78] — 2026-12-11

> Released: `core-v1.9.7`. WordPress 1.3.12 bundles it.

### Fixed
- Core: `HiddenNames.php` (new in 1.9.6) read `FLUXFILES_HIDDEN_NAMES` from `$_ENV` without the note every other core file carries, so WordPress Plugin Check reported an `InputNotSanitized` warning on the plugin zip. The value is operator configuration, not user input. `scripts/check-wp-dist.php` now fails a zip whose PHP reads `$_ENV` without that note.

## [1.0.77] — 2026-12-11

> Released: `laravel-v1.1.8` and `wordpress-v1.3.12` (bundles core 1.9.7, see [1.0.78]). Both require core `^1.9.6`.

### Security
- Laravel and WordPress, `db` storage backend: BYOB rows are keyed by storage location, as in core 1.9.6 (`storageKeyedRows()`); two tokens that give one disk name to different buckets no longer share metadata, the index, trash, holds or audit. The shared scenario `core/tests/support/byob-isolation.php` runs against core (SQLite), Laravel (SQLite) and WordPress (MySQL).
- Laravel and WordPress: rate-limit buckets use core's per-tenant key (`RateLimiterFactory::keyFor()`), so two tenants that both have user "1" no longer share a budget. WordPress reads `FLUXFILES_RATE_LIMIT_READ` / `_WRITE` and the `fluxfiles_rate_limit_read` / `_write` filters (it had 60 / 10 hard-coded).
- WordPress: `wp_cap` (which lets a deleted or demoted user's token be refused at once) is put back after the `fluxfiles_token_overrides` filter, so a filter that assigns `claims` cannot drop or lower it.

### Fixed
- Laravel and WordPress: a non-API error in a handler (a Flysystem path error, a `TypeError`, anything else) is answered with core's envelope through `ApiErrorMapper` (400 `name_invalid` / `invalid_param`, else 500 `server_error`; Laravel keeps `serverError()` reporting). Before, only `ApiException` was caught: the rest became a framework error page (Laravel) or a fatal error (WordPress).
- Laravel and WordPress: an upload without a file answers `no_file`, so the UI shows a translated message.

### Changed
- Laravel's core floor is `^1.9.6` (was `^1.6.1`); the fallbacks for older cores are removed (`assertCanReadScopedPath`, `setMetadata`, `unavailableFor`, the retention/fixity/verify fallbacks, `NotifyEndpoint`, `AboutInfo`, `sealWebhookSecret`). WordPress bundles core 1.9.6 and drops the same guards.

## [1.0.76] — 2026-12-11

> Released: `core-v1.9.6`. The WordPress plugin and the Laravel adapter adopt the database fix and the shared helpers in their next releases.

### Security
- Core: `/search`, `/search/folders` and `/duplicates` clamp `?limit=` to 1–200 (default 50). Before, the search routes passed it through unclamped, and the DB backend's query row cap is the limit × 20, so one request could make the database read an unbounded number of rows.
- Core, `db` storage backend (`FLUXFILES_STORAGE_BACKEND=db`, opt-in): rows of a BYOB disk were keyed by the disk name alone. Two tokens that gave the same name to different buckets shared file metadata (titles, alt text, tags, owner), the search and folder index, trash, legal holds and the audit log, so one tenant could find another's file names and a hold in one bucket blocked the same path in the other. File bytes were never exposed. A BYOB disk's rows are now keyed by its storage location (`byob:` + a hash of driver, bucket, endpoint, region, prefix, root, host, port, path style and username; never a credential), so the same bucket shares rows under any name and different buckets never do. Operator disks keep their names, so existing rows are unchanged. Rows a BYOB disk wrote before this release stay under its bare name and are no longer read; re-index those buckets if you need their metadata. A BYOB disk name starting with `byob:` is refused (`403 byob_disk_name_reserved`). The JSON backend (the default) stores metadata inside each bucket and was never affected. The WordPress and Laravel database handlers get the same fix in their next releases.

### Fixed
- UI: downloading a zip or an audit export after the session token expired failed with an error, while every other action refreshed the token quietly. Both now go through the same refresh as the rest of the UI (`apiRaw()`).
- UI: a proxy's HTML error page (a 502, 504 or 413 from nginx or a load balancer) showed the browser's parser message, "Unexpected token '<'". It now shows a readable message with the HTTP status (`error.bad_response`, 16 locales).
- UI: on a licensed server that serves the standalone UI unframed with `pro_hints` on, one failed licence request showed locked "Pro" teasers for the rest of the session. A failed request now advertises nothing.
- UI: the toast is a polite live region, so screen readers announce it. The decoded token is computed once per token instead of on every render.
- JS SDK: `FM_CONFIG`, which carries the token, is never posted without a known target origin (the `'*'` fallback is removed). `disks` defaults to the chosen `disk`, as in the React and Vue wrappers; it was `['local']`.
- UI: uploading more files than the write limit allows per minute (10 by default) no longer fails the rest of the batch. The upload waits for the time in `Retry-After`, shows a countdown and carries on; multipart and resumable uploads repeat only the refused request. A batch now keeps its destination folder if you browse elsewhere while it runs.

### Added
- Core: `FLUXFILES_HIDDEN_NAMES` hides chosen file and folder names (such as `_thumbs` left by another file manager) from listings, search and the usage folders, and refuses creating them. Unset keeps today's behaviour. It is not access control.
- Core: `FLUXFILES_LOCAL_ROOT` and the new `FLUXFILES_LOCAL_URL` set the `local` disk's folder and public URL in the package's `config/disks.php`. Unset or empty keeps `storage/uploads` and `/storage/uploads`. Before, `FLUXFILES_LOCAL_ROOT` moved only the demo-mode purge, not the disk itself.

### Changed
- Core: three helpers shared with the Laravel and WordPress proxies, which adopt them in their next releases:
  - `ApiErrorMapper::fromThrowable()`: one mapping from an error to the JSON envelope (ApiException; Flysystem path errors → 400 `name_invalid`; `TypeError` → 400 `invalid_param`; anything else → a logged 500 `server_error`);
  - `RateLimiterFactory::keyFor()`: the per-tenant rate-limit key (sub plus a hash of the prefix);
  - `QueryLimit::clamp()`.

  Core's router uses all three. Its behaviour is unchanged apart from the limit clamp.

## [1.0.75] — 2026-12-09

> Released: `core-v1.9.5`.

### Fixed
- UI: the storage meter is refreshed after every successful write (upload, delete, trash, move, copy, extract, …), debounced so a bulk action makes one `/quota` call. Before, it loaded only at start-up and on a disk switch, so the 1.9.4 server-side refresh did not show until a reload.

## [1.0.74] — 2026-12-09

> Released: `core-v1.9.4`.

### Changed
- The storage meter now moves as soon as an upload, copy, cross-disk copy or move, text edit or zip extract succeeds, when a `max_storage` or `max_files` limit is set. The live scan that enforces the limit is reused, so the meter cache gets one small write and no extra scan. Before, it could lag up to 120 s. A refused or failed write never updates it. Writes with no limit set still do no extra storage I/O, so their meter can lag up to 120 s as before. Enforcement is unchanged: it always scans live and never reads the cache.

## [1.0.73] — 2026-12-09

> Released: `core-v1.9.3`.

### Fixed
- UI: with a storage limit set (`max_storage`), the sidebar meter rounded usage to whole megabytes, so a 200 KB upload read "0 / 20 MB". It now shows the exact usage over the limit ("214 KB / 20 MB"). This completes the 1.9.2 fix, which covered only the no-limit case.

## [1.0.72] — 2026-12-09

> Released: `core-v1.9.2`.

### Fixed
- UI: the sidebar storage meter showed "0 B used" whenever usage was under 1 MB, as on every fresh install, because it read the rounded `used_mb`. It now reads the exact `used_bytes` from `/api/fm/quota`.

## [1.0.71] — 2026-12-09

> Released: `wordpress-v1.3.11` (bundles core 1.9.1).

### Changed
- WordPress: the plugin bundles core 1.9.1 (composer floor `^1.9.1`). The file manager hides the Share and Upload portal buttons when the paid module behind them is not installed or not licensed on the site, through the `modules/unavailable` route from [1.0.70], and a licence that is valid but leaves the module out of its plan answers `module_not_in_plan`.

## [1.0.70] — 2026-12-09

> Released: `core-v1.9.1`, then `laravel-v1.1.7`. The WordPress plugin is not re-released; it carries the new route on its next release. The npm, PyPI and Packagist homepage fields take effect on each package's next publish.

### Added
- Core CLI: offline module install for air-gapped servers. `fluxfiles update <module>|--all --download=<dir>` saves the zip and its signed manifest on a connected host; `fluxfiles install <zip> --manifest=<file>` installs it with no network access. It checks the manifest signature and the zip's sha256, that the local key verifies and includes the module, and, for an annual key past its update window, that the build was released inside the window. Manifests now carry a signed `released` date (update server).
- Core, Laravel, WordPress: `GET /api/fm/modules/unavailable` lists the paid modules whose UI claim the token turns on but that the server cannot serve (not installed or not licensed). The UI hides their buttons instead of showing end users a licence error. It reports only claims the token carries, never the edition, status or expiry. The Laravel proxy answers an empty list on a core without it.
- `UpdateClient::overridePublicKeys()`: a CLI-only test seam, the same as `LicenseManager::overridePublicKeys()`.

## [1.0.69] — 2026-12-08

> Released: `core-v1.9.0`, then `laravel-v1.1.6`, `node-v1.3.0` and `python-v1.3.0`. The WordPress plugin is not re-released (its bundled core stays 1.8.7).

From the 2026-12-08 review of the paid-module customer journey.

### Fixed
- `fluxfiles update <module>` installed into the monorepo sibling `packages/<m>` on Docker and git-clone installs, which the autoloader never searches, so the command reported success and every route then answered `501 module_not_installed`. Modules now install to `FLUXFILES_MODULES_PATH`, else the host `vendor/fluxfiles/<m>`, else core's own `vendor/fluxfiles/<m>`, and the autoloader searches the same places in the same order.
- `fluxfiles update` prints the update server's reason on a failed check (one line, at most 300 characters) instead of the generic "license invalid/expired" text.
- A missing `ext-sodium`, which makes every key read as free, is logged once an hour and shown in `fluxfiles license status` and `fluxfiles about`. `ext-sodium` is listed under `suggest`.
- The CLI no longer tells you to run `composer dump-autoload` after installing a module; it is not needed.

### Added
- `FLUXFILES_MODULES_PATH` (absolute directory): keeps paid modules on a persistent volume, so they survive image upgrades and `composer install`. A relative, UNC or root (`/`) value is ignored with a warning (`fluxfiles update`, `fluxfiles about`); the WordPress build never honours it.
- `402 module_not_in_plan`: a valid licence whose plan lacks the module no longer reports `license_required`. The message names the module and the edition. Translated in all locales.
- `fluxfiles update --all` installs or updates every entitled and installed module ("installed" means a directory under an install base, never a loaded class), continues past failures, and exits non-zero only on real failures (network, server error, an entitled module refused, checksum, a 404 that is not the update server's own "unknown module"). An installed module that the licence does not include, for example after a downgrade, is skipped with a warning, so it does not fail a deploy hook. When the key does not verify locally (garbage key, or no `ext-sodium` in the CLI) it asks the server about every module and treats only "does not entitle this module" as a skip; if the server refuses all of them the run fails as an invalid licence. With no key it exits 1. `--check` works with it. After an install or update it reminds you to reload PHP-FPM or restart the container (the Docker image never revalidates compiled files).
- `fluxfiles license status [--json]` shows the effective licence (edition, modules, enforcement, expiry, updates allowed, status, key source, ext-sodium) without printing key material. It exits 1 when a key is set but does not verify, or `ext-sodium` is missing.
- The update server serves a lapsed annual (perpetual) licence the newest build of a module released on or before its update-window end, with `pinned: true` and `window_ends` in the signed manifest. Rebuilding `vendor/` after the window therefore keeps the modules you own. Builds released after the window still need a renewal. Subscription keys and revoked or refunded keys are unchanged. `fluxfiles update` labels such a build "Newest build inside your update window (ended <date>)" instead of "Latest".
- `scripts/pack-modules.php` records `released` (the annotated tag's date; a lightweight tag stays undated and is never served to a lapsed key) for each catalogue release, keeps the recorded value when the same build is re-packed, and backfills it for history entries.
- Opt-in `FLUXFILES_LICENSE_AUTO_REFRESH=1`: a monthly key within 7 days of expiry refreshes itself after the response is sent, at most once per 6 hours, with the same verification rules as `fluxfiles license refresh`. It only runs on SAPIs that can flush the response first (PHP-FPM, LiteSpeed), after the request's other shutdown work, backs off 24 hours after an invalid/unavailable/rejected answer and gives up 21 days after expiry. It is off by default and not in the WordPress plugin. It contacts the vendor licence server only when near expiry and only when opted in.

### Changed
- **Behaviour change:** the `enterprise` edition preset (PHP `embed.php`, Laravel, Node, Python) no longer sets `allow_virus_scan` or `allow_dlp_scan`. Both are fail-closed, so the preset refused every upload when ClamAV or Presidio was missing, or after a licence lapse. To keep scanning, set them explicitly through their own option or the `claims` map.

### Docs
- `ACTIVATE.md` gains:
  - the install command for each platform (`vendor/bin/fluxfiles`, `docker exec … php /app/packages/core/bin/fluxfiles`);
  - Docker and Laravel sections;
  - a note that redeploys rebuild `vendor/`, with a deploy-hook example;
  - `license status` and `update --all`.
- A refunded or revoked key loses updates and support. Monthly keys stop at expiry.
- The Laravel README gains a "Paid modules" pointer.

## [1.0.68] — 2026-12-06

> Released: `core-v1.8.7`, then `wordpress-v1.3.10` (bundles core 1.8.7; floor stays `^1.8.5`) and `laravel-v1.1.5`.

### Fixed
- WordPress Plugin Check (1.3.10 release candidate): the one-off collation upgrade in schema 1.7.0 runs one prepared `ALTER TABLE %i MODIFY %i … COLLATE %i` per column instead of an interpolated statement; core's chunk-size error parameter is an integer, and `OptimizeModule` carries the same `InputNotSanitized` note as the other core files that read operator env vars. No behaviour change.

## [1.0.67] — 2026-12-06

> Released: `core-v1.8.6` and `mcp-v1.1.4`; the Laravel and WordPress changes below shipped with [1.0.68] (`laravel-v1.1.5`, `wordpress-v1.3.10` bundling core 1.8.7): the findings of a full security audit of core, the paid modules, every adapter and the docs.

### Security
- Core: the Apache guard that core writes into a local disk root (`UploadRootGuard`) only sandboxed names ending in `.html/.htm/.xhtml/.shtml/.xml/.svg/.svgz`. Apache's mod_mime maps every extension in a name, so `a.html.zz` and `a.svg.zz` were served as `text/html`/`image/svg+xml`, and `.xht`/`.xsl` were not covered at all: stored XSS for any user with `write` on Apache. The guard (v2) now sends `CSP: sandbox` for every file, forces download of the HTML/XML/SVG family including multi-extension names (`(\.|$)`), forces `application/octet-stream` on HTML/XML (and SVG without mod_headers), serves every file as `application/octet-stream` when mod_headers is missing, and replaces an unmodified older copy of its own file (an operator's `.htaccess`, or an edited copy of the guard, is never touched; the latter is logged). The nginx snippets in `docker/nginx.conf`, DEPLOYMENT and the WordPress README/notice add `.xht`/`.xsl`.
- Core, Laravel (`FLUXFILES_STORAGE_BACKEND=db` on SQLite): SQLite's `LIKE` ignores ASCII case, so deleting or trashing a folder `DOCS` also deleted the metadata rows of `docs/...`. A file whose owner row is gone counts as legacy and is not protected by `owner_only`, so a co-tenant could then delete or overwrite another user's files. The same queries let a tenant with prefix `acme` search, and export metadata of, a tenant `ACME`, and delete its folder index. Every prefix query (file and folder delete, search, folder search, metadata export) now adds a byte-exact `SUBSTR` check (new `FluxFiles\Db\PrefixMatch`). MySQL and PostgreSQL were not affected.
- WordPress: on multisite, a site administrator (who lacks `unfiltered_html`) could set `fluxfiles_secret`, sign a token without an `allowed_ext` limit and upload an SVG/HTML file with script, served from the main site's uploads URL (stored XSS against a Super Admin on nginx, or on Apache without mod_headers). Only a Super Admin can change the secret on multisite now (operators should generate a new secret on each site after upgrading), and the active-content limit is applied again to every incoming Bearer token (`FluxFilesPlugin::activeContentExtensions()`), for the token's own `sub`.
- WordPress: Editors (`delete_others_posts`, admin preset) received the `audit` permission when the operator ticked "Audit", although the settings page says it is for administrators only (activity log with IPs, legal holds, retention, audit purge). Only `manage_options` gets it now.
- WordPress: the uploads `.htaccess` (protection v2, refreshed automatically) also forces multi-extension names, `.xht` and `.xsl` to download, and keeps SVG from rendering as a document when mod_headers is missing.
- Laravel: the default local disk (`storage/app/public/fluxfiles/uploads`, served after `storage:link`) serves uploads from the app's own origin, so on nginx, Valet, Herd and `artisan serve` an uploaded `.svg`/`.html` runs its script as the app (it can read the CSRF token and request a FluxFiles token). The default stays (picked-file URLs must not expire), but `fluxfiles:doctor` and `disk/doctor` now warn about active content on a web-served root and print the nginx rule, and the README says so up front.
- WordPress: the DB backend's prefix queries are byte-exact too (`CAST(... AS BINARY)`), for sites whose charset is empty and whose tables therefore use a case-insensitive default collation.
- Build: `.dockerignore` did not exclude the licence/release signing keys (`docs/*.key`, `docs/*.SECRET.txt`), the private docs or the paid modules, and `docker/Dockerfile` does `COPY . .`, so a local `make test` or `docker compose build` from a dev checkout copied them into the image, along with any `.env.*.bak` copy the e2e setup scripts leave behind and nested SQLite databases (the published images are built from clean CI checkouts and were not affected). They are excluded now, and `tests/unit/test-dockerignore-private.php` fails CI when a private `.gitignore` path is missing from `.dockerignore`.
- Core, Laravel, WordPress: chunked (S3/R2 multipart) uploads were bounded only by the size declared at `/chunk/init`; a part's presigned PUT cannot bind its size, so a client could park any number of bytes in an unfinished upload that quota never sees. `/chunk/presign` takes the declared `size` (the UI sends it; without one the token's `max_upload` is the bound), refuses a part number beyond `ceil(size / 5 MB)`, and aborts the upload (`413 upload_too_large`) once the stored parts exceed the declared size by more than one chunk; a `complete` refused by the size/quota check aborts the upload instead of leaving its parts. New claim `allow_chunk_upload` (default `true`) refuses the chunk routes (`403 chunk_upload_disabled`); named option in every token builder. DEPLOYMENT now recommends an `AbortIncompleteMultipartUpload` lifecycle rule.
- Core: with `owner_only` on a local disk whose filesystem ignores letter case or Unicode normalization (macOS, Windows, SMB/NFS, casefold ext4), `REPORT.txt` reached `report.txt` while the ownership lookup (exact key) found nothing, so another user could delete, rename or overwrite the file. A path spelled differently from the stored name is refused (`403 path_case_mismatch`).
- Core: Windows aliases of the reserved `_fluxfiles`/`_variants` folders (trailing dots or spaces, `name::$INDEX_ALLOCATION`, 8.3 short names such as `_FLUXF~1`) are reserved too.
- Core: the disk root's protection files (the upload-root guard `.htaccess`, an adapter's `hidden_files`) cannot be deleted, renamed or overwritten through the API, by any token.
- Core: `validateScopedPath()` and `assertCanModifyScopedPath()` (used by modules with request keys) also check the token's path scope.
- Core: rate-limit buckets are keyed on `sub` + path prefix, so two tenants with the same user id no longer share (and exhaust) each other's limits.
- Core: `GET /metadata/export` skips dotfiles for a token without `show_hidden`, and reserved paths always.
- Core: a user id outside printable ASCII was dropped from a presigned upload's owner header (and mangled by some S3-compatible stores), leaving the object ownerless and outside `owner_only`. Such owners are stored as `b64:`-encoded headers and decoded on read.
- Core, Laravel, WordPress (MySQL/MariaDB): the `disk`, `owner` and rate-limit `identifier` columns used the default case-insensitive collation, so `owner = 'alice'` also matched `Alice`'s rows. They are binary now (core migration `0010_binary_disk_owner.mysql.sql`, which runs on MySQL only; a new Laravel migration; WordPress schema 1.7.0 converts existing tables once). `MigrationRunner` runs a `NNNN_name.<dialect>.sql` file only on that engine.
- Core: S3/R2 objects were stored with a Content-Type sniffed from their bytes, so a `.png` whose bytes look like HTML could be served from a public bucket as `text/html`. Every write that creates an object (upload, copy, overwrite, chunk init) stores the extension's type and, for a type that is not safe inline, `Content-Disposition: attachment`. A presigned PUT cannot sign Content-Type, so every PUT-uploaded object is stored with a signed `Content-Disposition: attachment` (API clients must send the returned `headers`, which now include `Content-Type` and `Content-Disposition`; the size-enforcing POST form already pins the type).
- Core: bookkeeping writes on a public S3 disk (watermark originals, the usage cache, optimize stats, the `/img` variant cache) are written private.
- Core: a batch `POST /optimize` stops starting new files after a wall-clock budget (`FLUXFILES_OPTIMIZE_BUDGET_SECONDS`, default 25) and returns `truncated: true` + `remaining`; the UI sends the rest again.

- UI: the standalone `?token=` boot is dev-only. The page ignores (and still strips) `?token=` unless the new `FLUXFILES_DEV_TOKEN_URL=1` (or `FLUXFILES_DEBUG=1`) is set; embeds and the server-injected boot are unaffected. **Behaviour change** for anyone opening `/public/index.html?token=…` outside local testing: use the SDK or an adapter instead.
- UI: file URLs from the API (`url`, `permanent_url`, `img_base`, variant URLs, the preview refresh) are accepted only as http(s) or same-origin paths; `office_url`/`esign_url` receive an absolute file URL; downloads open with `rel="noopener noreferrer"`.
- Core, Laravel, WordPress: `/public` sends `Content-Security-Policy: base-uri 'none'; form-action 'self'` (plus `frame-ancestors` when configured) and the CORS answer carries `Vary: Origin`.
- Laravel, WordPress: `/notify/test` (an outbound e-mail per call) has the 5/min bucket core already applied.
- WordPress: a token the plugin minted for the logged-in user (shortcode, block, media button; new claim `wp_cap`) whose user was deleted is refused (`401 fluxfiles_user_gone`), and one whose user no longer has that capability is refused (`403 fluxfiles_user_forbidden`), on every request rather than only when the token was issued. Tokens minted with an explicit `role`/`perms`, BYOB tokens and tokens minted outside WordPress are not affected.
- MCP (`mcp-v1.1.4`): every tool that is not read-only is annotated `destructiveHint: true`, so clients ask before running it.

### Docs
- DEPLOYMENT and GUIDE: storage permissions (`750`/`640`, owner = PHP-FPM user), who may frame the UI, quota versus abandoned multipart uploads, loopback-only port bindings in every Docker example, secrets generated instead of copied, `owner_only` backfill for pre-existing files. `docker/entrypoint.sh` writes `.env` under `umask 077`.

## [1.0.66] — 2026-12-06

> Released: `core-v1.8.5`, then `wordpress-v1.3.9` (bundles core 1.8.5, floor `^1.8.5`) and `laravel-v1.1.4`: the WordPress.org review round 4 fixes and the same classes found by a follow-up audit.

### Security
- Core, Laravel, WordPress: `show_hidden` is enforced on every route that names a path. A token without it could read a dotfile's metadata (`GET /metadata`) and legal-hold status (`GET /hold/status`), delete or trash a dotfile by name, create a dot-folder (`/mkdir`), remove a watermark from one, see trashed dotfiles in `/trash/list` (and purge them), and see dot-folder names in the `/usage` breakdown. New `FileManager::assertCanReadScopedPath()`; `QuotaManager::getUsageBreakdown()` takes `$showHidden` (default `true`, the old behaviour); core caches the two breakdowns apart (`_fluxfiles/usage-v2.json` / `usage-hidden.json`; the old `usage.json` is no longer read). Found by the WordPress.org review (round 4) and a follow-up audit.
- WordPress: metadata GET and hold status use `assertCanReadScopedPath()` (with the floor bump to core ^1.8.5).
- WordPress: the `/usage` transient key includes the disk's storage identity (driver, bucket, endpoint, root, …; never credentials) and the `show_hidden` view, so two BYOB tokens with the same disk name and prefix no longer share a cached breakdown.

### Changed
- Core: `TempDir::useLockHost()` / `lockDir()` — one host-overridable place for lock files that outlive a request (per-disk metadata host locks, `/img` transform locks, URL-import slots). Standalone behaviour is unchanged. New `WarnThrottle` (marker file in TempDir) for the large-index warning.
- WordPress: lock files live in `<storage>/locks/` under `wp_upload_dir()` (removed on uninstall), never in the plugin folder (`storage/locks`, where S3/SFTP metadata locks went before) or the temp dir; with no usable uploads dir, locks are skipped. `WarnThrottle` is a transient and `TempDir` uses `wp_mkdir_p()`/`wp_is_writable()` in the zip (`core-overrides/`). The nginx notice no longer derives a storage URL from `ABSPATH` + `site_url()`. `basePath()` is gone and `corePath()`'s monorepo fallback is stripped from the zip (`@fluxfiles-dev-only`). `check-wp-dist.php` rejects `touch()` and unstripped dev-only lines.

## [1.0.65] — 2026-12-05

> Released: `core-v1.8.4`, then `wordpress-v1.3.8` (bundles core 1.8.4, floor `^1.8.4`) and `laravel-v1.1.3` once the core split is on Packagist: the WordPress.org review round 3 fixes, plus every other instance of the same kinds of pattern in the plugin zip, and the adapter forwarding from PR 369.

### Fixed
- WordPress: activation on older MySQL/MariaDB (WordPress.org review). The plugin's tables use `LONGTEXT` instead of `JSON`, the binary collation follows the site charset, and every index fits InnoDB's 767-byte key limit (MySQL 5.6 / MariaDB 10.1). `FluxFilesDbSchema::install()` suppresses dbDelta errors (no activation output) and records the schema version only after every table exists; otherwise it stores the reason for an admin notice and retries, throttled to once every 5 minutes. Schema 1.6.0 rebuilds the re-prefixed indexes on upgrade. Verified by activating on MySQL 5.6, MariaDB 10.1 and MySQL 8, and by upgrading from 1.3.7.

### Changed
- WordPress: rate limits live only in `{prefix}fluxfiles_rate_limits` in both storage modes (transients as fallback), and core's own limiters reach that table through the new `RateLimiterFactory::useHost()`. The plugin zip no longer ships the file limiter, external-process code (`ExternalProcess` is replaced by a no-op override, so PDF compression and posters are off in WordPress), PDO/env-loading core files, or any superglobal read in REST paths. Every bundled `api/` file has an ABSPATH guard; `check-wp-dist.php` enforces all of these. Settings sanitizers verify the options nonce. SQL goes through `$wpdb->prepare()` with `%i`. Site Health connection tests no longer run from cron. Boot refuses with a notice on 32-bit PHP or a missing gd/openssl/mbstring/fileinfo/json extension. Fresh installs never fall back to `wp-content/fluxfiles`.
- Core: `TempDir` (host-overridable temp directory, used by every temp file and lock dir) and `ExternalProcess` (finds tools on PATH without a shell and runs argv arrays with `ProcessEnv::minimal()`) replace the scattered `sys_get_temp_dir()` / `proc_open` / `shell_exec` calls. `I18n` takes the `?lang` value from its caller instead of reading `$_GET`. `JwtMiddleware::tokenFromHeader()` replaces `extractToken()`. `RequestInput::queryString()` is removed (no remaining callers). **Breaking change to core's public PHP API:** removing `JwtMiddleware::extractToken()` and `RequestInput::queryString()` breaks any third-party code that calls them (nothing in this repo, the paid modules or WP Pro does). The Laravel controller passes `?lang` explicitly.
- Laravel and WordPress proxies forward core's `dirs_only` and `compact_srcset` list options (folder tree and lighter listings), and the WordPress `/img` route passes `If-None-Match` so it can answer `304` (Laravel already did through `MediaEndpoint::headersFromServer`). Needs core >= 1.8.0 to take effect; an older core ignores the extra arguments. WordPress code change waits on master for the next plugin release.

## [1.0.64] — 2026-11-28

> Released: `core-v1.8.3`: the UI opens the disk the token grants instead of defaulting to `local`.

### Fixed
- UI: the standalone `?token=` page (the README quick start), the server boot config and `FM_CONFIG` all opened the `local` disk when no disk was given, and the SDK, React and Vue adapters send `disk: 'local'` / `disks: ['local']` by default, so a token scoped to e.g. `['r2']` or `['s3']` failed on first load with "Access denied to this storage disk" unless the integrator passed the disk explicitly. The UI now keeps a requested disk the token grants and otherwise opens the token's first disk, with the disk list narrowed to the token's disks. A token without a readable `disks` claim keeps the old behaviour (the server's default is `['local']`). No adapter release is needed (PR 367).

### Changed
- GitHub: plugin releases (`wordpress-v*`) are no longer marked as the repository's Latest release; the core release is (PR 366).

### Docs
- `llms.txt` at the repository root for developers and AI assistants integrating FluxFiles (PR 365).

## [1.0.63] — 2026-11-28

> Released: `sdk-v1.0.5`, `react-v1.0.4`, `vue-v1.0.3` (the `sdk-v1.0.4`, `react-v1.0.3` and `vue-v1.0.2` tags exist but never published: npm 11 refused the implicit `latest` tag, fixed in PR 362), `ckeditor4-v1.0.3`, `ckeditor5-v1.0.4`, `tinymce-v1.0.4`, `summernote-v1.0.3`, `node-v1.2.2`, `mcp-v1.1.3`: the first npm releases through **trusted publishing** (GitHub Actions OIDC, with provenance).

### Changed
- npm packages are published from `npm-publish.yml` in the `release` environment through npm trusted publishing (OIDC) with a signed provenance attestation, built without a registry token in the environment. No code changes in the packages beyond what is listed here.
- Package metadata (descriptions, keywords, dev-dependency bumps) and READMEs refreshed since the previous releases: search covers names and metadata, React snippets handle `FluxFile | FluxFile[]`, the MCP example uses a short token TTL. `@fluxfiles/ckeditor5` now builds from a committed lockfile.

## [1.0.62] — 2026-11-28

> Released: `core-v1.8.2`: the standalone UI no longer advertises the paid add-ons unless the operator opts in.

### Changed
- `pro_hints` is now **opt-in** (default `false`, was `true`). The locked "Pro" entries for paid modules only render when the token carries `pro_hints: true`, the server is unlicensed and the UI is not framed, so the MIT standalone UI (e.g. the Docker quick start) shows no upsell by default. A page without a token no longer probes `/api/fm/license`. The WordPress plugin already minted `false`; embedded UIs were never affected.

### Docs
- The seller-side operations runbook and the licence-server admin UI design moved to the vendor's private docs; public references now cite `fluxfiles-private-docs: …`.

## [1.0.61] — 2026-11-28

> Released: `core-v1.8.1`: presigned uploads keep the owner and honour the collision policy, a guard `.htaccess` in the local upload root, no raw storage errors in responses, `nosniff` on every JSON answer.

### Security
- Presigned uploads (`allow_presign_put`, PR 358): a presigned PUT or POST now carries the uploader as `fm-uploaded-by` (PUT: signed header; POST: form field plus an `eq` policy condition), so the file is no longer ownerless and `owner_only` protects it. An overwrite keeps the existing owner/title/alt/tags, is refused for someone else's file under `owner_only` (403), and is refused while Versioning is active (`409 presign_overwrite_versioned`). `upload_collision` applies when the URL is minted (`reject` → `409 name_conflict`, `rename` → a free name returned as `path`). **API clients that mint presigned PUTs must send the returned `headers` on the PUT and use the returned `path`**; POST clients already receive the new fields in `fields`. The bundled UI, SDKs and the Laravel/WordPress proxies need no change.
- Local disks: core drops a guard `.htaccess` into the upload root on the first write (nosniff, `CSP: sandbox` and `attachment` for HTML/SVG/XML, PHP names denied), never overwriting an existing one and skipped when the root is a docroot (`index.php`). It is hidden from listings and quota. nginx still needs the `add_header` rules in `docs/guides/DEPLOYMENT.md`.
- Delete/trash/restore/purge failures log the storage error and answer a generic message with the same error code, instead of echoing paths or adapter details.
- Every JSON answer sends `X-Content-Type-Options: nosniff`. `/public/index.html` sends `frame-ancestors 'self'` in demo mode or with SSO on when neither `FLUXFILES_FRAME_ANCESTORS` nor `FLUXFILES_ALLOWED_ORIGINS` is set; plain embeds are unchanged.

## [1.0.60] — 2026-11-28

> Released: `core-v1.8.0` (security fix for the Docker image and `fluxfiles serve`, metadata robustness, faster images and listings) and `laravel-v1.1.2` (thumbnail rate-limit bucket, trash counts toward quota). **Upgrade the Docker image now** if you run `ghcr.io/thai-pc/fluxfiles`. The WordPress plugin is not affected by the security issues; the WordPress.org review still covers 1.3.4.

### Security
- **Docker image (critical):** nginx sent every `*.php` under `packages/core` to PHP-FPM, and the image shipped `tests/` and `scripts/`, so an unauthenticated `GET /tests/generate-token.php` returned a 24 h full-privilege token signed with the container's secret. nginx now executes only `api/index.php` (any other `.php` is 404), the image no longer contains `tests/` or `scripts/`, every CLI script refuses to run outside the CLI, and `tests/` is export-ignored from the Composer dist. The nginx and Apache examples in `docs/guides/DEPLOYMENT.md` had the same pattern and are fixed: if you copied them, update your server config (PR 354).
- **`fluxfiles serve` / `router.php` (high):** the dev router fell through to PHP's built-in server for unknown paths, which served `/.env` (the secret and any storage keys) and ran any `.php`. It now serves an allowlist (`/public`, `/assets`, `/api`, `/fluxfiles(.min).js`, the guarded `/storage/uploads`) and answers 404 to everything else, never through a dotfile. `docker-compose.yml` binds `127.0.0.1:8080` (PR 354).
- Release pipeline: npm packages are built without the registry token and published with `--provenance --ignore-scripts`; every release workflow refuses a tag that is not on `master`; third-party actions in privileged jobs are pinned to commit SHAs; release checkouts don't persist credentials; `@fluxfiles/ckeditor5` builds from a committed lockfile; the Docker workflow can no longer be dispatched from a branch. WordPress shortcode `width`/`height` accept only CSS lengths (PR 352).

### Fixed
- Metadata manifests (`index.json`, `trash.json`, `dirs.json`) are written atomically on local and SFTP disks, keep a `.bak` of the last good copy, and a corrupt manifest with no usable backup answers `409 metadata_corrupt` instead of being read as empty and overwritten. New `fluxfiles trash:reconcile` rebuilds `trash.json` from the trashed payloads (PR 355).
- Folders with an all-digit name (`2024`) were dropped from the folder index; names longer than 240 bytes answer `400 name_too_long` instead of leaving an ownerless file; zip extraction no longer overwrites its own renamed entries (also case-insensitively) and reports unreadable entries; malformed request bodies and parameters answer 400 (`missing_param`, `invalid_param`) instead of 500; mkdir uses the same name rules as upload and rename; a case-only rename works on case-insensitive filesystems; purging trash keeps the entry when the delete fails; a cross-disk folder move answers `400 cross_disk_dir_unsupported` (PR 355).
- Demo mode: purging an expired sandbox also removes its index, folder-index and sidecar entries (they accumulated forever), the purge runs after the response under a lock with a 5-minute throttle, `fluxfiles demo:purge` runs it from cron and cleans entries already left behind, and `FLUXFILES_DEMO_IP_MINTS` defaults to 100 (PR 354).
- `fluxfiles_token()` explains a missing or short `FLUXFILES_SECRET`, accepts a `secret` option, requires a non-empty `user`, and **throws on unknown option keys** (a typo used to fall back to the default silently) (PR 353).

### Performance
- Docker image: OPcache enabled, a sized PHP-FPM pool (24 children by default, `FPM_*` env vars), `memory_limit` 256M (PR 354).
- Uploaded images are decoded once and the variants cascade large → medium → thumb (a 12 MP JPEG: 2.9 s → 1.6 s). The folder tree lists folders only (`dirs_only=1`). `/img` sends an ETag and answers 304, serves cache hits through X-Accel when configured, and locks a cold transform so concurrent viewers don't encode the same image twice. The UI asks for a compact srcset (`compact_srcset=1`, a 200-image page 420 KB → 88 KB), cancels superseded searches, and renders large folders 300 cards at a time (PR 356).

### Docs
- README: search covers names and metadata (not file contents); the Laravel component needs a claims resolver first; tokens are 1 h by default and core doesn't cap `exp`; React snippets type-check; the no-Docker and contributor paths include the secret step. New CONTRIBUTING.md, CODE_OF_CONDUCT.md and issue/PR templates (PR 353).

### Laravel (`laravel-v1.1.2`)
- `rate_limit_thumb` config (`FLUXFILES_THUMB_RATE_LIMIT`, default 1200) for cached images and stored thumbnails; trashed files count toward the quota on core ≥ 1.6.7; `symfony/routing` and `symfony/http-kernel` bumped in the dev lockfile past published advisories.

## [1.0.59] — 2026-11-27

> Released: `core-v1.7.4` and `wordpress-v1.3.7` (bundles core 1.7.4): on a phone, the Links panel shows each share link and upload portal as a card. The WordPress.org review still covers 1.3.4.

### Fixed
- UI on phones: the Links panel (share links and upload portals) was a 7–8 column table with a 640 px minimum width inside a narrower panel, so it scrolled sideways with no cue and cut off the label, the allowed file types and the Revoke button. Under 640 px each row is now a stacked card of label: value lines with Revoke last; the desktop table is unchanged (PR 345).

## [1.0.58] — 2026-11-27

> Released: `core-v1.7.3` and `wordpress-v1.3.6` (bundles core 1.7.3): on a phone, search results show and the header tools (Trash, Storage usage, …) are in the More menu. The WordPress.org review still covers 1.3.4.

### Fixed
- UI on phones: search results were never visible. The full-screen search overlay covered the page with an opaque layer and has no result list of its own, so a match was found and drawn underneath it; closing it with × also cleared the query. From two characters on, the overlay shrinks to its search bar and the results show below it.
- UI on phones: the header tools could not be opened. The header's icon row is hidden at phone width and only the Links entry had a copy in the "More" (⋮) menu, so Trash (restoring a deleted file), Storage usage (with the duplicate finder), the Activity log, Compliance, Doctor, Terminal and PDF tools had no way in. The More menu now lists them, with the same conditions as the header buttons.

## [1.0.57] — 2026-11-27

> Released: `core-v1.7.2` (the `import_concurrency` claim is enforced) and `wordpress-v1.3.5` (bundles core 1.7.2; the file manager follows the user's profile language). The WordPress.org review still covers 1.3.4.

### Fixed
- WordPress: the file manager follows the user's profile language. Every picker host (the admin page and shortcode, the block, the media button and the media-library tab) sent the site language (`get_locale()`), so an admin who chose English on a Vietnamese site got a Vietnamese file manager. `FluxFilesPlugin::uiLocale()` uses `determine_locale()` (the profile language in wp-admin, the site language on the front end).
- Core: the `import_concurrency` claim is now enforced. It was read into the token and documented, but nothing used it. A URL import holds one of N per-user slots (an exclusive `flock` on a file in the system temp dir, dropped by the OS when the request ends, even on a crash); one more import while all are busy answers `429 rate_limited`. `0` falls back to `FLUXFILES_IMPORT_CONCURRENCY`, else 3, capped at 50. The limit is per server. Applies to the standalone core and both proxies (they all import through `UrlImporter`).

### Changed
- Core: `StorageMetadataHandler.php` names `chmod` and `is_writable` in its existing `phpcs:disable` note, so the WordPress build's own annotation step is a no-op from this core on.

### Tests
- Live rigs: `modules-live/sftp/check.php` expects the WordPress plugin to refuse `/content` and `/chmod` (by design), `modules-live/wordpress/stage.sh` lets the plugin reach LocalStack (`FLUXFILES_SSRF_ALLOW_HOSTS`), and `tests/apps/laravel-e2e/setup.sh` aliases the core checkout to the current core version instead of 0.2.36.
- `test-sftp-passphrase.php` generates its keys with one bcrypt-pbkdf round (`ssh-keygen -a 1`): 37 s to 4 s, same checks.

## [1.0.56] — 2026-11-22

> Released: `python-v1.2.2`. Documentation only, no code change.

### Docs
- `fluxfiles-token` (PyPI): the SFTP and LICENSE links work, and the page no longer says the WordPress plugin serves `chmod` (it answers 403).

## [1.0.55] — 2026-11-22

> Released: `wordpress-v1.3.4` (bundles core 1.7.1 instead of 1.6.6; needs core `^1.7.1`).

### Changed
- WordPress: the storage meter counts trashed files of a path-scoped user, as the quota check does. Core floor `^1.7.1`.

### Docs
- WordPress readme: no "now listed on WordPress.org", and SFTP is set up in Settings.

## [1.0.54] — 2026-11-22

> Released: `core-v1.7.1`: the Docker image accepts uploads over 1 MB (up to 100 MB per request) and serves AVIF. A host that reads `payload.version` of `FM_READY` now gets `undefined`.

### Fixed
- Docker image: uploads up to 100 MB per request work. The image kept nginx's 1 MB and PHP's 2 MB defaults, so any ordinary photo got a `413`.
- Docker image: GD has AVIF, so `/img` can serve it.
- The `optimize_quality` claim applies to `POST /optimize` when the request names no quality (it only applied to `auto_optimize`).
- `FM_READY` no longer carries `version`: it was a hard-coded `0.2.2`, and this one message goes to any embedding origin.

## [1.0.53] — 2026-11-22

> Released: `mcp-v1.1.2`.

### Fixed
- `@fluxfiles/mcp`: the server reports its real version to MCP clients. 1.1.1 still introduced itself as 1.1.0. A test now ties the constant to `package.json`.

## [1.0.52] — 2026-11-22

> Released: `core-v1.7.0`: faster image and document loading, measured on a local disk, real S3 and R2 buckets, Laravel and WordPress. A folder of 48 large images without thumbnails opens in about 2 s instead of 24 s at 20 Mbps, selecting an image downloads about 0.02 MB instead of 2.3 MB, and an S3/R2 listing of files outside the index takes a third to a half of the time. The first view of a bucket folder without thumbnails is not faster, because the server resizes each image once. Laravel gets it with `composer update`; the WordPress plugin bundles core and follows in its own release.

### Performance
- Grid: an image over 200 KB with no stored thumbnail (copied in over FTP, an existing bucket, …) is shown through `/img` at 400px instead of as the original. It falls back to the original when `/img` refuses. Browsing such a folder writes the thumbnails to its `_variants/`, which count toward storage.
- Selecting an image no longer downloads the original for the hidden crop and watermark tabs, nor the lightbox image before the lightbox is opened or hovered.
- `/img` URLs in a listing stay the same while the file does, so the browser reuses the thumbnails it already has when a folder is opened again. The token expires up to 15 minutes (at most a quarter of `stream_token_ttl`) early, never late.
- S3/R2: listing files that are not in the index (an existing bucket) sends its HEAD requests 16 at a time instead of one after the other, and reads the index, folder and hold manifests with one GET each instead of HEAD + GET. A manifest that cannot be read is still an error, never an empty one.
- S3/R2: presigned image URLs in a listing repeat for up to 15 minutes while the object is unchanged, with `Cache-Control: private, max-age`, so the browser reuses them. They expire up to 15 minutes (a quarter of `url_ttl`) early, never late.
- Detail panel and lightbox fall back to the original when `/img` refuses (rate limit).
- PDF: the panel's copy is removed while the full viewer is open, so the file no longer downloads twice at once.
- AVIF quality is mapped to the WebP scale (80 -> 60, and so on). At the same number AVIF came out 1.34-1.74x larger than WebP. Images already cached keep their size until the source changes.
- `/img` makes one existence check on the source instead of two.

### Changed
- New rate bucket `FLUXFILES_THUMB_RATE_LIMIT` (1200/min): cached `/img` answers and stored thumbnails served through `/stream`. `FLUXFILES_IMG_RATE_LIMIT` (120/min) now covers only requests that resize or send an original, and `FLUXFILES_STREAM_RATE_LIMIT` no longer counts thumbnails. Opening a 200-image private folder twice in a minute used to break 100 thumbnails. An operator who set either to `0` should set the new one to `0` too. Laravel: `rate_limit_thumb`; WordPress filter `fluxfiles_rate_limit_thumb`.

## [1.0.51] — 2026-11-21

> Released: `core-v1.6.7`, `node-v1.2.1` and `python-v1.2.1`: the audit's next-patch fixes (quota counts trash, rate-limit windows, an S3/R2/SFTP write lock, stricter `verifyToken`). The Share module v1.5.2 and the Intake module v1.8.1 ship alongside: a share link is bound to its file, and link payloads are sealed.

### Security
- Quota: trashed files count toward the quota of the prefix that trashed them. Trash lives in the disk-wide `_fluxfiles/trash/`, outside every prefix, so a tenant with `max_storage` could upload, trash and repeat without limit while `/quota` reported 0 used. `QuotaManager::setMetadata()` adds the sizes of the in-scope `trash.json` entries; it is wired in `FileManagerFactory::wire()`, the standalone `/quota` and `/usage`, and the Laravel meter. The WordPress meter follows with the next plugin release; WordPress enforcement already counts the trash.
- Rate limits: the sweep keeps longer-window limits. Both storages used to sweep by the caller's window, so ordinary 60 s traffic wiped the daily Intake/Share mail caps, and an anonymous sender could exceed the 3 receipts/day cap to a victim. File shards record their window (`w`), the DB sweep is scoped to its bucket, and `NotifySupport::allow()` uses a per-window bucket (`notify_86400`). Existing daily counters start fresh once after upgrading.
- S3/R2/SFTP: the JSON bookkeeping (index, folder and trash manifests, legal holds, audit log) is now written under a lock on the app server: one lock file per storage location in `FLUXFILES_LOCK_PATH`, default `<FLUXFILES_STORAGE_PATH>/locks`. Before, concurrent requests silently lost entries: 5 writers kept 4 of 100 audit lines, with the HMAC chain still verifying, and 33 of 100 legal holds. A request waits at most 30 s for the lock, then writes without it and logs a warning; `FLUXFILES_LOCK_PATH=off` disables the lock. Several app servers writing one bucket still need `FLUXFILES_STORAGE_BACKEND=db` (DEPLOYMENT.md, CONFIG.md).
- `@fluxfiles/node` (npm) `verifyToken()` and `fluxfiles-token` (PyPI) `verify_token()` now require a numeric `exp` and refuse typed tokens (`t`, legacy `share`/`intake`), the same as core's `JwtMiddleware`. A host using them as an auth gate could previously be handed another user's `/img` or `/stream` token.
- Share module 1.5.2: a link serves only the file it was created for (`404 share_gone` once the file at the path has been replaced), and the link payload no longer shows the file path, tenant prefix or operator id. Intake module 1.8.1: the portal link payload no longer shows the operator id, upload folder or tenant prefix. Links minted before keep working.

## [1.0.50] — 2026-11-21

> Released: `core-v1.6.6`, `sdk-v1.0.3`, `laravel-v1.1.1` (an embedded manager stays open after a selection, #309) and `wordpress-v1.3.3` (bundles core 1.6.6 with the 1.6.5 security fixes, plus the synced browser SDK).

### Fixed
- Browser SDK: opened with `container`, selecting a file (double-click or "Choose N items") removed the embedded manager from the page, and later `command()`/`navigate()` calls went nowhere because the message listener was gone (#309). Only the modal overlay closes itself on select now. This affected `fluxfiles_embed()`, the Laravel `<x-fluxfiles>` component and any page passing `container`. Callers that want the container gone on select (the WordPress modals) already call `FluxFiles.close()` in `onSelect`. The copies shipped by core (`/fluxfiles.js`), Laravel and WordPress are updated.
- WordPress: the plugin's own copy of the SDK (`assets/fluxfiles.js`, used by the media modals and the block) had drifted far behind `packages/sdk`. Among other things it lacked the check that a message comes from the plugin's own iframe (`e.source`). It is synced, and the WP smoke now fails when it differs, like Laravel's.

### Security
- `wordpress-v1.3.3` bundles core 1.6.6 and with it the `core-v1.6.5` fixes (tenant root rename, `prefix` dot segments, BYOB SFTP key paths, watermark logo size, demo trash purge); see `[1.0.49]`.

### Docs
- Design specs for the paid modules and the Pro add-on moved out of this public repo into the owner's private docs repo; code comments now cite `fluxfiles-private-docs: design/<FILE>.md`. User-facing docs for those modules (FEATURES, CONFIG) are unchanged. A new guard, `tests/unit/test-no-paid-specs-public.php`, keeps `docs/design/` to free/core records.

## [1.0.49] — 2026-11-20

> Released: `core-v1.6.5`. Security fixes from the pre-launch audit: tenant root rename, `prefix` dot segments, BYOB SFTP key paths, watermark logo size, demo trash purge, plus preview-only docs.

### Security
- A token scoped to a `prefix` could rename its own root. Renaming path `""` built the new key from the prefix's parent, so `users/42` renamed to `99` moved the whole tree into `users/99`, and a flat prefix `tenant1` → `tenant2` returned 200. Such a rename now returns `403 root_forbidden`, and every rename target must stay inside the token's scope.
- A `prefix` claim with a `.`/`..` segment, a backslash or a NUL is refused (`401 token_invalid`). `users/..` used to resolve to the disk root, so a host that builds the prefix from user text could expose every tenant. `fluxfiles_token()`, `fluxfiles_byob_token()` and `fluxfiles_mixed_token()` throw `InvalidArgumentException` instead of minting such a token. Empty segments (a leading, trailing or doubled `/`) are still allowed.
- BYOB SFTP: `private_key` must contain the key itself (PEM/OpenSSH, RFC 4716 or PuTTY), not a file path. Flysystem loads a `private_key` that names a readable file, so a BYOB user could make the server log in to a host of their choice with the server's own key. Operator-configured disks are unchanged.
- Watermark logo: the logo now goes through the same 30-megapixel decode check as the base image (413/415), and is scaled down until its height fits the base. Before, a tiny 1×N PNG scaled to the base width made GD allocate gigabytes of native memory, outside `memory_limit`.
- Demo mode: `DemoMode::purge()` now removes a sandbox's trashed files (`_fluxfiles/trash/<id>/` and their `trash.json` entries) along with the sandbox, counts them toward `FLUXFILES_DEMO_TOTAL_MB`, and sweeps trash whose sandbox is already gone. Before, repeating upload → trash grew the disk without limit. Trash that does not come from a demo sandbox is not touched.

### Docs
- Preview-only (`watermark_enabled`, `allow_download: false`) only protects originals on private storage. On a web-served local root or a public bucket, anyone who knows the key can still fetch the original from its public URL. FEATURES.md, README and the CONFIG.md rows now say so.

### Changed
- `@fluxfiles/react` and `@fluxfiles/vue`: `package-lock.json` regenerated (it had drifted from `package.json`, so `npm ci` failed). No published code changed.

## [1.0.48] — 2026-11-20

> Released: `core-v1.6.4` (the browser SDK `/fluxfiles.js` is served by the Docker image and by Composer installs) and `tinymce-v1.0.3` (README: TinyMCE 4 to 8, browser-tested on 6, 7 and 8). Migration guide for Responsive FileManager and RichFilemanager.

### Fixed
- Docker: the image did not contain the browser SDK, so `/fluxfiles.js` returned 404 and every embed that loads the SDK from the FluxFiles server (JS SDK, TinyMCE, CKEditor, Summernote) failed. `Dockerfile.prod` copies `packages/sdk/fluxfiles.js` and `fluxfiles.min.js` into the core root, nginx serves `/fluxfiles.min.js` like `/fluxfiles.js`, and the pre-push smoke test now checks both.

- Composer: the `fluxfiles/fluxfiles` package (split from `packages/core`) had no browser SDK, so `vendor/bin/fluxfiles serve` and nginx setups following `DEPLOYMENT.md` answered 404 on `/fluxfiles.js`. Core now ships `fluxfiles.js` and `fluxfiles.min.js` in its root (served first by `router.php`; the Docker image takes them from there instead of copying `packages/sdk`). `npm run build` in `packages/sdk` refreshes the copy, and `tests/unit/test-sdk-copy.php` fails when it drifts. `DEPLOYMENT.md`'s nginx block serves `/fluxfiles.min.js` too.

### Docs
- `@fluxfiles/tinymce`: README says TinyMCE 4 to 8 (it said 4.x/5.x), notes that self-hosted TinyMCE 7+ needs `license_key`, and corrects the claim that the plugin loads the SDK itself (the page must load `fluxfiles.js`). Checked in a browser against core 1.6.3 with TinyMCE 6.8.6, 7.9.3 and 8.10.2 (toolbar button and the native image dialog's browse icon). Unit tests cover the `ui.registry` path on majors 7 and 8.
- `docs/guides/MIGRATING.md`: Responsive FileManager and RichFilemanager sections gain CKEditor 4 and CKEditor 5 before/after snippets, a TinyMCE snippet for RichFilemanager, the RFM TinyMCE option mapping (`external_filemanager_path`, `filemanager_access_key`), a note on keeping existing upload URLs, how `fm_authenticate()`/permission hooks become token claims, and an FAQ; FluxFiles facts now refer to `core-v1.6.3`. README's Embedding section links it.

## [1.0.47] — 2026-11-20

> Released: `core-v1.6.3`: the Docker image ships the UI's bundled scripts again (the page was blank) and is smoke-tested before every push; README demo GIF and a 30-second try.

### Fixed
- Docker: the published image (`ghcr.io/thai-pc/fluxfiles`) shipped without `packages/core/assets/vendor` (bundled Alpine.js and CodeMirror), because `.dockerignore`'s `**/vendor` also matched it, so `/public/index.html` loaded a blank page (404 on `alpine.min.js`). `.dockerignore` re-includes that directory, and `docker-publish.yml` now builds an amd64 image and smoke-tests it (UI page, `fm.js`, `alpine.min.js`, an authenticated `/api/fm/list`) before anything is pushed.

### Docs
- README: a demo GIF of the standalone UI, 4 badges instead of 15 (the rest under "All packages"), a three-bullet summary, and a "Try it in 30 seconds" block that also mints a token inside the container (the Docker quick start used to stop at a page that needs one).
- `packages/core/api/MediaEndpoint.php`: the class comment no longer says the Laravel/WordPress proxies fail to forward `watermark_enabled`; they forward it and route `/img` through this class (comment only, no behaviour change).

## [1.0.46] — 2026-11-20

> Released: `wordpress-v1.3.2` (bundles core 1.6.2): the file manager page keeps its own scripts and styles intact when another plugin (an optimiser) filters script/style tags.

### Fixed
- WordPress: the UI iframe page is hardened against other plugins' script/style loader filters. While the page prints its own handles (`fluxfiles-ui`, `fluxfiles-ui-fm`, `fluxfiles-ui-alpine`), `script_loader_src`/`style_loader_src`/`script_loader_tag`/`style_loader_tag` get a snapshot-at-first-priority / restore-at-last-priority pair for those handles only, removed right after printing (also on error). An optimiser that strips `?ver=`, forces `async` or rewrites the tag can no longer break the iframe's immutable caching or `defer` order; other handles, other pages and other plugins' filters are untouched. It cannot protect against optimisers that rewrite the finished HTML (output buffering, CDN/edge). Covered by a smoke test.

## [1.0.45] — 2026-11-20

> Released: `wordpress-v1.3.1` (bundles core 1.6.2): WordPress.org review round 2 (UI assets through the script loader, vendor allow-list, literal `permission_callback` on every route), RTL `lang`/`dir` fix for the file manager page.

### Fixed
- WordPress (WordPress.org review, round 2): the plugin zip no longer ships files WordPress.org does not permit (`aws-crt-php/format-check.py`, `zipstream-php/results.sarif`, `.rst` guides, `random_compat` `.pubkey`/`.asc`): `scripts/build-wordpress.sh` deletes every `vendor/` file outside an extension allow-list, and `scripts/check-wp-dist.php` enforces the same list over the whole zip (selftest extended).
- WordPress: the UI iframe document (`templates/ui-index.php`) no longer contains literal `<script>` / `<link rel="stylesheet">` tags. Its styles and scripts are registered with `wp_register_style()` / `wp_register_script()` (`strategy => defer`, locale as `wp_add_inline_script( 'before' )`) and printed with `wp_print_styles()` / `wp_print_scripts()`, only our own handles (so the UI's assets now pass through WordPress's script/style loader filters, e.g. `script_loader_src`/`script_loader_tag`; an optimiser plugin that strips query strings or forces `async` on all scripts can affect the iframe); the build converts core's page and fails if a literal tag survives. The `phpcs:disable WordPress.WP.EnqueuedResources` header is gone.
- WordPress: every `register_rest_route()` call now carries its `permission_callback` literally in its own args (no more shared `array_merge()` arrays), with a one-line reason on each public route. Behaviour is unchanged; a smoke test fails when a call lacks it.
- WordPress: the language and text direction of the negotiated locale were never applied to the UI page's `<html>` tag (the lookup expected `<html lang="en">`, core's page has more attributes), so RTL locales such as Arabic were not flipped. Fixed and covered by a smoke test.
- WordPress: `scripts/check-wp-dist.php` also fails on literal script/stylesheet tag text in any shipped PHP file, and the build's licence-name rule now matches the guard's.

## [1.0.44] — 2026-11-20

> Released: `core-v1.6.2` (time-bounded Bucket Doctor; phpcs note on the rate limiter's lock file). CI is back on `ubuntu-latest` with Playwright 1.65.1.

### Fixed
- Bucket Doctor (`GET /api/fm/disk/doctor`, WP Cloud test, Laravel `disk/doctor`, `fluxfiles doctor`) is now time-bounded. Every S3 call carries per-command `@http` (5 s connect, 15 s total, each clamped to what is left of the budget) and `@retries` 0 (the disk's shared client used for file operations is unchanged); the presign probe fetch is capped at 8 s; the SFTP check uses a doctor-only connection (8 s timeout, one attempt instead of two; a tenant config cannot change that). After a connection-level failure (timeout, DNS, refused, TLS) the remaining checks are reported as skipped (`status: info` plus an additive `skipped: true`) and the summary is never `ok`. One run has a 45 s budget; the probe cleanup delete (3 s connect, 8 s total) always runs once the write succeeded, so the worst case is about 55 s. Previously a silent endpoint could hold one run for many minutes. The probe write now also sends the same ACL and content type as a real upload, so an ACL-disabled bucket still fails the write check.
- WordPress.org review: a phpcs ignore note on the rate limiter's local lock-file `fopen()` (comment only, no behaviour change).

## [1.0.43] — 2026-11-15

> Released: `laravel-v1.1.0` (core floor `^1.6.1`): AI connection test route, Doctor `ai` block, `fluxfiles:doctor --ai`.

### Added
- Laravel: AI connection test. The proxy gains `POST {route_prefix}/ai/test` (same gate as `/ai-tag`, `ai_auto_tag` not required, 2/min `ai_test` bucket, audited as `ai_test`; provider `detail` only for unscoped, non-BYOB, non-`owner_only` tokens) and `disk/doctor` carries the additive `ai` block, both through core's shared `AiTestEndpoint`. `php artisan fluxfiles:doctor --ai [--cheap]` runs the check from the shell (non-zero exit on failure, key and base URL never printed). A `FluxFiles\HttpTransportInterface` bound in the container as `fluxfiles.ai_transport` replaces the AI HTTP transport. `/ai-tag` without a provider now answers the coded `ai_not_configured`. Needs core 1.6.1 (the adapter floor is now `^1.6.1`).

## [1.0.42] — 2026-11-15

> Released: `wordpress-v1.3.0` (bundles core 1.6.1): AI connection test, Bucket Doctor storage test, Site Health checks, SSRF hardening of the AI base URL and the S3 endpoint.

### Added
- WordPress: Tools > Site Health gains two async tests (WordPress 5.6+; capability `view_site_health_checks`; no JavaScript of our own). **FluxFiles storage** lists one item on each ENABLED cloud disk (read-only, never writes); **FluxFiles AI** (only when a provider is saved) looks the configured model up at the provider through core's `checkModel()`, which is free and never sends an image. Good / recommended / critical with the reason and a link to the Cloud or AI tab (retired model, bad key, blocked host = critical; deprecated model, rate limit, network error = recommended). Results are cached in transients: storage 1 h, AI 12 h (15 min after a failure that may pass by itself) and both are dropped when the disk or AI settings are saved. The transients are removed on uninstall.
- WordPress: AI connection test. **Settings > FluxFiles > AI** gains a **Test connection** button (admin only, nonce, 2 runs/min per user; AJAX `fluxfiles_test_ai`, enqueued JS only) that runs one tiny real vision call against the SAVED provider settings and shows the provider, model and latency, or the classified error with its fix hint. "Tag on upload" is not required. The REST proxy gains `POST /ai/test` (same gate as `/ai-tag`, 2/min `ai_test` bucket, audited; the provider `detail` text is returned to site administrators only) and the Doctor report carries the additive `ai` block, both through core's shared `AiTestEndpoint`. Needs core 1.6.0 (the plugin floor is now `^1.6.0`).


### Changed
- WordPress: **Settings > FluxFiles > Cloud > Test connection** now runs core's Bucket Doctor on a disk built straight from the SAVED options, instead of listing one item through the REST proxy with a minted token. It works before the disk is ticked under Access > Enabled disks, no token is created, and it shows a per-check list (connection, write, read, presigned link, large uploads, CORS, failed-upload clean-up, delete) with a fix hint for each warning or failure. The probe writes and deletes one small object under `_fluxfiles/.doctor/` (now said on the screen). Limited to 5 runs per minute per user. The presign/CORS probe goes through WordPress' HTTP API (`FluxFilesHttpTransport` / `FluxFilesUrlFetcher`), like the REST Doctor route.
- WordPress: the S3 **Endpoint** setting is now SSRF-checked on save, like the AI base URL and the SFTP host (a refused value keeps the stored one and shows a notice), and the R2 **Account ID** must be 32 hexadecimal characters. Upgrade note: an S3 endpoint on a private or localhost address (for example MinIO) must be listed in `FLUXFILES_SSRF_ALLOW_HOSTS` in `wp-config.php` before it can be saved again. The Cloud test no longer shows raw connection errors (host and port of a refused connection); it says the endpoint could not be reached.
- WordPress: the Site Health storage probe is bounded (S3: 5 s connect, 10 s total, no retries; SFTP: 5 s connect timeout, a stat of the root instead of a directory listing), a short marker stops concurrent visits from stacking probes, and a completed manual Cloud or AI test drops the matching cached verdict. The Cloud test is recorded in the audit log as `disk_doctor` (actor = the WordPress user id, written under the `local` disk with the tested disk in the detail).
- WordPress: an AI base URL typed into the settings form is now re-checked against the SSRF rule at call time (core's `SsrfCheckedTransport`), for tagging and the test. A new `FluxFilesAiTransport` also pins the checked addresses onto WordPress' cURL handle (`http_api_curl`, as URL import does) and verifies the address actually connected to; on a Streams transport, or when WordPress sends the call through a configured proxy (`WP_PROXY_*`), only the call-time check applies. An allow-listed host is neither pinned nor post-checked (the operator named it). Any 3xx answer from the endpoint is refused (never followed) with a "use the final URL" hint, e.g. `https://` instead of `http://`.
- WordPress upgrade note: a base URL pointing at localhost or a private address (for example a local Ollama set through WP-CLI before the settings field existed) now needs the host listed in `FLUXFILES_SSRF_ALLOW_HOSTS` in `wp-config.php`, otherwise tagging answers `ai_blocked_host`.
- WordPress: `POST /ai-tag` without a configured provider now answers with the coded `ai_not_configured` instead of an uncoded 400.
- WordPress: requires `fluxfiles/fluxfiles` `^1.6.1` (core 1.6.1 carries the Plugin Check exemption the bundled `SsrfCheckedTransport.php` needs).

## [1.0.41] — 2026-11-15

> Released: `core-v1.6.1` (Plugin Check exemption in `SsrfCheckedTransport.php`; comment-only, no behaviour change).

### Fixed
- Core: `SsrfCheckedTransport.php` lacked the `parse_url` Plugin Check exemption that `SsrfGuard`/`DiskManager` carry, so a WordPress build bundling core 1.6.0 failed Plugin Check (`WordPress.WP.AlternativeFunctions.parse_url_parse_url`). Comment-only change; no behaviour change.

## [1.0.40] — 2026-11-15

> Released: `core-v1.6.0` (AI error classification, `POST /api/fm/ai/test`, the Doctor AI row, CLI `doctor` / `ai:test`). The WordPress and Laravel adapters pick these up in their next releases (they do not proxy `/ai/test` yet).

### Added
- Core AI tagging: provider failures are now classified instead of the generic `502 'AI service returned an error'`. A new `AiError` classifier maps every provider's response (Anthropic, Gemini, and the OpenAI-shaped gateways: OpenAI, OpenRouter, Groq, Mistral, xAI, Ollama, `compatible`) to a code: `ai_auth`, `ai_model_not_found`, `ai_no_vision`, `ai_quota`, `ai_rate_limited`, `ai_unavailable`, `ai_network`, `ai_blocked_host`, `ai_bad_response`, `ai_provider_error` (all with `error.*` strings in the 16 locales; `ai_not_configured` already existed). `POST /ai-tag` returns the code plus `error_params` `{provider, model, default_model}`, so the existing "AI tagging failed" toast says what to fix. Upstream failures are always HTTP 502, never 401/403/429 (the UI reads 401 as "our own token expired"). Provider text is redacted before it is logged (the key, key-shaped strings, bearer tokens, URL credentials).
- Core AI tagging: an upload whose auto-tag failed still succeeds and now carries `ai_error: "<code>"` in its result.
- `AiTagger::testConnection()` (one tiny real vision call), `checkModel()` (a free model lookup that never sends an image: existence, Anthropic `lifecycle` retired/deprecated, vision capability), `describe()` and `api()`. Both checks return one result shape and never throw. They are building blocks for the connection test (endpoint, doctor row and CLI follow in later releases); no route is added yet.
- `SsrfCheckedTransport`: an `HttpTransportInterface` decorator that re-checks the SSRF rule at call time (allowlisted host, else `SsrfGuard::assertSafeUrl`), for hosts where an admin types the AI base URL into a form. Not wired in core or Laravel, where the base URL is operator config.
- Core: `POST /api/fm/ai/test`, the AI connection test. One tiny real vision call, same eligibility as `/ai-tag` (disk in the token, `write`, a provider configured; `ai_auto_tag` plays no part), limited to 2/min per user, audited as `ai_test`. A failed test is still HTTP 200 with `{ok:false, code, hint}`; the redacted provider `detail` is returned to unscoped tokens only. Shared `AiTestEndpoint` helper so the Laravel/WordPress proxies can call it in one line. See `docs/design/CONNECTION-TEST-DESIGN.md`.
- Core UI: the Doctor panel gains an "AI tagging" row (provider · model) with a manual **Test connection** button that renders the localised result and fix hint; it never runs on its own. `GET /disk/doctor` carries the additive `ai` block (no network call). An upload whose auto-tag failed now shows one warning toast per batch. `ai_test.*` strings in the 16 locales.
- Core CLI: `fluxfiles doctor [disk] [--origin=<url>] [--json]` (the Bucket Doctor on a configured disk; exit 0 ok/warnings, 1 usage/config, 2 failed check) and `fluxfiles ai:test [--cheap] [--json]` (one real vision call, or `--cheap` for the free model lookup, suited to a daily cron; exit 0 ok, 1 not configured/usage, 2 failed; never prints the key or base URL). `AiTagger::fromEnv()` now builds the tagger for both `api/index.php` and the CLI. Documented in `docs/guides/DEPLOYMENT.md`.

## [1.0.39] — 2026-11-15

> Released: `core-v1.5.1` (AI default-model fix), `wordpress-v1.2.1` (bundles core 1.5.1). CI runners pinned to `ubuntu-24.04` (Playwright 1.60 cannot install Chromium on the Ubuntu 26.04 `ubuntu-latest` image).

### Fixed
- Core AI tagging: the default model of the `claude`/`anthropic` provider was the dated snapshot `claude-sonnet-4-20250514`, which Anthropic retired on 2026-06-15, so every install that never set `FLUXFILES_AI_MODEL` got an error on each tagging call. The default is now `claude-sonnet-5-5`. The `openrouter` default moves from the pinned `google/gemini-2.5-flash` to OpenRouter's `~google/gemini-flash-latest` alias (same reason the `gemini` provider already uses `gemini-flash-latest`). An explicit `FLUXFILES_AI_MODEL` is unaffected. A test now fails on any dated-snapshot default.

### Changed
- Licence server (`services/license-server/`, not a tagged package): `polar-setup.php` no longer creates the standalone Priority Support products (`support`, `support-monthly`). Polar's acceptable-use policy rejects support sold on its own; the production products were archived on 2026-11-14. `Plans.php` still maps the `support` edition so any existing record keeps working.
- WordPress adapter (dev only): `fluxfiles/fluxfiles` constraint `^1.5.0` and lock moved to v1.5.0 (the release zip already bundled core-v1.5.0 from the monorepo).

### Added
- Licence server (`services/license-server/`, not a tagged package): the licence e-mail and renewal reminders of subscription licences (Polar subscription id, or `subscription` enforcement) now say the plan renews automatically and can be cancelled any time, with the annual/monthly consequence. New optional non-secret `FLUXFILES_SUBSCRIPTION_PORTAL_URL` (https only) adds the Polar customer-portal link; unset, the sentence is sent without it. One-time/lifetime licences are unchanged. The deploy allow-lists (`bootstrap.php`, `L-secret.sh`) must list the new var.
- Licence server (`services/license-server/`, not a tagged package): `FLUXFILES_POLAR_IGNORE_PRODUCTS`, a comma-separated list of Polar product ids to acknowledge and ignore. An `order.paid` for such a product answers 200, issues no licence, sends no e-mail, raises no operations alert and is recorded as outcome `ignored_product` (its revenue shows under the plan label `ignored`), so a pay-what-you-want sponsorship product no longer hits the 503 "unmapped product" retry loop. An id in both this list and `FLUXFILES_POLAR_PLAN_MAP` keeps issuing (the map wins) and logs a config warning. Redelivery stays a no-op. The admin system status lists the ids as `ignored_products`. Deploy: add the variable to the server's `config.env` and reload.

## [1.0.38] — 2026-11-14

> Released: `wordpress-v1.2.0` (bundles core 1.5.0), `laravel-v1.0.10` (forwards `notify_timezone`, default `config('app.timezone')`; core floor unchanged). From its own repo: FluxFiles Pro `1.3.0` (bundles Intake 1.8.0 and Share 1.5.1).

### Added
- WordPress plugin: a full-page file manager at **Media → FluxFiles** (`upload.php?page=fluxfiles-manager`, capability `upload_files` or the `fluxfiles_required_capability` filter), the same embed as the `[fluxfiles]` shortcode at full height. `FluxFilesPlugin::managerUrl()` returns its URL; the slug is deliberately not `fluxfiles`, because two pages with the same `page` under different menu parents confuse WordPress' parent lookup.
- WordPress plugin: the **SFTP** and **AI tagging** settings that the code and the readme already assumed. *Settings → FluxFiles → Cloud* gains an SFTP section (host, port, username, password or PEM key + passphrase, root, host-key fingerprint, "Require host key", "Modern algorithms only"), SFTP is now an option under *Access → Enabled disks*, and the connection test covers it. The host is checked with the SSRF guard on save (`FLUXFILES_SSRF_ALLOW_HOSTS` still applies) and a refused host or malformed key or fingerprint keeps the stored value with an admin notice. A new *AI* tab sets the provider (the ones `AiTagger` supports), API key, model, base URL (SSRF-checked on save) and a "Tag on upload" switch that becomes the `ai_auto_tag` claim unless a token override sets it. AI tagging is free (it uses the administrator's own provider account); no licence or module gates it. `chmod` stays forced off. The new options are removed on uninstall.
- The new secret fields (SFTP password, private key, passphrase, AI API key) are write-only like the S3/R2 secrets: never echoed into the page, kept when left blank, removable with a checkbox.

## [1.0.37] — 2026-11-14

> Released: `core-v1.5.0`, `node-v1.2.0`, `python-v1.2.0`. The WordPress plugin (`wordpress-v1.2.0`) and Laravel (`laravel-v1.0.10`) follow in 1.0.38 once their locks move to core 1.5.0. From their own repos: Intake `v1.8.0` and Share `v1.5.1` (both still require core `^1.4.0`; the new page translations and local notice times appear with core 1.5.0).

### Added
- i18n: `intake.page.*` in all 16 `lang/*.json` — the text of the Intake upload portal's recipient page (document checklist, due date, progress, constraints, error states). Core only ships the strings; the Intake module resolves them server-side and degrades to English against a core without them.

### Fixed
- Times in Intake/Share notice e-mails were always written in UTC (`2026-11-14 07:59 UTC`). They now use the site's time zone, with the zone shown and the date order of the notice's language (`14:59, 14/11/2026 (GMT+7)` in Vietnamese, `2026-11-14 14:59 (GMT+7)` in English). New `notify_timezone` claim (IANA name or `+HH:MM`, sealed into the record with the other notice settings) and `FLUXFILES_NOTIFY_TIMEZONE` fallback for records sealed earlier; `NotifySupport::time()` takes the zone and locale as optional arguments, so modules built against it keep working. The WordPress and Laravel adapters send the site / app zone themselves (Laravel: `config('app.timezone')` whenever `notify_to` is set); the Node (`notifyTimezone`) and Python (`notify_timezone`) token builders gained the option. Needs the matching Intake/Share modules (they pass the sealed zone); an older module keeps writing UTC.
- Core UI: the status bar (`N items · N folders · N files`) and the quota label (`… used`) were hard-coded English in every locale. They now use the new `statusbar.*` (`_one`/`_other` plural pairs, via `tp()`) and `quota.used` keys in all 16 languages. A browser test (`status-bar.spec.ts`) covers the singular/plural rendering.

## [1.0.36] — 2026-11-13

> Released: `node-v1.1.0`, `python-v1.1.0`, `sdk-v1.0.2`, `react-v1.0.2`, `vue-v1.0.1`. Core, Laravel and WordPress are unchanged (`core-v1.4.2`, `laravel-v1.0.9`, `wordpress-v1.1.10`).

### Added
- Node (`@fluxfiles/node`) and Python (`fluxfiles-token`) token SDKs: typed options for the e-mail notice and document-request claims added in core 1.3.0/1.4.0 (`notifyTo`, `notifyRecipientDomains`, `notifyEvents`, `notifyLocale`, `notifyFromName`, `notifyReplyTo`, `notifyAppUrl`, `notifyBatchWindow`, `notifyIncludeNames`, `intakeNotifyReceipt`, `intakeRequestAnyRecipient`; snake_case in Python). They were only reachable through the raw `claims` map before.

### Fixed
- SDK (`fluxfiles`) typings: the named types now live in the `FluxFiles` namespace, so `import type { FluxFile } from 'fluxfiles'` works, and `FluxFile.modified` / `created` are typed as Unix seconds (`number`), matching what core returns.
- React (`@fluxfiles/react`) and Vue (`@fluxfiles/vue`): `allowedTypes` is documented as a picker-only UI filter (the server enforces `allowed_ext`); package homepage links point to the README's framework-adapters section.

## [1.0.35] — 2026-11-13

> Released: `core-v1.4.2`, `wordpress-v1.1.10` (bundles core 1.4.2). Laravel, Share, Intake and FluxFiles Pro are unchanged.

### Fixed
- Dependencies: `phpseclib/phpseclib` 3.0.57 → 3.0.58 in the core, Laravel and WordPress locks (GHSA-w3p9-g4p2-h3rr, unbounded PBKDF iteration count when parsing an encrypted key). The WordPress zip bundles the fixed version.
- Core: `REMOTE_ADDR`, `User-Agent` and `?lang` are read through the new `RequestInput` helper (IP validated with `FILTER_VALIDATE_IP`, User-Agent stripped of control characters and capped at 512 bytes). `?lang[]=x` no longer throws a `TypeError`.
- WordPress: changes asked for by the WordPress.org plugin review. Admin scripts are enqueued files, settings use named sanitize callbacks, and the two admin notices are dismissible and limited to the Plugins and FluxFiles screens. Denied-request audit input is sanitized, and the readme's External services section is completed.

### Changed
- Core: the standalone/Laravel public error page is now unstyled (its inline `<style>` and the `style-src 'unsafe-inline'` allowance were removed).
- Core: URL import and the bucket doctor's pinned BYOB fetch go through a new `UrlFetcherInterface`. Core keeps its cURL implementation (`CurlUrlFetcher`). `SsrfGuard::assertConnectedIpSafe()` takes the connected IP as a string (a `CurlHandle` is still accepted).
- WordPress: URL import uses the WordPress HTTP API (`wp_remote_get`), with the DNS pin and protocol limits set through a request-scoped `http_api_curl` hook and the connected IP re-checked afterwards. It fails closed when the cURL transport is unavailable. The build no longer ships `CurlTransport.php`/`CurlUrlFetcher.php`, and `check-wp-dist.php` forbids raw cURL outside `vendor/`.

## [1.0.34] — 2026-11-12

> Released: `core-v1.4.1`, `wordpress-v1.1.9` (bundles core 1.4.1). From their own repos: Intake `v1.7.1` (requires core `^1.4.0`) and FluxFiles Pro `1.2.1`. Laravel and Share are unchanged (`laravel-v1.0.9`, Share `v1.5.0`).

### Added
- Core: notice strings `notify.intake_received_intro_{one,at,range}` and `notify.intake_receipt_intro_{one,many}` in all 16 locales, so the Intake digest and receipt can say "1 file" / "N files" and "at {time}" instead of "file(s)" and "between T and T". The original keys stay for Intake ≤ 1.7.0.

## [1.0.33] — 2026-11-12

> Released: `core-v1.4.0`, `laravel-v1.0.9`, `wordpress-v1.1.8` (bundles core 1.4.0). From their own repos: Intake `v1.7.0` (requires core `^1.4.0`) and FluxFiles Pro `1.2.0`. Share is unchanged (`v1.5.0`).

### Added
- Intake **document requests** (`docs/design/INTAKE-DOCUMENT-REQUESTS-DESIGN.md`, step 2 of e-mail notices; the logic ships in the Intake module, which needs core 1.4.0). A portal can carry a checklist with a due date: required items, optional per-item file types, and per-item subfolders. The client gets an e-mail with the portal link (on create when `request.send_now`, plus reminders 3 days and 1 day before the due date and an overdue notice); the operator gets one mail when everything has arrived, and the client a thank-you. The portal page shows the checklist and each item's progress. Needs the `intake_base_url` claim and mail configured; the client address and link are sealed in the record like the owner recipients.
- Core: claim `intake_request_any_recipient` (default `false`, documented in `docs/reference/CONFIG.md`): lets the token e-mail a document request to any client address, instead of only `notify_to` and `notify_recipient_domains`. Forwarded by `embed.php`, the Node and Python SDKs, Laravel (`$overrides`) and WordPress.
- Core: four new notice events in `Claims::NOTIFY_EVENTS` (and the `notify_events` filter): `intake_request`, `intake_reminder`, `intake_overdue`, `intake_complete`, with mail templates and error codes in all 16 languages.
- Core: operator UI for notices and requests. An **E-mail me** toggle and recipient picker when creating a share link or intake portal, a bell on each row to mute or unmute its notices, **Send test e-mail** in the notices settings, **Request documents** (checklist, due date, message, client address, send now) in the portal dialog, and a **progress** column (received / required) in the portals list.
- Core + Laravel: scheduled e-mail notices (`docs/design/INTAKE-DOCUMENT-REQUESTS-DESIGN.md` §11). `bin/fluxfiles notify:run` and `php artisan fluxfiles:notify-run` run the `/notify/run` sweep from a system cron or the Laravel scheduler. The sweep reads one tenant store per prefix (`<prefix>/_fluxfiles/{intakes,shares}.json`) and mails only the recipients sealed in each record, so a run covers exactly the stores it is given: `--prefix` (repeatable), `--prefixes-file=<path>` (one per line) and `--discover` (local disks only: walks the disk root, depth <= 6, at most 10 000 stores, `_fluxfiles/trash` skipped). With none of them it sweeps the empty prefix only, so an app with per-user prefixes must pass `--discover` or list them. The output reports how many stores were swept; `--max` is shared by the whole run. Exit code 0 ok, 1 usage/config/gate (including a `FLUXFILES_SECRET` under 32 bytes), 2 a storage or unexpected failure. There are no scheduler env vars: a scheduled run needs no `notify_*` setting. The Laravel controller and the command share one `MailerResolver`.

### Changed
- **Laravel (behaviour change):** when Intake is on (`allow_intake`), `intake_base_url` now defaults to `config('app.url')` + `/public/intake.html` instead of being empty. A token that set it explicitly keeps its value. Every Laravel Intake token now carries the claim, so portal links (and document-request mail, which only trusts a configured base) point at the Laravel app. Set `intake_base_url` in the token overrides to use another page.
- Core: `NotifySupport::open()` accepts a sealed block with an empty owner list when it carries a valid client address (a client-only document request). A block with neither still opens to `null`. Step-1 records open unchanged.
- Core, Laravel and WordPress pass the mail transport and an audit callback to `IntakeModule::createPortal()` for a request with `send_now`, so the client mail goes out from the create call on every host. An installed Intake module that predates requests ignores both.

## [1.0.32] — 2026-11-12

> Released: `core-v1.3.0`, `laravel-v1.0.8`, `wordpress-v1.1.7` (bundles core 1.3.0). The paid modules that use it ship from their own repos: intake `v1.6.0`, share `v1.5.0` (both require core `^1.3.0`).

### Added
- Core: groundwork for **e-mail notices** in the Intake and Share modules (`docs/design/INTAKE-SHARE-NOTIFICATIONS-DESIGN.md`, step 1 of Intake document requests). A plain-text mail layer (`FluxFiles\Mail\*`: SMTP, Resend, Postmark, Mailgun, SES v2, and a `log` transport for development) configured only from server env (`FLUXFILES_MAIL_*`), `PublicContext::mailer()` so a host can inject its own mail stack, `NotifyProviderInterface` for the modules, and three operator routes, `POST /api/fm/notify/test|run|mute`, proxied by Laravel and WordPress through the shared `NotifyEndpoint`. Ten new claims (`notify_to`, `notify_recipient_domains`, `notify_events`, `notify_locale`, `notify_from_name`, `notify_reply_to`, `notify_app_url`, `notify_batch_window`, `notify_include_names`, `intake_notify_receipt`), named options in all five token builders, notice templates in all 16 languages. Intake v1.6.0 and Share v1.5.0 implement the notices: a batched owner digest per portal drop (plus an optional receipt to the uploader) and share first-download / limit-reached notices.
- WordPress + Laravel: e-mail notices go through the host's own mail by default. WordPress uses `wp_mail()` (`FluxFilesMailTransport`; an SMTP plugin applies; filter `fluxfiles_mail_transport`; mail settings may be `wp-config.php` constants), Laravel uses `Mail::raw()` (`LaravelMailTransport`, `config/mail.php`, `FLUXFILES_LARAVEL_MAILER` picks a mailer). An explicit `FLUXFILES_MAIL_TRANSPORT` still wins. Both proxies inject it into the public share/intake routes and `/notify/test|run`. `PublicContext`'s mailer argument also takes a resolver Closure (called only when a notice is sent; its null means off, with no env fallback).
- Core: `NotifySupport` (shared by the Intake/Share modules: recipient rules, sealed config, seal/open, send caps, text helpers); `runNotify()` takes the host secret and an audit callback (one `notify_sent` line per sweep send).

## [1.0.31] — 2026-11-11

> Released: `wordpress-v1.1.6` (bundles core 1.2.4).

### Fixed
- WordPress 1.1.6: WordPress.org Plugin Check (Prefixing) flagged three non-prefixed global classes in 1.1.5. `WpHttpTransport`, `WpDbMetadataHandler` and `WpRateLimiterStorage` are now `FluxFilesHttpTransport`, `FluxFilesDbMetadataHandler` and `FluxFilesRateLimiterStorage` (files renamed too); a smoke test keeps every global class/function prefixed. No behaviour change.

## [1.0.30] — 2026-11-11

> Released: `core-v1.2.4`, `wordpress-v1.1.5` (bundles core 1.2.4).

### Fixed
- WordPress 1.1.5: passes Plugin Check again. 1.1.4's new settings screen had 3 Plugin Check ERRORs (two attribute strings printed without escaping at the print site; a literal `<script src>` in the theme code sample). Each attribute is now escaped where it is printed, and the sample shows `wp_enqueue_script()` + `wp_add_inline_script()`. Plugin Check 2.2.0: no errors, with and without `--include-experimental`.
- Core 1.2.4: deleting, trashing, renaming or moving a single image left its on-demand `/img` transforms (`_variants/<name>_w…`) behind at the old path, so resized copies of a deleted or trashed image stayed on the disk/bucket. `FileManager::deleteTransformCache()` drops exactly that file's entries (local and S3/R2); folder operations already removed the whole `_variants/` subtree.

## [1.0.29] — 2026-11-11

> Released: `core-v1.2.3`, `wordpress-v1.1.4` (bundles core 1.2.3).

### Fixed
- Core 1.2.3: `/img` and `/stream` URLs are joined with `&` when the API base already carries a query string. On WordPress with plain permalinks (`index.php?rest_route=…`) every responsive preview and every private-storage link answered 404.
- Core UI: Upload, New folder, Rename and every Delete entry are shown only when the token's perms allow them (a read/write-only user was offered Delete and got a 403). The server-side checks are unchanged.
- WordPress: "From FluxFiles" in the native media picker. The Image block was left under a blank modal; the classic "Add Media" inserted nothing; Gallery took only one file; the picker opened behind the Customizer's modal; cropping frames are left to close themselves.
- WordPress: offloaded attachments had no `_wp_attached_file`, so WordPress did not treat them as images (`<img src="">` from classic inserts, no `the_post_thumbnail()`). A `get_attached_file` filter answers a per-attachment placeholder path (`uploads/fluxfiles-offload/ff-<id>/<name>`) that never holds the original, so deleting an attachment can never remove another one's crop.
- WordPress: every picker host passes the enabled disks, so S3/R2 enabled in Settings can be chosen (only `local` was offered).

### Changed
- WordPress settings screen redesigned: tabs in one form, a status header, a sticky save bar with an unsaved-changes guard, "Test S3/R2 connection", show/hide and Generate for secrets, add-on sections in their own tab. The nginx warning probes the server in the background and goes away once the deny rules are in place. TTL, upload size and quota can no longer be saved as 0 or negative; visibility is a select; endpoint and public URLs are scheme-checked; every field is labelled. New "Pick several files" setting (`fluxfiles_picker_multiple`).

### Tests
- WordPress e2e: real users per role (`wp-roles.spec.ts`), a public S3 bucket on LocalStack (`wp-cloud-public.spec.ts`, skips without LocalStack), per-site isolation on multisite. The CodeMirror test now asserts the editor is off (it has been since 1.1.3).

## [1.0.28] — 2026-11-09

> Released: `core-v1.2.2`, `laravel-v1.0.7`. The licence-server admin UI below is deployed separately (no package tag).

### Added
- Licence server: **admin UI and ops worker** (PRs #245, #246). It runs per instance (production and sandbox), is reachable only through an SSH tunnel on loopback, and uses password plus TOTP, step-up for sensitive actions, and strict CSP/CSRF. It covers licences, revenue, installs and versions, webhooks, mail log, audit, Telegram alerts (one bot per product), a weekly report and health checks. UI and ops processes never read the signing key or open the licence DB. Design: `docs/design/LICENSE-ADMIN-UI-DESIGN.md`.

### Fixed
- About dialog: Documentation now opens the product docs in the UI's language; Third-party notices opens the notices shipped with the installed version (`assets/THIRD-PARTY-NOTICES.txt`, served by the core, Laravel and WordPress asset routes).

## [1.0.27] — 2026-11-08

> Released: `core-v1.2.1`, `wordpress-v1.1.3` (first WordPress.org submission build, bundles core 1.2.1).

### Security
- WordPress plugin: the file-content editor (`allow_code_edit`), `chmod` (`allow_chmod`) and the terminal embed (`terminal_pty_url`) are disabled. No token minted by the plugin carries either flag as true or the terminal URL at all, whatever the role preset, override, raw `claims` entry or `fluxfiles_token_overrides` filter says, and `PUT /content` and `POST /chmod` answer 403, and the UI shows no terminal entry. Read-only preview of text files is unchanged.

### Fixed
- Core 1.2.1: the error page of a module page route (`PublicRoutes::emitErrorPage`) casts the status to int and carries a block `phpcs:disable` for the escaping rule (the single-line ignore did not cover the multi-line `echo`). Output is unchanged. `AboutInfo` guards `LicenseKeyFile` with `class_exists`.
- WordPress build: `api/LicenseKeyFile.php` and `api/LicenseRefresh.php` (CLI-only licence key refresh) are no longer bundled, and `scripts/check-wp-dist.php` forbids them, so the free plugin ships no licence-server code.

### Documentation
- WordPress readme: new "What FluxFiles can and cannot access" section and FAQ entry, a sandbox-first short description and tags.

## [1.0.26] — 2026-11-08

> Released: `mcp-v1.1.1` (dependency security refresh).

### Security
- `@fluxfiles/mcp` 1.1.1: refreshed the lockfile so the runtime dependency tree no longer carries known advisories (`npm audit --omit=dev` is clean). Transitive through `@modelcontextprotocol/sdk` / `express`: `body-parser` (high, fixed in 2.4.0), `qs` (medium, 6.16.1+; now 6.17.1), `fast-uri` (medium and low, 3.1.9). Dev-only: `vitest` 2.x to 4.1.12 (critical `vitest`, `tinypool` RCE gadgets, moderate `@vitest/mocker` and `vite` dev-server issues). No source or API change. One low dev-only `esbuild` advisory (dev-server on Windows) remains until `tsup` allows esbuild 0.28.

## [1.0.25] — 2026-11-08

> Released: `wordpress-v1.1.2` (bundles core 1.2.0; first WordPress.org submission build). The licence-server sandbox support below is deployed separately (no package tag).

### Added
- Licence server: **sandbox instance support** for running Polar sandbox on its own deployment. `FLUXFILES_MAIL_SUBJECT_PREFIX` (prepended to every subject, control characters stripped, max 32), `FLUXFILES_MAIL_ALLOW_TO` (exact addresses / `@domain` suffixes; other recipients are not sent, logged masked, and reported as handled so `mailed_at` is stamped and Polar never retries), and `FLUXFILES_LICENSE_INSTANCE` (adds `"instance"` to `/health`; the body is unchanged when unset). All default off. README "Sandbox instance" covers the separate test signing key, Polar sandbox org and webhook secret.

### Changed
- WordPress plugin 1.1.2 (the first WordPress.org submission build; 1.1.1 was never submitted): bundles core 1.2.0 (licence-file hardening, dev router path normalisation, `LicenseKeyFile`/`LicenseRefresh` groundwork for the FluxFiles Pro add-on's licence key renewal). The free plugin never calls the licence server itself: `LicenseManager` is not bundled, nothing in the plugin invokes `/refresh`, and `LicenseRefresh` only issues a request when a caller supplies an HTTP transport. No behaviour change for free users.

## [1.0.24] — 2026-11-08

> Released: `core-v1.2.0` (licence key refresh: `fluxfiles license refresh`, automatic before `fluxfiles update`; dev router path normalisation). Needs a licence server with `POST /refresh` (the hosted one has it). Licence-server changes in this entry (HTML mail, `/refresh`, Pro download, plugin bundles) are deployed separately.

### Added
- **Licence key refresh (client).** A monthly subscription gets a new signed key on every paid renewal; until now an operator who forgot to paste it lost the paid modules at `expires + grace`. New `fluxfiles license refresh [--check|--print] [--json]` asks the vendor licence server (`POST /refresh`, the current key as a Bearer header, `FLUXFILES_LICENSE_SERVER_URL`, default `https://fluxfiles-license.thai-pc.com`) for the newest key of the same subscription, verifies it offline against the embedded public key, refuses anything not strictly newer or expiring earlier, and stores it atomically (flock, temp file, rename, mode 0600) in `FLUXFILES_LICENSE_FILE` (default `<storage>/license/license-refresh.json`, in a directory of its own with a deny-all `.htaccess`). `LicenseManager::fromEnv()` overlays that file on `FLUXFILES_LICENSE_KEY` only when it was derived from that exact key and is newer, so a key the operator pastes always wins. `fluxfiles update <module>` refreshes first (best-effort, `--no-refresh` to skip) and sends the effective key. `FLUXFILES_LICENSE_REFRESH=false` disables every automatic call. Never runs in a web request; the key never goes in a URL, argv or log. `fluxfiles about` shows `Licence source`. Exit codes: 0 ok, 1 usage/config, 2 network/server, 3 not available. New `LicenseRefresh` (pure, byte-identical in FluxFiles Pro's `lib/`), `LicenseKeyFile`, `LicenseManager::issuedAt()` / `isVerified()`. The file is created for the storage directory's group (0640) when the CLI runs as another user than PHP-FPM, with a warning if the web user still cannot read it; run the cron as the web user. `router.php` now normalises the path (case, `%xx`, `.`/`..`, `//`) before its `/storage/` deny. Needs the licence server's `/refresh` endpoint; against an older server it answers "not available".
- Licence server: **`POST /refresh`**, the server half of licence key refresh (design: `docs/design/LICENSE-KEY-REFRESH-DESIGN.md`; the core client and WordPress Pro follow). The current key as a Bearer header returns the newest key of the same subscription or renewal chain (`refreshed` / `current`), never an older or earlier-expiring one; a bad signature is 401, every other refusal (unknown, revoked or refunded chain, support-only, stale, ambiguous) is one identical 404. Throttled per licence (10/hour) and per IP (IPv6 as /64), no outbound calls, keys never logged. The webhook now stores Polar's `subscription_id` and `billing_reason` (additive SQLite migration, idempotent on the live DB); a new key supersedes by subscription instead of email+plan (fixes two subscriptions of one buyer retiring each other), and `issued` is monotonic per subscription. `POST /revoke` accepts `{subscription_id}`. New `FLUXFILES_REFRESH_MAX_STALE_DAYS` (default 90). New one-off `backfill-subscription-ids.php` (dry run by default, `--apply`, `POLAR_TOKEN` or `--token-file`). Refresh is not fully available to legacy customers until the backfill has run (ambiguous legacy chains are refused): run the backfill before enabling the nginx `/refresh` location. Revoking a subscription outlives the next paid order (it is recorded revoked, not mailed, ops notified; also cancel it in Polar). Deploy: copy the whole `services/license-server` directory including `templates/` and `LicenseMailer.php` (not just the files listed in earlier notes), add the nginx `/refresh` location and rate-limit zone on the public vhost, run the backfill.
- Licence server: **HTML customer e-mails** with a plain-text alternative. Licence, Priority Support, renewal/expiry reminder and unmatched-renewal mails are one content model rendered twice: a table-based, inline-CSS, dark-mode-aware HTML layout (`templates/email.php`, FluxFiles wordmark, no images/fonts/tracking) and a text part with the same information. Resend gets `html` + `text`; SMTP/sendmail send `multipart/alternative` (quoted-printable, random boundary, CRLF). The licence key sits in a copy-friendly wrap-anywhere box under the plan name and appears once per part; the next steps are now in the right order (set `FLUXFILES_LICENSE_KEY`, `fluxfiles update <module>` for each module of the plan, then the claim). Every dynamic value is HTML-escaped and only https URLs reach an `href`. Ops notices stay plain text. Deploy note: `templates/email.php` is a new file and must be copied with the rest of `services/license-server`.
- Update server (`docs/update-server.example.php`): **plugin bundles**. `fluxfiles_entitled()` entitles a bundle id (`fluxfiles-pro`, the paid WordPress add-on) when the licence covers ANY bundled module (share/intake); `fluxfiles_bundles()` is the single bundle map; `?install=1` serves a bundle's newest release to a first install and is the only request that may set `link_ttl`. `scripts/pack-modules.php` keeps the `fluxfiles-pro` catalogue entry.
- Licence server: **FluxFiles Pro download** (opt-in `FLUXFILES_PRO_UPDATE_URL`, plus `FLUXFILES_LANDING_ORIGIN`). `/claim` returns a signed, expiring `pro_download` link for plans with share/intake (3 s timeout, cached per licence, omitted on any failure); the new throttled `POST /pro-download` (licence key in the body, landing-origin CORS, generic 404) backs the landing `/download` page, which the licence e-mail points at. The Polar webhook and `/redeliver` never call the update server, and the e-mail carries no download URL. Deploy note: the loopback vhost (`/update-status`) needs its own php-fpm pool, otherwise `/claim` can starve the callback it waits for.

### Fixed
- Licence server: a missing or broken `templates/email.php` could make every mail method throw, so `/webhook/polar` answered 500 on each order (Polar disables an endpoint after 10 failures). Rendering now degrades to a text-only mail with a loud log line and no mailer method throws.
- Licence server: `rateHit()` windows are now unix start times and the sweep is period-independent; a `/pro-download` call used to delete the hourly `/refresh` windows, resetting its throttles. `ProDownload::ipBucket()` buckets `::ffff:a.b.c.d` as the IPv4 address. `/redeliver` no longer e-mails manually issued keys.

## [1.0.23] — 2026-11-08

> Released: `core-v1.1.10` (CLI reads the host project's `.env` in a Composer install).

### Fixed
- CLI (`bin/fluxfiles`): in a Composer install it never read the host project's `.env`. It looked in the package root and in `<project>/vendor`, not `<project>`, so `php vendor/bin/fluxfiles update <module>` answered "No FLUXFILES_LICENSE_KEY set" for a key kept in `.env`. The search order is now (first `.env` wins, real env vars still win over it): the current directory when it holds `composer.json` or `.env`, the host project root, the package root, then the old three-levels-up directory. `api/index.php` has the same blind spot, but a web request has no meaningful cwd, so set real env vars (or put `.env` in the package root) there.

## [1.0.22] — 2026-11-08

> Released: `core-v1.1.9`, `laravel-v1.0.6` (security hardening + demo mode). Ships with paid modules `dlp` v1.1.0, `ai` v1.2.5, `sso` v2.1.4, `share` v1.4.1. **Breaking for dev SSO:** a non-loopback `http://` OIDC issuer now fails (`500 sso_misconfigured`).

### Fixed
- Public demo mode (`FLUXFILES_DEMO=1`): the demo token no longer allows `svg` (stored-XSS vector on a stranger-upload instance); the default is images only (`jpg,jpeg,png,gif,webp,avif`). New `FLUXFILES_DEMO_ALLOWED_EXT` sets the list, sanitized, and active/dangerous types (`svg`, `html`, `xml`, `js`, `php`, ...) can never be added back.
- Public demo mode: the sandbox cookie is now HMAC-signed (`FLUXFILES_SECRET`-derived key, bound to id + issue time + TTL). Previously any `[a-z0-9]{16}` cookie counted as a returning visitor and skipped the per-IP new-sandbox limit, so random cookies minted unlimited sandboxes. Upgrade note: existing unsigned cookies are rejected once, so live demo sandboxes reset (ephemeral data).
- UI: the drop zone said "Max 10MB per file" regardless of the real cap; it now shows the effective limit (boot `maxUploadMb`, else the token's `max_upload`).

### Security
- **The default `CurlTransport` is size-capped.** It buffered the whole response; a hostile or compromised upstream could exhaust memory. It now takes an optional `$maxBytes` (default 8 MB), aborting on an oversized `Content-Length` (not for HEAD) or as soon as the streamed body crosses the cap, and answers like any transport failure (`status 0`, `error: response too large`). A non-2xx answer with an oversized body keeps its status and headers (redirects stay visible) with the body dropped. The `HttpTransportInterface` contract is unchanged. `OidcDiscovery` caps at 1 MB, `AiTagger` at 2 MB; `BucketDoctor`'s DNS-pinned probe (a tenant-supplied BYOB endpoint) is capped at 1 MB with the same mechanism.
- **Laravel adapter, non-`ApiException` errors.** The upload route answers an unexpected exception with core's envelope (`500`, `error_code: server_error`, generic message) instead of an ad-hoc `Upload failed`. The exception is reported through Laravel's `report()` (so the app's log channel gets it) and its text (SQLSTATE, host, port, paths) reaches the response only as `detail` when `app.debug` is on. The older `'Upload failed: ' . $e->getMessage()` leak had already been removed in `core-v1.1.3`; every other controller `catch (\Throwable)` answers a fixed string.

### Added
- Licence server: the limited **lifetime + updates-renewal** offer is prepared and OFF by default. New plans `pro-lifetime` (Pro modules, perpetual use, 12 months of updates) and one-time `pro-renewal` / `studio-renewal`. A renewal runs in one write transaction, is bound to the lifetime licence it extends by email and Polar customer id (new `customer_id`/`renews_jti` columns, NULL on old rows), mints a new key with that licence's edition/modules and `expires = max(now, old) + 12 months`, and supersedes only that row. Its key is emailed to the licence address and never served by `/claim`. Refunding or revoking a licence cascades to its renewals; refunding a renewal reactivates the licence it extended. A renewal with nothing to renew is refused (logged, ACKed, buyer and optional `FLUXFILES_OPS_EMAIL` mailed) rather than granted as the base plan. `polar-setup.php --with-lifetime` creates the two lifetime products (Studio 9, Pro 9) and the renewals (Pro , Studio ); `--with-renewals` creates only the renewals; existing lifetime/renewal products (archived too) are always mapped, never recreated; the default run still creates exactly the six current products. A cascade that cancels a renewal whose own order was not refunded is logged and mailed to `FLUXFILES_OPS_EMAIL`; un-revoking restores the chain shape. Delivery and reminder mails word one-time plans and renewals correctly. Runbook: OPERATIONS.md "Switching on the lifetime deal".
- `OidcDiscovery` now requires https for the issuer's discovery URL and `jwks_uri` (plain http only for `localhost`, `127.0.0.1`, `::1`), on every fetch including the refetch after `forgetJwks()`; otherwise `500 sso_misconfigured`. The same rule applies to `authorization_endpoint`, `token_endpoint`, `userinfo_endpoint` and `end_session_endpoint` named by the discovery document. **Breaking for dev setups**: a non-loopback `http://` issuer (e.g. `http://keycloak:8080`) now fails; use https or a loopback name.
- `OidcDiscovery::forgetJwks(?string $jwksUri = null)`: drops the cached JWKS (one URI, or all) so the SSO module no longer recomputes core's cache file names.

### Changed
- Standalone core: the public page routes (`/api/fm/share/page`, `/api/fm/intake/page`) show a minimal HTML error page (right status, error code, deny-all CSP) when the module is missing, unlicensed or too old, instead of a raw JSON envelope. API routes keep JSON. The Laravel and WordPress adapters' page routes still answer JSON for now.

### Documentation
- CONFIG.md: AI Vision `FLUXFILES_AIVISION_TIMEOUT` (max 300), `_MAX_RESPONSE_MB`, `_MAX_MEGAPIXELS`, `_MAX_SIDE_PX`. `dlp_entity_types` null/empty now documented as the DLP module's language-narrowed PII default (reversed in dlp 1.1.0) in CONFIG.md, the DLP design doc (decision 6) and the `Claims` docblocks.
- CONFIG.md: `dlp_entity_types` default is the DLP module's PII set (not Presidio's full set); `allow_dlp_scan` notes zero-width stripping and NFKC normalisation (DLP module >= 1.1.0).

## [1.0.21] — 2026-11-08

> Released: `core-v1.1.8`, `wordpress-v1.1.1` (the WordPress.org submission build; bundles core 1.1.8).

### Changed
- Project domain is now `fluxfiles.thai-pc.com`: in-app "docs"/"pricing" links (core UI, compliance scorecard), `Plugin URI` and readme of the WordPress plugin, and docs. **`fluxfiles update` now defaults to `https://fluxfiles-updates.thai-pc.com`** (was the never-deployed `updates.fluxfiles.dev`); `FLUXFILES_UPDATE_URL` still overrides it.
- WordPress plugin 1.1.1 (the WordPress.org submission build): links only, no functional change from 1.1.0; the readme no longer mentions a WordPress Pro add-on.

## [1.0.20] — 2026-11-08

> Released: `core-v1.1.7`, `wordpress-v1.1.0` (the WordPress.org submission build; it also carries the DB rate-limiter fix from 1.0.19 and bundles core 1.1.7).

### Fixed
- Code editor: undo/redo threw (`Cannot read properties of undefined (reading 'height')`) and the document could be corrupted, because the CodeMirror instance was stored in Alpine reactive state and so was wrapped in a Proxy. It is now kept outside reactive state (a `WeakMap` keyed by the raw component). The other third-party objects held in component state (the infinite-scroll `IntersectionObserver`, the theme `MediaQueryList`) are native objects Alpine does not proxy, so they were unaffected. New regression spec `codemirror-raw.spec.ts` drives the real CodeMirror: type, undo/redo, save, reopen.
- **WordPress plugin, multisite network activation.** The activation hook ran once on the main site only, so every other site had no `fluxfiles_secret`/defaults and failed with "Unable to generate token". Network activation now loops over the existing sites, `wp_initialize_site` sets up new ones, `init` initialises a site that was missed (lazy), and an admin notice appears if a site still has no secret. Uninstall already cleaned every site; a test now pins it.
- **WordPress plugin, uninstall data loss.** "Delete all FluxFiles data" removed the whole `<storage>/uploads` tree, including files that existed before FluxFiles was activated, although the checkbox said it only removed files FluxFiles wrote. The plugin cannot tell which files it wrote, so it now deletes only its own bookkeeping (`_fluxfiles/` and `_variants/` at any depth, its protection files, the options and tables) and never the files; the Settings text, `readme.txt` and README say so. The file-backed rate-limit counters are now removed on every uninstall (readme already promised it).
- **WordPress plugin, private local storage.** The Gutenberg block and the classic editor button fell back to the `/api/fm/stream?token=` URL (1 h) and saved it permanently into the post. They now mirror the editor adapters: only the attachment's or the pick's permanent `http(s)` URL is saved, otherwise nothing is inserted and a plain-text notice explains that private storage has no permanent link. The native media-modal integration says so too instead of doing nothing.
- WordPress plugin: two `[fluxfiles]` shortcodes on one page no longer replace each other silently (the SDK drives one iframe per page); the second shows a notice. The JWT secret and the S3/R2 secret keys are no longer echoed into the Settings page (blank = keep, S3/R2 have a remove checkbox). The block uses API version 3 and keyed toolbar buttons, Contributors see a role-appropriate message instead of "not configured", and the shortcode and Settings strings are translatable.
- Core `RateLimiterDbStorage`: phpcs annotation so WordPress.org Plugin Check no longer reports `mysql__PDO` (no behaviour change).


### Added
- WordPress plugin: Settings > "Private local storage" (`fluxfiles_local_private`), the switch the readme and the nginx notice already pointed at. On Apache it now writes a deny-all `.htaccess` for the uploads folder; on nginx the warning stays (with a one-line deny rule) because the setting only stops plain URLs. Files written before keep their permissions. The activation loop is bounded (200 sites / 10 s, skipped on a large network; the rest is set up on first request), and uninstall no longer fatals on an unreadable directory, keeps the root deny-all while other files live there, and warns on short JWT secrets.

## [1.0.19] — 2026-11-07

> Released: `core-v1.1.6`, `mcp-v1.1.0`, `ckeditor5-v1.0.3`, `ckeditor4-v1.0.2`, `tinymce-v1.0.2`, `summernote-v1.0.2`. The WordPress rate-limiter fix ships with the next WordPress plugin release.

### Fixed
- DB storage backend on PostgreSQL: every authenticated request returned 500, because the rate limiter ran `SELECT COUNT(*) … FOR UPDATE`, which PostgreSQL rejects ("FOR UPDATE is not allowed with aggregate functions"). It now locks the key's hit rows (`SELECT id … FOR UPDATE`) and counts them in PHP. The Laravel adapter on PostgreSQL had been silently falling back to the file limiter (`FluxFilesController::checkRate` swallows the error); it now uses the DB limiter again.
- DB rate limiter, concurrency: on MySQL, concurrent first hits on a key with no rows deadlocked (error 1213, a 500), because InnoDB takes only gap locks on an empty range; the WordPress limiter had the same deadlock and then reinstalled its schema and fell back to the file limiter. Hits are now serialised per key, never globally. On MySQL a `GET_LOCK` on a per-key name is taken, the key's hits are read with a plain autocommit SELECT before the transaction opens (no locking read at any isolation level, `SERIALIZABLE` included), and the transaction only deletes expired rows by primary key and inserts; the isolation level is left alone, so servers running `binlog_format=STATEMENT` keep working. If the MySQL/WordPress lock wait (10 s) times out, the request now gets a 429 `rate_limited` (WordPress: no schema reinstall, no file fallback; Laravel passes that 429 through instead of falling back to the file limiter). On PostgreSQL a per-key transaction advisory lock (two-int form, PostgreSQL 9.5+ like the rest of the schema) serialises the key and the transaction runs at READ COMMITTED, so the limit is also enforced when the session default is REPEATABLE READ; a PostgreSQL lock wait is bounded only by the server's `lock_timeout`/`statement_timeout`. SQLite is unchanged (`BEGIN IMMEDIATE`).
- The env-gated MySQL/PostgreSQL DB tests now exercise the limiter: N allowed / N+1 refused, concurrent cold-key races (same key and distinct keys), and per-key lock independence.
- `GET /api/fm/meta` on a path with no file or folder now answers `404 not_found` instead of `200 {size:null, modified:null}`. The fake success made `@fluxfiles/mcp`'s `write_text_file` treat every new file as existing, take the edit path and fail with `edit_forbidden` / 404, and made `get_file_info` report success for a missing file. The response gains an additive `type: 'file'|'dir'`: folders (including S3 prefix-only folders and SFTP directories, whose `size`/`modified` are `null`) answer 200 `type:'dir'`, and the token's scope root always answers 200 `dir` (like `/list` on a new tenant). Hidden paths still return `path_denied`, and `_fluxfiles/` / `_variants/` still return 403 `system_path`, before the existence check. The Laravel and WordPress proxies pass the 404 and `type` through (they call `fileMeta()` directly).
- `@fluxfiles/mcp` 1.1.0: `write_text_file` creates new files on both fixed cores (404) and older ones (200 with null size/modified, confirmed against the parent folder's listing so a folder is never mistaken for a missing file); it refuses a folder target with `is_directory`. `get_file_info` raises `not_found` for a missing file and reports `type`. A refused `http://` URL prints a clean one-line error instead of a stack trace. `scripts/pack-smoke.sh mcp` added.
- **Picker URLs are absolute.** `FM_SELECT` (`url`, `permanent_url`, `variants[*].url`, `img_base`, `img_srcset`) used to carry the local disk's root-relative `/storage/uploads/x`, which resolved against the HOST page (404, or rewritten to a relative path by TinyMCE) in every wrapper and editor. The UI now resolves them against the origin that serves it (core, or the Laravel/WordPress app proxying it and serving the same storage); absolute S3/R2/CDN URLs are untouched. The CKEditor 4/5, TinyMCE and Summernote plugins also absolutize against `endpoint` (older cores) and refuse a selection whose only URL is an expiring `/img?token=` or `/stream?token=` (private local / SFTP disks) with a visible notification. Only `http(s)` URLs leave the picker or the plugins; `javascript:`, `data:` etc. are dropped.
- Editor plugins: the refusal message is one combined notification per selection, and file names are HTML-escaped where the editor renders notifications as HTML (CKEditor 4 `showNotification`, TinyMCE 4/5), so a file name containing markup cannot run script.
- **CKEditor 5 no longer saves expiring token URLs.** The plugin inserted `img_srcset` (`/api/fm/img?token=...`), which broke after about an hour and persisted a short-lived token into content. Only the permanent URL is inserted now.

### Changed
- `@fluxfiles/mcp` 1.1.0 moves `zod` from ^3.25 to ^4.6.7 (GHSA-mrhx-c7xc-m3w5). The public types follow: `ToolDef.shape` is a zod 4 `ZodRawShape`, so TypeScript consumers that import it need zod 4.

### Added
- **`allowedTypes` is enforced by the UI (picker mode only).** Extensions (`.pdf`) and MIME patterns (`image/*`, matched on the stored type or the extension's) hide non-matching files and search hits, refuse selecting one (new `error.type_not_allowed` / `error.type_not_allowed_many`, all 16 languages; a multi-select keeps the matching files), refuse non-matching uploads and URL imports and set `accept` on the upload input. UI convenience, not a security boundary: the `allowed_ext` claim stays the server-side check.
- Package patch bumps: `@fluxfiles/ckeditor4`, `ckeditor5`, `tinymce`, `summernote`.

## [1.0.18] — 2026-11-07

> Released: `core-v1.1.5`.

### Fixed
- DB storage backend + S3: a same-disk copy (no scanner wired) got a `fluxfiles-id` header that disagreed with its metadata row's uuid. Since 1.1.4 `copy()` built the S3 write config (which reserves a uuid for the target) even on the plain server-side copy path that never uses it. It is now built only when the copy is scanned. Caught by `test-s3-metadata-calls-live.php` in CI.

## [1.0.17] — 2026-11-07

> Released: `core-v1.1.4`, `laravel-v1.0.5` (security). Advisories: GHSA-vvvg-2h5f-m3jh (virus/DLP scan skipped on copy / cross-disk copy / move), GHSA-3p3g-64qj-r33x (watermark removal recreates a deleted file, owner_only bypass). Modules: `intake` v1.5.2, `legal-hold` v1.2.2, `audit-export` v1.2.0 (needs core ^1.1.4).

### Security
- **Virus/DLP scanning now covers copy and cross-disk copy/move.** `copy()`, `crossCopy()` and `crossMove()` never ran the scanners, so a stored EICAR could be duplicated under a scanning token and content from an unscanned disk could enter a scanned one. The stored source is now streamed to a temp file and scanned (fail-closed, same `virus_detected` / `pii_detected` / engine-down errors as upload) before anything is written. The destination is written from the scanned temp file, never from a second read of the source, which closes a mid-scan swap of the source bytes. With a scanner wired, cross-disk copy/move skip `_variants/` (a regenerable cache) so unscanned variant bytes cannot ride along, and a same-disk S3 copy downloads the object instead of using a server-side CopyObject. Same-disk move, rename, folder move, trash restore and `removeWatermark` stay unscanned by design (no new object).
- **`removeWatermark` could resurrect a deleted file (owner_only bypass).** A user deleting a watermarked image left its pre-watermark original under `_fluxfiles/originals/`; another `owner_only` user calling remove-watermark on that path recreated the file from it, with no ownership, quota or scan check. `removeWatermark` now 404s when the file does not exist, and a kept original is only used while a sha256 sidecar (`_fluxfiles/originals.sum/`) matches the file's current bytes (a stale one is overwritten on the next burn). A backup without a sidecar (left by older cores, which never deleted it with the file) is never trusted: it is dropped on first touch, so "remove watermark" is no longer available for images burned in before this release (the next burn takes a fresh backup of the current bytes). The original is dropped on delete, trash and cross-disk move, and follows the file on rename and move (folders included). A trashed-then-restored image therefore keeps its burned-in mark and cannot be un-watermarked.
- Cross-disk move with a scanner wired now also deletes the source's `_variants/`, and the scanned temp file can no longer leak if building the write config throws.
- **`POST /api/fm/retention/run`: an unrecognised `dry_run` ran LIVE.** `dry_run` was parsed with `FILTER_VALIDATE_BOOLEAN`, so `"yes please"`, `""` or an array evaluated to false and the sweep trashed/deleted files. Now only an explicit false (bool `false`, int `0`, or the exact string `0`/`false`/`no`/`off`, trimmed, any case) runs live; missing, null or anything else is a dry run. Same parsing in core, the Laravel proxy and the WordPress plugin (guard: `tests/unit/test-retention-dry-run-parse.php`).

### Fixed
- Retention sweep (legal-hold module): held files no longer count toward the per-call cap, so a large held tree sorting first can't starve eligible files (module release notes).

### Core: fixity baselines anchored in the audit chain (needs audit-export with the matching release)

- `POST /api/fm/fixity/check` logs a `fixity_check` audit entry per run with `file_key` = the token's scope root (never the request body's `path`) and detail `mac=<baseline_mac>`; audit-export compares the manifest with the latest anchor, so a deleted (`missing`) or replayed (`stale`) `fixity.json` is reported. The Laravel and WordPress proxies log the same entry (Laravel did not log one before).
- Optional `{"rebaseline": true}` body flag, passed as a 5th positional argument to `runFixityCheck` (the interface keeps its 4-argument shape); a module whose method takes fewer than 5 parameters answers `501 module_update_required`. Honoured only over an invalid baseline; core and both proxies log `fixity_rebaseline` (new action label in all 16 languages).

### Laravel adapter (`laravel-v1.0.5`)

- Requires `fluxfiles/fluxfiles` `^1.1.4`, so a Laravel install can no longer resolve a core without the fixes above (and those in 1.0.16).
- Proxies the safe `dry_run` parsing and the fixity `rebaseline` flag / `fixity_check` audit anchor, same as core.

## [1.0.16] — 2026-11-07

> Released: `core-v1.1.3`, `laravel-v1.0.4`, `node-v1.0.1`, `python-v1.0.1` (security). Advisories: GHSA-872w-mr3x-mq3h (Laravel), GHSA-8rqh-875g-j6qg (legal hold / disk root), GHSA-mj62-fxq6-p436 (webhook secret). The WordPress changes ship with the next WordPress release; the legal-hold, webhooks and intake modules ship as their own releases requiring core `^1.1.3`.

### Laravel adapter: security fix, Laravel 13

- **Security: `<x-fluxfiles>`, `FluxFiles::tokenForUser()` and `@fluxfilesToken` minted a full-disk token when no
  `claims_resolver` was configured.** With the published default (`'claims_resolver' => null`) every logged-in
  user got `perms [read,write,delete]` and `prefix ""` from `config('fluxfiles.defaults')`, i.e. access to every
  other user's files. The middleware and ticket-less `GET {route_prefix}/token` already refused (GHSA-m73q-w9rc-jcxh, 0.2.51),
  but these three implicit paths did not, despite the changelog and README saying they no longer fell back.
  `GET {route_prefix}/token` was also affected when called WITH a refresh ticket (the component's default
  refresh hook): only the ticket-less call refused. A pre-upgrade ticket (0.2.51 to 1.0.3, any ticket, even with empty overrides)
  re-minted a defaults-filled token for up to `refresh_ticket_ttl` (12 h).
  They now refuse the same way: `tokenForUser()` and `tokenForResolvedUser()` (whatever the overrides) throw
  `FluxFiles\Laravel\ClaimsResolverRequired`; `<x-fluxfiles>` renders a "not available" message and
  `@fluxfilesToken` prints nothing (new null-safe `tokenForUserOrNull()`), both logging the reason with
  `error_log`. `GET /token` now answers `403 token_refresh_unconfigured` without a resolver, and the refresh-ticket
  MAC key is bumped (`refresh-ticket/v2`) so every pre-fix ticket stops verifying (a page reload gets a new one).
  Explicit `FluxFiles::token($user, [...])` is unchanged, but note it fills omitted claims from the defaults.
  Pre-upgrade refresh tickets die at the upgrade; already-minted JWTs stay valid until `exp`, so wait out
  `defaults.ttl` (1 h by default), or rotate `FLUXFILES_SECRET` if you raised it. Rotation also breaks verification of
  existing audit-chain entries, live share/intake links, derived webhook secrets and BYOB tokens. **Action:** configure
  `fluxfiles.claims_resolver`, or switch hand-written `tokenForUser([...])` calls to `FluxFiles::token($user, [...])`.
- **Security: the upload route no longer returns the raw exception message** (`Upload failed: SQLSTATE[...] host=...`)
  on an unexpected 500; it is logged server-side and the client gets `Upload failed`.
- **Laravel 13**: `illuminate/*` constraints now allow `^13.0` (Laravel 13 needs PHP 8.3). Laravel 10 is end-of-life
  but still installs, so it stays in the range for now.

### Security — legal holds on the disk root were never enforced, and the root could be deleted around any hold

- **Root hold not enforced.** A hold whose path is the disk root (`POST /api/fm/hold {"path":""}` by an unscoped admin)
  was accepted (200, hold id) but protected nothing: the overlap matcher (`StorageMetadataHandler::holdPathOverlaps()`,
  `findOverlappingHold()` before core-v0.2.101) treated an empty hold path as "no hold". A root hold now covers every
  path beneath it (`""`, `"/"`, `"."`, `".."`, `"\"` ... are one spelling; stored hold paths are canonicalised like
  `Claims::scopePath()`), on the JSON and DB backends (the Laravel/WordPress DB handlers share the matcher). Root holds
  already in storage are enforced after the update, no migration. Reads, listings and copy-from are unaffected.
- **Root delete bypassed every hold.** The same matcher returned "no hold" for an empty *target*, so
  `DELETE /api/fm/delete {"path":""}` (also `/`, `.`, `..`) by an unscoped token with the `delete` permission removed
  held files together with `_fluxfiles/` (holds manifest, audit log, trash). An operation on the root is now blocked by
  any active hold (the root is an ancestor of every held path).
- **Behaviour change (deliberate, defence in depth):** delete, trash, rename, move and cross-move of the **disk root**
  itself are now refused with `403 root_forbidden` even when nothing is held, because they wipe `_fluxfiles/`. A
  prefix-scoped token's own tenant root is still a valid target (holds still apply to it). New i18n key
  `error.root_forbidden` in all 16 languages.
- Pair with `legal-hold` module >= its next release (requires core `^1.1.3`).

### Security: webhook signing key was readable in the embed token

- **Fixed:** `webhook_secret` was a plaintext JWT claim. Tokens are signed, not encrypted, and the browser holds
  them, so an end user could base64-decode it, read the HMAC key and forge signed events to the operator's
  receiver. Every builder (`fluxfiles_token()` / `embed.php`, Node, Python, Laravel, WordPress) now seals the key
  with AES-256-GCM (same scheme as BYOB credentials, own HKDF key) into the new `webhook_secret_enc` claim; the
  server decrypts it at runtime (`CredentialEncryptor::encryptSecret()/decryptSecret()`). The `webhook_secret`
  option and `claims` entry keep working at the call site.
- **Legacy tokens fail closed:** a token that still carries a plaintext `webhook_secret` is never used to sign. The
  Webhooks module sends nothing for it (logged) and `POST /api/fm/webhooks/test` returns `400 webhook_secret_insecure`
  (new i18n key, 16 languages). Upgrade the minter, then **rotate the key**: any existing key has been exposed to
  every holder of a token that carried it. Receivers' verification scheme is unchanged.
- **Adapters need core >= 1.1.3 for webhook secrets.** Laravel and WordPress seal through
  `CredentialEncryptor::sealWebhookSecret()` when core has it; on an older core, minting *with* a `webhook_secret`
  throws a clear error (never plaintext) and minting without one is unaffected. Their composer floors are not bumped
  here (core 1.1.3 is not tagged yet); bump them when it is.
- `webhook_secret_enc` with a malformed or tampered blob now answers `401 token_invalid`. An empty-string secret
  means unset in every builder; `"0"` is a valid key and is sealed.
- Node and Python builders: `node` 1.0.1, `python` 1.0.1. Committed cross-language vector:
  `docs/testdata/webhook-secret-vector.json` (PHP, Node and Python tests must reproduce the same blob).
- **Rotate the key at the receiver after upgrading.** The old key was readable by every holder of a token that
  carried it, and the attacker posts straight to the receiver, so upgrading FluxFiles alone does not close the hole.
  Intake portals created before the upgrade keep their old key in `intakes.json`: re-create them after rotating.

## [1.0.15] — 2026-11-07

> Released: `core-v1.1.2` (comment-only phpcs annotations). The WordPress changes ship with `wordpress-v1.1.0`, the free WordPress.org build.

### WordPress plugin: WordPress.org Plugin Check clean-up (2.2.0)

- **`public-link.php` is removed.** The paid WordPress modules had no users, so no old-form share/intake links exist
  to redirect; the REST page route is the only entry point. The `?blog=` hint on that route is kept for multisite.
- **Requires WordPress 6.5** (was 6.0): `$wpdb->prepare()` uses `%i` identifier
  placeholders (WordPress 6.2+) and Plugin Check's requires-WordPress check flags anything lower. The readme, plugin header and design doc follow.
- No hidden or executable files in the zip: `public/.htaccess` is no longer shipped (`public/index.php` answers a
  direct hit with 403 and carries the `ABSPATH` guard), and the build prunes `*.sh`, `*.phar`, `bin/` launchers, the
  `paragonie/random_compat` build helpers and every dot-file from `vendor/`. `HOOKS.md` and
  `THIRD-PARTY-NOTICES.md` ship under `docs/` instead of the plugin root.
- Output and input hardening: the `[fluxfiles]` shortcode and the media-button modal no longer print raw `<script>`
  blocks (the shortcode loader goes through `wp_add_inline_script()`, the modal logic lives in
  `assets/media-button.js`), `$_GET`/`$_SERVER` reads are unslashed and sanitized (the Bearer JWT is only unslashed),
  `parse_url()` is `wp_parse_url()`, the DB handlers prepare every parameterised query (and use `%i` for table
  names), and `uninstall.php` / WP-CLI delete files with `wp_delete_file()`.
- The build guard (`scripts/check-wp-dist.php`) now also rejects hidden files, markdown in the plugin root,
  `*.sh`/`*.phar`/`bin/` and a stray `public-link.php`.

### Core: Plugin Check annotations (comments only)

- Justified `phpcs:disable` / `phpcs:ignore` annotations in `packages/core/api` for the findings that are
  intentional in a WordPress-independent library: JSON API exceptions that are never rendered as HTML,
  argument-array `proc_open` with `ProcessEnv::minimal()`, streamed file handles / `flock` / SSRF-pinned cURL,
  environment configuration reads, the opt-in PDO backend, raw file and page bytes, and the operator's own S3 URLs.
  No behaviour change. A new core tag is needed before the next WordPress.org build, which stamps the bundled core.

## [1.0.14] — 2026-11-07

> Released: `core-v1.1.1`. The WordPress changes ship with `wordpress-v1.1.0`, the free WordPress.org build, which bundles core 1.1.1.

### WordPress plugin: storage base, hidden guard files, uninstall

- **New installs store files in `wp-content/uploads/fluxfiles`** (managed hosts back that folder up and keep it
  across deploys). The base is decided once, on activation or the first request that needs it, and kept in the
  `fluxfiles_storage_base` site option: a site that already has `wp-content/fluxfiles` keeps exactly that path (no
  data is moved). Override order: `FLUXFILES_STORAGE_DIR` constant, then the `fluxfiles_storage_base` filter, then the
  option. The multisite layout is unchanged (`<base>/sites/<blog_id>/`). The local disk URL is derived from the base
  (uploads URL, `content_url()`, or none: a base outside both goes private and is served through `/stream`), and the
  nginx notice, `uploadsRelPath()` and the storage protection files follow the same base.
- **Fix:** the plugin's own `.htaccess` / `index.php` no longer show up in the picker. The local disk now carries a
  `hidden_files` list; core hides exactly those keys at the disk root from listings, the search/usage feed, the
  duplicate finder and the quota file count (new `FileManager::isGuardKey()`). A same-named file in a subfolder or
  under a tenant prefix is the user's own and stays visible. Older core ignores the key.
- **New `uninstall.php`:** deleting the plugin removes its options (every `register_setting()` option plus
  `fluxfiles_secret`, `fluxfiles_storage_base` and the DB schema version), the usage transients and the
  `wp_fluxfiles_*` tables, on every site of a multisite network. Stored files are deleted only when the new
  **Delete data on uninstall** setting (`fluxfiles_delete_data_on_uninstall`, off by default) is on, and then only the
  plugin-owned `uploads/` root and its state files, never an arbitrary custom base. Add-on plugin data is never
  touched.

### BREAKING (WordPress plugin): paid plumbing moves to the future FluxFiles Pro plugin

- The free WordPress plugin no longer contains the self-updater (`FluxFilesUpdater`, the
  `Update URI` header, `FLUXFILES_UPDATE_URL`), the Licence and Module engines settings sections,
  the licence-expiry notice and its dismiss AJAX, `FluxFilesPlugin::licenseKey()`,
  `MODULE_ENV`/`seedModuleEnv()`/`cleanModuleEnvValue()`, nor any reference to `LicenseManager`.
  `license()` answers `NoLicense` unless an add-on returns a verifier from the `fluxfiles_license`
  filter, so paid routes answer `501 module_not_installed` (or `402` with a module but no licence).
- The edition presets (`pro`/`agency`/`studio`/`enterprise`) are no longer built in: they come
  from the `fluxfiles_edition_presets` filter, and an unknown `edition` is now ignored
  (`_doing_it_wrong()` under `WP_DEBUG`) instead of throwing. Tokens are minted with
  `pro_hints=false` by default.
- Core floor raised to `fluxfiles/fluxfiles ^1.1.0`; the pre-module-seam fallbacks for
  retention, fixity and audit verification and the `PublicRoutes` guard are removed.
- **Extension API v1** (`FLUXFILES_EXT_API = 1`, documented in `packages/wordpress/HOOKS.md`):
  `fluxfiles_loaded`, `fluxfiles_module_paths`, `fluxfiles_license`, `fluxfiles_api_boot`,
  `fluxfiles_admin_sections`, `fluxfiles_edition_presets`, `fluxfiles_rest_routes`.
### Changed (WordPress plugin): clean WordPress.org build

- `scripts/build-wordpress.sh` now ships a trimmed zip: no `embed.php`, `modules-autoload.php`
  (so the plugin no longer auto-registers `<plugin>/vendor/fluxfiles/`; add-ons use
  `fluxfiles_module_paths`), `config/`, `public/share.html`/`intake.html`, nor the core files
  the plugin never runs (`api/index.php`, `LicenseManager`, `UpdateClient`, `OidcDiscovery`,
  `SsoStateToken`, `SsoBootToken`, `DemoMode`, `TusServer`). `autoload.files` is dropped from
  the temp `composer.json`, `packages/wordpress/.distignore` drives the plugin copy, and the
  vendor clean also removes docs, examples, `.github` and Markdown (licences kept).
- The WordPress build uses WordPress's bundled CodeMirror (`wp-includes/js/codemirror/`) and no
  longer ships `assets/vendor/codemirror/`. The UI page carries a `fluxfiles-codemirror` meta tag
  that `fm.js` prefers over its vendored copy; standalone core and Laravel are unchanged, and a
  mode WordPress's build lacks falls back to plain text.
- New `scripts/check-wp-dist.php` guard (CI job `wp-dist-guard`, and the `wordpress-release`
  workflow before publishing): self-update hooks, `Update URI`, `wp-load.php`, forbidden paths,
  stray `curl_init`/`eval(`, CDN scripts, zip over 8 MB and the readme rules.
- Plugin header gains `Text Domain: fluxfiles` and `License URI`; the version is 1.1.0.
  The remaining admin notice strings in `fluxfiles.php` are translatable. `readme.txt` is
  rewritten for WordPress.org (free features only, External services, Source & build).

### Fixed (WordPress plugin)

- **Picker opened only once per page.** The FluxFiles Image block and the media-modal button initialised the SDK once and kept the first caller's callback; since the SDK removes its iframe after a pick, a second open showed an empty modal and a pick could land in the first block. Each open now builds a fresh picker bound to the block that opened it, and closing tears down the iframe and message listener. Test: `packages/wordpress/tests/block-picker.test.js`.

### Changed (WordPress plugin, preparation for the WordPress.org split)

- **Licence seam.** `FluxFilesPlugin::license()` now returns a `LicenseCheckInterface`: the
  `fluxfiles_license` filter if it supplies one, else the bundled `LicenseManager`, else
  `NoLicense`. The plugin installs it with `ModuleRegistry::setLicenseResolver()`, so core's own
  wiring (versioning, virus/DLP scanning, webhooks, About) sees the key pasted into Settings.
  `FluxFilesPlugin::seedLicenseEnv()` is removed.
- **New-form public links.** Share and Intake links minted by the plugin are now the site's REST
  page URL (`/wp-json/fluxfiles/v1/api/fm/<share|intake>/page?token=...`, the `?rest_route=`
  form on plain permalinks) instead of `public-link.php?page=...&blog=...`. `public-link.php`
  keeps serving links issued earlier. On multisite the REST page route honours a `?blog=N`
  hint with a validated `302` to that site's own page (unknown, deleted, archived or spam
  blog: `404`).
- **`public-link.php` is now a WordPress-free redirect shim.** It no longer loads WordPress: it
  whitelists `page` (`share`/`intake`, else `404`), keeps `token` and a numeric `blog`, and answers
  a relative `302` to `<site root>/?rest_route=/fluxfiles/v1/api/fm/<page>/page` (root and
  subdirectory installs) with `Referrer-Policy: no-referrer` and `Cache-Control: no-store`. To be
  deleted once old links have expired.
- **WordPress HTTP API for core's outbound calls.** New `WpHttpTransport`
  (`HttpTransportInterface` over `wp_remote_request`, no redirects, never throws) is injected into
  `AiTagger` and `BucketDoctor`, so they honour the host's proxy and SSL settings. URL import and
  the bucket doctor's DNS-pinned probe keep cURL.
- **Diagnostics respect `WP_DEBUG`.** `FluxFilesPlugin::debugLog()` replaces the plugin's raw
  `error_log()` calls and is installed as core's `Log` sink; nothing is written unless `WP_DEBUG`
  is on.
- **Bundled core version.** `build-wordpress.sh` stamps `FLUXFILES_CORE_VERSION` (latest
  `core-v*` tag) into the built plugin (`scripts/stamp-wp-version.py` takes it as a third
  argument); Site Health shows "Bundled core" and About reports it.
- `docs/design/WPORG-SPLIT-DESIGN.md`: records that there are no existing paid WordPress users,
  so the 1.0.5 bridge, the updater hold and the update-server bridge are dropped (phase 4 is
  folded into phase 5).

## [1.0.13] — 2026-11-06

> Released: `laravel-v1.0.3`, `core-v1.1.0` (BREAKING). The WordPress changes ship with the next WordPress release, which bundles core 1.1.0.

### Removed

- **BREAKING (core-v1.1.0): the legacy in-core Share/Intake/retention/fixity/verify code is
  gone.** The modules own it now, so core needs current modules: `share` >= 1.4.0,
  `intake` >= 1.5.0, `legal-hold` >= 1.2.0 and `audit-export` >= 1.1.0, and
  `fluxfiles/laravel` >= 1.0.3 (core's `composer.json` carries `conflict` entries for older
  ones). Removed: `api/PublicLinks.php` (the three helpers that remain are now
  `api/helpers.php`: `ff_str_param`, `ff_public_meta_repo`, `ff_sso_rate_limit`),
  `FileManager::runRetention()` / `runFixityCheck()`, `FixityChecker`,
  `AuditChain::verify()` / `trustedEntries()`.
- An installed module that predates the interface core now calls answers
  `501 module_update_required {module}` (run `fluxfiles update <module>`) on its public routes,
  `/retention/run`, `/fixity/check` and `/audit/verify`. With the module not installed
  nothing changes (`501 module_not_installed`, then `402`/`403` as before).
- `public/share.html` and `public/intake.html` are redirect stubs to
  `../api/fm/<id>/page` (query and hash kept), so links issued earlier keep working.
- Added `ModuleRegistry::requireCapability()` (the gate plus the interface check).

### Added

- `FileManager::retentionRules()` returns the token's sanitised `retention_rules`, so a
  module can drive the retention sweep through the `removeKeys()`/`isHeld()` seams.

### Changed

- Test-only: the audit-chain tests verify through `tests/support/chain-verify.php`, a
  verbatim copy of `AuditChain::verify()`, instead of the shipped method. No behaviour change.
- **Laravel adapter dispatches Share/Intake and the compliance routes through the modules.**
  The public `share/*` and `intake/*` routes now go through `PublicRoutes::dispatch()` with a
  `PublicContext` built from the app's own disks, metadata repo, secret and `ModuleRegistry::license()`,
  instead of requiring core's legacy `api/PublicLinks.php`. The recipient pages are
  served by `PublicRoutes::page()` behind the same gate, and `{prefix}/share/page` and
  `{prefix}/intake/page` are now proxied (`public/share.html` and `public/intake.html` keep
  working). `/retention/run`, `/fixity/check` and `/audit/verify` use the module's
  `RetentionProviderInterface` / `FixityProviderInterface` / `AuditVerifierInterface` when
  present and fall back to core's built-in code on older modules; a module too old for either
  answers `501 module_update_required`. Without the module installed, status codes and error
  codes are unchanged. Floor raised to `fluxfiles/fluxfiles ^1.0.4` (lock refreshed to v1.0.7).
  `public/share.html` and `public/intake.html` now return the gate's JSON envelope
  (500 / 501 / 402) instead of always answering 200 HTML when the module is missing or
  unlicensed; the 402 may now carry `license_expired`. The landing pages now come from the
  module, so a customised `share.html` under a custom `FLUXFILES_BASE_PATH` is no longer used.
  Ships as `laravel-v1.0.3`.
- **WordPress dispatches the public Share/Intake routes and the retention / fixity /
  audit-verify handlers to the installed module** instead of calling legacy code inside
  core. Public JSON/bytes routes go through `PublicRoutes::dispatch()` with a host-injected
  `PublicContext` built from the plugin's own licence option. The recipient pages
  (`public-link.php` and the new REST `share/page` / `intake/page` routes) share one helper,
  `FluxFilesPlugin::servePublicPage()`, which repeats the gate (secret configured -> module
  installed -> licensed) and injects the WordPress REST base into the page (core's
  `dispatch()` would hard-code the standalone `/api/fm`); on multisite it reads the secret
  and licence of the link's own blog. A gate failure answers core's JSON envelope
  (`500 server_error`, `501 module_not_installed` / `module_update_required`, `402
  license_required` or `license_expired`) instead of a bare page. Frame-ancestors follows
  the WordPress UI policy (`fluxfiles_frame_ancestors`). A module that predates the seams
  answers `501 module_update_required`. Behaviour with no module installed is unchanged
  (501 `module_not_installed`, 402 `license_required`). The WordPress adapter now
  requires core `^1.0.4`.

## [1.0.12] — 2026-11-06

### Added

- **Operator "About" report.** `fluxfiles about [--json]` (new `AboutInfo` provider in
  core) shows the exact core version and its source, PHP, storage backend, disks by
  driver only, each paid module (installed, version, licensed, enabled, required core),
  virus/DLP state, and external tools (GD/Imagick, ffmpeg, Ghostscript vs its 10.05.0
  floor, Tesseract, ClamAV reachability). It never includes keys, credentials, endpoints
  or paths. WordPress gets a Site Health > Info section (sensitive rows `private`);
  Laravel registers it in `php artisan about` when available. Both degrade gracefully
  against an older core, so no adapter floor change.
- **`THIRD-PARTY-NOTICES.md`** in core (and the WordPress plugin zip), plus the missing
  licence texts for the vendored CodeMirror 5.65.16 and the bundled DejaVu Sans font.

- **About dialog and light white-label (free, core).** A quiet "About" link in the sidebar
  footer opens a dialog with the MIT licence, a third-party-notices link and a docs link (no
  version number is shown). New optional claims: `about` (false hides it), `brand_name`
  (plain text, <= 60 chars), `brand_logo_url` (https only) and `accent_color` (strict hex,
  applied as the `--ff-primary` custom property). Invalid values are dropped on decode;
  default look is unchanged. The Node, Python, Laravel and WordPress adapters take them as typed options and also via the `claims` map. New
  strings under `about.*` in all 16 languages.

> Released: `core-v1.0.7`, `laravel-v1.0.2`. The WordPress Site Health section and the watermark-font fix ship with the next WordPress release.

## [1.0.11] — 2026-11-06

> Released: `core-v1.0.6`.

### Fixed

- **The module update channel could install a module that needs a newer core.** Share
  1.4.0, intake 1.5.0, legal-hold 1.2.0 and audit-export 1.1.0 require core `^1.0.4`, but
  that floor was enforced only by Composer; `fluxfiles update <module>` bypasses it, so a
  site on core 1.0.3 could install one and then hit `Interface "FluxFiles\PublicModuleInterface"
  not found` on every route touching the module. `scripts/pack-modules.php` now writes each
  module's core constraint into the catalogue as `requires_core` (and keeps earlier builds
  under `releases`); the update server signs it into the manifest and serves the newest
  release the client's core can host; `UpdateClient::assertCoreCompatible()` refuses the
  rest with a message to update core first. New `CoreVersion::current()` /
  `CoreVersion::satisfies()`. An unknown core version (git checkout) is refused unless
  `fluxfiles update <module> --force`. Old clients (<= 1.0.5) send no `core_version`, so the
  server treats them as 1.0.3 and never offers a floor above `^1.0.3`. New error code
  `core_update_required` (16 languages).

## [1.0.10] — 2026-11-06

> Released: `core-v1.0.5`.

### Fixed

- **Intake portal uploads with virus or DLP scanning failed with a 500 on Laravel and
  WordPress (regression in core-v1.0.4).** The scanner closures in the legacy intake handler
  read `$license` without capturing it, so every scanned anonymous upload hit a `TypeError`.
  It failed closed (nothing unscanned was stored), but scanned portals were unusable. Both
  closures now capture it, and a new unit test checks every closure in `PublicLinks.php`
  for uncaptured variables. Laravel picks this up through `fluxfiles/fluxfiles ^1.0.1`; the
  WordPress plugin was not affected (1.0.4 bundles an earlier core).

## [1.0.9] — 2026-11-06

> Released: `ckeditor4-v1.0.1`, `tinymce-v1.0.1`, `summernote-v1.0.1`, `ckeditor5-v1.0.2`.
> The WordPress icon change ships with the next WordPress release.

### Changed

- **One toolbar glyph for every editor adapter, drawn from the logo.** CKEditor 4,
  CKEditor 5, TinyMCE and Summernote (and the WordPress block and media button) now use the
  same icon: the logo's square folder with an "F", which still tells it apart from the
  editor's own folder/browse buttons. It is monochrome `currentColor`, so it follows each
  editor's theme. Previously the editors used a wider generic folder.

## [1.0.8] — 2026-11-06

> Released: `core-v1.0.4`.

### Added

Seams for the WordPress.org split (`docs/design/WPORG-SPLIT-DESIGN.md`, phase 1). Behaviour is
unchanged: nothing moves or is removed in this release, and every old code path stays as the
fallback. This is the first core a module that implements the new hooks can require.

- **Licence seam.** `ModuleRegistry::license()` returns the licence every gate consults; by default
  the same `LicenseManager::fromEnv()` as before. `ModuleRegistry::setLicenseResolver()` lets a host
  that keeps the key elsewhere supply its own, and a build without `LicenseManager` gets
  `NoLicense` (nothing entitled). The gate and `ComplianceScorecard` now take a
  `LicenseCheckInterface`.
- **`ModuleAutoloader::register($bases)`.** The paid-module autoloader as a class that accepts any
  number of base directories. `modules-autoload.php` registers the same two layouts as before.
- **Public Share/Intake routes through `PublicRoutes`.** `PublicRoutes::dispatch()` is the gate
  (secret, then `501 module_not_installed`, then `402 license_required`/`license_expired`) and hands
  the request to a module that implements `PublicModuleInterface`. A module release from before the
  interface is served by the in-core handlers exactly as before. New `GET /api/fm/share/page` and
  `GET /api/fm/intake/page` serve the recipient pages with the API base injected as
  `<meta name="fm-api-base">`; `/public/share.html` and `/public/intake.html` keep working and now
  read that tag first.
- **`HttpTransportInterface`** (default `CurlTransport`, the current cURL behaviour) for the AI
  tagger, the bucket doctor's unpinned probe and OIDC discovery. URL import keeps its DNS-pinned
  cURL, and so does the bucket doctor's pinned (BYOB) fetch.
- **`Log::warn()` / `Log::setSink()`** replaces `error_log()` in the shipped core files (default
  output is unchanged).
- **`FileManager` sweep helpers for modules:** `filesystemFor`, `scopedKey`, `relativeKey`,
  `isVisibleKey`, `isHeld`, `visibleFiles` and `removeKeys`. They wrap the existing private logic:
  all of them check the disk, `filesystemFor`/`visibleFiles`/`removeKeys` also check the
  permission, `visibleFiles` hides reserved and hidden keys (it does not filter by `owner_only`,
  as listings never did), and `removeKeys` enforces `owner_only`, the `delete` permission,
  scope and legal holds per key.
- `/retention/run`, `/fixity/check` and `/audit/verify` hand the work to the `legal-hold` /
  `audit-export` module when it implements the new `RetentionProviderInterface`,
  `FixityProviderInterface` or `AuditVerifierInterface`, and fall back to core's own copy when
  it does not.
- The recipient page routes send the same `frame-ancestors` policy as `/public/index.html`
  (`FLUXFILES_FRAME_ANCESTORS` / `FLUXFILES_ALLOWED_ORIGINS`).
- A licence resolver that throws is logged and treated as unlicensed.
- New error code `module_update_required` (501, translated in all 16 languages). Nothing returns
  it yet; it is reserved for the release that removes the fallbacks.
- `scripts/pack-modules.php` packages a module's top-level `public/` beside `src/`.
- `aws/aws-sdk-php` is trimmed to its `S3` and `Sts` services on a root `composer install`.

## [1.0.7] — 2026-11-06

> Released: `ckeditor5-v1.0.1`.

### Fixed

- **CKEditor 5: the "Insert image via FluxFiles" entry never appeared in the image insert
  dropdown with the default configuration.** CKEditor 5 renders only the integrations named
  in `image.insert.integrations`, and the plugin registered itself without being listed. It
  now adds `fluxfiles` to the default list; a list you set yourself is left alone (add
  `'fluxfiles'` to it to show the entry). The dropdown entry is also labelled "Insert image
  via FluxFiles" instead of "FluxFiles".

### Tests

- Real-browser end-to-end specs for the CKEditor 5, CKEditor 4, TinyMCE and Summernote
  adapters against a live core and the real picker iframe
  (`packages/core/tests/editors/real-picker.spec.ts`), run by the `editor-e2e` CI job.

## [1.0.6] — 2026-11-06

> Released: `ckeditor5-v1.0.0`.

### Added

- **CKEditor 5 adapter (`@fluxfiles/ckeditor5`).** A `FluxFiles` plugin (TypeScript, ESM, peer
  dependency `ckeditor5` >= 42) registers the `fluxfiles` toolbar item and command. It opens the
  picker through the SDK and inserts the selection: images as image elements (`src`, `alt` from the
  metadata, `srcset` when the payload carries `img_srcset` and the image plugin allows it), other
  files as links, every file of a multiple selection. Configured under `config.fluxfiles` with the
  CKEditor 4 option names plus `token` as a getter and `onTokenRefresh`. When `ImageInsert` is
  loaded it also adds "Insert image via FluxFiles" to the image insert dropdown. The plugin embeds
  no CKEditor licence key; the editor's own `licenseKey` is set by the host app.

## [1.0.5] — 2026-11-06

> Released: `wordpress-v1.0.4`.

### Fixed

- **WordPress multisite: Share and Intake links could open the wrong site.** A link minted
  while another blog was active (code running inside `switch_to_blog()`, e.g. a network-level
  integration) pointed at the request's site, so its token was checked against that site's
  secret and storage root and the link failed. Links minted in a site's own admin were already
  correct. Links now carry the minting site's blog id on multisite (`&blog=N`); it must be a
  canonical id of a live site (anything else is a 404) and only selects that site's REST API,
  where the token is verified with that site's own secret. A swapped id fails that check. Not a
  data leak. Single-site links are unchanged.
- **WordPress: Share and Intake links did not work on sites using plain permalinks.** The REST
  base there is `index.php?rest_route=…`, and the landing pages appended `?token=…` as a second
  query string. They now join with `&` when the base already has one.

## [1.0.4] — 2026-11-06

> Released: `core-v1.0.3`, `wordpress-v1.0.3`.

### Security

From a security audit of core-v1.0.2.

- **WordPress multisite: every site shared one storage root with an empty token prefix (High).**
  A sub-site administrator, or any author, could list, read, change and delete the files of every
  other site on the network, and read the shared `_fluxfiles/` index, audit log and trash. Each
  site now has its own root, `wp-content/fluxfiles/sites/<blog_id>/` (uploads, `_fluxfiles/`,
  rate-limit state and the local disk URL all follow); blog 1 uses `sites/1/` too. Single-site
  installs are unchanged. **Multisite operators must move their existing files; see Upgrading.**
- **`chmod` ignored `owner_only` for folders and for the tenant root (Medium).** On an SFTP disk an
  `owner_only` user could change the mode of a folder full of other people's files, or of the
  root itself. A folder target now needs the caller to own everything inside it, and the tenant
  root is refused (`403 chmod_root_forbidden`, translated in all 16 languages). Also, a token
  with `owner_only` and no `allow_chmod` claim now decodes `allow_chmod` as off instead of on;
  an explicit `allow_chmod: true` still wins, and the role presets already set it explicitly.
- **BYOB `/img` responses were cacheable by shared caches (Low).** The `Cache-Control` choice read
  a variable that was not in scope, so a BYOB image URL (which carries the encrypted disk
  config) got `public, max-age=31536000, immutable`. It is now `private, no-store`.
- **SSRF guard missed special-purpose address ranges (Low).** `192.0.0.0/24`, `192.0.2.0/24`,
  `192.88.99.0/24`, `198.18.0.0/15`, `198.51.100.0/24`, `203.0.113.0/24`, `224.0.0.0/4`,
  `240.0.0.0/4` and, for IPv6, `64:ff9b:1::/48`, `::ffff:0:0:0/96`, `fec0::/10`, `100::/64` and
  `ff00::/8` are now refused through an explicit CIDR list instead of depending on the PHP
  version's reserved-range filter.
- **WordPress plugin zip exposed the raw UI pages (Low).** `public/index.html`, `share.html` and
  `intake.html` could be opened directly under `wp-content/plugins/fluxfiles/public/`. The
  build now writes a deny `.htaccess` and a 403 `index.php` there; the REST route still reads
  the pages from disk. nginx ignores `.htaccess`, so on nginx add
  `location ^~ /wp-content/plugins/fluxfiles/public/ { deny all; }`.

### Fixed

- `chmod` on a folder fails closed under `owner_only`: if the folder's contents cannot be
  listed to check ownership, the request is refused with 403 instead of being applied.
- WordPress: a site that never ran activation (every multisite sub-site) now gets its
  `uploads/` folder, with the deny `.htaccess` and `index.php`, on the first request, before
  the first upload is written.
- `POST /api/fm/extract` returned the raw `dest` it was given (for example `../tenantB`) even
  though the write was sandboxed. It now returns the normalised destination relative to the
  caller's root. The bundled UI does not read this field.
- The SSO `#boot=` hand-over is documented as short-lived (60 s) and replayable within that
  window, not "one-time": no server-side session store exists to enforce single use.

### Upgrading

- **WordPress multisite only.** Files used to live in `wp-content/fluxfiles/uploads/`; each
  site now reads `wp-content/fluxfiles/sites/<id>/uploads/`. The first request after the update
  already creates that folder (with a generated `.htaccess`, `index.php` and `_fluxfiles/`), so
  a plain `mv` of the old folder fails. Do this, in order, from `wp-content/`
  (full text: `packages/wordpress/README.md`, "Upgrading to 1.0.3 on multisite"):
  1. `<id>` is the blog id of the site that owned the files, normally `1`
     (`wp site list --fields=blog_id,url`). If other sites' files are in the shared folder,
     move their subfolders into those sites' own `uploads/` first.
  2. Enable maintenance mode and back up `wp-content/fluxfiles/`.
  3. `rm -rf fluxfiles/sites/<id>/uploads/_fluxfiles`: the freshly generated bookkeeping is
     discarded, so the legacy index, audit log and trash win.
  4. `rsync -a fluxfiles/uploads/ fluxfiles/sites/<id>/uploads/`, then check that
     `rsync -ain --checksum fluxfiles/uploads/ fluxfiles/sites/<id>/uploads/` prints nothing
     and the new folder holds at least as many files. Only then `rm -rf fluxfiles/uploads`.
  5. For each site you moved files to, rewrite the URLs stored in its attachments: run
     `wp search-replace '/wp-content/fluxfiles/uploads/' '/wp-content/fluxfiles/sites/<id>/uploads/' --url=<site-url> --dry-run`
     first, then without `--dry-run` once the files are confirmed at the new path. Use `--url`,
     not `--network` or `--all-tables`.
  6. `wp fluxfiles seed --url=<site-url>` (keeps existing index entries, adds missing files),
     then leave maintenance mode.

  On nginx the notice in Settings → FluxFiles shows the matching `sites/<id>/uploads/` rule.
- **`owner_only` tokens that relied on the default `allow_chmod`** now need `allow_chmod: true`
  to chmod on an SFTP disk.

## [1.0.3] — 2026-11-06

> Released: `core-v1.0.2`, `sdk-v1.0.1`, `wordpress-v1.0.2`.

Found by reviewing the README against the code.

### Added

- **`FLUXFILES_DISKS_CONFIG`: keep the disk config outside the package.** An absolute path to a
  PHP file returning the disks array replaces `config/disks.php` entirely, so a
  `composer require` install keeps its disks across `composer update`. A missing, unreadable
  or non-array file is an error (HTTP 500 from the API, stderr and exit 1 from the CLI),
  never a silent fallback to `local`; over HTTP the error is a generic 500 (the path and
  detail go to the server log only). The path must be absolute and the file must not print
  anything. It applies to the API, the CLI and the scripts, and
  only the server environment can set it.

### Upgrading

- **Review any cron job or CI step that runs `fluxfiles index`.** Its flags were silently
  ignored before and now take effect, and a typo or stray argument now exits 1. In
  practice: `--disk=s3 --hash` now really downloads the whole bucket to hash it, `--owner`
  now stamps `uploaded_by`, `--readonly` now marks the entries, `--path` now limits the
  scan, and `--dry-run` now stops writing (an invocation that relied on the old behaviour
  to actually write will stop doing so). An empty value such as `--path=` is refused.

### Fixed

- **`fluxfiles index` ignored every flag.** PHP's `getopt()` stops at the first non-option
  argument, which is `index`, so `--dry-run` was dropped and the indexer wrote `_fluxfiles/`
  index files for real, while `--disk`, `--path` and `--owner` were dropped too and it always
  indexed the whole `local` disk. The flags are now parsed by hand, as `serve` already did, and
  an unknown option or a missing value is rejected with an error.
- **The `onSelect` payload was missing `created` and `modified`.** The README documents both
  (unix seconds: the stable upload time and the live storage mtime), but the UI never sent them.
- **SDK: `import type { FluxFile, FluxFilesOpenOptions, FluxFilesSDK } from 'fluxfiles'` failed.**
  `fluxfiles.d.ts` declared its interfaces at module level without exporting them. They now live
  in a `FluxFiles` namespace merged with the existing `export =` value, so named type imports,
  the default import and the UMD global all work. `FluxFile.modified` was typed `string` but is a
  number of unix seconds; `FluxFile.created` was missing.

## [1.0.2] — 2026-10-31

> Released: `core-v1.0.1`, `laravel-v1.0.1`, `wordpress-v1.0.1`.

Found by running SFTP for real through both adapters
(`packages/core/tests/modules-live/sftp/run.sh`).

### Fixed

- **Laravel: saving a file in the code editor stripped its leading and trailing
  whitespace, on every disk.** Laravel's global `TrimStrings` middleware rewrote the text,
  removing the first line's indentation and the final newline. The text is now read from
  the raw request body. Files saved with an earlier version may need checking if they are
  sensitive to indentation, such as YAML or Python.
- **BYOB SFTP: downloads and previews failed with a 403** in core and both adapters. `/stream`
  and `/img` have no access JWT, so the disk was unknown to them. Per-file tokens now carry
  the disk config AES-GCM encrypted, never as plaintext, with their lifetime capped at 30
  minutes. `/img` on BYOB S3 disks is fixed the same way.
- **BYOB disks: search, folder search, quota and usage failed** on both adapters with
  `Disk is not configured`.
- **`FLUXFILES_SSRF_ALLOW_HOSTS` had no effect on the adapters or the core CLI**, so a server
  on a private network was always refused.
- **`FLUXFILES_SSRF_ALLOW_HOSTS` did not do what its documentation said.** A `host:port`
  entry never matched an SFTP host, a listed `.local`/`.internal` name was still refused,
  and BYOB S3 endpoints ignored the list. All three now work; a `host:port` entry matches
  that port only.
- **Laravel: `/stream` and `/img` links ignored a custom `route_prefix`.**
- **`/img`: a disk failure during a transform returned an unhandled error** that could
  include an absolute path. It now returns a plain 502.

### Security note

A BYOB disk's download and preview URLs now contain its encrypted config, so copies in
access logs can be decrypted by anyone who later obtains `FLUXFILES_SECRET`. Rotate the
secret if it is exposed. BYOB `/img` responses are no longer publicly cacheable.

## [1.0.1] — 2026-10-30

> Released: `react-v1.0.1`. Nothing else changed.

### Fixed

- **`@fluxfiles/react` ships as 1.0.1, not 1.0.0.** npm refused the 1.0.0
  publish: an earlier, since-removed package under that name had already used
  the version number, and npm never lets a version number be published twice. The code is
  identical to the `react-v1.0.0` tag; only the version number changed.

## [1.0.0] — 2026-10-30

> Released: `core-v1.0.0`, `laravel-v1.0.0`, `wordpress-v1.0.0`, `sdk-v1.0.0`,
> `react-v1.0.0` (npm: published as 1.0.1, see above), `vue-v1.0.0`, `node-v1.0.0`, `mcp-v1.0.0`, `ckeditor4-v1.0.0`,
> `tinymce-v1.0.0`, `summernote-v1.0.0`, `python-v1.0.0`.
> Paid modules accept core `^0.2.N || ^1.0` in these patch releases:
> `share v1.3.2`, `intake v1.4.2`, `versioning v1.3.3`, `webhooks v1.1.6`,
> `ai v1.2.4`, `ocr v1.2.2`, `virus v1.2.3`, `backup v1.3.3`, `c2pa v1.2.2`,
> `audit-export v1.0.5`, `sso v2.1.3`, `dlp v1.0.6`, `legal-hold v1.1.3`.

The first stable release. Every package moves to 1.0.0. The Laravel and
WordPress proxies now run on the same core code as the standalone app instead
of their own copies.

### Upgrading from 0.x

- **Laravel:**
  - the package now requires `fluxfiles/fluxfiles ^1.0.0`;
  - with `storage_backend = db`, publish and run the new migration, because
    the rate limiter now lives in its own `fluxfiles_rate_limits` table (the
    connection's table prefix applies):
    `php artisan vendor:publish --tag=fluxfiles-migrations` then
    `php artisan migrate`.
  - The migration creates and drops only `fluxfiles_rate_limits`; an app's
    own `rate_limits` table is never touched.
  - Until the migration runs, the adapter uses the file limiter and logs that
    at most once a minute.
- **WordPress:**
  - the plugin creates its `fluxfiles_rate_limits` table itself (schema
    1.5.0) in db mode;
  - the licence entered under Settings → FluxFiles keeps unlocking every paid
    module.
- **Paid modules:** update to the patch releases listed above. Older module
  releases only accept core 0.2.x.

### Changed

- **Laravel and WordPress use the shared core classes** (`MediaEndpoint`,
  `AuditPolicy`, `FileManagerFactory`, `Claims::requirePerm()`/
  `requireDisk()`, `Db\MetadataRowLogic`) instead of their own ports of core
  code. About 2,100 duplicated adapter lines are gone. The bugs that came from
  that duplication can't come back: the X-Accel encoding, the audit/webhook
  event names, the audit key of refused writes, and 403s without an error
  code.
  - Response codes are unchanged. On every remaining route, old and new
    adapter code gave identical status and `error_code`: 93 controller calls
    on Laravel, 1,400 REST cases on WordPress.
- **Watermark overlay works through the proxies.** Laravel and WordPress now
  forward `watermark_enabled`, and `/img` composites the watermark as the
  standalone app does. Before, the proxy refused a watermarked token with a
  415.
- **Rate limits follow `storage_backend = db` in the proxies too.** Media
  buckets use core's defaults and env vars: `FLUXFILES_STREAM_RATE_LIMIT`
  (300/min) and `FLUXFILES_IMG_RATE_LIMIT` (120/min).
- **Activity log in DB mode:** `/audit` pages and fixity checks read a window
  of the audit log instead of loading the whole table.
- **Audit detail now matches core** in the proxies:
  - the `chmod` and `audit_purge` lines no longer carry an extra detail;
  - `version_restore` records `version=<id>`;
  - the webhook `name` on rename is the new name.
- **Laravel webhooks and audit detail now match core:**
  - `chunk/presign` emits a `chunk_upload` event per call, i.e. one per part;
  - `restore` and `purge` report the path from the request body, not the
    trash id;
  - `presign` and `webhook_test` report the disk from the request body
    (default `local`), not the first allowed disk.
- **WordPress rate-limit table:** if it is missing or unusable, the plugin
  tries once to recreate it and otherwise uses the file limiter. It no longer
  answers 500 on every call.
- **`@fluxfiles/sdk` 1.0.0:** the minified bundle now includes the check that
  a message really comes from the FluxFiles iframe
  (`e.source !== iframe.contentWindow`). `fluxfiles.js` already had it, but
  the shipped min file didn't.
- **Core:** `RateLimiterDbStorage` and `RateLimiterFactory::makeDb()` accept an
  optional table name (default `rate_limits`, so nothing changes).

### Fixed

- **Laravel DB mode with a table prefix:** the Activity panel, fixity check,
  audit export and audit verify no longer fail with
  "no such table: fluxfiles_audit_log".
- **WordPress `/attach` refuses with `403 download_forbidden`** when the token
  can't download originals: `allow_download=false`, which a watermark forces.
- **Renaming, moving or copying a missing file returns `404 not_found`**
  instead of 500 (core, Laravel, WordPress).

## [0.3.44] — 2026-10-30

> Released: `core-v0.2.117`.

Round 3, step 1: logic that core and the Laravel/WordPress proxies each
implemented separately is extracted into shared core classes. Core's own
behaviour is unchanged; the adapters move onto these classes in the next
release.

### Changed

- **New shared core classes; `api/index.php` now uses them** (2,882 → 1,943
  lines):
  - `MediaEndpoint` for `/stream` and `/img`;
  - `AuditPolicy` for audit actions, details, refused-write and
    access-denied entries;
  - `FileManagerFactory` for wiring quota, scanners (virus/DLP stay
    fail-closed), versioning, AI and webhooks;
  - `Claims::requirePerm()` and `Claims::requireDisk()`;
  - the `Db\MetadataRowLogic` trait for the methods the three DB metadata
    handlers had copied verbatim;
  - `RateLimiterFactory::makeDb()` and `makeFile()`.
- **How equivalence was checked.** An independent review compared the old and
  new code:
  - all 17 self-booting e2e suites give identical results;
  - 46 `/stream` and `/img` requests give byte-identical responses;
  - 40,000 randomised audit cases show no difference.
- **One input now behaves differently.** A write route that received a scalar
  JSON body (e.g. `"x"`) used to answer 500 after the write had succeeded,
  and logged no audit line. It now answers 200 and logs it.

## [0.3.43] — 2026-10-30

> Released: `core-v0.2.116`, `laravel-v0.2.58`, `wordpress-v0.2.74` (the plugin bundles core).

Round 2 of the code review, plus fixes found by independent reviews of round 1
and round 2.

### Security / data loss

- **Bulk operations could lose other users' changes on S3, R2 and SFTP disks.**
  This bug shipped in 0.2.115.
  - Zip extract, folder restore, empty trash and retention held the trash
    manifest and the indexes in memory, for up to 5 seconds or 500 entries.
  - These disks have no file lock, so another user's trash entry, upload or
    new folder written during that time was overwritten when the batch was
    saved. For example, a file trashed while someone else emptied the trash
    became unrestorable.
  - Batching now applies only on disks that hold a real lock. Other disks
    read, change and write each entry one at a time, as before 0.2.115.
- **`owner_only` could be bypassed on S3 for files rewritten in place.**
  Editing a file's content, extracting over an existing file, module writes,
  watermark changes and multipart uploads dropped the owner header. That bug
  predates this release.
  - Every S3 write now carries the right owner: the existing owner when a file
    is overwritten, the writer for a new file.
  - Moves keep the source file's owner on every backend.
- **Folder `owner_only` check is never laxer than the metadata.** When the
  index and the file's own metadata disagree about the owner, a deny from
  either one wins.
- **Public local disks create folders `0755`** (issue: files in new folders
  returned 403/404 when nginx and php-fpm run as different users). Before,
  Flysystem created them `0700`.
  - A private disk keeps `0700`.
  - `_fluxfiles/` is forced to `0700` on every disk, because it holds the
    audit log, the index and the bytes of trashed files.
  - `docs/guides/DEPLOYMENT.md` has a one-time `chmod` for folders created by
    older versions.

### Performance

- **Quota checks walk storage once instead of twice** when both
  `max_storage_mb` and `max_files` are set. Enforcement is always a live walk;
  only the `/quota` meter may show a figure up to 120 s old.
- **S3 metadata is written with the upload.** An upload no longer issues a
  self-copy of the object, and a metadata edit copies the object only when a
  header-backed field changes. Before, every upload copied the whole object
  again; in DB mode a rename copied it twice.
- **S3 objects over 5 GiB:** a metadata change that would need the object
  re-copied now fails with `422 metadata_object_too_large` instead of leaving
  stale headers behind.
- **UI:**
  - The UI now loads `fm.min.js` and `fm.min.css`, which cuts what the browser
    downloads from about 96 KB to about 59 KB gzipped. The sources are kept,
    and CI fails when the minified files are stale. Set `FLUXFILES_DEBUG=true`
    to load the sources instead.
  - Alpine.js now ships with FluxFiles (same version and bytes), so the UI no
    longer needs unpkg and works offline or on air-gapped installs.
  - `fm.js` is deferred.
  - Sorting a large folder is about 15 times faster.
- **Asset caching:**
  - Versioned assets are cached for a year, but only when the `v=` value is a
    real content hash. Lazily loaded libraries carry their own hash.
  - Laravel and WordPress check `v=` against the file before marking it
    immutable.

### Upgrade notes

- **Webhook consumers:** since 0.3.42, content edits made through the
  Laravel/WordPress proxies are sent as `content_update`, no longer
  `content_edit`. Update any `webhook_events` filter that names the old event.
- **Rate limits:** since 0.3.42, rate limits are stored per user. Upgrading
  resets the current counters once. Nodes that share a storage path should be
  upgraded together, or they keep resetting each other.
- **Folder permissions:** existing folders created as `0700` before this
  release keep that mode. Run the command in `DEPLOYMENT.md` once.

## [0.3.42] — 2026-10-30

> Released: `core-v0.2.115`, `laravel-v0.2.57`, `wordpress-v0.2.73` (the plugin bundles core).

Results of a code review of performance, correctness and core/proxy drift.

### Fixed

- **Renaming, moving or copying a file wiped its index entry.** After the
  operation the entry lost `file_hash`, `mime`, `size`, `modified`, `created`
  and the image dimensions, and empty text fields came back as `""` instead of
  `null`. This broke srcset, the duplicate finder, and date/size sorting. The
  whole entry is now carried to the new key: JSON backend, core DB backend,
  and the Laravel and WordPress DB handlers.
- **Emptying the trash could stop with a TypeError** when a random trash id
  happened to be all digits: PHP turns such an array key into an int, and
  `removeTrash()` expects a string. The trash listing also returned that id
  as a number. Both paths now cast it back to a string.
- **Laravel/WordPress: X-Accel-Redirect paths were not percent-encoded.** A
  file name containing `%`, `?` or `#` returned 404 or was cut short behind
  nginx. Core fixed this in 0.2.101, but the proxies' copies never got it.
- **Laravel/WordPress audited and announced content edits as `content_edit`.**
  Core and the UI's Activity labels use `content_update`, which both proxies
  now use too, for the audit line and the webhook event alike.
- **Laravel logged a virus/DLP-blocked upload under the bare file name**,
  without its folder. It now uses the same key as core and WordPress.
- **21 permission errors per proxy had no error code**, so the UI couldn't
  translate them. They now carry the codes core uses (`disk_denied`,
  `permission_denied`, `path_denied`). A guard test fails on any new uncoded
  403.

### Performance

- **Bulk operations update the index once instead of once per file:** zip
  extract, folder restore, empty trash and retention. A 50-entry zip went
  from 100 index writes and 50 `dirs.json` writes to 1 of each. For very
  large runs the index is saved every 500 entries or 5 seconds, so other
  requests aren't blocked for minutes.
- **`dirs.json` is written only when a new folder appears.**
- **Rate limiting no longer goes through one global lock.** Each user and
  action gets its own file under `rate_limit.d/`. At 1,000 active users a
  request went from 16 ms to 0.2 ms. Deleting `rate_limit.json` still resets
  every limit.
- **DB backends (core, Laravel, WordPress) load the metadata for a list page
  with one query per 500 keys** instead of one query per file.
- **Folder delete/rename/move with `owner_only`** checks ownership with one
  bulk metadata read and doesn't re-read each file's size.
- **Standalone boot skips the `/api/fm/lang` request** when the page already
  carries its translations. It used to run, one call after another, before
  the file list loaded.
- **Caching and compression:**
  - `index.html` now has an ETag and returns 304. Demo mode, which puts a
    per-visitor token in the page, does not.
  - Lazily loaded editor libraries carry a version query, so a
    long-cached old copy isn't used after an upgrade.
  - The Docker image's nginx turns on gzip (fm.js goes from 236 KB to 57 KB)
    and caches versioned assets for a year.
  - Laravel and WordPress serve versioned assets as immutable for a year and
    answer 304. WordPress used to re-send fm.js every 5 minutes.
  - `docs/guides/DEPLOYMENT.md` has a new "Compression" section.

## [0.3.41] — 2026-10-30

> Released: `core-v0.2.114`, `wordpress-v0.2.72` (the plugin bundles core).

### Added

- **Full-window PDF viewer.** A PDF was only viewable in the detail panel's
  thumbnail-sized preview. An expand button (⤢) on that preview now opens the
  same PDF in an overlay that fills the window, using the browser's own viewer
  (page thumbnails, zoom, search, rotate, print). The top bar has the file
  name and four buttons: full screen, open in a new tab, download and close.
  - **Full screen** uses the Fullscreen API on the viewer. In an embedded
    iframe it needs the host page to allow fullscreen; otherwise it shows the
    same notice as the app's fullscreen button.
  - **Touch devices** open the PDF in a new tab instead, since mobile
    browsers barely render a PDF inside `<embed>`.
  - **Expiring URLs:** an S3/R2 presigned URL or a gated `/stream` link is
    re-presigned before the viewer or the new tab opens.
  - **Download:** the button is hidden when the token can't download. A token
    with `allow_download=false` gets no PDF preview at all, as before, because
    a browser PDF viewer can always save the file.
  - New `pdfview.*` strings in all 16 languages.

## [0.3.40] — 2026-10-30

> Released: `tinymce-v0.3.5`, `ckeditor4-v0.3.5`, `summernote-v0.1.5`.

### Changed

- **Editor toolbar icon now shows an "F" inside the folder** (TinyMCE,
  CKEditor 4, Summernote). The plain folder looked like the editors' own
  folder and browse buttons, so the FluxFiles button could only be told apart
  by its tooltip.
  - TinyMCE 4 now gets its own icon. It used the editor's built-in `browse`
    icon, which made it identical to the native file-browser button.

### Fixed

- **CKEditor 4: the FluxFiles toolbar button had no icon.** CKEditor resolves
  a button icon through `CKEDITOR.getUrl()`, which put the editor's base path
  in front of the inline `data:` URI and produced a URL that doesn't exist.
  The plugin now sets the icon with a stylesheet rule.
- **TinyMCE 5+: the icon was drawn as a solid black folder.** TinyMCE's
  toolbar CSS sets `fill` on the SVG, and the paths inherited it. Each path now
  sets `fill="none"` itself.

## [0.3.39] — 2026-10-30

> Released: `core-v0.2.113`, `laravel-v0.2.56`.

Hardening from issue #176: `_fluxfiles/` exposed under a public local disk root.

### Security

- **`_fluxfiles/` under a web-served local disk root was downloadable.** It
  holds the audit log (user ids, IPs, user agents), the file and folder index
  of every tenant, the metadata sidecars, and the trashed files themselves. It
  exists at the disk root and under each tenant prefix.
  - **Core:** every `_fluxfiles/` directory on a local disk now gets a
    deny-all `.htaccess` (Apache 2.4 and 2.2) and an empty `index.html` as soon
    as core writes into it. An existing `.htaccess` is never overwritten.
    S3/R2/SFTP disks are untouched. This protects Apache with `AllowOverride`;
    **nginx still needs `location ~* /_fluxfiles/ { deny all; }`**. Existing
    directories get the files on their next write.
  - **Laravel:** `GET {route_prefix}/disk/doctor` and the new
    `php artisan fluxfiles:doctor` warn when a local disk root is web-served.
    That includes the package default under `storage/app/public` once
    `storage:link` exists. The artisan command can also check whether
    `_fluxfiles/index.json` is actually reachable over HTTP; `--no-probe`
    skips that check. It exits non-zero when it finds a problem.
  - **Laravel README:**
    - lists what `_fluxfiles/` holds;
    - gives the nginx and Apache deny rules;
    - recommends a disk root outside `public/`;
    - shows `public_path('uploads')` only for files that already live there.
- **Advisory [GHSA-m73q-w9rc-jcxh](https://github.com/thai-pc/fluxfiles/security/advisories/GHSA-m73q-w9rc-jcxh) for `fluxfiles/laravel` < 0.2.51.** Those releases gave every
  session-authenticated user a full-access token (read/write/delete on the
  whole disk) built from the config `defaults`. The Laravel README now has an
  "Upgrading from < 0.2.51" section with a minimal `claims_resolver`.
- **`SECURITY.md`:** how to report a vulnerability privately.

### Added

- Laravel: doctor checks for config drift. They list keys missing from a
  published `config/fluxfiles.php`, and keys the current version doesn't
  define.

## [0.3.38] — 2026-10-24

> Released: `core-v0.2.112`.

### Fixed

- **A setting given as a real environment variable could be lost.** This hit
  the standalone app and the CLI tools when PHP ran with the production
  `variables_order = GPCS`. Core reads `$_ENV`, which PHP then leaves empty.
  Dotenv also skipped the `.env` value for any key it found in `$_SERVER`. A
  key set in the real environment, and also in `.env`, ended up in neither
  place, and the app answered `500 FLUXFILES_SECRET is not configured`. This
  affected php-fpm with `env[...]` or `clear_env = no`, Kubernetes or systemd
  without a `.env`, Apache `SetEnv`, and `php -S`.
  - The new `\FluxFiles\EnvBootstrap` copies real `FLUXFILES_*`, `AWS_*`,
    `R2_*` and `SFTP_*` variables into `$_ENV` first. Dotenv then fills in
    whatever is still missing from `.env`. No other variables are copied.
  - `api/index.php`, `bin/fluxfiles` and the `scripts/*.php` tools all load
    their config this way.
  - `embed.php` falls back to the real `FLUXFILES_SECRET` when the host app
    has no `.env`.

### Changed

- **A non-empty real environment variable now wins over `.env`**, the same
  rule the Laravel and WordPress adapters already follow. If you set a key in
  both places with different values, the environment value is now the one
  used. The official Docker image behaves as before: it runs php-fpm with
  `clear_env = no` and no `php.ini`, so `variables_order` is `EGPCS` and the
  container's environment already reached `$_ENV` and won over `.env`.

## [0.3.37] — 2026-10-24

> Released: `core-v0.2.111`, `wordpress-v0.2.71` (the plugin bundles core).
> Paid modules: `backup v1.3.2` (core floor now `^0.2.111`), `dlp v1.0.5`.

### Added

- **WordPress: Settings → FluxFiles → Module engines.** The paid modules'
  engine settings can now be set from WordPress. Before, they came only from
  environment variables, which shared hosting doesn't offer. The 14 settings
  cover AI Vision, OCR, Virus scan, C2PA, DLP, Webhooks and Legal hold. They
  are stored in the `fluxfiles_module_env` option and copied into `$_ENV` before
  any module runs, on the REST API and on the public share/intake pages.
  - A real environment variable always wins. The screen shows that field as
    set by the environment and read-only.
  - API keys are never shown back. Leaving the field empty keeps the saved key,
    and a checkbox removes it.
  - Each value is checked against its type (http(s) URLs, number ranges, a
    fixed provider list), including values written with `wp option update`.
- **Core: `FileManager::withIndexBatch($disk, $fn)`.** Modules can now group
  several writes into a single update of the disk's search/folder index. The
  index is saved and its lock released even when `$fn` throws, and batches can
  nest.

### Fixed

- **Backup updated the destination index twice per copied file**: once for the
  bytes and once for the copied metadata. A run of N files now does N index
  writes. The index is saved after each file, so a run that times out keeps
  the files it already copied indexed.
- **DLP: `FLUXFILES_DLP_TIMEOUT` was ignored when it was set through `.env` or by
  an adapter** (it was read with `getenv()` only).

### Docs

- `docs/reference/CONFIG.md`: added `FLUXFILES_DLP_LANGUAGE` and
  `FLUXFILES_DLP_TIMEOUT`, and a note that these engine settings can be set in
  WordPress.

## [0.3.36] — 2026-10-24

> Released: `core-v0.2.110`, `laravel-v0.2.55`, `wordpress-v0.2.70`.
> Paid modules: `ai v1.2.3`, `webhooks v1.1.5`, `legal-hold v1.1.2`.

Found by a new live test rig (`packages/core/tests/modules-live/`). It runs all
13 paid modules against real engines in Docker: ClamAV, Tesseract, c2patool,
Presidio, LocalStack S3, an OIDC IdP, an AI provider and a webhook receiver. It
runs them standalone and again through the Laravel and WordPress proxies.

### Fixed

- **Laravel: `<x-fluxfiles>` never booted on a default Composer install.**
  `/fluxfiles.js` returned 404 because the SDK is not in the core package. The
  adapter now ships its own copy (`resources/fluxfiles.js`, kept identical to
  `packages/sdk` by the smoke test). It still prefers an operator copy or the
  monorepo sibling when one exists.
- **Laravel: the embedded UI showed raw i18n keys** (`toolbar.upload`, …). The
  proxy now injects the translations the way core does. `FLUXFILES_LOCALE`
  picks the language and the `<html lang/dir>` attributes follow it.
- **Laravel: `php artisan config:cache` turned off every paid module (402) and
  every kill switch.** Laravel stops loading `.env` once config is cached, and
  core plus the modules read `FLUXFILES_*` from the environment.
  `fluxfiles.server_env` now captures those values into the config cache, and
  they are put back at boot. A real env var always wins.
- **Laravel: the Blade component class was not autoloaded** (classmap added).
- **Laravel: upload audit lines and webhooks named the folder, not the file.**
- **Laravel: `/audit/export` errors used `code`/`params`** instead of the
  standard `error_code`/`error_params` envelope.
- **WordPress: share links and upload portals answered `402 license_required`
  on a licensed site** when the licence was entered in Settings → FluxFiles.
  The public handler only read the env.
- **WordPress: the `audit` permission could not be granted** on the settings
  screen, so Activity, audit export, fixity, legal hold and retention were
  unreachable.
- **Laravel + WordPress: refused writes left no audit line.** A blocked
  EICAR/PII upload or a write to a held file is now logged as `virus_blocked`,
  `dlp_blocked` or `legal_hold_blocked`, as core does. A hold refusal no longer
  also writes an `access_denied` line.
- **Core: virus/DLP refusals were audited under the wrong key.** Uploads into a
  folder were logged at the root, so the tenant's Activity log never showed
  them. A `legal_hold_active` error also leaked the internal tenant prefix in
  `error_params.path`.
- **Core: files written by modules had no metadata.** AI results, backups and
  other `writeScopedFile`/`writeScopedStream` writes now record mime, size,
  dimensions and hash, plus the owner on a new file. An overwrite never changes
  the owner.
- **Core: the intake portal could post a file before `/intake/info` answered**,
  before it knew the portal's password and limits. Uploads now start disabled.
- **Core: the standalone page's `<html lang>`/`dir` never changed** (RTL
  locales rendered LTR). It replaced an exact `<html lang="en">`, but the tag
  now carries `translate="no"` too.
- **AI module: `provider=http` without an API key counted as "not
  configured".** A self-hosted endpoint needs no key. `removebg` still requires
  one.
- **Webhooks / legal-hold modules: `FLUXFILES_WEBHOOK_ALLOW_INTERNAL` and
  `FLUXFILES_LEGAL_HOLD_MAX_ACTIVE` were ignored** when set as real env vars
  (`getenv`) rather than in `$_ENV`.

### Docs

- `docs/guides/ACTIVATE.md`: the WordPress steps now point at Settings →
  FluxFiles → Licence and the `fluxfiles_token_overrides` filter.

## [0.3.35] — 2026-10-24

> Released: `core-v0.2.109`, `laravel-v0.2.54`, `wordpress-v0.2.69`.
> Paid modules (own repos, PHP floor only): `share v1.3.1`, `intake v1.4.1`,
> `versioning v1.3.2`, `webhooks v1.1.4`, `ai v1.2.2`, `ocr v1.2.1`,
> `virus v1.2.2`, `backup v1.3.1`, `c2pa v1.2.1`, `audit-export v1.0.4`,
> `sso v2.1.2`, `dlp v1.0.4`, `legal-hold v1.1.1`.

### Changed

- **PHP 8.1 is supported again; the floor is now `^8.1.0`** (was `^8.2.35`).
  FluxFiles aims to run on as many PHP versions as its dependencies allow.
  Keeping PHP itself security-patched is up to whoever runs it. CI now covers
  **8.1, 8.2, 8.3, 8.4 and 8.5** (`core-php`, `api-e2e`, `selfboot-e2e`).
  The lock-file job installs the committed locks on 8.1, the floor.
  - Checked on PHP 8.1.34 before switching: 132 suites (core, self-booting
    e2e, the paid modules, both adapters, the Laravel DB adapter, the license
    server) pass with no deprecations, and every source file lints.
  - All 16 `composer.json` files (core, Laravel, WordPress, the 13 modules)
    declare `^8.1.0` and pin `config.platform.php` to `8.1.0`, so locks always
    resolve to versions that run on 8.1. The WordPress header, `readme.txt`,
    `FLUXFILES_MIN_PHP` and the updater's `REQUIRES_PHP` say `8.1.0`.
  - The Laravel adapter still accepts Laravel 10, 11 and 12. On PHP 8.1
    Composer picks Laravel 10, since 11 and 12 need PHP 8.2. Its committed dev
    lock is now Laravel 10.
  - PHP 8.0 stays out: `intervention/image` v3 requires 8.1.

## [0.3.34] — 2026-10-24

> Released: `core-v0.2.108`, `wordpress-v0.2.68` (the plugin bundles core).
> Paid modules (own repos, deprecation clean-up only): `webhooks v1.1.3`,
> `ai v1.2.1`, `virus v1.2.1`, `sso v2.1.1`, `dlp v1.0.3`, `audit-export v1.0.3`.

### Added

- **PHP 8.5 in CI.** The `core-php`, `api-e2e` and `selfboot-e2e` jobs now
  run on 8.2, 8.3, 8.4 and 8.5. `make test-all` covers 8.5 as well. The whole
  suite was run on PHP 8.5.12 before switching it on: 131 suites (core unit,
  integration and self-booting e2e, the paid modules, the Laravel and
  WordPress adapters, the license server) all pass, with no deprecation left.

### Fixed

- **PHP 8.5 deprecations.** Removed calls that have done nothing since PHP
  8.0/8.1 and now warn: `imagedestroy()`, `curl_close()`,
  `ReflectionProperty/ReflectionMethod::setAccessible()`. The CSV functions
  now pass `escape` explicitly, keeping today's `"\"`, so exported and
  imported CSV is byte-for-byte unchanged. Two test helpers declare their
  nullable parameter explicitly. Covers core, the paid modules and the
  license server.
- `make test` / `make test-php`: the test image ships no `php.ini`, so
  `display_errors` was on and a warning landed in `test-share-public`'s
  captured stream. Errors now go to stderr, as in CI. This affected every PHP
  version, not just 8.5.

## [0.3.33] — 2026-10-23

> Released: `core-v0.2.107`, `laravel-v0.2.53`, `wordpress-v0.2.67`.

### Changed

- **Sorting and the type filter now run on the server, over the whole
  folder.** `GET /api/fm/list` takes `sort=name|date|size|type`,
  `order=asc|desc` and `type=image|video|audio|document|other`. They are
  applied before paging, and `total` counts what matched. Before, the UI sorted
  and filtered only the rows it had loaded:
  - "Newest first" in a 10,000-file folder showed the newest of the first 200.
  - "Videos" paged through the whole folder looking for matches.
- Ordering details:
  - Folders always come first.
  - Names use ICU root collation with numeric ordering when ext-intl is
    present, the same order as the browser's `localeCompare(…, {numeric: true})`.
    Accented names (Vietnamese "Ảnh", "Bảng") sort where a reader expects, not
    after "Z". Without ext-intl the server falls back to `strnatcasecmp`.
  - `date` is the storage modified time (folders: tracked creation time).
  - Unknown values → 400; empty `order`/`type` mean the defaults.
  - With no `sort` the API behaves exactly as before.
- UI:
  - Changing the sort or filter re-queries the server, keeping the grid (dimmed)
    and the selection, unless every row is already loaded, in which case it
    re-sorts in place.
  - Rows from server-ordered pages are no longer re-sorted in the browser, so
    each new page appends instead of jumping into the middle.
  - The date sort uses the modified time, like the server.
- The Laravel and WordPress proxies forward `sort`/`order`/`type`.
- The S3/R2 `StartAfter` shortcut from `[0.3.31]` now serves only API clients
  that list in key order. The UI always sends a sort, so its pages re-list the
  folder; URLs are still signed for the page only (`[0.3.32]`).

### Fixed

- A cursor is only resumed in the order it came from. A sort or filter
  changed during a search, while a folder was loading, or while a re-sort was
  in flight could fetch the next page in the new order off the old cursor,
  silently skipping files.
- A sorted listing whose cursor row was deleted or renamed meanwhile answers
  `409 cursor_stale`, and the UI reloads the folder. Before, it restarted from
  the first row. Key-order listings keep the old behaviour.
- A failed re-sort keeps the rows on screen instead of emptying the grid.
- Array-valued query parameters (`?sort[]=x`) give a 400, not a PHP warning
  (core, Laravel, WordPress).

## [0.3.32] — 2026-10-23

> Released: `core-v0.2.106`, `wordpress-v0.2.66` (the plugin bundles core).

### Fixed

- **`/api/fm/list` signed a download URL for every file in the folder, not
  just the page it returned.** On S3/R2 each is a presign, so a 200-item page
  of a 10,000-file folder built ~10,000 URLs. URLs are now added only to the
  page's rows.
  - Measured on LocalStack with 10,000 indexed files and pages of 200: a page
    after the first takes **0.21 s** (was 7.2 s), the first page 1.25 s (was 7.1 s).
  - Together with `[0.3.31]`'s StartAfter paging, later pages make 2 LIST
    calls instead of 12.

## [0.3.31] — 2026-10-23

> Released: `core-v0.2.105`, `wordpress-v0.2.65` (the plugin bundles core).
> `services/license-server` is deployed by hand (no tag): redeploy it to pick up
> the fixes below.

### Changed

- **One index write per operation (JSON backend).** The disk-wide
  `_fluxfiles/index.json` used to be rewritten twice per upload (hash, then
  metadata), twice per rename (save, then delete), and **once per file** when
  a folder was deleted. Each of these now rewrites it once. The index lock is
  re-entrant: before, a nested release (`save()` → `updateIndex()`) dropped the
  outer holder's lock early.
- **S3/R2 pages after the first read the bucket from the cursor on**
  (`ListObjectsV2 StartAfter`) once the listing has reached the files, instead
  of re-listing the whole folder for every page (~50 LIST calls per page for a
  50k-file folder). These pages return `total: null`; the UI keeps the first
  page's count. Folders still come first; a cursor that is still among the
  folders, or any bucket error, falls back to the full listing.

### Security — license server (`services/license-server`, audit 2026-10-23)

The code being public is fine: licences are Ed25519-signed with a key that
never leaves the server, and core pins the algorithm and key id. Fixes:

- **An unmapped Polar product whose name matched a plan id issued that plan.**
  A product called "Enterprise" missing from `FLUXFILES_POLAR_PLAN_MAP` sold an
  Enterprise licence. Only mapped products issue now; anything else takes the
  503 "add it to the map and redeliver" path.
- **Full refunds now act.** `order.refunded` (status `refunded`) marks the
  licence `refunded`, so it stops receiving module updates. Partial refunds
  keep it.
- **Renewal supersession is keyed on the buyer's email, not their display
  name.** Two buyers both called "John Smith" retired each other's licences
  (breaking `/claim`, redelivery and reminders). Manual issues are never
  superseded.
- A unique `(gateway, order_id)` index means concurrent deliveries of one order
  can't mint two keys. `order.paid` without an order id is ignored.
- `/revoke` only accepts `revoked`, `refunded` or `active`.
- Errors return a generic 500 and are logged, instead of echoing exception text.
- Every response sends `Cache-Control: no-store`.
- CLI scripts refuse to run outside the CLI.
- The SQLite file is created owner-only (0600).
- The `log` mail transport redacts the key (`FLUXFILES_MAIL_LOG_FULL=1` shows it).
- SQL string literals use single quotes.
- Deploy guidance: rsync excludes `.env`/`data/`, the signing key lives
  outside the code dir, `.dockerignore` excludes the customer DB, `php -S` runs
  with several workers, and the README uses `/claim?checkout_id=`.

## [0.3.30] — 2026-10-23

> Released: `core-v0.2.104`, `wordpress-v0.2.64` (the plugin bundles core).

### Added

- **Large-library warning for the JSON backend.** Each disk keeps one
  metadata index (`_fluxfiles/index.json`). Every list page reads all of it,
  and every write rewrites all of it. Measured at 100k files: ~300 ms and
  ~270 MB of PHP memory per list page, 28 MB rewritten per upload.
  - When the index passes `FLUXFILES_INDEX_WARN_MB` (default 5 MB; `0` turns
    it off), the server logs a warning at most once an hour per disk pointing
    to `FLUXFILES_STORAGE_BACKEND=db`.
  - The standalone usage dashboard shows unscoped (operator) tokens a banner.
    The usage response carries `metadata_index: {bytes, warn_bytes, warn}` for
    those tokens only.
- `docs/guides/DEPLOYMENT.md`: *Large libraries*, with the measurements and
  the migration steps.

## [0.3.29] — 2026-10-23

> Released: `core-v0.2.103`, `wordpress-v0.2.63` (the plugin bundles the core UI).

### Changed

- **Infinite scroll in the file grid.** Folders load 200 items at a time
  (was 1000), and the next page loads on its own as the grid is scrolled.
  Shimmering placeholders show the next page coming in, a progress bar shows
  how much of the folder is loaded, and an "All N items shown" mark appears at
  the end. A failed page stops auto-loading and shows a **Retry** button; the
  manual "Load more" button remains for browsers without
  `IntersectionObserver`. Cards fade in as they appear, thumbnails blur in
  once loaded (a broken thumbnail leaves the tinted tile), and a back-to-top
  button appears in long folders. All motion respects
  `prefers-reduced-motion`.
- **`/api/fm/list` finds image variants and PDF/video posters with one
  listing of the folder's `_variants/`** instead of a `fileExists()` per file
  and size. On S3/R2/SFTP each of those was a network round trip — about 3
  per image, so ~600 requests for a 200-image page before it could render.
  Folders with fewer than 8 candidates still use per-file checks.

### Fixed

- Opening another folder while the next page of the previous one was still
  loading appended that page to the new folder.
- Opening a search hit whose folder page failed to load retried forever.

## [0.3.28] — 2026-10-23

> Released: `core-v0.2.102`, `laravel-v0.2.52`, `wordpress-v0.2.62`.
> Paid modules (own repos): `versioning v1.3.1` (tests + docs only).

The low-severity findings left over from the 2026-10-23 audit. Each fix has a
regression test.

### Upgrade notes

- **DB storage backend** (`FLUXFILES_STORAGE_BACKEND=db`): run the new
  migration — core applies `0009_add_legal_hold_scope.sql` on its own
  migration run; **Laravel** `php artisan migrate`; **WordPress** upgrades the
  schema to `1.4.0` on the next admin load. Until then holds still work; the
  scope a hold was placed in just isn't kept (an `error_log` line per hold write).
- **`strip_exif`** now also drops vendor APPn blocks, JFXX thumbnails, FlashPix
  data and embedded **C2PA/JUMBF** manifests, and cuts bytes appended after a
  PNG's `IEND` / past a WebP's RIFF size.

### Fixed

- **Version history follows the file into the trash.** Trashing a file or
  folder moves its versions with it and restoring brings them back; purging
  the trash purges them. Before, the history stayed at the old path, so a
  purge left it behind on storage.
- **Trashed files on AWS S3 are no longer public.** A public-visibility disk
  sets each object `private` when it goes to the trash and `public` again on
  restore, so a known URL stops serving a deleted file.
- **`writeScopedFile` / `writeScopedStream`** (used by modules) check the disk,
  the `write` permission and the token's scope themselves instead of trusting
  the caller.
- **Fixity check** on a DB backend reads only the audit window since the oldest
  baseline instead of the whole log, and a file hidden from the current token
  (`show_hidden=false`) is no longer reported as missing — its baseline is kept.
- **Legal holds** keep the scope they were placed in (`placed_by_scope`) on the
  DB backends too (it was silently dropped, so a tenant-scoped hold looked
  unscoped after a round-trip). New column in core, Laravel and WordPress.
- **S3 metadata writes** URL-encode the `CopySource` key and carry over
  `Content-Type`, `Content-Disposition`, `Cache-Control`, … and the public ACL —
  saving a title/tag could fail on a key with a space or `+` in it, and a
  successful save reset the object's headers.
- **Bucket Doctor** runs are written to the audit log (`disk_doctor`) — it is a
  GET but it writes and deletes a probe object. Same in the Laravel and
  WordPress proxies.
- **tus server discovery**: `OPTIONS /api/fm/tus` answers with `Tus-Version` /
  `Tus-Extension` (the preflight handler answered first, so clients saw a bare
  204); both headers are CORS-exposed.
- **PDF posters** render into a fixed Letter-sized canvas: a crafted page size
  (or a huge `/UserUnit`) asked Ghostscript for a gigapixel raster.
- **Audit export** filters and caps each disk before reading the next, so the
  working set is one disk's history, not every disk's at once.
- Activity-log labels for `intake_upload`, `share_download` and `disk_doctor`
  in all 16 languages.

### Docs

- `versioning_max` / the versioning README: the version store is per disk, so
  version bytes are outside the tenant prefix and not counted against
  `max_storage_mb` (bounded by `versioning_max` × `versioning_max_mb`).
- `strip_exif` lists everything it now removes; a stale WordPress comment about
  `/api/fm/img` not being proxied is corrected.

## [0.3.27] — 2026-10-23

> Released: `core-v0.2.101`, `laravel-v0.2.51`, `wordpress-v0.2.61`,
> `node-v0.1.35`, `python-v0.1.6`, `mcp-v0.1.2` (two pushes — the ≤3-tags rule).
> Paid modules (own repos): `share v1.3.0`, `intake v1.4.0`,
> `versioning v1.3.0`, `sso v2.1.0`, `ai v1.2.0`, `c2pa v1.2.0`, `ocr v1.2.0`,
> `virus v1.2.0`, `backup v1.3.0`, `legal-hold v1.1.0`, `dlp v1.0.2`,
> `audit-export v1.0.2` (`webhooks` unchanged).

Full security + logic audit of the free core, the 13 paid modules, the
Laravel/WordPress adapters and the client SDKs (2026-10-23). Every fix has a
regression test that fails on the previous code.

### Upgrade notes (behaviour changes)

- **Laravel**: implicit tokens no longer fall back to the config defaults
  (`prefix ''`, read/write/delete for any logged-in user). Configure
  `fluxfiles.claims_resolver` (per-user overrides) — a resolver returning `[]`
  restores the old behaviour explicitly. Cookie-only writes are refused; the
  Blade component refreshes with a signed ticket that keeps its own scope.
- **SSO**: a login is bound to the browser (HttpOnly `fluxfiles_sso_bind`
  cookie) — `/sso/login` and the redirect URI must be on the same host.
- **`show_hidden=false`** (the default) now refuses dot-segments everywhere a
  path is taken (list-by-path, upload, copy/move/rename, modules); zip extract
  skips dot-entries. Tenants that deploy dotfiles need `show_hidden: true`.
- **`force_upload`** only skips the duplicate-content check; overwriting needs
  `upload_collision: overwrite` (same for `/import-url` `overwrite`).
- Tokens **without `exp`** are rejected; the token builders reject a
  non-integer/non-positive `ttl` and an unknown `role`/`edition`.
- **C2PA** runs c2patool with networking disabled (needs `--settings`); **OCR**
  is images-only with a megapixel cap (`FLUXFILES_OCR_MAX_MEGAPIXELS`).
- **WordPress**: `/attach` only links a file the user can reach and whose URL
  is public; users without `unfiltered_html` can't upload html/svg/js.

### Security — high

- Upload accepted a dangerous filename through `path` when the client name was
  `..` (e.g. `shell.php` written unchecked) — the final key's name is now
  validated.
- WordPress: the REST "Bearer bypass" filter cleared WordPress's nonce check for
  *any* REST route (substring match on the URL), letting a cross-site request run
  as the logged-in user. It now acts only on `/fluxfiles/v1` routes, only on
  `rest_cookie_invalid_nonce`, and runs the request as user 0.
- WordPress: metadata save/delete skipped owner_only and legal holds; `/attach`
  + delete-storage could delete any storage key (incl. `_fluxfiles/`).
- Laravel: any logged-in user could obtain an unscoped token (see notes).
- Share: a preview-only/watermark token could publish the original file; core
  rename/move/copy/crop/watermark results returned a URL to the clean original
  for such tokens; proxied `/img` served unwatermarked previews.
- Versioning: history was keyed by path, so a new owner of a reused path could
  list and restore the previous owner's versions — history is now bound to the
  owner chain, and purge/move hooks run regardless of the acting token's claim.
- SSO: anyone holding `code`+`state` could replay the callback (PKCE derived
  from state alone); now bound to the browser, plus issuer/`azp` checks.
- Restoring from trash ignored legal holds.

### Security — medium/low (selection)

- Trash restore and module-generated files now honour `max_storage`/`max_files`;
  retention could delete the wrong file when a subfolder shared the prefix name.
- Legal-hold reads fail closed on an unreadable manifest; hold paths match
  case-insensitively; a tenant token can't release an admin's hold.
- `_fluxfiles/` and module stores are written private on public S3 disks.
- Audit chain: unhashed lines after the chain started count as tampering, and
  fixity trusts only verified entries.
- DLP decodes UTF-16/32 text; AI Vision accepts only real raster formats; ClamAV
  is called with `--fdpass` and its "FOUND" verdict wins over the exit code.
- C2PA no longer fetches remote manifests (confirmed SSRF).
- Intake portals can't grant more than the minting token (extensions/size);
  public share/intake honour the DB storage backend and write audit entries.
- Proxies: dedicated rate limits for `/usage`, `/duplicates` and URL import,
  write-permission check before import, tenant-scoped audit keys, UI security
  headers; WordPress updater verifies the zip's sha256 and requires https.
- tus: finalisation is single-shot under the lock; the upload cap is per tenant.
- MCP 0.1.2 marks storage-derived strings as untrusted data and never follows
  redirects; `fm.js` ignores `FM_COMMAND` until a parent origin is locked.

## [0.3.26] — 2026-10-23

> Released: `core-v0.2.100`, `laravel-v0.2.50`, `wordpress-v0.2.60`,
> `mcp-v0.1.1` (two pushes — the ≤3-tags rule). Paid modules (own repos, every
> one's PHP floor changed): `share v1.2.2`, `intake v1.3.1`, `versioning v1.2.1`,
> `webhooks v1.1.2`, `ai v1.1.2`, `ocr v1.1.1`, `virus v1.1.1`, `backup v1.2.1`,
> `c2pa v1.1.2`, `audit-export v1.0.1`, `sso v2.0.1`, `dlp v1.0.1`,
> `legal-hold v1.0.1`.

### Changed — PHP requirement

- **Minimum PHP is now 8.2.35**, the latest security-patched 8.2 (8.3 and 8.4
  remain supported and tested). PHP 8.1 reached end-of-life on 31 Dec 2025, and
  the committed core/Laravel lock files already needed 8.2. Every `composer.json`
  declares `^8.2.35` and pins `config.platform.php` to it, so lock files can't
  drift above the floor again. Upgrade note: Composer refuses to install on an
  older PHP, and the bundled `vendor/` refuses to load on one.
- **WordPress**: `Requires PHP: 8.2.35`. Below it the plugin shows an admin notice
  instead of loading (no white screen), and the self-updater advertises the floor
  so WordPress holds the update back on an older PHP — the release catalogue now
  carries `requires_php`. `test-wp-smoke.php` keeps the five places that state the
  floor in agreement.
- CI drops PHP 8.1 (matrix 8.2–8.4).

### Security

- **`strip_exif` let GPS through on phone photos**: JPEGs from recent phones carry
  an APP2 "MPF" index and secondary images (HDR gain map, depth map) appended
  after the main image, each with its OWN EXIF. Everything after the scan data
  was kept, so their GPS survived. The main image's EOI is now located properly
  (scans walked, stuffing/RST skipped) and anything after it — MPF images,
  vendor trailers — is cut; the MPF index goes too, the ICC profile stays.
- **`media_posters` is now opt-in** (default `false`): it ran Ghostscript and
  ffmpeg on every uploaded PDF/video. Ghostscript older than **10.05.0** is
  treated as not installed (published `-dSAFER` bypasses) — for posters and PDF
  optimize alike.
- **External tools get a minimal environment** (PATH/HOME/TMPDIR/LANG): gs,
  ffmpeg, ssh, tesseract, c2patool and clamdscan used to inherit every
  environment variable — `FLUXFILES_SECRET` and cloud keys in a container deploy.
- **tus**: quota, file count, name collision, owner_only and legal hold are
  checked when the upload is created (bytes were staged on the server first and
  refused only at the end), and an upload is bound to the creating token's
  tenant prefix and disk, not just its `sub` (two tenants can share a user id).
- **`@fluxfiles/mcp` 0.1.1** refuses plain `http://` to a non-local host — the
  bearer token would cross the network in clear text
  (`FLUXFILES_MCP_ALLOW_HTTP=1` to override on a trusted network).
- Secrets, passwords, bearer tokens and credentials passed as function arguments
  are marked `#[\SensitiveParameter]` (PHP 8.2), so they show as
  `SensitiveParameterValue` instead of plaintext in stack traces and error logs.

### Fixed

- **Lock files**: the Laravel lock pinned core 0.2.79 and the WordPress lock
  0.2.36 against a `^0.2.88` floor (`composer validate` failed), which silently
  broke `test-laravel-db-metadata.php`. Both refreshed; a new CI job fails on
  any such drift and runs the Laravel DB test. (The WordPress ZIP is built from
  core's lock, so no released plugin was affected.)
- `/api/fm/img`: an image whose header is valid but whose body can't be decoded
  (truncated/corrupt) was an uncaught fatal 500; it is now treated like any other
  untransformable file (415 for a preview-only token, the original otherwise).

## [0.3.25] — 2026-10-14

> Released: `core-v0.2.99`, `wordpress-v0.2.59` (bundles the fixed UI).

### Fixed

- **Activity log order**: entries written in the same second (an upload and its
  trash, a backup run's per-file lines) now list newest first — the write order
  breaks the tie, in both the panel and the export.
- **Activity toolbar**: export, integrity check, verify log and retention sit on
  their own right-aligned row instead of wrapping the filter row.
- **Monospace font**: `--font-mono` was used but never defined, so paths fell
  back to Courier.
- **OCR result box** grows with the extracted text (6–18 rows).
- `storage/tus/` (partial resumable uploads) is runtime state: gitignored and
  kept out of Docker images, like `uploads/` and `rate_limit.json`.

## [0.3.24] — 2026-10-14

> Released: `core-v0.2.98`, `laravel-v0.2.49`,
> `wordpress-v0.2.58`. Paid modules (own repos): `share v1.2.1`,
> `intake v1.3.0`, `versioning v1.2.0`, `webhooks v1.1.1`, `ai v1.1.1`,
> `backup v1.2.0`, `c2pa v1.1.1`, `sso v2.0.0`.

Paid-module security audit. Every fix below has a test; the SFTP, S3
(LocalStack) and MySQL/PostgreSQL suites were run against real services.

### Security

- **Intake portals**: anonymous uploads are now bound by the operator's
  `max_storage` / `max_files` and scanned by DLP when `allow_dlp_scan` is on
  (both were skipped on the public upload path). `intake/list` no longer
  returns the webhook signing secret (`has_webhook` instead). Files received
  through a portal are owned by the operator, so `owner_only` operators can
  manage them.
- **SSO** (breaking for SSO installs): the FluxFiles user id is the IdP `sub`
  by default; `FLUXFILES_SSO_USER_CLAIM=email` uses the email **only when
  `email_verified` is true**, so an IdP that lets users pick an unverified email
  can no longer be used to take over another user's id. Group precedence now
  follows the order of `FLUXFILES_SSO_CLAIMS_MAP`, not the IdP's group order.
  Logins use PKCE (S256).
- **Backup**: synced copies keep their owner/metadata on the destination disk
  (new `FileManager::attachCopiedFile()`), so `owner_only` holds there.
- **C2PA / AI Vision**: size cap before reading a file (`c2pa_too_large`,
  `aivision_too_large`); AI output must be a real raster image before it is
  written; C2PA-signed output keeps the source's owner.
- **Share**: revoking an unknown share id writes nothing; share analytics keep
  only the /24 (IPv4) or /48 (IPv6) of the visitor IP.

### Fixed

- **Versioning**: history follows a file through rename, move and restore to a
  new path (files and folders — new `setVersionMover` hook), is erased when a
  file is purged from the trash or a folder is deleted, and an overwrite by
  zip extract is snapshotted like any other overwrite.
- Module `composer.json` core floors raised to the first core with the API they
  call (`ai`/`backup`/`c2pa` → `^0.2.86`, `webhooks` → `^0.2.88`).

## [0.3.23] — 2026-10-14

> Released: `core-v0.2.97`, `laravel-v0.2.48`, `wordpress-v0.2.57`,
> `node-v0.1.34`, `python-v0.1.5`, `mcp-v0.1.0` (pushed in two batches — the
> ≤3-tags-per-push rule).

### Added

- **Resumable uploads (tus 1.0)** — `POST/HEAD/PATCH/DELETE /api/fm/tus`
  (core + `creation`/`termination` extensions), so any tus client works. Large
  uploads on local/SFTP disks are no longer capped by PHP's
  `upload_max_filesize`, and a dropped connection resumes. Upload rules are
  enforced at creation; the last chunk runs the normal upload pipeline (quota,
  virus/DLP, `strip_exif`, variants, ownership). Partial bytes are staged in
  `<FLUXFILES_STORAGE_PATH>/tus/` (swept after 24 h) — **multi-node: share that
  directory or use sticky sessions**. New env `FLUXFILES_TUS_RATE_LIMIT`
  (600/min). The UI uses it for files > 8 MB on non-S3 disks and falls back to
  a plain upload where `/tus` doesn't exist (Laravel/WordPress proxies).
- **`@fluxfiles/mcp`** — new npm package: a Model Context Protocol server
  (`npx -y @fluxfiles/mcp`) so AI agents can list, search and read files
  through a scoped FluxFiles JWT. Write/trash tools only behind
  `FLUXFILES_MCP_WRITE` / `FLUXFILES_MCP_DELETE`.
- **Duplicate finder** in the usage dashboard (`GET /api/fm/duplicates`):
  byte-identical files, space wasted, move extra copies to trash.
- **Poster thumbnails for PDFs and videos** — page 1 (Ghostscript) / a frame
  at ~1 s (ffmpeg) as the item's `poster`, when those tools are installed (the
  official Docker image does not ship them). New claim `media_posters`
  (default `true`). ffmpeg runs with a forced demuxer and file-only protocols.
- **Fixity (integrity) check** — `POST /api/fm/fixity/check` (audit-export
  module): SHA-256 baseline in the tenant's `_fluxfiles/fixity.json`; changed
  or missing files are split by the audit log into explained vs
  **unexplained** (audited as `fixity_mismatch`). Activity panel gains
  "Integrity check" and "Verify log".
- **Retention rules** — claim `retention_rules` and
  `POST /api/fm/retention/run` (legal-hold module): trash/delete files
  unchanged for N days, preview first, **legal holds always win**. Nothing
  runs on its own — call it from your scheduler. Activity panel "Retention".
- **`strip_exif`** now also covers images inside a zip unpacked with
  `/extract`, and Intake portal uploads (needs the next intake module release).

All new claims are named in the five token builders (`mediaPosters`,
`retentionRules` in Node; `media_posters=`, `retention_rules=` in Python).

## [0.3.22] — 2026-10-14

> Released: `core-v0.2.96`, `laravel-v0.2.47`, `wordpress-v0.2.56`,
> `node-v0.1.33`, `python-v0.1.4` (pushed in two batches — the
> ≤3-tags-per-push rule).

### Added

- **`strip_exif` claim** (default `false`) — strips EXIF (incl. **GPS
  position**), XMP, IPTC and PNG text chunks from JPEG/PNG/WebP uploads,
  **losslessly** (container-level, pixels and ICC profile untouched) and keeps
  only the Orientation tag. Covers `/upload` and `/import-url`; the result
  carries `exif_stripped: true`. Forced on in demo mode. Not yet applied to
  Intake portal uploads, direct-to-bucket uploads or files inside an extracted
  zip; HEIC/AVIF/TIFF are stored as-is. Builders: `stripExif` / `strip_exif=`.
- **Presigned POST** — `POST /api/fm/presign` with `method: "POST"` returns
  `{url, fields, expires_at, max_bytes}`: an S3 form-upload policy the
  **bucket enforces** (body ≤ declared size, exact key, extension-pinned
  `Content-Type`), closing the advisory-size gap of presigned PUT. Cloudflare
  R2 has no POST Object → `400 presign_post_unsupported`. New claim
  **`allow_presign_put`** (default `true`); `false` refuses PUT
  (`403 presign_put_disabled`). Builders: `allowPresignPut` /
  `allow_presign_put=`.
- **Tamper-evident audit log** — every entry is HMAC-chained to the previous
  one (key derived from `FLUXFILES_SECRET`) on every backend: `audit.jsonl`
  (+ archives) and the core, Laravel and WordPress DB handlers (per-disk
  `audit_chain_head` row lock). **`GET /api/fm/audit/verify?disk=`** (audit-
  export module, `audit` perm, unscoped token) reports edited, inserted,
  reordered and middle-deleted entries. JSON → DB migration carries the chain.
  **Migrations:** core `0008_add_audit_chain.sql`, Laravel
  `2026_10_14_000000_add_fluxfiles_audit_chain`, WordPress schema `1.3.0`
  (applied automatically on the next admin page load).
- **Operator UI for OCR, virus scan and backup** — panels behind the same
  three-state Pro gate as AI Vision: OCR with language picker, copy and "save
  as caption"; an "uploads are scanned" note, a per-batch clean-scan toast and
  an on-demand **"Scan for viruses"** (new `POST /api/fm/virus/scan`, also
  proxied by Laravel/WordPress); folder backup to another of the token's
  disks with a copied/skipped/errors summary. All 16 languages, plus labels
  for every audit action added this cycle.

### Fixed

- **Metadata editor for path-scoped tenants** — `GET/PUT/DELETE
  /api/fm/metadata` required an already-prefixed key while `list()` hands the
  UI prefix-free keys, so every prefixed tenant got `403 path_denied`. The key
  is now scoped server-side (an already-scoped key still works; a sibling
  tenant's path is still refused). Core and both proxies.

## [0.3.21] — 2026-10-14

> Released: `core-v0.2.95`, `laravel-v0.2.46`, `wordpress-v0.2.55`,
> `node-v0.1.32`, `python-v0.1.3` (pushed in two batches — the
> ≤3-tags-per-push rule).

### Added — audit-log coverage

- **No more `unknown` audit actions.** Every mutating route now has a name:
  `presign_get` / `presign_put`, `share_create` / `share_revoke`,
  `intake_create` / `intake_revoke`, `version_restore`, `webhook_test`,
  `ai_vision`, `ocr`, `backup`, `c2pa_verify`, `c2pa_sign`, `metadata_import`.
  Revoke/restore/presign entries carry the link id / version / TTL as detail.
  A CI guard fails if a new POST/PUT/DELETE route resolves to `unknown`.
  **Note for webhook consumers:** these events used to arrive as `unknown`.
- **`zip_download`** — bulk downloads were never logged (the route exits before
  the write audit). Now recorded with file count, bytes and the first 20 keys.
- **`access_denied`** — every authenticated 403 (permission, path, disk,
  owner-only, extension, …) is logged with the error code, method and route,
  on a disk the token can access. A cross-tenant probe stays outside the
  tenant's own `/audit` view; an unscoped admin sees it.
- **New claim `audit_reads`** (default `false`): also log `content_read`
  (code-editor `GET /api/fm/content`) and `stream_read` (first request of a
  `/api/fm/stream` playback; seeks are skipped). Named in all five token
  builders (`auditReads` in Node, `audit_reads=` in Python). Bytes fetched
  straight from a static or presigned S3/R2 URL can't be seen by the server —
  use the bucket's access logs for those.
- **Laravel + WordPress proxies** mirror all of the above.

## [0.3.20] — 2026-10-14

> Released: `core-v0.2.94`, `wordpress-v0.2.54`.

### Fixed — second-pass security audit (`docs/security/SECURITY-AUDIT-2026-10.md`)

- **WordPress: Authors and Contributors were minted an admin token.** The
  capability mapping sent `delete_posts` (held by every Contributor/Author for
  their *own* posts) to the admin preset — cross-owner read/write/delete, code
  editor, chmod, hidden files. Admin now requires `manage_options` or
  `delete_others_posts`, and every token minted for the current user
  (shortcode, block editor, media button, media integration) now requires the
  same capability as the REST routes (`upload_files`; lower it via the
  `fluxfiles_required_capability` filter). **Behaviour change:** Subscribers
  no longer get a token from `[fluxfiles]` by default; Authors get the
  owner-only editor bundle.
- **WordPress: `wp-content/fluxfiles/` was served raw.** `_fluxfiles/` (audit
  log, search index, trash bytes, pre-watermark originals) was public, and
  uploaded HTML/SVG rendered in the wp-admin origin. The plugin now writes
  `.htaccess` protection automatically (Apache/LiteSpeed); nginx users must
  add the block from the WordPress README.
- **Dangerous extensions:** `php8`, `pht`, `phtm`, `phpt`, `pgif`, SSI
  (`shtml`/`shtm`/`stm`), `asa`/`ashx`/`asmx`, and the filenames `.user.ini`
  / `web.config` are now refused; trailing dots/spaces are normalised.
- **Zip extract** checks the SFTP `.git/` block on every entry (and module
  writes now re-validate with the disk), and caps the bytes actually inflated
  at the size the archive declares (zip-bomb via a lying header).
- **S3/R2 presigned GETs** pin `response-content-type` from the extension, so
  an object stored with a spoofed type can't be served as inline HTML.
- **SSO boot token** now encrypts the nested access JWT (AES-256-GCM) instead
  of carrying it readable in the `#boot=` fragment.
- **Legal hold** now also blocks in-place mutation of an existing held file
  (overwrite upload, chunk/presign PUT, `/content`, `/chmod`, watermark
  burn/remove, extract-overwrite, `/optimize`, metadata edits, module writes).
- **`show_hidden=false`** is enforced on `/content`, `/meta`, `/presign`,
  `/zip`, `/chmod` — dotfiles were only hidden from the listing before.
  **Behaviour change:** tenants that edit `.htaccess`/`.env` need `show_hidden`.
- **Public share/intake rate limit** buckets by `jti` only for a verified
  token (else by client IP), so junk tokens can't bloat `rate_limit.json`.
- **Demo mode** trusts `CF-Connecting-IP`/`X-Forwarded-For` only from the new
  `FLUXFILES_DEMO_TRUSTED_PROXIES` — **set it on a demo behind a CDN**.
- **Metadata import** (DB backend) never reassigns or wipes an existing owner.
- **nginx:** `/storage/uploads/` is now `^~` with nested deny rules so the
  `\.php$` FastCGI location can never claim an upload; the Apache guide gains
  `storage/` and uploads `.htaccess` rules.

## [0.3.19] — 2026-10-08

> Released: `core-v0.2.93`, `laravel-v0.2.45`, `wordpress-v0.2.53`.

### Fixed — security audit: case-sensitive reserved paths, unauthenticated storage, presign/quota gaps

- **Case-sensitive reserved-path check.** `isReservedSystemPath()` matched
  `_fluxfiles/` with a case-sensitive `strpos`/`===`, so on a
  case-insensitive filesystem (macOS APFS default, Windows, SMB/NFS)
  `_FLUXFILES/x` passed the guard and resolved to the real bookkeeping
  directory — reachable with a plain write-scoped token, reaching
  `index.json` (poisons search/dedup for every tenant), `audit.jsonl`
  (forgery), `trash.json`, and per-file metadata (`uploaded_by` hijack).
  Deduplicated four case-sensitive copies of the same rule into one
  `FileManager::isReservedKey()`. Also blocks writes into any `.git`
  segment on SFTP disks. New error code `error.git_internal_path`.
- **Unauthenticated storage bookkeeping.** `router.php` (the release-ZIP /
  `bin/fluxfiles serve` path) served `_fluxfiles/` — including audit logs,
  the search index, trash, and pre-watermark originals — with no auth,
  because its generic `/storage/` deny sat after the branch that already
  claimed `/storage/uploads/…` URIs. Same nesting gap existed in
  `docker/nginx.conf` and `docs/guides/DEPLOYMENT.md`'s hand-written nginx
  block; fixed in all three, plus added the blanket `/storage/` deny to
  DEPLOYMENT.md.
- **Presign PUT bypassed the virus/DLP scan guard.** Chunked uploads already
  refuse with `409 virus_unscannable`/`dlp_unscannable` when the matching
  claim is on, because browser→S3 bytes can never be scanned — but
  `POST /api/fm/presign {method:"PUT"}` mints the same kind of URL with no
  equivalent guard. Added the same checks to `handlePresign()` and both
  proxy adapters. Also retracted a false enforcement claim: a presigned
  PUT's `ContentLength` parameter is dropped unconditionally by the AWS
  SDK's signature blacklist (confirmed empirically — identical signature
  with and without it), so `max_upload_mb`/`max_storage_mb`/`max_files` were
  never actually enforced server-side for a PUT presign. Comment and docs
  now say so plainly; bounded instead by a 15-minute TTL cap specific to
  PUT presigns (vs the general 24h cap).
- **Quota/usage disk leak.** `/api/fm/quota` and `/api/fm/usage` passed
  `$_GET['disk']` straight to `QuotaManager`, which has no disk-allowlist
  check of its own — a token scoped to `disks:["local"]` could request
  `?disk=s3-private` and receive that disk's size, file count, and top
  folder paths, and the usage-cache write would land `_fluxfiles/usage.json`
  on the foreign disk. Added `hasDisk()`/`hasPerm('read')` checks in core
  and both proxy adapters.

All findings verified by reading the actual code and, for the RCE claims,
by reproducing the exploit against real `git` execution before and after
each fix — not taken on report alone.

> Released: `core-v0.2.92`.

### Fixed — preview presigned URLs now sign Content-Disposition in

- `FileManager`'s two presigned-GET paths — `fileUrl()`'s private-disk preview
  URL and the `/api/fm/presign` media-refresh route — passed only `Bucket` and
  `Key`, so S3/R2 served the object with whatever `Content-Type` it had stored
  and no `Content-Disposition` at all. An `.svg` or `.html` previewed that way
  ran as active content in the **bucket's** origin. No main JWT is reachable
  there, but a custom R2/CDN domain is commonly a subdomain of the host app's
  site — which makes it same-site for `SameSite=Lax` cookies — and nothing
  sanitizes SVG on the way in (`ImageOptimizer` leaves it alone by design), so
  the disposition is the only control.
- Both now sign one in via `presignDisposition()`, reusing the exact inline-safe
  set `handleMediaStream()` and the Share route already enforce (media, raster
  images and PDF inline; everything else attachment) and the RFC-5987 filename
  shape of `ff_content_disposition()`. `DiskManager::presignGetUrl()` already
  accepted a `$disposition` and the Share route already passed one — these two
  callers were the gap, not the mechanism.
- This affected **every** S3 disk with `visibility=private` (the default), not
  only R2. `/img`'s presigned redirect is untouched: its cache keys are always
  raster `.webp`/`.avif` variants, where inline is correct. `PUT` presigns carry
  no disposition — they are uploads, not served responses.

## [0.3.17] — 2026-09-27

> Released: `core-v0.2.91`, `node-v0.1.31`, `python-v0.1.2`,
> `laravel-v0.2.44`, `wordpress-v0.2.52` (pushed in two batches — the
> ≤3-tags-per-push rule).

### Added — 10 shipped claims finally have a named option in every token builder

- `share_brand_name` / `_logo_url` / `_color` / `_link_url`,
  `intake_brand_*` (the same four), `intake_analytics`, and `pro_hints` were
  all implemented, enforced and documented in `docs/reference/CONFIG.md`, but none of the five
  token builders named them — they were reachable only by typing the raw
  snake_case key into the generic `claims` map. Every builder now exposes them
  as a first-class option: `fluxfiles_token()`'s `webp` array, Node's
  `createToken`/`createByobToken` (plus typed `ShareBrand*`
  entries in `types.ts`), Python's `create_token`/`create_byob_token` kwargs,
  and the Laravel/WordPress override maps. Nothing about what a token *can*
  carry changes — the escape hatch already minted all ten — so no core,
  adapter or module behaviour moves; this is the autocomplete and the type
  error that were missing.
- `pro_hints` is written only when explicitly set, in all five builders:
  `Claims::fromJwtPayload` defaults it to **true** when absent, so embedding a
  literal `false` for an unset option would have silently flipped that default.
  This is the same trap that shipped once before in the `viewer`/`editor` role
  presets with `allow_extract`/`allow_chmod`.

### Added — `test-token-builder-parity.php`, so this cannot drift again

- A new unit guard parses every `$payload->x` in `Claims.php` with the same
  regex `test-config-doc.php` uses, then asserts each claim appears in all five
  builders. Two allowlists keep it honest rather than noisy: `$intentionallyRaw`
  (11 claims each builder sets from its own first-class arguments — `sub`,
  `perms`, `disks`, `byob_disks`…) and `$builderExempt`, which currently holds
  WordPress's seven `watermark_*` claims, whose non-forwarding is deliberate
  (the proxy's `/img` port implements no overlay compositing, so a forwarded
  claim would mint a token whose watermark is silently dropped). Every entry in
  both carries its reason, because an unexplained exemption is how this kind of
  drift returns. It runs in the existing `tests/unit/*.php` CI loop — no
  workflow change needed.

## [0.3.16] — 2026-09-26

> Released: `core-v0.2.90`.

### Removed — `limits.sites` and `domains` are gone from the licence payload

- Both were minted by `license-gen` / `LicenseSigner`, persisted by
  `LicenseStore`, and returned to the browser in `GET /api/fm/license` — and read
  by nothing. Every plan in `Plans.php` sold `sites => 0` (unlimited), and no
  code anywhere compared a request against either field, so they were signed
  dead weight that implied an enforcement the product never performed.
  `LicenseManager::limits()` and the `limits` key of `info()` are removed, along
  with the `--sites` / `--domains` flags, the `/issue` body fields and the
  `sites` column. Keys already in customers' hands still verify unchanged —
  unknown payload fields were always ignored, and a regression test now pins
  that. The planned "soft site/domain warning" control is withdrawn with them: the update channel's `updatesAllowed()` plus
  the licence server's per-`jti` revocation check is the lever that actually
  works. An online activation server, if ever built, would mint a site-count
  field back in deliberately.

## [0.3.15] — 2026-09-26

> Released: `wordpress-v0.2.51`.

The licence → update channel, end to end. Three defects that compounded: a key
minted by `license-gen` carried no id and was permanently refused by the update
server; the WordPress updater sent its licence where the server never looks; and
the plugin had no catalogue entry, so the request 404'd before either was
reachable — which is why none of it had been observed. Only the plugin ships a
runtime change (`FluxFilesUpdater`); the rest is vendor tooling and the
reference server, neither of which is distributed.

### Fixed — the WordPress plugin had no catalogue entry, so no site could update

- The update server answers `404 unknown module` for anything absent from
  `build/modules/catalogue.json`, and nothing ever wrote a `wordpress` entry —
  so the updater could never have worked, which is also why the query-string
  licence bug below went unnoticed. `.github/workflows/wordpress-release.yml`
  now emits `wordpress-catalogue.json` (version, ZIP name, sha256 of the exact
  bytes it attached) alongside the release, and `scripts/pack-modules.php`
  **merges** the catalogue instead of overwriting it, so a repack of the paid
  modules no longer deletes that entry.
- The plugin is deliberately NOT added to `ModuleRegistry::$map`: it is MIT
  core, not a gated module, and registering it would put a free product behind
  `ModuleRegistry::require()`. It also has no `src/` and no repo of its own, and
  its artifact is a bundled ZIP rather than a `git archive` of a tag.
- `docs/update-server.example.php` grew a `$FREE_MODULES` allowlist and serves
  the plugin without a licence check. No plan in `Plans.php` grants
  `wordpress`, so a licence gate there would withhold security updates from
  every install forever. The manifest is still signed with the release key and
  `UpdateClient` still re-hashes the download — only entitlement is skipped.

### Fixed — the WordPress updater sent its licence where the server never looks

- `FluxFilesUpdater` put the licence key in the **query string**, while
  `docs/update-server.example.php` reads `Authorization: Bearer` only — the
  same header `bin/fluxfiles update` has always sent. Every check would have
  read as unlicensed (402). It is also a bearer credential, so a URL leaks it
  into access logs, proxy logs and the Referer of the redirected download; the
  key now travels in the header, and only `module`/`current` stay in the URL.
- The reference update server also accepts `REDIRECT_HTTP_AUTHORIZATION`:
  Apache+CGI/FastCGI drops the plain header unless it is passed through and
  re-exposes it under that name, which would otherwise make every client on
  such a host look unlicensed with nothing in any log to explain it.

### Fixed — a licence minted by `license-gen` could never pull an update

- `scripts/license-gen.php` minted no `jti`, so `LicenseManager::id()` returned
  null for every key it produced. That key verifies perfectly and unlocks its
  modules — but `docs/update-server.example.php` refuses (503) to serve a build
  when it has no id to ask the licence server about for the refund/revoke
  check, so the install was permanently stuck on "license status service is not
  configured". The id is now mandatory (random by default, `--jti=HEX24` pins
  it when re-issuing a replacement key for an existing customer record) and
  matches how `services/license-server/LicenseSigner.php` has always minted it.
- The id is written to **stderr**, not stdout, so the documented
  `php scripts/license-gen.php … > key.txt` still writes a clean one-line token.

### Fixed — the WordPress plugin version stopped tracking its tag

- The plugin header said `0.2.43` while the tags had moved on to
  `wordpress-v0.2.50` — eight releases of drift. WordPress decides whether an
  update is available by comparing that header against whatever an update
  channel advertises, so installing an update would never have advanced the
  number and the same update would be offered forever. It has not bitten yet
  only because `wordpress` is absent from `ModuleRegistry::$map`, so the
  updater's catalogue request 404s and the updater is inert.
- Header, `FLUXFILES_VERSION` and `readme.txt`'s `Stable tag:` are back in sync
  at `0.2.50`, and a smoke test now asserts the three agree.

### Added — a `wordpress-v*` tag finally produces an artifact

- The plugin is not split to a Composer repo like core/laravel, so
  `split.yml` bound nothing to its tags and the ZIP only ever existed on
  whoever ran `build-wordpress.sh` by hand. `.github/workflows/wordpress-release.yml`
  now builds it from the tag, verifies the archive really contains the bundled
  core/SDK/vendor tree, and attaches `fluxfiles-X.Y.Z.zip` plus its sha256 to a
  GitHub release. It first refuses to build if the tag and the committed
  version disagree.
- `build-wordpress.sh` takes an optional `X.Y.Z` and stamps it into the built
  copy via `scripts/stamp-wp-version.py` — the version comes from the tag,
  never from a number typed somewhere, the same principle as
  `pack-modules.php`.

## [0.3.14] — 2026-09-26

> Released: `core-v0.2.89`, `laravel-v0.2.43`, `wordpress-v0.2.50`.

A security release. `docs/security/FREE-CORE-SECURITY-AUDIT-2026-09.md` is the
full audit of the MIT free/core surface (core, both PHP proxy adapters, the
browser SDK) behind it: six parallel review agents, every finding re-verified
by hand against running code, every one now closed.

### Fixed — path traversal escaped the tenant prefix (CRITICAL)

- `FileManager::scopedPath()` and `Claims::stripDotSegments()` split on `/`
  only, while Flysystem's normalizer rewrites `\` to `/` **before** it pops
  `..` segments. The two therefore disagreed about what a path meant:
  `a\..\..\b` passed core untouched as one opaque segment and was then
  resolved out of the tenant prefix. The same mismatch walked past
  `isReservedSystemPath()` into `_fluxfiles/` (metadata, search index, audit
  log, trash manifest) and past the legal-hold check. Both sanitizers now
  normalize backslashes before segmenting.

### Fixed — SSRF guard bypasses

- `isPublicIp()` only unwrapped the literal `::ffff:` prefix with a dotted-quad
  tail, so `::ffff:7f00:1`, `::ffff:a9fe:a9fe` (cloud metadata),
  `2002:7f00:1::` (6to4), `64:ff9b::7f00:1` (NAT64) and an expanded
  `0:0:0:0:0:0:0:1` all judged public. The IPv6 branch now judges the packed
  16-byte value from `inet_pton`, never the spelling.
- `FLUXFILES_SSRF_ALLOW_HOSTS` disabled the post-connect rebinding check
  **globally** — one allowlisted private SFTP host switched it off for every
  outbound fetch by every tenant. `assertConnectedIpSafe()` now takes an
  allowance (the addresses this fetch's pre-connect layer already vetted), not
  a bypass.

### Fixed — two ways to read bytes a token was not entitled to

- `restore()` from trash ran neither `assertRelocationExt()` nor
  `assertSafeFilename()`, so a restore could land a `.php` file on a
  web-served local disk. It now asserts `write` as well as `delete` and runs
  the same relocation guards as rename/move/copy, taking the extension from the
  manifest so a tampered BYOB manifest cannot pick it either.
- `GET /api/fm/img` returned the untouched original whenever `Accept` named
  neither AVIF nor WebP — which `curl`'s default `*/*` satisfies. Only the
  watermark claim was checked, so a preview-only token (`allow_download=false`,
  no watermark) still got `img_base` from `list()` and one request returned
  full-resolution bytes. `ImageToken` now carries the download claim, and both
  fall-through points force a transform or 415.

### Fixed — WordPress gave every logged-in user a full-disk token

- 16 REST routes gated on `is_user_logged_in()` alone, and the activation
  default granted `read+write+delete` over an empty prefix — so any Subscriber
  on an open-registration site had the whole disk. The routes now require a
  capability (`upload_files` by default, lowerable via the
  `fluxfiles_required_capability` filter), and `tokenForCurrentUser()` derives
  the minted role from the user's own capabilities
  (`manage_options`/`delete_posts` → admin, `upload_files` → editor, else
  viewer), intersected with the site-wide perms option so it can only ever
  narrow it. An explicit `role`/`perms` override is unaffected.

### Fixed — audit log was evadable with one HTTP header

- `audit()` called `json_encode()` without `JSON_INVALID_UTF8_SUBSTITUTE`, and
  `false . "\n"` is just `"\n"` — so `User-Agent: A\xFFB` made any destructive
  action unloggable while it still succeeded. The flag is now passed there and
  in the five sibling writes with the same exposure, with a fallback entry so
  the log always gains a row rather than a blank line.

### Fixed — `/api/fm/audit` was ungated and unscoped in both proxies

- Neither proxy checked `hasPerm('audit')` nor passed `$claims`, so in proxy
  mode every tenant read the whole per-disk audit log. Both now do, and both
  forward the `action`/`from`/`to`/`path` filters core supports.

### Fixed — CodeMirror was loaded from a CDN with no SRI

- ~25 `<script>` tags from cdnjs executed in the origin that holds the main
  JWT. CodeMirror 5.65.16 is now vendored at `assets/vendor/codemirror/`.
  fm.js derives its asset base from its own
  `document.currentScript.src` rather than a page-relative `../assets`, both
  proxy adapters' asset routes now reach `assets/vendor/**`, and the WordPress
  plugin build bundles the directory — without which the code
  editor silently fell back in every WordPress install.

### Fixed — framing and `postMessage` targeting

- `postMessage` fell back to `targetOrigin: '*'` whenever `_parentOrigin` was
  unset, which the server-injected boot branch left that way. `'*'` is now
  reachable only for `FM_READY` (the handshake, whose payload is non-sensitive);
  every other message is dropped rather than broadcast. A boot payload can name
  its host via `__FM_BOOT__.parentOrigin`.
- `/public/` sends `Content-Security-Policy: frame-ancestors`, from the new
  `FLUXFILES_FRAME_ANCESTORS` or else `'self'` plus
  `FLUXFILES_ALLOWED_ORIGINS`.

### Fixed — served `/storage/` and media endpoints

- `docker/nginx.conf` and `router.php` now deny `/storage/` (leaving
  `/storage/uploads/` served).
- `/img` and `/stream` dispatched before the rate limiter, with no ceiling on
  cache writes into a `_variants/` the tenant cannot see or purge. Both now run
  a per-`sub` bucket — `FLUXFILES_IMG_RATE_LIMIT` (120/min) and
  `FLUXFILES_STREAM_RATE_LIMIT` (300/min), 0 to disable — in core and in both
  proxies.

### Fixed — `/img` variant cache collided between same-named files

- `transformCacheKey()` used `PATHINFO_FILENAME` while the upload-time variant
  path used `PATHINFO_BASENAME`, so `a.jpg` and `a.png` shared a cache entry
  whenever they shared an mtime second — one image served as the other. It now
  uses the full basename, as its own comment always said it must.

## [0.3.13] — 2026-09-26

> Released: `sdk-v0.2.9`, `node-v0.1.30`, `react-v0.2.10`, `vue-v0.2.10`.

JS-package-only release. It carries the browser-SDK and Node-token fixes that
shipped as source in the 0.3.12 core release (`9893fb2`) but were never tagged
or published to npm, so no installed adapter actually had them.

### Fixed — SDK/React/Vue: `postMessage` listeners accepted frames they do not own

- The `message` handlers in `packages/sdk/fluxfiles.js`,
  `packages/react/src/useFluxFiles.ts` and `packages/vue/src/useFluxFiles.ts`
  checked `e.origin` but never `e.source`. A same-origin frame the host page
  also embeds — an ad slot, a widget, any other iframe served from the
  FluxFiles origin — could therefore post a well-formed `FM_EVENT` and have the
  host treat it as a real pick or event from the file manager. Each listener
  now requires `e.source === <the FluxFiles iframe>.contentWindow` before the
  origin check, so only the frame the adapter itself created can talk to it.

### Fixed — Node: `verifyToken()` ignored `nbf` and trusted claim types

- `verifyToken()` only looked at `exp`, and only when it happened to be a
  number. A token whose `nbf` (not-before) is still in the future was accepted
  as valid, and a token carrying `exp` as a string or an array of claims got
  past the checks entirely. It now rejects non-object claim payloads, requires
  `exp`/`nbf`/`iat` to be finite numbers when present, treats `exp === now` as
  expired rather than valid, and refuses a token that is not yet active
  (`nbf > now`, or `iat > now` when `nbf` is absent). `FluxClaims` gained the
  matching optional `nbf` field.

### Changed — Node: doc links point at the moved design/reference paths

- The `docs/ACL-ROLE-PRESETS-DESIGN.md` and `docs/CONFIG.md` references in
  `token.ts`/`types.ts` now read `docs/design/…` and `docs/reference/…`.

## [0.3.12] — 2026-09-26

> Released: `core-v0.2.88`, `laravel-v0.2.42`, `wordpress-v0.2.49`.

### Fixed — Core: storage-policy, metadata-ownership and SDK boundary hardening

- **S3 multipart completion is validated before it publishes.** `ChunkUploader::
  complete()` now rejects malformed part lists (non-integer or non-ascending
  `PartNumber`, empty `ETag`, an empty list), then calls `listParts` and binds
  the real byte size to the exact part numbers **and** ETags being completed —
  a part that is missing or changed since upload fails with `409 invalid_parts`.
  The size is checked against the token's quota/upload limits (via the new
  `FileManager::validateChunkUpload()` preflight) **before** completion, because
  deleting a rejected object afterwards would lose the previous bytes at that key.
- **Write quotas and download restrictions are enforced on more paths**: the
  `max_files` file-count cap now applies to cross-disk copy/move and to ZIP
  extraction (counting only entries that create a new target), and
  `putContent()` honours `allow_download` plus the storage quota (charging only
  the size delta) and refreshes the size/mtime/hash metadata it used to leave stale.
- **Metadata import can no longer claim another user's files**:
  `MetadataImporter::import()` takes an explicit `$ownerId` that overrides any
  `owner` field in the imported rows, and non-array rows are reported per-row
  instead of aborting the batch.
- **URL import pins DNS.** `SsrfGuard::curlOptionsForIps()` pins curl to the
  addresses the guard already checked (`CURLOPT_RESOLVE`, preserving the URL host
  for TLS) and clears `CURLOPT_PROXY`, closing the TOCTOU window where a hostname
  could re-resolve to an internal address between the check and the connect, or
  where a proxy would resolve the original hostname itself and bypass the pin.
- **The SDK ignores postMessage from any window but its own iframe**
  (`e.source !== iframe.contentWindow`), so another frame on the host page cannot
  forge FluxFiles events. The React and Vue wrappers carry the same check.
- Regression coverage added: `tests/unit/test-chunk-preflight.php`,
  `tests/integration/test-write-policy-parity.php`,
  `tests/integration/test-url-import-fetch.php` and the self-booting
  `tests/e2e/test-write-policy-http.php`.

### Fixed — Licensing: perpetual-renewal terms clarified

- `LicenseManager` and `UpdateClient` state the perpetual-fallback behaviour
  explicitly: a lapsed subscription keeps the last licensed version working and
  only stops serving *newer* builds.

### Changed — Docs: deployment guidance reorganized

- Deployment docs reorganized and hardened; the accompanying code change is
  comment/docblock-only across `api/` plus a one-line asset touch-up.

### Fixed — Laravel/WordPress proxies: `/api/fm/zip` and `/api/fm/chmod` were never proxied

- `POST /api/fm/zip` had no route in either proxy adapter, and `allow_zip`
  defaults to **true** in `Claims`. The UI's `canZip` gate was therefore on in
  proxy mode, so the toolbar rendered its "Download ZIP" button and every click
  404'd — a visibly dead control in both Laravel and WordPress embeds. Verified
  live against the real WordPress plugin before fixing.
- `GET`/`POST /api/fm/chmod` had the same gap, latent until an SFTP disk is in
  play. Both proxies already register BYOB disks (which may be `sftp`), so
  chmod was reachable in principle and was simply never ported.
- Both are now proxied: `FluxFilesApi::handleZip()`/`handleGetChmod()`/
  `handleSetChmod()` (WordPress) and `FluxFilesController::zip()`/`getChmod()`/
  `setChmod()` plus three routes in `routes/fluxfiles.php` (Laravel). The zip
  handlers call `zipManifest()` first so a rejected request is still a clean
  JSON error, then stream via `streamZip()` — no buffering, matching the
  existing `handleStream()`/`handleImg()` precedent. `/zip` is deliberately
  **not** audited, matching core (`index.php`'s handler exits before the audit
  block and `/zip` is absent from `resolveAuditAction()`); `setChmod` audits and
  dispatches a webhook like every other proxied write.
- Both smoke suites had these on their `$intentionallyUnproxied` allowlist with
  rationales that had gone stale: chmod's ("the proxy doesn't expose SFTP") is
  contradicted by the proxies' own BYOB `sftp` disk registration, and zip's
  ("REST handlers don't do raw streaming") by `handleStream()`/`handleImg()`/
  `handleAuditExport()`. Both entries are removed, so the existing route-parity
  guard now enforces the fix. `sso/*` and `metadata/export|import` stay
  allowlisted — those rationales are still correct.
- New Playwright coverage drives `/api/fm/zip` through both real proxies and
  asserts real zip bytes (`PK\x03\x04`), locking the dead-button regression:
  `wordpress-e2e/wp.spec.ts` against the WP REST proxy, `e2e/laravel.spec.ts`
  against the Laravel app — the latter also pins `Content-Type` and
  `Content-Disposition` on the wire, since ZipStream sets those from inside the
  `response()->stream()` callback.

### Fixed — WordPress e2e: rebuilt plugin was served stale

- `wordpress-e2e/setup.sh` now touches the plugin's files from inside the
  container before configuring the site. `build-wordpress.sh` rewrites
  `build/fluxfiles` wholesale, and Docker Desktop's file-sharing cache keys on
  inode — so on a re-run the container kept serving the previous build (same
  paths, new inodes) even across a full `wp-env` restart, making a freshly added
  REST route 404 against an artifact that already contained it.

### Fixed — CI/dev: S3 backend moved from MinIO to LocalStack

- The `Live S3 (MinIO)` job (and `docker-compose.yml` / `make s3-minio`) could
  no longer pull an image. MinIO has closed its public distribution three times
  now: `bitnami/minio`'s free Docker Hub tags went in 2025, `minio/minio`
  started 403ing anonymous pulls in Sep 2026, and the `quay.io/minio/minio`
  mirror MinIO's own docs point at now 401s for anonymous clients too — there
  is no anonymous MinIO image left to pull.
- Replaced with LocalStack's S3 (`localstack/localstack:4`, anonymous pull),
  which implements what this suite actually exercises: multipart upload with
  presigned part URLs, presigned GET/PUT, and per-object visibility. The CI job
  is now `s3-localstack`, the compose service is `s3` on `:4566` (credentials
  `test`/`test`), and the Makefile target is `make s3-local`. No application
  code changed — only test/dev infrastructure and the docs that named MinIO.
- Two assertions in `test-s3-live.php` needed adjusting for the new backend:
  - The private-bucket "unsigned GET is denied" check is now waivable via
    `FXTEST_S3_ANON_NOT_ENFORCED=1` (set for the LocalStack job only).
    LocalStack stores ACLs and public-access-block settings but never evaluates
    them for anonymous requests, so a private object still answers an unsigned
    GET with 200. The assertion still runs, and must pass, against real AWS/R2.
  - `B3: chunk complete rejects oversized parts` asserted
    `$meta->get(...) === null` for the rejected key. That was always too strict
    on S3: the test writes `original` to the key first and the assertion above
    it requires those bytes to survive, so HeadObject still succeeds and
    `getFromS3()` returns an all-null array rather than `null`. It now asserts
    that no FluxFiles metadata was saved, matching the existing
    pre-existing-object test's emptiness-vs-absence handling. MinIO happened to
    mask this; the check is stricter and more accurate now.

## [0.3.11] — 2026-09-14

> Released: `core-v0.2.87`, `sdk-v0.2.8`, `python-v0.1.1`, `ckeditor4-v0.3.4`,
> `tinymce-v0.3.4`, `summernote-v0.1.4`.

### Fixed — Core/SDK: dead remote `crop` command

- `fm.js`'s `handleCommand` had no case for the `crop` `FM_COMMAND` sent by
  React's/Vue's `useFluxFiles().crop()` — the call was a silent no-op.
  Added a stateless, one-shot remote crop handler (same pattern as the
  existing `aiTag` remote command) that crops `detailFile` via
  `POST /api/fm/crop`. The vanilla SDK (`fluxfiles.js`/`fluxfiles.d.ts`)
  gained a matching `crop()` method/declaration; React and Vue already had
  full plumbing down to the hook/component layer.

### Added — Python SDK: audit export / DLP scan / legal hold typed kwargs

- `fluxfiles-token`'s `create_token()`/`create_byob_token()` had no typed
  kwargs for `allow_audit_export`, `audit_retention_days`,
  `allow_dlp_scan`, `dlp_entity_types`, `dlp_scan_extensions`,
  `dlp_max_scan_kb`, `dlp_min_score`, and `allow_legal_hold` — Node's SDK
  has exposed these since `76d4f67`, but Python callers could only reach
  them through the raw `claims={}` escape hatch. Both builders and the
  shared `_apply_tenant_overrides()` helper now accept them directly,
  mirroring `token.ts` 1:1. `docs/design/PYTHON-TOKEN-SDK-DESIGN.md`'s example
  signature updated to match.

### Added — Editor plugins: `allowedTypes`/`path` forwarding

- CKEditor 4, TinyMCE, and Summernote plugins now forward an `allowedTypes`
  file-extension filter and a `path`/prefix option to `FluxFiles.open()`
  (TinyMCE via `fluxfiles_allowed_types`/`fluxfiles_path` params,
  CKEditor4/Summernote via `config.fluxfiles.allowedTypes`/`path`) —
  previously only the vanilla SDK, React, and Vue wrappers exposed these.

No new JWT claims or `docs/reference/CONFIG.md` changes — this release wires up
already-existing capabilities (crop API, DLP/audit/legal-hold claims,
picker filtering) that some SDKs/adapters weren't yet exposing.

## [0.3.10] — 2026-09-12

> Released: `core-v0.2.86`, `laravel-v0.2.41`, `wordpress-v0.2.48`, `node-v0.1.29`.

### Added — Mint-time compliance claim support in embed helpers + Node SDK

- `fluxfiles_apply_webp_claims()` (`packages/core/embed.php`) and
  `applyTenantOverrides()` (`@fluxfiles/node`) were missing mint-time support
  for `allow_audit_export`, `audit_retention_days`, `allow_dlp_scan` (+ its
  entity/extension/size/score tuning claims), and `allow_legal_hold` — core
  already enforced all of these, but PHP and Node callers had no way to set
  them without dropping to the raw `claims` escape hatch. Both now expose
  them directly.

### Fixed — Proxy adapters, legal-hold ID type, CI

- **Laravel/WordPress proxy controllers now log audit + dispatch webhook on
  every mutating route.** Unlike core's `index.php`, which has one
  centralized post-response audit/webhook hook, both proxy controllers call
  `logAudit()`/`dispatchWebhook()` individually per route. A review found
  six routes silently skipped both (metadata delete, audit purge,
  legal-hold place/release, version restore, OCR) plus chunk-upload
  complete/abort — version-restore's second call site was also missing it.
  Locked down with a regression test that inspects controller source per
  method so a future edit can't silently drop it again.
- **`hold_id` no longer silently casts to int for all-digit hold IDs.**
  `matchOverlappingHold()` returned `hold_id` straight from the holds-array
  key; PHP silently casts an all-digit string array key to int (both via
  `json_decode(..., true)` on `holds.json` and via a plain array assignment
  on the DB-backed handlers' row id), so a randomly generated hold ID that
  happened to be all digits came back as an int instead of a string. Cast
  back to string in all four `MetadataRepositoryInterface` implementations
  (JSON, generic DB, Laravel DB, WordPress DB). This is what flaked
  `test-legal-hold-enforcement.php`'s mixed-page `list()` test in CI
  (`core-v0.2.82`+).
- **CI — MinIO pulled from quay.io instead of Docker Hub.** Docker Hub now
  denies anonymous pulls of `minio/minio`, which broke the Live S3 (MinIO)
  CI job and local `make up`. Switched both the workflow and
  `docker-compose.yml` to MinIO's maintained public mirror,
  `quay.io/minio/minio`.

### Docs

- Repo-wide accuracy pass across API/architecture/compliance/retention/SDK/
  ops docs: corrected drifted file/module counts (module count 9→11→13
  after DLP/legal-hold shipped 2026-09-06; `api/` file count), labeled
  unproxied core-standalone-only routes, and tightened wording in the
  compliance scorecard, DLP/PII redaction, industry presets, license
  expiry, and Python token SDK design docs to match current behavior.

No new JWT claims beyond `allow_audit_export`/`audit_retention_days`/
`allow_dlp_scan`(+tuning)/`allow_legal_hold` — all were already documented
in `docs/reference/CONFIG.md`; this release only wires mint-time helper support for
claims core already enforced.

## [0.3.09] — 2026-09-09

> Released: `core-v0.2.85`.

### Fixed — Three gaps in the license-expiry-notifications feature (0.3.08 / `core-v0.2.84`)

- **Core UI — license badge could leak into an embedded iframe**: the
  standalone UI already gated the boot-time license fetch and `proGate()` on
  `window.parent === window`, but `openUsage()` (the "Storage usage" button)
  did not — clicking it inside an embedded instance could fetch and render
  license info regardless of framing, making the badge appear persistently
  for that session. `openUsage()` now only fetches license info at the top
  level, and the `licenseBadgeVisible` getter now independently re-checks the
  same guard itself rather than relying on callers never populating
  `licenseInfo` while framed (`packages/core/assets/fm.js`). Covered by a new
  `packages/core/tests/browser/license-badge-iframe.spec.ts`.
- **license-server — duplicate/contradictory renewal reminders**: a
  recurring subscription renewal (`pro-monthly`/`studio-monthly`/
  `support-monthly`) fires a new Polar order per billing cycle, which used to
  mint a brand new `active` row without retiring the previous one — so
  `needingReminder()` could return both a stale "expired" row and the fresh
  "renews soon" row for the same customer in the same cron run, a
  self-contradicting pair repeating every cycle. `LicenseIssuer::issue()` now
  calls a new `LicenseStore::supersedeActiveForCustomerPlan()` right after
  storing each fresh issuance, retiring any other `active` row for the same
  `(customer, plan)`. Since this only self-heals on a pair's *next* renewal,
  a new one-off `backfill-supersede-duplicates.php` script (dry-run by
  default, `--apply` to write) cleans up rows already duplicated before this
  fix shipped — see `services/license-server/README.md`.
- **license-server — cron overlap**: `send-renewal-reminders.php` now takes
  a non-blocking `flock()` around its run, so a second overlapping cron
  invocation exits immediately instead of racing the one already in
  progress.

No new JWT claims — `docs/reference/CONFIG.md` is unaffected.

## [0.3.08] — 2026-09-09

> Released: `core-v0.2.84`, `laravel-v0.2.40`, `wordpress-v0.2.47`.

### Added — Proactive license-expiry notifications (core UI, WordPress, Laravel, license-server)

Four independent surfaces from `docs/design/LICENSE-EXPIRY-NOTIFICATIONS-DESIGN.md`,
closing the gap where an expiring/expired licence was silent until a paid
feature actually broke:

- **Core standalone UI** — eager license fetch on boot plus a toolbar badge
  when the licence is expiring soon or already past expiry/grace
  (`packages/core/assets/fm.js`/`fm.css`, `packages/core/public/index.html`).
  Reads the existing `GET /api/fm/license` route; no new endpoint or claim.
- **WordPress** — dismissible site-wide admin notice under Settings when the
  licence is expiring or expired (`packages/wordpress/includes/
  FluxFilesAdmin.php`), with its own test coverage
  (`packages/wordpress/tests/test-wp-license-notice.php`).
- **Laravel** — `FluxFiles::licenseInfo()` facade method exposing the same
  `LicenseManager::fromEnv()->info()` data for apps that want to build their
  own notice instead of a bundled UI (`packages/laravel/src/
  FluxFilesFacade.php`, `FluxFilesManager.php`); no bundled UI by design.
  Calls a pre-existing core method, so no `composer.json` floor bump.
- **license-server** — new `send-renewal-reminders.php` cron script sends
  renewal-approaching and past-expiry/grace emails per licence, worded by
  `enforcement` (`perpetual` vs `subscription`) since the consequence of
  lapsing differs; delivery is best-effort and never blocks issuance
  (`LicenseIssuer.php`, `LicenseMailer.php`, `LicenseStore.php`).

No new JWT claims — `docs/reference/CONFIG.md` is unaffected.

## [0.3.07] — 2026-09-08

> Released: `core-v0.2.83`, `node-v0.1.28`, `python-v0.1.0` (first
> `fluxfiles-token` PyPI release).

### Added — `fluxfiles-token` Python SDK; role/edition presets on BYOB tokens (core + Node)

- **New Python 3.10+ SDK** (`packages/python/`, `fluxfiles-token`) — mint-only
  JWT builder mirroring `@fluxfiles/node`'s API in snake_case, byte-compatible
  with core PHP and Node for both plain and BYOB tokens (HKDF-SHA256 +
  AES-256-GCM credential encryption, `PyJWT` + `cryptography`). Published to
  PyPI via `pypi-publish.yml` (OIDC Trusted Publishing, no long-lived token).
- **BYOB role/edition presets, closing the last gap** — `fluxfiles_byob_token()`
  (core `embed.php`) and `createByobToken()` (`@fluxfiles/node`) now accept
  `role`/`edition` the same way `fluxfiles_token()`/`createToken()` and the
  Laravel/WordPress builders already did, using the same 8-step merge order
  (BYOB's own `['read','write']`/`false` perms defaults → edition preset →
  role preset → explicit kwargs → `claims` escape hatch). `disks`-merging
  stays BYOB-only (unaffected).
- **Shared cross-language test fixtures** — `docs/testdata/token-vectors.json`
  and `docs/testdata/byob-vectors.json`, consumed identically by the PHP,
  Node, and Python test suites for role/edition-preset and BYOB vectors,
  replacing per-language hardcoded cases where they should agree. Includes
  decode-level (`Claims::fromJwtPayload`) assertions for the
  `allow_extract`/`allow_chmod` absent-defaults-to-`true` behavior, so a
  regression there fails the suite rather than being silently coerced away.
- `docs/reference/CONFIG.md` documents the Python SDK as a fifth minting surface.

## [0.3.06] — 2026-09-06

> Released: `core-v0.2.82`, `laravel-v0.2.39`, `wordpress-v0.2.46`,
> `node-v0.1.27`. This core tag also carries the four entries below
> (`0.3.01`, `0.3.03`–`0.3.05`), none of which shipped their own separate tag —
> nothing was released between `core-v0.2.81` and this tag. The adapter
> tags also carry their portions of `0.3.03` (four-gaps fix) and `0.3.05`
> (studio/enterprise preset).

### Added — DLP/PII redaction, Legal Hold, and a free Compliance Readiness Scorecard

Three features from the same design pass (`docs/design/DLP-PII-REDACTION-DESIGN.md`,
`docs/design/RETENTION-LEGAL-HOLD-DESIGN.md`, `docs/design/COMPLIANCE-SCORECARD-DESIGN.md`):

- **DLP/PII redaction** — new paid module `dlp` (`allow_dlp_scan`), engine-only
  like OCR/Virus/Backup/C2PA (no client UI). Scans upload/putContent/
  extractZip content for PII patterns before the bytes are written, same
  fail-closed wiring shape as virus scanning. Tunable via `dlp_entity_types`/
  `dlp_scan_extensions`/`dlp_max_scan_kb`/`dlp_min_score`; forwarded
  unconditionally by both the Laravel and WordPress proxies.
- **Legal Hold** — new paid module `legal-hold` (`allow_legal_hold`),
  `POST/GET /api/fm/hold`, `/hold/release`, `/hold/list`, `/hold/status`.
  Enforcement itself (`FileManager::assertNoActiveHold()`) needs no
  claim/license check and is unconditional on delete/trash/rename/move/
  crossMove — only the management endpoints are module-gated.
  `holdCovering()` (exact+descendant match) is used for the status/list
  read path; `holdBlocking()` is bidirectional — a hold on a descendant
  also blocks mutating its ancestor folder — and is what enforcement
  actually calls. `MetadataRepositoryInterface` gained the 7 hold methods,
  implemented by `StorageMetadataHandler` and every DB-backend handler
  (core, Laravel, WordPress).
- **Compliance Readiness Scorecard** — `GET /api/fm/compliance/scorecard`,
  free/core, gated only by the existing `audit` permission, **zero new
  claims**. Reports on/off/locked status for six compliance-adjacent
  capabilities (virus scan, C2PA, audit export, SSO, DLP, legal hold) so
  every operator — including free-tier — sees exactly what they're
  missing; this is the in-product surface that markets the paid bundle,
  not part of the bundle itself. Deliberately never uses "compliant"/
  "score"/"certified" in a certifying sense anywhere in the API, UI, or
  any of the 16 locales — FluxFiles has no actual GDPR/SOC2/HIPAA audit
  behind it, so the response reports plain fractions
  (`enabled_count`/`available_count`/`total_count`) plus an always-visible,
  non-collapsible `disclaimer` string instead.

## [0.3.05] — 2026-09-05

> Released: `core-v0.2.82` — same core tag as `0.3.06` above.

### Added — Studio edition preset, enterprise bundle completed

Adds a `studio` mint-time preset (pro + versioning/webhooks/ai_vision/ocr) to
all four token builders (`embed.php`, node `token.ts`, Laravel, WordPress) so
Studio-tier operators no longer hand-set those claims one by one. The
`enterprise` preset is filled out to match `Plans.php`'s full module list
(adds versioning/webhooks/ai/ocr/backup/audit-export).
`docs/guides/INDUSTRY-PRESETS.md` updated to reflect the shipped preset instead of
flagging it as a gap.

## [0.3.04] — 2026-09-04

> Released: `core-v0.2.82` — same core tag as `0.3.06` above.

### Fixed — Origin spoofing could hand out a Share/Intake link on an attacker's domain

`ff_request_origin()` now validates against `FLUXFILES_ALLOWED_ORIGINS` when
that env var is set: a forged `Host`/`X-Forwarded-Proto` behind a
misconfigured proxy or cache could otherwise make the Share/Intake create
route mint a recipient link on an origin the operator never configured. An
origin outside the allowlist now falls back to the first declared origin; an
empty allowlist (the default) is unchanged. (N5 from the Share public-landing
security review.)

## [0.3.03] — 2026-09-04

> Released: `core-v0.2.82` — same core tag as `0.3.06` above. Laravel and
> WordPress also carry their portion of this fix (chunk-complete and
> optimize-claim parity).

### Fixed — Four security/correctness gaps found in review

- **BYOB SSRF**: an S3 disk endpoint host that failed to resolve at decode
  time used to be let through unpinned (a DNS-rebinding TOCTOU window);
  it now fails closed, and `BucketDoctor`'s presign check is pinned to the
  same validated IP with a post-connect re-check.
- **Chunk upload**: the real assembled size is now re-validated (via
  HeadObject) against `max_upload`/quota after an S3 multipart complete,
  since parts are PUT straight to S3 with no size condition; a violation
  now deletes the object instead of leaving it stored. Laravel/WordPress
  proxy controllers mirror this.
- **Metadata sidecar**: `*.meta.json` is now a reserved, write-blocked
  filename shape (`FileManager::assertNotSystem`), closing an
  ownership-hijack path where a forged legacy sidecar was trusted on read.
  Numeric-looking file names (`"5"`, `"0"`) no longer break index
  iteration after PHP's array-key coercion to int.
- **fm.js**: `postMessage` sender identity (`e.source === window.parent`) is
  now validated before the origin-lock check, so a same-page sibling can't
  win the `FM_CONFIG` handshake race.

## [0.3.01] — 2026-09-03

> Released: `core-v0.2.82` — same core tag as `0.3.06` above.

### Added — Opt-in SFTP host-key fail-closed + modern-cipher hardening

`require_host_key` rejects an SFTP disk with no `host_fingerprint` pinned
instead of silently trusting any host key; `strict_algorithms` restricts the
handshake to a modern KEX/cipher/MAC/host-key allowlist (excluding SHA-1 KEX,
RC4, 3DES, CBC ciphers, `ssh-dss`, and MD5/SHA-1 MACs). Both default off, so
existing disks keep working unchanged; BYOB SFTP configs get both for free
since `CredentialEncryptor` doesn't allowlist config fields. (Docs follow-up:
the `ssh-keygen -E sha512` fingerprint instructions for non-RSA host keys were
previously wrong — `-E sha512` prints base64, not colon-hex like `-E md5`
does — and have been corrected to a verified one-liner.)

## [0.3.00] — 2026-09-01

> Released: `core-v0.2.80`. Laravel/WordPress adapter floors bumped to
> `^0.2.80` — `WpDbMetadataHandler`/`LaravelDbMetadataHandler` implement
> `MigrationImportInterface`, which core only gained at this tag; the
> `Adapter ↔ core floor guard` CI job caught the stale `^0.2.79` floor
> (fatal "Interface not found" against the old worktree).

### Changed — `MetadataRepositoryInterface` widened (BC-break for direct implementers)

Phase 1 of the DB-storage-migration design (`docs/design/DB-STORAGE-MIGRATION-DESIGN.md`
§2): `MetadataRepositoryInterface` grew from 11 to 26 methods — folder-index
(`trackDir`/`trackParents`/`dirsCreated`/`renameDirPrefix`/`deleteDirPrefix`/
`searchFolders`), audit (`readAudit`/`audit`/`readAuditArchive`/
`purgeAuditBefore`), trash (`allTrash`/`getTrash`/`addTrash`/`removeTrash`),
and `indexFile` — plus a signature fix: `search()` was missing the
`bool $includeHidden = false` parameter it actually needed (production code
was already calling it with 5 args against the concrete class; the interface
had drifted out of sync). **If you implement `MetadataRepositoryInterface`
directly** (rather than using the built-in `StorageMetadataHandler`), you
must now implement these 15 additional methods and the corrected `search()`
signature, or your class will trigger a PHP fatal error.

`FileManager.php`'s 19 `instanceof StorageMetadataHandler` guards (4 of which
threw `trash_unavailable` when the check failed) are removed — the interface
now always guarantees these methods, so trash/audit/folder-indexing are no
longer conditional on the concrete class. No behavior change for anyone using
`StorageMetadataHandler` (the only implementer today); this is the seam a
future DB-backed handler plugs into. `index.php` and the Laravel/WordPress
adapters now type-hint the interface instead of the concrete class at their
metadata-repo consumption points; construction is unchanged. Added
`tests/unit/test-metadata-repository-interface.php`, a reflection-based
conformance guard between the interface and `StorageMetadataHandler`.

### Fixed — ACL role presets: `viewer`/`editor` could chmod on SFTP disks

`docs/design/ACL-ROLE-PRESETS-DESIGN.md`'s `viewer`/`editor` presets omitted
`allow_extract`/`allow_chmod` on the assumption that an absent claim decodes
false — but `Claims::fromJwtPayload` actually defaults those two specifically
to **true** when absent (unlike `allow_code_edit`/`show_hidden`, which do
default false). A minted `viewer`/`editor` token therefore carried an
unintended `allow_chmod=true`, letting a read-only/contributor role change
file permissions on an SFTP disk. Fixed by setting `allow_extract`/
`allow_chmod` explicitly in all four role-preset builders (`embed.php`,
`packages/node/src/token.ts`, `FluxFilesManager.php`, `FluxFilesPlugin.php`).
Also fixed the test gap that let this ship: `test-role-preset.php` and the
Laravel/WordPress/Node smoke suites only asserted `isset()` on the raw JWT
payload, which can't distinguish "claim absent" from "claim explicitly
false" — they now assert the actual decoded `Claims::fromJwtPayload(...)`
value.

### Fixed — Share Analytics: `embed.php`/Node lacked named claim forwarding

`share_analytics` had named forwarding in the Laravel/WordPress token
builders but only the generic raw-claims escape hatch in `embed.php` and
`@fluxfiles/node` — functionally reachable but inconsistent with the other
three Share landing claims. Added `shareAnalytics` to both, matching
`sharePreview`'s pattern.

## [0.2.99] — 2026-08-31

> Released: `ckeditor4-v0.3.3`, `tinymce-v0.3.3`, `summernote-v0.1.3`,
> `vue-v0.2.9`. No core/Laravel/WordPress change in this entry.

### Fixed — Editor plugins: stored XSS via unescaped `"` in inserted attributes

The CKEditor 4, TinyMCE, and Summernote plugins built `<img src="..." alt="...">`/
`<a href="...">` markup with `CKEDITOR.tools.htmlEncode`-equivalent helpers that
only escape `&`/`<`/`>` — correct for text-node context, not attribute-value
context. A file's `alt_text`/title/URL containing a `"` (settable by any user
who can rename or set metadata on a file the editor operator can browse) could
break out of the attribute and inject arbitrary HTML/JS into the inserted
content — a stored XSS. Fixed by using each editor's attribute-escaping helper
(`htmlEncodeAttr` for CKEditor 4; equivalent inline escapers added for TinyMCE/
Summernote) for every `src`/`href`/`alt`/`title` value, with regression tests
asserting a crafted `alt_text`/URL can no longer break out of its attribute.

### Fixed — Vue: `useFluxFiles` froze props at initial mount

`FluxFiles.vue` passed a plain object literal to `useFluxFiles`, so a `computed`
wrapping mutable props (`token`, `disk`, `locale`, etc.) was never read — prop
changes after mount (e.g. a refreshed token) silently had no effect. Wrapped
the options in a `computed()` so `useFluxFiles`' internal `(options as any).value
?? options` unwrap tracks every prop. Also exposed `setLocale`/`updateToken`
on the component's `defineExpose()`, which existed on the underlying handle
but weren't reachable from a `<FluxFiles>` template ref.

## [0.2.98] — 2026-08-31

> Released: `core-v0.2.79`, `wordpress-v0.2.44`. Laravel untouched by this
> entry — its floor stays `^0.2.77`.

### Fixed — WordPress proxy: gated stream/img URLs 404'd on a real site

Found while running the real-adapter e2e for stream/img (not by inspection):
`FileManager::gatedLocalUrl()`/`imgBaseUrl()` hardcoded a bare `/api/fm/...`
path, correct only when the API is mounted at the iframe's own origin root
(true for standalone and the Laravel proxy). WordPress's REST API never
resolves at a bare root — only under `/wp-json/{namespace}/...` — so every
`<img>`/`<video>` pointed at gated media (`fluxfiles_local_private`) 404'd
in a real WordPress browser. This is a total-failure bug, not a cosmetic
one: any WordPress site with gated local media enabled had broken previews.

- New `FileManager::setApiBasePath(string $base)` (core), defaulting to
  `/api/fm` — unchanged behavior for standalone/Laravel. WordPress's shared
  `fileManager()` builder now calls it with
  `rest_url('fluxfiles/v1') . '/api/fm'`.
- WordPress adapter's core floor bumped to `^0.2.79` (the tag that first
  ships `setApiBasePath()`).

## [0.2.97] — 2026-08-31

> Released: `laravel-v0.2.37`. No core or WordPress change in this entry.

### Fixed — Laravel proxy: stream/img served wrong Content-Type

A controller action returning `void`/`null` lets Laravel's kernel build its
own default `Response`, and Symfony's `Response::sendHeaders()` always
re-asserts `Content-Type` — silently overwriting the real image/video MIME
type `stream()`/`img()`/`serveBytes()` already sent, so every `<img>`/
`<video>` hitting these endpoints got back `text/html`. Added the same
`exit;` after raw output that `publicLink()` already used, plus a static
regression test guarding against a bare `return;` creeping back in.

## [0.2.96] — 2026-08-30

> Released: `core-v0.2.78`. No paid-module version bump: `AiVisionModule`'s
> server side (`/api/fm/ai-vision`, `allow_ai_vision` claim) is untouched,
> only its UI wrapper.

### Added — AI Vision operator UI

`AiVisionModule` and its `/api/fm/ai-vision` route (bg-remove / upscale /
smart-crop via a BYO vision-provider key) were fully implemented server-side
but had no client, the same gap already closed for Share/Intake/Versioning.

- fm.js/index.html: an AI Vision modal (bg_remove/upscale/smart_crop actions,
  busy/error/result states), a detail-panel button, and context-menu +
  action-sheet entries — raster-only (`canAiVisionFile` mirrors
  `ImageOptimizer::isImage()`'s extension set, no SVG), folded into the same
  three-state `proGate('allow_ai_vision', 'ai')` (on/hidden/locked) treatment
  as the other standalone paid SKUs.
- `aivision.*` i18n namespace (9 keys) added across all 16 locales.

## [0.2.95] — 2026-08-29

> Released: `core-v0.2.77`, modules `audit-export v1.0.0` (new) and `sso v1.0.0`
> (new). Both new modules' composer floors are `^0.2.77` — they consume
> `ModuleRegistry::requireServer()`, `Claims::$allowAuditExport`/
> `$auditRetentionDays`, and `StorageMetadataHandler::readAuditArchive()`/
> `purgeAuditBefore()`, all first shipped in that core tag.

### Added — Enterprise Compliance Bundle: audit export + SSO bridge

Fills the last two gaps in the Enterprise compliance story (virus scan + C2PA
provenance already shipped): audit log retention/export, and a login screen
for the standalone UI.

- **Free/core fix**: `StorageMetadataHandler::audit()`'s 5MB/5000-line
  rotation used to destructively drop old entries; it now archives the
  dropped tail to `_fluxfiles/audit/archive/audit-<ts>-<hex>.jsonl` under the
  same lock before truncating — no module required, ships for every install.
  New `readAuditArchive()`/`purgeAuditBefore()` storage primitives and
  `AuditLogStorage::exportAll()` (merges live + archived, tenant-scoped,
  capped).
- **New paid module `audit-export`**: `GET /api/fm/audit/export` streams the
  full audit history as a file download, NDJSON or CSV (CSV rows are
  formula/DDE-injection guarded — a leading `=`/`+`/`-`/`@`/tab/CR gets
  quote-prefixed). `POST /api/fm/audit/purge` deletes entries older than a
  cutoff. Purge is **admin-only** (requires an unscoped token, since
  `audit.jsonl` is per-disk, not per-tenant) and separately checks
  `hasDisk()`, since `pathPrefix` and `allowedDisks` are independent claims.
  New `allow_audit_export`/`audit_retention_days` claims.
- **New paid module `sso`**: an OIDC login bridge for the standalone
  `/public` UI, for deployments with no host app minting tokens via
  `fluxfiles_token()`. Three pre-auth routes — `/sso/login`, `/sso/callback`,
  `/sso/exchange` — gated by a new `ModuleRegistry::requireServer()`
  (installed + licensed only; there's no `Claims` yet for the usual
  per-token check, so the third gate is the server env flag
  `FLUXFILES_SSO_ENABLED`). Group-to-claims mapping via
  `FLUXFILES_SSO_CLAIMS_MAP` (dot-path group claim, first match wins,
  fail-closed `403 sso_no_mapping`). The real JWT is only ever handed off
  through a URL **fragment** (`#boot=<one-time token>`, 60s TTL), traded for
  the real token over a `POST` body — never a query string, never logged.
  Per-client-IP rate limiting on all three routes
  (`FLUXFILES_SSO_{LOGIN,CALLBACK,EXCHANGE}_LIMIT`).
- Hardening from review: closed a WHATWG backslash-normalization
  open-redirect bypass in the login flow, stopped a 500 response from
  leaking the missing env var's name to the client, caught malformed-JWKS
  parses instead of leaking an uncaught exception with a 200 status, made
  `purgeAuditBefore()` fail loudly instead of silently swallowing errors on
  a destructive admin-only operation, and locked the OIDC discovery/JWKS
  disk cache to directories the process actually owns (closes a local
  cache-poisoning path when `FLUXFILES_STORAGE_PATH` is unset).
- New claims + env vars documented in `docs/reference/CONFIG.md`; new routes in
  `docs/guides/API.md` and `.claude/api-map.md`.

## [0.2.94b] — 2026-08-28

> Released: `core-v0.2.77` — same core tag as `0.2.94`/`0.2.95` above.

### Added — Intake: notify-on-receipt webhook

`PublicLinks.php` now fires a `intake_received` event through the existing
Webhooks module whenever a visitor uploads through an intake portal link, so
an operator with `allow_webhooks` configured hears about a submission without
polling the intake list. Config is baked into the intake record at create
time (not the portal JWT, which is visitor-facing), matching the pattern
`docs/design/INTAKE-NOTIFY-ON-RECEIPT-DESIGN.md` lays out; dispatch is
post-response, same at-most-once semantics as every other webhook event. New
self-booting e2e coverage in `tests/e2e/test-intake-notify-http.php`. No new
claims — reuses `allow_webhooks`/`webhook_url`/`webhook_events`/
`webhook_secret`.

## [0.2.94] — 2026-08-28

> Released: `core-v0.2.77` — the same core tag as `0.2.95` above (both are
> core-side changes stacked on `core-v0.2.76`, released together). No paid-
> module version bump: `versioning`'s server side is untouched, only its UI
> wrapper.

### Added — Versioning operator UI

`VersioningModule` and its `/api/fm/versions*` routes were fully implemented
server-side but had no client, mirroring the gap already closed for
Share/Intake.

- fm.js/index.html: a Version History modal (open/close/load/restore), a
  detail-panel button, and context-menu + action-sheet entries, folded into
  the existing toolbar Pro-lock pill via the same three-state `proGate`
  (on/hidden/locked) treatment as the other standalone paid SKUs.
- `versions.*` i18n namespace added across all 16 locales.
- **Fixed alongside**: Laravel and WordPress forwarded
  `allow_versioning`/`versioning_max`/`versioning_max_mb` unconditionally,
  but `/api/fm/versions*` isn't proxied by either adapter — the same class of
  bug already fixed for `allow_share`/`allow_intake`.
  Laravel now mode-gates the claim behind `standalone` mode; WordPress drops
  it entirely.

## [0.2.93] — 2026-08-27

> Released: `core-v0.2.76`, module `intake v1.2.0`. Intake's composer floor bumped to
> `^0.2.76` (the new `/api/fm/intake/analytics` route calls `IntakeModule::analytics()`
> directly).

### Added — Intake branding + per-event analytics

Deepens Intake (the inbound twin of Share, and the other named hero SKU) to match
what Share got in `0.2.92`, closing the gap between the two paid heroes:

- **Branding**: new `intake_brand_name`/`intake_brand_logo_url`/`intake_brand_color`/
  `intake_brand_link_url` claims, sanitized via a `sanitizeBrandFields()` helper now
  shared with Share (`sanitizeShareBrand()` refactored to call it). Baked into the
  portal record at `createPortal()` time; rendered on the public `intake.html`
  landing page the same way `share.html` renders Share's branding.
- **Analytics**: new opt-in `intake_analytics` claim (default `false`) logs a
  per-event JSONL record (`_fluxfiles/intake-events/<jti>.jsonl`) for every
  `received` and `rejected` upload attempt, the latter carrying a `reason`
  (password/cap/ext/size/quota/virus) and both carrying the file's `name`. New
  `GET /api/fm/intake/analytics` endpoint (`disk`, `jti`, `limit`, `offset`,
  `event` params), `owner_only`-gated like the portal itself. The `rejected`
  aggregate counter on `intakes.json` is unconditional (mirrors Share's
  `unlock_fails`); only the per-event log is gated by the claim.
- **Fixed alongside**: `revokePortal()`'s tombstone now retains `owner` (was
  missing — `owner_only` couldn't be checked on a revoked portal); `cleanLabel()`
  gained a configurable max-length param instead of a hardcoded 120.
- New `packages/core/tests/e2e/test-intake-http.php` self-booting HTTP e2e suite
  (Intake previously had no e2e coverage at this level, unlike Share).

New claims documented in `docs/reference/CONFIG.md`. See `docs/design/INTAKE-BRANDING-ANALYTICS-DESIGN.md`
for the full design.

## [0.2.92] — 2026-08-26

> Released: `core-v0.2.75`, module `share v1.2.0`. No composer floor changes beyond
> `share`'s own bump to `^0.2.75` (consumes the new `Claims::$shareAnalytics`).

### Added — Share per-event analytics

Deepens Share (the flagship paid SKU) beyond its existing aggregate `views`/
`downloads`/`unlock_fails` counters: a new opt-in `share_analytics` claim (default
`false`, kept separate from `allow_share` since it persists visitor IP/user-agent —
a privacy/compliance footprint the plain counters don't have) logs a per-event JSONL
record (`_fluxfiles/share-events/<jti>.jsonl`) for every `view`/`download`/
`unlock_fail` on a share. New `GET /api/fm/share/analytics` endpoint (`disk`, `jti`,
`limit`, `offset`, `event` params), `owner_only`-gated; the revoke tombstone now
retains `owner` so this still works on a revoked share. Rotates at 1MB / keeps the
last 2000 lines per share; the per-share event file is deleted when its tombstone is
pruned. Zero new i18n strings — reuses existing `share_revoked`/`perm_denied` error
codes. See `docs/design/SHARE-ANALYTICS-DESIGN.md` for the full design.

## [0.2.91] — 2026-08-26

> Released: modules `share v1.1.0`, `intake v1.1.0`, `versioning v1.1.0`, `webhooks v1.1.0`,
> `ai v1.1.0`, `ocr v1.1.0`, `virus v1.1.0`, `backup v1.1.0`, `c2pa v1.1.0`. No core tag —
> these are private-repo module releases only; each module's composer floor was bumped to
> `^0.2.74` where it consumes a core API from that tag (`writeScopedFile`,
> `writeScopedStream`, `assertCanReadTree`, `setVersionPurger`, `SsrfGuard::assertConnectedIpSafe`).

### Fixed — security/reliability pass across all 9 paid modules

Each of the 9 private paid modules had uncommitted fixes sitting alongside pending
docs-only commits; batched into one `v1.1.0` per module rather than shipping the docs
alone and leaving these unreleased:

- **share**: `_fluxfiles/shares.json` writes now run under a per-tenant `flock()`
  (create/download/revoke), closing a lost-update race on concurrent hits; the
  password-wrong case now returns `share_password_wrong` instead of reusing
  `share_password` (the "nothing submitted" code).
- **intake**: same `flock()` treatment for `intakes.json`; `receiveUpload()` reserves a
  slot atomically before the upload runs and releases it again on failure, so two
  concurrent uploads near a portal's cap can't both land and a rejected file doesn't
  permanently burn a reservation; `intake_password`/`intake_password_wrong` split;
  `allow_virus_scan` now forwarded into the portal's own token so anonymous uploads get
  the same fail-closed scan as authenticated ones.
- **versioning**: the manifest read-modify-write (`keep()`, new `purge()`) is now
  locked per version directory; `restore()` writes through `writeScopedFile()` so a
  restored version re-runs the same ext/filename checks and virus scan as any other
  write; new `purge()` erases a file's version history on permanent delete, wired via
  `setVersionPurger()`, so `/delete` being "permanent" can't be undone by restoring an
  older version.
- **webhooks**: added a DNS-rebinding SSRF backstop — `SsrfGuard::assertConnectedIpSafe()`
  re-checks the IP curl actually connected to after `curl_exec`, even on a failed
  request, so a rebind that connects to an internal host can't leak its IP back to the
  caller through the raw `curl_error()` text.
- **ai**: AI-generated result bytes now write through `writeScopedFile()` instead of a
  raw Flysystem write, picking up the same scoping/metadata enforcement as any other
  write.
- **ocr**: enforces a size cap (`max_upload_mb`, fallback 25MB) before reading a file
  into memory, and a wall-clock timeout around the `tesseract` subprocess (SIGKILL +
  `ocr_timeout` on expiry); the `-l` language arg is now whitelist-sanitized in an
  extracted, unit-tested function.
- **virus**: `scanWithClam()` is now bounded by `FLUXFILES_CLAMSCAN_TIMEOUT` (default
  60s) — an unresponsive `clamd` is SIGTERM'd then SIGKILL'd and the write refused
  (`virus_timeout`, fail-closed) instead of hanging the request forever.
- **backup**: `run()` walks raw Flysystem, so `owner_only` was never actually enforced —
  added an explicit `assertCanReadTree()` check before any copying starts; copies now
  route through `writeScopedStream()` so synced bytes get ext/filename/virus-scan
  checks; the per-run file cap now only counts files actually copied (skips are free),
  so a subtree bigger than the cap converges over repeated scheduler runs instead of
  hitting the same cutoff every time.
- **c2pa**: `verify()`/`sign()` subprocess calls are now bounded by a 30s timeout
  (SIGKILL + `c2pa_timeout`); `sign()` no longer returns `c2patool`'s raw stderr to the
  caller (it could echo back server file-layout paths) — logged server-side instead;
  signed output now writes through `writeScopedFile()`.

No new claims and no `docs/reference/CONFIG.md` changes — every fix uses claims/core APIs that
already existed as of `core-v0.2.74`.

## [0.2.90] — 2026-08-26

> Released: core `core-v0.2.74`. No adapter floor bump — everything in this entry is
> standalone-core (`public/share.html`, `Claims.php`, `lang/*.json`); no adapter touches
> any of it.

### Added — Branded Share (logo/name/color/link on the public landing page)

`ShareModule::card()` and the password-gated `shareInfo()` stub have hardcoded
`'brand' => null` since Share shipped — a deliberate seam the landing page's own copy
("Branded Share" / "your logo, your domain") already sold against, unbuilt. Four new
claims fill it: `share_brand_name` (≤80 chars), `share_brand_logo_url` (http/s only),
`share_brand_color` (strict `#rgb`/`#rrggbb`), `share_brand_link_url` (http/s only) —
sanitized in one `Claims::sanitizeShareBrand()`, the same flat-claim-family shape as
`sanitizeWatermark()`. All four blank ⇒ `null`, so there's no separate enable flag.

**Baked in at create time**, like `share_url_ttl`/`share_preview`: a public share link
carries no JWT, so `ShareModule::createShare()` reads `$claims->shareBrand` once and
writes it into the record. Changing an operator's brand claims only affects shares
created afterward — existing shares keep whatever branding they were created with,
same trade-off `url_ttl`/`preview` already accept.

Rendering follows the same URL-scheme discipline as the existing `preview_url` case:
`logo_url`/`link_url` are parsed with `new URL()` and only `http:`/`https:` protocols
ever reach `img.src`/`a.href`; `color` is re-validated against the strict hex regex
before it's written to `--accent` via `style.setProperty` — never string-interpolated
into a `<style>` block. Shows on both the normal card and the password-lock screen
(a recipient sees the operator's brand before entering the password).

Tests: 5 new cases in `tests/browser/share-landing.spec.ts` (brand-null no-op, full
render incl. `target=_blank rel=noopener noreferrer`, lock-screen rendering pre-unlock,
hostile `javascript:`/`data:`/`vbscript:` schemes on both URL fields, invalid-color
values left at the CSS default) plus the existing free-core `brand === null` regression
coverage.

### Fixed — the public download button dead-ended on a raw JSON error page

The download route is stateful — every hit counts against `max_downloads`, and on
S3/R2 a successful hit's response *is* a cross-origin 302 to a presigned URL — so it
can only ever be triggered by a real navigation, not a `fetch` (a separate "check"
request would burn a second download for one click, and following the S3 redirect
needs CORS the bucket may not grant). `share.html` was doing exactly that:
`location.href = url`, which meant any server error — link exhausted, grant expired —
navigated the whole tab away to a bare `{"error":...}` body with no way back.

Downloads now go through a hidden iframe: our own error responses are same-origin JSON
and land in the iframe's readable `contentDocument`; real bytes or a followed
cross-origin redirect either don't render into the frame or throw on access, and either
is treated as success (the browser's own download UI takes over). `share_grant_invalid`
re-locks the card and clears the stale grant instead of erroring; `share_exhausted`
disables the button in place; a `grant_expires` (600s TTL) that's already lapsed is
caught client-side on click, before a round-trip that was always going to fail. A `0`
`remaining` on page load — someone else took the last download between their view and
yours — now renders "No downloads remaining" up front instead of a doomed button.

### Fixed — two missing i18n keys (`doctor.lifecycle_snippet`, `check.lifecycle`)

Added across all 16 locales.

## [0.2.89] — 2026-08-06

> Released: core `core-v0.2.73`. The Laravel and WordPress adapters gained a
> pass-through argument but **no floor bump** — see below for why none is needed.

### Fixed — `FLUXFILES_AI_PROVIDER=gemini` was documented and rejected

`AiTagger` dispatched on a two-arm `switch`: `claude`/`anthropic` and `openai`.
Anything else fell through to `400 Unsupported AI provider`. The repository's own
`.env` had `FLUXFILES_AI_PROVIDER=gemini` with `FLUXFILES_AI_AUTO_TAG=true`, so every
image upload on that install threw on the auto-tag step. Nothing in the config surface
said `gemini` was unsupported — the `.env.example` comment read "'claude' or 'openai'",
which is a hint, not a constraint, and the failure only surfaced at upload time.

The switch is now a provider table. Three wire protocols already covered the field —
Anthropic Messages, Google `generateContent`, and OpenAI chat-completions, which most
of the industry has cloned — so adding providers is a table row, not a code path:

| name | protocol | default model |
|---|---|---|
| `claude`, `anthropic` | Anthropic Messages | `claude-sonnet-4-20250514` |
| `gemini`, `google` | Google generateContent | `gemini-flash-latest` |
| `openai` | OpenAI chat-completions | `gpt-4o` |
| `openrouter`, `groq`, `mistral`, `xai`, `grok`, `ollama` | OpenAI-compatible | per-gateway |
| `compatible` | OpenAI-compatible | BYO (`_BASE_URL` + `_MODEL`) |

Provider names are trimmed and lowercased, so a pasted `  Gemini ` resolves.

### Fixed — the pinned Gemini model 404s for new API keys

A live call against a fresh key returned `models/gemini-2.5-flash is no longer
available to new users`. Google retires point releases for new keys while keeping them
alive for existing ones, so a pinned version doesn't fail at release time — it fails
later, for new installs only, and looks like a credentials problem. The default is the
`-latest` alias, which Google keeps pointed at a live model.

### Added — `FLUXFILES_AI_BASE_URL`

Points the OpenAI-compatible path at a self-hosted or corporate endpoint (Ollama,
LiteLLM, vLLM, a gateway). Required for `compatible`, optional elsewhere; `analyze()`
now returns `400` naming the missing setting instead of firing a request at an empty
base URL. A keyless local endpoint sends no `Authorization` header at all, because
`Authorization: Bearer ` is a 401 waiting to happen.

**No adapter floor bump.** The adapters pass the base URL as a 4th constructor
argument, and PHP silently drops extra arguments to a userland function — against a
core older than the argument, the call still works and the override is simply ignored.
The constraint stays honest without a coordinated release.

## [0.2.88] — 2026-08-05

> Released: core `core-v0.2.72`. The WordPress plugin picks this up through its bundled
> core, so no adapter tag is needed — but a **plugin rebuild is required**, because the
> bundle is assembled by a script rather than resolved by Composer.

### Fixed — the module autoloader never reached WordPress or Laravel

`0.2.86` fixed "an installed paid module was never actually loaded" for exactly the
platforms that were easiest to test, and shipped it as if it were general. The
registration went into `packages/core/autoload.php` — a file only the **standalone**
entrypoints require (`api/index.php`, `embed.php`, `bin/fluxfiles`). Anything consuming
core as a library goes through Composer's `vendor/autoload.php` and never touches it.
That is both PHP adapters.

Measured against one module installed exactly where `ACTIVATE.md` says to put it:

| entrypoint | `class_exists(ShareModule)` before |
|---|---|
| `vendor/autoload.php` — WordPress, Laravel | `false` |
| `packages/core/autoload.php` — standalone | `true` |

So the release immediately before this one, `wordpress 0.2.43`, was hollow in practice.
It opened the REST routes and stopped stripping `allow_share`/`allow_intake`, but the
gate's first layer is `class_exists()`, and that still answered false — a WordPress
customer could buy Pro, enter a valid key, unpack the zip correctly, and get
`501 module_not_installed` from the WordPress channel.

The registration now lives in its own file, `packages/core/modules-autoload.php`,
reached two ways: core's `composer.json` lists it in `autoload.files` (so every library
consumer gets it), and `autoload.php` requires it (so the standalone path is unchanged).
A static guard plus `require_once` keeps that to a single `spl_autoload_register` when
both happen in one process — otherwise every free-core miss would cost two filesystem
probes instead of one.

`scripts/build-wordpress.sh` copies the new file into the plugin bundle. That script
assembles the plugin file by file instead of resolving it, so a new root-level runtime
file is exactly the kind of thing it silently omits — and omitting this one puts the
plugin back to `501` for everything paid. Verified on a real built bundle, loaded the
way `fluxfiles.php` loads it.

### The test that should have existed the first time

`tests/integration/test-module-autoload.php` asserts **both** entrypoints separately, in
child processes — an autoloader is process-global, so checking twice in one process
passes for the wrong reason. It also pins the things whose loss is silent: the
`autoload.files` key, the bundle script's copy, single registration, an absent module
still resolving to nothing (or free core would stop answering `501`), and the
`^[a-z0-9]+$` module-name guard that stops a crafted class name walking the filesystem.

Confirmed by reverting the fix: three of its seven cases fail, including the WordPress
one. A test that cannot fail is not a guard.

---

## [0.2.87] — 2026-08-05

> Released: core `core-v0.2.71`. Adapters unchanged (this is inside the iframe).

### Fixed — the links table's Link column had no header of its own

Both tables in the Links panel labelled their URL column with `links.link_hidden`, a
string written to explain that a token is shown once and not stored. As a column
header it read as a sentence where a noun belonged. The column now uses its own
`links.col_link` key ("Link"), added across all 16 locales; `link_hidden` keeps its
original job in the reveal modal.

### Added — a runbook for the steps that are infrastructure, not code

`docs/guides/OPERATIONS.md` is the seller-side counterpart to `ACTIVATE.md`: rotate leaked
tokens, host the module artifacts, deploy the update and licence servers, point Polar's
webhook at it, create the production products, switch the landing over. Order matters —
each step depends on the one before — and the known limits are written down (the
one-hour `/claim` window, no early revoke on cancellation, module floors checked by
hand) so they are not discovered during a first sale.

`polar-setup.php` now reads its token from the repo-root `.env`, so it never has to be
typed on a command line or land in shell history. It picks the variable matching the
environment, which is what stops a sandbox token from reaching production.

*(The runbook and licence server ship in the repository, not in a released package —
this release is the core change above.)*

---

## [0.2.86] — 2026-08-05

> Released: core `core-v0.2.70`. Adapters unchanged.

### Fixed — an installed paid module was never actually loaded

Writing the activation guide turned up something worse than a missing page: the
documented install path did not work. `fluxfiles update share` verifies a signed
manifest, checks the zip's sha256 and unpacks into `vendor/fluxfiles/share/` — and
then nothing loaded it. Composer only autoloads what is declared in `composer.json`,
and a private package dropped into `vendor/` is not, so `class_exists()` stayed false
and the gate answered `501 module_not_installed`. A customer could pay, install
correctly, and be told the module was not installed, with nothing to suggest why.

`packages/core/autoload.php` now registers a lazy autoloader for `FluxFiles\<Module>\`
that resolves against the layouts a real install produces. It only touches the
filesystem when such a class is requested — which happens only when a paid gate runs —
so free core pays one `is_file()` miss.

A monorepo sibling (`packages/share` next to `packages/core`) is deliberately **not**
searched. It exists only in this repository, and treating it as installed would make
the free-core path untestable on the one machine that has the private packages: every
"module absent → 501" test would see the module. The suites that want a module loaded
require its source explicitly, which is the honest way to say "this run has it".

### Added — `docs/guides/ACTIVATE.md`

What to do with a licence key, per platform. It leads with the wrong first step almost
everyone takes — `composer require fluxfiles/share`, which fails because the package is
private — and covers WordPress separately, since a shared-hosting site has no shell to
run the installer from and no way to set an environment variable.

It also maps the three gates to what each error means: `501` is the code missing, `402`
is the licence, `403` is the token. They are separate checks on purpose, and the error
says which one to fix.

Every command, module id and error code in it was checked against the source rather
than written from memory.

## [0.2.85] — 2026-08-05

> Released: core `core-v0.2.69`, wordpress `0.2.43`. Laravel unchanged — it still does
> not proxy these routes, and its route-parity list still says so.

### Added — Share and Intake work on WordPress

WordPress is a primary channel for the file-portal story.
Neither product worked there: the REST proxy exposed none of the endpoints and the
plugin explicitly stripped `allow_share`/`allow_intake` from every token. A customer
could buy Pro, and now enter their licence key, and still have nothing to click.

**The recipient pages already existed.** `share.html` and `intake.html` have shipped
inside the plugin bundle all along — complete, tested and translated — and were simply
unreachable, because they resolved the API from the site root (`/api/fm/…`) where
WordPress answers under `/wp-json/`. They now read `window.__FM_API_BASE__`, defaulting
to the old value so standalone is untouched, and `public-link.php` serves them with the
REST base injected.

**The public routes call core, not a copy.** The five recipient endpoints
(`share/info|unlock|file`, `intake/info|upload`) delegate to the same handlers
standalone uses, moved into `api/PublicLinks.php` so they can be included without
running index.php's auth and routing as a side effect. Reimplementing them was the
alternative and was rejected: ~400 lines of traversal guards, MIME-by-extension (never
sniffed), the two-bucket password brute-force limiter, presigned-redirect versus
streamed bytes, and the download counter — a second copy is how a hole appears on one
platform only.

Those five routes are registered `permission_callback => '__return_true'`, which is
correct and load-bearing: a recipient has no WordPress account and no JWT, and the share
token in the query string is the whole gate. A test asserts it, because "tightening"
them to `checkAuth` would 401 every share link for exactly the people it is for.

The handlers are passed WordPress's own DiskManager. Core resolves the local disk to
`api/../storage/uploads` while WordPress keeps uploads under `wp-content`, so the
default would have resolved every share against a directory holding none of the files.

`share_base_url` / `intake_base_url` now default to this site's own page rather than
being left empty — empty makes the module fall back to the request origin plus
`/public/share.html`, a path a WordPress site does not serve.

One earlier test asserted the exact opposite (that the claims are always stripped). It
was right when the endpoints did not exist and is now rewritten, with the reasoning kept
so the reversal is not mistaken for drift.

## [0.2.84] — 2026-08-05

> Released: wordpress `0.2.42`. Core and the other adapters unchanged.

### Fixed — a WordPress customer could not activate or update what they bought

Two gaps that only existed on WordPress, and only mattered to people who had paid.

**There was nowhere to put a licence key.** The core reads `FLUXFILES_LICENSE_KEY` from
the environment, which is fine for Docker or Laravel and useless on the shared hosting
most WordPress sites run on — there is no shell to export it from. The plugin had
fourteen settings and none of them was the licence. Dropping Freemius (see `[0.2.83]`)
removed the last path that would have worked, so Pro was unactivatable on WordPress.

The plugin now stores the key as an option, preferring it over the environment and
falling back to it so existing env-based installs keep working. Every paid-module gate
goes through `FluxFilesPlugin::license()` instead of `LicenseManager::fromEnv()` —
otherwise a customer who pasted a perfectly good key would still be told they had none.
The settings screen reports the verified edition, status and expiry back, because a key
field that swallows input and says nothing is indistinguishable from a broken one, and
it says plainly when a key was *not* accepted rather than showing a reassuring edition
name the customer does not have. The key is stored verbatim: a signed token is long and
punctuation-heavy, and `sanitize_text_field` would quietly corrupt a valid one.

**There was no update mechanism at all.** The plugin ships as a zip rather than through
wordpress.org, so a site had no way to learn a new version existed — including a
security release. Laravel and standalone have had `fluxfiles update` all along;
WordPress had nothing.

`FluxFilesUpdater` now checks the FluxFiles update server and hands wp-admin an update
the normal way. The manifest is **signed** and verified with the same `UpdateClient` and
embedded release key the CLI uses, and it must name this artifact — a validly signed
manifest for a different module would otherwise install the wrong zip. WordPress
downloads the package itself and so never re-checks the manifest's sha256, which makes
the signature on the URL the protection that actually matters. Results are cached
(including failures) because this runs on every admin page load. With no endpoint
configured it registers no hooks at all: a self-hosted install that never phones anywhere
is a supported setup, not an error to nag about.

The plugin header also gains `Update URI:`. Without it, anyone publishing a plugin under
this slug on wordpress.org would have their updates served to our users.

Tests: eight more in `test-wp-smoke.php` (33 total), including a behavioural check that
an update is offered only when genuinely newer — the same version is not offered (an
update notice that reinstalls the current build is an infinite nag), an older one is
never offered (a rolled-back server must not downgrade a site), and a cached failure
offers nothing rather than crashing.

## [0.2.83] — 2026-08-04

> Released: core `core-v0.2.68`. Adapters unchanged (this is inside the iframe — no
> `postMessage` command is added, and the React/Vue/SDK/editor wrappers are untouched).

### Added — the operator UI for Share links and Upload portals

Pro (`share` + `intake`) was fully implemented server-side and had **no client**. An
operator who bought it, installed both packages and opened `/public/` got a file
manager with no button — the only way in was hand-writing `POST /api/fm/share` against
a self-minted JWT. That is a delivery defect on an already-sold SKU, not a new feature.

**The UI is free/core.** All minting, enforcement, counters, tombstones and licensing
stay in the paid packages; a gitignored package cannot inject markup, JS, CSS or locale
keys into a zero-build Alpine bundle, so putting the client in the module would mean
inventing an asset-injection system for one consumer. Without the module every button
gets a `501` and the panel is an empty shell — core supplies only the chrome.

- **Detail panel**: *Share link* on a file (needs `read`), *Upload portal* on a folder
  (needs `write`). **Toolbar**: a Links panel listing both, per disk, with Revoke.
- **Create modal** — one shell, two configurations. Label, expiry and password are
  shared; the field sets are not (`max_downloads` vs `max_files`/`max_mb`/`allowed_ext`),
  and neither are the TTL bounds. Submit is disabled in flight, because a double click
  would mint two live links and a duplicate is revocable-only.
- **One-shot reveal.** The token is returned once and never stored, so the modal shows
  the URL in a read-only field with Copy and a non-dismissible warning; closing before a
  copy asks first. The raw token is never rendered, and `FM_EVENT` carries
  `{jti, expires, has_password}` — no token, no url. A host that wants the link asks the
  API itself.

### The three-state gate (the part most likely to regress)

`proGate()` discriminates by **licence**, not only by claim:

- **on** — claim on → the full panel; the server still enforces.
- **hidden** — claim off but this server *is* licensed for the module. The operator
  deliberately withheld the feature from this tenant, and advertising it inside their
  product would sell against them.
- **locked** — claim off **and** the server is unlicensed **and** we are not framed
  (top-level `/public/`, i.e. the Docker evaluation) **and** `pro_hints` is on → a small
  Pro affordance that issues no API calls.

This departs from the optimize precedent (claim-gated, invisible when off) on
purpose: that is a capability toggle whose absence is meant to be invisible, whereas
Share/Intake *is* the SKU and an unlicensed server has no paying operator to embarrass.
The departure is bounded to the unlicensed, unframed case. The order short-circuits, so
the only context paying an extra `GET /api/fm/license` is that evaluation case.

### Also

- **New claim `pro_hints`** (bool, default true) — the hard off switch for the locked
  affordance, for operators shipping free core in production. UI-only.
- **`has_password` on both list responses.** `listShares`/`listPortals` stripped
  `password_hash` but published nothing in its place, so the lock glyph could never
  render. The flag replaces the hash; the hash still never leaves the server.
- **`loadLicense()` no longer pins a failure as an answer.** It now memoizes only a
  definitive response and shares one in-flight promise. Previously a transient error was
  cached as `edition: free` for the session — harmless while nothing fetched the licence
  before the dashboard opened, and a real "your Pro server says Free" bug now that the
  gate can fetch it during the first render.
- i18n: 52 keys × 16 locales, split so that no noun-bearing string is shared between the
  two features — in ru/tr/ar/de "share link" and "upload portal" decline differently, so
  one template with a `{noun}` parameter would mistranslate in 16 locales at once.
- Errors: `module_not_installed` / `license_required` / `license_expired` render inline
  in the modal body as a terminal state with a docs link, not as a transient toast — a
  501 is not retryable. The panel does not fall back to the locked state: the claim is
  on, so the install is broken and saying so is the useful message.

Tests: `tests/browser/share-intake-ui.spec.ts` (9) — every gating state including
*licensed-but-withheld* and *framed*, the real 501 against a stock `php -S` with no
private packages, the one-shot copy/confirm flow, a hostile `javascript:` url rendered
as text only, and list + revoke. `usage.spec.ts` now installs its route mocks before
the app loads, because the gate may fetch the licence during the first render.

## [0.2.82] — 2026-08-04

> Released: react `0.2.9`, vue `0.2.8`, sdk `0.2.7`. Core unchanged (the emitting side
> shipped with the modal anti-flash work; this is the host-side half).

### Fixed — the modal chrome stayed light after a runtime dark-mode toggle

The modal chrome (React/Vue/SDK) lives in the **host** origin and cannot read the
cross-origin iframe's resolved theme, so toggling dark mode inside the embedded UI
only darkened the iframe — the surrounding window and header stayed light. The
existing fix covered *boot* (resolve from `localStorage`/OS before first paint, see
`[0.2.60]`); it did not cover the theme changing while the modal was open.

- The iframe now emits **`FM_THEME`** from `_updateThemeClass()` whenever the theme
  changes — toggle, host config, or an OS change while in `auto` — carrying the
  **resolved** theme (`'dark'`/`'light'`, never `'auto'`), because the host has no way
  to resolve `auto` on the iframe's behalf.
- The SDK routes it and recolors its own modal chrome; it is a no-op when embedded in
  a host `container` (there is no chrome to recolor).
- React/Vue expose it as **`onThemeChange`** and make the chrome's `dark`-ness
  stateful, so it tracks runtime changes on top of the boot-time resolution.
- Additive message — the `postMessage` protocol stays backward compatible, so an older
  host paired with a newer iframe simply ignores it.

## [0.2.81] — 2026-08-04

> Released: core `core-v0.2.67`; wordpress `0.2.41`, laravel `0.2.36` (both adapters
> gained the scanner wiring and now declare a `^0.2.67` core floor — the floor guard
> skips with a warning until `core-v0.2.67` is tagged, then enforces it).
> node/react/vue/sdk unchanged.

### Fixed — the Virus module was registered but never called

`ModuleRegistry::$map` has listed `virus => VirusScanModule` since the module gate
existed, and `allow_virus_scan` has been a parsed claim and an `enterprise` preset
default the whole time — but **nothing in core ever called it**. `scanBytes()` and
`uploadHook()` had no call site anywhere, and core had no upload-hook registry for
`uploadHook()` to be picked up by. A customer could buy the module, install it, mint a
token with the claim, and every file would be stored unscanned with no error. It was
the only one of the nine paid modules with no call site.

- **Wired into every write path where the server actually holds the bytes:**
  `upload()` (which also covers `/api/fm/import-url`, sharing the same pipeline),
  `putContent()` (the code editor — a webshell pasted into an existing `.php` is
  exactly what ClamAV catches), and **each entry of `extractZip()`**, scanned before
  it is written. Infected → `422 virus_detected` and nothing is stored.
- **Fail-closed, deliberately.** With the claim on, anything that stops a scan from
  happening — module not installed (`501`), licence missing/expired (`402`), token
  refused (`403`), engine unreachable (`502`) — refuses the write. Swallowing those
  would store an unscanned file while the operator believes scanning is on, which is
  the one failure mode a scanner must not have. A malformed verdict counts as not
  clean. The module gate resolves **lazily inside the callback**, so a tenant with the
  claim can still list and read; only writes that needed a scan fail.
- **The chunk-upload side door is closed.** S3 multipart sends bytes browser→S3 on
  presigned URLs; they never reach the server and cannot be scanned. `/api/fm/chunk/*`
  now returns `409 virus_unscannable` while the claim is on, rather than remaining the
  documented way around the scanner.
- **The adapters were the same hole.** The Laravel controller and the WordPress REST
  proxy build their own `FileManager` and handle `/upload` themselves, so a token that
  was scanned in standalone was silently unscanned through either adapter. Both now
  wire the scanner with the identical lazy gate.
- **A blocked file is audited** (`virus_blocked`). The audit log only records
  successful writes, so without this the one security event a scanner exists to
  produce would be the only thing it never recorded.
- **The module now scans by path, not by bytes.** `scanPath()` is the primary entry
  point: an upload is already a temp file, so a scan no longer loads a whole
  (possibly multi-GB) file into memory, and ClamAV reads the caller's temp directly
  instead of a copy. `scanBytes()` remains for in-memory content and delegates to it.
  VirusTotal hashes the file with `hash_file` — still SHA-256 lookup only, bytes never
  leave the server.
- i18n: `virus_detected`, `virus_unavailable`, `virus_failed`, `virus_unscannable` and
  the `virus_blocked` audit label across all 16 locales.

Tests: `tests/integration/test-virus-scan.php` (13 — the FileManager seam through
injected scanners: clean, infected, throwing, malformed verdict, and that nothing is
written or indexed in each refusal) and `tests/e2e/test-virus-http.php` (6 — the
wiring decision through the real router: fail-closed 501, lazy gate, chunk refusal).

## [0.2.80] — 2026-07-30

> Released: core `core-v0.2.66`; wordpress `0.2.40` (bundled core only — no plugin
> source change; the plugin version is the only version a WordPress user can see, and a
> data-loss fix needs to be tellable apart). Laravel/node unchanged.

### Fixed — silent data loss on directory operations

Reported as "renaming a folder on the Laravel adapter makes it vanish until reload". It
was neither Laravel-specific nor a display bug: **directories containing no files were
destroyed**, and the same flaw turned out to run through three operations.

- **Folder rename destroyed empty directories.** `rename()` moved only `isFile()`
  entries, so the destination only ever came into existence as a side effect of moving a
  file into it. A folder with no files anywhere had nothing moved, the destination was
  never created, and `deleteDirectory()` then removed the original — taking any
  subdirectories with it. The folder index was left holding an entry for a directory that
  no longer existed, which is what looked like "it comes back after a reload": the listing
  reads the filesystem (gone) while the tree and search read the index (a phantom).
- **Folder move was broken on object stores.** The mirror image: `move()` called
  `$fs->move()` straight on the directory, which is a `rename()` syscall on local/SFTP
  (correct, atomic) but `CopyObject` on one exact key for S3/R2 — where a directory prefix
  is not an object — so folder move threw a raw 500. Both now share one
  `moveDirectoryTree()` that dispatches on the driver, creates every directory before
  moving files, and deletes the source only once the destination is confirmed to exist.
- **Trash destroyed empty subdirectories.** `trashDirectory()` recorded only files, so
  restore rebuilt only the directories implied by file paths. The manifest now carries
  `dirs[]`; manifests written before this restore exactly as they did before. This one
  mattered most — the UI sends everything to trash, so users reasonably expect it to be
  undoable.

### Added

- `400 move_into_self` — moving a folder into its own subtree was guarded only in the
  browser. On local the rename syscall happened to fail; with the new walk it would have
  written the destination inside the source and then deleted the source, so a client-side
  check became server-side data loss on object stores. Now refused server-side.
- `400 copy_dir_unsupported` instead of a raw `UnableToCopyFile` when copying a folder.
  Recursive folder copy is still not implemented — it now fails cleanly rather than 500ing.

### Notes

Existing phantom folder-index entries are **not** repaired; the fix stops new ones. They
surface only as a folder-search hit that 404s when clicked, since `list()` does not read
the index.

## [0.2.79] — 2026-07-30

> Released: core `core-v0.2.65`; node `0.1.26`, laravel `0.2.35`, wordpress `0.2.39`.

### Security

- **Intake portals leaked between users of the same tenant under `owner_only`.**
  `IntakeModule` never recorded an `owner` and `listPortals` never filtered on one, so a
  token scoped with `owner_only` still listed — and could revoke — every other user's
  portals. `/api/fm/intake/list` has been routed the whole time, so this was reachable
  today by calling the API directly, not just by the UI now being built. Portals now carry
  an `owner`, and both `listPortals` and `revokePortal` enforce it.
  Migration is deliberately **fail-closed**: a portal created before this has no `owner`,
  so under `owner_only` it becomes invisible and un-revokable while staying live for its
  visitors until it expires (the 90-day cap makes this self-clearing); the remedy is an
  operator token without `owner_only`. The `owner` is **not** backfilled to whoever reads
  the record first — that would hand ownership away.
- **A revoked intake portal could come back.** `revokePortal` used `unset` while
  `receiveUpload` rewrites the whole tenant map on every upload, so an interleaved upload
  restored the deleted record. Revoke now writes a tombstone and `putRecord` refuses to
  write over one — the same fix Share got in 0.2.78. The underlying read-modify-write race
  is unchanged and still accepted.

### Fixed

- **Proxy-mode hosts were told they could use Share and Intake.** Both adapters forwarded
  `allow_share`/`allow_intake` unconditionally even though none of those endpoints are
  proxied, so a Laravel/WordPress host would render controls for routes that 404. Laravel
  now forwards them (and `share_url_ttl`/`share_base_url`/`share_preview`/
  `intake_base_url`) only in `standalone` mode; WordPress drops them entirely. This also
  covers the `edition: pro|agency|enterprise` presets, which seed those claims straight into the
  payload and would otherwise have slipped past the gate.

### Added

- **`intake_base_url`** — the public base an intake create response builds its portal link
  from, mirroring `share_base_url`. Empty falls back to the request origin +
  `/public/intake.html`, so **set it explicitly behind a proxy/CDN**. Until now
  `POST /api/fm/intake` returned no recipient URL at all, so there was nothing to hand a
  visitor. The two fallback call sites are now one testable `ff_public_link_url()` helper.

## [0.2.78] — 2026-07-28

> Released: core `core-v0.2.64`; node `0.1.25`, laravel `0.2.34`, wordpress `0.2.38`.

### Added

- **Share: the public landing page.** An operator could mint a share
  (`POST /api/fm/share`) and there was no URL a recipient could open —
  `resolveShare()` had exactly one caller in the repo (its own test). The consumption
  half now ships in the **free MIT core**: `public/share.html` (single file, no build
  step, brand-neutral — every brandable value comes from the paid module's response)
  plus three pre-auth public routes, registered before the auth block next to Intake's
  and gated **installed + licensed only** (a public request carries no main JWT, so
  there is no claim to check): `GET /api/fm/share/info`, `POST /api/fm/share/unlock`,
  `GET /api/fm/share/file`. Free core → `501 module_not_installed`, and the page says
  the link isn't available (exactly like `intake.html`).
- **`POST /api/fm/share/revoke` + `GET /api/fm/share/list`** — the module methods
  existed but were never routed. Revocation is the only kill switch for a link that is
  now genuinely public, so it ships with the landing. Both are owner-filtered under
  `owner_only`.
- **`ShareGrant`** (`api/ShareGrant.php`, `t=share_grant`) — the password never rides a
  query string: `unlock` exchanges it for a short-TTL, jti-bound grant that the bytes
  GET carries. Distinct type from `stream`/`img`, so none of the three works on
  another's endpoint. A password-protected share now reveals **nothing** pre-unlock —
  not even the filename or size (the filename is often the secret).
- **Claims `share_url_ttl` (60s, clamped 10–300), `share_base_url` (http/s),
  `share_preview` (true)** + env `FLUXFILES_SHARE_RATE_LIMIT` (60/min per share),
  `FLUXFILES_SHARE_UNLOCK_LIMIT` (5/min per share + IP) and
  `FLUXFILES_SHARE_UNLOCK_TOTAL` (30/min per share, no IP component). All three claims
  are read at create time and baked into the share record, so a public request needs no
  claims. Forwarded by `embed.php`, `@fluxfiles/node`, Laravel and WordPress.
- 8 `error.share_*` keys across all 16 locales (there were zero).

### Fixed

- **A share token was not self-contained.** `resolveShare()` took the tenant prefix as
  a *caller* argument and `createShare()` never put it in the token, so a public caller
  had no way to locate `shares.json` — the multi-tenant path was unreachable and
  untested (every existing test passed `prefix = ''`). The token now carries
  `store` (like Intake's portal token) and **`resolveShare()` lost its `$prefix`
  parameter** — the bug class is gone by construction. Shares minted before this change
  stop resolving; nothing consumed them, so there is no migration.
- **A share on a public local disk was cosmetic.** The bytes route dispatches on the
  **disk driver**, never on the file's `url`: `s3` (S3 + R2) enforces + counts and then
  302s to a `share_url_ttl`-bounded presigned URL, while gated-local, **public-local**
  and SFTP all stream through the app. A static local URL is never emitted.
  *Documented limitation:* on S3/R2 `max_downloads` counts **grants, not downloads** — a
  handed-out presigned URL stays fetchable until it expires; `share_url_ttl` (60s)
  bounds that window, and an exact cap needs a local/SFTP disk.
- `DiskManager::presignGetUrl()` takes an optional `$disposition`
  (`ResponseContentDisposition`), so an S3 share download lands with the right filename
  instead of the raw object key.

### Security

- **A share/portal token was a fully usable main access JWT.** Both are signed with
  `FLUXFILES_SECRET` and carry `perms`/`disks`/`prefix`, so a recipient could replay the
  share token as `Authorization: Bearer` on `/api/fm/content`, `/zip` or `/presign` and
  read the file with **no password, no `max_downloads`, no `share_url_ttl` and no
  working revocation** (revoke only deletes the storage record while the JWT lives to
  `exp`). Both now carry a token TYPE marker — `t=share` / `t=intake`, the existing
  `StreamToken`/`ImageToken` pattern — and `JwtMiddleware::handle()` refuses **any**
  typed token (plus the legacy `share`/`intake` booleans) with `403 token_not_access`,
  translated in all 16 locales. Belt and braces, the share payload also sets
  `allow_download`/`allow_zip`/`allow_code_edit` to false. Share tokens minted before
  this change no longer resolve (nothing consumed them); portal links keep working.
- **Revocation is now durable.** `revokeShare()` writes a tombstone instead of
  `unset`-ing the record: every landing view rewrites the whole tenant map, so a view
  interleaving with a revoke used to write the pre-revoke map back and **resurrect the
  revoked link**. `putRecord()` also refuses to write over a tombstone, `listShares()`
  skips them, and `save()` prunes them once the token they killed could no longer
  resolve. (The underlying read-modify-write race remains the accepted stateless trade.)
- **Password brute force had no ceiling.** The unlock bucket was keyed on
  `REMOTE_ADDR` — the one value an attacker rotates for free — so attempts were
  effectively unbounded. A second bucket, `FLUXFILES_SHARE_UNLOCK_TOTAL` (30/min per
  share, no attacker-controlled component), now caps a whole share; the per-IP bucket
  stays as the tighter single-guesser limit. A failed unlock records `unlock_fails` on
  the share record (never `views`), so an attacked link is visible in `share/list`.
- `?token[]=a` no longer emits an "Array to string conversion" warning ahead of the JSON
  envelope (which, with `display_errors` on, disclosed the absolute server path). A
  shared `ff_str_param()` helper collapses any non-scalar param to its default — applied
  to the share, intake, `/stream` and `/img` token reads.
- The share bytes route's SFTP branch now sends `Content-Length` + `Accept-Ranges: none`
  and stops on a mid-stream read failure, instead of appending a JSON error envelope to
  partial file bytes.
- `share.html` only accepts a preview URL that matches one of its own routes
  (`/api/fm/img` or `/api/fm/share/file`) before assigning it to `iframe.src`.

## [0.2.77] — 2026-07-28

> Released: Laravel `laravel-v0.2.33`, WordPress `wordpress-v0.2.37`. Core unchanged
> (test-only additions).

### Fixed

- **Webhooks/Versioning were enable-only from the PHP adapters.** Both adapters
  forwarded the module *gate* claims (`allow_webhooks`, `allow_versioning`) but none of
  their config claims, so a Laravel/WordPress host could switch Webhooks on and have it
  POST nowhere — the module was enabled but inert unless the operator dropped down to the
  raw `claims` escape hatch. `@fluxfiles/node` had forwarded all of them since the
  modules shipped; the PHP adapters now match: `versioning_max`, `versioning_max_mb`,
  `webhook_url`, `webhook_events`, `webhook_secret`. Validation stays in the core (a
  non-http(s) `webhook_url` is still dropped on decode). Locked by a smoke test in each
  adapter. `webhook_events` accepts an array **or** a comma-separated string, so a plain
  config/settings text field works.

### Added

- **Core test coverage for the versioning/webhook claims** (`tests/unit/test-claims.php`).
  `Claims` validated `webhook_url` to http(s) only — a scheme-confusion guard, since the
  module POSTs to that URL — with no test behind it; that, the `webhook_events`
  normalization (array + CSV, trimmed/lowercased), and the `versioning_*` clamping are
  now locked.

### Docs

- `.claude/CLAUDE.md` + `AGENTS.md` listed the PDF/office/e-sign BYO-embeds as *planned*;
  all four (`terminal_pty_url`, `pdf_tools_url`, `office_url`, `esign_url`) have shipped.

## [0.2.76] — 2026-07-05

> Released: WordPress `wordpress-v0.2.36`. Core unchanged.

### Added (WordPress adapter — the last low-priority parity items)

- **Responsive srcset for offloaded images.** A pick's FluxFiles WebP variants
  (thumb 150w / medium 768w / large 1920w + the original) are stored on the attachment and
  emitted as a real `srcset` via a `wp_calculate_image_srcset` filter — offloaded images
  are now responsive, not single-size. Variant URLs are stable on the (required) public
  disk. Passed through the media button, block, native picker + `/attach`.
- **Classic-editor featured image** is covered by the native-picker integration (the
  "From FluxFiles" button appears in the classic featured-image `wp.media` panel too).
- **Native-picker e2e**: a real-WordPress Playwright test enables
  `fluxfiles_replace_picker` (via setup.sh) and asserts the "From FluxFiles" button is
  injected into an opened `wp.media` modal — real coverage for the experimental feature.

## [0.2.75] — 2026-07-05

> Released: WordPress `wordpress-v0.2.35`. Core unchanged.

### Added / Fixed (WordPress adapter — close the audit gaps)

- **Delete sync (WP → FluxFiles)**: deleting a FluxFiles-backed attachment can now also
  delete the storage file — opt-in via Settings → "Delete from storage" /
  `fluxfiles_delete_storage` (off by default; the file stays safe otherwise). Replaces the
  dead `wp_delete_file` no-op guard with a real `delete_attachment` handler.
- **Migration + housekeeping (WP-CLI)**: `wp fluxfiles migrate` moves existing local
  Media Library attachments into a FluxFiles disk and offloads them (with `--dry-run`,
  `--limit`, `--delete-local`); `wp fluxfiles verify [--delete]` finds/removes attachments
  whose backing file is gone (the FluxFiles → WP direction).
- **Real-WordPress e2e**: a Playwright test hits `/attach` against a live WP (via
  `@wordpress/env`) and asserts a real attachment is created, is idempotent on (disk,key),
  serves the rewritten FluxFiles URL, and syncs alt text — real coverage the stubbed smoke
  couldn't give.
- **Documented offload requirement**: offload needs a stable public URL (public S3/R2/CDN
  or public local); private buckets / SFTP / gated local serve expiring URLs and are
  rejected by migration. `stableUrl()` enforces this.

## [0.2.74] — 2026-07-05

> Released: WordPress `wordpress-v0.2.34`. Core unchanged.

### Added (WordPress adapter — closer to native media parity)

- **Alt text + caption sync**: a FluxFiles pick now writes `_wp_attachment_image_alt`
  and the caption (post excerpt) onto the attachment, and the inserted `<img>` uses the
  real alt.
- **Featured image from FluxFiles**: the Gutenberg block gains a "Set as featured image"
  toolbar action.
- **Native picker integration (experimental, opt-in)**: a *From FluxFiles* button in
  WordPress's own `wp.media` modal, so Featured Image, the core Image block and the
  Customizer can pull from FluxFiles too (each pick → an offloaded attachment). Off by
  default (`fluxfiles_replace_picker`); the button + block work without it. Documented
  limitation: responsive `srcset` isn't auto-generated for offloaded images (the on-demand
  `/img` resizer is token-gated by design) — WP serves the full-size image with correct
  dimensions.

## [0.2.73] — 2026-07-05

> Released: WordPress `wordpress-v0.2.33`. Core unchanged.

### Added (WordPress adapter)

- **Media offload / 3-in-1 media manager** (`FluxFilesAttachments`). A file picked from
  FluxFiles is now registered as a real **WordPress attachment** whose URL points at your
  FluxFiles storage (S3/R2/SFTP/local) — never copied into `wp-content/uploads`. URL
  filters (`wp_get_attachment_url`, `wp_get_attachment_image_src`) rewrite these to serve
  from your bucket, so files appear in the Media Library and work in posts/themes/blocks
  like native attachments but stay offloaded. One plugin replaces FileBird + WP Media
  Folder + WP Offload (folders + cloud + offload in one). Toggle: Settings → FluxFiles
  "Media offload", or the `fluxfiles_enable_offload` filter (on by default).
- **Gutenberg block** `fluxfiles/image` (no build step; registered via wp.blocks +
  wp.element) — pick from FluxFiles inside the block editor; inserts an attachment-backed
  image served from your bucket.
- **`POST /wp-json/fluxfiles/v1/api/fm/attach`** — registers a picked file as an
  attachment (idempotent on disk+key), gated by the `upload_files` capability. The classic
  media button now creates real attachments (`wp-image-<id>`) instead of raw HTML.

## [0.2.72] — 2026-07-04

> Released: core `core-v0.2.63`. Demo-mode anti-abuse hardening.

### Changed

- **Public demo mode is now abuse/cost hardened.** Three layers on top of the
  already local-only, heavily-scoped demo token:
  - **No cloud egress, ever.** Demo mode hard-strips every S3/R2/SFTP disk from the
    config (`forceLocalDisks`) — the demo is local-disk-only by construction, so it
    cannot run up an S3/R2 bill no matter how hard it's hammered.
  - **Per-IP mint throttle** (`FLUXFILES_DEMO_IP_MINTS`, default 20/hour): one IP can't
    spin up unlimited sandboxes. Returning visitors (valid cookie) are never throttled;
    a throttled IP just gets no fresh token (the UI reads it as "try again later").
  - **Global disk budget** (`FLUXFILES_DEMO_TOTAL_MB`, default 2000): the opportunistic
    purge now also deletes the oldest sandboxes when total demo bytes exceed the cap,
    bounding VPS disk regardless of visitor count.

## [0.2.71] — 2026-07-04

> Released: core `core-v0.2.62`.

### Added

- **Public demo mode (`FLUXFILES_DEMO=1`).** A self-hosted core can serve a safe
  "try it live" instance that a marketing site embeds by iframe and lets anonymous
  visitors upload for real. `/public/` mints a hardened per-visitor token — its own
  `demo/<id>/` sandbox on local, images only, small size/quota/file caps, owner-only,
  rate-limited, dangerous claims (import/byob) off — and injects it as
  `window.__FM_BOOT__`, so the token never reaches the embedding page. Old sandboxes
  auto-purge after `FLUXFILES_DEMO_TTL_HOURS`. (`DemoMode`, off by default.)
- **`window.__FM_BOOT__` server-injected boot config.** The UI can boot from a
  server-injected `{ token, disk, path, theme, … }` without a `?token=` URL (no
  address-bar leak) and without a postMessage parent — useful for self-hosted
  single-tenant deploys and the demo above.

## [0.2.70] — 2026-07-04

> Tooling (no core/package release): the license issuance service.

### Added

- **`services/license-server/`** — the vendor license-issuance back-office (separate
  from the stateless core). On a purchase webhook it verifies the signature, maps the
  plan → an Ed25519 license signed with your private key (the same key the core trusts),
  stores the customer record in SQLite, and returns the key. Webhook adapters for
  **Lemon Squeezy** (main store) + **Freemius** (WordPress); a Bearer-authed `/issue`
  for manual keys; `/licenses` + `/revoke` admin endpoints. Idempotent on
  `(gateway, order_id)`. Verified end-to-end against the real `LicenseManager` (6 tests)
  + over HTTP. The SQLite DB + private key are gitignored.

## [0.2.69] — 2026-07-04

> Released: core `core-v0.2.61`. Adapters unchanged.

### Added

- **`POST /api/fm/c2pa/sign`** route — signs a file with a C2PA provenance manifest via
  the (private) c2pa module. Paid + core-standalone like the other module endpoints.

### Changed (private paid modules — completed engines)

- The remaining 501 "not implemented" stubs in the paid modules are now real: **AI
  Vision** calls the operator's provider (remove.bg or a generic HTTP endpoint, BYO-key);
  **Virus scan** adds a VirusTotal path (privacy-preserving SHA-256 hash lookup — the
  file bytes never leave the server; fail-closed on API error); **C2PA** implements
  signing via `c2patool` + a `FLUXFILES_C2PA_MANIFEST` (operator's signing cert/key,
  never in a token). The module code ships in the private packages; the free core is
  unchanged besides the new sign route.

## [0.2.68] — 2026-07-04

> Released: core `core-v0.2.60`. Adapters unchanged.

### Fixed

- **License signing key rotated (unblocks commercial licensing).** The offline signing
  secret no longer matched the `k1` public key embedded in `LicenseManager`, so a minted
  license verified as `free` (paid modules could never unlock). Rotated a fresh Ed25519
  keypair; embedded the new `k1` public key. `scripts/license-gen.php` now mints licenses
  the shipped core verifies end-to-end (edition/modules/expiry/sites all carried). The
  private key stays offline + gitignored.
- **Release (update-manifest) signing key set.** `UpdateClient::RELEASE_PUBLIC_KEYS['r1']`
  was an empty placeholder (the self-hosted update channel couldn't verify a manifest).
  Set to a real key; a signed manifest now round-trips. Private key gitignored.

## [0.2.67] — 2026-07-04

> Released: core `core-v0.2.59`; node `0.1.24`, laravel `0.2.32`, wordpress `0.2.32`.

### Added

- **E-signature embed (free BYO).** The `esign_url` claim adds a "Sign" action on
  PDFs/documents that embeds a self-hosted **DocuSeal** (or any web e-sign tool). Like
  the office embed, `esign_url` may carry a `{url}` placeholder the UI substitutes with
  the selected file's presigned URL (URL-encoded) — the operator's page builds the
  signing request, so the core stays stateless. `http(s)` only (validated in Claims),
  sandboxed iframe, no new server endpoint. Completes the BYO-embed set (terminal / PDF /
  office / e-sign). Forwarded by embed/node/laravel/wordpress.

## [0.2.66] — 2026-07-04

> Released: core `core-v0.2.58`; node `0.1.23`, laravel `0.2.31`, wordpress `0.2.31`.

### Added

- **Office embed (free BYO).** The `office_url` claim adds an "Open in Office" action on
  Office files (.docx/.xlsx/.pptx/.odt/…) that embeds a self-hosted **Collabora / OnlyOffice**.
  Unlike PDF/terminal (a useful root UI), an office suite opens a *specific* document, so
  `office_url` may carry a **`{url}` placeholder** the UI substitutes with the selected
  file's presigned URL (URL-encoded) — the operator's own page does the WOPI/editor wiring,
  so the core stays stateless. `http(s)` only (validated in Claims), sandboxed iframe, no
  new server endpoint (works in every mode). Forwarded by embed/node/laravel/wordpress.

## [0.2.65] — 2026-07-03

> Released: core `core-v0.2.57`; node `0.1.22`, laravel `0.2.30`, wordpress `0.2.30`.

### Added

- **PDF tools (free BYO-embed).** The `pdf_tools_url` claim makes the UI show a "PDF
  tools" button that embeds a self-hosted **Stirling-PDF** (or any web PDF toolkit)
  for merge/split/OCR/convert — instead of FluxFiles building a competitor. Same
  pattern as `terminal_pty_url`: free/core config toggle, `http(s)` only (validated in
  Claims), sandboxed iframe, no new server endpoint (works in every mode incl. the
  proxy adapters). Forwarded by embed/node/laravel/wordpress. Empty (default) → no button.

## [0.2.64] — 2026-07-03

> Released: core `core-v0.2.56`; node `0.1.21`, laravel `0.2.29`, wordpress `0.2.29`.

### Added

- **Webhooks (paid module).** Fires an **HMAC-signed HTTP POST** to a `webhook_url` on
  file write events (upload/delete/move/copy/mkdir/…) — connect FluxFiles to
  Zapier/Make/n8n. Event-driven = stateless: it fires on the request that caused the
  event, **after the response is flushed** (`fastcgi_finish_request`) so a slow
  endpoint never adds to the client's latency; best-effort (a webhook failure never
  breaks the op). Payload `{event, timestamp, user, disk, path, name}` +
  `X-FluxFiles-Signature: sha256=<hmac>`. Claims: `allow_webhooks`, `webhook_url`
  (http/s only, non-http dropped), `webhook_events` (filter, empty = all),
  `webhook_secret` (HMAC key). SSRF-guarded (blocks internal targets) with a
  `FLUXFILES_WEBHOOK_ALLOW_INTERNAL=true` opt-out for a self-hosted n8n. New
  `POST /api/fm/webhooks/test` ping endpoint. Ships in the private `fluxfiles/webhooks`
  package; free core returns `501 module_not_installed`.
- **`.claude/agents/` — project subagents** (spec-writer / coder / reviewer / tester),
  each preloaded with FluxFiles' conventions, for a spec → code → test → review flow.

## [0.2.63] — 2026-07-03

> Released: core `core-v0.2.55`; node `0.1.20`, laravel `0.2.28`, wordpress `0.2.28`.

### Added

- **File Versioning (paid module).** Keeps prior versions of a file so an overwrite
  can be undone — list past versions + **restore** any of them, with per-file
  **retention**. Storage-resident (no DB): before FileManager overwrites a file (the
  editor's `PUT /api/fm/content` save, or an overwrite upload), the core snapshots the
  current bytes into `_fluxfiles/versions/<hash>/` + a `manifest.json` (invisible to
  listing/search/ops). New endpoints `GET /api/fm/versions` +
  `POST /api/fm/versions/restore` (restore is itself reversible — it snapshots the
  current bytes first). Claims: `allow_versioning`, `versioning_max` (default 10, cap
  100), `versioning_max_mb` (default 25, skip huge files). The module ships in the
  private `fluxfiles/versioning` package; free core returns `501 module_not_installed`.
  New `FileManager::setVersionKeeper()` hook (like the optimize hook) wires it only
  when installed + licensed + the claim is set.

## [0.2.62] — 2026-06-28

> Released: core `core-v0.2.54`; node `0.1.19`, laravel `0.2.27`, wordpress `0.2.27`.

### Added

- **Intake / Upload Portals (paid module — the inbound twin of Share).** An operator
  mints a branded public "send us your files" link; anonymous visitors drop files
  **into the operator's storage** at a scoped folder, no account. A portal is a
  narrow **write-scoped token** + a storage-resident record (`_fluxfiles/intakes.json`)
  for the caps + received-counter; public uploads run through the normal upload
  pipeline (quota / dedup / variants / search index). New endpoints:
  `POST /api/fm/intake` (create), `/intake/list`, `/intake/revoke` (operator, gated by
  the `allow_intake` claim), plus public `GET /api/fm/intake/info` + `POST
  /api/fm/intake/upload` (authed by the portal token, no main JWT). Per-file size +
  extension, a total-files cap, optional password, and expiry are enforced. Reference
  landing page at `/public/intake.html`. The module ships in the private
  `fluxfiles/intake` package; free core returns `501 module_not_installed`.

### Fixed

- **Paid-module claim gate was broken.** `Claims::isAllowed()` had no case for the
  module claims (`allow_share`/`allow_ai_vision`/`allow_ocr`/`allow_virus_scan`/
  `allow_backup`/`allow_c2pa`), so `ModuleRegistry`'s layer-3 check **403'd every paid
  module** regardless of the token. Added all module claims (incl. `allow_intake`).
  Also fixed the share create route signing tokens with an undefined `$secret`.

## [0.2.61] — 2026-06-28

> Released: core `core-v0.2.53`. Adapters unchanged.

### Fixed

- **Code editor honoured `owner_only`.** `PUT /api/fm/content` now runs the same
  ownership check as delete/rename/move — with `owner_only` + `allow_code_edit` a user
  could previously overwrite another user's file content. (403 `owner_only`.)
- **Extract no longer clobbers silently + extracted files join the pipeline.**
  `POST /api/fm/extract` now honours `owner_only` and the `upload_collision` policy
  (rename/overwrite/reject) on existing destination files, and registers each
  extracted file like an upload — metadata + folder/search index + content hash +
  image variants (thumbnails) — so extracted images get thumbnails and show up in
  search instead of being on-disk only.
- **Cross-disk copy/move stopped silently overwriting the destination.**
  `crossCopy`/`crossMove` now return `409 name_exists` for an existing destination
  (matching same-disk `copy`) and a clean `404 not_found` for a missing source —
  closing a path where they could overwrite another user's file across disks.

## [0.2.60] — 2026-06-28

> Released: core `core-v0.2.52`; adapters react `0.2.8`, vue `0.2.7`, sdk `0.2.6`,
> node `0.1.18`, laravel `0.2.26`, wordpress `0.2.26`.

### Added

- **One options-array token API + `claims` escape hatch.** `fluxfiles_token([...])`
  now takes a single options object; the `claims` map sets ANY JWT claim by its raw
  name (the same passthrough added to node/laravel/wordpress) so nothing is unsettable.
  The legacy positional signature still works.
- **`docs/reference/CONFIG.md` — single configuration reference** for all 65 JWT claims + server
  env vars, with a guard test (`test-config-doc.php`) that fails if a claim is
  undocumented.

### Fixed

- **Watermark: logo over a transparent PNG was darkened.** intervention v3's
  opacity<100 `place()` composites through an opaque scratch image, so a logo placed
  on a transparent (alpha) PNG/WebP came out a dark box (JPEG was fine). Opacity is
  now baked into the logo's alpha and placed at 100% (`ImageCompat::bakeLogoOpacity`).
- **Modal dark-mode header flashed light (react/vue/sdk).** The modal chrome can't
  read the cross-origin iframe theme, so it flashed light before a dark theme settled.
  It now mirrors the embedded UI's anti-flash boot (resolves from
  `localStorage['fluxfiles_theme']` when theme is auto/unset; persists an explicit one).

### Security

- **JWT-in-URL hardening.** The standalone `?token=<JWT>` is now stripped from the URL
  on boot (`history.replaceState`) and `/public/index.html` sends
  `Referrer-Policy: no-referrer` (+ a `<meta referrer>` backup) — a full-privilege JWT
  can no longer leak via history / access logs / `Referer` / the copy buffer. CSRF uses
  the `Origin` header, so it's unaffected.

## [0.2.59] — 2026-06-28

> Released: core `core-v0.2.51`. Adapters unchanged.

### Added

- **Free PTY terminal toggle.** The `terminal_pty_url` claim makes the UI embed a
  self-hosted PTY server (ttyd / gotty / wetty, on the operator's own box) for a true
  interactive terminal; empty (default) → no terminal entry. Free/core, no
  custom sidecar — only `http(s)` URLs accepted. Forwarded by embed + laravel
  (standalone) + node SDK.

## [0.2.58] — 2026-06-28

> Released: core `core-v0.2.50` (Packagist + Docker). Adapters unchanged.

### Added

- **Free AVIF delivery in `/api/fm/img`.** `format=auto` (default) content-negotiates
  **AVIF → WebP → original** from the `Accept` header (AVIF when the build supports it);
  `format=avif`/`webp` force it. AVIF and WebP cache as separate files; the response
  sends `Vary: Accept`.
- **On-demand box sizing.** `/api/fm/img` gains `height` + `fit` (`cover` crops /
  `contain` fits, default) + `dpr` (1/2/3) — folded into the cache key, never upsizing.

### Changed

- **Optimization is now FREE / core** (was a paid module). Image → WebP recompression
  at rest + Ghostscript PDF compression + batch + on-upload `auto_optimize` + savings
  in the usage dashboard now ship in the MIT core (`POST /api/fm/optimize`, opt-in via
  the free `allow_optimize` claim). The AVIF-at-rest path and the `optimize_format`
  claim were removed (AVIF is a free delivery feature now); the `packages/optimize/`
  paid module is retired.

## [0.2.57] — 2026-06-27

> Released: core `core-v0.2.49` (Packagist + Docker). Adapters unchanged.

### Added

- **Non-destructive burn-in watermark (keep original · re-edit · remove).** Burning
  a watermark in place now snapshots the true original to `_fluxfiles/originals/`
  on the first burn, so re-editing reads from the clean original (re-positioning no
  longer stacks a second mark) and a new **Remove watermark** action (`POST
  /api/fm/watermark/remove`) restores it byte-for-byte. Files carry
  `meta.watermarked`; the editor shows the Remove button. Matches the model used by
  the major image-watermark tools (never destroy the original). i18n across 16
  locales; +2 tests.

## [0.2.56] — 2026-06-27

> Released: core `core-v0.2.48` (Packagist + Docker). Adapters unchanged.

### Fixed

- **Watermark: the two modes can no longer collide on one image.** With a preview-
  only **overlay** token the Crop and Watermark **editor tabs were still shown but
  their canvas used the (withheld) clean `url`** → a broken image; and burning in
  was possible, double-watermarking a file you can't even download. Now those tabs
  are hidden for a preview-only token, and `FileManager::applyWatermark()` rejects
  burn-in when an overlay watermark is active (`409 watermark_overlay_active`,
  enforced for every caller incl. the adapter proxies). Burn in with a normal,
  downloadable token instead.

### Added

- i18n: `error.watermark_overlay_active` across all 16 locales.

## [0.2.55] — 2026-06-27

> Released: Laravel `fluxfiles/laravel` `laravel-v0.2.25`, Node `@fluxfiles/node`
> `node-v0.1.17`. Core + WordPress unchanged.

### Docs

- **README spells out adapter support for watermark.** Burn-in
  watermark works on **every** adapter (proxied `POST /api/fm/watermark`); the
  overlay watermark is core-standalone and forwarded only by
  `embed.php` / `@fluxfiles/node` / Laravel `standalone` mode (not WordPress or
  Laravel proxy).

## [0.2.54] — 2026-06-27

> Released: Laravel `fluxfiles/laravel` `laravel-v0.2.24`, WordPress `0.2.25`
> (manual zip). Core unchanged.

### Fixed

- **Adapters no longer mint a broken overlay-watermark token.** Since an overlay
  watermark forces the token preview-only (clean URL withheld; only the
  watermarked `img_base` is served), and the **proxy** adapters don't expose
  `/api/fm/img` (nor set a stream secret), such a token produced images with
  *neither* a clean URL *nor* a preview — broken. Now:
  - **WordPress** (proxy-only) no longer forwards the `watermark_enabled` overlay
    claim. Use the **burn-in** watermark (`POST …/api/fm/watermark`), which is
    proxied and writes the mark into the file.
  - **Laravel** forwards the overlay claim only in **`standalone` mode** (where the
    token targets a real core that serves `/img`); in proxy mode it's dropped.
  - `embed.php`, `@fluxfiles/node`, and React/Vue (which target a standalone core)
    are unaffected — overlay works there. Burn-in works on every adapter.

  README's watermark section documents the adapter behaviour.

## [0.2.53] — 2026-06-27

> Released: core `core-v0.2.47` (Packagist + Docker). Adapters unchanged.

### Changed

- **A watermark overlay now implies preview-only — no more contradictory state.**
  Previously `watermark_enabled` (overlay) + `allow_download=true` was a no-op
  combination: the clean original was served everywhere, so the watermark
  protected nothing. The overlay's whole purpose is to withhold the clean image,
  so it now **forces `allow_download=false`**: `list()` serves only the
  watermarked `img_base` (clean `url`/`permanent_url`/`variants` withheld, GET
  presign → 403, no zip). To sell the clean file later, issue a separate token
  without the watermark. (The burn-in editor is unaffected.)

### Fixed

- **UI no longer offers Download / Copy URL / Download ZIP for a preview-only
  (watermark) image.** Those actions read the raw `allow_download` token claim
  (still `true`) while the server enforced the coupling, so they showed but would
  fail. The card thumbnail, detail panel, and lightbox now render the watermarked
  `img_base` (instead of a broken image), a **"Preview" badge** marks protected
  images, and the download/copy/zip actions are hidden when there's no clean URL.
- i18n: `file.preview_only` badge label across all 16 locales.

## [0.2.52] — 2026-06-27

> Released: TinyMCE `@fluxfiles/tinymce` `0.3.2`, CKEditor 4 `@fluxfiles/ckeditor4`
> `0.3.2`, Summernote `@fluxfiles/summernote` `0.1.2` (npm). Core unchanged.

### Fixed

- **Editors no longer insert a clean/broken image for a preview-only file.** When
  a token is preview-only (`allow_download=false`, e.g. a watermark **overlay**),
  `list()` withholds `url`/`permanent_url` and only the short-lived `img_base`
  token URL remains. The TinyMCE / CKEditor 4 / Summernote plugins resolved
  `permanent_url || url || ''` → they'd insert either the **clean original**
  (bypassing the watermark) or, with nothing, an empty `<img src="">`. They now
  detect "no embeddable URL", **skip the insert and warn** ("…burn in the
  watermark (Watermark editor → Apply) or issue a downloadable token…"). To embed
  a *watermarked* image, use the **burn-in editor** (its `permanent_url` is stable
  and watermarked); the overlay is a serve-time preview only. Documented in the
  watermark section.

## [0.2.51] — 2026-06-27

> Released: core `core-v0.2.46` (Packagist + Docker).
> (Adapters unchanged; adapter core floor stays `^0.2.39`.)

### Changed

- **CI runs on Node 22** (was 20) — the current stable LTS.

## [0.2.50] — 2026-06-27

> Released: core `core-v0.2.45` (Packagist + Docker).
> (Adapters unchanged — core-only; adapter core floor stays `^0.2.39`.)

### Fixed

- **Error messages now localise for every error code.** 33 `error_code`s thrown by
  the core (chmod/zip/extract/trash/sftp/update/edit/disk… e.g. `chmod_forbidden`,
  `not_sftp`, `zip_slip`, `invalid_mode`, `storage_not_writable`) had no
  `error.<code>` i18n key, so a non-English user saw the raw English fallback. All
  are now translated across the 16 locales (394 keys each), so the embedded UI's
  `t('error.<code>')` shows the message in the user's language.

### Added

- **i18n regression guard:** `test-i18n.php` now scans `api/*.php` for every
  `ApiException(..., 'code')` and fails if any thrown error code lacks an
  `error.<code>` key — so a new server error can never again leak raw English to
  translated UIs.

## [0.2.49] — 2026-06-27

> Released: core `core-v0.2.44` (Packagist + Docker).
> (Adapters unchanged — core-only; adapter core floor stays `^0.2.39`.)

### Fixed

- **Bucket Doctor now diagnoses SFTP disks properly.** SFTP previously fell through
  to the *local* report, so a wrong password / unreachable host / host-key mismatch
  / read-only account was mislabeled "Local storage is not writable" with a local
  remediation. There's now a dedicated SFTP branch with connect+auth → write → read
  checks and SFTP-specific fixes (host/port, password-or-key, host-key fingerprint),
  and the real cause is unwrapped from the Flysystem wrapper (e.g. "Unable to
  authenticate using a password" instead of a generic listing error). Note: FluxFiles
  uses only the SFTP **subsystem** (file transfer) — it never opens a shell, so an
  SFTP-only account with no shell access works fine.
- **Audit log: no more "unknown" actions, and actions are localised.** Write routes
  for watermark, optimize, extract, chmod and content-edit weren't in the audit
  action map, so they logged as `unknown`. They're mapped now, and the activity
  panel renders a localised label per action (`audit.action.*`, 16 languages, raw
  code as fallback) instead of the raw English token.

### Added

- i18n: `audit.action.*` (23 action labels) across all 16 locales.

## [0.2.48] — 2026-06-27

> Released: core `core-v0.2.43` (Packagist + Docker).
> (Adapters unchanged — core-only UI change; adapter core floor stays `^0.2.39`.)

### Changed

- **Toolbar: filter / sort / view moved to their own row.** Following 0.2.47's
  single-row action cluster, the filter/sort/view "tail" now sits on a separate
  row below the actions (Upload / New folder / Import + bulk), instead of sharing
  the line. The action row still scrolls horizontally when crowded; the tail row
  is right-aligned. Verified across the full SFTP free-feature flow (upload,
  preview, chmod, rename, trash/restore) in a live browser.

## [0.2.47] — 2026-06-27

> Released: core `core-v0.2.42` (Packagist + Docker).
> (Adapters unchanged — core-only fixes; adapter core floor stays `^0.2.39`.)

### Fixed

- **SFTP no longer hangs the UI on large trees.** The storage meter + usage
  dashboard ran a *recursive* `listContents` on every navigate; over SFTP that's
  one round-trip per directory (~9 entries/sec on a real webroot), so a multi-site
  `/var/www` effectively froze the file list with endless skeletons. Usage is now
  reported as unsupported for SFTP (no recursive remote walk) — the storage meter
  hides itself and the dashboard shows a short "not available for this disk" note.
  Plain listing (one directory, non-recursive) was always fast and is unaffected.
  Found while testing against a live SFTP server.
- **SFTP mkdir/upload no longer fails with a false "storage not writable".** The
  index lock used PHP's *local* `mkdir()/fopen()` on the disk's `root` — but an
  SFTP disk's `root` is a path on the REMOTE host, so it hit the app server's own
  (absent/unwritable) `/var/www` and aborted the operation even though the remote
  write actually succeeded. The local lock is now taken only for the `local`
  driver (S3/R2/SFTP skip it, as S3 always has); index data still writes through
  Flysystem (disk-aware), so it lands correctly on the remote.

### Changed

- **Toolbar is now a single scrolling row.** Upload / New folder / Import and the
  bulk actions (rename, delete, move, copy, download…) stay on ONE row that
  scrolls horizontally when crowded, instead of wrapping to a second line in a
  narrow embed. The sort/filter/more dropdowns sit outside the scroll area so
  their pop-up menus are never clipped.

## [0.2.46] — 2026-06-27

> Released: core `core-v0.2.41` (Packagist + Docker), Laravel `fluxfiles/laravel`
> `laravel-v0.2.23`, WordPress `0.2.24` (manual zip).
> (SDK/React/Vue/Node unchanged since 0.2.45; adapter core floor stays `^0.2.39`
> — the session-expiry routes use existing manager methods, no new core API.)

### Security

- **SFTP host-key pinning (anti-MITM).** The SFTP disk connected without verifying
  the server's host key, so it trusted *any* key — a man-in-the-middle could
  impersonate the server. A new `SFTP_HOST_FINGERPRINT` (disk `host_fingerprint`,
  colon-hex; md5 for an RSA host key, sha512 otherwise; comma-separate for key
  rotation) is now passed to the connection provider, which rejects a mismatched
  host. `useAgent` is also forced off (never reach for a server-side ssh-agent).
  Backward-compatible: unset → previous behaviour, but `.env.example` documents it
  as recommended with the `ssh-keyscan | ssh-keygen -l` recipe to obtain it.

### Added

- **chmod dialog: quick presets + symbolic mode + typeable octal.** The SFTP
  file-permissions dialog now has one-click preset chips (`600 640 644 700 750
  755`), shows the symbolic string (`rwxr-xr-x`) next to the octal, and the octal
  is an editable field you can type into — all three stay in sync with the rwx
  checkboxes. No new i18n keys (octal/symbolic are language-neutral).

### Fixed

- **Session expiry now recovers without a full page reload (Laravel & WordPress).**
  When the embedded JWT expired, the adapters had no way to mint a fresh one: the
  Laravel `<x-fluxfiles>` blade and the WordPress shortcode/media-button embedded
  the SDK *without* an `onTokenRefresh` handler, so the iframe's auto-refresh and
  its "Try again" button both dead-ended at `FM_TOKEN_FAILED: no_handler` — only a
  page reload (which re-rendered a new token) worked. Two fixes:
  - **Adapters now auto-wire `onTokenRefresh`** to a session-authenticated re-mint
    endpoint — Laravel `GET {prefix}/token` (web/`auth` session, *not* the JWT
    middleware) and WordPress `GET /fluxfiles/v1/api/fm/token` (cookie + REST
    nonce, a `checkLoggedIn` permission callback since `checkAuth` rejects an
    expired Bearer). A still-logged-in user now refreshes silently; if the *session*
    is also gone the endpoint 401s and the UI falls back to login. Components with
    custom per-tag `overrides` can pass their own `:on-token-refresh` to preserve
    them. (React/Vue already expose `onTokenRefresh` — the dev supplies it.)
  - **The "Try again" button now calls `retryLoad()`** instead of posting
    `FM_TOKEN_REFRESH` directly. The direct post bypassed `_handleTokenExpired`,
    which is the only place that registers the `FM_TOKEN_UPDATED` listener — so even
    a working host handler's new token was never applied. `retryLoad()` resets the
    refresh-loop guard and re-enters the proper refresh cycle.
- **Toolbar buttons no longer clipped in a narrow container.** The action toolbar
  (Upload / New folder / Import / bulk Move/Copy/Download…) was a single non-wrapping
  flex row, so in a narrow embed (iframe/modal) the right-most buttons were cut off
  and unreachable. It now **wraps** to additional rows (buttons keep their size).
  (Can't use `overflow:auto` — it would clip the toolbar's drop-down menus.)
- **Zoomed image is easy to close.** A zoomed lightbox couldn't be dismissed by a
  backdrop click (that pans), so it felt stuck. Added an always-visible **× close
  button**, and **Escape now closes immediately** at any zoom level.

## [0.2.45] — 2026-06-27

> Released: core `core-v0.2.40` (Packagist + Docker), SDK `fluxfiles` `0.2.5`,
> React `@fluxfiles/react` `0.2.7`, Vue `@fluxfiles/vue` `0.2.6`.
> (Laravel/WordPress/Node unchanged since 0.2.44; adapter core floor stays `^0.2.39`.)

### Fixed

- **Consistent validation-error color.** Inline validation messages were split
  across two red tokens (`--ff-danger` vs `--color-text-danger`); the import-URL
  error now uses the same `--color-text-danger` as new-folder/doctor errors.
- **Bucket/disk doctor check labels are localised.** The permission-check rows
  showed the raw id (`reachability`, `write`, …) in every language; they now use a
  `doctor.check.*` label (×16 locales, raw id as fallback). The per-check
  `message`/`fix` stay English on purpose (provider/AWS technical detail).
- **Modal chrome now follows dark mode.** The React/Vue `FluxFilesModal` and the
  browser SDK overlay (Laravel/WordPress) had a hardcoded light-grey window/header,
  so dark mode only darkened the iframe content. The chrome now honours the `theme`
  prop (`dark`/`light`, or `auto` → `prefers-color-scheme`). Verified in Playwright.

### Docs

- **Watermark guide: overlay vs. burn-in.** Documented that the `watermark_*`
  overlay is preview-time only (via `/api/fm/img`; a file's clean `url` and any
  inserted `<img>` in TinyMCE/CKEditor have no watermark — by design), and that the
  free **watermark editor** (`POST /api/fm/watermark`) burns it into the file so it
  appears everywhere. Added a comparison table.

## [0.2.44] — 2026-06-25

> Released: core `core-v0.2.39` (Packagist + Docker), Laravel `laravel-v0.2.22`,
> WordPress `wordpress-v0.2.23`, Node `@fluxfiles/node` `0.1.16`. Adapter core
> floors → `^0.2.39`. (SDK/React/Vue unchanged since 0.2.42.)

### Added

- **Watermark editor — drag-and-drop, burn-in (free).** Beyond the on-the-fly
  operator overlay (claim-driven, preview-time), images now have a **Watermark** tab
  with a visual editor: drag a logo/text to any position, resize the logo by a
  handle, set opacity (+ font size/color for text), then **Apply** (replace) or
  **Save as copy** — the watermark is burned into the file. New `POST /api/fm/watermark`
  (write perm; logo uploaded as base64), `ImageCompat::placeLogoAt()/drawTextAt()`
  (free x/y + scale), `ImageOptimizer::burnWatermark()`, `FileManager::applyWatermark()`
  (extension-immutable, variant regen). Proxied by Laravel + WordPress; `watermark`
  i18n namespace ×16. Engine + UI tested.

- **Paid-module framework — 6 commercial modules scaffolded.** Beyond Optimize,
  the core now registers + gates five more modules (3-layer gate: installed +
  licensed + claim), each shipping as its own proprietary package (gitignored;
  private repo per module):
  - **Share** (`allow_share`, `POST /api/fm/share`) — public links with expiry /
    password / download-cap + view-download counter (engine complete).
  - **AI Vision** (`allow_ai_vision`, `POST /api/fm/ai-vision`) — bg-removal /
    upscale / smart-crop (BYO provider key).
  - **OCR** (`allow_ocr`, `POST /api/fm/ocr`) — text extraction (tesseract / BYO).
  - **Virus scan** (`allow_virus_scan`, on-upload hook) — ClamAV / BYO VirusTotal.
  - **Backup Bridge** (`allow_backup`, `POST /api/fm/backup`) — cross-disk sync.
  - **C2PA** (`allow_c2pa`, `POST /api/fm/c2pa`) — content provenance (c2patool).
  Core changes are MIT (registry + endpoints + `allow_*` claims forwarded by every
  token helper); engines that need a binary/provider key are availability-gated
  (501 until configured). Free core ships none of the packages → all 501 cleanly.
- **License/edition surface (UX).** The usage dashboard now shows an edition +
  license-status banner from `GET /api/fm/license` (edition pill, status, days-left,
  grace/perpetual/renew-soon notes; `license` i18n namespace ×16). And token helpers
  gain an **edition preset** — `fluxfiles_token(..., 'pro')` / `edition: 'pro'`
  (embed, Laravel, WordPress, Node) defaults a tier's claims (e.g. `allow_optimize`,
  `allow_share`); explicit claims still win and the license still gates the code.

## [0.2.43] — 2026-06-24

> Released: core `core-v0.2.38` (Packagist + Docker), Laravel `laravel-v0.2.21`,
> WordPress `wordpress-v0.2.22`, Node `@fluxfiles/node` `0.1.15`. Adapter core
> floors → `^0.2.38`. (SDK/React/Vue unchanged since 0.2.42.)

### Changed

- **Identical re-uploads are kept as a copy (behavior change).** Content dedup
  (SHA-256) is now **opt-in** via the new `dedupe_uploads` claim (default off) — by
  default an identical upload is kept as `name (1).ext` like Finder / Google Drive /
  Dropbox, instead of being silently refused. Enable the claim to refuse
  byte-for-byte duplicates and save storage.
- **Keep-both counter is now ` (1)`, ` (2)`** (was `-1`, `-2`) — matching Finder /
  Drive / Windows. `force_upload` continues to mean "overwrite in place".

### Fixed

- **Image variants no longer collide across extensions.** `a.jpg` and `a.png`
  shared `_variants/a_thumb.webp` and overwrote each other's thumbnails. Variant
  keys now include the full filename (`a.jpg_thumb.webp` vs `a.png_thumb.webp`).
  Legacy extension-less variants are orphaned (harmless cache) and cleaned on delete.
- **Proxied error messages now localise.** The Laravel/WordPress proxy dropped the
  core's `error_code`/`error_params`, so the embedded UI always showed English (e.g.
  folder-exists / name-conflict) through an adapter. Both are now forwarded.

### Added

- **`license-gen` vendor tool (`scripts/license-gen.php`).** Mints the Ed25519
  license tokens `LicenseManager` verifies offline — `--genkey` to create a signing
  keypair, then `--edition/--modules/--enforcement/--expires/--sites/...` to sign a
  customer key. Private key via `--key`/`FLUXFILES_LICENSE_PRIVATE_KEY` (never
  committed); excluded from the customer dist (scripts/ is export-ignore). The only
  piece needed to start selling manually (buy → run license-gen → email the key);
  automate later with a payment webhook. Round-trip tested against LicenseManager.
- **Self-hosted update channel (`UpdateClient` + `fluxfiles update`).** Deliver +
  auto-update paid modules without a third-party platform fee. `fluxfiles update
  <module> [--check]` asks the vendor update server (`FLUXFILES_UPDATE_URL`) for an
  Ed25519-**signed manifest** (using `FLUXFILES_LICENSE_KEY`), verifies the manifest
  + the zip's `sha256`, and installs into `vendor/fluxfiles/<module>/` (Zip-Slip
  guarded, atomic swap). A reference server is in `docs/update-server.example.php`;
  WordPress can use Plugin Update Checker against the same endpoint for wp-admin
  one-click updates. Runtime stays offline — this only pulls new builds.
- **License enforcement model (`perpetual` | `subscription`).** `LicenseManager`
  reads an `enforcement` field so monthly / annual / lifetime can coexist on one
  offline verifier. `perpetual` (default) — the module keeps running after expiry,
  only updates stop (`updatesAllowed()`); `status()` → `perpetual`. `subscription`
  — the module disables past grace (402), as before. `/api/fm/license` now returns
  `enforcement` + `updates_allowed`. This makes "annual with perpetual fallback"
  (the standard self-host model) and lifetime licences safe to sell.
- **Optimization — AVIF target + per-tenant tuning claims.** Beyond the M3 AVIF
  engine, the target format is now selectable per tenant via `optimize_format`
  (`webp` default | `avif`, falling back to WebP when the build lacks AVIF) — wired
  through both the `/api/fm/optimize` UI action and on-upload auto-optimize.
  Three more tuning claims complete the Phase-2 set (request body still overrides):
  `optimize_keep_original` (default false), `optimize_max_mb` (skip oversized files →
  `skipped:too_large`, 0 = no limit), and `pdf_level`
  (`screen|ebook|printer|prepress|default`, default `ebook`). All forwarded by every
  token helper (embed/Laravel/WordPress/Node) + SDK types.

## [0.2.42] — 2026-06-24

> Released: core `core-v0.2.37` (Packagist + Docker), Laravel `laravel-v0.2.20`,
> WordPress `wordpress-v0.2.21`, SDK `fluxfiles` `0.2.4`, React `@fluxfiles/react`
> `0.2.6`, Vue `@fluxfiles/vue` `0.2.5`, Node `@fluxfiles/node` `0.1.14`.
> Adapter core floors → `^0.2.37`.

### Added

- **Optimization M2 — on-upload auto-optimize + savings surface.** A new
  `auto_optimize` claim (with `optimize_quality`) recompresses images in the upload
  pipeline before storing (mirrors AI auto-tag on upload); the result carries
  `optimized` + `saved_bytes`, and the UI shows a savings toast. The usage
  dashboard renders an **Optimization savings** section from the storage-resident
  counter (`OptimizeStats`, `_fluxfiles/optimize.json`, no DB) already returned by
  `GET /api/fm/usage`. The `/api/fm/optimize` endpoint also accepts `paths[]`
  (batch, capped at 200 — one bad file is reported per-item, the rest proceed).
  New `optimize` i18n namespace ×16 locales. *(The compression engine stays in the
  proprietary `fluxfiles/optimize` package; this is the core/UI surface.)*
- **Optimization M3 — AVIF + PDF.** Core gains an AVIF encode primitive
  (`ImageCompat::avifSupported()`/`encodeAvif()`) and `ImageOptimizer::transform()`
  takes an optional target format (`webp`|`avif`, falling back to WebP when the
  build lacks AVIF). The optimize module can now also compress **PDFs** via
  Ghostscript (availability-gated → `501` when `gs` is absent; hardened shell-out:
  arg-array, `-dSAFER`, temp sandbox, timeout). The UI's Optimize action now covers
  PDFs too.
- **`fluxfiles serve` + autoload tolerance.** The standalone entrypoints no longer
  hard-require `../vendor/autoload.php`, so the package runs correctly whether it's
  a monorepo checkout/zip **or** installed as a Composer dependency. New
  `php vendor/bin/fluxfiles serve --host --port` launches the standalone app from
  an installed dependency; the README documents the two usage modes.

### Changed

- **Upload name-collision policy (behavior change).** A same-name upload of
  *different* content used to silently overwrite. It now **keeps both** by default
  (`<name>-1.<ext>`, `-2`…), matching Google Drive / Dropbox / WordPress. Tunable
  per tenant via the new `upload_collision` claim: `rename` (default) | `reject`
  (409 `name_conflict`) | `overwrite` (old behavior). Content dedup (by SHA-256)
  still takes precedence — an identical re-upload is reported as a duplicate.
- **Dotfiles are hidden by default (behavior change).** Files/folders whose name
  starts with `.` (`.env`, `.gitignore`, `.git/`…) no longer appear in listings or
  search — matching Finder / cPanel / Nextcloud, and keeping a `.env` out of search
  results. Opt back in per tenant with the new `show_hidden` claim.
- **`mkdir` on an existing folder now returns `409 folder_exists`** instead of a
  silent `200` (Flysystem's `createDirectory` is idempotent). The OS reports a
  conflict there, and so do we; `error.folder_exists` added ×16 locales.

### Fixed

- **Modal Close button is consistent across adapters.** The React/Vue
  `FluxFilesModal` used a black circular × at the top-right; it now matches the
  browser SDK overlay (Laravel/WordPress) — a macOS-style window with a grey header
  and a red traffic-light dot that reveals a faint × on hover.

### Tests

- **Real-adapter Playwright e2e** (`packages/core/tests/apps/`) driving the actual
  `@fluxfiles/{react,vue}` wrappers, a real Laravel proxy app, and the real
  WordPress plugin against a live core iframe. The standalone browser suite is now
  serialized (`workers:1`) to remove cross-file flakiness on the single-threaded
  `php -S`.

## [0.2.40] — 2026-06-22

> Released: core `core-v0.2.35` (Packagist + Docker), Laravel `laravel-v0.2.18`,
> WordPress `wordpress-v0.2.19`. (Adapter core floors → `^0.2.35`.)

### Added

- **License verifier (`LicenseManager`)** — foundation for the commercial editions
  (Pro / AI / Enterprise). An **offline** Ed25519 verifier in the MIT core: it
  embeds FluxFiles' **public** signing key only (the private key stays offline),
  verifies a compact signed license key, and exposes
  `edition()/modules()/licensed($m)/status()/expired()/inGrace()/daysLeft()`.
  Anything absent/malformed/tampered/expired-past-grace → the **free** edition,
  never an error — the MIT core always runs unlicensed. 14-day default grace.
  This is layer 2 of the capability/license/claim gate (a paid feature also needs
  its proprietary module installed **and** the JWT claim).
- `GET /api/fm/license` → a non-sensitive `{edition, status, modules, limits,
  expires, days_left}` summary for dashboards; proxied by Laravel + WordPress.

### Removed

- Dropped two stale planning docs — `docs/FLUXFILES-ROADMAP.md` (superseded by
  `ROADMAP.md`) and `docs/TEST-PLAN.md` (no longer reflected the shipped test
  suite).

## [0.2.41] — 2026-06-22

> Released: core `core-v0.2.36` (Packagist + Docker), Laravel `laravel-v0.2.19`,
> WordPress `wordpress-v0.2.20`, Node `@fluxfiles/node` `0.1.13`. Adapter core
> floors → `^0.2.36`.

### Added

- **Paid-module gate (`ModuleInterface` + `ModuleRegistry`)** — the reusable seam
  for commercial add-ons, built on the licensing M0 verifier. A paid endpoint is
  served only when **all three** layers pass: the module's code is installed
  (`class_exists` → else `501 module_not_installed`), the license entitles it
  (`LicenseManager` → `402 license_required`/`license_expired`), and the token
  carries the claim (`Claims::isAllowed` → `403`). Free MIT core ships none of the
  module packages, so paid endpoints 501 cleanly.
- **`POST /api/fm/optimize`** (route + `allow_optimize` claim, default false) — the
  first paid module: image → smaller WebP (same dimensions, EXIF stripped), gated
  as above. The engine ships in a separate **proprietary** `fluxfiles/optimize`
  package (not in this MIT repo); the core only holds the gate + route. Proxied by
  Laravel + WordPress; `allow_optimize` forwarded through every token helper.

## [0.2.39] — 2026-06-22

> Released: core `core-v0.2.34` (Packagist + Docker). Adapters unchanged
> (inherit via `^0.2.30`).

### Docs

- **SFTP: document passphrase-protected private keys.** RSA/ED25519 keys with a
  passphrase were already supported end-to-end (`SFTP_PRIVATE_KEY_PASSPHRASE` env,
  BYOB `private_key_passphrase`, decrypted by phpseclib at connect time) but only
  appeared in the env-vars reference table. The SFTP section + BYOB example now
  call it out. Added `test-sftp-passphrase.php` (plumbing + a real ED25519/RSA
  passphrase key decrypting via the provider's exact phpseclib path).

## [0.2.38] — 2026-06-21

> Released: core `core-v0.2.33` (Packagist + Docker), Laravel `laravel-v0.2.17`,
> WordPress `wordpress-v0.2.18` (lock → core 0.2.33). Node inherits via `^0.2.30`.

### Fixed

- **Cache-busting for the UI assets.** `fm.js` / `fm.css` were referenced with a
  fixed URL, so after a core update browsers (and proxies) kept serving the stale
  cached build. The PHP that serves `public/index.html` now appends a per-file
  **content hash** (`?v=<md5>`) to each asset URL and marks the (dynamic) HTML
  `Cache-Control: no-cache` — so an update always loads the new CSS/JS. WordPress
  already did this; the **core standalone and the Laravel adapter** now do too.

### Changed

- **Brand: the primary color is now purple `#8957e5`.** The core UI accent
  (`--ff-primary` — buttons / links / focus ring, light + dark), the logo, and the
  favicon all move to `#8957e5`; the marketing site adopts the same accent. One
  brand across the embedded app and the landing.

## [0.2.37] — 2026-06-21

> Released: core `core-v0.2.32` (Packagist + Docker), SDK `@fluxfiles/sdk` `0.2.3`,
> React `@fluxfiles/react` `0.2.4`, Vue `@fluxfiles/vue` `0.2.3`, WordPress
> `wordpress-v0.2.17` (lock → core 0.2.32). Laravel/Node inherit via `^0.2.30`.

### Added

- **Zoomable image preview** — the fullscreen image lightbox now zooms (wheel /
  click / +−, 100%–500%, snapped to the cursor), pans by dragging, and has a
  control bar with a reset (⟲). Escape resets then closes.
- **Whole-app fullscreen** — a fullscreen button (next to theme/usage) maximises
  the file manager like a video's fullscreen button (Fullscreen API). Every iframe
  surface (SDK, React, Vue, WordPress) now grants `allow="…; fullscreen"` so it
  works embedded. New `toolbar.fullscreen` + `zoom` i18n namespaces ×16.

### Changed

- **`.ff-logo` now leads with the FluxFiles glyph** (the favicon's indigo
  folder-check SVG) before the wordmark.
- **`FM_SELECT` now carries `img_base` / `img_srcset` / `img_sizes`**, so a host
  that picks an image can build any size via `FluxFiles.imgUrl(file, {width,
  quality})` or use the responsive `srcset` — not just the fixed `variants`. (The
  on-demand fields were previously only in `list()`.)

## [0.2.36] — 2026-06-21

> Released: core `core-v0.2.31` (Packagist + Docker). WordPress lock refreshed;
> Laravel/Node inherit it via `^0.2.30` (no API change).

### Changed

- **UI: prefer "Download ZIP" over the broken multi-file download.** A multi-file
  or folder selection used to fire one `<a download>` per file — which browsers
  block as N parallel downloads, and which can't handle a folder (no direct URL).
  Now a multi-selection (or any folder pick) shows a single **Download ZIP**; the
  individual **Download** stays for a lone file (and is the fallback when
  `allow_zip` is off).

## [0.2.35] — 2026-06-21

> Released: core `core-v0.2.30` (Packagist), Laravel `laravel-v0.2.16`,
> WordPress plugin `wordpress-v0.2.15`, Node `@fluxfiles/node` `0.1.12`.

### Added

- **Zip / Extract** (synchronous — no queue/worker, which would need a DB).
  - **`POST /api/fm/zip`** `{disk, paths[], name?}` streams a `.zip` of the
    selected files **and folders** (recursive), constant-memory via
    `maennchen/zipstream-php` (each entry piped through Flysystem → local/S3/R2/
    SFTP). Read perm + `allow_zip` + `allow_download`; `owner_only` enforced,
    system files skipped; pre-flight `413` over `zip_max_mb`/`zip_max_files`
    before any byte. Binary streaming → **core-standalone** (unproxied, like
    `stream`/`img`).
  - **`POST /api/fm/extract`** `{disk, path, dest?}` extracts a `.zip` in place.
    Two-pass = **atomic** (validate every entry → then write; one bad entry
    aborts everything). Hardened: **zip-slip** (absolute/`..`/drive-letter
    rejected), **zip-bomb** (uncompressed-size + entry-count caps), **quota**
    (on the total uncompressed), and the always-on **dangerous-extension** block
    + `ext` allowlist. Returns JSON → **proxied** by Laravel/WordPress.
  - Claims `allow_zip` / `allow_extract` (default true), `zip_max_mb` (1024),
    `zip_max_files` (10000), forwarded through every token helper. UI gains a
    **Download ZIP** action (selection toolbar + folders) and an **Extract**
    action on `.zip` files; new `zip` i18n namespace in all 16 locales.

## [0.2.34] — 2026-06-21

> Released: core `core-v0.2.29` (Packagist), Laravel `laravel-v0.2.15`,
> WordPress plugin `wordpress-v0.2.14`, Node `@fluxfiles/node` `0.1.11`.

### Added

- **Responsive `srcset`** — every image entry in `list()` now carries a
  ready-to-use **`img_srcset`** string (and optional **`img_sizes`**) alongside
  `img_base`, so a host can drop a responsive image straight from the listing.
  Pure metadata on top of the shipped `/api/fm/img` endpoint — no image is read.
  - New **`srcset_widths`** claim (`int[]`, default `[320,640,768,1024,1366,1920]`):
    snapped to 100px (the endpoint's cache grain), clamped to `webp_max_width`,
    deduped, sorted, capped at 12. **`srcset_sizes`** (string) → emits `img_sizes`.
  - Candidate widths are **capped at the image's natural width** (from the stored
    dimensions, zero extra I/O) and the source width is always offered, so a
    browser never requests an upscale (`transform` only scales down). Images
    `<100px` wide get no `img_srcset`. Rides the exact `img_base` gate.
  - Both claims forwarded through every token helper
    (`fluxfiles_token`/Laravel/WordPress/`@fluxfiles/node`); `img_srcset`/`img_sizes`
    added to the SDK/React/Vue `FluxFile` types. The standalone UI wires
    `srcset`/`sizes` onto its detail-panel and lightbox image previews.

## [0.2.33] — 2026-06-21

> Released: core `core-v0.2.28` (Packagist), Laravel `laravel-v0.2.14`,
> WordPress plugin `wordpress-v0.2.13`, Node `@fluxfiles/node` `0.1.10`.

### Added

- **Config / code editor** — edit a file's **text** content in place (the cPanel
  "Edit" use case: `wp-config.php`, `.env`, `nginx.conf`, `deploy.sh`). Works on
  **any** disk (local / S3 / R2 / SFTP) via Flysystem.
  - `GET /api/fm/content?disk=&path=` → `{path, content, size}` (read perm;
    binary → 415, > 5 MB → 413). `PUT /api/fm/content {disk, path, content}`
    overwrites an **existing** file (write perm; missing → 404, oversize → 413).
  - Gated by the new **`allow_code_edit` claim, default `false`** (opt-in):
    rewriting a config/executable is effectively code execution, so existing
    tokens can't suddenly do it. The always-on dangerous-extension *upload* block
    is deliberately **not** applied to editing (editing `.php`/`.sh` is the point),
    but the `ext`/`allowed_ext` policy and `prefix` scope still apply — the claim
    is the lock. Editing **only existing files** (no creating new executables).
  - UI: an **Edit** button in the file detail panel for text files, opening a
    CodeMirror 5 editor (lazy-loaded from CDN, syntax by extension, dark theme,
    `Ctrl/⌘+S` to save); falls back to a plain `<textarea>` if the CDN is blocked.
    New i18n `editor` namespace in all 16 locales.
  - Unlike SFTP-only chmod, `/content` is disk-agnostic and therefore **proxied**
    by both Laravel and WordPress. `allow_code_edit` forwarded through every token
    helper (`fluxfiles_token`/Laravel/WordPress/`@fluxfiles/node`).

## [0.2.32] — 2026-06-21

> Released: core `core-v0.2.27` (Packagist), Laravel `laravel-v0.2.13`,
> WordPress plugin `wordpress-v0.2.12`, Node `@fluxfiles/node` `0.1.9`.

### Added

- **SFTP file permissions (chmod)** — cPanel-style Unix permissions for files on
  an SFTP disk (S3 has no Unix modes).
  - `GET /api/fm/chmod?disk=&path=` reads the 3-digit octal mode (read perm);
    `POST /api/fm/chmod {disk, path, mode}` sets it (write perm + the new
    `allow_chmod` claim, default true → an SFTP token can be made read-only).
    Octal-validated (`0?[0-7]{3}`), not recursive, SFTP-only (non-SFTP → 400).
  - Built on raw phpseclib chmod via `DiskManager::sftpConnection()` (Flysystem
    only models coarse public/private visibility); the host stays SSRF-checked.
  - UI: a "Permissions" dialog (Owner/Group/World × Read/Write/Execute, bound live
    to the octal value), shown only on an SFTP disk when `allow_chmod` is set. New
    i18n `chmod` namespace in all 16 locales. `list()` now returns `disk_driver`
    so the UI can offer driver-specific actions.
  - `allow_chmod` forwarded through every token helper. Like SFTP serving, chmod
    is a core-standalone route (the Laravel/WordPress proxies don't expose SFTP).

## [0.2.31] — 2026-06-21

> Released: core `core-v0.2.26` (Packagist), Node `@fluxfiles/node` `0.1.8`.

### Added

- **SFTP disk driver** — a 3rd storage driver (after local and S3/R2) that turns
  FluxFiles into a file manager for a VPS / shared host. Built on
  `league/flysystem-sftp-v3`; **connect/disconnect per request** (no pool, no DB).
  - Configured via `SFTP_*` env (registers an `sftp` disk when `SFTP_HOST` is set)
    or **BYOB** (a token carrying the user's own SFTP credentials —
    `fluxfiles_byob_token`/`createByobToken`, AES-256-GCM-encrypted, SSRF-checked
    on decode). Password OR private-key auth.
  - **No static/presigned URL**: downloads/previews stream through the app via a
    tokened `/api/fm/stream` link (reuses the gated-local-media path; Range not
    advertised — SFTP is for browsing/editing, not media seeking). Chunk upload
    and presign reject SFTP (S3-only); uploads go direct (cap per-file with the
    `max_upload` claim). Bandwidth runs through the app server.
  - **SSRF-guarded**: `SsrfGuard::assertHostSafe()` rejects loopback / RFC1918 /
    link-local / CGNAT / cloud-metadata hosts. `FLUXFILES_SSRF_ALLOW_HOSTS`
    allowlists a trusted host on a private network (VPN'd VPS).
  - Serving is a **core-standalone / Docker** feature (it streams bytes); the
    Laravel/WordPress proxies don't expose it.

### Security

- Bumped `guzzlehttp/guzzle` 7.10.5→7.12.1, `guzzlehttp/psr7` →2.12.1,
  `mtdowling/jmespath.php` →2.9.1 (4 pre-existing AWS-SDK transitive-dep CVEs).
  `composer audit` is clean.

## [0.2.30] — 2026-06-20

> Released: core `core-v0.2.25` (Packagist), Laravel `laravel-v0.2.12`,
> WordPress plugin `wordpress-v0.2.11`, Node `@fluxfiles/node` `0.1.7`.

### Added

- **Storage usage dashboard** (`GET /api/fm/usage`). Returns a breakdown for the
  token's prefix — quota status, size/count by type, and the largest folders —
  computed **on the fly** (no DB, no usage history).
  - **One pass**: the breakdown is computed in the same recursive listing the
    quota check already runs (type by extension, no per-file MIME lookup);
    `_fluxfiles/`/`_variants/` are excluded. `status` = ok / warning (≥70%) /
    critical (≥90%).
  - **Cache, not DB**: cached per prefix in `_fluxfiles/usage.json` for
    `usage_cache_ttl`s (default 15 min; 0 disables). `?refresh=true` recomputes
    (rate-limited to 2/min). The cache lives under `_fluxfiles/`, so it's excluded
    from its own breakdown.
  - **UI**: a dashboard panel (toolbar button) with a status-coloured quota meter,
    a by-type chart, and a clickable top-folders list that navigates into the
    folder. i18n in all 16 locales.
  - Claims `usage_cache_ttl` / `_warning_threshold` / `_critical_threshold` /
    `_top_folders_count` / `_folder_depth`, forwarded through every token helper.
    Proxied by the Laravel adapter. `quota_limit` stays in the JWT, so a quota
    change applies on the tenant's next token (token-is-config).

## [0.2.29] — 2026-06-20

> Released: core `core-v0.2.24` (Packagist), Laravel `laravel-v0.2.11`,
> WordPress plugin `wordpress-v0.2.10`, Node `@fluxfiles/node` `0.1.6`.

### Added

- **Watermark** (preview protection for content sellers). The on-demand WebP
  endpoint (`/api/fm/img`) can overlay a text or logo watermark **on the fly** —
  the source file is never modified, so there's one source of truth.
  - **Logo is a file**, not DB config: upload a transparent PNG and point
    `watermark_logo_path` at it (re-upload to change). A missing/unsafe logo path
    **falls back to a text watermark** (with `X-FluxFiles-Warning`) — never to a
    clean image. Built on intervention/image v3 + GD (no Imagick); ships a bundled
    DejaVuSans font for text. Watermarked output is cached in `_variants/` keyed by
    config + logo mtime.
  - **Preview-only gating** via `allow_download` (default true). When `false`,
    `list()` withholds `url`/`permanent_url`/`variants` for files and GET presign
    returns `403`, leaving only the watermarked `img_base` — so a preview client
    can't bypass the watermark by grabbing the clean original. Issue a separate
    `allow_download => true` token (e.g. after purchase) for the clean file.
  - Claims `watermark_enabled`/`_type`/`_text`/`_logo_path`/`_position`/`_opacity`/
    `_font_size` + `allow_download`, sanitized/clamped on decode and forwarded
    through every token helper. A non-WebP client, an SVG/animated source, or a
    `?watermark=` override can't make the endpoint hand back a clean image.

## [0.2.28] — 2026-06-20

> Released: core `core-v0.2.23` (Packagist).

### Changed

- **On-demand WebP cache-hit on S3/R2 now 302-redirects** to a presigned URL of
  the cached WebP, so the bucket serves the bytes directly instead of the app
  server reading them back and proxying them (no app egress on repeat views).
  Local disks still serve the cached bytes directly (a local read is cheap).
  New `DiskManager::presignGetUrl()` helper. Verified end-to-end against live S3.

## [0.2.27] — 2026-06-20

> Released: core `core-v0.2.22` (Packagist), Laravel `laravel-v0.2.10`,
> WordPress plugin `wordpress-v0.2.9`, Node `@fluxfiles/node` `0.1.5`,
> SDK `fluxfiles` `0.2.2` (npm).

### Added

- **On-demand WebP** (`GET /api/fm/img`). Extends the existing upload-time variant
  system (fixed thumb/medium/large) with arbitrary on-demand sizes for responsive
  images. Each image entry in a listing gains an **`img_base`** URL; the host
  builds a transform with `FluxFiles.imgUrl(file, { width: 800, quality: 80 })`.
  - First request converts + caches the WebP into the file's `_variants/` dir
    (so the existing delete/trash cleanup invalidates it for free); the cache key
    is mtime-stamped, so a re-upload never re-matches a stale image.
  - **Abuse-bounded**: width is rounded to 100px and clamped to `webp_max_width`,
    quality snaps to `60`/`75`/`80`/`90` — so a single file can only ever spawn a
    bounded number of cache variants (no `?width=801,802,…` growth), without any
    per-request counting.
  - **Content negotiation**: `?format=auto` serves the original to browsers that
    don't accept `image/webp`. **SVG and animated GIFs are never converted.** A
    decompression-bomb guard refuses to decode absurd source dimensions.
  - Claims `webp_enabled` (default true), `webp_max_width` (2000),
    `webp_default_quality` (80), forwarded through every token helper
    (`fluxfiles_token($…, webp: […])`, Laravel/WordPress overrides, Node
    `createToken`). Auth reuses the per-file query-string token pattern
    (`ImageToken`, distinct from the media stream token).

### Security

- `/api/fm/img` reads disk/path from the signed token (never the query), rejects a
  missing/placeholder secret, serves only image files, and forces `nosniff`. A
  stream token can't be used on `/img` and vice versa. Like gated-local media, it's
  a core-standalone / Docker feature (the Laravel/WordPress proxies don't expose it).

## [0.2.26] — 2026-06-20

> Released: core `core-v0.2.21` (Packagist).

### Security

- **Gated media stream hardening** (follow-up to the security review of M4):
  - `/api/fm/stream` now rejects a missing/placeholder `FLUXFILES_SECRET` with
    `500` (consistency with the main API, which is already disabled in that state)
    instead of attempting to verify tokens.
  - Documented the stream endpoint's protections (signed disk/path, realpath
    containment, `local`-`private`-only, forced download + `nosniff` for
    non-inline types) in the Security table, and the deliberate query-string
    token tradeoff (single-file scope + short `stream_token_ttl`; intentionally
    not per-request rate-limited so HTTP Range seeking isn't throttled).

## [0.2.25] — 2026-06-20

> Released: core `core-v0.2.20` (Packagist), Laravel `laravel-v0.2.9`,
> WordPress plugin `wordpress-v0.2.8`.

### Added

- **Configurable presigned-URL lifetime.** The presigned GET-URL TTL on a private
  S3/R2 disk is now settable via `AWS_URL_TTL` / `R2_URL_TTL` (core + Laravel) and
  the `fluxfiles_s3_url_ttl` / `fluxfiles_r2_url_ttl` options (WordPress). Default
  stays **1 hour** (was effectively hardcoded), max 24h. Media files still override
  per tenant with `preview_url_ttl`. The core already honoured the `url_ttl` disk
  key — this exposes it through config/env.

### Docs

- Documented that a selected file's `url` is a presigned link that **expires after
  `url_ttl` (default 1h)** — for saved/embedded content use `permanent_url`
  (public disk or `public_url`/CDN). Added `AWS_URL_TTL` / `R2_URL_TTL` to the env
  table and `.env.example`.

## [0.2.24] — 2026-06-20

> Released: core `core-v0.2.19` (Packagist), Laravel `laravel-v0.2.8`,
> WordPress plugin `wordpress-v0.2.7`, Node `@fluxfiles/node` `0.1.4`.

### Added

- **Media preview hardening + gated local streaming.** Inline video/audio
  preview already existed; this makes it robust and configurable:
  - **Auto-refresh** an expiring presigned media URL: when a `<video>`/`<audio>`
    errors mid-playback the UI silently re-presigns and swaps the source,
    restoring the playhead — so a long video on a private S3/R2 bucket no longer
    403s mid-stream. Retry-capped; static URLs are left alone.
  - **`media_preview`** (bool, default true) toggles inline preview;
    **`preview_url_ttl`** (default 7200s) gives media files a longer presigned
    TTL; **`max_preview_mb`** (default 500) shows a "too large" placeholder +
    download instead of loading a huge player.
  - **Gated local media** (`FLUXFILES_LOCAL_PRIVATE=true`): a local disk serves
    files through per-file `/api/fm/stream` tokens (short-lived, single-file,
    HTTP Range–capable) instead of static URLs, so a `<video>` can't be opened
    without authorization yet still seeks. Production path uses nginx
    `X-Accel-Redirect` (`FLUXFILES_XACCEL`) for zero-copy native Range; PHP
    `fseek` fallback otherwise. New claim **`stream_token_ttl`** (default 3600).
  - All four media claims forward through `fluxfiles_token($…, media: […])`,
    Laravel/WordPress `token()` overrides, and Node `createToken({ mediaPreview,
    … })`. New i18n key `file.too_large_preview` in all 16 locales.

### Security

- The stream endpoint reads disk/path from the *signed* token (never the query),
  realpath-contains the file in the disk root (symlink/traversal guard), serves
  only `local` `private` disks, and forces non-inline types to download with
  `nosniff`. Verified by unit + integration + HTTP e2e tests (Range/206, 416,
  bad/missing token → 403, traversal → 403).

## [0.2.23] — 2026-06-17

> Released: core `core-v0.2.18` (Packagist), Laravel `laravel-v0.2.7`,
> WordPress plugin `wordpress-v0.2.6`, CKEditor 4 `ckeditor4-v0.3.1`,
> TinyMCE `tinymce-v0.3.1`, Summernote `summernote-v0.1.1` (npm).

### Fixed

- **Disk config keys weren't reachable through the adapters.** The core
  consumes `endpoint`, `visibility` and `public_url` on a disk, but the Laravel
  and WordPress adapters didn't surface them — so the S3-compatible
  (MinIO/Spaces), public-disk and CDN/`public_url` flows silently fell back to
  private native-AWS through those adapters.
  - Laravel `config/fluxfiles.php`: `s3` gains `AWS_ENDPOINT` / `AWS_VISIBILITY`
    / `AWS_PUBLIC_URL`; `r2` gains `R2_VISIBILITY` / `R2_PUBLIC_URL`.
  - WordPress: `diskConfigs()` reads the matching options, with new admin
    fields (S3 endpoint/visibility/public_url, R2 visibility/public_url).
- **Core standalone `s3` disk had no custom-endpoint var.** `config/disks.php`
  now reads `AWS_ENDPOINT` (empty = native AWS), so the bundled MinIO / any
  S3-compatible can be targeted without editing the file. `DiskManager` already
  supported the `endpoint` key.
- **Editor pickers dropped `theme` and `disks`.** The CKEditor 4, TinyMCE and
  Summernote plugins now forward both to `FluxFiles.open()`, so an editor can
  match the picker to its light/dark theme and expose multiple disks.

### Added

- **`packages/core/.env.example`** ships with the core package (it loads `.env`
  from the package root), covering the full env set — `FLUXFILES_*`, `AWS_*`,
  `R2_*` — verified to match exactly what the code reads.

### Docs

- Completed the root README **Environment Variables** table: `AWS_ENDPOINT`,
  `AWS_VISIBILITY` / `AWS_PUBLIC_URL`, `R2_VISIBILITY` / `R2_PUBLIC_URL` and the
  four `FLUXFILES_IMPORT_*` defaults were previously undocumented. Laravel README
  gains a cloud-storage env block; editor READMEs document `theme` / `disks`.

## [0.2.22] — 2026-06-17

> Released: core `core-v0.2.17` (Packagist), Laravel `laravel-v0.2.6`,
> WordPress plugin `wordpress-v0.2.5`, Node `@fluxfiles/node` `0.1.3`.

### Fixed

- **Import from URL could not be enabled through the documented token helpers.**
  Every minting helper used a fixed whitelist and silently dropped the import
  claims, so `allow_url_import` (and friends) never reached the JWT — the feature
  only worked if you hand-crafted a raw token. All helpers now forward the six
  import claims:
  - **Core** `fluxfiles_token()` / `fluxfiles_byob_token()` / `fluxfiles_mixed_token()`
    gain an `$import` array param (e.g. `['allow_url_import' => true, 'max_import_mb' => 20]`).
  - **Laravel** `FluxFiles::token()` / `tokenWithByob()` pass the claims through
    the override array.
  - **WordPress** `FluxFilesPlugin::generateToken()` now forwards per-tenant
    claims (it previously dropped `ai_auto_tag` / rate / `variants` too), and a new
    **`fluxfiles_token_overrides` filter** lets sites enable import for the
    built-in shortcode / media button / REST proxy without a custom token caller.
  - **Node** `createToken()` / `createByobToken()` accept `allowUrlImport`,
    `maxImportMb`, `importUrlAllowlist`, `importPath`, `importRateLimit`,
    `importConcurrency`.

### Docs

- New **"Import from URL"** sections in the root, Laravel, WordPress and Node
  READMEs show how to enable the feature per tenant (it's a token claim — nothing
  to install server-side) and document the `FLUXFILES_IMPORT_*` server defaults.

## [0.2.21] — 2026-06-16

> Released: core `core-v0.2.16` (Packagist).

### Changed

- **URL-import size limit is now in MB** for consistency with `max_upload` /
  `max_storage`. The claim `max_import_size` (bytes) → **`max_import_mb`** (MB),
  and the env `FLUXFILES_IMPORT_MAX_BYTES` → **`FLUXFILES_IMPORT_MAX_MB`** (MB,
  default 50). The byte-based names shipped only in 0.2.15 (opt-in, brand new), so
  this is a clean rename rather than a migration.

## [0.2.20] — 2026-06-16

> Released: core `core-v0.2.15` (Packagist), Laravel `laravel-v0.2.5`,
> WordPress plugin `wordpress-v0.2.4`.

### Added

- **Import from URL** (`POST /api/fm/import-url`). The server fetches a public URL
  and saves it like a normal upload — no download-then-reupload. **Opt-in per
  tenant** via the `allow_url_import` claim (default off, so the route is inert
  until enabled). Reuses the upload pipeline (quota, dedup, variants, AI-tag,
  metadata) and adds a dedicated SSRF guard (`SsrfGuard`):
  - blocks loopback / RFC1918 / link-local / CGNAT / cloud-metadata / IPv6
    ULA / IPv4-mapped IPv6, plus decimal/hex IP obfuscation, on the URL **and
    every redirect hop**, with a post-connect IP re-check (DNS-rebinding);
  - streams to a temp file with a hard size cap, magic-byte MIME (never trusts
    the remote Content-Type) with an executable/markup deny-list, SVG denied
    unless `FLUXFILES_IMPORT_ALLOW_SVG=true`.
  - Claims: `allow_url_import`, `max_import_size`, `import_url_allowlist`
    (host globs), `import_path`, `import_rate_limit` (default 10/min, its own
    bucket), `import_concurrency`. UI: a gated "Import URL" toolbar button +
    dialog (16 locales). Proxied by the Laravel and WordPress adapters.
  - The BYOB endpoint SSRF check now shares `SsrfGuard`, gaining the same
    IPv6/CGNAT/mapped-address coverage.

## [0.2.19] — 2026-06-15

> Released: TinyMCE `tinymce-v0.3.0`, CKEditor 4 `ckeditor4-v0.3.0` (npm).

### Added (editor plugins)

- **Native image-dialog integration (the "CKFinder" pattern).** Besides the
  standalone toolbar button, the editor plugins now plug FluxFiles into the
  editor's own Insert/Edit Image dialog:
  - **TinyMCE** registers a `file_picker_callback` (+ `file_picker_types`), so the
    native image/link/media dialog's Source field gets a browse icon that opens
    FluxFiles and fills Source/Alt/Width/Height. Opt out with
    `fluxfiles_image_dialog: false`; a host-provided `file_picker_callback` is
    respected. Verified on TinyMCE 4 and 5.
  - **CKEditor 4** injects a **Browse FluxFiles** button into the Image Properties
    dialog (inline, no popup) that fills URL/Alt/Width/Height. Opt out with
    `fluxfiles: { imageDialog: false }`.
  - **Summernote** has no native browse hook, so its toolbar button remains the
    integration point (documented).
  Both standalone buttons are unchanged. Verified end-to-end with Playwright.

## [0.2.18] — 2026-06-15

> Released: core `core-v0.2.14` (Packagist).

### Fixed

- **Expired-session "Retry" was a no-op.** When the session expired, the load-error
  Retry button just re-ran the same request with the dead token and never re-asked
  the host for a fresh one. Two causes: the token-refresh attempt budget was spent
  by concurrent 401s (each parallel request counted, instead of one per refresh
  cycle), and a manual Retry never reset that budget. Now concurrent 401s coalesce
  *before* counting, and Retry (`retryLoad`) resets the budget, re-requests a token,
  and reloads — recovering once a valid token arrives. A pushed `FM_TOKEN_UPDATED`
  also recovers a broken view. Verified end-to-end (embedded iframe + host refresh)
  with a new Playwright regression test.

### Packaging

- **Ship a `LICENSE` file in every package.** The MIT `LICENSE` lived only at the
  repo root and in a few wrappers, so the published `fluxfiles/fluxfiles` (and
  `wordpress`, `sdk`, `ckeditor4`, `tinymce`, `summernote`) packages carried the
  `license` field but no license text. Added `LICENSE` to all packages and the
  npm `files` allow-lists.

## [0.2.17] — 2026-06-15

> Released: Summernote plugin `summernote-v0.1.0` (npm).

### Added

- **Summernote editor plugin (`@fluxfiles/summernote`).** A new jQuery/Summernote
  adapter, mirroring the CKEditor 4 / TinyMCE plugins: a toolbar button opens the
  FluxFiles picker and inserts the selection (`<img>` for images, `<a>` otherwise)
  via `editor.pasteHTML`, preferring `permanent_url` and warning on presigned
  URLs. Registered via `$.summernote.plugins`; configured with a `fluxfiles`
  options object. The plugin saves/restores the editing range around the modal so
  content lands at the cursor. Ships `plugin.min.js`; a manual test page lives at
  `tests/manual/test-summernote.html`.

## [0.2.16] — 2026-06-14

> Released: core `core-v0.2.13` (Packagist).

### Added (UI)

- **Sidebar folder tree (lazy expand/collapse).** The sidebar is now a real
  file-explorer tree: chevrons open/close branches (lazily fetched and cached),
  the path to the current folder auto-expands, and the current folder is
  highlighted. Replaces the flat ancestor-trail list.
- **Drag a file/folder onto a folder to move it.** Drag a card (or a whole
  multi-selection) onto a folder card or a sidebar tree node to move it there;
  the target highlights on hover, and moving a folder into itself/a descendant is
  rejected. (OS file drops still go to the upload dropzone.)
- **Loading skeleton.** Switching disk/folder shows shimmer placeholders instead
  of a blank flash.
- **Persistent load-error state with Retry.** When a folder fails to load it now
  shows a clear error + a Retry button instead of looking like an empty folder
  once the toast fades. New `error.load_failed`, `error.move_into_self`,
  `common.retry`/`expand`/`collapse` strings added across all 16 locales.

## [0.2.15] — 2026-06-14

> Released: core `core-v0.2.12` (Packagist).

### Changed

- **API keys are now relative to the token `prefix`** (the prefix is the tenant's
  root and stays invisible). For a path-scoped token (`prefix=users/42/`), `list`,
  `search`, `search-folders`, `upload`, `rename`, `move`/`copy`, cross-disk
  copy/move, `restore` and trash listings return keys with the prefix **stripped**
  — on-disk `users/42/reports` comes back as `reports`. Fixes the "phantom root"
  where the breadcrumb/sidebar showed `Root › users › 42 › reports` and a fake
  "Root" sat above the real (prefix) root. Input still accepts relative **or**
  absolute paths (scoping is idempotent), and `url`/`permanent_url` keep the real
  prefixed storage path. **Migration:** if you stored the absolute `key` (with
  prefix) from a scoped token, it is now returned relative — re-derive or
  re-scope. Unscoped tokens (no prefix) are unaffected.

### Added

- **Sidebar folder tree shows the ancestor trail** to the current folder
  (root → … → parent, indented), then the current folder + its children — the
  vertical twin of the breadcrumb. Reuses `breadcrumbs`; no extra API calls.

## [0.2.14] — 2026-06-14

> Released: Laravel adapter `laravel-v0.2.4` (Packagist).

### Fixed

- **Laravel proxy returned 404 for `disk/doctor` and the whole `trash/*` family.**
  The proxy is an explicit route allow-list and these core routes were never
  added, so Bucket Doctor and soft-delete/restore/empty 404'd in proxy mode.
  Added the 6 routes + controller handlers (`diskDoctor`, `trash`, `trashRestore`,
  `trashList`, `trashPurge`, `trashEmpty`), mirroring the core endpoints (same
  permission/validation; BYOB disks registered before the Doctor probes).

### Tests

- The Laravel smoke now **diffs core's `/api/fm/*` route surface against the proxy**
  and fails if a core route isn't proxied (would have caught this gap), plus a
  check that every proxied route maps to a real controller method.

## [0.2.13] — 2026-06-14

> Released: React `react-v0.2.3`, Vue `vue-v0.2.2` (npm).

### Added

- **React/Vue `FluxFile` type now declares `created`** (Unix seconds) alongside
  the existing `modified`. The field was already present at runtime on selection
  payloads and list rows; this just types it so editors autocomplete it. The
  selection examples in both READMEs mention `created`/`modified`.

### Docs / CI

- **Packagist sync lag fixed at the source.** `split.yml` now pings the Packagist
  update API right after the subtree push, so a release shows up immediately
  instead of waiting for the slow periodic crawl. Requires the `PACKAGIST_USERNAME`
  + `PACKAGIST_TOKEN` repo secrets (documented in the README); no-op without them.
- Guide-file review: `.claude/api-map.md` now documents the `/trash/*` routes +
  `/disk/doctor` (it had wrongly said no trash/config routes existed) and notes
  per-tenant config lives in JWT claims; `docs/TEST-PLAN.md` drops a stale FTS5
  reference (FluxFiles has no SQLite).

## [0.2.12] — 2026-06-14

> Released: core `core-v0.2.11` (Packagist), WordPress plugin `wordpress-v0.2.3`.

### Added

- **Search results now show the created date**, consistent with the browse views.
  `searchFolders()` returns `created` for folder hits, and the search result cards
  (files and folders) render the date.

### Changed

- **WordPress adapter requires core `^0.2.11`** (was `^0.2.0`) — like the Laravel
  adapter, so installing/updating `fluxfiles/wordpress` pulls a core new enough
  for the storage-permission fix, per-tenant claims, search sort and created dates
  (the UI the plugin serves comes from that core).

### Tests

- New dedicated `test-search.php` (name/metadata matching, highlight, `created`/
  `size`/`modified` on rows, folder search + `created`, `_fluxfiles`/`_variants`
  exclusion, prefix scoping) and `test-rate-limit.php` (limit enforcement, the
  429 `rate_limited` code, separate read/write buckets, per-user independence,
  the higher per-tenant `rate_read` limit).

## [0.2.11] — 2026-06-13

> Released: core `core-v0.2.10` (Packagist).

### Added

- **A stable `created` timestamp on files _and_ folders, shown in the UI.** Both
  list and grid views now display the created date for files and folders. The
  timestamp is stored as FluxFiles' own metadata (file index + a new `dirs.json`
  map), so — unlike a storage mtime — it's **stable** (doesn't change when a
  folder's contents change) and **works on S3 / R2** too, where prefixes have no
  native timestamp. `list()` exposes `created` on every entry; date sorting now
  keys on `created` (falling back to the live `modified`), which also fixes
  folder date-sorting on S3/R2.

  The folder index (`_fluxfiles/dirs.json`) migrates from a list of keys to a
  `{ "dir/key": <created ts> }` map; the loader still reads the old shape, and a
  reindex backfills `created` for pre-existing files (best-estimated from mtime).
  Folders not created through FluxFiles (e.g. raw S3 prefixes) simply show no
  date until tracked.

## [0.2.10] — 2026-06-13

> Released: core `core-v0.2.9` (Packagist), Laravel `laravel-v0.2.3`.

### Fixed

- **Search results now honour the active sort.** Previously a search rendered its
  matches in raw index order, ignoring the Name/Date/Size selection — so the
  ordering looked random next to the sorted browse view. The picker now sorts
  search results (files and folders) by the chosen key + direction. To make
  Date/Size sorting possible there, the search index now stores each file's
  `size` and `modified`; results from an older index without them fall back to
  name. Run a reindex (`php artisan fluxfiles:seed …` / the indexer) to backfill
  existing files — new uploads carry it automatically.

### Changed

- **`fluxfiles/laravel` now requires core `^0.2.8`** (was `^0.2.0`), so
  `composer require fluxfiles/laravel` pulls a core new enough for the per-tenant
  claims and the folder-date / search-sort fixes instead of leaving an old core
  installed.

## [0.2.9] — 2026-06-13

> Released: Laravel `laravel-v0.2.2`.

### Fixed

- **Laravel adapter no longer fatals when the core is older than 0.2.8.**
  `laravel-v0.2.1` called `FluxFiles\Claims::sanitizeVariants()` — a core 0.2.8
  method — from `FluxFilesManager::token()`, so an install whose `fluxfiles/fluxfiles`
  hadn't been updated crashed with *"Call to undefined method …sanitizeVariants()"*.
  The adapter now passes the `variants` claim through inline (the core re-sanitizes
  it on decode) and reads the `rate_read`/`rate_write` claims defensively (`?? 0`),
  so a version mismatch degrades gracefully instead of 500-ing. The per-tenant
  `ai_auto_tag` / rate / `variants` overrides still require core ≥ 0.2.8 to take
  effect; on an older core they're ignored.

## [0.2.8] — 2026-06-13

> Released: core `core-v0.2.8` (Packagist), Laravel `laravel-v0.2.1`, npm
> `@fluxfiles/node` `node-v0.1.2`.

### Added

- **Per-tenant config claims.** Three settings that used to be server-global can
  now be set **per token**, enforced server-side, each inheriting the server
  default when the claim is unset:
  - `ai_auto_tag` (bool) — turn AI auto-tagging on/off per tenant. The AI
    provider and API key stay server-side; only the on/off switch is per token.
  - `rate_read` / `rate_write` (int, req/min) — per-tenant API rate limits;
    `0` inherits `FLUXFILES_RATE_LIMIT_READ` / `_WRITE`.
  - `variants` (object) — per-tenant WebP variant widths (`thumb`/`medium`/`large`,
    16–8000 px); unset names inherit the `150`/`768`/`1920` defaults.

  Issued via the PHP `fluxfiles_token()` helper, `@fluxfiles/node`'s
  `createToken()` (camelCase `aiAutoTag` / `rateRead` / `rateWrite` / `variants`),
  and the Laravel `FluxFiles::token([...])` overrides. Tokens stay byte-compatible
  across PHP and Node; unset claims are omitted so existing tokens are unaffected.
  The Laravel adapter also gained `rate_limit_read` / `rate_limit_write` config.

## [0.2.7] — 2026-06-13

> Released: core `core-v0.2.7` (Packagist).

### Changed

- **The file manager now sorts by date, newest first, by default** (was name,
  A→Z). With many folders or files it's far easier to scan recent uploads; the
  choice is still user-overridable and remembered per browser. Directory
  listings now also carry a `modified` timestamp where the storage adapter
  exposes one (local does; S3/R2 prefixes don't), so **folders** sort by date as
  well — previously only files had a timestamp.

### Fixed

- **An unwritable storage directory now returns a clear, actionable error**
  instead of a cryptic 500. When the uploads dir isn't writable by the web
  server user, FluxFiles responds with `storage_not_writable` (500), naming the
  path and the remediation. Under Laravel, a bare `fopen()`/`mkdir()` warning was
  being promoted to a fatal `ErrorException` before the core's best-effort lock
  guard could run; the warnings in `acquireIndexLock` and the rate limiter are
  now suppressed and converted to a proper exception. (Field report:
  `fopen(.../_fluxfiles/index.lock): Permission denied`.)

## [0.2.6] — 2026-06-06

> Released: core `core-v0.2.6` (Packagist); npm `fluxfiles` (SDK) `sdk-v0.2.1`,
> `@fluxfiles/react` `react-v0.2.2`, `@fluxfiles/vue` `vue-v0.2.1`,
> `@fluxfiles/ckeditor4` `ckeditor4-v0.2.3`, `@fluxfiles/tinymce` `tinymce-v0.2.2`.

### Added

- **`width` / `height` / `mime` on file listings and the select payload.** Image
  dimensions and MIME type are captured at upload and stored in metadata, so
  listings and the `FM_SELECT` payload expose them directly (no extra `/meta`
  call). Reflected in the React / Vue / SDK `FluxFile` types.
- **`permanent_url` on file listings and the select payload.** A stable,
  non-expiring URL for embedding (local disks, public disks, or any disk with a
  `public_url`); `null` for a private bucket with no public domain. The editor
  plugins prefer it over the presigned `url`, so saved content doesn't embed an
  expiring link.

### Fixed

- **CKEditor 4 & TinyMCE plugins now use the rich callback data.** Inserted
  images use `meta.alt_text` for `alt` (was the filename), detect images by MIME
  (not just extension), and set `width`/`height` to avoid layout shift. Folders
  are skipped. **They also warn when inserting a presigned (expiring) URL** — a
  private-disk URL embedded in saved editor content breaks once it expires; use a
  public disk or `public_url` for editor embedding.

### Docs

- Documented embedding with `permanent_url` vs the presigned `url` — the root
  README gains an "Embedding selected files" section, and the React/Vue selection
  examples prefer `permanent_url` for saved content.

## [0.2.5] — 2026-06-06

> Released: core `core-v0.2.5` (Packagist), WordPress plugin
> `wordpress-v0.2.2` (bundles core 0.2.5).

### Added

- **Trash / Restore (soft-delete).** Deleting a file **or folder** now moves it
  (variants and, for folders, the whole subtree included) into a reserved,
  restorable trash namespace (`_fluxfiles/trash/<id>/` + a `_fluxfiles/trash.json`
  manifest) instead of destroying it. New endpoints `POST /api/fm/trash`,
  `/trash/restore`, `/trash/purge`, `/trash/empty` and `GET /trash/list` (gated
  by the `delete` permission; scoped to the token's prefix/owner). The UI
  soft-deletes everything and adds a **Trash** panel (restore / delete forever /
  empty); restore re-creates metadata and re-tracks the folder index. `/delete`
  stays permanent (purge/API). Storage-resident, no central DB — fits the
  stateless model.

## [0.2.4] — 2026-06-05

> Released: core `core-v0.2.4` (Packagist), `@fluxfiles/node` 0.1.1 (npm),
> WordPress plugin `wordpress-v0.2.1` (bundles core 0.2.4).

### Security

- **The activity log is now scoped to the token's path prefix.** `GET
  /api/fm/audit` previously filtered entries only by user id; it now also scopes
  them to the caller's prefix via `Claims::isPathInScope()` (default-deny for
  out-of-scope or keyless entries) and is gated behind a new **`audit`
  permission** (off by default). Defense-in-depth so a tenant can never read
  another tenant's activity from a shared disk's log.

### Added

- **Activity log panel + filters.** The audit endpoint gained `action` / `from`
  / `to` / `path` / `actor` filters, and the embedded UI has an Activity panel
  (shown when the token holds the `audit` perm) with a "stored in your own
  storage" note for the BYOB trust story.
- **Bucket Doctor.** New `GET /api/fm/disk/doctor` diagnoses an S3/R2 disk
  (reachability, read/write/delete, presigned GET, multipart, CORS, versioning)
  with the disk's own credentials and returns a report plus IAM/CORS remediation
  snippets; checks needing extra permissions degrade to warnings, so it never
  demands more access than FluxFiles itself. An in-app "Bucket health" panel
  surfaces it (write-gated). Built for BYOB onboarding — a host can run it on an
  ephemeral token to validate credentials before issuing a long-lived one.

### Fixed

- **Multipart uploads now record their file key in the audit log** (it was blank
  because multipart requests carry no JSON body to read the path from).

### Changed

- **`@fluxfiles/node` docs (republish).** Clarified that the package only
  *issues tokens* — a running FluxFiles **core service** (the PHP file backend)
  is still required for the tokens to authenticate against. The React / Vue / SDK
  Requirements now separate "core service" from "token minting" (which works from
  any backend). Added an npm badge, a `LICENSE` file, and `sideEffects: false`.

## [0.2.3] — 2026-06-04

> Released: core `core-v0.2.3` (Packagist), `@fluxfiles/react` 0.2.1,
> `@fluxfiles/node` 0.1.0 (npm).

### Added

- **New `@fluxfiles/node` — server-side token SDK.** Zero-dependency Node/TS
  package that mints FluxFiles JWTs (plain + BYOB) from any JS backend
  (Express, Next.js, Nuxt, NestJS), byte-compatible with the PHP core so non-PHP
  apps can issue tokens. `createToken` / `createByobToken` mirror the PHP helpers
  exactly; BYOB credentials use the same HKDF-SHA256 + AES-256-GCM scheme as
  `CredentialEncryptor`. Cross-language tests assert tokens decode in the PHP core
  and BYOB blobs round-trip both ways.
- **`@fluxfiles/react` now works in the Next.js App Router out of the box.** The
  package ships the `"use client"` directive (added via a tsup banner), so
  `<FluxFiles>` / `<FluxFilesModal>` can be imported directly into a Server
  Component. Components were already SSR-safe (they only touch `window`/`document`
  inside effects). A **Next.js** section was added to the React README.

### Security

- **A file's extension is now immutable across relocation.** `rename`, `move`,
  `copy` and the cross-disk variants take a caller-controlled destination
  filename, so they could change a file's extension (e.g. `a.png → a.svg`) and
  bypass the upload `allowedExt` policy, while drifting the stored MIME/variants
  from the real type. Renaming a file now edits the base name only (the
  extension is fixed → `400 ext_changed` on change), and move/copy additionally
  re-check `allowedExt` (`403 ext_not_allowed`) — a scoped token can no longer
  relocate a file out of its allowed types. Directories and extensionless files
  keep whole-name edits.

### Fixed

- **No more flash of raw translation keys on load.** In production the public UI
  could render i18n keys (e.g. `toolbar.upload`) before `/api/fm/lang` resolved,
  because nginx served `public/index.html` statically (`try_files $uri …`) and
  skipped the server-side `window.__FM_LOCALE__` injection. The UI is now routed
  through PHP via exact-match `rewrite` (matching the already-correct Apache
  rule), and the frontend gained defense-in-depth: an `x-cloak` boot overlay
  hides the app until messages are ready, so statically-served pages degrade to a
  brief spinner instead of showing keys.
- **Rename dialog locks the file extension.** The modal shows the extension as a
  locked suffix beside the input; only the base name is editable.
- **Internal directories no longer appear in search.** `_fluxfiles/` and
  `_variants/` (at any depth) are excluded from both file and folder search
  results — previously image-variant folders leaked into folder search.
- **Explicit theme from the host/URL wins over a saved preference.** `?theme=` /
  `FM_CONFIG` `theme` now overrides a stored `localStorage` choice (without
  persisting), so an embed matches the host app; the saved choice resurfaces when
  the host stops forcing a theme.

### Changed

- Added `rename.ext_locked` and `error.ext_changed` strings to all 16 locales.

## [0.2.2] — 2026-06-02

> Released: core `core-v0.2.2` (Packagist), `@fluxfiles/ckeditor4` 0.2.2,
> `@fluxfiles/tinymce` 0.2.1 (npm).

### Added

- **Minified builds for the editor plugins.** `@fluxfiles/ckeditor4` and
  `@fluxfiles/tinymce` now ship `plugin.min.js` (~1.3 KB / ~1.8 KB) alongside the
  readable `plugin.js`, served by the dev router and resolved by jsDelivr/unpkg.
  `npm run build` (esbuild) regenerates them. Mirrors the SDK's `fluxfiles.min.js`.

### Fixed

- **Long folder names in the sidebar tree no longer wrap to two lines.** The
  `tree-item`/`tree-item-child` label now truncates to a single line with an
  ellipsis (`…`) and shows the full name via `title` on hover; the row height
  stays fixed.

### Security

- **Cross-tenant paths now fail closed (403) instead of silently sandboxing.**
  When a token's `prefix` has a parent (e.g. `users/42` → parent `users`), a
  request targeting a sibling tenant under that parent (`users/99/…`) is rejected
  with `403 path_denied` in `scopePath()`/`scopedPath()` — applied to list,
  navigate, and every mutating op — rather than mapping to an empty phantom
  folder. (It was never a leak — `user_1` could never reach `user_2`'s files —
  but the explicit error is clearer and consistent with the metadata endpoints.)
  Relative paths and in-scope absolute keys are unaffected. A flat single-segment
  prefix (`user_1`) has no parent, so `user_2/…` remains indistinguishable from a
  real subfolder and stays sandboxed — use a parented prefix (`users/{id}`) for
  explicit cross-tenant rejection.

### Changed

- **Core runtime-state directory is env-configurable.** `FLUXFILES_STORAGE_PATH`
  (optional; defaults to `packages/core/storage`) lets read-only/immutable
  deployments point the rate-limit state file at a writable volume. Matches the
  Laravel adapter, which already had it.

## [0.2.1] — 2026-06-02

### Changed

- **CKEditor 4 toolbar icon is now an inline SVG**, matching the TinyMCE plugin —
  the same folder glyph as a data-URI SVG instead of a bundled `icons/fluxfiles.png`.
  Drops the PNG file, the sprite-based `icons`/`hidpi` plugin props, and the
  `icons` entry in `package.json`. Both editor plugins are now visually in sync
  and ship no separate image asset.

### Fixed

- **Duplicated network requests when opening the manager (iframe/modal).** The
  standalone page had both Alpine's automatic `init()` call **and** an explicit
  `x-init="init()"` on the same element, so `init()` ran twice → two `message`
  listeners → every `FM_CONFIG` was handled twice, firing `list` + `quota` +
  `lang` twice. Combined with chatty wrappers (React/Vue re-renders sending the
  config 2–3×) this multiplied into the ~4–6× duplicate requests seen in the
  network panel. Removed the redundant `x-init`, and added an **idempotency
  guard** to the `FM_CONFIG` handler so a repeated/identical config no longer
  re-fetches — a real change (token/disk/path/locale/endpoint) still reloads.
  Regression test asserts exactly one `list`/`quota`/`lang` per config even when
  the host sends FM_CONFIG three times.

## [0.2.0] — 2026-06-02

### Added

- **`max_files` — limit the number of files.** New JWT claim `max_files` (token
  param `maxFiles`, `0` = unlimited) caps the **total** user-visible files under
  a prefix; exceeding it returns **413 `too_many_files`** on both the normal and
  chunked upload paths (`QuotaManager::getFileCount()` skips internal
  `_fluxfiles/`/`_variants/`). The SDK/React/Vue/editor `maxFiles` option also caps
  a single drop/selection batch client-side. Wired through every package
  (core/SDK/React/Vue/CKEditor4/TinyMCE/Laravel/WordPress) + the standalone URL
  param `?maxFiles=`. Added `error.too_many_files` to all 16 locales.

### Changed

- **Upload-size option standardized on megabytes.** The JS packages now take
  **`maxUploadMb`** (MB) — matching the server's `max_upload` claim — instead of
  the bytes-based `maxSize`. `maxSize` is kept as a **deprecated alias** (auto
  converted to MB) so existing integrations keep working. The standalone UI now
  **actually enforces** the per-file size client-side (it was a dead option
  before): an oversized file is rejected with a toast before any bytes are sent.
  Standalone URL param `?maxUploadMb=` added.

- **`multiple` option filled in where it was missing.** Laravel `config/fluxfiles.php`
  gains a `multiple` UI default (the `<x-fluxfiles>` component falls back to it),
  and the WordPress `[fluxfiles]` shortcode (`multiple="1"`) + media button
  (`fluxfiles_picker_multiple` option) now support multi-select. SDK/React/Vue/
  CKEditor4/TinyMCE already had it.

- **`fluxfiles_token()` can now set the storage quota.** Added a `maxStorageMb`
  parameter (megabytes; `0` = unlimited) that writes the `max_storage` claim — the
  claim was enforced but the core helper had no way to set it.

### Fixed

- **CI: the SDK wrapper test failed on Linux** with
  `Cannot find module @rollup/rollup-linux-x64-gnu`. A `packages/sdk/package-lock.json`
  generated on macOS had been committed; it pinned only the darwin rollup native
  binary, so `npm install` on the Linux runner skipped the linux one
  ([npm/cli#4828](https://github.com/npm/cli/issues/4828)) and vitest crashed at
  startup. The lockfile is now untracked + gitignored (it isn't needed for a
  published lib), so CI resolves platform-correct optional deps from a fresh
  install. (`react`'s committed lock already lists all platforms; `vue`'s pulls no
  native rollup — both unaffected.)

### Documentation

- README documents the exact **units** for every token parameter — `maxUploadMb`
  and `maxStorageMb` are **MB**, `ttl` is **seconds** (`exp = iat + ttl`), and
  `allowedExt` entries are bare lowercase extensions (no dot). Added a "Token
  parameters & units" reference table and unit annotations across the token,
  JWT-structure, BYOB, and Laravel examples.
- README production-deployment section now documents the **three upload-size
  layers** (nginx `client_max_body_size`, PHP `upload_max_filesize`/`post_max_size`,
  and the JWT `max_upload`), with the nginx example setting `client_max_body_size`
  and a note that S3/R2 chunked uploads bypass `post_max_size`.

## [0.1.3] — 2026-06-01

### Added

- **Minified SDK build.** The `fluxfiles` package now ships `fluxfiles.min.js`
  (~5 KB, ~half of `fluxfiles.js`) alongside the readable source, served by the
  dev router at `/fluxfiles.min.js` and resolved by jsDelivr/unpkg `npm/fluxfiles`.
  `npm run build` (esbuild) regenerates it.

### Fixed

- **Laravel adapter: upload no longer 500s on a missing/null `path`.**
  `FluxFilesController::upload()` passed `$request->input('path', '')` straight
  into `FileManager::upload(string $path)`; Laravel's `input()` default only
  applies when the key is absent, so a present-but-null `path` yielded `null` →
  an uncaught `TypeError` (HTML 500) *before* the extension check. Now disk/path
  are coerced with `(string) (… ?? '')`, and a catch-all `\Throwable` returns a
  JSON error instead of an HTML page. A disallowed type (e.g. a `.zip` not in
  `allowed_ext`) now correctly returns **403 `ext_not_allowed`** instead of 500.

- **Dropping a file outside the dropzone no longer breaks the app.** Only the
  small `.ff-dropzone` prevented the browser default, so a file (e.g. a `.zip`)
  dropped on the grid or anywhere else made the browser open/navigate to the raw
  file, replacing the whole manager. A global `dragover`/`drop` guard now blocks
  that everywhere and treats a drop anywhere in the manager as an upload; drops on
  the dropzone still upload as before. (Server-side extension rejection was already
  correct — disallowed types return a clean 403 on both the normal and chunked
  upload paths.)

## [0.1.2] — 2026-06-01

### Fixed

- **Subfolders were unreachable when the token had a path `prefix`.** `list()`
  returns full prefixed keys (e.g. `user_1/posts`) and the UI navigates with
  them, but `scopedPath()`/`Claims::scopePath()` prefixed again
  (`user_1/user_1/posts`) so every subfolder came back empty — only the root
  showed, and no images loaded inside folders. Prefixing is now **idempotent**: a
  path already inside the prefix is left as-is. The security boundary is intact —
  `..`/`.` are still stripped first and the `/` boundary blocks prefix confusion
  (`user_1` vs `user_10`), so a foreign path is still sandboxed back into the
  user's prefix (verified: `user_1` cannot list `user_2`). New
  `tests/integration/test-prefix-navigate.php` + `Claims::scopePath` cases lock
  this in.

- **Manual editor test pages now load.** `tests/manual/test-ckeditor4.html` and
  `test-tinymce.html` referenced the SDK at `../fluxfiles.js` and their plugin at
  `../../{pkg}/` — both 404'd after the monorepo restructure. They now use the
  absolute `/fluxfiles.js` + `/{ckeditor4,tinymce}/plugin.js` paths, and the dev
  `router.php` serves those sibling adapter packages. README/test docs updated to
  open the pages through the dev server (not `file://`).

### Changed

- **Package publishing now uses independent tags.** CI no longer treats every `v*` monorepo tag as a release for every package. Composer split packages use `core-v*` / `laravel-v*` tags, and npm packages use `sdk-v*`, `react-v*`, `vue-v*`, `ckeditor4-v*`, or `tinymce-v*` so only the changed package publishes.

- **Real upload progress.** The upload bar now shows true byte-level progress via
  `XMLHttpRequest` (`xhr.upload.onprogress`) instead of a coarse file-count
  percentage — so a single large file no longer sits at 0% then jumps to 100%.
  Overall % is `(completed files + current file's byte fraction) / total`, and
  the bar shows the current file name, an `(n/total)` counter, an animated
  spinner, and a "processing" state once bytes are sent but the server is still
  working (e.g. generating image variants). The new XHR path preserves the api()
  401 token-refresh retry and i18n error-code mapping; chunked S3/R2 uploads
  report part-level progress through the same callback.

## [0.1.1] — 2026-05-31

### Security

- **`?lang=` path traversal blocked.** `I18n::isSupported()` gated a locale only
  via `in_array()`/`file_exists()`, so with `FLUXFILES_LOCALE` unset a crafted
  `?lang=../composer` could traverse the lang dir and load an arbitrary `.json`
  into the injected page. A strict `^[a-z]{2,5}$` guard now runs before the
  `file_exists()` check. (The `/api/fm/lang/{code}` REST route was already
  regex-constrained.)
- **Inline-script JSON hardened.** The locale data embedded in the standalone
  page's inline `<script>` now uses `JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT`
  (in `I18n::toJson()` and the `locale`/`dir` encodes), so `<`/`>` become
  `\uXXXX` and can never break out with `</script>`.

### Changed

- **Bulk download is now reachable from the UI.** `bulkDownload()` existed but
  had no button wired to it. Added a "Download" action to the desktop toolbar,
  the mobile "more" menu, and the mobile bottom bar; `bulkDownload()` now skips
  folders (which have no direct URL).

### Documentation

- README: new "Uploading multiple files" guide (drag-drop / multi-select dialog,
  sequential upload, vs the picker's `multiple` option); corrected the
  `FM_SELECT` payload fields (no `mime`); added the `GET /api/fm/search-folders`
  route; expanded the Testing section (Playwright browser e2e, wrapper vitest,
  pack-smoke, Docker).

### Tests

- Playwright browser e2e expanded to 13 cases incl. multi-select (`FM_SELECT`
  array) and bulk delete/move/download; new `I18n` traversal-rejection +
  inline-script-safety cases.

## [0.1.0] — 2026-05-30

First public release. FluxFiles is a standalone, embeddable PHP file manager: a
zero-build frontend plus a stateless PHP API that any host app can embed by
iframe or SDK, with framework adapters for Laravel, WordPress, React, Vue/Nuxt,
CKEditor 4, and TinyMCE.

> The `0.1.0` tag re-baselines the project for its first public release. Earlier
> internal `1.x` tags predate this versioning and are not part of the public
> release line.

### Core file manager

- **File operations** — list, upload, download presign, rename, move, copy,
  delete, mkdir, and cross-disk copy/move.
- **Multi-storage via Flysystem v3** — Local, AWS S3, and Cloudflare R2. R2/MinIO
  endpoints are treated as path-style S3.
- **Cursor-based pagination** — `GET /api/fm/list?limit=&cursor=` returns
  `{ items, next_cursor, total }`; omitting `limit` keeps the legacy flat array.
  The UI auto-pages with a "Load more" control.
- **Image processing** — WebP variants (thumb/medium/large) generated on upload,
  plus inline crop with aspect-ratio presets (replace original or save as copy).
- **Duplicate detection** — SHA-based hash index; stale/system-path entries are
  self-healed instead of surfacing phantom duplicates.
- **Optional AI tagging** — Claude / OpenAI-compatible vision providers, auto-tag
  on upload or on demand; tags feed search.
- **Internationalization** — 16 locales with RTL support and CSS logical
  properties; locale passthrough from the SDK and every adapter.
- **Zero-build UI** — Alpine.js + htmx standalone frontend served from
  `packages/core/public`.

### Auth & security

- **JWT (HS256, firebase/php-jwt v7)** with claims for permissions, disks, path
  prefix, upload size, allowed extensions, storage quota, `owner_only`, and BYOB
  disks. HS256 secrets must be ≥ 32 bytes.
- **Centralized enforcement** — disk access, permissions, path scoping
  (`Claims::scopePath()`), `owner_only` (enforced at folder level too via
  `assertOwnsTree`), upload-size, and extension checks live in one place.
- **BYOB (Bring Your Own Bucket)** — storage credentials are AES-256-GCM encrypted
  in the JWT and decrypted only at runtime; never exposed. BYOB endpoints are
  SSRF-guarded (loopback/private/reserved IPs and the cloud metadata address are
  rejected) and local BYOB disks are refused.
- **Upload hardening** — served uploads carry `X-Content-Type-Options: nosniff`,
  a sandbox CSP, and attachment disposition for HTML/SVG/XML; path-traversal is
  blocked. Uploads cannot write into the internal `_fluxfiles/` / `_variants/`
  namespaces.
- **CSRF / origin checks** on mutating requests, with a same-origin fallback when
  `ALLOWED_ORIGINS` is unset.
- **Rate limiting**, **audit log**, and **storage quota** per user.

### Storage-backed metadata

- Metadata travels with user storage — no central database. Local disks use
  sidecars under the protected `_fluxfiles/meta/{key}.json` namespace (so a
  user-uploaded `*.meta.json` can never collide), with legacy `{file}.meta.json`
  sidecars migrated on read. S3/R2 use object metadata. Indexes live in
  `_fluxfiles/index.json` (search), `_fluxfiles/dirs.json` (folder search), and
  `_fluxfiles/audit.jsonl` (audit).

### Adapters

- **Laravel** — service provider, facade, publishable config, route proxy, Blade
  component, JWT middleware, and a `php artisan fluxfiles:seed` command to index
  pre-existing directories.
- **WordPress** — plugin with settings page, `[fluxfiles]` shortcode, editor media
  button, REST proxy at `/wp-json/fluxfiles/v1/`, and a `wp fluxfiles seed`
  WP-CLI command.
- **React** — `<FluxFiles>`, `<FluxFilesModal>`, and the `useFluxFiles` hook.
- **Vue 3 / Nuxt** — component + composable, including `onTokenRefresh`.
- **CKEditor 4** and **TinyMCE** — editor integrations.
- **Browser SDK** — `FluxFiles` global that manages the iframe modal and the
  `postMessage` protocol (`FM_READY` → `FM_CONFIG`, `FM_SELECT`, token refresh,
  commands, events, close).

### Tooling & tests

- **Core PHP** — unit/integration suites plus an API e2e script and an env-gated
  live S3/R2 test (MinIO/AWS/R2).
- **Browser e2e (Playwright + chromium)** — render/auth smoke and full UI
  interaction coverage: upload, folder create + breadcrumb navigation, search,
  dark-mode toggle, delete, inline crop (save-as-copy), single-pick `FM_SELECT`,
  multi-select (`multiple:true`) returning an `FM_SELECT` array, and bulk
  operations (multi-select delete + move + download).
- **Wrapper tests** — vitest for the JS adapters, stubbed-PHP smokes for
  WordPress/Laravel, and a pack-&-install smoke that typechecks published
  tarballs.
- **Docker** — dev/test image (PHP 8.1–8.4 matrix), production image
  (nginx + php-fpm), and a compose stack with MinIO.
- **CI** — GitHub Actions across core PHP, API e2e, live S3 (MinIO), wrappers,
  browser e2e, pack-smoke, and the production Docker image.

### Requirements

- PHP **8.1+** across `core`, `laravel`, and `wordpress`.
