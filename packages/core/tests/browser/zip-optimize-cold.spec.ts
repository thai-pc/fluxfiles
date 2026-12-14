import { test, expect, type Page, type Route } from '@playwright/test';
import { mintTokenWithClaims, openManager, cardByName } from './helpers';

/**
 * Zip download, extract and optimize are the lazy chunk features/zip-optimize: disk and paths are
 * taken at click time, a failed load toasts and recovers, and a user switch drops the rest.
 */
const json = (b: unknown) => ({ status: 200, contentType: 'application/json', body: JSON.stringify(b) });
const ok = (data: unknown) => json({ data, error: null });
const claims = (sub: string) => ({ sub, disks: ['local', 's3'], allow_optimize: true });
const subOf = (r: Route) => JSON.parse(Buffer.from(r.request().headers().authorization.split('.')[1], 'base64url').toString()).sub as string;
const NAMES = ['a.png', 'b.png', 'pack.zip'];

const vm = (page: Page, js: string) => page.evaluate(`(async () => { const vm = window.Alpine.$data(document.querySelector('.ff-app')); ${js} })()`);

async function setup(page: Page) {
  const calls: { op: string; sub: string; body: any }[] = [];
  const downloads: string[] = [];
  page.on('download', (d) => downloads.push(d.suggestedFilename()));
  await page.route('**/api/fm/list*', (r) => r.fulfill(ok({
    items: NAMES.map((n) => ({ key: n, name: n, type: 'file', size: 5, modified: 1700000000, url: `/__files/${n}` })),
    next_cursor: null, total: NAMES.length,
  })));
  await page.route(/\/api\/fm\/(zip|extract|optimize)$/, (r) => {
    const op = r.request().url().split('/').pop()!;
    calls.push({ op, sub: subOf(r), body: r.request().postDataJSON() });
    if (op === 'zip') return r.fulfill({ status: 200, contentType: 'application/zip', body: 'PK' });
    return r.fulfill(ok({ extracted: 1, saved_bytes: 10 }));
  });
  await openManager(page, mintTokenWithClaims(claims('alice')));
  await expect(cardByName(page, 'a.png')).toBeVisible();
  return { calls, downloads };
}

async function holdChunk(page: Page) {
  let release!: () => void;
  const gate = new Promise<void>((r) => { release = r; });
  let seen = 0;
  await page.route('**/ui/zip-optimize.min.js*', async (r) => { seen++; await gate; await r.continue(); });
  return { release, seen: () => seen };
}

const pushToken = async (page: Page, sub: string) => {
  const token = mintTokenWithClaims(claims(sub));
  await page.evaluate((t) => window.postMessage({ source: 'fluxfiles', v: 1, type: 'FM_TOKEN_UPDATED', payload: { token: t } }, '*'), token);
  await expect.poll(() => vm(page, 'return vm.token;')).toBe(token);
};

const selectBoth = (page: Page) => vm(page, 'vm.selected = vm.files.slice().filter((f) => f.name.endsWith(".png"));');

test('not loaded at boot; a cold click in the toolbar keeps the disk and paths of the click', async ({ page }) => {
  const chunk = await holdChunk(page);
  const s = await setup(page);
  expect(chunk.seen()).toBe(0);
  await cardByName(page, 'a.png').click();
  await cardByName(page, 'b.png').click({ modifiers: ['ControlOrMeta'] });
  const label = await vm(page, "return vm.t('optimize.title');") as string;
  await page.getByRole('button', { name: label }).first().click();
  await expect.poll(chunk.seen).toBe(1);
  await vm(page, "vm.selected = []; vm.currentDisk = 's3';");
  chunk.release();
  await expect.poll(() => s.calls.length).toBe(1);
  expect(s.calls[0]).toMatchObject({ op: 'optimize', body: { disk: 'local' } });
  expect(s.calls[0].body.paths.sort()).toEqual(['a.png', 'b.png']);
});

