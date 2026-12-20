# Upgrading to FluxFiles 2.0

2.0 removes two things that 1.x kept for compatibility: **module API level 1** and the **`agency` edition alias**. Everything else, including every token claim, route, environment variable and storage layout, is unchanged. If you run no paid module and never minted `edition: 'agency'`, upgrading is a version bump.

| Package | 1.x → 2.0 |
|---|---|
| core (`fluxfiles/fluxfiles`, Docker image) | 2.0.0 |
| Laravel adapter (`fluxfiles/laravel`) | 2.0.0, requires core `^2.0` |
| WordPress plugin | 2.0.0, bundles core 2.0.0 |
| Node SDK (`@fluxfiles/node`), Python SDK (`fluxfiles-token`) | 2.0.0 |
| React, Vue, SDK, editor plugins, MCP server | unchanged |

## Operators

1. **Paid modules must be level-2 builds.** Core 2.0 answers `501 module_update_required` for a module that does not declare module API level 2 (and never calls it). Every module FluxFiles sells has been a level-2 build since 2026-12-17. Run `fluxfiles update --all` **before** you move to core 2.0 so you have those builds, then `fluxfiles license status`: a module that is too old shows `update` as its next step.
2. **Re-run `fluxfiles update --all` after the core upgrade.** The module releases that name core 2.0 as supported (`requires_core: ^1.14.0 || ^2.0.0`) are what the update server offers a 2.0 core.
3. **A level-1 module is not called any more**, not even by name: a request that reaches one answers 501, a write with `allow_virus_scan` / `allow_dlp_scan` on is refused (fail-closed, as before), and the versioning and webhook hooks are skipped with one log line an hour. Nothing runs half-way.
4. Nothing else changes for you: the same `.env`, the same claims, the same storage and metadata (JSON or database backend), the same licence key.

## Token minting (PHP, Laravel, WordPress, Node, Python)

- `edition: 'agency'` is no longer accepted: it was an alias of `pro` that no plan ever sold. Use `pro`. The SDKs throw (`unknown edition "agency"`), as for any typo.
- Node and Python also refuse an empty `userId` / `user_id` when minting (since 1.4.1).

## Laravel

- `composer require fluxfiles/laravel:^2.0` (it requires core `^2.0`). The refresh ticket seals its overrides (since 1.6.2). No config change.

## Module authors (anyone with a private module)

- Implement `FluxFiles\VersionedModuleInterface` (`coreApi()` returns `2`) and the capability interface for each route you serve (`ShareProvider`, `VersioningProvider`, `VirusScanner`, …). Route methods are the `…WithHost` ones taking a `ModuleHost`; the by-name methods core used to call (`createShare`, `listVersions`, `scanPath` without the interface, …) are never called.
- `ModuleHost::API_MIN` is now 2. `ModuleDispatch::call()` no longer takes a method name, a by-name closure or a legacy interface.
- `LicenseStatus::MODULE_CLAIMS` is removed: use `ClaimRegistry::moduleGate($id)`.
- Declare `requires_core: ^1.14.0 || ^2.0.0` (or `^2.0.0` to drop 1.x) in the module's `composer.json`.
- `RetentionProviderInterface` and `FixityProviderInterface` are kept as files so an installed module that still `implements` them keeps loading; new code uses `RetentionProvider` / `FixityProvider`.

## Embedders

- The iframe, `postMessage` protocol, REST routes and error codes are unchanged. One new error code: `method_not_allowed` (405) for a verb no recipient route uses.

## Rolling back

2.0 does not change what is stored. Going back to 1.x means reinstalling the 1.x core and, if you updated modules after the upgrade, the module builds the update server offers for it (level-2 modules run on 1.14 and later).
