import { test, expect } from '@playwright/test';
import { mintToken } from './helpers';

// Standalone boot: the server injects the resolved locale and the boot strings
// (window.__FM_LOCALE__), so nothing may be fetched from /api/fm/lang before the first
// listing: it would be a serial round-trip in front of it. Deferred namespaces arrive
// later, with the chunk that shows them (locale-split.spec.ts).
test('no /api/fm/lang request before the first list, and the page is translated', async ({ page }) => {
  const seen: string[] = [];
  page.on('request', (r) => { const m = /\/api\/fm\/(lang|list)\b/.exec(r.url()); if (m) seen.push(m[1]); });

  // Listen BEFORE navigating: the list can answer before goto() resolves (CI trace: 6 ms), and a
  // waitForResponse registered afterwards then waits for a response that already came.
  const listed = page.waitForResponse((r) => r.url().includes('/api/fm/list'));
  await page.goto(`/public/index.html?token=${mintToken()}&disk=local`);
  await listed;
  await page.waitForLoadState('networkidle');
  expect(seen[0]).toBe('list');
  expect(seen).not.toContain('lang');

  const sample = await page.evaluate(() => {
    const c = (window as any).Alpine.$data(document.querySelector('.ff-app'));
    return [c.t('common.save'), c.t('trash.title'), c.t('error.generic')];
  });
  expect(sample).toEqual(['Save', expect.not.stringContaining('trash.'), expect.not.stringContaining('error.')]);
});
