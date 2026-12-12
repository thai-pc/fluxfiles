import { test, expect, type Page } from '@playwright/test';
import { mintTokenWithClaims, openManager } from './helpers';

/**
 * Activity log / audit-export UI (the lazy chunk `audit`): the export is an authenticated fetch (never a
 * URL carrying the token), the filters reach the list and the export identically, the template gates
 * (hidden / locked / on) and the label fallbacks. Responses are mocked: the audit-export module is absent
 * from the harness; the server side is covered by test-audit-export-http.php.
 */
const ADMIN = { perms: ['read', 'write', 'delete', 'audit'], allow_audit_export: true };
const json = (b: unknown, status = 200) => ({ status, contentType: 'application/json', body: JSON.stringify(b) });
const ENTRY = { action: 'upload', file_key: 'a.txt', user_id: 'u', created_at: 1700000000 };
const vmEval = (page: Page, js: string) => page.evaluate(`(async () => { const vm = window.Alpine.$data(document.querySelector('.ff-app')); ${js} })()`);

async function setup(page: Page, claims: Record<string, unknown>, opts: { license?: boolean } = {}) {
  const lists: string[] = [];
  const exports: { url: string; headers: Record<string, string> }[] = [];
  await page.route('**/api/fm/audit?*', (r) => { lists.push(r.request().url()); return r.fulfill(json({ data: [ENTRY], error: null })); });
  await page.route('**/api/fm/audit/export*', (r) => {
    exports.push({ url: r.request().url(), headers: r.request().headers() });
    return r.fulfill({ status: 200, contentType: 'application/x-ndjson', body: '{"a":1}\n' });
  });
  if (opts.license) await page.route('**/api/fm/license', (r) => r.fulfill(json({ data: { edition: 'free', status: 'free', modules: [] }, error: null })));
  const token = mintTokenWithClaims(claims);
  await openManager(page, token);
  return { lists, exports, token };
}
const openActivity = async (page: Page) => { await page.getByRole('button', { name: 'Activity' }).first().click(); await expect(page.locator('.ff-activity-modal')).toBeVisible(); };

// ── N1: the export is an authenticated fetch, never a URL with the token ─────────────────────────
test('audit export: fetched with the Bearer header, no token in the URL, saved under the right name', async ({ page }) => {
  const { exports, token } = await setup(page, ADMIN);
  await openActivity(page);
  for (const [button, file] of [['Export NDJSON', 'audit-export.ndjson'], ['Export CSV', 'audit-export.csv']]) {
    const dl = page.waitForEvent('download');
    await page.locator('.ff-activity-modal').getByRole('button', { name: button }).click();
    expect((await dl).suggestedFilename()).toBe(file);
  }
  expect(exports).toHaveLength(2);
  for (const e of exports) {
    expect(e.headers['authorization']).toBe('Bearer ' + token);
    expect(e.url).not.toContain(token);
    expect(e.url).not.toMatch(/[?&]token=/);
  }
  expect(new URL(exports[0].url).searchParams.get('format')).toBe('ndjson');
  expect(new URL(exports[1].url).searchParams.get('format')).toBe('csv');
});

// ── N2: filters, errors, side effects ────────────────────────────────────────────────────────────
test('audit filters reach the list and the export alike (epoch conversion, no limit on export)', async ({ page }) => {
  const { lists, exports } = await setup(page, ADMIN);
  await openActivity(page);
  expect(new URL(lists[0]).searchParams.get('limit')).toBe('200');
  const modal = page.locator('.ff-activity-modal');
  await modal.locator('.ff-activity-filters input').nth(0).fill('upload');
  await modal.locator('.ff-activity-filters input').nth(1).fill('docs/a');
  await modal.locator('.ff-activity-filters input').nth(2).fill('2024-01-02');
  await modal.locator('.ff-activity-filters input').nth(3).fill('2024-01-03');
  await modal.getByRole('button', { name: 'Apply' }).click();
  await expect.poll(() => lists.length).toBe(2);
  const from = String(Math.floor(Date.parse('2024-01-02') / 1000)), to = String(Math.floor(Date.parse('2024-01-03') / 1000));
  const lq = new URL(lists[1]).searchParams;
  expect([lq.get('action'), lq.get('path'), lq.get('from'), lq.get('to'), lq.get('limit')]).toEqual(['upload', 'docs/a', from, to, '200']);

  const dl = page.waitForEvent('download');
  await modal.getByRole('button', { name: 'Export CSV' }).click();
  await dl;
  const eq = new URL(exports[0].url).searchParams;
  expect([eq.get('format'), eq.get('action'), eq.get('path'), eq.get('from'), eq.get('to'), eq.get('limit')]).toEqual(['csv', 'upload', 'docs/a', from, to, null]);

  // an unparsable date is dropped, not sent as NaN
  await vmEval(page, "vm.activityFilter.from = 'nope'; await vm.loadActivity();");
  expect(new URL(lists[lists.length - 1]).searchParams.has('from')).toBe(false);
});

