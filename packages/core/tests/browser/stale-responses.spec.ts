import { test, expect, type Page } from '@playwright/test';
import { mintToken, mintTokenWithClaims, openManager } from './helpers';

/**
 * A panel closed and reopened (another disk, another file, other filters) while its first request is still
 * out: the late answer must not paint over the new one. It matters most where the panel then acts on what it
 * shows (Empty trash, "Move to trash" on a duplicate): those go to the disk the panel is on NOW.
 */
const json = (b: unknown, status = 200) => ({ status, contentType: 'application/json', body: JSON.stringify(b) });
const ok = (data: unknown) => json({ data, error: null });
const vmEval = (page: Page, js: string) => page.evaluate(`(async () => { const vm = window.Alpine.$data(document.querySelector('.ff-app')); ${js} })()`);
const get = (page: Page, expr: string) => vmEval(page, `return ${expr};`);

/** `pick(url)` returns the body and whether it is the slow (old) request, held until release(). */
async function slowFirst(page: Page, pattern: string | RegExp, pick: (url: URL, body: any) => { slow: boolean; res: ReturnType<typeof json> }) {
  let release!: () => void;
  const gate = new Promise<void>((r) => { release = r; });
  const seen: string[] = [];
  let done = 0;
  await page.route(pattern, async (r) => {
    const u = new URL(r.request().url());
    const body = r.request().method() === 'POST' ? r.request().postDataJSON() : null;
    const { slow, res } = pick(u, body);
    seen.push(slow ? 'slow' : 'fast');
    if (slow) await gate;
    await r.fulfill(res);
    if (slow) done++;
  });
  return { seen, release: async () => { release(); await expect.poll(() => done).toBeGreaterThan(0); await page.waitForTimeout(150); } };
}
const start = async (page: Page, claims?: Record<string, unknown>) => {
  await openManager(page, claims ? mintTokenWithClaims(claims) : mintToken());
  await page.waitForLoadState('networkidle');
};
const onDisk = (u: URL, body: any) => u.searchParams.get('disk') ?? body?.disk;

test('trash: the list of the disk left behind does not overwrite the reopened panel (nor what "Empty trash" empties)', async ({ page }) => {
  const entry = (name: string) => ({ trash_id: name, name, original_key: name, deleted_at: 1 });
  const s = await slowFirst(page, /\/api\/fm\/trash\/list\?/, (u) => {
    const d = onDisk(u, null);
    return { slow: d === 'orig', res: ok([entry(d + '.txt')]) };
  });
  await start(page);
  await vmEval(page, "vm.currentDisk = 'orig'; vm.openTrash();");
  await expect.poll(() => s.seen.length).toBe(1);
  await vmEval(page, "vm.closeTrash(); vm.currentDisk = 'other'; await vm.openTrash();");
  await s.release();
  await expect(page.locator('.ff-trash-modal .ff-activity-file')).toHaveText(['other.txt']);
  expect(await get(page, '[vm.trashDisk, vm.trashLoading, vm.trashError]')).toEqual(['other', false, '']);
});

test('trash: a late failure of the old list does not replace the new one', async ({ page }) => {
  const s = await slowFirst(page, /\/api\/fm\/trash\/list\?/, (u) => onDisk(u, null) === 'orig'
    ? { slow: true, res: json({ data: null, error: 'Old disk failed', error_code: 'boom' }, 500) }
    : { slow: false, res: ok([{ trash_id: 'n', name: 'new.txt', original_key: 'new.txt', deleted_at: 1 }]) });
  await start(page);
  await vmEval(page, "vm.currentDisk = 'orig'; vm.openTrash();");
  await expect.poll(() => s.seen.length).toBe(1);
  await vmEval(page, "vm.closeTrash(); vm.currentDisk = 'other'; await vm.openTrash();");
  await s.release();
  await expect(page.locator('.ff-trash-modal .ff-activity-file')).toHaveText(['new.txt']);
  expect(await get(page, 'vm.trashError')).toBe('');
});

