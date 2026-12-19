# Activation UX: one command, modules that survive a redeploy, an operator licence panel

> Status: **design** (2026-12-11), part of the 2.0 plan (phase 2b). Free/core: it covers
> the core CLI, where modules are installed and a core UI panel. It is not about any paid
> module's own design. WordPress is out of scope here: the Pro add-on keeps its licence field.

## Problem

After buying, an operator has to get three separate steps right ([ACTIVATE.md](../guides/ACTIVATE.md)):

1. **Install the module** with the CLI. `composer require fluxfiles/share` fails, and ACTIVATE.md calls this the most common wrong first step.
2. **Put the key** in `FLUXFILES_LICENSE_KEY` and restart PHP-FPM or the container. A line break inside the long key breaks it.
3. **Turn the feature on** in the token (an `allow_*` claim or an `edition` preset).

Nothing links the three, and the UI never says which one is missing.

There is a second trap. Modules install under `vendor/` by default, so the next `composer install` or the next Docker image removes them and the routes answer `501 module_not_installed`. The fix (`update --all` in the deploy hook, or `FLUXFILES_MODULES_PATH`) is only in the docs.

## Decisions

### 1. A persistent data directory, and modules installed in it

`DataDir::path(array $env, string $coreRoot): ?string` returns the first match:

1. `FLUXFILES_STORAGE_PATH`, when it is absolute. This is already the runtime-state directory of the standalone server and the Docker image (`/app/packages/core/storage`, the volume the guide tells you to mount).
2. When core is a Composer dependency: `<project>/storage/fluxfiles`, if `<project>/storage` exists. That is Laravel's convention and the Laravel adapter's default `storage_path`.
3. Standalone (git clone, release zip, Docker): core's own `storage/`.
4. Otherwise `null`: a Composer project with no `storage/` and no `FLUXFILES_STORAGE_PATH`.

**Modules install to `<data dir>/modules/<module>`** unless `FLUXFILES_MODULES_PATH` is set, which still wins. When `DataDir::path()` is `null`, the install falls back to today's vendor location and prints the one line to add (`FLUXFILES_MODULES_PATH=…` or `FLUXFILES_STORAGE_PATH=…`).

**Search order** for the autoloader, `isInstalled()` and `fluxfiles about`:
1. `FLUXFILES_MODULES_PATH`;
2. `<data dir>/modules`;
3. the host vendor;
4. core's vendor.

Existing installs under `vendor/` keep working. The next `update` writes the new location, and because it comes earlier in the order, it wins. Nothing is moved or deleted automatically.

The data directory must not be web-served:
- the standalone `router.php` and the stock nginx config already deny `/storage/`;
- Laravel's `storage/` is outside `public/`;
- `fluxfiles doctor` warns when `<data dir>/modules` answers over HTTP. This reuses the existing guard-file probe idea.

Laravel's service provider registers `<storage_path>/modules` with `ModuleAutoloader`, so the runtime searches the same place the CLI wrote to, even when `FLUXFILES_STORAGE_PATH` is not in the environment.

### 2. `fluxfiles activate`: one command for steps 1 and 2

```
fluxfiles activate            # paste the key at the prompt (kept out of shell history)
fluxfiles activate - < key.txt
fluxfiles activate --no-install
```

It runs these steps in order, and stops at the first failure without changing anything:

1. Read the key: a prompt with echo off, or stdin with `-`. Strip all whitespace (a wrapped paste is fine). A key passed as an argument is refused, because it would land in the shell history and process list.
2. Verify the key **offline**: signature and paid edition, and the key must still enable modules here.
   - A subscription key past its grace window is refused.
   - A perpetual key past its term is accepted with a warning: the modules it covers keep running, and updates stop (`update` then serves the newest build inside the update window, as today).
   - A key that does not verify is refused with the reason: bad signature, missing `ext-sodium`, or free edition.
   - Nothing is sent to the network in this step.
3. Store the key as the **activated key**. This uses the existing `LicenseKeyFile` format and its atomic, 0600/0640 store, at `<data dir>/license/license-refresh.json` (or `FLUXFILES_LICENSE_FILE`), with `"anchor": "self"`.
4. Unless `--no-install` is given, run the same code as `update --all`: install every module the key includes, with signed manifests and checksums as today.
5. Print step 3 for this licence. This is a token snippet with the `edition` preset and the claims it sets, which differ per platform (PHP helper, Node, Python, Laravel). It also prints `fluxfiles license status`.

