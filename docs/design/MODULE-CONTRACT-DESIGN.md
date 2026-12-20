# Versioned module contract: `ModuleHost`, a core module API level, one capability interface per module

> Status: **steps 4 and 5 done (core 4a/4b-1/4b-2; Laravel + WordPress dual path); all 13 modules released at level 2 (2026-12-17); level 1 removed in core 2.0 (stage 3 done); what remains = the module releases with a `^2.0` constraint and the adapter floor bumps.** 4a = interfaces + dual-path dispatch for the nine route groups in `ModuleHandlers`/`SharingHandlers`; 4b-1 = audit-export, legal-hold and sso routes, plus the retention and fixity routes through `RetentionProvider` / `FixityProvider`; 4b-2 = `DlpScanner`, the versioning keep/purge/move and webhook dispatch hooks in `FileManagerFactory` as NEW small interfaces (`VersionHooks`, `WebhookEvents`), and a fail-closed capability check on the `$virus->scanPath` / `$dlp->scanPath` calls there; 5 = the Laravel `FluxFilesController` and WordPress `FluxFilesApi` module routes and `webhookDispatcher()` calls (see "Adapters" below). Proposed 2026-12-11. Part of the 2.0 plan (phase 3, item 4). Comes before item 6 (`WriteGuard`, splitting `FileManager`), which it unblocks.
> Free/core record: this covers the core side of the boundary, meaning what core offers modules and how it calls them. It names each paid module's interface but not its design. Those designs live in `fluxfiles-private-docs`.

## Problem

Core gates paid modules with the three-layer check in `ModuleRegistry` (installed, licensed, claim). After the gate, the two sides know each other only by convention.

**Core → module.** About 30 call sites call a module method by name on whatever `require()` returned:
- `Http/Handlers/{ModuleHandlers,SharingHandlers,ComplianceHandlers}.php`, `FileManagerFactory`, and the `sso` routes in `index.php`;
- the same calls again in `laravel/src/Http/Controllers/FluxFilesController.php` (about 20) and `wordpress/includes/FluxFilesApi.php` (about 20).

Five call sites go through a typed capability interface (`requireCapability()` with `NotifyProviderInterface`, `RetentionProviderInterface`, `FixityProviderInterface` or `AuditVerifierInterface`). `PublicRoutes` checks `PublicModuleInterface` itself. Everything else is duck-typed. `FileManagerFactory` hard-codes `\FluxFiles\Versioning\VersioningModule` and `\FluxFiles\Webhooks\WebhooksModule`, which ignores `ModuleRegistry::register()`, and it probes `method_exists($versioning, 'move')`. Two interface signatures have already drifted from the modules:
- the fixity check takes a 5th argument, `$rebaseline`, that is not in the interface, so core checks the arity with reflection;
- `runRetention` has a `$dryRun` default that the interface lacks.

**Module → core.** A survey of the 13 modules (2026-12-11) found:

| What modules use | Examples | Problem |
|---|---|---|
| About 18 `FileManager` methods | `validateUserPath` (7 modules), `assertCanModifyScopedPath` (6), `assertCanUseScopedPath` (4), `writeScopedFile` (3), `attachDerivedFile`, `attachCopiedFile`, `writeScopedStream`, `withIndexBatch`, `assertCanReadTree`, `isReservedSystemPath`, `filesystemFor`, `scopedKey`, `relativeKey`, `isVisibleKey`, `visibleFiles`, `isHeld`, `removeKeys`, `retentionRules`; one module builds its own `FileManager` and calls `upload` and the `set*` hooks | Item 6 splits `FileManager` into services. Every one of these calls would break, in private repos that core's CI cannot see. |
| Copied core values | `StorageMetadataHandler::INTERNAL_WRITE` (3 modules), the private `FileManager::DANGEROUS_EXTENSIONS`, `AuditLogStorage::MAX_LIST`, `OidcDiscovery`'s cache-key rule | A change in core silently diverges from the copies. |
| Compatibility probes | `method_exists($fm, 'assertCanUseScopedPath')` (4 modules), `method_exists($fm, 'retentionRules')`, plus a `ReflectionProperty` read of the **private** `FileManager::$claims`; `method_exists($discovery, 'forgetJwks')` | Every new core API costs a probe in each module. The reflection read breaks on any rename. |
| Runtime version check | none (only the WordPress Pro add-on compares versions) | `requires_core` is enforced when a module is installed (`UpdateClient`, `pack-modules.php`), but not at runtime. A module copied in by hand, or left behind by a core downgrade, runs against an API it was not built for and fails deep inside a request. |

