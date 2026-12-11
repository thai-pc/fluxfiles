# Route manifest: one table for the API surface of core, Laravel and WordPress

> Status: **stages 1–2 done** (2026-12-11): `packages/core/api/Http/RouteManifest.php`, 96 routes; `AuditPolicy` and core's rate buckets read it. Stage 3 done: core serves every bearer route from `api/Http/Handlers/`, Laravel registers its routes from the manifest, and WordPress registers a file generated from it. Part of the 2.0 plan.
> Free/core record; nothing here concerns a paid module's own design.

## Problem

The `/api/fm/*` API is defined three times:

| Host | Where | Size |
|---|---|---|
| core | `packages/core/api/index.php`: a chain of `$method === … && $uri === …` branches in `routeRequest()`, plus rate-limit and audit steps around it | about 80 routes |
| Laravel | `packages/laravel/routes/fluxfiles.php` + `FluxFilesController` (≈ 3,000 lines) | about 77 routes |
| WordPress | `register_rest_route()` calls + `FluxFilesApi` (≈ 4,200 lines) | about 81 routes |

Each new route or behaviour has to be written three times, and the copies drift.
The 2026-12-11 review found, among others:
- rate-limit keys that ignored the tenant prefix in both adapters;
- non-API errors escaping as fatals;
- WordPress ignoring `FLUXFILES_RATE_LIMIT_*`;
- three different `/usage` caches;
- a missing `no_file` code.

All of these are fixed now, but nothing stops the next one.

What we know about a route is also scattered:
- **Rate buckets:** `index.php` checks each tighter bucket by URI string (`import`, `usage_refresh`, `notify_test`, `ai_test`, `tus`), and the adapters retype the same numbers.
- **Audit:** `AuditPolicy::resolveAction()` maps a URI to its audit action by *substring* matching, where the order of the needles matters.
- **Parity:** the parity tests regex-scrape `index.php` and compare **paths only**: not methods, permissions, buckets, audit actions or the deliberate differences (WordPress leaves out `/content` and `/chmod` for WordPress.org; SSO is core-only).

## Goal

One declarative table, `FluxFiles\Http\RouteManifest`, that answers for every route:
- method and path;
- which hosts serve it, and why a host does not;
- authentication;
- rate bucket;
- audit action;
- paid module;
- response kind.

The router, the audit policy, the rate limits, both adapters and the parity tests all read it. A new route is added in one place. Each host then either serves it or fails CI with "not wired".

**Non-goals:**
- Changing any route, status code or envelope: the [integration contract](../reference/INTEGRATION-CONTRACT.md) holds throughout.
- Moving the WordPress or Laravel request handling into core in this design. A shared kernel is a later step, decided after stage 3.

## The table

```php
final class Route
{
    public function __construct(
        public readonly string $method,      // GET|POST|PUT|DELETE|PATCH|HEAD
        public readonly string $path,        // '/api/fm/list'; params as {name}
        public readonly string $op,          // stable handler id: 'list', 'upload', …
        public readonly string $auth,        // 'bearer' | 'public' | 'sso'
        public readonly string $bucket,      // 'read' | 'write' | 'tus' | 'import' | 'usage_refresh' | …
        public readonly ?string $audit,      // success audit action; required for a mutating route
        public readonly ?string $module,     // paid module id that gates it, null for core
        public readonly string $kind,        // 'json' | 'stream' | 'tus' | 'html'
        public readonly array $hosts,        // ['core' => true, 'laravel' => true, 'wordpress' => 'reason it is absent']
    ) {}
}

final class RouteManifest
{
    /** @return list<Route> */
    public static function all(): array;
    public static function find(string $method, string $path): ?Route;
}
```

- `hosts` takes `true`, or a **string reason** when a host deliberately does not serve the route. For example: `'wordpress' => 'WordPress.org scope: no in-browser code editing'`. An absence without a reason is a CI failure.
- The tighter buckets keep their numbers in one place: `RouteManifest::BUCKETS`, with default, env var and claim override, for example `import → 10/min, FLUXFILES_IMPORT_RATE_LIMIT, import_rate_limit`. `read` and `write` stay the per-token limits.
- The audit actions are exactly today's `AuditPolicy::ACTIONS` names. Moving them must not rename a logged action, because log readers and the audit-export module key on them.

