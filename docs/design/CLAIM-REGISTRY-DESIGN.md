# Claim registry: every JWT claim defined once, and one licence per request

> Status: **proposed** (2026-12-11). Part of the 2.0 plan (phase 3, item 7). Follows [MODULE-CONTRACT-DESIGN.md](MODULE-CONTRACT-DESIGN.md), which left "`Claims` narrowing" to this item.
> Free/core record. It lists which claims belong to which paid module (that is already public in `docs/reference/CONFIG.md` §2.13), but nothing about a module's own design.

## Problem

### 1. A claim is written down in up to seven places

A claim's name, type, default, sanitizer and owning module are spread over hand-kept lists that already disagree:

| Where | What it holds | Size |
|---|---|---|
| `Claims` properties + docblocks (`api/Claims.php` 11–423) | property, PHP type, default | ~110 properties |
| `Claims::fromJwtPayload()` (788–989) | raw name → property, cast, clamp, sanitizer | 121 distinct `$payload->` names |
| `Claims::isAllowed()` (1059–1084) | which `allow_*` names a gate may ask about | 18 cases |
| `ModuleRegistry::UI_CLAIMS` (135–145) | module → claim that shows its UI | 9 |
| `LicenseStatus::MODULE_CLAIMS` (24–38) | module → claim (sso → `null`) | 13 |
| each paid module's `claim()` | module → claim (private repos) | 13 |
| `docs/reference/CONFIG.md` §2 | name, type, effective default, notes | all |

`fm.js` keeps its own copy of the UI-facing subset (`proGate` pairs at 4504–4505 and 4566–4588, `_tokenPayload().<claim>` reads).

The drift is already visible:
- `pro_hints`: the comment at `Claims.php` 959–961 says "Default TRUE (opt-out)", the code and CONFIG.md say `false` (since core 1.8.2).
- `allowOptimize`'s docblock (170) calls it the "(paid) Optimization module"; it has been free/core for a while.
- The module → claim pairing is typed four times in core (`isAllowed`, `UI_CLAIMS`, `MODULE_CLAIMS`, `fm.js`). Adding a module means touching all four, and `test-license-status.php` only pins one of them against `ModuleRegistry::ids()`.

**Nine copies of one URL check.** `preg_match('#^https?://#i', …)` appears for `terminal_pty_url` (854), `pdf_tools_url` (857), `office_url` (866), `esign_url` (869), `share_base_url` (879), `intake_base_url` (886), `webhook_url` (896) and the share/intake brand `logo_url`/`link_url` (540, 544). Two stricter variants sit next to them: `sanitizeNotifyAppUrl()` (742: ≤ 2048 chars, no whitespace/control/quote/angle bracket) and `sanitizeLogoUrl()` (768: `https` only). The lax copies accept any trailing junk after `https://`, unbounded length, and `(string)`-cast a non-string (an array becomes `"Array"` plus a warning). `NotifySupport.php:151` has a tenth copy for a config value.

**The CONFIG guard reads source text.** `tests/unit/test-config-doc.php` greps `Claims.php` for `$payload->([a-z_0-9]+)` (line 29). `sanitizeBrandFields()` (516–520) stays verbose only so the grep still sees each name. The check runs one way: a CONFIG.md row for a claim that no longer exists is never flagged.

### 2. The licence is rebuilt on every gate

`ModuleRegistry::license()` (66–83) is "resolved per call, never cached". The default path is `LicenseManager::fromEnv()`, which costs this on each call when a key is set:
- one `clearstatcache` + `stat` of the key file (`LicenseKeyFile::resolve()`, memoised by inode/mtime/size);
- base64url and JSON decoding;
- one Ed25519 `sodium_crypto_sign_verify_detached`.

In WordPress it is `apply_filters('fluxfiles_license')`, which runs whatever FluxFiles Pro does. Call sites: 41 in core `api/`, 6 `ModuleRegistry::license()` plus **18 direct `LicenseManager::fromEnv()`** in Laravel (17 in `FluxFilesController`, 1 in `FluxFilesManager:890`), and 24 in WordPress `FluxFilesApi`.

Calls per request, counted from the code (core standalone):

