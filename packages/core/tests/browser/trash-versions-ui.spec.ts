import { test, expect, type Page } from '@playwright/test';
import { mintToken, openManager } from './helpers';

/**
 * Trash panel and Version history panel (the lazy chunks `trash` and `versions`): request bodies, the
 * side effects of every action (toast, FM_EVENT, list reload, quota refresh), error paths, the reset on
 * open and the confirm dialog. Responses are mocked (the versioning module is absent from the harness;
 * the server side is covered by the PHP tests); the soft-delete / lifecycle specs are in lazy-chunks.spec.ts.
 */
const json = (b: unknown, status = 200) => ({ status, contentType: 'application/json', body: JSON.stringify(b) });
const vmEval = (page: Page, js: string) => page.evaluate(`(async () => { const vm = window.Alpine.$data(document.querySelector('.ff-app')); ${js} })()`);
const TRASH = [{ trash_id: 't1', name: 'old.txt', original_key: 'docs/old.txt', deleted_at: 1700000000 }, { trash_id: 't2', name: 'older.txt', original_key: 'older.txt', deleted_at: 1690000000 }];
const FILE = "{ key: 'docs/a.txt', name: 'a.txt', type: 'file' }";

// Records the postMessage events and the core refreshes the chunks call after an action.
const spy = (page: Page) => vmEval(page, `window.__ev = []; window.__refresh = { files: 0, quota: 0 };
  vm.postMessage = (t, p) => window.__ev.push([t, p]);
  vm.scheduleQuotaRefresh = () => {};     // api() debounces a quota read after a POST; it would be counted below
  vm.loadFiles = () => { window.__refresh.files++; }; vm.loadQuota = () => { window.__refresh.quota++; };`);
const events = (page: Page) => page.evaluate(() => (window as any).__ev as [string, any][]);
const refresh = (page: Page) => page.evaluate(() => (window as any).__refresh as { files: number; quota: number });

async function trashSetup(page: Page, entries: unknown[] = TRASH) {
  const reqs: { method: string; url: string; headers: Record<string, string>; body: any }[] = [];
  let list = entries;
  await page.route(/\/api\/fm\/trash\/(list|restore|purge|empty)(\?|$)/, async (r) => {
    const req = r.request();
    reqs.push({ method: req.method(), url: new URL(req.url()).pathname, headers: req.headers(), body: req.method() === 'POST' ? req.postDataJSON() : null });
    if (req.url().includes('/list')) return r.fulfill(json({ data: list, error: null }));
    return r.fulfill(json({ data: { key: 'docs/old.txt' }, error: null }));
  });
  const token = mintToken();
  await openManager(page, token);
  await page.waitForLoadState('networkidle');
  return { reqs, token, setList: (l: unknown[]) => { list = l; } };
}
const modal = (page: Page) => page.locator('.ff-trash-modal');
const openTrash = async (page: Page) => { await vmEval(page, 'await vm.openTrash();'); await expect(modal(page)).toBeVisible(); };

test('trash: list, restore, purge and empty send exactly these requests (bearer header, bodies), then toast, FM_EVENT and refresh', async ({ page }) => {
  page.on('dialog', (d) => d.accept());     // Delete forever and Empty trash ask first
  const { reqs, token } = await trashSetup(page);
  await spy(page);
  await openTrash(page);
  const rows = modal(page).locator('.ff-activity-table tbody tr');
  await expect(rows).toHaveCount(2);
  await expect(rows.first()).toContainText('old.txt');
  await expect(rows.first().locator('td').first()).toHaveAttribute('title', 'docs/old.txt');
  const list = reqs.find((r) => r.url.endsWith('/list'))!;
  expect(list.headers['authorization']).toBe('Bearer ' + token);

  await rows.nth(0).getByRole('button', { name: 'Restore' }).click();
  await expect(page.locator('.ff-toast', { hasText: 'Restored' })).toBeVisible();
  await expect.poll(async () => (await refresh(page)).files).toBe(1);
  expect(reqs.find((r) => r.url.endsWith('/restore'))!.body).toEqual({ disk: 'local', trash_id: 't1' });
  expect((await events(page)).filter((e) => e[0] === 'FM_EVENT')).toEqual([['FM_EVENT', { event: 'restore:done', key: 'docs/old.txt' }]]);
  expect((await refresh(page)).quota).toBe(1);
  expect(reqs.filter((r) => r.url.endsWith('/list'))).toHaveLength(2);       // reloaded after the restore

  await rows.nth(1).getByRole('button', { name: 'Delete forever' }).click();
  await expect(page.locator('.ff-toast', { hasText: 'Deleted permanently' })).toBeVisible();
  expect(reqs.find((r) => r.url.endsWith('/purge'))!.body).toEqual({ disk: 'local', trash_id: 't2' });
  expect(reqs.filter((r) => r.url.endsWith('/list'))).toHaveLength(3);
  expect((await refresh(page)).quota).toBe(2);
  expect((await refresh(page)).files).toBe(1);                              // a purge does not reload the file list

  await modal(page).getByRole('button', { name: 'Empty trash' }).click();
  await expect(page.locator('.ff-toast', { hasText: 'Trash emptied' })).toBeVisible();
  expect(reqs.find((r) => r.url.endsWith('/empty'))!.body).toEqual({ disk: 'local' });
  expect(reqs.filter((r) => r.url.endsWith('/list'))).toHaveLength(4);
  expect((await refresh(page)).quota).toBe(3);
  // no raw token in any URL
  expect(reqs.every((r) => !r.url.includes(token))).toBe(true);
});

