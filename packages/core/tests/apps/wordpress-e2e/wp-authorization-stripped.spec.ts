import { test, expect, type Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

const BASE = 'http://localhost:8888';
const HERE = dirname(fileURLToPath(import.meta.url));

function wp(...args: string[]): string {
  return execFileSync('npx', ['--yes', '@wordpress/env', 'run', 'cli', 'wp', ...args], { cwd: HERE, encoding: 'utf8' }).trim();
}

async function loginAdmin(page: Page) {
  for (let attempt = 0; attempt < 2; attempt++) {
    await page.goto(`${BASE}/wp-login.php`, { waitUntil: 'domcontentloaded' });
    if (await page.locator('#wpadminbar').count()) return;
    await page.fill('#user_login', 'admin');
    await page.fill('#user_pass', 'password');
    await Promise.all([page.waitForLoadState('domcontentloaded'), page.click('#wp-submit')]);
    await page.goto(`${BASE}/wp-admin/`, { waitUntil: 'domcontentloaded' });
    if (await page.locator('#wpadminbar').count()) return;
  }
  throw new Error('WordPress admin login failed');
}

// Plain permalinks on Apache + CGI/FastCGI: WordPress writes no .htaccess rewrite block, so the
// `Authorization` header never reaches PHP and every proxied /api/fm call used to answer 401. The
// header is stripped here in the browser (same effect as the host dropping it), under both
// permalink structures. The UI's X-FluxFiles-Authorization twin must carry the session; with the
// twin stripped as well (control) the same calls must still be refused.
test.describe('Authorization stripped before PHP', () => {
  test.setTimeout(180_000); // each wp-env CLI call costs a few seconds
  let pageId = '';

  test.beforeAll(() => {
    pageId = wp('post', 'list', '--post_type=page', '--name=files', '--field=ID', '--format=ids').split(/\s+/)[0];
  });
  test.afterAll(() => {
    wp('rewrite', 'structure', '/%postname%/', '--hard');
    wp('rewrite', 'flush', '--hard');
  });

  for (const [label, structure, path] of [
    ['pretty', '/%postname%/', '/files/'],
    ['plain', '', '/?page_id='],
  ] as const) {
    for (const stripTwin of [false, true]) {
      test(`${label}: ${stripTwin ? 'twin stripped too -> refused' : 'twin carries the session'}`, async ({ page }) => {
        wp('rewrite', 'structure', structure, '--hard');
        await page.setViewportSize({ width: 1280, height: 1100 });
        await loginAdmin(page);
        await page.route(/fluxfiles\/v1\/api\/fm\//, async (route) => {
          const h = { ...route.request().headers() };
          delete h['authorization'];
          if (stripTwin) delete h['x-fluxfiles-authorization'];
          await route.continue({ headers: h });
        });
        const statuses: number[] = [];
        page.on('response', (r) => {
          if (/fluxfiles\/v1\/api\/fm\/list/.test(decodeURIComponent(r.url()))) statuses.push(r.status());
        });
        await page.goto(`${BASE}${path}${structure === '' ? pageId : ''}`);
        const fm = page.frameLocator('iframe');
        if (stripTwin) {
          await expect.poll(() => statuses.length, { timeout: 25_000 }).toBeGreaterThan(0);
          expect(statuses.every((s) => s === 401)).toBe(true);
        } else {
          await expect(fm.locator('.ff-app')).toBeVisible({ timeout: 25_000 });
          await expect.poll(() => statuses.length, { timeout: 25_000 }).toBeGreaterThan(0);
          expect(statuses).toEqual(statuses.map(() => 200));
        }
      });
    }
  }
});