test('audit export failure toasts and downloads nothing; the busy flag clears', async ({ page }) => {
  await setup(page, ADMIN);
  await page.unroute('**/api/fm/audit/export*');
  await page.route('**/api/fm/audit/export*', (r) => r.fulfill(json({ data: null, error: 'Export blew up', error_code: 'boom' }, 500)));
  await openActivity(page);
  let downloaded = false;
  page.on('download', () => { downloaded = true; });
  await page.locator('.ff-activity-modal').getByRole('button', { name: 'Export CSV' }).click();
  await expect(page.locator('.ff-toast')).toContainText('Export blew up');
  await page.waitForTimeout(200);
  expect(downloaded).toBe(false);
  expect(await vmEval(page, 'return vm.auditExportBusy;')).toBe(false);
});

test('integrity check reloads the list; a failed run shows its error and a later run clears it', async ({ page }) => {
  const { lists } = await setup(page, ADMIN);
  let fail = true;
  await page.route('**/api/fm/fixity/check', (r) => fail
    ? r.fulfill(json({ data: null, error: 'Fixity down', error_code: 'boom' }, 500))
    : r.fulfill(json({ data: { ok: true, checked: 5, complete: true, changed_unexplained: [], missing_unexplained: [] }, error: null })));
  await openActivity(page);
  const box = page.locator('.ff-integrity');
  await page.getByRole('button', { name: 'Integrity check' }).click();
  await expect(box).toContainText('Fixity down');
  expect(lists).toHaveLength(1);                     // a failed check does not reload
  fail = false;
  await page.getByRole('button', { name: 'Integrity check' }).click();
  await expect(box).toContainText('5');
  await expect(box).not.toContainText('Fixity down');
  await expect.poll(() => lists.length).toBe(2);     // success reloads the list
});

test('opening the Activity log clears a stale list error', async ({ page }) => {
  await setup(page, ADMIN);
  await openActivity(page);
  await vmEval(page, "vm.activityError = 'stale'; vm.closeActivity();");
  await page.keyboard.press('Escape');
  await page.route('**/api/fm/audit?*', async (r) => { await new Promise((res) => setTimeout(res, 400)); await r.fulfill(json({ data: [ENTRY], error: null })); });
  await vmEval(page, "vm.activityError = 'stale'; vm.openActivity();");
  await expect(page.locator('.ff-activity-modal')).toBeVisible();
  expect(await vmEval(page, 'return vm.activityError;')).toBe('');
  await expect(page.locator('.ff-activity-modal .ff-activity-body > .ff-new-folder-error')).toBeHidden();
});

test('a failing list shows the error and an empty table', async ({ page }) => {
  await setup(page, ADMIN);
  await page.unroute('**/api/fm/audit?*');
  await page.route('**/api/fm/audit?*', (r) => r.fulfill(json({ data: null, error: 'List down', error_code: 'boom' }, 500)));
  await openActivity(page);
  await expect(page.locator('.ff-activity-modal .ff-activity-body > .ff-new-folder-error')).toContainText('List down');
  await expect(page.locator('.ff-activity-table tbody tr')).toHaveCount(0);
});

test('labels: known codes are localised, unknown ones fall back to the raw code, an empty action to a dash', async ({ page }) => {
  await setup(page, ADMIN);
  await page.unroute('**/api/fm/audit?*');
  await page.route('**/api/fm/audit?*', (r) => r.fulfill(json({ data: [ENTRY, { ...ENTRY, action: 'zz_new_action' }, { ...ENTRY, action: '', file_key: '' }], error: null })));
  await page.route('**/api/fm/compliance/scorecard', (r) => r.fulfill(json({ data: { summary: { enabled_count: 1, total_count: 3 }, items: [
    { id: 'virus_scan', status: 'on' }, { id: 'zz_new_item', status: 'off', why_not: 'zz_reason', claim_snippet: "'x'=>true" }, { id: 'dlp', status: 'locked', why_not: 'not_installed' }] }, error: null })));
  await openActivity(page);
  const rows = page.locator('.ff-activity-table tbody tr');
  await expect(rows).toHaveCount(3);
  await expect(rows.nth(0).locator('.ff-activity-action')).toHaveText('Upload');
  await expect(rows.nth(1).locator('.ff-activity-action')).toHaveText('zz_new_action');
  await expect(rows.nth(2).locator('.ff-activity-action')).toHaveText('—');
  await page.keyboard.press('Escape');
  await page.getByRole('button', { name: 'Compliance' }).first().click();
  const list = page.locator('.ff-compliance-list');
  await expect(list.locator('.ff-compliance-label').nth(0)).toHaveText('Virus / malware scanning on upload');
  await expect(list.locator('.ff-compliance-label').nth(1)).toHaveText('zz_new_item');
  await expect(list.locator('.ff-compliance-row-off .ff-compliance-row-detail > span')).toHaveText('zz_reason');
});