test('trash: failed Restore / Delete forever / Empty toast the server message and change nothing', async ({ page }) => {
  page.on('dialog', (d) => d.accept());     // Delete forever and Empty trash ask first
  const { reqs } = await trashSetup(page);
  await spy(page);
  await openTrash(page);
  await page.unroute(/\/api\/fm\/trash\/(list|restore|purge|empty)(\?|$)/);
  let n = 0;
  await page.route(/\/api\/fm\/trash\/(restore|purge|empty)$/, (r) => {
    n++;
    return r.fulfill(json({ data: null, error: `Nope ${n}`, error_code: 'boom' }, 500));
  });
  const rows = modal(page).locator('.ff-activity-table tbody tr');
  await rows.nth(0).getByRole('button', { name: 'Restore' }).click();
  await expect(page.locator('.ff-toast', { hasText: 'Nope 1' })).toBeVisible();
  await rows.nth(1).getByRole('button', { name: 'Delete forever' }).click();
  await expect(page.locator('.ff-toast', { hasText: 'Nope 2' })).toBeVisible();
  await modal(page).getByRole('button', { name: 'Empty trash' }).click();
  await expect(page.locator('.ff-toast', { hasText: 'Nope 3' })).toBeVisible();
  await expect(page.locator('.ff-toast-error')).toBeVisible();
  expect(await events(page)).toEqual([]);                                   // no FM_EVENT on a failure
  expect(await refresh(page)).toEqual({ files: 0, quota: 0 });
  await expect.poll(() => vmEval(page, 'return Object.keys(vm._trashBusy).length;')).toBe(0);   // the guards clear
  await expect(rows).toHaveCount(2);                                         // the list was not reloaded
  void reqs;
});

test('trash: a failing list shows the error and an empty table; an empty trash disables "Empty trash"; opening clears a stale error', async ({ page }) => {
  const { setList } = await trashSetup(page, []);
  await openTrash(page);
  await expect(modal(page).locator('.ff-activity-state', { hasText: 'Trash is empty' })).toBeVisible();
  await expect(modal(page).getByRole('button', { name: 'Empty trash' })).toBeDisabled();
  await vmEval(page, 'vm.closeTrash();');
  await expect(modal(page)).toBeHidden();

  await page.unroute(/\/api\/fm\/trash\/(list|restore|purge|empty)(\?|$)/);
  await page.route('**/api/fm/trash/list*', (r) => r.fulfill(json({ data: null, error: 'List exploded', error_code: 'boom' }, 500)));
  await vmEval(page, "vm.trashError = 'stale'; vm.trashEntries = [{ trash_id: 'x', name: 'x', original_key: 'x', deleted_at: 1 }]; await vm.openTrash();");
  await expect(modal(page).locator('.ff-new-folder-error')).toHaveText('List exploded');
  expect(await vmEval(page, 'return vm.trashEntries.length;')).toBe(0);
  await expect(modal(page).locator('.ff-activity-table')).toBeHidden();
  await expect(modal(page).getByRole('button', { name: 'Empty trash' })).toBeDisabled();

  // a stale error is cleared the moment the panel opens, before the (slow) list answers
  await page.unroute('**/api/fm/trash/list*');
  await page.route('**/api/fm/trash/list*', async (r) => { await new Promise((res) => setTimeout(res, 400)); await r.fulfill(json({ data: TRASH, error: null })); });
  await vmEval(page, "vm.closeTrash(); vm.trashError = 'stale'; vm.openTrash();");
  await expect(modal(page)).toBeVisible();
  expect(await vmEval(page, 'return vm.trashError;')).toBe('');
  await expect(modal(page).locator('.ff-activity-table tbody tr')).toHaveCount(2);
  void setList;
});