const FILE = (n: string) => `{ key: '${n}', name: '${n}', type: 'file' }`;

test('versions: the list of the file left behind does not overwrite the reopened panel', async ({ page }) => {
  const s = await slowFirst(page, /\/api\/fm\/versions\?/, (u) => {
    const path = u.searchParams.get('path');
    return { slow: path === 'a.txt', res: ok({ versions: [{ id: path, ts: 1, size: 1, saved_by: path }] }) };
  });
  await start(page);
  await vmEval(page, `vm.openVersionHistory(${FILE('a.txt')});`);
  await expect.poll(() => s.seen.length).toBe(1);
  await vmEval(page, `vm.closeVersions(); await vm.openVersionHistory(${FILE('b.txt')});`);
  await s.release();
  await expect(page.locator('.ff-versions-modal .ff-activity-table tbody tr')).toContainText(['b.txt']);
  expect(await get(page, '[vm.versionTarget.key, vm.versionEntries.map(v => v.id), vm.versionsLoading]')).toEqual(['b.txt', ['b.txt'], false]);
});

test('versions: a restore that answers after the panel moved to another file still reports the file it restored', async ({ page }) => {
  await page.route('**/api/fm/versions?*', (r) => r.fulfill(ok({ versions: [{ id: 'v1', ts: 1, size: 1 }] })));
  const s = await slowFirst(page, /\/api\/fm\/versions\/restore$/, () => ({ slow: true, res: ok({ restored: true }) }));
  await start(page);
  page.on('dialog', (d) => d.accept());
  await vmEval(page, `window.__ev = []; vm.postMessage = (t, p) => window.__ev.push(p); vm.loadFiles = () => {};
    await vm.openVersionHistory(${FILE('a.txt')});`);
  await page.locator('.ff-versions-modal').getByRole('button', { name: 'Restore' }).click();
  await expect.poll(() => s.seen.length).toBe(1);
  await vmEval(page, `vm.closeVersions(); await vm.openVersionHistory(${FILE('b.txt')});`);
  await s.release();
  expect(await page.evaluate(() => (window as any).__ev)).toEqual([{ event: 'version:restored', key: 'a.txt', version_id: 'v1' }]);
});

const usage = (n: number) => ({ quota: { used_bytes: n, limit_bytes: 0, percent: 0, status: 'ok' }, file_count: n, content_bytes: n, by_type: [], top_folders: [] });
const dupes = (d: string) => ({ scanned_files: 2, truncated: false, total_wasted: 5, groups: [{ hash: d, size: 5, count: 2,
  files: [{ key: `${d}-1.txt`, name: `${d}-1.txt`, modified: 1 }, { key: `${d}-2.txt`, name: `${d}-2.txt`, modified: 2 }] }] });

test('usage: the figures of the disk left behind do not overwrite the reopened dashboard', async ({ page }) => {
  const s = await slowFirst(page, /\/api\/fm\/usage\?/, (u) => ({ slow: onDisk(u, null) === 'orig', res: ok(usage(onDisk(u, null) === 'orig' ? 111 : 222)) }));
  await start(page);
  await vmEval(page, "vm.currentDisk = 'orig'; vm.openUsage();");
  await expect.poll(() => s.seen.length).toBe(1);
  await vmEval(page, "vm.closeUsage(); vm.currentDisk = 'other'; await vm.openUsage();");
  await s.release();
  expect(await get(page, '[vm.usageInfo.file_count, vm.usageLoading]')).toEqual([222, false]);
});