The [integration contract](../reference/INTEGRATION-CONTRACT.md) already says "a versioned module API is planned for 2.0". This record is that plan.

## Decision

### 1. A core module API level

- `ModuleHost::API = 2` is the major level of the module-facing API: everything in §2–§4. Level 1 is the current, unversioned convention. The level increases only when something a module uses breaks. Additions do not change it; a module that needs an addition raises its `requires_core` floor, as today.
- A module opts in with a new interface:

  ```php
  interface VersionedModuleInterface extends ModuleInterface
  {
      /** The ModuleHost::API level this build targets. */
      public static function coreApi(): int;
  }
  ```

  It is a new interface, not a new method on `ModuleInterface`. Adding an abstract method there would fatal on load for every module already installed.
- `ModuleRegistry::require()` / `requireServer()` gain a fourth check, after the three layers:
  - `coreApi() < API` → **501 `module_update_required`** (an existing code);
  - `coreApi() > API` → **501 `core_update_required`** (a new code; needs `error.core_update_required` in all 16 locales);
  - a module without `VersionedModuleInterface` is treated as level 1. Core 1.x accepted it; core 2.0 refuses it with `module_update_required` (`ModuleHost::API_MIN` is 2).
- `fluxfiles license status`, `about` and the licence panel (`LicenseStatus`) report each module's level next to `requires_core`, so a mismatch shows up before the first failing request.

### 2. `ModuleHost`: the one object a module gets from core

`FluxFiles\ModuleHost` is a `final` class created per request by core. Modules receive it instead of `FileManager`, `DiskManager`, `Claims` and the metadata repository. It exposes exactly the surface the survey found, under stable names, and calls the owning `Files\*` service directly (not the `FileManager` facade; the facade keeps its public methods for adapters).

| Group | Methods (delegate today) |
|---|---|
| Identity | `claims(): Claims`. `Claims` itself stays the module-facing view of the token; item 7, the claim registry, narrows it later. |
| Paths | `validateUserPath`, `assertCanUse`, `assertCanModify`, `assertCanReadTree`, `scopedKey`, `relativeKey`, `isVisibleKey`, `isReserved` (→ `ReservedPaths`), `isHeld` |
| Storage | `filesystem(disk)` (→ `AccessPolicy` disk and permission gates, then the disk), `diskConfig(disk)`, `presignGetUrl(...)`, `visibleFiles(...)` |
| Writes | `upload` (an Intake drop on a `forPublic()` host), `writeFile`, `writeStream` (they run the whole write guard incl. `owner_only`; still call `assertCanModify` first to get the safe key before reading the old bytes), `attachDerivedFile`, `attachCopiedFile`, `removeKeys`, `withIndexBatch` |
| Metadata | `metadata(): MetadataRepositoryInterface` (holds, audit purge, owner lookups) |
| Policy | `retentionRules()`. This replaces the reflection read of `FileManager::$claims`. |
| Services | `audit(string $action, string $disk, string $key, string $detail = '')`: best-effort, never throws, recorded as the host's `claims()`; `license(): LicenseCheckInterface`; `mailer()`; `streamSecret()` (`FLUXFILES_SECRET`) |
| Public side | `forPublic(Claims $owner): ModuleHost`: a host for a recipient request (Intake upload) whose file manager is wired by `FileManagerFactory::wireForPublic()`, with quota, virus/DLP scanners, version hooks and stream secret wired exactly like core's. Its `audit()` records `$owner` as the actor. This replaces a module building its own `FileManager` and calling `set*` hooks. |

`ModuleHost::for()` throws a `LogicException` when given a `FileManager` that `FileManagerFactory` did not wire, or `Claims` other than the ones that `FileManager` enforces, so a host cannot hand a module an unscanned writer by mistake.

The copied values become public constants on `ModuleHost`, and the copies are deleted from the modules:
- `INTERNAL_WRITE`;
- `DANGEROUS_EXTENSIONS`, read from `FileManager`'s list, which stays its single home;
- `AUDIT_MAX_LIST`.

**Module-facing statics.** Some core helpers that modules call statically stay as they are. They are now covered by `ModuleHost::API`, so changing one of them breaks the level:
- `ApiException`, `JwtCompat`, `Log`, `I18n`;
- `Mail\*` (`MailMessage`, `MailTransportInterface`, `MailException`), `NotifySupport`;
- `RangeStreamer`, `ShareGrant`, `ImageToken`, `MediaEndpoint::xaccelUri`, `ImageOptimizer` (`ai` asks `isImage()`), `ReservedPaths::isGuardKey` (`backup`);
- `SsrfGuard`, `OidcDiscovery`, `SsoBootToken`, `SsoStateToken`, `HttpTransportInterface`;
- `AuditChain`, `AuditLogStorage::exportAll`, `PublicContext`, `fluxfiles_token()`.

