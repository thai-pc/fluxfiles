// FluxFiles UI performance: first load of the standalone /public/ UI on the seeded 1k and 10k folders.
//
//   PERF_TOKEN=<jwt> node scripts/perf/ui.mjs --base=http://127.0.0.1:PORT [--runs=10] [--warmup=1] --out=ui.json
//
// Uses the Playwright install of packages/core/tests/browser (npm install there; npx playwright install chromium).
// Every run is a fresh browser context, so the HTTP cache is cold. Needs a server started with
// FLUXFILES_DEV_TOKEN_URL=1 (run.sh does that): the dev-only ?token= boot is the simplest way in.
//
// Per run:
//   bytes_raw / bytes_gzip  every response body received until "interactive" (gzip = level 6 of
//                           text bodies, what a gzip-enabled server sends; php -S sends raw)
//   bytes_all_*             the same until the network is idle (adds the grid thumbnails)
//   first_row_ms            navigation start -> the first FILE card (not a folder) is in the DOM,
//                           taken at the next animation frame
//   interactive_ms          max(first_row, end of the last long task) once 1 s passes with no long task
//   select_all_ms           selectAll() on the Alpine component -> two animation frames later, with
//                           every rendered card marked .selected
import { createRequire } from 'node:module';
import { writeFileSync } from 'node:fs';
import { gzipSync } from 'node:zlib';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const here = dirname(fileURLToPath(import.meta.url));
const browserDir = join(here, '..', '..', 'packages', 'core', 'tests', 'browser');
const args = Object.fromEntries(process.argv.slice(2).map((a) => {
  const m = a.match(/^--([a-z-]+)(?:=(.*))?$/s);
  return m ? [m[1], m[2] ?? '1'] : [a, '1'];
}));
const base = (args.base || '').replace(/\/$/, '');
const runs = Number(args.runs || 10);
const warmup = Number(args.warmup ?? 1);
const token = process.env.PERF_TOKEN || '';
if (!base || !token || !args.out) {
  console.error('ui: --base, --out and PERF_TOKEN are required');
  process.exit(1);
}

let chromium;
try {
  ({ chromium } = createRequire(join(browserDir, 'package.json'))('@playwright/test'));
} catch {
  console.error('ui: Playwright missing. Run: cd packages/core/tests/browser && npm install && npx playwright install chromium');
  process.exit(1);
}

const isText = (type) => /^(text\/|application\/(json|javascript|x-javascript)|image\/svg)/.test(type || '');

const INIT = () => {
  const p = (window.__perf = { firstRow: null, longEnd: 0, lastLong: 0 });
  new PerformanceObserver((list) => {
    for (const e of list.getEntries()) {
      p.longEnd = Math.max(p.longEnd, e.startTime + e.duration);
      p.lastLong = performance.now();
    }
  }).observe({ type: 'longtask', buffered: true });
  const isFileCard = () => {
    for (const el of document.querySelectorAll('.file-card .fname')) {
      if (/^file-/.test(el.textContent || '')) return true;
    }
    return false;
  };
  const mo = new MutationObserver(() => {
    if (p.firstRow === null && isFileCard()) {
      p.firstRow = -1;
      mo.disconnect();
      requestAnimationFrame(() => { p.firstRow = performance.now(); });
    }
  });
  document.addEventListener('DOMContentLoaded', () => mo.observe(document.body, { childList: true, subtree: true }));
};

