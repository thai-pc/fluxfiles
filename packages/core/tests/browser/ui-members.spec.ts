import { test, expect } from '@playwright/test';
import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

// Guards the split of assets/src/main.js into composed parts: the component that
// index.html's x-data="fluxFilesApp()" binds to must keep exactly the same member
// names, and getters must stay getters (a spread-style merge would evaluate them
// once and freeze the value). When you add or remove a member on purpose, update
// ui-members.snapshot.json (sorted names per kind).
test('fluxFilesApp() member names match the snapshot', async ({ page }) => {
  await page.goto('/public/index.html?disk=local');
  await expect(page.locator('.ff-app')).toBeAttached();

  const actual = await page.evaluate(() => {
    const d = Object.getOwnPropertyDescriptors((window as any).fluxFilesApp());
    const out: Record<string, string[]> = { methods: [], getters: [], fields: [] };
    for (const [k, v] of Object.entries(d)) {
      if (v.get) out.getters.push(k);
      else if (typeof v.value === 'function') out.methods.push(k);
      else out.fields.push(k);
    }
    for (const k of Object.keys(out)) out[k].sort();
    return out;
  });

  const expected = JSON.parse(readFileSync(join(dirname(fileURLToPath(import.meta.url)), 'ui-members.snapshot.json'), 'utf8'));
  expect(actual.getters).toEqual(expected.getters);
  expect(actual.methods).toEqual(expected.methods);
  expect(actual.fields).toEqual(expected.fields);
});
