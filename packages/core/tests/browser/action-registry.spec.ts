import { test, expect, type Page } from '@playwright/test';
import { readFileSync, writeFileSync, existsSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { mintTokenWithClaims, openManager } from './helpers';

/**
 * The desktop context menu is built from the action registry (assets/src/actions/registry.js).
 * This spec pins what the user sees and what a click does, for a matrix of tokens x item
 * types: the visible entries (label, order, disabled, title) and, per entry, the handler it
 * runs plus the selection/detail state it leaves behind.
 *
 * action-registry.snapshot.json was first written from the hand-written menu this registry
 * replaced, so the registry is proven identical to it. Re-write it deliberately with
 * `FF_WRITE_SNAPSHOT=1 npx playwright test action-registry` when the menu changes on purpose.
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

const STUBBED = ['openRename', 'openVersionHistory', 'openAiVision', 'openOcr', 'openVirusScan',
  'openBackup', 'openLegalHold', 'copyUrl', 'downloadFile', 'openBulkMove', 'confirmDelete'];

async function enumerate(page: Page, items: typeof ITEMS, stubbed: string[]) {
  return page.evaluate(async ({ items, stubbed }) => {
    const w = window as any;
    const vm = w.Alpine.$data(document.querySelector('.ff-app'));
    const tick = () => new Promise((r) => setTimeout(r, 40));
    const log: string[] = [];
    for (const m of stubbed) vm[m] = (it: any) => { log.push(`${m}(${it && it.key})`); };
    const visible = () => [...document.querySelectorAll('.ff-context-menu button')].filter(
      (b) => (b as HTMLElement).style.display !== 'none') as HTMLButtonElement[];
    const open = async (item: any) => {
      vm.closeDesktopContextMenu();
      await tick();
      vm.itemContextMenu(item, { clientX: 100, clientY: 100 });
      await tick();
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

test('context menu: entries, order, state and handlers per token x item', async ({ page }) => {
  test.setTimeout(240_000);
  const actual: Record<string, Record<string, string[]>> = {};
  for (const [name, sc] of Object.entries(SCENARIOS)) {
    if (sc.license) {
      await page.route('**/api/fm/license', (r) => r.fulfill({ status: 200, contentType: 'application/json',
        body: JSON.stringify({ data: { modules: [], unknown: false }, error: null }) }));
    }
    await page.route('**/api/fm/modules/unavailable', (r) => r.fulfill({ status: 200, contentType: 'application/json',
      body: JSON.stringify({ data: { unavailable: sc.unavailable || [] }, error: null }) }));
    await page.goto(`/public/index.html?token=${mintTokenWithClaims(sc.claims)}&disk=local`);
    await expect(page.locator('.ff-app')).toBeVisible({ timeout: 15_000 });
    await page.waitForFunction(() => {
      const w = window as any;
      const vm = w.Alpine && w.Alpine.$data(document.querySelector('.ff-app'));
      return vm && !vm.loading;
    });
    // Let the unavailable-modules and licence lookups settle before the menu is read.
    await page.waitForTimeout(400);
    actual[name] = await enumerate(page, ITEMS, STUBBED);
    await page.unroute('**/api/fm/modules/unavailable');
    await page.unroute('**/api/fm/license').catch(() => {});
  }

  if (process.env.FF_WRITE_SNAPSHOT === '1' || !existsSync(SNAPSHOT)) {
    writeFileSync(SNAPSHOT, JSON.stringify(actual, null, 1) + '\n');
    return;
  }
  const expected = JSON.parse(readFileSync(SNAPSHOT, 'utf8'));
  expect(actual).toEqual(expected);
});

test('context menu: sanity of the matrix (read-only has no mutation entries, paid gates follow claims)', async ({ page }) => {
  const expected = JSON.parse(readFileSync(SNAPSHOT, 'utf8'));
  const heads = (sc: string, item: string) => (expected[sc][item] as string[]).map((l) => l.split(' => ')[0]);
  expect(heads('read-only', 'png')).not.toContain('Rename');
  expect(heads('read-only', 'png').join()).not.toMatch(/Delete/);
  expect(heads('full', 'png')[0]).toBe('Info');
  expect(heads('full', 'png').some((h) => h.startsWith('Delete'))).toBe(true);
  expect(heads('paid-on', 'png').join()).toMatch(/Extract text/);
  expect(heads('paid-unavailable', 'png').join()).not.toMatch(/Extract text/);
  expect(page).toBeTruthy();
});