test('trash: Escape and the close button hide the panel', async ({ page }) => {
  await trashSetup(page);
  await openTrash(page);
  await page.keyboard.press('Escape');
  await expect(modal(page)).toBeHidden();
  await openTrash(page);
  await modal(page).locator('.ff-activity-close').click();
  await expect(modal(page)).toBeHidden();
  await openTrash(page);
  await page.locator('.ff-modal-overlay:has(.ff-trash-modal)').click({ position: { x: 5, y: 5 } });
  await expect(modal(page)).toBeHidden();
});

// ── versions ─────────────────────────────────────────────────────────────────────────────────────
const vmodal = (page: Page) => page.locator('.ff-versions-modal');
const VERS = [{ id: 'v1', ts: 1700000000, size: 2048, saved_by: 'alice' }, { id: 'v2', ts: 1690000000, size: 7 }];

async function versionsSetup(page: Page) {
  const reqs: { method: string; url: string; headers: Record<string, string>; q: URLSearchParams; body: any }[] = [];
  await page.route(/\/api\/fm\/versions(\/restore)?(\?|$)/, async (r) => {
    const req = r.request();
    const u = new URL(req.url());
    reqs.push({ method: req.method(), url: u.pathname, headers: req.headers(), q: u.searchParams, body: req.method() === 'POST' ? req.postDataJSON() : null });
    return r.fulfill(json(u.pathname.endsWith('/restore') ? { data: { restored: true }, error: null } : { data: { versions: VERS }, error: null }));
  });
  const token = mintToken();
  await openManager(page, token);
  await page.waitForLoadState('networkidle');
  return { reqs, token };
}

test('versions: the list renders size / saver (dash fallback); Restore asks first, sends one body, then toast, FM_EVENT and reload', async ({ page }) => {
  const { reqs, token } = await versionsSetup(page);
  await spy(page);
  const dialogs: string[] = [];
  let accept = false;
  page.on('dialog', (d) => { dialogs.push(d.message()); return accept ? d.accept() : d.dismiss(); });
  await vmEval(page, `await vm.openVersionHistory(${FILE});`);
  const rows = vmodal(page).locator('.ff-activity-table tbody tr');
  await expect(rows).toHaveCount(2);
  await expect(rows.nth(0)).toContainText('alice');
  await expect(rows.nth(0)).toContainText('2.0 KB');
  await expect(rows.nth(1).locator('td').nth(2)).toHaveText('—');
  const list = reqs.find((r) => r.url.endsWith('/versions'))!;
  expect([list.q.get('disk'), list.q.get('path')]).toEqual(['local', 'docs/a.txt']);
  expect(list.headers['authorization']).toBe('Bearer ' + token);

  // declining the confirm sends nothing
  await rows.nth(0).getByRole('button', { name: 'Restore' }).click();
  await expect.poll(() => dialogs.length).toBe(1);
  expect(dialogs[0]).toContain('Restore this version');
  expect(reqs.filter((r) => r.url.endsWith('/restore'))).toHaveLength(0);

  accept = true;
  await rows.nth(0).getByRole('button', { name: 'Restore' }).click();
  await expect(page.locator('.ff-toast', { hasText: 'Version restored' })).toBeVisible();
  const posts = reqs.filter((r) => r.url.endsWith('/restore'));
  expect(posts).toHaveLength(1);
  expect(posts[0].body).toEqual({ disk: 'local', path: 'docs/a.txt', version_id: 'v1' });
  expect((await events(page)).filter((e) => e[0] === 'FM_EVENT')).toEqual([['FM_EVENT', { event: 'version:restored', key: 'docs/a.txt', version_id: 'v1' }]]);
  await expect.poll(() => reqs.filter((r) => r.url.endsWith('/versions')).length).toBe(2);   // list reloaded
  await expect.poll(async () => (await refresh(page)).files).toBe(1);                         // and the file list
});