test('duplicates: a scan of the disk left behind is dropped, so "Move to trash" never sends its keys to the new disk', async ({ page }) => {
  await page.route('**/api/fm/usage*', (r) => r.fulfill(ok(usage(1))));
  const s = await slowFirst(page, /\/api\/fm\/duplicates\?/, (u) => ({ slow: onDisk(u, null) === 'orig', res: ok(dupes(onDisk(u, null)!)) }));
  await start(page);
  await vmEval(page, "vm.currentDisk = 'orig'; await vm.openUsage(); vm.findDuplicates();");
  await expect.poll(() => s.seen.length).toBe(1);
  await vmEval(page, "vm.closeUsage(); vm.currentDisk = 'other'; await vm.openUsage();");
  await s.release();
  expect(await get(page, '[vm.dupes, vm.dupesBusy]')).toEqual([null, false]);
  await expect(page.locator('.ff-usage-modal .ff-dupe-group')).toHaveCount(0);
});

test('duplicates: a trash that answers after the panel was reopened leaves the new scan alone and reports success', async ({ page }) => {
  await page.route('**/api/fm/usage*', (r) => r.fulfill(ok(usage(1))));
  await page.route('**/api/fm/duplicates*', (r) => r.fulfill(ok(dupes(onDisk(new URL(r.request().url()), null)!))));
  const s = await slowFirst(page, /\/api\/fm\/trash$/, () => ({ slow: true, res: ok({ ok: true }) }));
  await start(page);
  await vmEval(page, "vm.currentDisk = 'orig'; await vm.openUsage(); await vm.findDuplicates(); vm.loadFiles = () => {};");
  await page.locator('.ff-usage-modal .ff-dupe-row').nth(1).getByRole('button', { name: 'Move to trash' }).click();
  await expect.poll(() => s.seen.length).toBe(1);
  // once reopened with nothing scanned yet (dupes === null), then with a new scan
  await vmEval(page, "vm.closeUsage(); vm.currentDisk = 'other'; await vm.openUsage(); await vm.findDuplicates();");
  await s.release();
  await expect(page.locator('.ff-toast', { hasText: 'Copy moved to trash' })).toBeVisible();
  expect(await get(page, '[vm.dupes.total_wasted, vm.dupes.groups.length, vm.dupes.groups[0].hash]')).toEqual([5, 1, 'other']);
});

test('duplicates: a trash that answers after the panel was reopened without a new scan still reports success', async ({ page }) => {
  await page.route('**/api/fm/usage*', (r) => r.fulfill(ok(usage(1))));
  await page.route('**/api/fm/duplicates*', (r) => r.fulfill(ok(dupes('orig'))));
  const s = await slowFirst(page, /\/api\/fm\/trash$/, () => ({ slow: true, res: ok({ ok: true }) }));
  await start(page);
  await vmEval(page, 'await vm.openUsage(); await vm.findDuplicates(); vm.loadFiles = () => {};');
  await page.locator('.ff-usage-modal .ff-dupe-row').nth(1).getByRole('button', { name: 'Move to trash' }).click();
  await expect.poll(() => s.seen.length).toBe(1);
  await vmEval(page, 'vm.closeUsage(); await vm.openUsage();');
  await s.release();
  await expect(page.locator('.ff-toast', { hasText: 'Copy moved to trash' })).toBeVisible();
  expect(await get(page, 'vm.dupes')).toBeNull();
});

const report = (m: string) => ({ summary: 'ok', checks: [{ id: 'write', status: 'ok', message: m, fix: null }], ai: { configured: true, provider: 'claude', model: 'm' } });

test('doctor: the report and the AI test of the disk left behind are not shown under the new one', async ({ page }) => {
  const s = await slowFirst(page, /\/api\/fm\/disk\/doctor\?/, (u) => ({ slow: onDisk(u, null) === 'orig', res: ok(report(`report of ${onDisk(u, null)}`)) }));
  const ai = await slowFirst(page, /\/api\/fm\/ai\/test$/, () => ({ slow: true, res: ok({ ok: true, provider: 'claude', model: 'm' }) }));
  await start(page);
  await vmEval(page, "vm.currentDisk = 'orig'; vm.openDoctor();");
  await expect.poll(() => s.seen.length).toBe(1);
  await vmEval(page, "vm.runAiTest();");
  await expect.poll(() => ai.seen.length).toBe(1);
  await vmEval(page, "vm.closeDoctor(); vm.currentDisk = 'other'; await vm.openDoctor();");
  await s.release();
  await ai.release();
  expect(await get(page, '[vm.doctorReport.checks[0].message, vm.doctorLoading, vm.aiTestResult, vm.aiTesting]')).toEqual(['report of other', false, null, false]);
});

