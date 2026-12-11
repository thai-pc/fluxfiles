# Performance baseline: core 1.12.0

The reference numbers for the 2.0 program ("2.0.0 must be measurably faster than 1.x"), taken
with `bash scripts/perf/run.sh` (see `README.md` for what every scenario means) on master at tag
`core-v1.12.0`. The machine-readable copy is `baseline-core-1.12.json`; compare a later run with

```bash
php scripts/perf/compare.php scripts/perf/baseline-core-1.12.json scripts/perf/out/<stamp>/results.json --threshold=25
```

## How much to trust these numbers

The machine was a 2019 MacBook Pro (i7-9750H, 6 cores / 12 threads, 16 GB, macOS 26), on PHP 8.2
with opcache, and it was **not idle**: other agent sessions were running test suites (load average
20-40 during the run). A second full run of the same code an hour earlier differed from this one by
a median of 10 % per p50, 23 % at the 90th percentile and 36 % at most, in both directions. So:

- Judge a change by p50, by the same machine, and by differences well above ~25 %; the big
  findings below are 3-20x effects, far outside that band.
- Re-take the baseline on a quiet machine before using `compare.php --fail` as a CI budget, and
  run base and candidate back to back.
- Byte sizes and line counts are exact and machine-independent.
- This baseline was taken with the first version of `run.sh`, whose stopped `php -S` servers left
  their forked workers running (fixed since: process-group kill + a leftover check). The orphans were
  idle listeners on other ports, so they did not take part in the measured requests.

## Findings: the five slowest or heaviest things

1. **Listing a 10k folder costs 0.6-0.8 s for every 200-row page, on both backends** (1k folder:
   ~0.11-0.15 s; page 2 costs the same as page 1). Hypothesis: `FileManager::list()` lists and stats
   the whole folder, builds sort keys for every row and sorts it all before slicing 200, and the
   cursor is found by a linear scan, so paging is O(folder) per page and infinite scroll through
   10k files is ~50 such calls.
2. **`/img` first transform of a 1600x1200 JPEG to a 400 px thumbnail: ~0.63-0.67 s**, and the
   response is AVIF. Hypothesis: GD's AVIF encoder (libavif at its default speed) dominates, since
   decode + resize of a 2 MP JPEG is far cheaper; a WebP-first grid thumbnail, or a faster AVIF speed
   setting, should cut it several-fold. The UI fires one per large image in view (cached afterwards: 30 ms).
3. **Usage recompute: 0.55-0.70 s for 11k files** (cached answer: ~40 ms). Hypothesis: a recursive
   `listContents()` + `fileSize()` stat of every file on each recompute; acceptable behind the 15 min
   cache, but it grows linearly with the tenant and runs on the request path.
4. **The JSON backend makes writes and search pay for the whole disk**: upload 10 KB 230 ms on JSON
   vs 47 ms on SQLite, upload 5 MB 409 vs 201 ms, search 220 vs 110 ms (the matching page is 6 KB).
   Hypothesis: every upload re-reads and rewrites the disk-wide `_fluxfiles/index.json` (+ `.bak`)
   and every search JSON-decodes all of it, so the cost scales with every file of every tenant on
   the disk, not with the folder or the result.
5. **Per-request floor ~18 ms before any route code, ~29-35 ms for a trivial authenticated route**
   (a static file through the same `php -S` + router: ~1-2 ms). Hypothesis: the `api/index.php`
   bootstrap (autoload, `.env` parse, `helpers.php`, locale, disk config, `FileManagerFactory::wire()`
   building every optional service, the rate-limiter file round trip) runs in full on every request;
   the UI makes 3 API calls before the first row, and every thumbnail, metadata and stat call pays it.

Also worth knowing:

- **UI first load: 635 KB raw / 122 KB gzip in 7 requests; first file row after 0.8-1.9 s cold
  (two runs, median of 10 loads each; this run is the slower one).**
  `index.html` is the largest single asset (280 KB raw as served, 51 KB gzip; it carries the whole
  Alpine template and the inlined locale), bigger than `fm.min.js` (115 KB / 32 KB). `php -S` sends
  everything uncompressed. The 10k folder shows its first row ~0.3 s later than the 1k folder,
  which is finding 1.