test('a double click during the load sends one request; extract and zip share the one chunk', async ({ page }) => {
  const chunk = await holdChunk(page);
  const s = await setup(page);
  await vm(page, "window.__a = [vm.extractZip(vm.files[2]), vm.extractZip(vm.files[2])];");
  expect(await vm(page, 'return vm.zipBusy;')).toBe(true);
  chunk.release();
  await vm(page, 'await Promise.all(window.__a); await vm.downloadZip(["a.png"], "x");');
  expect(s.calls.map((c) => c.op)).toEqual(['extract', 'zip']);
  expect(chunk.seen()).toBe(1);
  await expect.poll(() => s.downloads).toEqual(['x.zip']);
});

test('a failed load toasts, frees the button and recovers on the next click', async ({ page }) => {
  const s = await setup(page);
  await page.route('**/ui/zip-optimize.min.js*', (r) => r.fulfill({ status: 404, body: '' }));
  await vm(page, 'await vm.downloadZip(["a.png"], "x"); await vm.optimizeFiles(["a.png"]);');
  await expect(page.locator('.ff-toast')).toContainText('Could not load this part of the interface');
  expect(await vm(page, 'return [vm.zipBusy, vm.optimizeBusy];')).toEqual([false, false]);
  expect(s.calls).toEqual([]);
  await page.unroute('**/ui/zip-optimize.min.js*');
  await vm(page, 'await vm.optimizeFiles(["a.png"]);');
  expect(s.calls.map((c) => c.op)).toEqual(['optimize']);
});

test('a user switch while the chunk loads sends nothing', async ({ page }) => {
  const chunk = await holdChunk(page);
  const s = await setup(page);
  await selectBoth(page);
  await vm(page, 'window.__a = [vm.downloadZip(["a.png"]), vm.extractZip(vm.files[2]), vm.optimizeFiles(["b.png"])];');
  await pushToken(page, 'bob');
  expect(await vm(page, 'return [vm.zipBusy, vm.optimizeBusy];')).toEqual([false, false]);
  chunk.release();
  await vm(page, 'await Promise.all(window.__a);');
  expect(s.calls).toEqual([]);
});

for (const [op, go] of [['zip', 'vm.downloadZip(["a.png"])'], ['extract', 'vm.extractZip(vm.files[2])'], ['optimize', 'vm.optimizeFiles(["a.png"])']]) {
  test(`${op}: an answer that arrives after a user switch is ignored`, async ({ page }) => {
    const s = await setup(page);
    let release!: () => void;
    const gate = new Promise<void>((r) => { release = r; });
    let held = false;
    await page.route(`**/api/fm/${op}`, async (r) => { held = true; await gate; await r.fallback(); });
    await vm(page, `window.__a = ${go};`);
    await expect.poll(() => held).toBe(true);
    await pushToken(page, 'bob');
    await vm(page, 'vm.toastMessage = "";');
    release();
    await vm(page, 'await window.__a;');
    await page.waitForTimeout(200);
    expect(await vm(page, 'return [vm.toastMessage, vm.zipBusy, vm.optimizeBusy];')).toEqual(['', false, false]);
    expect(s.downloads).toEqual([]);
  });
}

test('a long optimize batch sends no further files after a user switch', async ({ page }) => {
  await setup(page);
  const sent: string[] = [];
  let release!: () => void;
  const gate = new Promise<void>((r) => { release = r; });
  await page.route('**/api/fm/optimize', async (r) => {
    sent.push(subOf(r));
    await gate;
    await r.fulfill(ok({ total_saved_bytes: 1, truncated: true, remaining: ['b.png'] }));
  });
  await vm(page, 'window.__a = vm.optimizeFiles(["a.png", "b.png"]);');
  await expect.poll(() => sent.length).toBe(1);
  await pushToken(page, 'bob');
  release();
  await vm(page, 'await window.__a;');
  expect(sent).toEqual(['alice']);
});
