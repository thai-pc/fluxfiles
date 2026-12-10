import { test, expect } from '@playwright/test';
import { mintToken, cardByName } from './helpers';

// A batch larger than the per-minute write limit: the refused upload is waited out
// (Retry-After) and repeated, with a countdown, into the folder the batch started in.
test('upload waits out a 429 and finishes the batch in its folder', async ({ page }) => {
  const paths: string[] = [];
  await page.route('**/api/fm/upload', async (route) => {
    paths.push(/name="path"\r\n\r\n(.*)\r\n/.exec(route.request().postData() ?? '')?.[1] ?? '?');
    if (paths.length === 2) {
      await route.fulfill({
        status: 429,
        headers: { 'Retry-After': '3' },
        contentType: 'application/json',
        body: JSON.stringify({ data: null, error: 'Too many requests', error_code: 'rate_limited' }),
      });
      return;
    }
    await route.continue();
  });

  await page.goto(`/public/index.html?token=${mintToken()}&disk=local`);
  await expect(page.locator('.ff-dropzone')).toBeVisible();

  const stamp = Date.now();
  const names = [1, 2, 3].map((i) => `rate-${stamp}-${i}.txt`);
  await page.locator('input[type="file"]').first().setInputFiles(
    names.map((name) => ({ name, mimeType: 'text/plain', buffer: Buffer.from(name) })),
  );

  await expect(page.locator('.ff-upload-label')).toContainText('resuming in');
  // Browsing elsewhere during the wait must not move the rest of the batch.
  await page.evaluate(() => {
    (window as any).Alpine.$data(document.querySelector('.ff-app')).currentPath = 'elsewhere';
  });
  await expect.poll(() => paths.length, { timeout: 15_000 }).toBe(4);
  expect(paths).toEqual(['', '', '', '']);

  await page.evaluate(() => {
    const app = (window as any).Alpine.$data(document.querySelector('.ff-app'));
    app.currentPath = '';
    return app.loadFiles();
  });
  for (const name of names) await expect(cardByName(page, name)).toBeVisible();
});