**Precedence of key sources** (`LicenseManager::fromEnv()`):

| `FLUXFILES_LICENSE_KEY` | Key file | Key used |
|---|---|---|
| set | anchored to it, and newer | the file's key (today's refresh overlay, unchanged) |
| set | anything else | the env key (today) |
| empty | `"anchor": "self"`, verifies | **the activated key** (new) |
| empty | missing, corrupt, or anchored to some env key | none: free edition (today) |

- An operator who sets the env key wins at once, as today.
- `activate` warns when an env key is already set and differs from the key being activated, because the env key will keep winning.
- `fluxfiles license refresh` and the opt-in auto refresh also work from an activated key. The base key becomes the file's key, and a newer key is stored with `"anchor": "self"`. The rules stay strictly newer and never an earlier expiry.
- `license status` and `about` report `Source: activated`.

The runtime stays offline. The read adds one `stat()` per call, memoised on (path, inode, mtime, size), so a key verification happens only when the file changes. This is the same memo as the overlay.

**Security**
- The file holds a key that verifies against the embedded public keys, so writing it needs a shell on the server, as `.env` does. A forged key does not verify.
- It sits in the data directory, which is not web-served (§1).
- The WordPress build still ships neither `LicenseKeyFile` nor `LicenseRefresh` (`check-wp-dist.php` enforces this).

### 3. Operator licence panel in the UI

A new route, **`GET /api/fm/license/status`**, is for the operator only. It requires the `audit` permission **and** an unscoped token (empty `prefix`), the same gate as audit verification. Any other token gets `403 forbidden`.

It answers:

```json
{
  "edition": "studio", "status": "active", "expires": 1827000000, "source": "activated",
  "sodium": true, "modules_path": "storage/modules", "modules_path_persistent": true,
  "modules": [
    {"id": "share", "licensed": true, "installed": true, "version": "1.5.3",
     "claim": "allow_share", "token_allows": false, "next": "token"},
    {"id": "ocr", "licensed": true, "installed": false, "next": "install"}
  ]
}
```

- `next` is the step that is missing: `key`, `install`, `token`, or `null` when the module is ready.
- An `engine` step (a module whose engine, such as ClamAV or Presidio, is not configured) needs a self-check that modules do not have yet. It is left for the versioned module contract (phase 3.4).
- The response never contains the key, a path outside the install, or any secret.
- The shape is shared with the CLI's `license status --json` through one builder, `LicenseStatus::build()`.

**UI:** the panel appears in the usage dashboard's licence banner when the token passes the gate. It is never shown to an embedded end user, because their tokens are scoped or lack `audit`.
- One row per module, with a status chip.
- For a missing step: the command to copy (`fluxfiles activate`, `fluxfiles update <m>`), or the claim to add to the token.
- New strings in all 16 locales.
- **Laravel** proxies the route.
- **WordPress** does not register it: the free plugin ships no modules, and Pro has its own licence screen. That is the reason recorded in the route manifest. The UI shows nothing when the route is missing.

### 4. Paste the key in the panel (added 2026-12-18)

PHP and Laravel operators had no field to paste a key: the CLI was the only way. The panel now has one.