const ADMIN = { perms: ['read', 'write', 'delete', 'audit'], allow_audit_export: true };

test('audit: an older list read does not overwrite the newer one', async ({ page }) => {
  const s = await slowFirst(page, /\/api\/fm\/audit\?/, (u) => {
    const action = u.searchParams.get('action');
    return { slow: action === 'upload', res: ok([{ action: action || 'all', file_key: 'a', user_id: 'u', created_at: 1 }]) };
  });
  await start(page, ADMIN);
  await vmEval(page, "await vm.openActivity(); vm.activityFilter.action = 'upload'; vm.loadActivity();");
  await expect.poll(() => s.seen.length).toBe(2);
  await vmEval(page, "vm.activityFilter.action = 'delete'; await vm.loadActivity();");
  await s.release();
  expect(await get(page, '[vm.activityEntries.map(e => e.action), vm.activityLoading]')).toEqual([['delete'], false]);
});

test('audit: integrity results of another disk are neither kept nor painted on a reopen', async ({ page }) => {
  await page.route('**/api/fm/audit?*', (r) => r.fulfill(ok([])));
  const fixity = await slowFirst(page, /\/api\/fm\/fixity\/check$/, (_u, body) => ({ slow: body.disk === 'orig', res: ok({ ok: true, checked: 7 }) }));
  const chain = await slowFirst(page, /\/api\/fm\/audit\/verify\?/, (u) => ({ slow: onDisk(u, null) === 'orig', res: ok({ ok: true, chained: 4 }) }));
  await start(page, ADMIN);
  // answered before the switch: dropped on the reopen
  await vmEval(page, "vm.currentDisk = 'first'; await vm.openActivity(); await vm.runFixity(); await vm.verifyChain();");
  expect(await get(page, '[!!vm.fixityResult, !!vm.chainResult]')).toEqual([true, true]);
  await vmEval(page, "vm.closeActivity(); vm.currentDisk = 'orig'; await vm.openActivity();");
  expect(await get(page, '[vm.fixityResult, vm.chainResult]')).toEqual([null, null]);
  // still out at the switch: dropped when it answers
  await vmEval(page, 'vm.runFixity(); vm.verifyChain();');
  await expect.poll(() => fixity.seen.length + chain.seen.length).toBe(4);
  await vmEval(page, "vm.closeActivity(); vm.currentDisk = 'other'; await vm.openActivity();");
  await fixity.release();
  await chain.release();
  expect(await get(page, '[vm.fixityResult, vm.chainResult, vm.fixityBusy, vm.chainBusy]')).toEqual([null, null, false, false]);
});

