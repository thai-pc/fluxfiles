# Edition presets: one definition

Status: implemented (core 1.17). Part of the 2.0 program, item 3.8.

## Problem

`edition: 'pro' | 'studio' | 'enterprise'` is mint-time sugar: it turns on the `allow_*` claims of a
tier so an integrator does not list them by hand. The same table lived in five places — core
`embed.php`, the Laravel adapter, `@fluxfiles/node`, `fluxfiles-token` (Python) and the WordPress Pro
add-on — plus the licence server's `Plans.php`, which decides what a purchase unlocks. Nothing tied
them together, and `agency` survived in all of them although no plan ever sold it.

## Decision

`packages/core/data/editions.json` is the only definition:

```json
{ "editions": { "pro": { "modules": ["share", "intake"], "claims": ["allow_optimize", "allow_share", "allow_intake"] } },
  "deprecated_aliases": { "agency": "pro" } }
```

- `claims` is what the preset turns on. `modules` is what the licence server unlocks. They differ on
  purpose: `virus` and `dlp` make every write fail closed and `sso` needs its own environment, so no
  preset switches them on (see CONFIG.md).
- `scripts/gen-editions.php` writes the tables into core (`FluxFiles\Editions`), the Laravel adapter
  (its core floor predates the class), `@fluxfiles/node`, `fluxfiles-token` and the WordPress smoke
  fixture. `--check` fails on a stale copy.
- `tests/unit/test-editions-parity.php` runs `--check` and also asserts: every claim exists in the
  claim registry; a claim that belongs to a module is only given to editions that include the module;
  each tier includes the one below; every `Plans.php` plan unlocks exactly the modules of its edition
  and names only defined editions.
- The token vectors (`docs/testdata/token-vectors.json`) already run in every builder; they now
  include the alias.

## `agency`

It never had a plan and granted exactly what `pro` grants. In 1.x it stays as a deprecated alias of
`pro` and warned (`E_USER_DEPRECATED`, `console.warn` once per process, `DeprecationWarning`). The 2.0
majors (core, Laravel, node, python) dropped it: `deprecated_aliases` is empty, and `agency` now
throws as any unknown edition does. The alias mechanism stays (empty) for a future deprecation.

## The shared token builder

Laravel and WordPress each kept a ~250-line list of "option X becomes claim X", so a claim added to
one was silently missing from the other. `FluxFiles\TokenBuilder` (core) now owns that list, driven
by the claim registry's types:

- `forwardClaims($payload, $overrides)`: bool when present, int when non-zero (`ZERO_OK` keeps 0 for
  the `usage_*` claims and `notify_batch_window`), string when non-empty, list when a non-empty array
  (a few list claims also take a comma string), map when a non-empty array. `watermark_*` only with
  `watermark_enabled`. The host's base claims (`BASE_CLAIMS`) and the credential claims are never
  read from the options. The decoder still sanitizes every value, so this is coercion, not validation.
- `applyOverrides($payload, $overrides, $post)`: forwarding, then the host's ordered post-processors
  (a default `intake_base_url`, a timezone fallback, a WordPress option), then the raw `claims` map.
- `rolePreset()` / `applyRoleDefaults()`: the role table that three files used to copy.

Before the adapters switched, the old Laravel forwarding was compared with this one over every
registry claim and 16 values each (3,552 cases, decoded through `Claims::fromJwtPayload`). The only
differences were nonsense inputs (an array cast to the string `"Array"`, `true` turned into `"1"` for a
list claim), which are now dropped.

Adapters adopt it in a later release, after the core tag exists, because their Composer floor must
name a core that has the class (`scripts/check-adapter-core-floor.sh`).

## Not in this step

- The WordPress Pro add-on keeps its own `edition-presets.php` until its next release, when it reads
  `FluxFiles\Editions` from the bundled core.
