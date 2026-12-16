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

// Without pretty permalinks every plugin URL is the query form (/?rest_route=/fluxfiles/v1/...).
// fm.js derives the base of its sibling assets from its own script URL, and used to drop the
// query, which left the site root as the base: the third-party notices link (and the vendored
// editor files) 404ed. Both forms are checked; the permalink structure is restored at the end.
//
// Only the asset routes are asserted: on Apache, plain permalinks leave WordPress without its
// .htaccess rewrite block, so the Authorization header never reaches PHP and the iframe's
// /api/fm calls answer 401 there. That is a separate, server-level matter.
test.describe('asset base under the permalink structures', () => {
  test.setTimeout(180_000); // each wp-env CLI call costs a few seconds
  let pageId = '';

  test.beforeAll(() => {
    pageId = wp('post', 'list', '--post_type=page', '--name=files', '--field=ID', '--format=ids').split(/\s+/)[0];
  });
  test.afterAll(() => {
    wp('rewrite', 'structure', '/%postname%/', '--hard');
    wp('rewrite', 'flush', '--hard');
  });

  for (const [label, structure, path, route] of [
    ['pretty', '/%postname%/', '/files/', '/wp-json/fluxfiles/v1/assets/THIRD-PARTY-NOTICES.txt'],
    ['plain', '', '/?page_id=', 'rest_route=/fluxfiles/v1/assets/THIRD-PARTY-NOTICES.txt'],
  ] as const) {
    test(`${label}: UI boots, About chunk loads and the notices link is served`, async ({ page }) => {
      wp('rewrite', 'structure', structure, '--hard');
      await page.setViewportSize({ width: 1280, height: 1100 });
      await loginAdmin(page);
      const failed: string[] = [];
      page.on('response', (r) => {
        const u = decodeURIComponent(r.url());
        if (u.includes('/fluxfiles/v1/assets') && r.status() >= 400) failed.push(`${r.status()} ${u}`);
      });
      await page.goto(`${BASE}${path}${structure === '' ? pageId : ''}`);
      const fm = page.frameLocator('iframe');
      await expect(fm.locator('.ff-app')).toBeVisible({ timeout: 25_000 });
      if (await fm.locator('.ff-hamburger').isVisible()) await fm.locator('.ff-hamburger').click();
      await fm.locator('.ff-about-link').click();
      await expect(fm.getByRole('dialog', { name: 'FluxFiles' })).toBeVisible({ timeout: 10_000 });
      const href = await fm.locator('a[href*="THIRD-PARTY-NOTICES"]').getAttribute('href');
      expect(decodeURIComponent(href!)).toContain(route);
      const res = await page.request.get(href!);
      expect(res.status()).toBe(200);
      expect(await res.text()).toContain('FluxFiles');
      expect(failed).toEqual([]);
    });
  }
});
