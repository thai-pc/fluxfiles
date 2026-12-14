import { test, expect, type Page } from '@playwright/test';
import { mintTokenWithClaims, openManager, cardByName } from './helpers';

/**
 * window.FluxFilesUI.register() (assets/src/lib/modules.js), piloted on OCR: the gate's three states
 * (hidden / locked / on), the lazy chunk behind the registered actions, and what a definition is
 * refused for. The listing and the APIs are mocked.
 */
const json = (b: unknown, status = 200) => ({ status, contentType: 'application/json', body: JSON.stringify(b) });
const ok = (data: unknown) => json({ data, error: null });
const NAMES = ['a.png', 'b.png', 'notes.txt'];
const LABEL = 'Extract text (OCR)';

async function setup(page: Page, claims: Record<string, unknown>, opts: { realModuleAvailability?: boolean } = {}) {
  const chunks: string[] = [];
  page.on('request', (r) => { if (r.url().includes('/ui/mod-ocr')) chunks.push(r.url()); });
  await page.route('**/api/fm/list*', (r) => r.fulfill(ok({
    items: NAMES.map((n) => ({ key: n, name: n, type: 'file', size: 5, modified: 1700000000, url: `/__files/${n}` })),
    next_cursor: null, total: NAMES.length,
  })));
  await openManager(page, mintTokenWithClaims(claims), opts);
  await expect(cardByName(page, 'a.png')).toBeVisible();
  return chunks;
}

const vm = (page: Page, js: string) => page.evaluate(`(async () => { const vm = window.Alpine.$data(document.querySelector('.ff-app')); ${js} })()`);
const menu = (page: Page) => page.locator('.ff-context-menu');
const dialog = (page: Page) => page.getByRole('dialog', { name: LABEL });
async function rightClick(page: Page, name: string) {
  await cardByName(page, name).click({ button: 'right' });
  await expect(menu(page)).toBeVisible();
}
/** Hold the chunk request until release(). */
async function holdChunk(page: Page) {
  let release!: () => void;
  const gate = new Promise<void>((r) => { release = r; });
  let seen = 0;
  await page.route('**/ui/mod-ocr.min.js*', async (r) => { seen++; await gate; await r.continue(); });
  return { release, seen: () => seen };
}
async function expectNoOcr(page: Page) {
  await rightClick(page, 'a.png');
  await expect(menu(page).getByText('Rename')).toBeVisible();
  await expect(menu(page).getByText(LABEL)).toHaveCount(0);
  await vm(page, "vm.closeDesktopContextMenu(); await vm.openModule('ocr', vm.files[0]);");
  await expect(dialog(page)).toHaveCount(0);
}

test('hidden: without the claim there is no entry and the chunk is never requested', async ({ page }) => {
  const chunks = await setup(page, {});
  await expectNoOcr(page);
  expect(chunks).toEqual([]);
});

test('hidden: claim on but the server cannot serve the module', async ({ page }) => {
  await page.route('**/api/fm/modules/unavailable', (r) => r.fulfill(ok({ unavailable: ['ocr'] })));
  const chunks = await setup(page, { allow_ocr: true }, { realModuleAvailability: true });
  await expect.poll(() => vm(page, "return vm.proGate('allow_ocr', 'ocr');")).toBe('hidden');
  await expectNoOcr(page);
  expect(chunks).toEqual([]);
});

test('locked: unlicensed evaluation offers no OCR entry, loads no chunk, keeps the one Pro affordance', async ({ page }) => {
  await page.route('**/api/fm/license', (r) => r.fulfill(ok({ modules: [], unknown: false })));
  const chunks = await setup(page, { pro_hints: true });
  await expect.poll(() => vm(page, "return vm.proGate('allow_ocr', 'ocr');")).toBe('locked');
  await expect(page.locator('.ff-pro-locked').first()).toBeVisible();
  await expectNoOcr(page);
  expect(chunks).toEqual([]);
});

test('on: no chunk at boot; the first use from the context menu loads it once and works', async ({ page }) => {
  const chunks = await setup(page, { allow_ocr: true });
  expect(chunks).toEqual([]);
  let posted: unknown = null;
  await page.route('**/api/fm/ocr', (r) => { posted = r.request().postDataJSON(); return r.fulfill(ok({ text: 'Hello' })); });

  const chunk = await holdChunk(page);
  await rightClick(page, 'a.png');
  await menu(page).getByRole('button', { name: LABEL }).click();
  await expect(menu(page)).toBeHidden();
  await expect.poll(chunk.seen).toBe(1);
  chunk.release();
  await dialog(page).getByRole('button', { name: 'Extract text' }).click();
  await expect(dialog(page).locator('textarea')).toHaveValue('Hello');
  expect(posted).toEqual({ disk: 'local', path: 'a.png', lang: 'eng' });

  await page.keyboard.press('Escape');
  await expect(dialog(page)).toBeHidden();
  await rightClick(page, 'b.png');
  await menu(page).getByRole('button', { name: LABEL }).click();
  await expect(dialog(page).locator('.ff-activity-state').first()).toHaveText('b.png');
  await expect(dialog(page).locator('textarea')).toHaveCount(0);
  expect(chunks).toHaveLength(1);
});

