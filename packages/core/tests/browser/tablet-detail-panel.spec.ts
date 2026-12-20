import { test, expect } from '@playwright/test';
import { mintTokenWithClaims, openManager } from './helpers';

// Tablet portrait (820px): sidebar + list + a 350px detail panel used to leave the list about
// 200px wide. The open panel now floats over the list's edge between 769px and 1100px.

test.use({ viewport: { width: 820, height: 1180 } });

test('tablet: opening the detail panel does not squeeze the file list', async ({ page }) => {
  await openManager(page, mintTokenWithClaims({ perms: ['read', 'write', 'delete'], prefix: '' }));
  const listBefore = (await page.locator('.ff-content').boundingBox())!.width;
  await page.evaluate(() => {
    const vm = (window as any).Alpine.$data(document.querySelector('.ff-app'));
    vm.detailFile = { name: 'a.txt', key: 'a.txt', path: 'a.txt', size: 1, is_dir: false, type: 'file', mime: 'text/plain', modified: 0 };
  });
  const detail = page.locator('.ff-detail.open');
  await expect(detail).toBeVisible();
  const listAfter = (await page.locator('.ff-content').boundingBox())!.width;
  expect(Math.abs(listAfter - listBefore)).toBeLessThan(2);
  expect(await detail.evaluate((el) => getComputedStyle(el).position)).toBe('fixed');
  const box = (await detail.boundingBox())!;
  expect(box.x + box.width).toBeLessThanOrEqual(820 + 1);
});

test.describe('desktop keeps the docked panel', () => {
  test.use({ viewport: { width: 1366, height: 800 } });
  test('1366px: the panel is a grid column', async ({ page }) => {
    await openManager(page, mintTokenWithClaims({ perms: ['read', 'write', 'delete'], prefix: '' }));
    await page.evaluate(() => {
      const vm = (window as any).Alpine.$data(document.querySelector('.ff-app'));
      vm.detailFile = { name: 'a.txt', key: 'a.txt', path: 'a.txt', size: 1, is_dir: false, type: 'file', mime: 'text/plain', modified: 0 };
    });
    expect(await page.locator('.ff-detail.open').evaluate((el) => getComputedStyle(el).position)).toBe('relative');
  });
});
