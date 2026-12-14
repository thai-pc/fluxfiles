import { test, expect, type Page, type Route } from '@playwright/test';
import { mintTokenWithClaims, openManager, cardByName } from './helpers';

/**
 * The host signs another user in (a pushed token, or a new FM_CONFIG): nothing of the previous
 * one may stay on screen or be sent under the new token. A refresh for the same user changes
 * nothing. The listing is mocked per token subject.
 */
const json = (b: unknown) => ({ status: 200, contentType: 'application/json', body: JSON.stringify(b) });
const ok = (data: unknown) => json({ data, error: null });
const dir = (key: string) => ({ key, name: key.split('/').pop(), type: 'dir' });
const file = (name: string) => ({ key: name, name, type: 'file', size: 5, modified: 1700000000, url: `/__files/${name}` });

const TREE: Record<string, Record<string, unknown[]>> = {
  alice: {
    '': [dir('alice-secret-folder'), dir('documents'), file('alice.png')],
    documents: [dir('documents/alice-payroll')],
  },
  bob: { '': [dir('documents'), file('bob.png')], documents: [dir('documents/bob-notes')] },
};

const claims = (sub: string, extra: Record<string, unknown> = {}) => ({
  sub, disks: ['local', 's3'], allow_url_import: true, allow_versioning: true, perms: ['read', 'write', 'delete', 'audit'], ...extra,
});
const subOf = (r: Route) => JSON.parse(Buffer.from(r.request().headers().authorization.split('.')[1], 'base64url').toString()).sub as string;
const param = (r: Route, k: string) => new URL(r.request().url()).searchParams.get(k) || '';

async function setup(page: Page, extra: Record<string, unknown> = {}) {
  const listed: string[] = [];   // "sub disk path"
  await page.route('**/api/fm/list*', (r) => {
    const sub = subOf(r);
    listed.push(`${sub} ${param(r, 'disk')} ${param(r, 'path')}`);
    const items = TREE[sub]?.[param(r, 'path')] ?? [];
    return r.fulfill(ok({ items, next_cursor: null, total: items.length }));
  });
  await page.route('**/api/fm/quota*', (r) => r.fulfill(ok({ supported: true, used_bytes: 1048576 * (subOf(r) === 'alice' ? 7 : 3), max_mb: 100 })));
  await page.route('**/api/fm/trash/list*', (r) => r.fulfill(ok([{ trash_id: 't1', name: `${subOf(r)}-trashed.png`, type: 'file', deleted_at: 1 }])));
  await page.route('**/api/fm/audit?*', (r) => r.fulfill(ok([])));
  await page.route('**/api/fm/versions?*', (r) => r.fulfill(ok({ versions: [] })));
  await page.route('**/api/fm/usage?*', (r) => r.fulfill(ok({ used_bytes: 1, total_files: 1, by_type: {}, top_folders: [] })));
  await openManager(page, mintTokenWithClaims(claims('alice', extra)));
  await expect(cardByName(page, 'alice.png')).toBeVisible();
  return { listed };
}

const vm = (page: Page, js: string) => page.evaluate(`(async () => { const vm = window.Alpine.$data(document.querySelector('.ff-app')); ${js} })()`);

async function post(page: Page, type: string, payload: Record<string, unknown>) {
  await page.evaluate(([t, p]) => window.postMessage({ source: 'fluxfiles', v: 1, type: t, payload: p }, '*'), [type, payload] as const);
  await expect.poll(() => vm(page, 'return vm.token;')).toBe(payload.token);
}
const pushToken = (page: Page, sub: string, extra: Record<string, unknown> = {}) =>
  post(page, 'FM_TOKEN_UPDATED', { token: mintTokenWithClaims(claims(sub, extra)) });
const pushConfig = (page: Page, sub: string) => page.evaluate(() => location.origin).then((endpoint) =>
  post(page, 'FM_CONFIG', { token: mintTokenWithClaims(claims(sub)), disk: 'local', disks: ['local', 's3'], path: '', endpoint }));

const SWITCHES = [['FM_TOKEN_UPDATED', pushToken], ['FM_CONFIG', pushConfig]] as const;
const sidebar = (page: Page) => page.locator('.ff-sidebar');

