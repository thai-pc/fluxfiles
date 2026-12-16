import { test, expect, type Page } from '@playwright/test';
import { mintTokenWithClaims, openManager, cardByName, imageFile, pngFile } from './helpers';

/**
 * The crop editor, the watermark editor and the URL import dialog are lazy chunks
 * (crop, watermark, url-import): first cold use, dragging on that first open (LTR and RTL),
 * what a disk, file or user switch does while one loads or runs, and what a token refresh keeps.
 * The listing is mocked per token subject; the image is a real PNG served to the editors.
 */
const json = (b: unknown, status = 200) => ({ status, contentType: 'application/json', body: JSON.stringify(b) });
const ok = (data: unknown) => json({ data, error: null });
const PNG = imageFile('a.png', 400, 300).buffer;
const file = (name: string) => ({ key: name, name, type: 'file', size: 5, modified: 1700000000, url: `/__files/${name}` });
const claims = (sub: string, extra: Record<string, unknown> = {}) => ({ sub, disks: ['local', 's3'], allow_url_import: true, ...extra });
const APP = `window.Alpine.$data(document.querySelector('.ff-app'))`;
const vm = (page: Page, js: string) => page.evaluate(`(async () => { const vm = ${APP}; ${js} })()`);

async function setup(page: Page) {
  const chunks: string[] = [];
  page.on('request', (r) => { const m = /\/ui\/([a-z-]+)\.min\.js/.exec(r.url()); if (m) chunks.push(m[1]); });
  await page.route('**/__files/**', (r) => r.fulfill({ contentType: 'image/png', body: PNG }));
  await page.route('**/api/fm/list*', (r) => r.fulfill(ok({ items: [file('a.png'), file('b.png')], next_cursor: null, total: 2 })));
  await openManager(page, mintTokenWithClaims(claims('alice')));
  await expect(cardByName(page, 'a.png')).toBeVisible();
  return chunks;
}

/** Hold one request until release(). */
async function hold(page: Page, url: string, body?: unknown) {
  let release!: () => void;
  const gate = new Promise<void>((r) => { release = r; });
  const sent: any[] = [];
  await page.route(url, async (r) => {
    sent.push(r.request().method() === 'POST' ? r.request().postDataJSON() : r.request().url());
    await gate;
    if (body === undefined) await r.continue(); else await r.fulfill(ok(body));
  });
  return { release, sent };
}

async function pushToken(page: Page, sub: string, extra: Record<string, unknown> = {}) {
  const token = mintTokenWithClaims(claims(sub, extra));
  await page.evaluate((t) => window.postMessage({ source: 'fluxfiles', v: 1, type: 'FM_TOKEN_UPDATED', payload: { token: t } }, '*'), token);
  await expect.poll(() => vm(page, 'return vm.token;')).toBe(token);
}

const tab = (page: Page, name: 'Crop' | 'Watermark') => page.locator('.ff-detail-tabs').getByRole('button', { name, exact: true });
const openDetail = async (page: Page, name = 'a.png') => { await cardByName(page, name).click(); await expect(page.locator('.ff-detail-tabs')).toBeVisible(); };

/** Drag from one fraction of the element to another. */
async function drag(page: Page, selector: string, from: [number, number], to: [number, number]) {
  const el = page.locator(selector);
  await el.scrollIntoViewIfNeeded();
  const b = (await el.boundingBox())!;
  await page.mouse.move(b.x + b.width * from[0], b.y + b.height * from[1]);
  await page.mouse.down();
  await page.mouse.move(b.x + b.width * to[0], b.y + b.height * to[1], { steps: 6 });
  await page.mouse.up();
}

for (const locale of ['en', 'ar']) {
  test(`${locale}: dragging works on the first cold open of the crop editor`, async ({ page }) => {
    const chunks = await setup(page);
    if (locale === 'ar') await vm(page, "await vm.switchLocale('ar');");
    expect(chunks).toEqual([]);
    await cardByName(page, 'a.png').click();
    await page.locator('.ff-detail-tabs button').nth(3).click();
    await expect(page.locator('.ff-crop-selection')).toBeVisible();
    await drag(page, '.ff-crop-container', [0.25, 0.25], [0.75, 0.5]);
    const d: any = await vm(page, 'return { ...vm.cropData };');
    expect(Math.abs(d.x - 100)).toBeLessThanOrEqual(3);
    expect(Math.abs(d.y - 75)).toBeLessThanOrEqual(3);
    expect(Math.abs(d.w - 200)).toBeLessThanOrEqual(3);
    expect(Math.abs(d.h - 75)).toBeLessThanOrEqual(3);
    expect(chunks).toEqual(['crop']);
  });

  test(`${locale}: dragging works on the first cold open of the watermark editor`, async ({ page }) => {
    const chunks = await setup(page);
    if (locale === 'ar') await vm(page, "await vm.switchLocale('ar');");
    await cardByName(page, 'a.png').click();
    await page.locator('.ff-detail-tabs button').nth(4).click();
    await page.locator('.ff-wm-controls input[type=file]').setInputFiles(pngFile('logo.png'));
    const mark = page.locator('.ff-wm-mark').first();
    await expect(mark).toBeVisible();
    await mark.scrollIntoViewIfNeeded();
    const m = (await mark.boundingBox())!;
    const s = (await page.locator('.ff-wm-stage').boundingBox())!;
    await page.mouse.move(m.x + m.width / 2, m.y + 6);
    await page.mouse.down();
    await page.mouse.move(s.x + s.width * 0.25, s.y + s.height * 0.3, { steps: 6 });
    await page.mouse.up();
    expect(await vm(page, 'return vm.wm.x;')).toBeLessThan(0.4);
    expect(chunks).toEqual(['watermark']);
  });
}

