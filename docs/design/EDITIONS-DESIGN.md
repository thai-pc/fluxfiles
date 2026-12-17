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
`pro` and warns (`E_USER_DEPRECATED`, `console.warn` once per process, `DeprecationWarning`). The 2.0
majors (core, Laravel, node, python) drop it from `deprecated_aliases`; an unknown edition then
throws as any typo does.

## Not in this step

- A shared PHP token builder that Laravel and WordPress call with ordered host post-processors. The
  presets were the part that had drifted; the rest of the builders share the vectors and the
  claim-presence guard (`test-token-builder-parity.php`) and move at the 2.0 floor raise.
- The WordPress Pro add-on keeps its own `edition-presets.php` until its next release, when it reads
  `FluxFiles\Editions` from the bundled core.
