import { test, expect } from '@playwright/test';

// FM_READY is the handshake a host answers with FM_CONFIG. Besides the operation names in
// `capabilities` it carries `caps`: the host messages this UI understands, so an SDK can tell whether
// e.g. updateToken() (FM_TOKEN_UPDATED) will be heard. The envelope's own `v` is the contract version.
// Guarded here because a host may branch on both.

test('FM_READY carries the envelope version, caps and the operation capabilities', async ({ page }) => {
  const host = `<!doctype html><html><body>
    <iframe id="fm" src="/public/index.html"></iframe>
    <script>
      window.__ready = null;
      window.addEventListener('message', function (e) {
        var m = e.data;
        if (m && m.source === 'fluxfiles' && m.type === 'FM_READY' && !window.__ready) window.__ready = m;
      });
    </script></body></html>`;
  await page.route('**/__ready_host', (r) => r.fulfill({ contentType: 'text/html', body: host }));
  await page.goto('/__ready_host');
  await page.waitForFunction(() => (window as any).__ready !== null, null, { timeout: 15_000 });
  const m = await page.evaluate(() => (window as any).__ready);

  expect(m.v).toBe(1);
  expect(m.payload.caps).toEqual(['config', 'command', 'theme', 'token']);
  expect(m.payload.capabilities).toEqual(expect.arrayContaining(['list', 'upload', 'delete', 'i18n']));
  expect(typeof m.payload.locale).toBe('string');
});
