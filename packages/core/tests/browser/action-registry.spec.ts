import { test, expect, type Page } from '@playwright/test';
import { readFileSync, writeFileSync, existsSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { mintTokenWithClaims } from './helpers';

/**
 * The desktop context menu is built from the action registry (assets/src/actions/registry.js).
 * This spec pins what the user sees and what a click does, for a matrix of tokens x item
 * types: the visible entries (label, order, disabled, title) and, per entry, the handler it
 * runs plus the selection/detail state it leaves behind.
 *
 * action-registry.snapshot.json was first written from the hand-written menu this registry
 * replaced, so the registry is proven identical to it. Re-write it deliberately with
 * `FF_WRITE_SNAPSHOT=1 npx playwright test action-registry` when the menu changes on purpose.
 * action-registry-surfaces.snapshot.json does the same for the mobile sheet, bottom bar, toolbar
 * bulk buttons and the "more" menu, and the detail panel's action rows ('panel'),
 * recorded from their hand-written markup. In CI a missing
 * snapshot fails the run instead of being written.
 */

// The legal-hold tooltip formats a date: pin the zone so the snapshot is machine-independent.
test.use({ timezoneId: 'UTC', locale: 'en-US' });

const SNAPSHOT = join(dirname(fileURLToPath(import.meta.url)), 'action-registry.snapshot.json');

const PAID = {
  allow_versioning: true, allow_ai_vision: true, allow_ocr: true, allow_virus_scan: true,
  allow_backup: true, allow_legal_hold: true, disks: ['local', 's3'],
};
const ALL_MODULES = ['versioning', 'ai', 'ocr', 'virus', 'backup', 'legal-hold'];
const RW = ['read', 'write', 'delete'];

type Scenario = { claims: Record<string, unknown>; unavailable?: string[]; license?: boolean };

const SCENARIOS: Record<string, Scenario> = {
  'full': { claims: {} },
  'read-only': { claims: { perms: ['read'] } },
  'write-no-delete': { claims: { perms: ['read', 'write'] } },
  'delete-no-write': { claims: { perms: ['read', 'delete'] } },
  'write-only': { claims: { perms: ['write'] } },
  'owner-only': { claims: { owner_only: true } },
  'audit-admin': { claims: { perms: [...RW, 'audit'] } },
  'paid-on': { claims: { ...PAID } },
  'paid-on-audit': { claims: { ...PAID, perms: [...RW, 'audit'] } },
  'paid-on-read-only': { claims: { ...PAID, perms: ['read'] } },
  'paid-on-write-only': { claims: { ...PAID, perms: ['write'] } },
  'paid-on-single-disk': { claims: { ...PAID, disks: ['local'] } },
  'paid-unavailable': { claims: { ...PAID, perms: [...RW, 'audit'] }, unavailable: ALL_MODULES },
  'paid-partly-unavailable': { claims: { ...PAID, perms: [...RW, 'audit'] }, unavailable: ['ocr', 'backup'] },
  'pro-hints-locked': { claims: { pro_hints: true, perms: [...RW, 'audit'] }, license: true },
  'dlp-and-misc-flags': { claims: { allow_optimize: true, allow_url_import: true, allow_sso: true, perms: RW } },
};

// Items as /api/fm/list returns them. Odd names (constructor, __proto__) guard key-indexed state.
const ITEMS: Record<string, Record<string, unknown>> = {
  'png': { key: 'a.png', name: 'a.png', type: 'file', url: 'http://x/a.png', on_hold: false },
  'png-no-url': { key: 'b.png', name: 'b.png', type: 'file', on_hold: false },
  'txt': { key: 'n.txt', name: 'n.txt', type: 'file', url: 'http://x/n.txt', on_hold: false },
  'svg': { key: 'v.svg', name: 'v.svg', type: 'file', url: 'http://x/v.svg', on_hold: false },
  'dir': { key: 'docs', name: 'docs', type: 'dir', on_hold: false },
  'held-png': { key: 'h.png', name: 'h.png', type: 'file', url: 'http://x/h.png', on_hold: true, hold_id: 'h1', hold_placed_at: 1700000000, hold_placed_by: 'admin' },
  'held-dir': { key: 'hd', name: 'hd', type: 'dir', on_hold: true, hold_id: 'h2' },
  // No on_hold field at all: the menu must pass undefined through untouched (Alpine then disables Delete).
  'no-hold-field': { key: 'z.png', name: 'z.png', type: 'file', url: 'http://x/z.png' },
  'odd-constructor': { key: 'constructor', name: 'constructor', type: 'dir', on_hold: false },
  'odd-proto': { key: '__proto__', name: '__proto__', type: 'file', url: 'http://x/p', on_hold: false },
};

const STUBBED = ['openRename', 'openVersionHistory', 'openAiVision', 'openModule', 'openVirusScan',
  'openBackup', 'openLegalHold', 'copyUrl', 'downloadFile', 'openBulkMove', 'confirmDelete'];

async function enumerate(page: Page, items: typeof ITEMS, stubbed: string[]) {
  return page.evaluate(async ({ items, stubbed }) => {
    const w = window as any;
    const vm = w.Alpine.$data(document.querySelector('.ff-app'));
    const tick = () => new Promise<void>((r) => w.Alpine.nextTick(r));
    const log: string[] = [];
    for (const m of stubbed) vm[m] = (it: any, on?: any) => { log.push(`${m}(${typeof it === 'string' ? `${it},${on && on.key}` : it && it.key})`); };
    const visible = () => [...document.querySelectorAll('.ff-context-menu button')].filter(
      (b) => (b as HTMLElement).style.display !== 'none') as HTMLButtonElement[];
    const open = async (item: any) => {
      vm.closeDesktopContextMenu();
      await tick();
      vm.itemContextMenu(item, { clientX: 100, clientY: 100 });
      await tick();
      // The previous menu's body can still be on its way out (x-show leave transition, then x-if
      // removal): wait until the rendered entries and the divider have stopped changing.
      let last = '', same = 0;
      for (let n = 0; n < 300 && same < 5; n++) {
        await new Promise((r) => setTimeout(r, 4));
        const sig = document.querySelectorAll('.ff-context-menu button').length + '/' + document.querySelectorAll('.ff-context-menu .ff-more-divider').length;
        same = sig === last ? same + 1 : 0; last = sig;
      }
    };
    const out: Record<string, string[]> = {};
    for (const [name, item] of Object.entries(items)) {
      await open(item);
      const n = visible().length;
      const lines: string[] = [];
      for (let i = 0; i < n; i++) {
        await open(item);
        const btn = visible()[i];
        const text = (btn.textContent || '').replace(/\s+/g, ' ').trim();
        const head = text + (btn.disabled ? ' [disabled]' : '') + (btn.getAttribute('title') ? ` title=${btn.getAttribute('title')}` : '')
          + (btn.classList.contains('ff-more-danger') ? ' [danger]' : '');
        vm.selected = []; vm.detailFile = null; vm.activeTab = 'none';
        log.length = 0;
        btn.click();
        await tick();
        lines.push(`${head} => ${log.join(',') || '-'} sel=${vm.selected.map((f: any) => f.key).join('|')} detail=${vm.detailFile && vm.detailFile.key} tab=${vm.activeTab} closed=${vm.desktopContextMenu === null}`);
      }
      await open(item);
      lines.push(`divider=${document.querySelectorAll('.ff-context-menu .ff-more-divider').length}`);
      out[name] = lines;
    }
    vm.closeDesktopContextMenu();
    return out;
  }, { items, stubbed });
}

/** Load the standalone UI with a token and let the lazy licence / module lookups settle. */
async function boot(page: Page, sc: Scenario, query = '') {
  if (sc.license) {
    await page.route('**/api/fm/license', (r) => r.fulfill({ status: 200, contentType: 'application/json',
      body: JSON.stringify({ data: { modules: [], unknown: false }, error: null }) }));
  }
  await page.route('**/api/fm/modules/unavailable', (r) => r.fulfill({ status: 200, contentType: 'application/json',
    body: JSON.stringify({ data: { unavailable: sc.unavailable || [] }, error: null }) }));
  await page.goto(`/public/index.html?token=${mintTokenWithClaims(sc.claims)}&disk=local${query}`);
  await expect(page.locator('.ff-app')).toBeVisible({ timeout: 15_000 });
  await page.waitForFunction(() => {
    const w = window as any;
    const vm = w.Alpine && w.Alpine.$data(document.querySelector('.ff-app'));
    return vm && !vm.loading;
  });
  // Await the lookups themselves (both are idempotent) instead of sleeping.
  await page.evaluate(async () => {
    const vm = (window as any).Alpine.$data(document.querySelector('.ff-app'));
    await Promise.all([vm.loadModulesUnavailable(), vm.loadLicense()]);
  });
  await page.unroute('**/api/fm/modules/unavailable');
  await page.unroute('**/api/fm/license').catch(() => {});
}

/** Run `fn` for every name on a small pool of pages (the work is client-side, the pages are independent). */
async function pooled<T>(page: Page, names: string[], fn: (page: Page, name: string) => Promise<T>, size = 4): Promise<Record<string, T>> {
  const pages = [page];
  for (let i = 1; i < Math.min(size, names.length); i++) pages.push(await page.context().newPage());
  const res: Record<string, T> = {};
  let next = 0;
  await Promise.all(pages.map(async (pg) => {
    while (next < names.length) { const name = names[next++]; res[name] = await fn(pg, name); }
  }));
  for (const pg of pages.slice(1)) await pg.close();
  const ordered: Record<string, T> = {};
  for (const n of names) ordered[n] = res[n];
  return ordered;
}

/** Write the snapshot on request; in CI a missing file is a failure, never a silent rewrite. */
function checkSnapshot(file: string, actual: unknown, packed = false) {
  const write = () => (packed ? writePacked(file, actual as Flat) : writeFileSync(file, JSON.stringify(actual, null, 1) + '\n'));
  if (process.env.FF_WRITE_SNAPSHOT === '1') {
    write();
    return;
  }
  if (!existsSync(file)) {
    if (process.env.CI) throw new Error(`snapshot ${file} is missing; run with FF_WRITE_SNAPSHOT=1 and commit it`);
    write();
    return;
  }
  const saved = JSON.parse(readFileSync(file, 'utf8'));
  expect(actual).toEqual(packed ? unpack(saved) : saved);
}

// The surfaces snapshot stores each distinct line once ("lines") and every list as indexes into it
// ("data"), which keeps the file a third of its flat size. Compared in the flat form, so a failure
// diffs readable lines, not indexes.
type Flat = Record<string, Record<string, Record<string, string[]>>>;
function pack(flat: Flat) {
  const lines: string[] = []; const at = new Map<string, number>();
  const data: Record<string, Record<string, Record<string, number[]>>> = {};
  for (const [sc, surfaces] of Object.entries(flat)) {
    data[sc] = {};
    for (const [sf, m] of Object.entries(surfaces)) {
      data[sc][sf] = {};
      for (const [k, ls] of Object.entries(m)) {
        data[sc][sf][k] = ls.map((l) => { if (!at.has(l)) { at.set(l, lines.length); lines.push(l); } return at.get(l)!; });
      }
    }
  }
  return { lines, data };
}
function unpack(p: ReturnType<typeof pack>): Flat {
  const flat: Flat = {};
  for (const [sc, surfaces] of Object.entries(p.data)) {
    flat[sc] = {};
    for (const [sf, m] of Object.entries(surfaces)) {
      flat[sc][sf] = {};
      for (const [k, ix] of Object.entries(m)) flat[sc][sf][k] = ix.map((i) => p.lines[i]);
    }
  }
  return flat;
}
function writePacked(file: string, flat: Flat) {
  const p = pack(flat);
  writeFileSync(file, `{\n"lines": [\n${p.lines.map((l) => JSON.stringify(l)).join(',\n')}\n],\n"data": {\n`
    + Object.entries(p.data).map(([k, v]) => `${JSON.stringify(k)}: ${JSON.stringify(v)}`).join(',\n') + '\n}\n}\n');
}

test('context menu: entries, order, state and handlers per token x item', async ({ page }) => {
  test.setTimeout(120_000);
  const actual = await pooled(page, Object.keys(SCENARIOS), async (pg, name) => {
    await boot(pg, SCENARIOS[name]);
    return enumerate(pg, ITEMS, STUBBED);
  });

  // Sanity of the matrix (read-only has no mutation entries, paid gates follow claims).
  const heads = (sc: string, item: string) => actual[sc][item].map((l) => l.split(' => ')[0]);
  expect(heads('read-only', 'png')).not.toContain('Rename');
  expect(heads('read-only', 'png').join()).not.toMatch(/Delete/);
  expect(heads('full', 'png')[0]).toBe('Info');
  expect(heads('full', 'png').some((h) => h.startsWith('Delete'))).toBe(true);
  expect(heads('paid-on', 'png').join()).toMatch(/Extract text/);
  expect(heads('paid-unavailable', 'png').join()).not.toMatch(/Extract text/);

  checkSnapshot(SNAPSHOT, actual);
});

// ---------------------------------------------------------------------------------------
// The other surfaces built from the same registry: the mobile action sheet ('sheet'), the
// mobile bottom bar ('bar'), the toolbar's contextual bulk buttons ('bulk') and the selection
// section of the mobile "more" menu ('more'). Same idea as the context menu above: the
// snapshot was recorded from the hand-written HTML these surfaces had before, and per entry
// it pins the visible text, order, disabled/title state, the icon (size, viewBox and a hash of
// the computed stroke/fill of every shape), the attributes, the handler called with its
// arguments and what a click leaves behind (selection, detail, whether the surface closed).
// ---------------------------------------------------------------------------------------

const SURFACES_SNAPSHOT = join(dirname(fileURLToPath(import.meta.url)), 'action-registry-surfaces.snapshot.json');

const SURFACE_STUBS = [...STUBBED, 'openCrossDisk', 'bulkDownload', 'selectMultiple', 'downloadZip', 'optimizeFiles',
  'selectFile', 'openEditor', 'openOffice', 'openEsign', 'openLinkModal', 'openChmod', 'extractZip'];

// The detail panel's action rows ('panel'): more item types, so the editor / Office / e-sign /
// extract gates (which look at the extension) are each hit.
const PANEL_ITEMS: Record<string, Record<string, unknown>> = {
  ...ITEMS,
  'zip': { key: 'z.zip', name: 'z.zip', type: 'file', url: 'http://x/z.zip', on_hold: false },
  'docx': { key: 'd.docx', name: 'd.docx', type: 'file', url: 'http://x/d.docx', on_hold: false },
  'pdf': { key: 'p.pdf', name: 'p.pdf', type: 'file', url: 'http://x/p.pdf', on_hold: false },
  'js': { key: 's.js', name: 's.js', type: 'file', url: 'http://x/s.js', on_hold: false },
};
// Full item list for the 'one selected' state; the other selection states use these only.
const PANEL_FEW = ['png', 'dir', 'held-png', 'zip'];

// Selections the bar / bulk / more surfaces are rendered for.
const SELECTIONS: Record<string, { items: string[]; detail?: string | null; busy?: boolean }> = {
  'none': { items: [] },
  'one-png': { items: ['png'], detail: 'png' },
  'one-png-no-detail': { items: ['png'], detail: null },
  'one-no-url': { items: ['png-no-url'], detail: 'png-no-url' },
  'one-dir': { items: ['dir'], detail: 'dir' },
  'one-held': { items: ['held-png'], detail: 'held-png' },
  'two-files': { items: ['png', 'txt'], detail: 'png' },
  'file-and-dir': { items: ['png', 'dir'], detail: 'png' },
  'held-among-three': { items: ['png', 'held-dir', 'txt'], detail: 'png' },
  'odd-names': { items: ['odd-constructor', 'odd-proto'], detail: 'odd-proto' },
  'busy': { items: ['png', 'txt'], detail: 'png', busy: true },
};

// State dimensions beyond the token: query string and a setup run once the app is up.
const VARIANTS: Record<string, { sc: string; query?: string; setup?: string }> = {
  'rtl': { sc: 'paid-on-audit', query: '&locale=ar' },
  'dark': { sc: 'paid-on-audit', query: '&theme=dark' },
  's3-disk': { sc: 'paid-on', setup: "vm.currentDisk = 's3'" },
  'trash-open': { sc: 'paid-on-audit', setup: 'vm.showTrash = true' },
  'picker-multiple': { sc: 'paid-on', setup: "vm.config.mode = 'picker'; vm.config.multiple = true" },
  'picker-single': { sc: 'paid-on', setup: "vm.config.mode = 'picker'; vm.config.multiple = false" },
  'sftp': { sc: 'panel-tools', setup: "vm.diskDriver = 'sftp'" },
  'sftp-owner-only': { sc: 'panel-owner', setup: "vm.diskDriver = 'sftp'" },
};

// The selection surfaces depend on perms and the download/zip/optimize flags only, so they run
// for a subset of the tokens (the sheet, which also follows the paid gates, runs for all).
const SELECTION_SCENARIOS = new Set(['full', 'read-only', 'write-no-delete', 'delete-no-write', 'owner-only',
  'paid-on', 'dlp-and-misc-flags', 'no-zip', 'no-download']);

const EXTRA: Record<string, Scenario> = {
  'panel-owner': { claims: { owner_only: true, allow_zip: false, allow_extract: false, allow_download: false } },
  'panel-tools': { claims: { ...PAID, allow_share: true, allow_intake: true, allow_code_edit: true, allow_optimize: true,
    office_url: 'https://o.example/?u={url}', esign_url: 'https://s.example/', perms: [...RW, 'audit'] } },
  'no-zip': { claims: { allow_zip: false } },
  'no-download': { claims: { allow_download: false, allow_optimize: true } },
};

async function surfaceSnapshot(page: Page, setup: string | undefined, withSelection: boolean) {
  return page.evaluate(async ({ items, sels, stubbed, setup, panelItems, few }) => {
    const w = window as any;
    const root = document.querySelector('.ff-app') as HTMLElement;
    const vm = w.Alpine.$data(root);
    const tick = () => new Promise<void>((r) => w.Alpine.nextTick(r));
    if (setup) new Function('vm', setup)(vm);
    await tick();
    const log: string[] = [];
    const arg = (a: any) => (a && typeof a === 'object' && !Array.isArray(a) ? (a.key ?? JSON.stringify(a)) : JSON.stringify(a));
    for (const m of stubbed) vm[m] = (...a: any[]) => { log.push(`${m}(${a.map(arg).join(',')})`); };

    const vtext = (el: Node): string => {
      let out = '';
      el.childNodes.forEach((n) => {
        if (n.nodeType === 3) out += n.textContent;
        else if (n.nodeType === 1 && (n as HTMLElement).style.display !== 'none') out += vtext(n);
      });
      return out;
    };
    const hash = (s: string) => { let h = 5381; for (let i = 0; i < s.length; i++) h = ((h * 33) ^ s.charCodeAt(i)) >>> 0; return h.toString(16); };
    const iconSig = (b: HTMLElement) => {
      const svg = b.querySelector('svg');
      if (!svg) return 'icon=none';
      const parts: string[] = [];
      svg.querySelectorAll('*').forEach((el) => {
        if (el.tagName === 'g') return;
        const cs = getComputedStyle(el);
        const at = [...el.getAttributeNames()].sort().filter((n) => !['class', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin', 'fill'].includes(n)).map((n) => `${n}=${el.getAttribute(n)}`);
        // fill="currentColor" lives on a shape (the AI-vision dot): its own attribute wins.
        parts.push([el.tagName, ...at, cs.stroke, cs.strokeWidth, cs.fill, cs.strokeLinecap, cs.strokeLinejoin].join('|'));
      });
      return `icon=${svg.getAttribute('width')}x${svg.getAttribute('height')}@${svg.getAttribute('viewBox')}#${hash(parts.join(';'))}`;
    };
    const KNOWN = ['primary', 'danger', 'ff-more-danger', 'ff-sheet-danger'];
    const head = (b: HTMLButtonElement, color: boolean) => {
      const attrs = b.getAttributeNames().filter((n) => !['class', 'style', 'title', 'disabled'].includes(n) && !n.startsWith('x-') && !n.startsWith(':') && !n.startsWith('@')).sort().map((n) => `${n}=${b.getAttribute(n)}`);
      const cls = KNOWN.filter((c) => b.classList.contains(c));
      return vtext(b).replace(/\s+/g, ' ').trim() + (b.disabled ? ' [disabled]' : '') + (b.getAttribute('title') ? ` title=${b.getAttribute('title')}` : '')
        + (cls.length ? ` cls=${cls.join('.')}` : '') + (attrs.length ? ` attrs=${attrs.join(',')}` : '') + ` ${iconSig(b)}` + (color ? ` color=${getComputedStyle(b).color}` : '');
    };
    const vis = (sel: string) => [...document.querySelectorAll(sel)].filter((b) => (b as HTMLElement).style.display !== 'none') as HTMLButtonElement[];
    const keys = (l: any[]) => l.map((f) => f && f.key).join('|');
    const done = (b: HTMLButtonElement) => b.click();

    const out: Record<string, Record<string, string[]>> = { sheet: {}, bar: {}, more: {}, bulk: {}, panel: {} };

    // Mobile action sheet: one list per item. closeActionSheet is stubbed to a log entry so the
    // sheet stays open between clicks (x-show children wait for the sheet's leave transition, so a
    // real close/reopen loop is racy and slow) and the log pins the close-before-handler ORDER.
    const realClose = vm.closeActionSheet;
    vm.closeActionSheet = () => { log.push('closeActionSheet()'); };
    // x-show children of the sheet update after its transition promise, not within one tick: wait
    // until the visible set has been unchanged for a few frames.
    const open = async (item: any) => {
      vm.mobileActionSheet = item; await tick();
      let last = '', same = 0;
      for (let n = 0; n < 100 && same < 5; n++) {
        await new Promise((r) => setTimeout(r, 8));
        const sig = vis('.ff-sheet-actions button').map((b) => vtext(b)).join('/');
        same = sig === last ? same + 1 : 0; last = sig;
      }
    };
    for (const [name, item] of Object.entries(items) as [string, any][]) {
      await open(item);
      const n = vis('.ff-sheet-actions button').length;
      const lines: string[] = [];
      for (let i = 0; i < n; i++) {
        const btn = vis('.ff-sheet-actions button')[i];
        if (!btn) throw new Error(`sheet ${name} i=${i} n=${n} now=${vis('.ff-sheet-actions button').map((b) => vtext(b).trim()).join('/')} lines=${lines.join(' ## ')}`);
        const h = head(btn, false);
        vm.selected = []; vm.detailFile = null; vm.activeTab = 'none'; log.length = 0;
        done(btn);
        lines.push(`${h} => ${log.join(',') || '-'} sel=${keys(vm.selected)} detail=${vm.detailFile && vm.detailFile.key} tab=${vm.activeTab} sheet=${vm.mobileActionSheet && vm.mobileActionSheet.key}`);
        vm.selected = []; vm.detailFile = null;
        await tick();
      }
      lines.push(`divider=${document.querySelectorAll('.ff-sheet-divider').length} title=${document.querySelector('.ff-sheet-title')?.textContent}`);
      lines.push(`cancel=${(document.querySelector('.ff-sheet-cancel') as HTMLElement)?.textContent}`);
      out.sheet[name] = lines;
    }
    vm.closeActionSheet = realClose;
    vm.mobileActionSheet = null;

    // Selection surfaces.
    const moreEl = document.querySelector('.ff-mobile-more') as HTMLElement;
    const moreData = () => w.Alpine.$data(moreEl);
    const apply = (s: any) => {
      vm.selected = s.items.map((n: string) => items[n]);
      vm.detailFile = s.detail ? items[s.detail] : null;
      vm.zipBusy = !!s.busy; vm.optimizeBusy = !!s.busy;
      moreData().open = true;
    };
    const moreButtons = () => {
      const all = vis('.ff-more-menu > button');
      const at = all.findIndex((b) => vtext(b).trim().startsWith((vm.t('filter.label') || 'Filter')));
      return at < 0 ? all : all.slice(at + 1);
    };
    const surfaces: [string, () => HTMLButtonElement[], boolean][] = [
      ['bar', () => vis('.ff-bottom-bar-actions button'), true],
      ['bulk', () => vis('.ff-toolbar-context button'), false],
      ['more', moreButtons, false],
    ];
    // Wait until a surface's visible set has been unchanged for a few frames (x-show children of a
    // transitioning ancestor update after its transition promise, not within one tick).
    const stable = async (list: () => HTMLButtonElement[]) => {
      let last = '', same = 0;
      for (let n = 0; n < 150 && same < 5; n++) {
        await new Promise((r) => setTimeout(r, 8));
        const sig = list().map((b) => vtext(b)).join('/');
        same = sig === last ? same + 1 : 0; last = sig;
      }
    };
    for (const [sname, s] of Object.entries(sels) as [string, any][]) {
      for (const [surf, list, color] of surfaces) {
        apply(s); await tick(); await stable(list);
        const btns = list();
        // Heads first (nothing clicked yet), then each click, re-applying the state synchronously
        // afterwards so the surface never gets to hide and race its own re-show.
        const heads = btns.map((b) => head(b, color));
        const lines: string[] = [];
        for (let i = 0; i < btns.length; i++) {
          log.length = 0;
          done(btns[i]);
          lines.push(`${heads[i]} => ${log.join(',') || '-'} sel=${keys(vm.selected)} detail=${vm.detailFile && vm.detailFile.key} open=${moreData().open}`);
          apply(s);
        }
        await tick();
        if (surf === 'more') lines.push(`selection dividers shown=${[...document.querySelectorAll('.ff-more-menu .ff-more-divider')].filter((d) => (d as HTMLElement).style.display !== 'none').length}`);
        if (surf === 'bar') lines.push(`count=${document.querySelector('.ff-bottom-bar-count')?.textContent} shown=${(document.querySelector('.ff-bottom-bar') as HTMLElement).style.display !== 'none'}`);
        out[surf][sname] = lines;
      }
    }

    // Detail panel action rows (.detail-actions): per item, for the item selected alone, for nothing
    // selected and for a second item selected too (picker "Select" switches on that), and per tab
    // (the rows live in the Info tab only). Rows are the visible buttons; the head also pins the
    // full class list. Clicks log the handler call and what it leaves in selection/detail/tab.
    const shown = (b: HTMLElement) => { for (let e: HTMLElement | null = b; e && e !== root; e = e.parentElement) if (e.style.display === 'none') return false; return true; };
    const rows = () => ([...document.querySelectorAll('.detail-actions button')] as HTMLButtonElement[]).filter(shown);
    // Wait for the EXPECTED rows, not for a quiet period: a stale set can look quiet for longer than any
    // fixed window when the machine is busy (hides and shows are delayed, timers are throttled). Expected =
    // the registry's own list for the open file on the Info tab, nothing on any other tab or without a
    // file; the header name (rendered in the same flush) must match too. Then a short quiet check.
    const labels = () => rows().map((b) => vtext(b).replace(/\s+/g, ' ').trim()).join('|');
    const expected = () => (vm.activeTab !== 'info' || !vm.detailFile ? ''
      : [...vm.actionsFor('panel', vm.detailFile, 'main'), ...vm.actionsFor('panel', vm.detailFile, 'danger')].map((a: any) => a.label).join('|'));
    const settle = async () => {
      await tick();
      const want = () => (vm.detailFile ? vm.detailFile.name : '');
      for (let n = 0; n < 1250 && ((document.querySelector('.ff-detail-header h3')?.textContent ?? '') !== want() || labels() !== expected()); n++) await new Promise((r) => setTimeout(r, 8));
      let last = '', same = 0;
      for (let n = 0; n < 100 && same < 3; n++) {
        await new Promise((r) => setTimeout(r, 8));
        const sig = labels();
        same = sig === last ? same + 1 : 0; last = sig;
      }
    };
    const states: Record<string, (item: any) => any[]> = {
      one: (item) => [item],
      none: () => [],
      two: (item) => [item, panelItems.png === item ? panelItems.txt : panelItems.png],
    };
    const place = (item: any, state: string, busy: boolean) => {
      vm.selected = states[state](item); vm.detailFile = item; vm.activeTab = 'info';
      vm.zipBusy = busy; vm.optimizeBusy = busy;
    };
    const panelRows = async (name: string, item: any, state: string, busy: boolean) => {
      place(item, state, busy); await settle();
      const btns = rows();
      // Colour and class list only when they differ from a plain row's (the red Delete row, a stray class).
      const probe = document.createElement('button'); probe.className = 'detail-btn';
      (btns[0] ? btns[0].parentElement! : document.querySelector('.detail-actions')!).appendChild(probe);
      const base = getComputedStyle(probe).color; probe.remove();
      const heads = btns.map((b) => head(b, false) + (getComputedStyle(b).color !== base ? ` color=${getComputedStyle(b).color}` : '') + (b.className !== 'detail-btn' ? ` class=${b.className}` : ''));
      const lines: string[] = [];
      for (let i = 0; i < btns.length; i++) {
        log.length = 0;
        done(btns[i]);
        lines.push(`${heads[i]} => ${log.join(',') || '-'} sel=${keys(vm.selected)} detail=${vm.detailFile && vm.detailFile.key} tab=${vm.activeTab}`);
        place(item, state, busy);
      }
      await settle();
      out.panel[`${name}/${state}${busy ? '/busy' : ''}`] = lines;
    };
    // The gates settle once the lazy licence / module lookups and the first render are in.
    place(panelItems.png, 'one', false); await new Promise((r) => setTimeout(r, 300)); await settle();
    for (const [name, item] of Object.entries(panelItems) as [string, any][]) {
      await panelRows(name, item, 'one', false);
      if (sels && Object.keys(sels).length) {
        if (few.includes(name)) {
          await panelRows(name, item, 'none', false);
          await panelRows(name, item, 'two', false);
          await panelRows(name, item, 'one', true);
        }
      }
    }
    // Tabs: the rows are shown on Info only.
    place(panelItems.png, 'one', false);
    for (const tab of ['info', 'seo', 'ai', 'crop', 'watermark', 'none']) {
      vm.activeTab = tab; await settle();
      out.panel[`tab:${tab}`] = [`rows=${rows().length}`];
    }
    vm.detailFile = null; await settle();
    out.panel['no-detail'] = [`rows=${rows().length}`];
    vm.selected = []; vm.detailFile = null;
    return out;
  }, { items: ITEMS, sels: withSelection ? SELECTIONS : {}, stubbed: SURFACE_STUBS, setup, panelItems: PANEL_ITEMS, few: PANEL_FEW });
}

test('sheet, bottom bar, toolbar bulk and more menu: entries, state and handlers', async ({ page }) => {
  test.setTimeout(240_000);
  const all: Record<string, { sc: Scenario; query?: string; setup?: string }> = {};
  for (const [name, sc] of Object.entries({ ...SCENARIOS, ...EXTRA })) all[name] = { sc };
  for (const [name, v] of Object.entries(VARIANTS)) all[`variant:${name}`] = { sc: { ...SCENARIOS, ...EXTRA }[v.sc], query: v.query, setup: v.setup };
  const actual = await pooled(page, Object.keys(all), async (pg, name) => {
    const v = all[name];
    await pg.setViewportSize({ width: 390, height: 844 });
    await boot(pg, v.sc, v.query || '');
    // Opening and closing the sheet back to back would otherwise race its leave transition.
    await pg.addStyleTag({ content: '*,*::before,*::after{transition:none!important;animation:none!important}' });
    return surfaceSnapshot(pg, v.setup, SELECTION_SCENARIOS.has(name) || name.startsWith('variant:'));
  });
  checkSnapshot(SURFACES_SNAPSHOT, actual, true);
});

test('mobile action sheet: a real tap closes the sheet and hands the handler the tapped item', async ({ page }) => {
  // The hand-written sheet closed itself before reading `mobileActionSheet`, so Info, Move and
  // Delete threw and every other handler received null. The registry binds the item at render.
  await page.setViewportSize({ width: 390, height: 844 });
  await boot(page, SCENARIOS['full']);
  const res = await page.evaluate(async (item) => {
    const w = window as any;
    const vm = w.Alpine.$data(document.querySelector('.ff-app'));
    const tick = () => new Promise<void>((r) => w.Alpine.nextTick(r));
    const log: string[] = [];
    vm.openRename = (it: any) => log.push(`rename(${it && it.key})`);
    vm.confirmDelete = () => log.push(`delete(sel=${vm.selected.map((f: any) => f && f.key)})`);
    const tap = async (label: string) => {
      vm.itemContextMenu(item, {});
      for (let n = 0; n < 100 && !document.querySelector('.ff-sheet-actions button:not([style*="none"])'); n++) await new Promise((r) => setTimeout(r, 10));
      await new Promise((r) => setTimeout(r, 200));
      const b = [...document.querySelectorAll('.ff-sheet-actions button')].find((x) => x.textContent!.trim() === label) as HTMLButtonElement;
      b.click();
      const after = `${vm.mobileActionSheet === null ? 'closed' : 'open'}`;
      await new Promise((r) => setTimeout(r, 300));
      return after;
    };
    const out: string[] = [];
    out.push(await tap('Rename'));
    out.push(await tap('Info') + ` sel=${vm.selected.map((f: any) => f && f.key)} detail=${vm.detailFile && vm.detailFile.key} tab=${vm.activeTab}`);
    out.push(await tap('Delete'));
    return [...out, ...log];
  }, ITEMS['png']);
  expect(res).toEqual(['closed', 'closed sel=a.png detail=a.png tab=info', 'closed', 'rename(a.png)', 'delete(sel=a.png)']);
});

test('mobile action sheet: a double tap runs the handler once and raises no page error', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 });
  const errors: string[] = [];
  page.on('pageerror', (e) => errors.push(String(e)));
  await boot(page, SCENARIOS['full']);
  const log = await page.evaluate(async (item) => {
    const w = window as any;
    const vm = w.Alpine.$data(document.querySelector('.ff-app'));
    const log: string[] = [];
    vm.openRename = (it: any) => log.push(`rename(${it && it.key})`);
    vm.openBulkMove = () => log.push(`move(sel=${vm.selected.map((f: any) => f && f.key)})`);
    for (const [label, gap] of [['Rename', 20], ['Rename', 100], ['Move', 20], ['Move', 100]] as [string, number][]) {
      vm.itemContextMenu(item, {});
      for (let n = 0; n < 100 && !document.querySelector('.ff-sheet-actions button:not([style*="none"])'); n++) await new Promise((r) => setTimeout(r, 10));
      await new Promise((r) => setTimeout(r, 200));
      const b = [...document.querySelectorAll('.ff-sheet-actions button')].find((x) => x.textContent!.trim() === label) as HTMLButtonElement;
      b.click();
      await new Promise((r) => setTimeout(r, gap));
      b.click();
      await new Promise((r) => setTimeout(r, 300));
    }
    return log;
  }, ITEMS['png']);
  expect(errors).toEqual([]);
  expect(log).toEqual(['rename(a.png)', 'rename(a.png)', 'move(sel=a.png)', 'move(sel=a.png)']);
});
