import { test, expect } from '@playwright/test';
import { mkdirSync, writeFileSync } from 'node:fs';
import { join, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';
import { mintToken, cardByName, openManager } from './helpers';

// Selecting one card in a big folder must touch only that card (and the one that
// loses the selection): every card used to depend on the whole `selected` array, so a
// click re-evaluated, and could rewrite, the class of every rendered card.

const uploadsDir = join(dirname(fileURLToPath(import.meta.url)), '..', '..', 'storage', 'uploads');

function seedFolder(count: number): string {
  const folder = `selrender-${Date.now()}-${Math.floor(Math.random() * 1e6)}`;
  mkdirSync(join(uploadsDir, folder), { recursive: true });
  for (let i = 0; i < count; i++) {
    writeFileSync(join(uploadsDir, folder, `f${String(i).padStart(4, '0')}.txt`), 'x');
  }
  return folder;
}

test('selecting one card in a 1k folder mutates at most 2 class attributes', async ({ page }) => {
  const folder = seedFolder(1000);
  await openManager(page, mintToken());
  await cardByName(page, folder).dblclick();
  const cards = page.locator('.file-grid:not(.ff-more-skeleton) .file-card');
  await expect(cards.first()).toBeVisible({ timeout: 15_000 });
  await expect(cards).toHaveCount(200,{ timeout: 30_000 });

  await page.evaluate(() => {
    const w = window as any;
    w.__classMutations = 0;
    w.__mo = new MutationObserver((recs) => {
      for (const r of recs) if (r.attributeName === 'class' && (r.target as Element).classList.contains('file-card')) w.__classMutations++;
    });
    w.__mo.observe(document.querySelector('.ff-content')!, { attributes: true, attributeFilter: ['class'], subtree: true });
  });

  // The server orders a page by mtime and the seeded files share one, so pick by position.
  const first = cards.nth(3);
  const second = cards.nth(4);

  await first.click();
  await expect(first).toHaveClass(/selected/);
  await page.waitForTimeout(300);
  expect(await page.evaluate(() => (window as any).__classMutations)).toBeLessThanOrEqual(2);

  // Moving the selection: the old card drops it, the new one gains it.
  await page.evaluate(() => { (window as any).__classMutations = 0; });
  await second.click();
  await expect(second).toHaveClass(/selected/);
  await expect(first).not.toHaveClass(/selected/);
  await page.waitForTimeout(300);
  expect(await page.evaluate(() => (window as any).__classMutations)).toBeLessThanOrEqual(2);
});