test('on: images only, and only with write', async ({ page }) => {
  await setup(page, { allow_ocr: true });
  await rightClick(page, 'notes.txt');
  await expect(menu(page).getByText(LABEL)).toHaveCount(0);
  await setup(page, { allow_ocr: true, perms: ['read'] });
  await rightClick(page, 'a.png');
  await expect(menu(page).getByText(LABEL)).toHaveCount(0);
});

test('on: the detail panel row opens the panel', async ({ page }) => {
  await setup(page, { allow_ocr: true });
  await cardByName(page, 'a.png').click();
  await page.getByRole('button', { name: LABEL }).click();
  await expect(dialog(page)).toBeVisible();
});

test.describe('phone', () => {
  test.use({ viewport: { width: 390, height: 844 } });
  test('on: the action sheet entry opens on the first (cold chunk) use', async ({ page }) => {
    await setup(page, { allow_ocr: true });
    const chunk = await holdChunk(page);
    await cardByName(page, 'a.png').click({ button: 'right' });
    await page.locator('.ff-action-sheet').getByRole('button', { name: LABEL }).click();
    await expect.poll(chunk.seen).toBe(1);
    chunk.release();
    await expect(dialog(page)).toBeVisible();
  });
});

test('while the chunk loads: the last file clicked wins', async ({ page }) => {
  await setup(page, { allow_ocr: true });
  const chunk = await holdChunk(page);
  await vm(page, "vm.openModule('ocr', vm.files[0]); vm.openModule('ocr', vm.files[1]);");
  chunk.release();
  await expect(dialog(page).locator('.ff-activity-state').first()).toHaveText('b.png');
});

test('while the chunk loads: leaving the disk cancels the opening', async ({ page }) => {
  await setup(page, { allow_ocr: true, disks: ['local', 's3'] });
  const chunk = await holdChunk(page);
  await vm(page, "vm.openModule('ocr', vm.files[0]); vm.switchDisk('s3');");
  chunk.release();
  await vm(page, "await vm.ensureFeature('mod-ocr');");
  await expect(dialog(page)).toBeHidden();
});

test('while the chunk loads: a dialog opened meanwhile is not covered', async ({ page }) => {
  await setup(page, { allow_ocr: true });
  const chunk = await holdChunk(page);
  await vm(page, "vm.openModule('ocr', vm.files[0]); vm.showNewFolder = true;");
  // The other dialog is on screen before the chunk arrives (x-show paints a frame later).
  await expect(page.locator('.ff-new-folder-modal[role="dialog"]').first()).toBeVisible();
  chunk.release();
  await vm(page, "await vm.ensureFeature('mod-ocr');");
  await expect(dialog(page)).toBeHidden();
});

test('while the chunk loads: a token that lost the claim opens nothing', async ({ page }) => {
  await setup(page, { allow_ocr: true });
  const chunk = await holdChunk(page);
  await vm(page, "vm.openModule('ocr', vm.files[0]);");
  await page.evaluate((t) => { window.Alpine.$data(document.querySelector('.ff-app')).token = t; }, mintTokenWithClaims({}));
  chunk.release();
  await vm(page, "await vm.ensureFeature('mod-ocr');");
  await expect(dialog(page)).toBeHidden();
});

test('closing and reopening the same file keeps the running extraction', async ({ page }) => {
  await setup(page, { allow_ocr: true });
  let release!: () => void;
  const gate = new Promise<void>((r) => { release = r; });
  let calls = 0;
  await page.route('**/api/fm/ocr', async (r) => { calls++; await gate; await r.fulfill(ok({ text: 'Late' })); });

  await vm(page, "await vm.openModule('ocr', vm.files[0]);");
  await dialog(page).getByRole('button', { name: 'Extract text' }).click();
  await expect.poll(() => calls).toBe(1);
  await page.keyboard.press('Escape');
  await expect(dialog(page)).toBeHidden();

  await vm(page, "await vm.openModule('ocr', vm.files[0]);");
  await expect(dialog(page)).toBeVisible();
  expect(await vm(page, 'return vm.ocrBusy;')).toBe(true);
  release();
  await expect(dialog(page).locator('textarea')).toHaveValue('Late');
  expect(calls).toBe(1);
});

test('leaving the disk closes an open panel', async ({ page }) => {
  await setup(page, { allow_ocr: true, disks: ['local', 's3'] });
  await vm(page, "await vm.openModule('ocr', vm.files[0]);");
  await expect(dialog(page)).toBeVisible();
  await vm(page, "vm.switchDisk('s3');");
  await expect(dialog(page)).toBeHidden();
});

test('a chunk that cannot be fetched toasts, and the next click retries', async ({ page }) => {
  await setup(page, { allow_ocr: true });
  await page.route('**/ui/mod-ocr.min.js*', (r) => r.fulfill({ status: 404, body: '' }));
  await vm(page, "await vm.openModule('ocr', vm.files[0]);");
  await expect(page.locator('.ff-toast', { hasText: 'Could not load' })).toBeVisible();
  await expect(dialog(page)).toHaveCount(0);
  await page.unroute('**/ui/mod-ocr.min.js*');
  await vm(page, "await vm.openModule('ocr', vm.files[0]);");
  await expect(dialog(page)).toBeVisible();
});