test('phone: the crop tab of the detail panel loads and drags on first use', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 });
  const chunks = await setup(page);
  await vm(page, 'vm._showDetail(vm.files[0]);');
  await tab(page, 'Crop').click();
  await expect(page.locator('.ff-crop-selection')).toBeVisible();
  await drag(page, '.ff-crop-container', [0.1, 0.1], [0.5, 0.5]);
  expect(await vm(page, 'return vm.cropData.w;')).toBeGreaterThan(100);
  expect(chunks).toEqual(['crop']);
});

test('another tab, another file or a failed load while an editor chunk loads sets nothing up', async ({ page }) => {
  await setup(page);
  const chunk = await hold(page, '**/ui/crop.min.js*');
  await openDetail(page);
  await tab(page, 'Crop').click();
  await expect.poll(() => chunk.sent.length).toBe(1);
  await cardByName(page, 'b.png').click();
  chunk.release();
  await page.waitForFunction(`typeof ${APP}.initCrop === 'function'`);
  expect(await vm(page, 'return [vm.activeTab, vm.cropActive, vm.detailFile.key];')).toEqual(['info', false, 'b.png']);

  await page.route('**/ui/watermark.min.js*', (r) => r.fulfill({ status: 404, body: 'nope' }));
  await tab(page, 'Watermark').click();
  await expect(page.locator('.ff-toast')).toBeVisible();
  expect(await vm(page, 'return vm.activeTab;')).toBe('info');
  await page.unroute('**/ui/watermark.min.js*');
  await tab(page, 'Watermark').click();
  await expect(page.locator('.ff-wm-panel')).toBeVisible();
});

test('a token refresh keeps the crop selection, the watermark text and the typed URL; another user gets none of them', async ({ page }) => {
  await setup(page);
  await openDetail(page);
  await tab(page, 'Watermark').click();
  await page.locator('.ff-wm-panel').getByRole('button', { name: 'Text', exact: true }).click();
  await page.locator('.ff-wm-panel input.ff-input').fill('alice mark');
  await tab(page, 'Crop').click();
  await expect(page.locator('.ff-crop-selection')).toBeVisible();
  await page.locator('.ff-crop-input-group input').first().fill('7');
  await vm(page, 'await vm.openUrlImport();');
  await page.locator('.ff-import-input').fill('https://alice.example/secret.png');

  await pushToken(page, 'alice', { jti: 'refreshed' });
  expect(await vm(page, 'return [vm.activeTab, vm.cropData.x, vm.wm.text, vm.urlImportUrl, vm.showUrlImport];'))
    .toEqual(['crop', 7, 'alice mark', 'https://alice.example/secret.png', true]);

  await pushToken(page, 'bob');
  expect(await vm(page, 'return [vm.cropData.w, vm.cropSaving, vm.wm.text, vm.wm.type, vm.urlImportUrl, vm.showUrlImport];'))
    .toEqual([0, false, '', 'logo', '', false]);
});

for (const [name, url, start] of [
  ['crop', '**/api/fm/crop', "vm.saveCrop('copy');"],
  ['watermark', '**/api/fm/watermark', "vm.wm.type = 'text'; vm.wm.text = 'x'; vm.saveWatermark('copy');"],
] as const) {
  test(`${name}: the save is bound to the file it was clicked for; its answer is dropped after a user switch`, async ({ page }) => {
    await setup(page);
    await openDetail(page);
    await tab(page, name === 'crop' ? 'Crop' : 'Watermark').click();
    await page.waitForFunction(name === 'crop' ? `${APP}.cropData && ${APP}.cropData.w > 0` : `typeof ${APP}.saveWatermark === 'function'`);
    const req = await hold(page, url, { key: 'a_copy.png' });
    await vm(page, start);
    await expect.poll(() => req.sent.length).toBe(1);
    expect([req.sent[0].disk, req.sent[0].path]).toEqual(['local', 'a.png']);
    await pushToken(page, 'bob');
    await vm(page, "window.__events = []; const post = vm.postMessage; vm.postMessage = function (t, p) { window.__events.push(p && p.event); return post.call(this, t, p); };");
    req.release();
    await page.waitForTimeout(400);
    expect(await vm(page, 'return [window.__events, vm.cropSaving || vm.wmSaving || false];')).toEqual([[], false]);
  });
}

