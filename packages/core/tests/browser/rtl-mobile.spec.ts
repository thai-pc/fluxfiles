import { test, expect } from '@playwright/test';
import { mintToken, uploadFile, imageFile, cardByName } from './helpers';

test('mobile selection bar stays on screen with long labels (de)', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 });
  await page.goto(`/public/index.html?token=${mintToken()}&disk=local&locale=de`);
  await uploadFile(page, imageFile('bar-width.png'));
  await cardByName(page, 'bar-width.png').click();
  const bar = page.locator('.ff-bottom-bar-actions');
  await expect(bar).toBeVisible();
  expect((await bar.boundingBox())!.x + (await bar.boundingBox())!.width).toBeLessThanOrEqual(390);
});

test('rtl: sizes keep their order and the status bar is translated', async ({ page }) => {
  await page.goto(`/public/index.html?token=${mintToken()}&disk=local&locale=ar`);
  await uploadFile(page, imageFile('rtl-size.png'));
  await cardByName(page, 'rtl-size.png').click();
  await expect(page.locator('.ff-status-bar .sel-count')).toHaveText('1 محدد');
  expect(await cardByName(page, 'rtl-size.png').innerText()).toMatch(/\u2066[\d.]+ (B|KB)\u2069/);
});