test('register(): accepts data naming a shipped chunk, refuses everything else', async ({ page }) => {
  await setup(page, { allow_ocr: true });
  const requested: string[] = [];
  page.on('request', (r) => requested.push(r.url()));
  const results = await page.evaluate(() => {
    const ui = (window as any).FluxFilesUI;
    const action = { id: 'x-act', label: 'common.info', perm: 'read' };
    const def = { id: 'x', module: 'ocr', claim: 'allow_ocr', chunk: 'mod-ocr', actions: [action] };
    const bad: [string, unknown][] = [
      ['nothing', undefined],
      ['url chunk', { ...def, chunk: 'https://evil.example/x.js' }],
      ['path chunk', { ...def, chunk: '../fm' }],
      ['unstamped chunk', { ...def, chunk: 'mod-nope' }],
      ['inherited name', { ...def, chunk: 'constructor' }],
      ['non-allow claim', { ...def, claim: 'pro_hints' }],
      ['taken module id', { ...def, id: 'ocr' }],
      ['built-in action id', { ...def, actions: [{ ...action, id: 'delete' }] }],
      ['registered action id', { ...def, actions: [{ ...action, id: 'ocr' }] }],
      ['one bad action of two', { ...def, actions: [action, { ...action, id: 'y', perm: 'admin' }] }],
      ['repeated action id', { ...def, actions: [action, action] }],
      ['no actions', { ...def, actions: [] }],
      ['bad extensions', { ...def, actions: [{ ...action, extensions: ['.png'] }] }],
      ['unknown target', { ...def, actions: [{ ...action, target: 'folder' }] }],
      ['extensions on folders', { ...def, actions: [{ ...action, target: 'dir', extensions: ['png'] }] }],
      ['empty perm list', { ...def, actions: [{ ...action, perm: [] }] }],
      ['one bad perm of two', { ...def, actions: [{ ...action, perm: ['read', 'audit'] }] }],
      ['hole in perms', { ...def, actions: [{ ...action, perm: Object.assign(new Array(2), { 1: 'read' }) }] }],
      ['non-boolean needsOtherDisk', { ...def, actions: [{ ...action, needsOtherDisk: 'yes' }] }],
      ['unknown field', { ...def, teaser: true }],
      ['unknown action field', { ...def, actions: [{ ...action, types: ['dir'] }] }],
      ['actions all holes', { ...def, actions: new Array(1) }],
      ['hole after a good action', { ...def, actions: Object.assign(new Array(2), { 0: action }) }],
      ['hole in extensions', { ...def, actions: [{ ...action, extensions: Object.assign(new Array(2), { 1: 'png' }) }] }],
      ['non-string icon', { ...def, actions: [{ ...action, icon: { toString() { throw new Error('icon'); } } }] }],
      ['throwing getter', { ...def, actions: [action, { id: 'y', perm: 'read', get label(): string { throw new Error('label'); } }] }],
    ];
    const accepted = bad.filter(([, d]) => ui.register(d) !== false).map(([n]) => n);
    const good = ui.register({ ...def, actions: [{ ...action, label: '<img src=x onerror="window.__pwned=1">', icon: '<script>window.__pwned=1</script>' }] });
    return { accepted, good, writable: Object.getOwnPropertyDescriptor(ui, 'register')!.writable };
  });
  expect(results).toEqual({ accepted: [], good: true, writable: false });
  expect(requested.filter((u) => u.endsWith('.js') || u.includes('.js?'))).toEqual([]);

  // Markup in a definition stays text; an unknown action goes after the built-in ones, before Delete.
  await rightClick(page, 'a.png');
  const labels = (await menu(page).locator('button:visible').allInnerTexts()).map((s) => s.trim());
  expect(labels.slice(-2)).toEqual(['<img src=x onerror="window.__pwned=1">', 'Delete']);
  await expect(menu(page).locator('img, script')).toHaveCount(0);
  expect(await page.evaluate(() => (window as any).__pwned)).toBeUndefined();
});

test('register(): a label the page does not carry is accepted with a warning', async ({ page }) => {
  const warnings: string[] = [];
  page.on('console', (m) => { if (m.type() === 'warning') warnings.push(m.text()); });
  await setup(page, { allow_ocr: true });
  // The built-in module labels are all boot strings.
  expect(warnings.filter((w) => w.includes('register()'))).toEqual([]);
  const results = await page.evaluate(() => {
    const ui = (window as any).FluxFilesUI;
    const def = (id: string, label: string) => ({ id, module: 'ocr', claim: 'allow_ocr', chunk: 'mod-ocr', actions: [{ id, label, perm: 'read' }] });
    return [ui.register(def('x-boot', 'trash.title')), ui.register(def('x-late', 'trash.restore'))];
  });
  expect(results).toEqual([true, true]);
  await expect.poll(() => warnings.filter((w) => w.includes('register()'))).toEqual([
    expect.stringContaining('"trash.restore" of action "x-late"'),
  ]);
});
