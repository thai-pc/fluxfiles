import { test, expect, type Page } from '@playwright/test';
import { mintTokenWithClaims, openManager, cardByName } from './helpers';

/**
 * The paid-module panels that are lazy chunks (AI vision, virus, backup: registered UI modules;
 * legal hold, retention: ensureFeature): first cold use from the context menu and the phone sheet,
 * a disk or user switch while the chunk loads, and the disk a panel is bound to. The listing and
 * the APIs are mocked.
 */
const json = (b: unknown, status = 200) => ({ status, contentType: 'application/json', body: JSON.stringify(b) });
const ok = (data: unknown) => json({ data, error: null });
const CLAIMS = {
  allow_ai_vision: true, allow_virus_scan: true, allow_backup: true, allow_legal_hold: true,
  perms: ['read', 'write', 'delete', 'audit'], disks: ['local', 's3'],
  retention_rules: [{ path: 'tmp', days: 30, action: 'delete' }],
};

const PANELS = [
  { chunk: 'mod-ai-vision', on: 'a.png', entry: 'AI Vision', dialog: 'AI Vision' },
  { chunk: 'mod-virus', on: 'a.png', entry: 'Scan for viruses', dialog: 'Virus scan' },
  { chunk: 'mod-backup', on: 'docs', entry: 'Back up folder', dialog: 'Back up folder' },
  { chunk: 'legal-hold', on: 'a.png', entry: 'Legal Hold', dialog: 'Legal Hold' },
];

async function setup(page: Page, claims: Record<string, unknown> = CLAIMS) {
  const chunks: string[] = [];
  page.on('request', (r) => { const m = /\/ui\/([a-z-]+)\.min\.js/.exec(r.url()); if (m) chunks.push(m[1]); });
  await page.route('**/api/fm/list*', (r) => r.fulfill(ok({
    items: [
      { key: 'docs', name: 'docs', type: 'dir' },
      { key: 'a.png', name: 'a.png', type: 'file', size: 5, modified: 1700000000, url: '/__files/a.png' },
    ],
    next_cursor: null, total: 2,
  })));
  await page.route('**/api/fm/virus/scan', (r) => r.fulfill(ok({ clean: true })));
  await openManager(page, mintTokenWithClaims(claims));
  await expect(cardByName(page, 'a.png')).toBeVisible();
  return chunks;
}

const vm = (page: Page, js: string) => page.evaluate(`(async () => { const vm = window.Alpine.$data(document.querySelector('.ff-app')); ${js} })()`);
const dialog = (page: Page, name: string) => page.getByRole('dialog', { name, exact: true });
const card = (page: Page, name: string) => (name === 'docs' ? page.locator('.file-card', { hasText: 'docs' }).first() : cardByName(page, name));

/** Hold one chunk's request until release(). */
async function holdChunk(page: Page, chunk: string) {
  let release!: () => void;
  const gate = new Promise<void>((r) => { release = r; });
  let seen = 0;
  await page.route(`**/ui/${chunk}.min.js*`, async (r) => { seen++; await gate; await r.continue(); });
  return { release, seen: () => seen };
}
async function fromMenu(page: Page, name: string, entry: string) {
  await card(page, name).click({ button: 'right' });
  await page.locator('.ff-context-menu').getByRole('button', { name: new RegExp(`^${entry}`, 'i') }).click();
  await expect(page.locator('.ff-context-menu')).toBeHidden();
}

for (const p of PANELS) {
  test(`${p.chunk}: not loaded at boot; the first use from the context menu loads it once`, async ({ page }) => {
    const chunks = await setup(page);
    expect(chunks).toEqual([]);
    const chunk = await holdChunk(page, p.chunk);
    await fromMenu(page, p.on, p.entry);
    await expect.poll(chunk.seen).toBe(1);
    chunk.release();
    await expect(dialog(page, p.dialog)).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(dialog(page, p.dialog)).toBeHidden();
    await fromMenu(page, p.on, p.entry);
    await expect(dialog(page, p.dialog)).toBeVisible();
    expect(chunks).toEqual([p.chunk]);
  });

  test(`${p.chunk}: leaving the disk while it loads cancels the opening; open again closes on a switch`, async ({ page }) => {
    await setup(page);
    const chunk = await holdChunk(page, p.chunk);
    await fromMenu(page, p.on, p.entry);
    await expect.poll(chunk.seen).toBe(1);
    await vm(page, "vm.switchDisk('s3');");
    chunk.release();
    await vm(page, `await vm.ensureFeature('${p.chunk}');`);
    await expect(dialog(page, p.dialog)).toBeHidden();

    await vm(page, "vm.switchDisk('local');");
    await fromMenu(page, p.on, p.entry);
    await expect(dialog(page, p.dialog)).toBeVisible();
    await vm(page, "vm.switchDisk('s3');");
    await expect(dialog(page, p.dialog)).toBeHidden();
  });

  test.describe(`${p.chunk} on a phone`, () => {
    test.use({ viewport: { width: 390, height: 844 } });
    test('the action sheet entry opens on the first (cold) use', async ({ page }) => {
      await setup(page);
      const chunk = await holdChunk(page, p.chunk);
      await card(page, p.on).click({ button: 'right' });
      await page.locator('.ff-action-sheet').getByRole('button', { name: new RegExp(`^${p.entry}`, 'i') }).click();
      await expect.poll(chunk.seen).toBe(1);
      chunk.release();
      await expect(dialog(page, p.dialog)).toBeVisible();
    });
  });
}