- **Select-all re-render of the ~200 rendered cards: ~65-70 ms**, one long frame.
- **Setup paths shipped to operators are much slower than they need to be** (not part of the
  budget, seen while building the harness): `bin/fluxfiles index` calls `indexFile()` +
  `trackParents()` per file outside an index batch, so each file rewrites the whole disk-wide
  `index.json` + `.bak` (O(n²)); it had not finished 11k files after 2.5 minutes, while the same
  indexer inside one `withIndexBatch()` takes 3.5-5 s. `scripts/migrate-json-to-db.php` upserts row
  by row in autocommit: roughly 100 s for 11k rows on SQLite (inferred from an early run's timings),
  1.4 s inside one transaction.

## The run

| | |
|---|---|
| date | 2026-12-11T16:25:36+00:00 |
| git_describe | core-v1.12.0 |
| git_commit | 8320b93f |
| os | Darwin 25.6.0 x86_64 |
| cpu | Intel(R) Core(TM) i7-9750H CPU @ 2.60GHz |
| cores | 12 |
| memory_gb | 16 |
| php | 8.2.35 |
| node | v24.21.0 |
| server | php -S (PHP_CLI_SERVER_WORKERS=4), opcache.enable_cli=1, memory_limit=256M |
| elapsed_s | 474 |
| load_avg_start | 22.77 37.14 74.09 |
| load_avg_end | 38.12 39.34 59.53 |

## API (ms, N=30 after 3 warmup; p50 / p95)

| Scenario | json p50 | json p95 | db p50 | db p95 | resp bytes |
|---|---:|---:|---:|---:|---:|
| Static file via router.php (no API, floor) | 1.16 | 3.39 | 1.86 | 2.06 | 18 |
| Public API route `/lang` (bootstrap, no JWT) | 18.15 | 24.95 | 19.85 | 26.98 | 892 |
| Trivial authed route `/modules/unavailable` | 28.65 | 33.57 | 35.03 | 41 | 40 |
| List 1k folder, page 1 (UI default: limit 200, date desc) | 152.01 | 225.98 | 116.97 | 146.56 | 104,404 |
| List 1k folder, page 2 (cursor) | 142.33 | 176.92 | 107.97 | 122.08 | 104,404 |
| List 1k folder, page 1 sorted by name | 142.38 | 186.29 | 108.76 | 169.84 | 104,404 |
| List 1k folder, unpaged (limit=0) | 164.38 | 200.55 | 162.39 | 309.03 | 521,543 |
| List 10k folder, page 1 (UI default) | 618.68 | 699.8 | 720.21 | 969.77 | 102,399 |
| List 10k folder, page 2 (cursor) | 600.15 | 775.21 | 805.44 | 1109.03 | 102,395 |
| List 10k folder, page 1 sorted by name | 739.57 | 937.51 | 739.15 | 1015.25 | 102,018 |
| Folder tree (root, dirs_only) | 35.89 | 45.78 | 50.21 | 140.32 | 583 |
| Search `file-0042` (limit 200) | 221.01 | 286.69 | 114.08 | 146.5 | 6,052 |
| Search, no match | 220.53 | 372.51 | 110.49 | 162.04 | 226 |
| Search folders | 40.93 | 47.99 | 39.24 | 48.82 | 129 |
| Usage dashboard (cached) | 38.91 | 49.72 | 44.16 | 68.79 | 738 |
| Usage dashboard (recomputed, 11k files) | 703.08 | 856.92 | 551.23 | 682.36 | 736 |
| Metadata get | 37.38 | 40.33 | 34.65 | 52.55 | 122 |
| File stat `/meta` | 40.2 | 49.11 | 42.15 | 70.78 | 95 |
| Upload 10 KB | 229.79 | 268.82 | 47.41 | 62.25 | 186 |
| Upload 5 MB | 409.02 | 592.28 | 201.09 | 385.96 | 188 |
| `/img` thumb width=400, first transform | 629.95 | 796.98 | 668.2 | 823.03 | 33,853 |
| `/img` thumb width=400, cached variant | 29.71 | 36.77 | 33.06 | 44.24 | 33,853 |

Setup (not part of the budget): json seed_s=6.59, json index_json_s=3.46, db seed_s=8.97, db index_json_s=4.81, db import_db_s=1.39

## UI (standalone `/public/`, Chromium headless, cold browser cache, N=10; p50 / p95)

| Folder | to interactive: raw / gzip / requests | to network idle: raw / gzip / requests | first file row ms | interactive ms | select-all ms |
|---|---|---|---|---|---|
| 1k | 635,229 / 121,890 / 7 | 805,077 / 291,359 / 13 | 1628.4 / 2231.6 | 1916.1 / 2502.7 | 69 / 100 |
| 10k | 633,225 / 121,592 / 7 | 667,660 / 155,646 / 9 | 1896.5 / 2256.1 | 2126.8 / 2446.8 | 66.4 / 106.9 |

First-load resources (1k folder, until interactive; gzip = level 6, what a gzip-enabled server would send):

| Resource | raw | gzip |
|---|---:|---:|
| `/assets/fm.min.css?v=db41989d14` | 89,374 | 15,936 |
| `/public/index.html?token=…&disk=local&path=f1k` | 279,594 | 51,079 |
| `/assets/fm.min.js?v=ad66175260` | 115,197 | 32,248 |
| `/assets/vendor/alpine/alpine.min.js?v=422c7d8cfa` | 46,346 | 16,685 |
| `/api/fm/license` | 151 | 126 |
| `/api/fm/quota?disk=local` | 163 | 127 |
| `/api/fm/list?disk=local&path=f1k&limit=200&sort=date&order=desc&type=all&compact_srcset=1` | 104,404 | 5,689 |

## Static payload

| File | raw bytes | gzip -6 |
|---|---:|---:|
| `public/index.html` | 237,658 | 37,419 |
| `assets/fm.min.js` | 115,197 | 32,120 |
| `assets/fm.min.css` | 89,374 | 15,996 |
| `assets/fm.js` | 275,466 | 69,116 |
| `assets/fm.css` | 129,338 | 24,096 |
| `assets/vendor/alpine/alpine.min.js` | 46,346 | 16,714 |

| File | lines |
|---|---:|
| `api/FileManager.php` | 6,093 |
| `api/index.php` | 987 |
| `assets/fm.js` | 5,830 |
| `assets/fm.css` | 4,271 |
| `public/index.html` | 2,911 |
