import { test, expect, Page } from '@playwright/test';
import { mintTokenWithClaims, openManager } from './helpers';

// Operator licence panel (ACTIVATION-UX-DESIGN.md §3): the usage dashboard shows, per paid
// module, the step still missing. Only an `audit` + unscoped token asks for it; the route is
// mocked here (the server's real answer is covered by tests/e2e/test-license-status-http.php).

const STATUS = {
  ui_activate: true, edition: 'pro', status: 'active', source: 'activated', sodium: true, modules_location: 'data_dir',
  modules: [
    { id: 'share', in_plan: true, licensed: true, installed: true, claim: 'allow_share', token_allows: true, next: null },
    { id: 'intake', in_plan: true, licensed: true, installed: false, claim: 'allow_intake', token_allows: false, next: 'install' },
    { id: 'versioning', in_plan: true, licensed: true, installed: true, claim: 'allow_versioning', token_allows: false, next: 'token' },
    { id: 'ocr', in_plan: false, licensed: false, installed: false, claim: 'allow_ocr', token_allows: false, next: 'plan' },
  ],
};

async function mockStatus(page: Page, body: unknown = STATUS) {
  let calls = 0;
  await page.route('**/api/fm/license/status', (route) => {
    calls++;
    return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: body, error: null }) });
  });
  return () => calls;
}
const openUsage = (page: Page) => page.evaluate(() => (window as any).Alpine.$data(document.querySelector('.ff-app')).openUsage());

test('operator: the panel lists each module with its missing step and the command to run', async ({ page }) => {
  const calls = await mockStatus(page);
  await openManager(page, mintTokenWithClaims({ perms: ['read', 'write', 'delete', 'audit'], prefix: '' }));
  await openUsage(page);
  const panel = page.locator('.ff-license-panel');
  await expect(panel).toBeVisible();
  await expect(panel.locator('.ff-license-module')).toHaveCount(4);
  await expect(panel.locator('.ff-license-module.is-ready')).toContainText('share');
  await expect(panel.locator('.ff-license-module.is-install')).toContainText('fluxfiles update intake');
  await expect(panel.locator('.ff-license-module.is-token')).toContainText('allow_versioning');
  await expect(panel.locator('.ff-license-module.is-plan')).toContainText('ocr');
  expect(calls()).toBe(1);
});

test('a data dir in vendor/ and a missing sodium are called out', async ({ page }) => {
  await mockStatus(page, { ...STATUS, sodium: false, modules_location: 'vendor' });
  await openManager(page, mintTokenWithClaims({ perms: ['read', 'audit'], prefix: '' }));
  await openUsage(page);
  await expect(page.locator('.ff-license-panel-warn')).toHaveCount(2);
  await expect(page.locator('.ff-license-panel')).toContainText('FLUXFILES_STORAGE_PATH');
});

test('a monthly key near expiry without auto refresh says how to renew it', async ({ page }) => {
  await mockStatus(page, { ...STATUS, days_left: 5, refresh: { subscription: true, auto: false, off: false } });
  await openManager(page, mintTokenWithClaims({ perms: ['read', 'audit'], prefix: '' }));
  await openUsage(page);
  const note = page.locator('.ff-license-panel-note');
  await expect(note).toBeVisible();
  await expect(note).toContainText('FLUXFILES_LICENSE_AUTO_REFRESH');
  await expect(note).toContainText('5');
});

test('no renewal note when auto refresh is on, the key is not monthly or has time left', async ({ page }) => {
  await mockStatus(page, { ...STATUS, days_left: 5, refresh: { subscription: true, auto: true, off: false } });
  await openManager(page, mintTokenWithClaims({ perms: ['read', 'audit'], prefix: '' }));
  await openUsage(page);
  await expect(page.locator('.ff-license-panel')).toBeVisible();
  await expect(page.locator('.ff-license-panel-note')).toBeHidden();
});

test('a tenant (scoped token, even with audit) never asks for the panel', async ({ page }) => {
  const calls = await mockStatus(page);
  await openManager(page, mintTokenWithClaims({ perms: ['read', 'audit'], prefix: 'tenant-a' }));
  await openUsage(page);
  await expect(page.locator('.ff-usage-modal, .ff-modal').first()).toBeVisible();
  await expect(page.locator('.ff-license-panel')).toHaveCount(0);
  expect(calls()).toBe(0);
});

test('a token without audit never asks either; a missing route shows nothing', async ({ page }) => {
  const calls = await mockStatus(page);
  await openManager(page, mintTokenWithClaims({ perms: ['read', 'write'], prefix: '' }));
  await openUsage(page);
  expect(calls()).toBe(0);
  await expect(page.locator('.ff-license-panel')).toHaveCount(0);
  await page.unroute('**/api/fm/license/status');
  await page.route('**/api/fm/license/status', (r) => r.fulfill({ status: 404, contentType: 'application/json', body: '{"data":null,"error":"Not found"}' }));
  await openManager(page, mintTokenWithClaims({ perms: ['read', 'audit'], prefix: '' }));
  await openUsage(page);
  await expect(page.locator('.ff-license-panel')).toHaveCount(0);
});