test('retention: loads on the first click in the Activity panel', async ({ page }) => {
  const chunks = await setup(page);
  await page.getByRole('button', { name: 'Activity' }).first().click();
  await page.getByRole('button', { name: 'Retention' }).click();
  await expect(dialog(page, 'Retention')).toBeVisible();
  expect(chunks).toEqual(['audit', 'retention']);
  await vm(page, "vm.switchDisk('s3');");
  await expect(dialog(page, 'Retention')).toBeHidden();
});

test('retention: closing the Activity panel while it loads opens nothing', async ({ page }) => {
  await setup(page);
  const chunk = await holdChunk(page, 'retention');
  await page.getByRole('button', { name: 'Activity' }).first().click();
  await page.getByRole('button', { name: 'Retention' }).click();
  await expect.poll(chunk.seen).toBe(1);
  await vm(page, 'vm.closeActivity();');
  chunk.release();
  await vm(page, "await vm.ensureFeature('retention');");
  await expect(dialog(page, 'Retention')).toBeHidden();
});

test('while a chunk loads: the last panel asked for wins, across kinds', async ({ page }) => {
  await setup(page);
  const chunk = await holdChunk(page, 'mod-ai-vision');
  await vm(page, "vm.openModule('ai-vision', vm.files[0]); vm.openLegalHold(vm.files[0]);");
  await expect(dialog(page, 'Legal Hold')).toBeVisible();
  chunk.release();
  await vm(page, "await vm.ensureFeature('mod-ai-vision');");
  await expect(dialog(page, 'AI Vision')).toBeHidden();
});

test('while a chunk loads: a user switch (same disk) opens nothing', async ({ page }) => {
  await setup(page);
  const chunk = await holdChunk(page, 'legal-hold');
  await vm(page, 'vm.openLegalHold(vm.files[0]);');
  await expect.poll(chunk.seen).toBe(1);
  await page.evaluate((token) => window.postMessage({ source: 'fluxfiles', v: 1, type: 'FM_CONFIG',
    payload: { token, disk: 'local', disks: ['local', 's3'], endpoint: location.origin } }, '*'),
    mintTokenWithClaims({ ...CLAIMS, sub: 'someone-else' }));
  await expect.poll(() => vm(page, "return vm._tokenPayload().sub;")).toBe('someone-else');
  chunk.release();
  await vm(page, "await vm.ensureFeature('legal-hold');");
  await expect(dialog(page, 'Legal Hold')).toBeHidden();
});

test('a panel sends to the disk it was opened on', async ({ page }) => {
  await setup(page);
  const bodies: Record<string, unknown>[] = [];
  await page.route('**/api/fm/backup', (r) => { bodies.push(r.request().postDataJSON()); return r.fulfill(ok({ copied: 1, skipped: 0, errors: 0, bytes: 1 })); });
  await fromMenu(page, 'docs', 'Back up folder');
  await expect(dialog(page, 'Back up folder')).toContainText('local');
  await dialog(page, 'Back up folder').getByRole('button', { name: 'Start backup' }).click();
  await expect.poll(() => bodies.length).toBe(1);
  expect(bodies[0]).toMatchObject({ from_disk: 'local', to_disk: 's3', path: 'docs' });
});

// The dialog of a panel paints a frame after it is asked for: closed and asked for again before
// that, it must not count as "another dialog opened meanwhile".
for (const p of PANELS) {
  test(`${p.chunk}: closed and reopened within a frame, it opens again`, async ({ page }) => {
    await setup(page);
    const open = p.chunk === 'legal-hold' ? 'vm.openLegalHold(item)' : `vm.openModule('${{ 'mod-ai-vision': 'ai-vision', 'mod-virus': 'virus-scan', 'mod-backup': 'backup' }[p.chunk]}', item)`;
    const close = { 'mod-ai-vision': 'closeAiVision', 'mod-virus': 'closeVirusScan', 'mod-backup': 'closeBackup', 'legal-hold': 'closeLegalHold' }[p.chunk];
    await vm(page, `const item = [...vm.folders, ...vm.files].find((f) => f.name === '${p.on}');
      for (let i = 0; i < 20; i++) { await ${open}; vm.${close}(); await ${open}; vm.${close}(); await new Promise((r) => setTimeout(r, i)); }
      await ${open}; vm.${close}(); await ${open};`);
    await expect(dialog(page, p.dialog)).toBeVisible();
  });
}