test('URL import: the first cold use from the toolbar opens one focused dialog, once', async ({ page }) => {
  const chunks = await setup(page);
  expect(chunks).toEqual([]);
  const button = page.getByTitle('Import from URL');
  await button.dblclick();
  await expect(page.locator('.ff-import-input')).toBeFocused();
  await expect(page.getByRole('dialog', { name: 'Import from URL' })).toHaveCount(1);
  expect(chunks).toEqual(['url-import']);
});

test('URL import: a disk or user switch, or another dialog, while the chunk loads cancels the opening', async ({ page }) => {
  for (const [what, act] of [
    ['disk', () => vm(page, "vm.switchDisk('s3');")],
    ['user', () => pushToken(page, 'bob')],
    ['dialog', () => vm(page, 'vm.createFolder();')],
  ] as const) {
    await page.unrouteAll({ behavior: 'ignoreErrors' });
    await setup(page);
    const chunk = await hold(page, '**/ui/url-import.min.js*');
    await vm(page, 'vm.openUrlImport();');
    await expect.poll(() => chunk.sent.length, what).toBe(1);
    await act();
    chunk.release();
    await page.waitForFunction(`typeof ${APP}.importUrl === 'function'`);
    await page.waitForTimeout(200);
    expect(await vm(page, 'return vm.showUrlImport;'), what).toBe(false);
  }
});

test('URL import: a dialog asked for in the same frame as the opening wins, painted or not', async ({ page }) => {
  await setup(page);
  await vm(page, 'vm.openUrlImport();');
  await expect.poll(() => vm(page, 'return vm.showUrlImport;')).toBe(true);
  await vm(page, 'vm.closeUrlImport();');
  await expect(page.getByRole('dialog', { name: 'Import from URL' })).toBeHidden();
  // The chunk is loaded now, so the opening resolves before Alpine paints the other dialog.
  await vm(page, 'vm.openUrlImport(); vm.createFolder();');
  await page.waitForTimeout(300);
  expect(await vm(page, 'return [vm.showUrlImport, vm.showNewFolder];')).toEqual([false, true]);
});

test('URL import: reopened while it runs it shows the same request; a disk switch leaves the dialog open', async ({ page }) => {
  await setup(page);
  const req = await hold(page, '**/api/fm/import-url', { key: 'x.png', name: 'x.png' });
  await vm(page, 'await vm.openUrlImport();');
  await page.locator('.ff-import-input').fill('https://example.com/x.png');
  await page.locator('.ff-import-input').press('Enter');
  await expect.poll(() => req.sent.length).toBe(1);
  expect(req.sent[0]).toEqual({ disk: 'local', path: '', url: 'https://example.com/x.png' });
  await vm(page, 'vm.closeUrlImport(); await vm.openUrlImport();');
  await expect(page.locator('.ff-import-status')).toContainText('Importing');
  await vm(page, "vm.switchDisk('s3');");
  expect(await vm(page, 'return [vm.showUrlImport, vm.urlImportState];')).toEqual([true, 'importing']);
  req.release();
  await expect(page.locator('.ff-import-file')).toHaveText('x.png');
  expect(req.sent).toHaveLength(1);
});

test('URL import: an answer for the previous user is dropped', async ({ page }) => {
  await setup(page);
  const req = await hold(page, '**/api/fm/import-url', { key: 'x.png', name: 'x.png' });
  await vm(page, "await vm.openUrlImport(); vm.urlImportUrl = 'https://example.com/x.png'; vm.importUrl();");
  await expect.poll(() => req.sent.length).toBe(1);
  await pushToken(page, 'bob');
  req.release();
  await page.waitForTimeout(400);
  expect(await vm(page, 'return [vm.showUrlImport, vm.urlImportState, vm.urlImportResult];')).toEqual([false, 'input', null]);
  await expect(page.locator('.ff-toast')).toBeHidden();
});

test('Replace pressed before the next image has loaded sends nothing', async ({ page }) => {
  await setup(page);
  await openDetail(page);
  await tab(page, 'Crop').click();
  await expect(page.locator('.ff-crop-selection')).toBeVisible();
  let release!: () => void;
  const gate = new Promise<void>((r) => { release = r; });
  await page.route('**/__files/b-slow.png', async (r) => { await gate; await r.fulfill({ contentType: 'image/png', body: PNG }); });
  const saved = await hold(page, '**/api/fm/crop', { key: 'b.png', width: 1, height: 1 });
  await openDetail(page, 'b.png');
  // The grid already fetched b.png, so the browser may reuse it without a request: give the editor a URL of its own.
  await vm(page, "vm.detailFile.url = '/__files/b-slow.png';");
  await tab(page, 'Crop').click();
  await vm(page, 'await new Promise((r) => vm.$nextTick(r));');
  expect(await vm(page, 'return [vm._cropNatW, vm._cropNatH];')).toEqual([0, 0]);
  await vm(page, "vm.cropData = { x: 1, y: 1, w: 10, h: 10 }; await vm.saveCrop('replace');");
  expect(saved.sent).toEqual([]);
  release();
  await expect.poll(() => vm(page, 'return vm._cropNatW;')).toBe(400);
});