// The old answer arrives while the newer request is still out: the panel must keep saying "loading"
// ("Empty trash" stays disabled meanwhile).
for (const c of [
  { name: 'trash', url: /\/api\/fm\/trash\/list\?/, first: 'vm.openTrash()', second: 'vm.closeTrash(); vm.openTrash()', flag: 'vm.trashLoading', body: [] },
  { name: 'versions', url: /\/api\/fm\/versions\?/, first: `vm.openVersionHistory(${FILE('a.txt')})`, second: `vm.closeVersions(); vm.openVersionHistory(${FILE('b.txt')})`, flag: 'vm.versionsLoading', body: { versions: [] } },
  { name: 'usage', url: /\/api\/fm\/usage\?/, first: 'vm.openUsage()', second: 'vm.closeUsage(); vm.openUsage()', flag: 'vm.usageLoading', body: usage(1) },
  { name: 'doctor', url: /\/api\/fm\/disk\/doctor\?/, first: 'vm.openDoctor()', second: 'vm.closeDoctor(); vm.openDoctor()', flag: 'vm.doctorLoading', body: report('x') },
  { name: 'activity', url: /\/api\/fm\/audit\?/, first: 'vm.openActivity()', second: 'vm.loadActivity()', flag: 'vm.activityLoading', body: [], claims: ADMIN },
]) {
  test(`${c.name}: the old answer does not end the newer request's loading state`, async ({ page }) => {
    const gates: (() => void)[] = [];
    let answered = 0;
    await page.route(c.url, async (r) => { await new Promise<void>((res) => gates.push(res)); await r.fulfill(ok(c.body)); answered++; });
    await start(page, c.claims);
    await vmEval(page, `${c.first};`);
    await expect.poll(() => gates.length).toBe(1);
    await vmEval(page, `${c.second};`);
    await expect.poll(() => gates.length).toBe(2);
    gates[0]();
    await expect.poll(() => answered).toBe(1);
    await page.waitForTimeout(150);
    expect(await get(page, c.flag)).toBe(true);
    gates[1]();
    await expect.poll(() => get(page, c.flag)).toBe(false);
  });
}

// ── A late FAILURE of the old request: the error branches have their own guards ──
const fail = (message: string) => json({ data: null, error: message, error_code: 'boom' }, 500);

test('versions: a late failure of the old list does not replace the new one', async ({ page }) => {
  const s = await slowFirst(page, /\/api\/fm\/versions\?/, (u) => u.searchParams.get('path') === 'a.txt'
    ? { slow: true, res: fail('Old file failed') }
    : { slow: false, res: ok({ versions: [{ id: 'b1', ts: 1, size: 1 }] }) });
  await start(page);
  await vmEval(page, `vm.openVersionHistory(${FILE('a.txt')});`);
  await expect.poll(() => s.seen.length).toBe(1);
  await vmEval(page, `vm.closeVersions(); await vm.openVersionHistory(${FILE('b.txt')});`);
  await s.release();
  expect(await get(page, '[vm.versionsError, vm.versionsErrorCode, vm.versionEntries.map(v => v.id)]')).toEqual(['', '', ['b1']]);
});

test('usage: a late failure of the old disk does not show on the reopened dashboard', async ({ page }) => {
  const s = await slowFirst(page, /\/api\/fm\/usage\?/, (u) => onDisk(u, null) === 'orig'
    ? { slow: true, res: fail('Old disk failed') } : { slow: false, res: ok(usage(222)) });
  await start(page);
  await vmEval(page, "vm.currentDisk = 'orig'; vm.openUsage();");
  await expect.poll(() => s.seen.length).toBe(1);
  await vmEval(page, "vm.closeUsage(); vm.currentDisk = 'other'; await vm.openUsage();");
  await s.release();
  expect(await get(page, '[vm.usageError, vm.usageInfo.file_count]')).toEqual(['', 222]);
});

test('usage: a failing reopen shows its error without the previous disk figures', async ({ page }) => {
  await page.route(/\/api\/fm\/usage\?/, (r) => r.fulfill(onDisk(new URL(r.request().url()), null) === 'orig' ? ok(usage(111)) : fail('Disk failed')));
  await start(page);
  await vmEval(page, "vm.currentDisk = 'orig'; await vm.openUsage();");
  await expect(page.locator('.ff-usage-modal .ff-usage-meter')).toBeVisible();
  await vmEval(page, "vm.closeUsage(); vm.currentDisk = 'other'; await vm.openUsage();");
  await expect(page.locator('.ff-usage-modal')).toContainText('Disk failed');
  await expect(page.locator('.ff-usage-modal .ff-usage-meter')).toHaveCount(0);
  expect(await get(page, 'vm.usageInfo')).toBeNull();
});