| Request | `license()` calls | Where |
|---|---|---|
| `GET /list`, no module installed | 0 | `wire()` short-circuits on `installed('versioning')` |
| `GET /list`, all modules installed, token with `allow_webhooks` + `webhook_url` | 2 | `FileManagerFactory` 82, 148 |
| `POST /upload`, `allow_virus_scan` + `allow_dlp_scan`, one text file | 4 | + the scanner closures 113, 126 |
| `POST /extract` of N entries, same token | **2 + 2N** | closures run per entry (`FileManager` 4864, 4880); `zip_max_files` defaults to 10 000, so up to 20 002 verifies |
| A module route (`GET /versions`) | 3 | + the handler's own `require()` |

The scanner hot loop is the cost that matters. The other problem is consistency:
- one request can see two licences (a key file rewritten mid-request, or a resolver that changes its answer);
- the 18 Laravel `fromEnv()` sites ignore `setLicenseResolver()`, so a host resolver would govern some Laravel routes and not others.

`PublicContext` already resolves the licence once per request (`$license`, `standalone()` line 102), so the public side has the right shape and the authed side does not.

## Decision

### 1. `FluxFiles\ClaimRegistry`: one table

A `final` class in `api/ClaimRegistry.php` holds a `private const TABLE`, one row per raw claim name. It is a const array, so opcache keeps it, it ships unchanged in the WordPress build, and it has no I/O.

```php
//  raw name            => [property,         type,     default, sanitizer,          module,             ui]
'allow_share'          => ['allowShare',      'bool',   false,   'bool',             'share',            true],
'share_url_ttl'        => ['shareUrlTtl',     'int',    60,      ['clamp_or', 10, 300, 60], 'share',     false],
'share_base_url'       => ['shareBaseUrl',    'string', '',      'http_url',         'share',            false],
'terminal_pty_url'     => ['terminalPtyUrl',  'string', '',      'http_url',         null,               true],
'notify_to'            => ['notifyTo',        'list',   [],      ['email_list', 5],  ['share', 'intake'], true],
'allow_chmod'          => ['allowChmod',      'bool',   true,    'bool',             null,               true], // + rule R1
'watermark_text'       => ['watermark',       'group',  null,    'group:watermark',  null,               false],
```

| Column | Meaning |
|---|---|
| raw name | The JWT claim, snake_case. Unique key. |
| property | The `Claims` property it lands in. Several rows may share one for a **group** (below). |
| type | `bool`, `int`, `float`, `string`, `list`, `map`, `group`. Must match the property's declared type (test). |
| default | The property's value when the claim is absent. This is not the effective default: `0` = "inherit 7200" stays in the consumer and in CONFIG.md. |
| sanitizer | An id from the closed vocabulary in §2, optionally with arguments. |
| module | The paid module(s) that read it, or `null` for free/core. |
| ui | `fm.js` reads it from the token, either directly or as a `proGate` claim. |

Accessors (all static, pure):
- `get(name)`, `names()`;
- `forModule(id)` (every claim a module reads);
- `moduleGate(id)` (the one `allow_*` row whose `module` is that id, or `null`: sso);
- `uiModuleGates()` (module → gate where `ui` is true; this replaces `UI_CLAIMS`);
- `isGate(name)` (any `bool` row named `allow_*`).

Rules a table cannot express stay as code in `fromJwtPayload()`, named and tested, and the table marks the affected rows:
- **R1**: `allow_chmod` absent defaults to `!owner_only`.
- **R2**: `srcset_widths` is clamped to `webp_max_width`.
- **R3**: a watermark forces `allow_download = false`.
- **Groups**: `watermark_*`, `share_brand_*`, `intake_brand_*`, `byob_disks` (decrypted with the secret) and `webhook_secret_enc`/`webhook_secret` (two properties) are assembled by named group builders that the table's rows point at.

Claims documented in CONFIG.md that `Claims` never reads go in a second const, `NOT_DECODED`, so the doc guard can run both ways:
- `iat`, `exp`, `jti`, `t`: read by `JwtMiddleware`;
- `wp_cap`: WordPress only;
- `role`, `edition`: mint-time presets.

### 2. `FluxFiles\ClaimSanitizer`: the shared sanitizers