test('versions: a failed Restore toasts the message and sends no event; a failing list shows the error and the install link only for an install error', async ({ page }) => {
  const { reqs } = await versionsSetup(page);
  await spy(page);
  page.on('dialog', (d) => d.accept());
  await vmEval(page, `await vm.openVersionHistory(${FILE});`);
  await expect(vmodal(page).locator('.ff-activity-table tbody tr')).toHaveCount(2);   // the list answered before the unroute
  await page.unroute(/\/api\/fm\/versions(\/restore)?(\?|$)/);
  await page.route('**/api/fm/versions/restore', (r) => r.fulfill(json({ data: null, error: 'Restore refused', error_code: 'nope' }, 409)));
  await vmodal(page).locator('.ff-activity-table tbody tr').first().getByRole('button', { name: 'Restore' }).click();
  await expect(page.locator('.ff-toast', { hasText: 'Restore refused' })).toBeVisible();
  expect((await events(page)).filter((e) => e[0] === 'FM_EVENT')).toEqual([]);
  expect((await refresh(page)).files).toBe(0);
  expect(await vmEval(page, 'return Object.keys(vm._versionRestoring).length;')).toBe(0);

  const link = vmodal(page).getByRole('link', { name: 'Learn more' });
  for (const [code, installLink] of [['boom', false], ['module_not_installed', true], ['license_expired', true]] as const) {
    await page.unroute('**/api/fm/versions?*').catch(() => {});
    await page.route('**/api/fm/versions?*', (r) => r.fulfill(json({ data: null, error: 'Versions down', error_code: code }, 500)));
    await vmEval(page, `vm.closeVersions(); await vm.openVersionHistory(${FILE});`);
    await expect(vmodal(page).locator('.ff-new-folder-error')).toHaveText(installLink ? /installed|licen/i : 'Versions down');
    expect(await vmEval(page, 'return vm.versionEntries.length;')).toBe(0);
    await expect(vmodal(page).locator('.ff-activity-table')).toBeHidden();
    if (installLink) await expect(link).toBeVisible(); else await expect(link).toBeHidden();
  }
  void reqs;
});

test('versions: opening clears a stale error and error code; a file picked later replaces the target', async ({ page }) => {
  await versionsSetup(page);
  await vmEval(page, `await vm.openVersionHistory(${FILE});`);
  await expect(vmodal(page).locator('.ff-activity-table tbody tr')).toHaveCount(2);   // the list answered before the unroute
  await vmEval(page, 'vm.closeVersions();');
  await page.unroute(/\/api\/fm\/versions(\/restore)?(\?|$)/);
  const seen: string[] = [];
  await page.route('**/api/fm/versions?*', async (r) => {
    seen.push(new URL(r.request().url()).searchParams.get('path')!);
    await new Promise((res) => setTimeout(res, 400));
    await r.fulfill(json({ data: { versions: VERS }, error: null }));
  });
  await vmEval(page, "vm.versionsError = 'stale'; vm.versionsErrorCode = 'module_not_installed'; vm.openVersionHistory({ key: 'other/b.txt', name: 'b.txt', type: 'file' });");
  await expect(vmodal(page)).toBeVisible();
  expect(await vmEval(page, 'return [vm.versionsError, vm.versionsErrorCode, vm.versionTarget.key];')).toEqual(['', '', 'other/b.txt']);
  await expect(vmodal(page).locator('.ff-activity-table tbody tr')).toHaveCount(2);
  expect(seen).toEqual(['other/b.txt']);
});

test('versions: Escape and the close button hide the panel', async ({ page }) => {
  await versionsSetup(page);
  await vmEval(page, `await vm.openVersionHistory(${FILE});`);
  await expect(vmodal(page)).toBeVisible();
  await page.keyboard.press('Escape');
  await expect(vmodal(page)).toBeHidden();
  await vmEval(page, `await vm.openVersionHistory(${FILE});`);
  await vmodal(page).locator('.ff-activity-close').click();
  await expect(vmodal(page)).toBeHidden();
});
