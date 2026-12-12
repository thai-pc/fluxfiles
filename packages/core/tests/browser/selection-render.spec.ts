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

  // The mechanism, not just the symptom: a click must not run a single filter pass
  // (the old per-card isSelected()/getter chain ran 6000 on a 1k folder).
  await page.evaluate(() => {
    const app = (window as any).Alpine.$data(document.querySelector('.ff-app'));
    const orig = app._matchTypeFilter;
    (window as any).__filterPasses = 0;
    app._matchTypeFilter = function (f: any) { (window as any).__filterPasses++; return orig.call(this, f); };
  });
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

  expect(await page.evaluate(() => (window as any).__filterPasses)).toBe(0);

  // Moving the selection: the old card drops it, the new one gains it.
  await page.evaluate(() => { (window as any).__classMutations = 0; });
  await second.click();
  await expect(second).toHaveClass(/selected/);
  await expect(first).not.toHaveClass(/selected/);
  await page.waitForTimeout(300);
  expect(await page.evaluate(() => (window as any).__classMutations)).toBeLessThanOrEqual(2);
});

function seedDir(name: string, dirs: string[], files: string[]): void {
  const base = join(uploadsDir, name);
  mkdirSync(base, { recursive: true });
  for (const d of dirs) mkdirSync(join(base, d), { recursive: true });
  for (const f of files) writeFileSync(join(base, f), 'x');
}

test('450 empty subfolders are all reachable (the folder cap grows without any files)', async ({ page }) => {
  const name = `manyfolders-${Date.now()}`;
  seedDir(name, Array.from({ length: 450 }, (_, i) => `d${String(i).padStart(4, '0')}`), []);
  await page.goto(`/public/index.html?token=${mintToken()}&disk=local&path=${name}`);
  const cards = page.locator('.file-grid:not(.ff-more-skeleton) .file-card');
  await expect(cards.first()).toBeVisible({ timeout: 15_000 });
  await expect.poll(async () => {
    await page.locator('.ff-content').evaluate((el) => { el.scrollTop = el.scrollHeight; });
    return cards.count();
  }, { timeout: 30_000 }).toBe(450);
});

test('entries named like Object.prototype members are not selected, and select singly', async ({ page }) => {
  const names = ['constructor', 'valueOf', 'toString', 'hasOwnProperty', '__proto__'];
  const name = `protonames-${Date.now()}`;
  seedDir(name, names.slice(0, 2), names.slice(2).map((n) => n));
  await page.goto(`/public/index.html?token=${mintToken()}&disk=local&path=${name}`);
  const cards = page.locator('.file-grid:not(.ff-more-skeleton) .file-card');
  await expect(cards).toHaveCount(5, { timeout: 15_000 });
  await expect(page.locator('.file-card.selected')).toHaveCount(0);
  await cardByName(page, 'toString').click();
  await expect(page.locator('.file-card.selected')).toHaveCount(1);
  await cardByName(page, '__proto__').click();
  await expect(page.locator('.file-card.selected')).toHaveCount(1);
  await expect(cardByName(page, '__proto__')).toHaveClass(/selected/);
  await cardByName(page, 'constructor').click();
  await expect(page.locator('.file-card.selected')).toHaveCount(1);
});