`api/ClaimSanitizer.php` holds the vocabulary:
- `bool`, `uint`, `clamp(lo,hi)`, `clamp_or(lo,hi,dflt)`, `enum([...])`;
- `http_url`, `https_url`, `hex_color`, `plain_text(n)`, `lower_list`;
- `enum_list(vocab)`, `email_list(n)`, `domain_list(n)`, `locale`, `zone`;
- `custom:<method>` for the one-offs (`variants`, `dlp_entity_types`, `dlp_scan_extensions`, `retention_rules`).

**One URL sanitizer.** `ClaimSanitizer::httpUrl($v, bool $httpsOnly = false)` replaces all nine copies. `brand_logo_url` uses the `https` form, and `NotifySupport.php:151` calls it too. In 1.x it reproduces today's rule exactly: trim, then the `^https?://` prefix check. It changes behaviour once, in core 2.0, to the `notify_app_url` rule:
- the value must be a string, ≤ 2048 chars;
- no whitespace, control characters, quotes, `<`, `>` or backslash;
- `{` and `}` stay allowed for the `{url}` placeholder.

These values reach an iframe `src`, an `href` or an outbound POST, so a single strict rule is the right end state. It is a visible change (a URL with a raw space stops working), so it lands in a major release, with a CHANGELOG line.

`Claims::sanitize*()` statics stay public as one-line wrappers, because modules and adapters may call them.

### 3. Consumers read the registry

- **`Claims::fromJwtPayload()`**:
  1. builds the constructor arguments (`sub`, `perms`, `disks`, `prefix` with `assertSafePrefix`, …) from their rows;
  2. loops `TABLE` for the scalar rows: `$c->{$prop} = ClaimSanitizer::apply($spec, $present, $payload->{$name} ?? null)`;
  3. runs the group builders, then R1–R3.

  Absent means `!isset($payload->{$name})`, which is what both `isset ? … : dflt` and `?? dflt` do today.
- **`Claims::isAllowed($name)`** returns `ClaimRegistry::isGate($name) ? $this->{prop} : false`. Unknown names stay denied. This adds `allow_url_import`, `allow_presign_put` and `allow_chunk_upload`, which no caller passes today: the one deliberate widening, pinned by a test.
- **`ModuleRegistry::unavailableFor()`** iterates `ClaimRegistry::uiModuleGates()`. `UI_CLAIMS` is deleted (it is private).
- **`LicenseStatus::build()`** reads `ClaimRegistry::moduleGate($id)`. `LicenseStatus::MODULE_CLAIMS` is a public const, so it stays through 1.x, `@deprecated`, and a test asserts it equals the derived map. It is removed in 2.0.
- **`ModuleRegistry::require()`** keeps asking the module for `claim()`, because the module owns its contract. A claim missing from the registry is denied by `isAllowed()`, as today.
- **New `Claims::value(string $name): mixed`** reads a claim by its raw name through the registry. Modules can move to it, through `ModuleHost::claims()`, before 2.x narrows the property surface.

### 4. `Claims` stays source-compatible for 1.x

Laravel's `FluxFilesController` and WordPress's `FluxFilesApi` read `$claims->allow*` and URL properties directly (14 sites each), and every module reads `Claims` properties. So in 1.x:
- every property keeps its name, declared type and default, as a real declared property: no `__get`, which would break static analysis and by-reference reads;
- the positional constructor stays;
- `fromJwtPayload(object, string)` keeps its signature;
- the public `sanitize*()` statics stay.

Making the properties `readonly` or replacing them with `value()` is a 2.x decision, taken after modules have moved to `ModuleHost` (MODULE-CONTRACT stage 2).

### 5. `RequestLicense`: one licence per request, no static cache

```php
final class RequestLicense
{
    public function __construct(?LicenseCheckInterface $fixed = null) {}
    /** ModuleRegistry::license() on the first call, the same object after. */
    public function get(): LicenseCheckInterface {}
}
```