test('the previous user\'s folder leaves the breadcrumbs, the tree and the address bar', async ({ page }) => {
  const { listed } = await setup(page);
  await vm(page, "vm.navigate('alice-secret-folder');");
  await expect(page).toHaveURL(/path=alice-secret-folder/);
  await pushToken(page, 'bob');
  await expect(cardByName(page, 'bob.png')).toBeVisible();
  await expect(page.locator('body')).not.toContainText('alice-secret-folder');
  await expect(page).not.toHaveURL(/path=/);
  expect(await vm(page, 'return vm.currentPath;')).toBe('');
  expect(listed.filter((l) => l.startsWith('bob') && l.includes('alice'))).toEqual([]);
});

for (const [how, sw] of SWITCHES) {
  test(`${how}: a folder both users have shows the new user's subfolders`, async ({ page }) => {
    await setup(page);
    await vm(page, "await vm.toggleDir('documents');");
    await expect(sidebar(page)).toContainText('alice-payroll');
    await sw(page, 'bob');
    await expect(cardByName(page, 'bob.png')).toBeVisible();
    await expect(sidebar(page)).not.toContainText('alice-payroll');
    await vm(page, "await vm.toggleDir('documents');");
    await expect(sidebar(page)).toContainText('bob-notes');
  });
}

test('a tree answer that was asked for by the previous user is dropped', async ({ page }) => {
  await setup(page);
  let release!: () => void;
  const gate = new Promise<void>((r) => { release = r; });
  let held = false;
  await page.route('**/api/fm/list*dirs_only*', async (r) => {
    if (subOf(r) !== 'alice') return r.fallback();
    held = true;
    await gate;
    await r.fulfill(ok({ items: TREE.alice.documents }));
  });
  await vm(page, "vm.toggleDir('documents');");
  await expect.poll(() => held).toBe(true);
  await pushToken(page, 'bob');
  await expect(cardByName(page, 'bob.png')).toBeVisible();
  release();
  await page.waitForTimeout(300);
  expect(await vm(page, "return vm.dirChildren.documents;")).toBeUndefined();
});

test('a new user without the open disk gets one of their own, and their own storage figure', async ({ page }) => {
  const { listed } = await setup(page);
  await expect(page.locator('.ff-storage-meter')).toContainText('7.0 MB');
  let release!: () => void;
  const gate = new Promise<void>((r) => { release = r; });
  await page.route('**/api/fm/quota*', async (r) => { await gate; await r.fallback(); });
  await pushToken(page, 'bob', { disks: ['s3'] });
  await expect(cardByName(page, 'bob.png')).toBeVisible();
  expect(listed.at(-1)).toBe('bob s3 ');
  expect(await vm(page, 'return [vm.currentDisk, vm.config.disks, vm.quotaLabel, vm.quotaInfo];')).toEqual(['s3', ['s3'], '', null]);
  release();
  await expect(page.locator('.ff-storage-meter')).toContainText('3.0 MB');
});

const DIALOGS = [
  ['Trash', 'await vm.openTrash();', 'showTrash'],
  ['Activity log', 'await vm.openActivity();', 'showActivity'],
  ['Usage', 'await vm.openUsage();', 'showUsage'],
  ['Version history', "await vm.openVersionHistory(vm.files[0]);", 'showVersions'],
  ['New folder', 'vm.createFolder();', 'showNewFolder'],
  ['Import from URL', 'await vm.openUrlImport();', 'showUrlImport'],
] as const;

for (const [name, open, flag] of DIALOGS) {
  test(`${name} closes on a user switch and stays through a token refresh`, async ({ page }) => {
    await setup(page);
    await vm(page, open);
    expect(await vm(page, `return vm.${flag};`)).toBe(true);
    await pushToken(page, 'alice', { jti: 'refreshed' });
    expect(await vm(page, `return vm.${flag};`)).toBe(true);
    await pushToken(page, 'bob');
    expect(await vm(page, `return vm.${flag};`)).toBe(false);
  });

  test(`${name} closes on a user switch by FM_CONFIG`, async ({ page }) => {
    await setup(page);
    await vm(page, open);
    await pushConfig(page, 'bob');
    await expect.poll(() => vm(page, `return vm.${flag};`)).toBe(false);
  });
}

test('the rows of a closed panel are dropped with it', async ({ page }) => {
  await setup(page);
  await vm(page, 'await vm.openTrash();');
  await expect(page.locator('body')).toContainText('alice-trashed.png');
  await pushToken(page, 'bob');
  expect(await vm(page, 'return vm.trashEntries;')).toEqual([]);
});

