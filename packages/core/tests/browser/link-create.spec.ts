import { test, expect, type Page } from '@playwright/test';
import { mintTokenWithClaims, openManager, cardByName } from './helpers';

/**
 * The create dialog of a share link / upload portal is the lazy chunk "link-create": first cold
 * use, a switch while it loads, the disk it is bound to, and what happens to the one-time
 * secrets (the password, the link) on a disk or user switch. The listing and the APIs are mocked.
 */
const json = (b: unknown) => ({ status: 200, contentType: 'application/json', body: JSON.stringify(b) });
const ok = (data: unknown) => json({ data, error: null });
const CLAIMS = { allow_share: true, allow_intake: true, disks: ['local', 's3'] };
const SECRET = 'SECRET-LINK-TOKEN';

const KINDS = [
  { on: 'a.png', row: 'Share link', submit: 'Create share link', api: 'share' },
  { on: 'docs', row: 'Upload portal', submit: 'Create upload portal', api: 'intake' },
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
  const bodies: Record<string, unknown>[] = [];
  for (const api of ['share', 'intake']) {
    await page.route(`**/api/fm/${api}`, (r) => {
      bodies.push(r.request().postDataJSON());
      return r.fulfill(ok({ jti: 'j1', expires: 2000000000, url: `https://files.example/x?token=${SECRET}`, has_password: true }));
    });
  }
  await openManager(page, mintTokenWithClaims(claims));
  await expect(cardByName(page, 'a.png')).toBeVisible();
  return { chunks, bodies };
}

const vm = (page: Page, js: string) => page.evaluate(`(async () => { const vm = window.Alpine.$data(document.querySelector('.ff-app')); ${js} })()`);
const modal = (page: Page) => page.locator('[data-ff-host="link-create"] [role="dialog"]');
const card = (page: Page, name: string) => (name === 'docs' ? page.locator('.file-card', { hasText: 'docs' }).first() : cardByName(page, name));
const row = (page: Page, name: string) => page.getByRole('button', { name, exact: true });
const linkField = (page: Page) => page.locator('[x-ref="linkUrl"]');

async function holdChunk(page: Page) {
  let release!: () => void;
  const gate = new Promise<void>((r) => { release = r; });
  let seen = 0;
  await page.route('**/ui/link-create.min.js*', async (r) => { seen++; await gate; await r.continue(); });
  return { release, seen: () => seen };
}

/** Another user on the same server and disk, pushed by the host. */
async function switchUser(page: Page) {
  const token = mintTokenWithClaims({ ...CLAIMS, sub: 'someone-else' });
  await page.evaluate((t) => window.postMessage({ source: 'fluxfiles', v: 1, type: 'FM_CONFIG',
    payload: { token: t, disk: 'local', disks: ['local', 's3'], endpoint: location.origin } }, '*'), token);
  await expect.poll(() => vm(page, 'return vm._tokenPayload().sub;')).toBe('someone-else');
}

/** The host pushes a fresh token outside a 401 (scheduled refresh, or another user signing in). */
async function pushToken(page: Page, claims: Record<string, unknown>) {
  const token = mintTokenWithClaims({ ...CLAIMS, ...claims });
  await page.evaluate((t) => window.postMessage({ source: 'fluxfiles', v: 1, type: 'FM_TOKEN_UPDATED', payload: { token: t } }, '*'), token);
  await expect.poll(() => vm(page, 'return vm.token;')).toBe(token);
}

/** Every value the page holds in a field: the link is a property, so page.content() never shows it. */
const fieldValues = (page: Page) => page.locator('input, textarea').evaluateAll((els) => els.map((e) => (e as HTMLInputElement).value).join('\n'));

/** The host posts its config; posting the same one again changes nothing. */
async function hostConfig(page: Page) {
  await page.evaluate(() => {
    const w = window as any;
    w.__token ??= w.Alpine.$data(document.querySelector('.ff-app')).token;
    w.postMessage({ source: 'fluxfiles', v: 1, type: 'FM_CONFIG',
      payload: { token: w.__token, disk: 'local', disks: ['local', 's3'], endpoint: location.origin } }, '*');
  });
  await page.waitForTimeout(300);
}