- **It is an instance on the request's object graph, never a static.** It sits beside `Claims`:
  - core: `RouteContext::$license` (a new optional constructor argument, last);
  - `FileManagerFactory::wire(…, ?RequestLicense $license = null)` and `webhookDispatcher(…, ?RequestLicense $license = null)`;
  - `ModuleHost::license()`;
  - `PublicContext`, which already holds one.

  Under Laravel Octane or RoadRunner it is garbage-collected with the request, so it cannot carry a licence into the next one. There is no fingerprint or TTL logic to get wrong.
- **The scanner closures capture it.** The gate still runs inside the callback, lazily, per scanned file (`ModuleRegistry::require('virus', $license->get(), $claims)`), so the fail-closed contract in `FileManagerFactory`'s docblock is unchanged. Only the Ed25519 verify is shared. The extract above drops from 2 + 2N verifies to **1**, and every row in the Problem table to ≤ 1.
- **`setLicenseResolver()` is consulted on the first `get()` of each request.**
  - A resolver installed at boot (WordPress: `plugins_loaded`) or changed between requests takes effect on the next request.
  - A resolver that throws yields `NoLicense` for the rest of that request only. That is fail-closed and consistent: one request never mixes licences.
  - A resolver change in the middle of a request is not seen. That is intended, and documented.
- **`ModuleRegistry::license()` stays uncached** and keeps its docblock promise. The CLI (`bin/fluxfiles`) and `AboutInfo` resolve the licence once per run and need no scope.
- **Laravel**: bind it with `$app->scoped(RequestLicense::class)`, which Octane flushes per request. It is not a controller property, because Laravel caches controller instances on the route, and those survive across Octane requests. The 18 direct `LicenseManager::fromEnv()` calls become `$license->get()`, so a host resolver now governs every Laravel route.
- **WordPress**: one `RequestLicense` per REST dispatch in `FluxFilesApi`, in place of its 24 `license()` calls. Pro's `fluxfiles_license` filter then runs once per request instead of once per gate.

**Rejected: a process-wide memo** keyed by env-key hash + key-file stat + a 30–60 s TTL:
- a resolver is a black box with nothing to fingerprint;
- licence status depends on the clock (`LicenseManager` freezes `now`);
- every static in an Octane worker is one more thing to reset.

The real cost is the per-file loop, and the request scope removes it completely.

### No new claims, routes or error codes

CONFIG.md does not change: the two drifts are in `Claims.php` docblocks, and CONFIG.md already has them right. No new i18n keys.

## Tests

- **`test-claim-registry.php`** (new):
  - every row's property exists on `Claims` with a matching declared type;
  - every public `Claims` property except the computed ones (`byobDisks`, `webhookSecretPlaintext`) has a row;
  - names are snake_case and unique;
  - `fromJwtPayload((object)[])` gives each property its row default (this would have caught `pro_hints`);
  - `moduleGate()` covers `ModuleRegistry::ids()`, with sso → `null`;
  - every gate is `bool` and `allow_*`.
- **`test-config-doc.php`** (rewritten) iterates `ClaimRegistry::names()` instead of grepping source. It keeps the `$payload->` grep only for whatever literal reads remain (the group builders). It adds the reverse check: every backticked first-column name in CONFIG.md §2 tables is in `names()` or `NOT_DECODED`.
- **`test-claim-registry-ui.php`** checks that every `_tokenPayload().<x>` / `(… || {}).<x>` read and every `proGate('allow_x', …)` claim in `assets/fm.js` has `ui: true`, and the reverse.
- **Golden decode test.** PR 3 freezes today's `fromJwtPayload()` as `tests/fixtures/LegacyClaimsDecoder.php`. Over a corpus of every claim at absent / valid / boundary / wrong-type / hostile values (plus a seeded fuzz of 2 000 random payloads), it asserts `get_object_vars()` is identical between the legacy and the registry decoder. It is deleted in 2.0, where the URL tightening is the one diff that is expected and tested.
- **`ClaimSanitizer` unit tests**, `httpUrl` in both its 1.x and 2.0 modes: `javascript:`, `data:`, a leading space, an array, 2049 chars, `{url}`, a raw space.
- **`isAllowed` test**: the 18 existing names give unchanged answers, the 3 new gates are listed, and a non-gate (`show_hidden`, `about`) and an unknown name are false.
- **`test-request-license.php`**:
  - a counting resolver plus fake virus/dlp modules via `ModuleRegistry::register()`: an extract of 50 entries calls the resolver **once**;
  - two `RouteContext`s with the resolver swapped between them see different licences (the long-lived-host case);
  - a throwing resolver gives `NoLicense` for that context and a working licence for the next;
  - `wire()` without the new argument still works (adapter floor).