test('a token refresh keeps the folder, the tree and the selection; "a" and "a/" are one tenant', async ({ page }) => {
  const { listed } = await setup(page, { prefix: 'a' });
  await vm(page, "await vm.toggleDir('documents');");
  await cardByName(page, 'alice.png').click();
  const before = listed.length;
  await pushToken(page, 'alice', { prefix: 'a/', jti: 'refreshed' });
  await page.waitForTimeout(300);
  expect(await vm(page, 'return [vm.detailFile && vm.detailFile.key, Object.keys(vm.expandedDirs), vm.quotaInfo !== null];'))
    .toEqual(['alice.png', ['documents'], true]);
  expect(listed.length).toBe(before);
});

test('files still queued for upload are not sent under another user\'s token', async ({ page }) => {
  await setup(page);
  let release!: () => void;
  const gate = new Promise<void>((r) => { release = r; });
  const uploads: string[] = [];
  await page.route('**/api/fm/upload', async (r) => {
    uploads.push(subOf(r));
    await gate;
    await r.fulfill(ok({ key: 'x.txt' }));
  });
  await vm(page, "vm.uploadFiles([new File(['1'], 'one.txt'), new File(['2'], 'two.txt')]);");
  await expect.poll(() => uploads.length).toBe(1);
  await pushToken(page, 'bob');
  release();
  await expect.poll(() => vm(page, 'return vm.uploading;')).toBe(false);
  expect(uploads).toEqual(['alice']);
});

for (const next of ['alice', 'bob']) {
  test(`a request answered 401 is ${next === 'alice' ? '' : 'not '}repeated when the new token is ${next === 'alice' ? 'the same' : 'another'} user's`, async ({ page }) => {
    await setup(page);
    const sent: string[] = [];
    let release!: () => void;
    const gate = new Promise<void>((r) => { release = r; });
    await page.route('**/api/fm/mkdir', async (r) => {
      sent.push(subOf(r));
      if (sent.length > 1) return r.fulfill(ok({}));
      await gate;
      await r.fulfill({ status: 401, contentType: 'application/json', body: '{"data":null,"error":"Token expired"}' });
    });
    await vm(page, "window.__made = vm.api('POST', '/api/fm/mkdir', { disk: 'local', path: 'n' }).then(() => 'done', (e) => e.message);");
    await expect.poll(() => sent.length).toBe(1);
    release();
    await expect.poll(() => vm(page, 'return vm.authState;')).toBe('refreshing');
    await pushToken(page, next, { jti: 'new' });
    expect(await vm(page, 'return await window.__made;')).toBe(next === 'alice' ? 'done' : 'Session expired');
    expect(sent).toEqual(next === 'alice' ? ['alice', 'alice'] : ['alice']);
  });
}

test('an upload waiting out the write limit is not sent once another user signs in', async ({ page }) => {
  await setup(page);
  const uploads: string[] = [];
  await page.route('**/api/fm/upload', async (r) => {
    uploads.push(subOf(r));
    await r.fulfill({ status: 429, headers: { 'Retry-After': '3' }, contentType: 'application/json',
      body: JSON.stringify({ data: null, error: 'Too many requests', error_code: 'rate_limited' }) });
  });
  await vm(page, "vm.uploadFiles([new File(['1'], 'one.txt')]);");
  await expect.poll(() => vm(page, 'return vm.uploadWait > 0;')).toBe(true);
  await pushToken(page, 'bob');
  await expect.poll(() => vm(page, 'return vm.uploading;'), { timeout: 10_000 }).toBe(false);
  expect(uploads).toEqual(['alice']);
});

test('integrity results of the previous user are dropped, including a late one', async ({ page }) => {
  await setup(page, { allow_audit_export: true });
  await page.route('**/api/fm/audit/verify*', (r) => r.fulfill(ok({ ok: true, entries: 12 })));
  let release!: () => void;
  const gate = new Promise<void>((r) => { release = r; });
  let held = false;
  await page.route('**/api/fm/fixity/check', async (r) => { held = true; await gate; await r.fulfill(ok({ checked: 4 })); });
  const results = "return [vm.fixityResult, vm.chainResult, vm.complianceData];";
  await vm(page, 'await vm.openActivity(); await vm.verifyChain(); vm.complianceData = { rows: [] }; vm.runFixity();');
  await expect.poll(() => held).toBe(true);
  await pushToken(page, 'alice', { allow_audit_export: true, jti: 'refreshed' });
  expect(await vm(page, results)).toEqual([null, { ok: true, entries: 12 }, { rows: [] }]);
  await pushToken(page, 'bob', { allow_audit_export: true });
  expect(await vm(page, results)).toEqual([null, null, null]);
  release();
  await expect.poll(() => vm(page, 'return vm.fixityBusy;')).toBe(false);
  expect(await vm(page, results)).toEqual([null, null, null]);
});