for (const k of KINDS) {
  for (const phone of [false, true]) {
    test.describe(`${k.api}${phone ? ' on a phone' : ''}`, () => {
      if (phone) test.use({ viewport: { width: 390, height: 844 } });

      test('not loaded at boot; the first use loads it once and submits', async ({ page }) => {
        const { chunks, bodies } = await setup(page);
        await card(page, k.on).click();
        expect(chunks).toEqual([]);
        const chunk = await holdChunk(page);
        await row(page, k.row).click();
        await expect.poll(chunk.seen).toBe(1);
        chunk.release();
        await expect(modal(page)).toBeVisible();
        await page.keyboard.press('Escape');
        await expect(modal(page)).toBeHidden();
        await row(page, k.row).click();
        await expect(modal(page).locator('select')).toHaveValue('604800');
        await modal(page).getByRole('button', { name: k.submit }).click();
        await expect(linkField(page)).toHaveValue(new RegExp(SECRET));
        expect(bodies).toEqual([{ disk: 'local', path: k.on, ttl: 604800 }]);
        expect(chunks).toEqual(['link-create']);
      });
    });
  }
}

test('cold: the notify recipients of the token are all checked, so no notify block is sent', async ({ page }) => {
  const { bodies } = await setup(page, { ...CLAIMS, notify_to: ['a@example.com', 'b@example.com'] });
  await card(page, 'a.png').click();
  await row(page, 'Share link').click();
  await expect(page.getByTestId('notify-on')).toBeChecked();
  await expect(page.getByTestId('notify-rcpt')).toHaveCount(2);
  for (const box of await page.getByTestId('notify-rcpt').all()) await expect(box).toBeChecked();
  await modal(page).getByRole('button', { name: 'Create share link' }).click();
  await expect.poll(() => bodies.length).toBe(1);
  expect(bodies[0]).not.toHaveProperty('notify');
});

for (const [what, leave] of [
  ['a disk switch', (page: Page) => vm(page, "vm.switchDisk('s3');")],
  ['a user switch', switchUser],
  ['a token update for another user', (page: Page) => pushToken(page, { sub: 'someone-else' })],
] as const) {
  test(`while the chunk loads, ${what} opens nothing`, async ({ page }) => {
    await setup(page);
    await card(page, 'a.png').click();
    const chunk = await holdChunk(page);
    await row(page, 'Share link').click();
    await expect.poll(chunk.seen).toBe(1);
    await leave(page);
    chunk.release();
    await vm(page, "await vm.ensureFeature('link-create');");
    await expect(modal(page)).toBeHidden();
  });

  test(`${what} closes the form and forgets the typed password`, async ({ page }) => {
    await setup(page);
    await card(page, 'a.png').click();
    await row(page, 'Share link').click();
    await modal(page).locator('input[type="password"]').fill('hunter2');
    await leave(page);
    await expect(modal(page)).toBeHidden();
    expect(await vm(page, 'return [vm.linkModal, vm.linkForm.password];')).toEqual([null, '']);
  });
}

test('a disk switch keeps a new link on screen; a user switch drops it without asking', async ({ page }) => {
  await setup(page);
  page.on('dialog', (d) => { throw new Error(`unexpected confirm: ${d.message()}`); });
  await card(page, 'a.png').click();
  await row(page, 'Share link').click();
  await modal(page).locator('input[type="password"]').fill('hunter2');
  await modal(page).getByRole('button', { name: 'Create share link' }).click();
  await expect(linkField(page)).toHaveValue(new RegExp(SECRET));
  expect(await vm(page, 'return vm.linkForm.password;')).toBe('');   // sent, so no longer kept
  expect(await fieldValues(page)).toContain(SECRET);
  await vm(page, "vm.switchDisk('s3');");
  await expect(linkField(page)).toBeVisible();

  await switchUser(page);
  await expect(modal(page)).toBeHidden();
  expect(await vm(page, 'return [vm.linkModal, vm.linkResult, vm.linkTarget, vm.linkForm.password];')).toEqual([null, null, null, '']);
  expect(await fieldValues(page)).not.toContain(SECRET);
});

test('a host re-sending its config neither cancels a loading dialog nor resets an open one', async ({ page }) => {
  await setup(page);
  await hostConfig(page);
  await card(page, 'a.png').click();
  const chunk = await holdChunk(page);
  await row(page, 'Share link').click();
  await expect.poll(chunk.seen).toBe(1);
  await hostConfig(page);
  chunk.release();
  await expect(modal(page)).toBeVisible();
  await modal(page).locator('input[type="password"]').fill('hunter2');
  await hostConfig(page);
  await expect(modal(page).locator('input[type="password"]')).toHaveValue('hunter2');
});

