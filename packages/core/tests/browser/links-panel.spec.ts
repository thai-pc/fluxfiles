import { test, expect, type Page, type Route } from '@playwright/test';
import { mintTokenWithClaims, openManager, cardByName } from './helpers';

/**
 * The Links panel is the lazy chunk "links": first cold use from the toolbar and the phone
 * "More" menu, the disk it is bound to, which record a revoke or a mute acts on, late list
 * answers, and what a disk, user or token change does to it. The listing and the APIs are mocked.
 */
const json = (b: unknown) => ({ status: 200, contentType: 'application/json', body: JSON.stringify(b) });
const ok = (data: unknown) => json({ data, error: null });
const CLAIMS = { allow_share: true, allow_intake: true, disks: ['local', 's3'] };

const link = (jti: string, label: string) => ({
  jti, label, path: `${label}.png`, expires: 2000000000, views: 0, downloads: 0,
  has_notify: true, notify_recipients: 1, notify_muted: false,
});

type Sent = { url: string; body: Record<string, unknown> };

async function setup(page: Page, claims: Record<string, unknown> = CLAIMS) {
  const chunks: string[] = [];
  page.on('request', (r) => { const m = /\/ui\/([a-z-]+)\.min\.js/.exec(r.url()); if (m) chunks.push(m[1]); });
  await page.route('**/api/fm/list*', (r) => r.fulfill(ok({
    items: [{ key: 'a.png', name: 'a.png', type: 'file', size: 5, modified: 1700000000, url: '/__files/a.png' }],
    next_cursor: null, total: 1,
  })));
  const lists: string[] = [];
  await page.route('**/api/fm/share/list*', (r) => { lists.push(r.request().url()); return r.fulfill(ok([link('s1', 'first'), link('s2', 'second')])); });
  await page.route('**/api/fm/intake/list*', (r) => { lists.push(r.request().url()); return r.fulfill(ok([link('p1', 'portal')])); });
  const sent: Sent[] = [];
  for (const path of ['share/revoke', 'intake/revoke', 'notify/mute']) {
    await page.route(`**/api/fm/${path}`, (r) => {
      sent.push({ url: path, body: r.request().postDataJSON() });
      return r.fulfill(ok({ muted: true }));
    });
  }
  await openManager(page, mintTokenWithClaims(claims));
  await expect(cardByName(page, 'a.png')).toBeVisible();
  return { chunks, lists, sent };
}

const vm = (page: Page, js: string) => page.evaluate(`(async () => { const vm = window.Alpine.$data(document.querySelector('.ff-app')); ${js} })()`);
const panel = (page: Page) => page.locator('[data-ff-host="links"] .ff-links-panel');
const rows = (page: Page) => panel(page).locator('tbody tr');
const revoke = (page: Page, label: string) => rows(page).filter({ hasText: label }).getByRole('button', { name: 'Revoke' });
const toolbar = (page: Page) => page.locator('button[aria-label="Links"]');

async function openFromMore(page: Page) {
  await page.locator('.ff-mobile-more .ff-more-btn').click();
  await page.locator('.ff-more-menu').getByRole('button', { name: 'Links' }).click();
}

async function holdChunk(page: Page) {
  let release!: () => void;
  const gate = new Promise<void>((r) => { release = r; });
  let seen = 0;
  await page.route('**/ui/links.min.js*', async (r) => { seen++; await gate; await r.continue(); });
  return { release, seen: () => seen };
}

const userToken = (sub: string) => mintTokenWithClaims({ ...CLAIMS, sub });

/** The host pushes a config or a fresh token, as it does from the parent window. */
const post = (page: Page, type: string, payload: Record<string, unknown>) => page.evaluate(
  ([t, p]) => window.postMessage({ source: 'fluxfiles', v: 1, type: t, payload: { ...(p as object), endpoint: location.origin } }, '*'),
  [type, payload] as const,
);
const SWITCHES = [
  ['a disk switch', (page: Page) => vm(page, "vm.switchDisk('s3');")],
  ['a user switch by FM_CONFIG', (page: Page) => post(page, 'FM_CONFIG', { token: userToken('someone-else'), disk: 'local', disks: ['local', 's3'] })],
  ['a user switch by FM_TOKEN_UPDATED', (page: Page) => post(page, 'FM_TOKEN_UPDATED', { token: userToken('someone-else') })],
] as const;

for (const phone of [false, true]) {
  test.describe(phone ? 'on a phone' : 'from the toolbar', () => {
    if (phone) test.use({ viewport: { width: 390, height: 844 } });

    test('not loaded at boot; the first use loads it once', async ({ page }) => {
      const { chunks, lists } = await setup(page);
      const open = () => (phone ? openFromMore(page) : toolbar(page).click());
      expect(chunks).toEqual([]);
      const chunk = await holdChunk(page);
      await open();
      await expect.poll(chunk.seen).toBe(1);
      chunk.release();
      await expect(rows(page)).toHaveCount(2);
      await page.keyboard.press('Escape');
      await expect(panel(page)).toBeHidden();
      await open();
      // The panel opens one frame later (a dialog painted meanwhile wins), and the old rows
      // are still in the hidden DOM: wait for the panel and for its list request.
      await expect(panel(page)).toBeVisible();
      await expect.poll(() => lists.length).toBe(2);
      await expect(rows(page)).toHaveCount(2);
      expect(chunks).toEqual(['links']);
    });
  });
}