test('an embedded tool closes on a user switch and stays through a token refresh', async ({ page }) => {
  const url = { pdf_tools_url: 'https://pdf.example.com/' };
  await page.route('https://pdf.example.com/**', (r) => r.fulfill({ contentType: 'text/html', body: 'pdf' }));
  await setup(page, url);
  await vm(page, 'await vm.openPdfTools();');
  const frame = page.locator('iframe[title="PDF tools"]');
  await expect(frame).toBeAttached();
  await pushToken(page, 'alice', { ...url, jti: 'refreshed' });
  await expect(frame).toBeAttached();
  await pushToken(page, 'bob', url);
  await expect(frame).toHaveCount(0);
});

test('the disks a new user gets come from what the host asked for, not the previous filter', async ({ page }) => {
  await setup(page, { disks: ['local'] });
  await pushToken(page, 'bob', { disks: ['local', 's3'] });
  expect(await vm(page, 'return [vm.currentDisk, vm.config.disks];')).toEqual(['local', ['local', 's3']]);
});

test('a host-API crop answered after a user switch is ignored', async ({ page }) => {
  await setup(page);
  let release!: () => void;
  const gate = new Promise<void>((r) => { release = r; });
  let held = false;
  await page.route('**/api/fm/crop', async (r) => { held = true; await gate; await r.fulfill(ok({ key: 'alice.png', width: 1, height: 1 })); });
  await vm(page, `window.__events = []; const post = vm.postMessage.bind(vm);
    vm.postMessage = (type, p) => { window.__events.push(p && p.event); post(type, p); };
    vm.detailFile = vm.files.find((f) => f.name === 'alice.png');
    window.__crop = vm.remoteCrop({ x: 0, y: 0, width: 1, height: 1 });`);
  await expect.poll(() => held).toBe(true);
  await pushToken(page, 'bob');
  await expect(cardByName(page, 'bob.png')).toBeVisible();
  release();
  await vm(page, 'await window.__crop;');
  expect(await page.evaluate(() => (window as any).__events)).not.toContain('crop:done');
});

// The switch lands while the request is still out, so its 401 arrives under the new token.
const CASES = [
  ['a request', 'vm.api(\'POST\', \'/api/fm/mkdir\', { disk: \'local\', path: \'n\' })', '**/api/fm/mkdir'],
  ['a plain upload', 'vm.uploadOne(new File([\'1\'], \'one.txt\'), \'local\', \'\')', '**/api/fm/upload'],
] as const;

for (const [what, call, url] of CASES) {
  for (const next of ['alice', 'bob', 'no claims']) {
    test(`${what} answered 401 after ${next === 'bob' ? 'a user switch is not repeated' : `a token refresh (${next}) is repeated`}`, async ({ page }) => {
      await setup(page);
      // A token without sub or prefix: the scope is the same before and after.
      const bare = (jti: string) => mintTokenWithClaims({ sub: '', disks: ['local', 's3'], jti });
      if (next === 'no claims') await post(page, 'FM_TOKEN_UPDATED', { token: bare('old') });
      const sent: string[] = [];
      let release!: () => void;
      const gate = new Promise<void>((r) => { release = r; });
      await page.route(url, async (r) => {
        sent.push(subOf(r));
        if (sent.length > 1) return r.fulfill(ok({ key: 'n' }));
        await gate;
        await r.fulfill({ status: 401, contentType: 'application/json', body: '{"data":null,"error":"Token expired"}' });
      });
      await vm(page, `window.__made = ${call}.then(() => 'done', (e) => e.message);`);
      await expect.poll(() => sent.length).toBe(1);
      if (next === 'no claims') await post(page, 'FM_TOKEN_UPDATED', { token: bare('new') });
      else await pushToken(page, next, { jti: 'new' });
      release();
      // The same user: the 401 asks the host for a token, as it always did.
      if (next !== 'bob') {
        await expect.poll(() => vm(page, 'return vm.authState;')).toBe('refreshing');
        await post(page, 'FM_TOKEN_UPDATED', { token: next === 'alice' ? mintTokenWithClaims(claims('alice', { jti: 'again' })) : bare('again') });
      }
      expect(await vm(page, 'return await window.__made;')).toBe(next === 'bob' ? 'Session expired' : 'done');
      const first = next === 'no claims' ? '' : 'alice';
      expect(sent).toEqual(next === 'bob' ? [first] : [first, first]);
      // The new account was not asked for yet another token on behalf of the old request.
      expect(await vm(page, 'return vm.authState;')).toBe('ok');
    });
  }
}
