# Core performance baseline (`scripts/perf/`)

A repeatable benchmark of FluxFiles core, so a refactor can be judged by numbers ("2.0.0 must be
measurably faster than 1.x"). One command seeds a throwaway disk, boots core with `php -S`, times
the API on both metadata backends, drives the standalone UI in headless Chromium and reports the
static payload.

```bash
composer install -d packages/core          # once
bash scripts/perf/run.sh                    # full run, ~8-10 min on a 2019 laptop
# -> scripts/perf/out/<stamp>/results.md + results.json (out/ is gitignored)

PERF_RUNS=10 PERF_UI=0 bash scripts/perf/run.sh     # quick API-only pass (~3 min)
PERF_BACKENDS=db bash scripts/perf/run.sh           # one backend only
```

Needs PHP ≥ 8.1 with `pdo_sqlite`, `curl`, `gd` (and `opcache` for representative numbers), `curl`
and `rsync` on the PATH, and Node ≥ 18 for the UI pass. The UI pass uses the Playwright install of
`packages/core/tests/browser` (`cd packages/core/tests/browser && npm install && npx playwright
install chromium`, once).

| Knob | Default | Meaning |
|---|---|---|
| `PERF_RUNS` | 30 | measured requests per API scenario |
| `PERF_WARMUP` | 3 | extra requests per scenario before measuring (discarded) |
| `PERF_BACKENDS` | `json db` | metadata backends to run (`db` = SQLite) |
| `PERF_UI` / `PERF_UI_RUNS` | 1 / 10 | UI pass on/off, page loads per folder (after 1 warmup load) |
| `PERF_OUT` | `scripts/perf/out/<stamp>` | output directory |
| `PERF_INSTALL` | 0 | 1 = install Playwright + Chromium when missing (network) |
| `PHP` | `php` | PHP binary (e.g. to compare PHP versions) |

## The first-load budget (CI job `ui-budget`)

`budget.php` enforces `budget.json` on every pull request:

```bash
php scripts/perf/budget.php                      # bytes; needs only composer install -d packages/core
php scripts/perf/budget.php --ui=<out>/ui.json   # timings of a run.sh run
```

- **Bytes** (`bytes_gzip9`): gzip -9 of the page as core serves it (English, compacted, boot
  strings), of `assets/fm.min.js`, of the vendored Alpine, and their total. No server and no
  network, so the numbers repeat (a different zlib may differ by a few bytes). The check also fails
  when the page gains another `<script src>`. CSS and lazy chunks are not in this budget
  (`scripts/build-ui.sh` caps each chunk).
- **Timings** (`timing`): p50 of the time to the first file row and to interactive on the 1k and 10k
  folders may not exceed `baseline-core-1.12.json` times `factor` (2). The baseline was taken on a
  loaded laptop, so this catches a large regression, not a small one; compare two `run.sh` runs on
  one machine for that.

**Updating a limit.** When the growth is wanted, set the limit to the measured value (the check
prints it) plus about 2 %, in the same pull request, and say why in its description. When the page
shrinks, lower the limit the same way.

## What it does, and what it never touches

- **The checkout is only read.** Core runs from a throwaway copy of the working tree's
  `packages/core` in a temp dir (`rsync` without `.env*`, `storage/` and `tests/`; `vendor/` is
  copied, so every class and every `__DIR__` default resolves inside the copy). The copy's own
  `.env` holds only a random `FLUXFILES_SECRET`. No `.env` of the checkout is read, moved or written,
  and the copy lives outside the repo, so neither `packages/core/.env` nor the repo-root `.env` is on
  core's `.env` search path. Several runs (and Playwright suites) can share a checkout.
- The local disk root (`FLUXFILES_LOCAL_ROOT`), runtime state (`FLUXFILES_STORAGE_PATH`) and the
  SQLite file live in the same temp dir; it is deleted on exit, also on Ctrl-C.
- Every process (core, `bench.php`, `report.php`, `ui.mjs`, `curl`) starts from `env -i`: no
  `FLUXFILES_*`/`AWS_*` variable and no `http_proxy` of your shell; curl runs with `--noproxy '*'` /
  `CURLOPT_PROXY => ''`.
- Each `php -S` starts in its own process group and is stopped by killing the group (the server forks
  `PHP_CLI_SERVER_WORKERS` workers, which survive a kill of the master alone); the run checks that the
  port is closed and fails if any process of a server's group is still alive at the end.
- Nothing is installed or fetched: without Playwright in `packages/core/tests/browser` the run stops
  with the install command. `PERF_INSTALL=1` lets it run `npm install` + `npx playwright install
  chromium` itself (network).
- Server: `php -S` + `router.php`, `PHP_CLI_SERVER_WORKERS=4`, `opcache.enable_cli=1`,
  `memory_limit=256M`, rate limits raised out of the way. Requests are sequential (one client), so
  the numbers are single-request latency, not throughput.
- Every request uses a tenant-scoped token (`prefix: acme`, read/write/delete), like an embed.

### Seeded data (per backend)

| Folder | Content |
|---|---|
| `f1k/` | 1 000 files: text files 200 B–4 KB (`txt md csv json log`), every 25th a 1600×1200 JPEG (~1 MB, > 200 KB so the grid thumbnail goes through `/img`) |
| `f10k/` | 10 000 files, same mix, every 250th a JPEG |
| `imgs/` | 40 JPEGs for the cold `/img` measurement (each transformed once) |
| `meta/`, `up/` | metadata target, upload target |

The files are indexed into the JSON index in **one** index batch (`bench.php index`), and for `db`
imported into SQLite in **one** transaction (`bench.php dbimport`). Setup times are reported but are
not part of the comparison (see "Findings" in the baseline for why the shipped CLI paths are slower).

## The numbers

### API (`api.<backend>.<scenario>`; p50/p95 in ms over `PERF_RUNS`, warmup excluded)

Time is curl's total time (connect + request + full response), keep-alive off, on 127.0.0.1.

| Scenario | Request |
|---|---|
| `floor_static_file` | a 20-byte file served by `router.php` without the API: the `php -S` floor |
| `floor_public_api` | `GET /api/fm/lang`: the API bootstrap without a JWT |
| `trivial_auth` | `GET /api/fm/modules/unavailable`: bootstrap + JWT + claims, almost no work. **The per-request overhead every other route pays** |
| `list_1k_p1`, `list_10k_p1` | `GET /list` exactly as the UI asks for the first page in its default view: `limit=200&sort=date&order=desc&type=all&compact_srcset=1` |
| `list_1k_p2`, `list_10k_p2` | the same with the `next_cursor` of page 1 (infinite scroll) |
| `list_1k_name`, `list_10k_name` | page 1 with `sort=name&order=asc` (collator sort keys for every row) |
| `list_1k_all` | the legacy unpaged listing (`limit=0`), 1k folder only (10k = 5 MB, ~2 s a call) |
| `list_tree_dirs` | the sidebar tree: `path=&dirs_only=1` |
| `search_hit` / `search_miss` / `search_folders` | `GET /search?q=file-0042&limit=200` (the UI's limit), a query with no match, `GET /search-folders?q=f1` |
| `usage_cached` | `GET /usage` answered from `_fluxfiles/usage-v2.json` |
| `usage_cold` | `GET /usage` after deleting that cache file (untimed): the full recursive breakdown of 11k files |
| `metadata_get` / `meta_stat` | `GET /metadata?key=…` of a file with title/alt/caption/tags; `GET /meta?path=…` (stat) |
| `upload_10kb` / `upload_5mb` | multipart `POST /upload` of a unique random `.txt` |
| `img_cold_400` | `GET /img?…&width=400` (the grid thumbnail URL the UI builds from `img_base`) of an image never transformed before, `Accept: image/avif,image/webp,…` like Chrome |
| `img_warm_400` | the same URL again: the cached variant |

`bytes` is the median response body size.

### UI (`ui.<1k|10k>.*`; p50/p95 over `PERF_UI_RUNS` page loads, each in a fresh browser context = cold HTTP cache)

The standalone `/public/index.html?token=…&disk=local&path=f1k` (dev-only `?token=` boot,
`FLUXFILES_DEV_TOKEN_URL=1`), Chromium headless, 1280×800.

| Metric | Meaning |
|---|---|
| `bytes_raw` / `bytes_gzip` | sum of response bodies received until "interactive" (HTML, CSS, JS, fonts, `/list`, thumbnails…). `php -S` does not compress, so `bytes_gzip` is each text body gzipped at level 6: what a gzip-enabled server would send. Images count as-is |
| `requests` | number of those responses |
| `bytes_all_raw` / `bytes_all_gzip` / `requests_all` | the same until the network is idle: adds what the page pulls on its own afterwards (the grid thumbnails from `/img`) |
| `first_row_ms` | navigation start → the first **file** card (not a folder) is in the DOM, taken at the next animation frame |
| `interactive_ms` | `max(first_row, end of the last long task)` once 1 s has passed with no long task (a TTI approximation; network is not considered) |
| `select_all_ms` | `selectAll()` on the Alpine component → two animation frames later, all rendered cards marked `.selected` (the UI has no select-all button; this is the reactive rerender cost over the rendered cards) |

`first_load_resources` lists every resource of one 1k load with raw and gzip size.

### Static payload (`payload.*`, `lines.*`)

Raw and gzip -6 size of `public/index.html`, `assets/fm.min.js`, `assets/fm.min.css`, the
sources, and `assets/vendor/alpine/alpine.min.js` (the only vendor JS on first paint; CodeMirror is
lazy). Line counts of `api/FileManager.php`, `api/index.php`, `assets/fm.js`, `assets/fm.css`,
`public/index.html`: not performance, but the 2.0 refactors are meant to move them.

## Comparing two runs

```bash
php scripts/perf/compare.php base/results.json new/results.json            # print every delta
php scripts/perf/compare.php base/results.json new/results.json --threshold=15 --min-ms=5 --fail
```

Every metric is "lower is better". A metric is flagged `REGRESSION` when the new value is worse by
more than `--threshold` percent (default 10) **and** by more than an absolute noise floor
(`--min-ms`, default 2 ms; `--min-bytes`, default 1024). `--fail` exits 1 when anything regressed,
so the script can serve as a CI budget later (on a dedicated runner: shared CI machines are too
noisy for 10 % on timings; byte and line budgets are stable anywhere).

Only compare runs from the same machine: `compare.php` warns when the CPUs differ. To compare
two commits, run `run.sh` on each (e.g. in two `git worktree`s) back to back on an idle machine,
on AC power. Noise is real: two runs of the same commit on the (busy, shared) baseline machine
differed by a median of 10 % per p50 and up to 36 %; p95 is noisier still. Judge by p50, use
`--threshold=25` on a shared machine, and re-take the base on a quiet one before using `--fail`.

## Files

- `run.sh`: orchestration (env isolation, seed, index, server per backend, API + UI passes, report)
- `bench.php`: `seed`, `index`, `dbimport`, `token`, `api` (the timed scenarios), `payload`
- `ui.mjs`: the Playwright pass
- `report.php`: merges a run directory into `results.json` + `results.md`
- `compare.php`: delta/regression report between two `results.json`
- `baseline-core-1.12.md` / `.json`: the committed baseline (core-v1.12.0) with findings