A test lists them, and any core class outside the list that a module references counts as internal. `ModuleHost` itself carries the instance surface.

### 3. One capability interface per module

Each module implements one interface that names every method core calls on it. Core resolves it with `requireCapability()`, so a module that lacks it answers `501 module_update_required` instead of a fatal "call to undefined method". The interfaces live in `api/Module/` (namespace `FluxFiles\Module\`). Their methods take `ModuleHost` plus the request values:

| Module | Interface | Methods (core's call sites) |
|---|---|---|
| share | `ShareProvider` | `createShare`, `listShares`, `revokeShare`, `analytics`; public side `PublicModuleInterface`, notices `NotifyProviderInterface` |
| intake | `IntakeProvider` | `createPortal`, `listPortals`, `revokePortal`, `analytics`; public and notices as share |
| versioning | `VersioningProvider` (routes) + `VersionHooks` (decided in 4b-2) | `listVersions`, `restore`; hooks `keep`, `purge`, `move` in the new interface, `move` required (no more `method_exists`) |
| webhooks | `WebhookDispatcher` (test route) + `WebhookEvents` (decided in 4b-2) | `test`; `dispatch` in the new interface |
| ai | `AiVisionProvider` | `configured`, `run` |
| ocr | `OcrProvider` | `available`, `run` |
| virus | `VirusScanner` | `scanPath` |
| dlp | `DlpScanner` | `scanPath` |
| backup | `BackupProvider` | `run` |
| c2pa | `C2paProvider` | `available`, `verify`, `sign` |
| audit-export | `AuditExportProvider` | `export`, `purge`; plus `FixityProviderInterface` (gains `$rebaseline`) and `AuditVerifierInterface` |
| legal-hold | `LegalHoldProvider` | `place`, `release`, `list`; plus `RetentionProviderInterface` (gains the `$dryRun = true` default) |
| sso | `SsoProvider` | `login`, `callback`, `exchange` |

**Method naming (decided in 4a, permanent for API level 2).** A level-2 route method that takes `ModuleHost` is named `<level-1 name>WithHost` (`createShareWithHost`, `runWithHost`), because PHP cannot overload one name and the Transition section lets a module keep its level-1 method as a wrapper until 2.0. The suffix stays for the whole of level 2; renaming a method is a level-3 break. Methods whose signature needs no host (`VirusScanner::scanPath`) keep their level-1 name and are shared by both levels. The tables above list the level-1 names. A module is called through an interface only when it also declares level 2 (`VersionedModuleInterface`); a level-1 class that happens to implement one stays on the by-name path.

**Interfaces are frozen once released.** A class implementing an interface that later gains a method is a compile-time fatal at class load (uncatchable, and it would fire at `class_exists()` in `ModuleRegistry`). So adding a method to a released interface is forbidden: new core calls go in a NEW small interface that core detects with its own `instanceof`. The nine interfaces shipped in 4a are frozen as they are. They carry no static probes (`available()`, `configured()`): core has no caller for them, so a module may keep such a method as a documented convention but core never relies on it.

**The `FileManagerFactory` hooks (decided in 4b-2).** They run on every write request, so the level-2 test is one `instanceof` against the hook interface, then `ModuleHost::levelOf()` only when that matched (a level-1 module costs one failed `instanceof`, no extra class load). The level-2 hook gets a `ModuleHost` built on its first call (`ModuleHost::for()` with the request's `FileManager`, `DiskManager`, `Claims`, metadata repository) and the disk's `FilesystemOperator` as `FileManager` resolved it; the hooks run at the same points as level 1 (snapshot before the overwrite or delete lands, history re-keyed after the rename, webhook after the response is flushed, at-most-once, no retry). The scanners need no host: `VirusScanner::scanPath` and `DlpScanner::scanPath` are the same call at both levels, and the callback is **fail closed**: a module that is installed, licensed and claim-on but cannot scan (neither the interface nor a callable `scanPath`) refuses the write with `501 module_update_required`; it never skips the scan. `FileManagerFactory::webhookDispatcher()` needs the request's `FileManager`/`DiskManager`/metadata to build a host, so it takes them as optional trailing arguments; a caller that passes none (the adapters, until step 5) dispatches by name, and a module with no by-name `dispatch` is a no-op (webhooks are best-effort).

**Adapters (decided in step 5).** The Laravel `FluxFilesController` and WordPress `FluxFilesApi` route every module call through one small bridge (`FluxFiles\Laravel\ModuleBridge`, `FluxFilesModuleBridge`), the adapter-side twin of `ModuleDispatch::call`: gate (`ModuleRegistry::require`), then level 2 (interface + `VersionedModuleInterface`) -> `*WithHost` with a `ModuleHost` built by `ModuleHost::for()` from the request's own wired `FileManager`; else the by-name closure (level-1 branch, same marker); else 501 `module_update_required`. They do not call `ModuleDispatch` itself: it needs core's `RouteContext`, and neither exists at the core floors the adapters declare. So the bridge feature-detects with `interface_exists(\FluxFiles\Module\WebhookEvents::class) && class_exists(ModuleHost::class)` (WebhookEvents is the newest piece, so it implies the other interfaces and `FileManager::enforces()`; `class_exists(ModuleHost::class)` alone would mis-detect core 1.12/1.13, which ship `ModuleHost` but none of the capability interfaces), keeps the old by-name path intact, and every such line is marked `core < 1.14, remove when the floor passes it`. Same gate order, rate limits, CSRF and HTTP shapes at level 1. What stays by-name: nothing a level-2 module cannot reach, except the three routes whose signatures are identical at both levels (the on-demand virus scan, `audit/verify`, which share `scanPath`/`verifyChain`) and the public share/intake routes and notices, which already go through core's `PublicRoutes`/`NotifyEndpoint` (core resolves their level). SSO is not proxied. The webhook dispatcher is given the request's `FileManager`/stores, so a level-2 `WebhookEvents` module is delivered with a host; the version hooks and scanners are wired by core's `FileManagerFactory::wire()` and need nothing in the adapters. Both adapters pass one `RequestLicense` to `wire()`/`webhookDispatcher()` and to their module gates.

The existing four interfaces stay, byte for byte. Their two drifted signatures (`$rebaseline` on the fixity check, the `$dryRun` default on the retention sweep) are corrected at level 2 in new interfaces, not in place (decided in 4b-1): a released interface that changes a method signature is a compile-time fatal for every installed module that implements the old one, which the dual path exists to avoid. So `FixityProvider::runFixityCheckWithHost` and `RetentionProvider::runRetentionWithHost` carry the right signatures, level-1 modules keep implementing `FixityProviderInterface` / `RetentionProviderInterface`, and the old two go in 2.0 with the level-1 branches. The chain check (`AuditVerifierInterface::verifyChain`) and the three SSO methods take no core service, so both levels share their signatures and no `WithHost` twin exists; `SsoProvider` is therefore plain-named. `ModuleHost::auditEntries()` is the host's view of the audit rows for the export.

**Floors for modules built against 4b-1.** `ModuleHost::API` stays 2 although 4b-1 added `ModuleHost::auditEntries()` and five interfaces: additions do not change the level. A module release that uses them must set its `requires_core` floor to the first core tag that contains 4b-1 (the module-floor rule: the floor is the first core that calls the module through the new interface). A module that wants to keep running on an older level-2 core can probe `method_exists($host, 'auditEntries')` (or `is_callable([$host, 'auditEntries'])`) and fall back; core itself never needs the probe. `auditEntries()` also enforces the `audit` permission, so a host built for a read-only token cannot hand out audit rows.

### 4. `FileManagerFactory` resolves modules through `ModuleRegistry`

- `wire()` gets the versioning hooks and the webhook dispatcher from `ModuleRegistry::classFor()` and the `VersionHooks` / `WebhookEvents` interfaces (new small ones: `VersioningProvider` / `WebhookDispatcher` are frozen). It stops naming module classes. The gating rules do not change: passive hooks are wired whenever the module is installed and licensed, and the fail-closed scanners resolve their gate lazily inside the callback (see the class docblock; this is load-bearing).
- New `wireForPublic(Claims $owner, DiskManager, MetadataRepositoryInterface, string $streamSecret)` builds the file manager behind `ModuleHost::forPublic()`.

### 5. Adapters

The Laravel and WordPress module routes go through `requireCapability()` and the same interfaces, and build a `ModuleHost` with the core factory `ModuleHost::for($fm, $claims, $disks, $meta, …)` in the same way core does. They do not build it by hand. Making the adapters call core's handlers directly, instead of mirroring them, belongs to the route-manifest shared helpers (item 1) and is not part of this work.

## Transition

Modules are released on their own, against core floors (see the paid-module release rules in `.claude/CLAUDE.md`). A core release and 13 module releases cannot land in one step, so level 2 arrives in three stages:

1. **Core minor (1.x): both levels work.**
   - Add `ModuleHost`, `VersionedModuleInterface`, the `api/Module/*` interfaces, the API check, `wireForPublic()` and `core_update_required`.
   - Each call site in core, Laravel and WordPress takes the interface path when the module implements it, and the current by-name path otherwise. This is one `instanceof` per call site, and every such branch carries a `// level-1, remove in 2.0` marker that a test counts.
   - The adapters get a floor bump to this core.
2. **Module releases.** Each module implements `VersionedModuleInterface` (`coreApi() = 2`) and its provider interface, uses `ModuleHost` and its constants, and drops its probes, its reflection read and its copied values. Its `requires_core` becomes the stage-1 core. That floor is the first core that calls the module through the new interface, which follows the floor rule. Until core 2.0, a module keeps its level-1 public method names as thin wrappers, so an adapter still on an older floor keeps working.
3. **Core 2.0: level 1 goes (done).** The by-name branches and the marker test are deleted, `ModuleDispatch::call()` takes only the capability interface and the host closure, and a module without level 2 gets `501 module_update_required`. The two level-1 provider interfaces (`RetentionProviderInterface`, `FixityProviderInterface`) stay as files because the released modules still `implements` them; `LicenseStatus::MODULE_CLAIMS` is gone (`ClaimRegistry::moduleGate()` is the one source). See `docs/guides/UPGRADE-2.0.md`. The WordPress Pro add-on bundles share and intake, so it ships the level-2 builds before the WordPress plugin moves to core 2.0.

## Plan (one PR each, CI green before the next)

1. **This design** and its allowlist entry in `test-no-paid-specs-public.php`.
2. **Core: the API level.**
   - Add `VersionedModuleInterface` and `ModuleHost::API`.
   - Add the API check in `require()`, `requireServer()` and `requireCapability()`.
   - Add `core_update_required` in all 16 locales.
   - Report the level in `about`, `license status` and the licence panel.
   - Tests: a fake module registered through `ModuleRegistry::register()` at levels 1, 2 and 3.
3. **Core: `ModuleHost`, its constants, `wireForPublic()`; `FileManagerFactory` through the registry.**
   - `test-module-host.php` checks that every method delegates and that the constants equal their core sources.
   - A test pins the list of module-facing statics.
4. **Core: the 13 capability interfaces, with dual-path call sites** in `Http/Handlers/*`, `index.php` (sso) and `FileManagerFactory`.
   - Fake level-2 modules cover each route group.
   - The marker test counts the level-1 branches.
5. **Laravel and WordPress: the same dual path (done).** The floors move to the stage-1 core only after that core is released and split (the bridge keeps the old path, so nothing breaks before); a recording-module smoke (`module-dual-path-fixtures.php`, level 1 vs level 2 through the real controller/handler, 501 matrix, gate order, fail-closed upload scan, level-2 webhook host) runs at the floor too, which is what proves the fallback.
6. **Release** the core minor, then Laravel and WordPress.
7. **Modules, in their private repos,** one at a time:
   - virus and dlp first, because they only scan;
   - then ocr, ai, c2pa, backup, webhooks, versioning, legal-hold, audit-export, sso;
   - share and intake last, together with WordPress Pro.
   - Each module goes through the modules-live rig with a throwaway key, `pack-modules.php`, and a check of its floor by hand.
8. **Core 2.0:** remove level 1 (see Transition, stage 3). Update the integration contract: `ModuleHost`, the interfaces and the static list are covered by the module API level.

## Left at level 2 on purpose

- **Intake's public upload still builds its own `FileManager`.** `forPublic()` measures quota over the owner claims' path prefix; a portal token is scoped to the destination folder, so a portal upload would be checked against that folder instead of the tenant (the quota bypass `portalQuotaManager()` closes). Moving it needs `wireForPublic()` to take the tenant prefix and the host's licence.

## Not in scope

- A third-party plugin API. Level 2 is for first-party modules. The UI fragment API (`FluxFilesUI.register`, item 5) is the planned extension point for others.
- `Claims` narrowing (item 7) and the `FileManager` split (item 6). `ModuleHost` is what lets item 6 happen without breaking modules.
- Releasing modules by edition, which is an open owner decision (phase 5).