- **Guard**: no `LicenseManager::fromEnv(` or `ModuleRegistry::license(` in `api/Http/Handlers`, `FileManagerFactory`, `NotifyEndpoint`, the Laravel controller or `FluxFilesApi`. Allowed in `RequestLicense`, `PublicContext`, `AboutInfo`, `bin/`.
- **Laravel smoke**: two requests in one app instance with `scoped()` get distinct `RequestLicense` objects.

## Plan (one PR each, CI green before the next)

1. **This design** and its allowlist entry in `test-no-paid-specs-public.php`.
2. **`ClaimSanitizer`** with the 1.x-exact `httpUrl()`. The nine copies and the `NotifySupport` copy call it, and the `Claims::sanitize*()` statics become wrappers. Behaviour-neutral; covered by the sanitizer tests.
3. **`ClaimRegistry`** table, `NOT_DECODED`, accessors, and `LegacyClaimsDecoder` frozen. Tests: registry↔`Claims`, defaults, registry↔`fm.js`, `test-config-doc.php` moved onto the registry with the reverse check. Nothing in production reads the registry yet. Fix the two drifted docblocks.
4. **Consumers**: `fromJwtPayload()` loop plus groups and R1–R3, `isAllowed()`, `unavailableFor()`, `LicenseStatus` (const deprecated), `Claims::value()`. The golden decode test must pass.
   *Done.* The decoder walks the claims present in a payload (a token carries ~15 of ~120), looks each up in the table and decodes them in table order, so which of two failing claims throws first is unchanged. An absent claim keeps the property's declared default; `ClaimRegistry::ABSENT_ASSIGNED` lists the one row whose default differs, and `test-claim-registry.php` keeps that list exact. `Claims::value()` returns the whole assembled property for a grouped claim.
5. **`RequestLicense` in core**: `RouteContext`, all handlers, `NotifyEndpoint`, the sso routes, `FileManagerFactory` closures, `ModuleHost::license()`. Plus the count test and the guard.
   *Done* (core). The guard covers the handlers, `FileManagerFactory`, `NotifyEndpoint`, `PublicContext` and `index.php`; the Laravel controller and `FluxFilesApi` join it in step 6. `NotifyEndpoint` keeps its optional `$license` argument and falls back to a one-shot `RequestLicense`; `ModuleHost::license()` is left uncached for now (a host outlives a request in tests and may be built once per process; revisit with MODULE-CONTRACT stage 2).
6. **Laravel** (`scoped()` binding, 18 + 6 sites) **and WordPress** (`FluxFilesApi`, 24 sites). Floors move to the core from 4/5 (the `adapter-core-floor` job checks it).
7. **Release** the core minor, then Laravel and WordPress.
8. **Core 2.0**:
   - `httpUrl()` takes the strict rule;
   - remove `LicenseStatus::MODULE_CLAIMS` and `LegacyClaimsDecoder`;
   - CHANGELOG: "http(s) URL claims now reject whitespace, quotes and angle brackets, and values over 2048 chars".

## Not in scope

- **Token builders.** `embed.php`, Node, Python, Laravel and WordPress mint claims with their own defaults; the role-preset `allow_chmod`/`allow_extract` bug came from exactly this. A JSON export of the registry for the SDKs is the obvious follow-up, but it needs a publish step for four packages.
- **`fm.js` reading the registry.** The UI keeps its mirrored sanitizers (`brandName`, `brandLogoUrl`); the test only keeps the two lists equal.
- **Narrowing `Claims`** (readonly properties, `value()` only): 2.x, after module stage 2.
- **New, renamed or re-defaulted claims.** The only behaviour changes are the `isAllowed` widening (1.x) and the URL tightening (2.0).
- **Caching module instances, or `require()` itself.** Its remaining cost is a `class_exists` and an `in_array`.
- **A process-wide licence cache** (rejected above).