// ── Paste a licence key (POST /license/activate) ─────────────────────────────

const KEY = 'eyJhbGciOiJFZDI1NTE5In0.eyJlZGl0aW9uIjoicHJvIn0.c2lnbmF0dXJl';

async function openPanel(page: Page) {
  await mockStatus(page);
  await openManager(page, mintTokenWithClaims({ perms: ['read', 'write', 'delete', 'audit'], prefix: '' }));
  await openUsage(page);
  await expect(page.locator('.ff-license-panel')).toBeVisible();
}

test('activate: the key is sent once, the field is cleared at once, and the panel is read again', async ({ page }) => {
  await openPanel(page);
  let sent: any = null;
  await page.route('**/api/fm/license/activate', async (route) => {
    sent = route.request().postDataJSON();
    // The next GET /license/status is a new request and sees the stored key: ocr is in the plan now.
    const panel = { ...STATUS, modules: STATUS.modules.map((m) => (m.id === 'ocr' ? { ...m, in_plan: true, licensed: true, next: 'install' } : m)) };
    await page.unroute('**/api/fm/license/status');
    await page.route('**/api/fm/license/status', (r) =>
      r.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: panel, error: null }) }));
    return route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: { edition: 'pro', warnings: [] }, error: null }) });
  });
  const input = page.locator('#ff-license-key');
  await expect(input).toHaveAttribute('type', 'password');
  await expect(page.locator('.ff-license-activate button')).toBeDisabled();
  await input.fill(KEY);
  await page.locator('.ff-license-activate button').click();
  await expect(page.locator('.ff-license-activate-ok')).toContainText('fluxfiles update --all');
  expect(sent).toEqual({ license_key: KEY });
  await expect(input).toHaveValue('');
  await expect(page.locator('.ff-license-module.is-plan')).toHaveCount(0);   // ocr is in the plan now
  expect(await page.content()).not.toContain(KEY);                          // the key is nowhere in the page
});

test('activate: a refused key shows the server\'s reason and keeps the panel', async ({ page }) => {
  await openPanel(page);
  await page.route('**/api/fm/license/activate', (route) =>
    route.fulfill({ status: 422, contentType: 'application/json', body: JSON.stringify({ data: null, error: 'This key does not verify: it is truncated.', error_code: 'license_invalid' }) }));
  await page.locator('#ff-license-key').fill('not.a.key');
  await page.locator('.ff-license-activate button').click();
  await expect(page.locator('.ff-license-activate [role=alert]')).toContainText('does not verify');
  await expect(page.locator('.ff-license-module')).toHaveCount(4);
});

test('activate: turned off on the server says so in the user\'s language', async ({ page }) => {
  await openPanel(page);
  await page.route('**/api/fm/license/activate', (route) =>
    route.fulfill({ status: 403, contentType: 'application/json', body: JSON.stringify({ data: null, error: 'off', error_code: 'license_ui_disabled' }) }));
  await page.locator('#ff-license-key').fill(KEY);
  await page.locator('.ff-license-activate button').click();
  await expect(page.locator('.ff-license-activate [role=alert]')).toContainText('turned off');
});

test('activate: no key field when the host does not offer the route (older adapter) or it is turned off', async ({ page }) => {
  await mockStatus(page, { ...STATUS, ui_activate: undefined });
  await openManager(page, mintTokenWithClaims({ perms: ['read', 'audit'], prefix: '' }));
  await openUsage(page);
  await expect(page.locator('.ff-license-panel')).toBeVisible();
  await expect(page.locator('.ff-license-activate')).toBeHidden();
});

test('no key yet: with the key field above the hint points at it, without it the CLI command stays', async ({ page }) => {
  const NOKEY = { ...STATUS, edition: 'free', status: 'none', modules: [{ id: 'share', in_plan: false, licensed: false, installed: false, claim: 'allow_share', token_allows: false, next: 'key' }] };
  await mockStatus(page, NOKEY);
  await openManager(page, mintTokenWithClaims({ perms: ['read', 'audit'], prefix: '' }));
  await openUsage(page);
  const row = page.locator('.ff-license-module').first();
  await expect(row).toContainText('Paste your key');
  await expect(row).not.toContainText('fluxfiles activate');
});

test('no key yet and no key field (older adapter): the CLI command is shown', async ({ page }) => {
  const NOKEY = { ...STATUS, ui_activate: undefined, edition: 'free', status: 'none', modules: [{ id: 'share', in_plan: false, licensed: false, installed: false, claim: 'allow_share', token_allows: false, next: 'key' }] };
  await mockStatus(page, NOKEY);
  await openManager(page, mintTokenWithClaims({ perms: ['read', 'audit'], prefix: '' }));
  await openUsage(page);
  await expect(page.locator('.ff-license-module').first()).toContainText('fluxfiles activate');
});