test('revoke asks first and revokes the row that was clicked, on the disk the panel was opened on', async ({ page }) => {
  const { sent, lists } = await setup(page);
  let accept = false;
  const asked: string[] = [];
  page.on('dialog', (d) => { asked.push(d.message()); return accept ? d.accept() : d.dismiss(); });
  await toolbar(page).click();
  await expect(rows(page)).toHaveCount(2);
  await vm(page, "vm.currentDisk = 's3';");
  await revoke(page, 'second').click();
  expect(asked).toHaveLength(1);
  expect(sent).toEqual([]);
  accept = true;
  await revoke(page, 'second').click();
  await expect.poll(() => lists.length).toBe(2);
  expect(sent).toEqual([{ url: 'share/revoke', body: { disk: 'local', jti: 's2' } }]);
  expect(lists[1]).toContain('disk=local');

  await rows(page).filter({ hasText: 'first' }).getByTestId('notify-bell').click();
  await expect.poll(() => sent.length).toBe(2);
  expect(sent[1]).toEqual({ url: 'notify/mute', body: { module: 'share', disk: 'local', jti: 's1', muted: true } });
});

/** Answer the share list only when told to; `n` counts the requests. */
async function holdShareList(page: Page) {
  const pending: Route[] = [];
  await page.route('**/api/fm/share/list*', (r) => { pending.push(r); });
  return pending;
}

test('a list answer for the tab left behind does not end the loading of the open one', async ({ page }) => {
  await setup(page);
  const share = await holdShareList(page);
  let release!: () => void;
  const gate = new Promise<void>((r) => { release = r; });
  await page.route('**/api/fm/intake/list*', async (r) => { await gate; await r.fulfill(ok([link('p1', 'portal')])); });
  await toolbar(page).click();
  await expect.poll(() => share.length).toBe(1);
  await panel(page).getByRole('button', { name: 'Upload portals' }).click();
  await share[0].fulfill(json({ data: null, error: 'share list broke' }));
  await page.waitForTimeout(200);
  expect(await vm(page, 'return [vm.linksTab, vm.linksLoading, vm.linksError];')).toEqual(['intake', true, '']);
  release();
  await expect(rows(page)).toHaveCount(1);
});

test('a list answer from before the panel was closed does not paint into the reopened one', async ({ page }) => {
  await setup(page);
  const share = await holdShareList(page);
  await toolbar(page).click();
  await expect.poll(() => share.length).toBe(1);
  await page.keyboard.press('Escape');
  await expect(panel(page)).toBeHidden();
  await toolbar(page).click();
  await expect.poll(() => share.length).toBe(2);
  await share[1].fulfill(ok([link('n1', 'newer')]));
  await expect(rows(page)).toHaveText(/newer/);
  await share[0].fulfill(ok([link('o1', 'older'), link('o2', 'older-still')]));
  await page.waitForTimeout(200);
  await expect(rows(page)).toHaveCount(1);
  await expect(rows(page)).toHaveText(/newer/);
});

for (const [what, leave] of SWITCHES) {
  test(`${what} closes the panel and drops its rows`, async ({ page }) => {
    await setup(page);
    await toolbar(page).click();
    await expect(rows(page)).toHaveCount(2);
    await leave(page);
    await expect(panel(page)).toBeHidden();
    expect(await vm(page, 'return [vm.showLinks, vm.shareList, vm.intakeList];')).toEqual([false, [], []]);
  });

  test(`while the chunk loads, ${what} opens nothing`, async ({ page }) => {
    const { lists } = await setup(page);
    const chunk = await holdChunk(page);
    await toolbar(page).click();
    await expect.poll(chunk.seen).toBe(1);
    await leave(page);
    await page.waitForTimeout(200);
    chunk.release();
    await vm(page, "await vm.ensureFeature('links');");
    await expect(panel(page)).toBeHidden();
    expect(lists).toEqual([]);
  });
}

test('a token refresh for the same user keeps the panel, its rows and the selection', async ({ page }) => {
  const { lists } = await setup(page);
  await cardByName(page, 'a.png').click();
  await toolbar(page).click();
  await expect(rows(page)).toHaveCount(2);
  const fresh = mintTokenWithClaims({ ...CLAIMS, jti: 'fresh' });
  await post(page, 'FM_TOKEN_UPDATED', { token: fresh });
  await expect.poll(() => vm(page, 'return vm.token;')).toBe(fresh);
  await expect(panel(page)).toBeVisible();
  await expect(rows(page)).toHaveCount(2);
  expect(await vm(page, 'return vm.detailFile && vm.detailFile.key;')).toBe('a.png');
  expect(lists.length).toBe(1);
});

test('a token for another user clears the old selection and loads the new listing', async ({ page }) => {
  await setup(page);
  await cardByName(page, 'a.png').click();
  const listed = page.waitForRequest('**/api/fm/list*');
  await post(page, 'FM_TOKEN_UPDATED', { token: userToken('someone-else') });
  await listed;
  await expect(cardByName(page, 'a.png')).toBeVisible();
  expect(await vm(page, 'return vm.detailFile;')).toBeNull();
});

test('the locked teaser loads no chunk', async ({ page }) => {
  await page.route('**/api/fm/license*', (r) => r.fulfill(ok({ modules: [] })));
  const { chunks } = await setup(page, { pro_hints: true });
  await page.locator('.ff-pro-locked').click();
  await expect.poll(() => vm(page, 'return vm.showLocked;')).toBe(true);
  expect(chunks).not.toContain('links');
});

test('a chunk that fails to load toasts, and the next click loads it', async ({ page }) => {
  await setup(page);
  let fail = true;
  await page.route('**/ui/links.min.js*', (r) => (fail ? r.abort() : r.continue()));
  await toolbar(page).click();
  await expect(page.locator('.ff-toast')).toContainText('Could not load this part of the interface');
  await expect(panel(page)).toBeHidden();
  fail = false;
  await toolbar(page).click();
  await expect(rows(page)).toHaveCount(2);
});