async function once(browser, folder) {
  const context = await browser.newContext({ viewport: { width: 1280, height: 800 } });
  const page = await context.newPage();
  await page.addInitScript(INIT);
  const bodies = [];
  page.on('requestfinished', async (req) => {
    try {
      const res = await req.response();
      if (!res) return;
      const body = await res.body();
      const type = res.headers()['content-type'] || '';
      bodies.push({ url: req.url(), type, raw: body.length, gzip: isText(type) ? gzipSync(body, { level: 6 }).length : body.length, t: Date.now() });
    } catch { /* body unavailable (redirect etc.) */ }
  });
  const t0 = Date.now();
  await page.goto(`${base}/public/index.html?token=${token}&disk=local&path=${folder}`, { waitUntil: 'commit' });
  await page.waitForFunction(() => window.__perf && window.__perf.firstRow > 0, null, { timeout: 60_000, polling: 50 });
  // Interactive: 1 s without a long task after the first row (cap 20 s).
  const m = await page.evaluate(async () => {
    const p = window.__perf;
    const start = performance.now();
    while (performance.now() - Math.max(p.firstRow, p.lastLong) < 1000 && performance.now() - start < 20_000) {
      await new Promise((r) => setTimeout(r, 50));
    }
    return { firstRow: p.firstRow, interactive: Math.max(p.firstRow, p.longEnd) };
  });
  const tInteractive = t0 + m.interactive;
  const selectAll = await page.evaluate(async () => {
    const app = window.Alpine.$data(document.querySelector('.ff-app'));
    const t = performance.now();
    app.selectAll();
    await new Promise((r) => requestAnimationFrame(() => requestAnimationFrame(r)));
    const ms = performance.now() - t;
    const cards = document.querySelectorAll('.file-card').length;
    const sel = document.querySelectorAll('.file-card.selected').length;
    return { ms, cards, sel, selected: app.selected.length };
  });
  if (selectAll.sel < selectAll.cards) throw new Error(`select-all marked ${selectAll.sel}/${selectAll.cards} cards`);
  // Then everything the page pulls on its own (grid thumbnails via /img) until the network is idle.
  await page.waitForLoadState('networkidle', { timeout: 30_000 }).catch(() => {});
  await page.waitForTimeout(200); // let requestfinished handlers settle
  const loaded = bodies.filter((b) => b.t <= tInteractive + 50);
  const all = [...bodies];
  await context.close();
  return {
    first_row_ms: m.firstRow,
    interactive_ms: m.interactive,
    select_all_ms: selectAll.ms,
    selected: selectAll.selected,
    rendered_cards: selectAll.cards,
    bytes_raw: loaded.reduce((s, b) => s + b.raw, 0),
    bytes_gzip: loaded.reduce((s, b) => s + b.gzip, 0),
    requests: loaded.length,
    bytes_all_raw: all.reduce((s, b) => s + b.raw, 0),
    bytes_all_gzip: all.reduce((s, b) => s + b.gzip, 0),
    requests_all: all.length,
    resources: loaded.map(({ url, type, raw, gzip }) => ({ url: url.replace(base, '').replace(/token=[^&]+/, 'token=…'), type, raw, gzip })),
  };
}

const pct = (xs, p) => {
  const s = [...xs].sort((a, b) => a - b);
  return Math.round(s[Math.max(0, Math.ceil(p * s.length) - 1)] * 10) / 10;
};

const browser = await chromium.launch();
const out = { runs, warmup, viewport: '1280x800', browser: browser.version(), folders: {} };
for (const [label, folder] of [['1k', 'f1k'], ['10k', 'f10k']]) {
  const samples = [];
  for (let i = 0; i < warmup + runs; i++) {
    const r = await once(browser, folder);
    if (i >= warmup) samples.push(r);
  }
  const med = (k) => pct(samples.map((s) => s[k]), 0.5);
  const stat = (k) => ({ p50: pct(samples.map((s) => s[k]), 0.5), p95: pct(samples.map((s) => s[k]), 0.95) });
  out.folders[label] = {
    bytes_raw: med('bytes_raw'),
    bytes_gzip: med('bytes_gzip'),
    requests: med('requests'),
    bytes_all_raw: med('bytes_all_raw'),
    bytes_all_gzip: med('bytes_all_gzip'),
    requests_all: med('requests_all'),
    rendered_cards: samples[0].rendered_cards,
    selected: samples[0].selected,
    first_row_ms: stat('first_row_ms'),
    interactive_ms: stat('interactive_ms'),
    select_all_ms: stat('select_all_ms'),
  };
  if (label === '1k') out.first_load_resources = samples[0].resources.map(({ url, raw, gzip }) => ({ url, raw, gzip }));
  const f = out.folders[label];
  console.error(`  ui ${label}: first row ${f.first_row_ms.p50} ms, interactive ${f.interactive_ms.p50} ms, select-all ${f.select_all_ms.p50} ms, ${f.bytes_raw} B raw / ${f.bytes_gzip} B gzip in ${f.requests} requests; until idle ${f.bytes_all_raw} B in ${f.requests_all}`);
}
await browser.close();
writeFileSync(args.out, JSON.stringify(out, null, 2) + '\n');