test('compliance: "Copy claim" copies the snippet', async ({ page }) => {
  await page.addInitScript(() => {
    (window as any).__copied = [];
    Object.defineProperty(navigator, 'clipboard', { value: { writeText: async (t: string) => { (window as any).__copied.push(t); } }, configurable: true });
  });
  await setup(page, ADMIN);
  await page.route('**/api/fm/compliance/scorecard', (r) => r.fulfill(json({ data: { summary: { enabled_count: 0, total_count: 1 }, items: [
    { id: 'c2pa', status: 'off', why_not: 'claim_off', claim_snippet: "'allow_c2pa' => true" }] }, error: null })));
  await page.getByRole('button', { name: 'Compliance' }).first().click();
  await page.getByRole('button', { name: 'Copy claim' }).click();
  await expect.poll(() => page.evaluate(() => (window as any).__copied)).toEqual(["'allow_c2pa' => true"]);
  await expect(page.locator('.ff-toast')).toBeVisible();
});

// ── N3: the template gates (hidden / locked / on) ────────────────────────────────────────────────
test.describe('gates', () => {
  test('on: tools row with both exports, integrity check; no Pro teaser', async ({ page }) => {
    await setup(page, ADMIN);
    await openActivity(page);
    const m = page.locator('.ff-activity-modal');
    await expect(m.locator('.ff-activity-tools')).toBeVisible();
    await expect(m.getByRole('button', { name: 'Export NDJSON' })).toBeVisible();
    await expect(m.getByRole('button', { name: 'Export CSV' })).toBeVisible();
    await expect(m.getByRole('button', { name: 'Integrity check' })).toBeVisible();
    await expect(m.getByRole('button', { name: 'Export (Pro)' })).toBeHidden();
  });

  test('hidden: audit perm without allow_audit_export (and no pro_hints) has no tools row at all', async ({ page }) => {
    await setup(page, { perms: ADMIN.perms }, { license: true });
    await openActivity(page);
    const m = page.locator('.ff-activity-modal');
    await expect(m.locator('.ff-activity-table tbody tr')).toHaveCount(1);
    await expect(m.locator('.ff-activity-tools')).toBeHidden();
    await expect(m.getByRole('button', { name: 'Export CSV' })).toBeHidden();
    await expect(m.getByRole('button', { name: 'Export (Pro)' })).toBeHidden();
    await expect(m.getByRole('button', { name: 'Integrity check' })).toBeHidden();
  });

  test('locked: pro_hints on an unlicensed standalone shows only the Export (Pro) teaser', async ({ page }) => {
    await setup(page, { perms: ADMIN.perms, pro_hints: true }, { license: true });
    await openActivity(page);
    const m = page.locator('.ff-activity-modal');
    await expect(m.getByRole('button', { name: 'Export (Pro)' })).toBeVisible();
    await expect(m.getByRole('button', { name: 'Export NDJSON' })).toBeHidden();
    await expect(m.getByRole('button', { name: 'Export CSV' })).toBeHidden();
    await expect(m.getByRole('button', { name: 'Integrity check' })).toBeHidden();
    await expect(m.getByRole('button', { name: 'Verify log' })).toBeHidden();
  });

  test('compliance: a locked row offers "Learn more" unless pro_hints is false', async ({ page }) => {
    const body = { data: { summary: { enabled_count: 0, total_count: 1 }, items: [{ id: 'dlp', status: 'locked', why_not: 'not_installed' }] }, error: null };
    await setup(page, ADMIN);
    await page.route('**/api/fm/compliance/scorecard', (r) => r.fulfill(json(body)));
    await page.getByRole('button', { name: 'Compliance' }).first().click();
    await expect(page.locator('.ff-compliance-row-locked').getByRole('button', { name: 'Learn more' })).toBeVisible();
  });
  test('compliance: pro_hints false hides the locked teaser', async ({ page }) => {
    const body = { data: { summary: { enabled_count: 0, total_count: 1 }, items: [{ id: 'dlp', status: 'locked', why_not: 'not_installed' }] }, error: null };
    await setup(page, { ...ADMIN, pro_hints: false });
    await page.route('**/api/fm/compliance/scorecard', (r) => r.fulfill(json(body)));
    await page.getByRole('button', { name: 'Compliance' }).first().click();
    await expect(page.locator('.ff-compliance-row-locked')).toBeVisible();
    await expect(page.locator('.ff-compliance-row-locked').getByRole('button', { name: 'Learn more' })).toBeHidden();
  });
  test('compliance: an "off" row offers the claim snippet but no Pro teaser', async ({ page }) => {
    await setup(page, ADMIN);
    await page.route('**/api/fm/compliance/scorecard', (r) => r.fulfill(json({ data: { summary: { enabled_count: 0, total_count: 1 }, items: [{ id: 'c2pa', status: 'off', why_not: 'claim_off', claim_snippet: 'x' }] }, error: null })));
    await page.getByRole('button', { name: 'Compliance' }).first().click();
    await expect(page.locator('.ff-compliance-row-off')).toBeVisible();
    await expect(page.locator('.ff-compliance-row-off').getByRole('button', { name: 'Learn more' })).toHaveCount(0);
  });
});