test('duplicates: a late failure of the old scan does not show on the reopened dashboard', async ({ page }) => {
  await page.route('**/api/fm/usage*', (r) => r.fulfill(ok(usage(1))));
  const s = await slowFirst(page, /\/api\/fm\/duplicates\?/, () => ({ slow: true, res: fail('Old scan failed') }));
  await start(page);
  await vmEval(page, "vm.currentDisk = 'orig'; await vm.openUsage(); vm.findDuplicates();");
  await expect.poll(() => s.seen.length).toBe(1);
  await vmEval(page, "vm.closeUsage(); vm.currentDisk = 'other'; await vm.openUsage();");
  await s.release();
  expect(await get(page, '[vm.dupesError, vm.dupesBusy]')).toEqual(['', false]);
});

test('doctor: a late failure of the old report and AI test is not shown under the new disk', async ({ page }) => {
  const s = await slowFirst(page, /\/api\/fm\/disk\/doctor\?/, (u) => onDisk(u, null) === 'orig'
    ? { slow: true, res: fail('Old disk failed') } : { slow: false, res: ok(report('report of other')) });
  const ai = await slowFirst(page, /\/api\/fm\/ai\/test$/, () => ({ slow: true, res: fail('Old AI failed') }));
  await start(page);
  await vmEval(page, "vm.currentDisk = 'orig'; vm.openDoctor();");
  await expect.poll(() => s.seen.length).toBe(1);
  await vmEval(page, "vm.runAiTest();");
  await expect.poll(() => ai.seen.length).toBe(1);
  await vmEval(page, "vm.closeDoctor(); vm.currentDisk = 'other'; await vm.openDoctor();");
  await s.release();
  await ai.release();
  expect(await get(page, '[vm.doctorError, vm.doctorReport.checks[0].message, vm.aiTestResult, vm.aiTesting]')).toEqual(['', 'report of other', null, false]);
});

test('audit: a late failure of an older list read does not replace the newer one', async ({ page }) => {
  const s = await slowFirst(page, /\/api\/fm\/audit\?/, (u) => u.searchParams.get('action') === 'upload'
    ? { slow: true, res: fail('Old filter failed') }
    : { slow: false, res: ok([{ action: u.searchParams.get('action') || 'all', file_key: 'a', user_id: 'u', created_at: 1 }]) });
  await start(page, ADMIN);
  await vmEval(page, "await vm.openActivity(); vm.activityFilter.action = 'upload'; vm.loadActivity();");
  await expect.poll(() => s.seen.length).toBe(2);
  await vmEval(page, "vm.activityFilter.action = 'delete'; await vm.loadActivity();");
  await s.release();
  expect(await get(page, '[vm.activityError, vm.activityEntries.map(e => e.action)]')).toEqual(['', ['delete']]);
});

for (const c of [
  { name: 'integrity check', url: /\/api\/fm\/fixity\/check$/, run: 'vm.runFixity()', state: '[vm.fixityError, vm.fixityResult, vm.fixityBusy]' },
  { name: 'log verification', url: /\/api\/fm\/audit\/verify\?/, run: 'vm.verifyChain()', state: '[vm.chainError, vm.chainResult, vm.chainBusy]' },
]) {
  test(`audit: a late failure of the ${c.name} of another disk is not painted`, async ({ page }) => {
    await page.route('**/api/fm/audit?*', (r) => r.fulfill(ok([])));
    const s = await slowFirst(page, c.url, () => ({ slow: true, res: fail('Old disk failed') }));
    await start(page, ADMIN);
    await vmEval(page, `vm.currentDisk = 'orig'; await vm.openActivity(); ${c.run};`);
    await expect.poll(() => s.seen.length).toBe(1);
    await vmEval(page, "vm.closeActivity(); vm.currentDisk = 'other'; await vm.openActivity();");
    await s.release();
    expect(await get(page, c.state)).toEqual(['', null, false]);
  });
}
