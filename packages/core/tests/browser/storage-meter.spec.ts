import { test, expect } from '@playwright/test';
import { mintTokenWithClaims, openManager } from './helpers';

/**
 * The sidebar storage meter must show the exact usage under 1 MB. The server rounds
 * used_mb (0 for a few small files), so the UI reads used_bytes; it used to print
 * "0 B used" on every fresh install.
 */
test('storage meter: shows usage below 1 MB from used_bytes, not the rounded used_mb', async ({ page }) => {
  await page.route('**/api/fm/quota*', (r) =>
    r.fulfill({
      contentType: 'application/json',
      body: JSON.stringify({ data: { used_bytes: 2199, used_mb: 0, max_mb: null, max_bytes: null, supported: true }, error: null }),
    }),
  );
  await openManager(page, mintTokenWithClaims({ prefix: `meter-${Date.now()}` }));
  const meter = page.locator('.ff-storage-meter');
  await expect(meter).toBeVisible();
  await expect(meter).not.toContainText('0 B used');
  await expect(meter).toContainText(/2(\.1)? KB used/);
});

test('storage meter: with a quota, shows the exact usage over the limit, not "0 / 20 MB"', async ({ page }) => {
  await page.route('**/api/fm/quota*', (r) =>
    r.fulfill({
      contentType: 'application/json',
      body: JSON.stringify({ data: { used_bytes: 219_000, used_mb: 0.21, max_mb: 20, max_bytes: 20 * 1024 * 1024, supported: true }, error: null }),
    }),
  );
  await openManager(page, mintTokenWithClaims({ prefix: `meter-q-${Date.now()}` }));
  const meter = page.locator('.ff-storage-meter');
  await expect(meter).toBeVisible();
  await expect(meter).not.toContainText('0 / 20 MB');
  await expect(meter).toContainText(/21\d(\.\d)? KB \/ 20 MB/);
});