## Stages

Each stage is its own PR, keeps every route's behaviour, and can ship in a 1.x minor.

### Stage 1: the table as test data

Add `RouteManifest` with every core route, then compare it with what each host actually serves:
- **Core:** a test parses `index.php`'s `$method`/`$uri` conditions, together with `PublicRoutes::ROUTES` and the SSO routes. Each `(method, path)` must be in the manifest with `hosts.core = true`, and the reverse.
- **WordPress:** the smoke test already records every `register_rest_route()` call at runtime (`$GLOBALS['WP_REST_ROUTES']`). Compare methods and paths with the rows where `hosts.wordpress === true`. Every other row must carry a reason.
- **Laravel:** the smoke test boots the route file against a recording router and compares the same way.
- **Audit:** for every mutating row, `AuditPolicy::resolveAction($path) === $route->audit`. This catches today's order-dependent substring matching.
- **Buckets:** the dedicated buckets in `index.php` are exactly the rows with a non-`read`/`write` bucket.

These replace the path-only parity tests in both adapters. Any difference found while filling the table is fixed or written down as a reason in that same PR.

**As built.** `tests/unit/test-route-manifest.php` covers core, audit, buckets and the paid module each handler gates on; each adapter's smoke test compares its registrations (method + path, read from the source as the existing guards do, not booted). The host's own routes (`token`, WordPress's `attach`, the UI page and assets) are excluded by name. The old path-only parity tests stay until both adapters' core floor includes the manifest, because the adapter-core floor guard runs the smokes against cores without it (the new tests skip there). Filling the table found no route served by one host by mistake: every gap already had a reason (tus, SSO, metadata export/import, and `license/status` on WordPress). Tus has no audit action except PATCH (`upload`, logged when the upload completes).

### Stage 2: the policy reads the table

- `AuditPolicy::resolveAction()` becomes a manifest lookup, matching the method and an exact path instead of substrings. `AuditPolicy::ACTIONS` stays as a deprecated alias for one minor release.
- `index.php` applies the dedicated bucket from `RouteManifest::find()` instead of its `if ($uri === …)` chain.
- Laravel's `rateLimitBucket()` and WordPress's `bucketLimit()` take the bucket and its limit from the same table.
- The audit-coverage CI guard (`test-audit-coverage-http.php`) reads the table.

**As built.** `AuditPolicy::resolveAction($uri, ?$method)` asks `RouteManifest::auditAction()` by exact path first; the needle table (`ACTIONS`) answers only a URI that is not a route, and goes in the release after 2.0. `index.php` asks `RouteManifest::bucket($method, $uri, $_GET)` and keeps only the limits (a `match` whose arms CI holds equal to `BUCKETS`). The adapters keep their explicit bucket calls, which carry host config (Laravel's `rate_limit_import`/`rate_limit_usage`); instead, each smoke test checks that the handler of every bucketed route checks that bucket (itself, or in a helper it calls, as `notify($request, 'test')` does) and that no other function checks one. Moving the adapters' calls onto the table is part of stage 3, when their routes come from it. The audit-coverage guard was left as is: it already compares against the same `resolveAction()`.

### Stage 3: routing from the table

- **Core:** `routeRequest()` becomes a lookup from `op` to a handler. Handlers move into small classes per area (files, trash, metadata, audit, modules) that keep the current code. The 90 `$uri ===` branches go away.
  *As built (core):* `Http\Handlers\Registry::HANDLERS` maps an op to a public static handler taking a `RouteContext` (the services index.php builds); `routeRequest()` asks the Registry first and keeps its branches only for areas not moved yet. Input parsing is `Http\Handlers\Input` (index.php's `jsonBody()` delegates to it). CI holds every Registry op to a core bearer route and forbids a leftover branch for a moved route; the paid-module gate check reads the handler's own body. The WordPress build drops `api/Http/Handlers/` (the handlers read superglobals) and `check-wp-dist.php` refuses it.
- **Laravel:** `routes/fluxfiles.php` loops over the manifest rows served by Laravel and maps `op` to a controller method. A missing method fails the smoke test.
  *As built (Laravel):* `FluxFiles\Laravel\Http\RouteTable::HANDLERS` maps each op to a `FluxFilesController` method. `registerProxied()` (called from `routes/fluxfiles.php`, inside the FluxFilesAuth group) registers the bearer rows, plus `lang` and `lang/{locale}` with the auth layers removed; `registerPublic($prefix)` (called from the service provider, outside every middleware group) registers the public share/intake and media rows. A row the manifest gives Laravel but `HANDLERS` does not name is skipped at runtime (it 404s, as an unlisted route always did). The smoke test runs the routes file against a recording `Route` stub and requires the registered set to equal the manifest's Laravel rows, each with an existing controller method and its group; `php artisan route:list` on a real app matched the hand-written file exactly (method, URI, action, middleware). The old path-only parity test is gone; the host's own routes (`token`, `fluxfiles.js`, `public/*.html`, `assets/*`) stay literal in the provider.
- **WordPress:** WordPress.org reviewers asked for a literal `register_rest_route()` with a literal `permission_callback` on every route (review round 2), so the plugin must not loop at runtime. Instead:
  - `scripts/gen-wp-routes.php` **generates** `includes/FluxFilesRoutes.generated.php`, with one literal call per row;
  - a CI job fails when the generated file is stale (the same pattern as `ui-min-fresh`);
  - the generated file is what ships, and Plugin Check sees literals as today.
  *As built (WordPress):* `scripts/gen-wp-routes.php` writes `FluxFilesRoutes::register($ns, $p, $api)` with one literal call per path the manifest gives WordPress (multi-method paths keep one call with a list of endpoints). Bearer rows get `[FluxFilesApi::class, 'checkAuth']`, public and media rows `'__return_true'` with the reason beside it, and the Share/Intake recipient rows stay inside `if (ModuleRegistry::installed(...))`. The script's `HANDLERS` maps op to `FluxFilesApi` method and refuses a served op without one (and a listed op the manifest does not give WordPress). `FluxFilesApi::registerRoutes()` keeps only the plugin's own routes (`token`, `attach`, the UI page, its assets) and calls the generated class before the `fluxfiles_rest_routes` hook. The staleness check is a WordPress smoke test that runs `gen-wp-routes.php --check`, so it runs in CI and locally without a separate job. The smoke also registers the generated routes with and without Share/Intake installed and checks each row's method, handler and permission callback. Plugin Check 0/0 (also with experimental checks) on the built zip; the live REST route table of a real WordPress is identical to master (86 endpoints, callbacks and permission callbacks).
- **JS clients:** `@fluxfiles/mcp` and the SDK may read a JSON export of the table (`RouteManifest::toJson()`) for typed paths. This is optional and additive.

### Later (decided after stage 3)

A framework-neutral kernel (`Kernel::handle(ApiRequest, HostContext): ApiResult`) could run the shared pipeline once (auth, limits, route, audit, webhook, error map) for all three hosts, with each adapter supplying only its host services (`$wpdb`, `wp_remote_get`, Laravel's DB and mail). It is worth doing only if stages 1–3 leave too much duplicated handler code. That will be measured, not assumed.

## Risks

| Risk | Mitigation |
|---|---|
| A route silently changes method, path, status or audit action | Stage 1 freezes today's surface into the table and the tests compare against it before any code moves; e2e `test-api.sh` and the self-booting `*-http.php` suites run unchanged |
| WordPress.org review | No runtime loop: routes stay literal (generated, then reviewed like hand-written code); Plugin Check and `check-wp-dist.php` run on every release zip |
| The audit log changes meaning | Action names are copied, not renamed; a stage 2 test replays every row through the old and new resolver and requires identical output |
| Adapters on an older core | The manifest is core code, so adapters that read it raise their floor; `check-adapter-core-floor.sh` enforces the order (core tag first) |

## Tests

- `test-route-manifest.php` (core):
  - every row is valid: a known bucket, an audit action on each mutating row, a reason for each absent host, unique `(method, path)`;
  - parity with `index.php`.
- WordPress smoke and Laravel smoke: their route surface equals the manifest's rows for that host.
- Stage 2 audit-equivalence test (old vs new resolver) and bucket-equivalence test.
- Stage 3: the generated WordPress routes file is fresh, and every manifest `op` has a handler in each serving host.