test('the link is created on the disk the dialog was opened on', async ({ page }) => {
  const { bodies } = await setup(page);
  await card(page, 'a.png').click();
  await row(page, 'Share link').click();
  await expect(modal(page)).toBeVisible();
  await vm(page, "vm.currentDisk = 's3';");
  await modal(page).getByRole('button', { name: 'Create share link' }).click();
  await expect.poll(() => bodies.length).toBe(1);
  expect(bodies[0]).toMatchObject({ disk: 'local', path: 'a.png' });
});

test('a dialog opened while the chunk loads wins: no dialog over dialog', async ({ page }) => {
  await setup(page);
  await card(page, 'a.png').click();
  const chunk = await holdChunk(page);
  await row(page, 'Share link').click();
  await expect.poll(chunk.seen).toBe(1);
  await vm(page, 'vm.openRename(vm.files[0]);');
  chunk.release();
  await vm(page, "await vm.ensureFeature('link-create');");
  await expect(modal(page)).toBeHidden();
});

test('closed and reopened within a frame, it opens again', async ({ page }) => {
  await setup(page);
  await card(page, 'a.png').click();
  await vm(page, `for (let i = 0; i < 20; i++) { await vm.openLinkModal('share'); vm.closeLinkModal(); await vm.openLinkModal('share'); vm.closeLinkModal(); await new Promise((r) => setTimeout(r, i)); }
    await vm.openLinkModal('share'); vm.closeLinkModal(); await vm.openLinkModal('share');`);
  await expect(modal(page)).toBeVisible();
});

test('a chunk that fails to load toasts, and the next click loads it', async ({ page }) => {
  await setup(page);
  let fail = true;
  await page.route('**/ui/link-create.min.js*', (r) => (fail ? r.abort() : r.continue()));
  await card(page, 'a.png').click();
  await row(page, 'Share link').click();
  await expect(page.locator('.ff-toast')).toContainText('Could not load this part of the interface');
  await expect(modal(page)).toBeHidden();
  fail = false;
  await row(page, 'Share link').click();
  await expect(modal(page)).toBeVisible();
});

test('legal hold names what the panel is about', async ({ page }) => {
  await setup(page, { perms: ['read', 'audit'], allow_legal_hold: true });
  await vm(page, "await vm.openLegalHold({ key: 'deep/in/contract.pdf', name: 'contract.pdf', type: 'file' });");
  const dlg = page.getByRole('dialog', { name: 'Legal Hold' });
  await expect(dlg).toContainText('contract.pdf');
  await expect(dlg.getByTitle('deep/in/contract.pdf')).toBeVisible();
});

test('nothing typed in a closed dialog stays in its form', async ({ page }) => {
  await setup(page, { ...CLAIMS, notify_recipient_domains: ['example.com'] });
  await card(page, 'docs').click();
  await row(page, 'Upload portal').click();
  await modal(page).getByTestId('req-toggle').click();
  await modal(page).getByTestId('req-email').fill('client@example.com');
  await modal(page).getByTestId('req-message').fill('for your eyes only');
  await modal(page).locator('input[type="password"]').fill('hunter2');
  await page.keyboard.press('Escape');
  await expect(modal(page)).toBeHidden();
  expect(await vm(page, 'return [vm.linkForm.reqEmail, vm.linkForm.reqMessage, vm.linkForm.password, vm.linkForm.reqOpen];')).toEqual(['', '', '', false]);
});

test('another file selected while the chunk loads: no dialog for the first one', async ({ page }) => {
  await setup(page);
  await card(page, 'a.png').click();
  const chunk = await holdChunk(page);
  await row(page, 'Share link').click();
  await expect.poll(chunk.seen).toBe(1);
  await card(page, 'docs').click();
  chunk.release();
  await vm(page, "await vm.ensureFeature('link-create');");
  await expect(modal(page)).toBeHidden();
});

test('a token refresh for the same user neither cancels nor resets the dialog', async ({ page }) => {
  await setup(page);
  await card(page, 'a.png').click();
  const chunk = await holdChunk(page);
  await row(page, 'Share link').click();
  await expect.poll(chunk.seen).toBe(1);
  await pushToken(page, { jti: 'second' });
  chunk.release();
  await expect(modal(page)).toBeVisible();
  await modal(page).locator('input[type="password"]').fill('hunter2');
  await pushToken(page, { jti: 'third' });
  await expect(modal(page).locator('input[type="password"]')).toHaveValue('hunter2');
});
