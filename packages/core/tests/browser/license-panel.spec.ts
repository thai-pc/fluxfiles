import { test, expect, Page } from '@playwright/test';
import { mintTokenWithClaims, openManager } from './helpers';

// Operator licence panel (ACTIVATION-UX-DESIGN.md §3): the usage dashboard shows, per paid
// module, the step still missing. Only an `audit` + unscoped token asks for it; the route is
// mocked here (the server's real answer is covered by tests/e2e/test-license-status-http.php).

const STATUS = {
  edition: 'pro', status: 'active', source: 'activated', sodium: true, modules_location: 'data_dir',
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
