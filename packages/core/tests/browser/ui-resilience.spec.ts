import { test, expect, Page } from '@playwright/test';
import { mintToken, mintTokenWithClaims, openManager } from './helpers';

// Review 2026-12-11, group A7: the UI's own request paths.
// - downloads (zip, audit export) go through apiRaw(): same 401 refresh as api();
// - a non-JSON answer (a proxy's HTML 502/504) gives a readable message with the
//   HTTP status, never the parser's "Unexpected token '<'";
// - a failed licence call never turns into locked "Pro" teasers;
// - the toast is announced to screen readers.

const EMPTY_ZIP = Buffer.from([0x50, 0x4b, 0x05, 0x06, ...new Array(18).fill(0)]);
const app = (page: Page, fn: string) => page.evaluate(fn);

test('zip download refreshes an expired token once and retries', async ({ page }) => {
  await openManager(page, mintToken());
  const bearers: string[] = [];
  await page.route('**/api/fm/zip', async (route) => {
    bearers.push(route.request().headers()['authorization'] || '');
    if (bearers.length === 1) {
      await route.fulfill({ status: 401, contentType: 'application/json', body: JSON.stringify({ error: 'Token expired', error_code: 'token_expired' }) });
      return;
    }
    await route.fulfill({ status: 200, contentType: 'application/zip', body: EMPTY_ZIP });
  });
  // The host would hand over a fresh token; stand in for that exchange.
  await app(page, `(() => { const c = Alpine.$data(document.querySelector('.ff-app'));
    c._handleTokenExpired = async () => { c.token = 'refreshed.token.value'; return true; }; })()`);
  const [download] = await Promise.all([
    page.waitForEvent('download'),
    app(page, `Alpine.$data(document.querySelector('.ff-app')).downloadZip(['docs'], 'bundle')`),
  ]);
  expect(download.suggestedFilename()).toBe('bundle.zip');
  expect(bearers).toHaveLength(2);
  expect(bearers[1]).toBe('Bearer refreshed.token.value');
});

test('a proxy HTML error page on a download shows the HTTP status, not a parser error', async ({ page }) => {
  await openManager(page, mintToken());
  await page.route('**/api/fm/zip', (route) =>
    route.fulfill({ status: 502, contentType: 'text/html', body: '<html><body>Bad Gateway</body></html>' }));
  await app(page, `Alpine.$data(document.querySelector('.ff-app')).downloadZip(['docs'], 'x')`);
  const toast = page.locator('.ff-toast');
  await expect(toast).toContainText('502');
  await expect(toast).not.toContainText('Unexpected token');
});

test('api(): a non-JSON answer becomes a readable error with code bad_response', async ({ page }) => {
  await openManager(page, mintToken());
  await page.route('**/api/fm/quota*', (route) =>
    route.fulfill({ status: 504, contentType: 'text/html', body: '<html>Gateway Timeout</html>' }));
  const err = await app(page, `Alpine.$data(document.querySelector('.ff-app')).api('GET', '/api/fm/quota?disk=local')
    .then(() => null, (e) => ({ message: e.message, code: e.code, status: e.status }))`) as any;
  expect(err).toMatchObject({ code: 'bad_response', status: 504 });
  expect(err.message).toContain('504');
  expect(err.message).not.toContain('Unexpected token');
});

test('a failed licence call never shows locked Pro teasers (unframed, pro_hints on)', async ({ page }) => {
  await page.route('**/api/fm/license', (route) =>
    route.fulfill({ status: 500, contentType: 'application/json', body: JSON.stringify({ error: 'Internal server error', error_code: 'server_error' }) }));
  await openManager(page, mintTokenWithClaims({ pro_hints: true, allow_share: false }));
  await expect.poll(() => app(page, `Alpine.$data(document.querySelector('.ff-app')).licenseInfo !== null`)).toBe(true);
  expect(await app(page, `Alpine.$data(document.querySelector('.ff-app')).shareGate`)).toBe('hidden');
});

test('…while a known unlicensed server still shows the locked teaser', async ({ page }) => {
  await page.route('**/api/fm/license', (route) =>
    route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: { edition: 'free', status: 'free', modules: [] } }) }));
  await openManager(page, mintTokenWithClaims({ pro_hints: true, allow_share: false }));
  await expect.poll(() => app(page, `Alpine.$data(document.querySelector('.ff-app')).shareGate`)).toBe('locked');
});

test('the toast is a polite live region', async ({ page }) => {
  await openManager(page, mintToken());
  const toast = page.locator('.ff-toast');
  await expect(toast).toHaveAttribute('aria-live', 'polite');
  await expect(toast).toHaveAttribute('role', 'status');
});
