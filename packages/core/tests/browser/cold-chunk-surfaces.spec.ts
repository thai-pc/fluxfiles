import { test, expect, type Page } from '@playwright/test';
import { mintTokenWithClaims, openManager, cardByName } from './helpers';

/**
 * Lazy features reached from a surface that goes away while the chunk loads: the desktop context menu
 * (x-if, closed by the same click), the phone action sheet (emptied when it closes) and the detail panel
 * rows (re-rendered when the selection changes). Only the context menu detaches the clicked element, so
 * only there is its `$root` gone by then; the other two are pinned as surfaces that must keep working.
 * All are REAL clicks on a cold chunk, never a direct vm call. The listing and the APIs are mocked.
 */
const json = (b: unknown) => ({ status: 200, contentType: 'application/json', body: JSON.stringify(b) });
const ok = (data: unknown) => json({ data, error: null });
const NAMES = ['notes.txt', 'report.docx', 'contract.pdf'];
const CLAIMS = {
  allow_versioning: true, allow_code_edit: true,
  office_url: 'http://127.0.0.1:1/__office?u={url}', esign_url: 'http://127.0.0.1:1/__esign',
};

async function setup(page: Page) {
  await page.route('**/api/fm/list*', (r) => r.fulfill(ok({
    items: NAMES.map((n) => ({ key: n, name: n, type: 'file', size: 5, modified: 1700000000, url: `/__files/${n}` })),
    next_cursor: null, total: NAMES.length, disk_driver: 'sftp',      // sftp: the chmod row shows
  })));
  await page.route('**/api/fm/versions?*', (r) => r.fulfill(ok({ versions: [{ id: 'v1', ts: 1700000000, size: 12 }] })));
  await page.route('**/api/fm/content*', (r) => r.fulfill(ok({ content: 'x', size: 1, modified: 1 })));
  await page.route('**/api/fm/chmod*', (r) => r.fulfill(ok({ mode: '0644' })));
  await openManager(page, mintTokenWithClaims(CLAIMS));
  await expect(cardByName(page, 'notes.txt')).toBeVisible();
}

// The chunk request is held until release(): the surface is certainly gone before the chunk arrives.
async function holdChunk(page: Page, chunk: string) {
  let release!: () => void;
  const gate = new Promise<void>((r) => { release = r; });
  let seen = 0;
  await page.route(`**/ui/${chunk}.min.js*`, async (r) => { seen++; await gate; await r.continue(); });
  return { release, seen: () => seen };
}
const noLoadError = (page: Page) => expect(page.locator('.ff-toast', { hasText: 'Could not load' })).toHaveCount(0);

test('desktop context menu > Version history opens on the first (cold chunk) use', async ({ page }) => {
  await setup(page);
  const chunk = await holdChunk(page, 'versions');
  await cardByName(page, 'notes.txt').click({ button: 'right' });
  await page.locator('.ff-context-menu').getByRole('button', { name: 'Version history' }).click();
  await expect(page.locator('.ff-context-menu')).toBeHidden();
  await expect.poll(chunk.seen).toBe(1);
  chunk.release();
  await expect(page.locator('.ff-versions-modal')).toBeVisible();
  await expect(page.locator('.ff-versions-modal .ff-activity-table tbody tr')).toHaveCount(1);
  await noLoadError(page);
});

test.describe('phone', () => {
  test.use({ viewport: { width: 390, height: 844 } });
  test('action sheet > Version history opens on the first (cold chunk) use', async ({ page }) => {
    await setup(page);
    const chunk = await holdChunk(page, 'versions');
    await cardByName(page, 'notes.txt').click({ button: 'right' });
    await page.locator('.ff-action-sheet').getByRole('button', { name: 'Version history' }).click();
    await expect(page.locator('.ff-action-sheet')).toBeHidden();
    await expect.poll(chunk.seen).toBe(1);
    chunk.release();
    await expect(page.locator('.ff-versions-modal')).toBeVisible();
    await expect(page.locator('.ff-versions-modal .ff-activity-table tbody tr')).toHaveCount(1);
    await noLoadError(page);
  });
});

for (const c of [
  { file: 'notes.txt', button: 'versions.title', chunk: 'versions', shows: '.ff-versions-modal' },
  { file: 'notes.txt', button: 'editor.title', chunk: 'editor', shows: '.ff-editor-modal' },
  { file: 'notes.txt', button: 'chmod.title', chunk: 'chmod', shows: '.ff-chmod-modal' },
  { file: 'report.docx', button: 'office.title', chunk: 'embeds', shows: '.ff-term-modal iframe[title="Office"]' },
  { file: 'contract.pdf', button: 'esign.title', chunk: 'embeds', shows: '.ff-term-modal iframe[title="E-signature"]' },
]) {
  test(`detail panel > ${c.button} opens although the panel closed while the cold ${c.chunk} chunk loaded`, async ({ page }) => {
    await setup(page);
    const chunk = await holdChunk(page, c.chunk);
    await cardByName(page, c.file).dblclick();
    const label = await page.evaluate((k) => (window as any).Alpine.$data(document.querySelector('.ff-app')).t(k), c.button);
    const button = page.locator('.detail-actions button', { hasText: label });
    await button.click();
    await expect.poll(chunk.seen).toBe(1);
    await page.evaluate(() => { const vm = (window as any).Alpine.$data(document.querySelector('.ff-app')); vm.detailFile = null; vm.selected = []; vm.diskDriver = ''; });
    await expect(button).toHaveCount(0);      // the clicked element is really gone
    chunk.release();
    await expect(page.locator(c.shows)).toBeVisible();
    await noLoadError(page);
  });
}