- **Route:** `POST /api/fm/license/activate`, body `{license_key}`. Same gate as the panel (`audit` permission and an unscoped token), its own rate bucket (`license_activate`, 5 per minute), audit action `license_activate` with only `edition=…` as detail. The audit entry's path stays empty on purpose: the body field is the key.
- **Same rules as `fluxfiles activate`:** `LicenseKeyFile::activate()` verifies offline and stores it as the activated key. The answer is the edition and warnings, never the key: this request's licence was resolved before the key existed (`RequestLicense` is per request on purpose), so the UI reads `/license/status` again. The UI clears the field before the request is sent and keeps the key nowhere else.
- **A change to the security note in §2:** writing the key no longer needs a shell on the server, only an operator token. A forged key still does not verify, so the worst case is an operator swapping one valid licence for another, which an operator who can purge the audit log can already do harm with. `FLUXFILES_LICENSE_UI_ACTIVATE=false` restores the shell-only rule.
- **Not in the request path:** installing modules. That downloads code the server will run, so it stays a CLI step (`fluxfiles update --all`); the panel says so after a successful activation.
- **`ui_activate`:** the status answer says whether to offer the field (the route exists and the opt-out is not set), so a host that proxies the status but not the new route shows no field instead of one that fails (Laravel computes it from the installed core's manifest).
- **WordPress** does not register the route (Pro has its own licence screen).

## Rollout

Three PRs, each with tests that fail without the change. They can ship in a 1.x minor because the behaviour is additive.

1. `DataDir` and the new module location.
   - Tests:
     - the path for each layout (standalone, Composer with and without `storage/`, Laravel, `FLUXFILES_MODULES_PATH`);
     - the old location is still found;
     - the new location wins;
     - Laravel registers its base.
   - Docs: ACTIVATE.md "Where the module is written".
2. `fluxfiles activate`, the `"anchor": "self"` source and refresh from it.
   - Tests:
     - refusals (argument key, bad signature, free edition, a subscription past grace) and acceptance of a lapsed perpetual key;
     - store and read back;
     - each precedence row;
     - refresh with an activated base;
     - memoised verification;
     - the key never printed.
   - Docs: ACTIVATE.md is rewritten around "run `fluxfiles activate`, then allow the feature in the token". The `.env` path remains documented for those who prefer it.
3. `LicenseStatus` builder, the route, the UI panel and the Laravel proxy.
   - Tests:
     - the gate (scoped token, no `audit`, framed end-user token all refused);
     - `next` for each case;
     - no secret in the output;
     - a browser test of the panel;
     - the i18n guard.

## Out of scope

- WordPress: the Pro add-on keeps its licence field and Share/Intake toggles. Which other modules Pro should carry is a separate product decision.
- `edition: 'auto'` (a token preset that follows the server's licence) was proposed in the same review and not taken. It can come later on top of `LicenseStatus`.
- Online activation (an account login instead of pasting a key): it would need a server-side account system, against the stateless/offline-licence design.

### 5. One switch for the token claims (added 2026-12-19)

The third step (the module's `allow_*` claim in the token) meant editing every place that mints a token. A buyer who just paid for `studio` still had to know which claims to add.

- **`FLUXFILES_DEFAULT_EDITION`** (`pro`, `studio`, …) is the site default for the `edition` option. `TokenBuilder::defaultEdition()` reads it; `fluxfiles_apply_edition_preset()` (the PHP helper) and the Laravel adapter fall back to it when the call names no edition.
- **It is mint-side only.** Core never reads it while validating a request, so it cannot widen a token that was already issued, and an embedded end user's token is exactly what the host minted. The licence still gates every module, so the variable cannot turn on a module the key does not include.
- **Order of precedence is unchanged:** claims the token sets, then the call's `edition`, then the site default, then the role preset.
- **A typo throws at mint time**, like an unknown `edition` argument, instead of minting a token with none of the tier's claims.
- Node, Python and WordPress build tokens through their own options and do not read it (WordPress Pro has its own licence screen).
- **Panel:** for a module whose only missing step is the token, the hint adds "Or for every token: `FLUXFILES_DEFAULT_EDITION=<edition>`" when the licence is not free.

### 6. Auto refresh stays opt-in, but a monthly key no longer lapses silently (added 2026-12-19)

A monthly key stops its modules at `expires` + 7 days of grace unless somebody pastes the next one. `fluxfiles license refresh` (cron) or `FLUXFILES_LICENSE_AUTO_REFRESH=true` prevent that, but an operator had no way to learn about either.

- **Default stays off.** The refresh phones home, and a self-hosted product that starts calling out on its own after an upgrade breaks the promise the docs make. The cost of off is the lapse, which the next point addresses.
- **The panel says so.** `GET /license/status` gains `refresh: {subscription, auto, off}`. When the key is monthly, auto refresh and the kill switch are both unset, and 14 days or fewer remain (or it lapsed), the panel shows one note naming the cron and the opt-in.
- **mod_php and CGI are covered.** They cannot flush the response before shutdown work, so the opt-in used to do nothing there. It now runs the same attempt with a 3 s call timeout (the usual 5 s is for a visitor who has already got the response). One visitor per 6 h window can wait up to 3 s, only in the last week of a monthly key. `php -S` and the CLI never run it.

