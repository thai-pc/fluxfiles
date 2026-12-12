import { test, expect, type Page } from '@playwright/test';
import { mintToken, mintTokenWithClaims, openManager } from './helpers';

// The lazy UI chunks (assets/ui/<name>.min.js, loader in assets/src/lib/loader.js). The
// first chunk is "about"; later chunks reuse the same loader, so the contract is checked
// here once: nothing under /ui/ loads at boot, a chunk is fetched once however often it is
// used, a failed fetch toasts and recovers on retry, and the chunk URL follows however fm.js
// itself was served (plain path, WordPress ?rest_route= form, readable debug bundle,
// iframe embed).

const isChunk = (url: string) => /\/ui\/[a-z0-9-]+(\.min)?\.js/.test(decodeURIComponent(url));

function trackChunks(page: Page): string[] {
  const urls: string[] = [];
  page.on('request', (r) => { if (isChunk(r.url())) urls.push(r.url()); });
  return urls;
}

test('no chunk loads at boot; About fetches exactly one chunk, once, even on a double click', async ({ page }) => {
  const chunks = trackChunks(page);
  // Chromium merges two in-flight requests for one URL, so count the DOM side too: <script>
  // elements added for a chunk, and renders into a host element.
  await page.addInitScript(() => {
    const w = window as any;
    w.__chunkScripts = 0;
    w.__hostRenders = 0;
    new MutationObserver((recs) => {
      for (const r of recs) {
        if ((r.target as any).dataset && (r.target as any).dataset.ffHost && r.addedNodes.length) w.__hostRenders++;
        for (const n of Array.from(r.addedNodes) as any[]) {
          if (n.tagName === 'SCRIPT' && /\/ui\//.test(n.src || '')) w.__chunkScripts++;
        }
      }
    }).observe(document, { childList: true, subtree: true });
  });
  await openManager(page, mintToken());
  await page.waitForLoadState('networkidle');
  expect(chunks).toEqual([]);
  // the host element is reserved but empty until the chunk renders into it
  expect(await page.locator('[data-ff-host="about"]').evaluate((e) => e.children.length)).toBe(0);

  // Hold the chunk for 300 ms so the second click lands while the first load is in flight:
  // without the in-flight de-dup that is two requests, without the per-root guard in apply()
  // it is two rendered dialogs.
  await page.route('**/ui/about.min.js*', async (r) => { await new Promise((res) => setTimeout(res, 300)); await r.continue(); });
  const link = page.locator('.ff-about-link');
  await link.click();
  await link.click({ noWaitAfter: true });
  const dlg = page.getByRole('dialog', { name: 'FluxFiles' });
  await expect(dlg).toBeVisible();
  expect(chunks).toHaveLength(1);
  expect(chunks[0]).toMatch(/\/assets\/ui\/about\.min\.js\?v=[0-9a-f]{10}$/);
  expect(await page.locator('.ff-about-modal').count()).toBe(1);
  expect(await page.evaluate(() => (window as any).__chunkScripts)).toBe(1);
  expect(await page.evaluate(() => (window as any).__hostRenders)).toBe(1);

  await page.keyboard.press('Escape');
  await expect(dlg).toBeHidden();
  await link.click();
  await expect(dlg).toBeVisible();
  expect(chunks).toHaveLength(1);
  expect(await page.locator('.ff-about-modal').count()).toBe(1);
  expect(await page.evaluate(() => (window as any).__chunkScripts)).toBe(1);
  expect(await page.evaluate(() => (window as any).__hostRenders)).toBe(1);
});

test('a stale chunk that lacks the expected member fails like a 404 (toast, no dialog)', async ({ page }) => {
  await openManager(page, mintToken());
  // An old/odd chunk: defines itself, but not _openAbout.
  await page.route('**/ui/about.min.js*', (r) =>
    r.fulfill({ status: 200, contentType: 'application/javascript', body: "window.FluxFilesUI.__define('about', { methods: { closeAbout() {} }, template: '<i></i>' });" }));
  await page.locator('.ff-about-link').click();
  await expect(page.locator('.ff-toast')).toContainText('Could not load this part of the interface');
  await expect(page.getByRole('dialog', { name: 'FluxFiles' })).toHaveCount(0);
});

test('a chunk that 404s (or the network drops) shows a toast and loads on retry', async ({ page }) => {
  const chunks = trackChunks(page);
  await openManager(page, mintToken());
  const link = page.locator('.ff-about-link');
  const dlg = page.getByRole('dialog', { name: 'FluxFiles' });
  const toast = page.locator('.ff-toast');

  await page.route('**/ui/about.min.js*', (r) => r.fulfill({ status: 404, body: 'nope' }));
  await link.click();
  await expect(toast).toBeVisible();
  await expect(toast).toContainText('Could not load this part of the interface');
  await expect(dlg).toHaveCount(0);

  await page.unroute('**/ui/about.min.js*');
  await page.route('**/ui/about.min.js*', (r) => r.abort('failed'));
  await link.click();
  await expect(toast).toContainText('Could not load this part of the interface');
  await expect(dlg).toHaveCount(0);

  await page.unroute('**/ui/about.min.js*');
  await link.click();
  await expect(dlg).toBeVisible();
  expect(chunks).toHaveLength(3);
  // the app kept working after the failures
  await page.keyboard.press('Escape');
  await expect(dlg).toBeHidden();
});

// fm.js served from a different URL shape than the plain /assets/fm.min.js: the page's
// script tag is rewritten and a route answers it from the real files.
const forms = [
  {
    name: 'WordPress ?rest_route= query form',
    src: '/wp/?rest_route=/fluxfiles/v1/assets/fm.min.js&ver=deadbeef',
    expect: /^http:\/\/[^/]+\/wp\/\?rest_route=%2Ffluxfiles%2Fv1%2Fassets%2Fui%2Fabout\.min\.js&ver=[0-9a-f]{10}$/,
  },
  {
    name: 'readable debug bundle (fm.js)',
    src: '/dbg/assets/fm.js?v=deadbeef',
    expect: /^http:\/\/[^/]+\/dbg\/assets\/ui\/about\.js\?v=[0-9a-f]{10}$/,
  },
  {
    name: 'prefixed route (Laravel-style)',
    src: '/some/prefix/fluxfiles/assets/fm.min.js?v=deadbeef',
    expect: /^http:\/\/[^/]+\/some\/prefix\/fluxfiles\/assets\/ui\/about\.min\.js\?v=[0-9a-f]{10}$/,
  },
];

for (const form of forms) {
  test(`chunk URL follows how fm.js was served: ${form.name}`, async ({ page }) => {
    // Answer the proxied URLs from the real asset files.
    const serve = async (route: any) => {
      const u = new URL(route.request().url());
      const rr = u.searchParams.get('rest_route');
      const rel = (rr !== null ? rr : u.pathname).replace(/^.*\/assets\//, '');
      await route.fulfill({ response: await route.fetch({ url: `${new URL(page.url() || 'http://127.0.0.1:8099').origin}/assets/${rel}` }) });
    };
    await page.route('**/wp/**', serve);
    await page.route('**/dbg/**', serve);
    await page.route('**/some/prefix/**', serve);
    await page.route('**/public/index.html*', async (route) => {
      const res = await route.fetch();
      const body = (await res.text()).replace(/\.\.\/assets\/fm(\.min)?\.js\?v=[0-9a-f]+/, form.src);
      expect(body).toContain(form.src);
      await route.fulfill({ response: res, body });
    });
    const chunks = trackChunks(page);
    await openManager(page, mintToken());
    expect(chunks).toEqual([]);
    await page.locator('.ff-about-link').click();
    await expect(page.getByRole('dialog', { name: 'FluxFiles' })).toBeVisible();
    expect(chunks).toHaveLength(1);
    expect(chunks[0]).toMatch(form.expect);
  });
}

test('works inside the iframe embed (postMessage handshake), one chunk per frame', async ({ page }) => {
  const token = mintToken();
  const host = `<!doctype html><html><body>
    <iframe id="fm" src="/public/index.html" style="width:900px;height:600px;border:0"></iframe>
    <script>
      window.addEventListener('message', function (e) {
        var m = e.data; if (!m || m.source !== 'fluxfiles') return;
        if (m.type === 'FM_READY') {
          document.getElementById('fm').contentWindow.postMessage({
            source: 'fluxfiles', type: 'FM_CONFIG', v: 1, id: 'host-1',
            payload: { token: ${JSON.stringify(token)}, disk: 'local', endpoint: location.origin }
          }, '*');
        }
      });
    </script>
  </body></html>`;
  await page.route('**/__lazy_chunks_host', (route) => route.fulfill({ contentType: 'text/html', body: host }));
  const chunks = trackChunks(page);
  await page.goto('/__lazy_chunks_host');
  const frame = page.frameLocator('#fm');
  await expect(frame.locator('.ff-app')).toBeVisible({ timeout: 15_000 });
  await page.waitForLoadState('networkidle');
  expect(chunks).toEqual([]);

  await frame.locator('.ff-about-link').dblclick();
  await expect(frame.getByRole('dialog', { name: 'FluxFiles' })).toBeVisible();
  expect(chunks).toHaveLength(1);
  await frame.getByRole('button', { name: 'Close' }).click();
  await expect(frame.getByRole('dialog', { name: 'FluxFiles' })).toBeHidden();
});

test('an unlisted chunk name is refused and loads nothing', async ({ page }) => {
  const chunks = trackChunks(page);
  await openManager(page, mintToken());
  await page.waitForLoadState('networkidle');
  const scripts: string[] = [];
  page.on('request', (r) => { if (r.resourceType() === 'script') scripts.push(r.url()); });
  const before = await page.evaluate(() => document.scripts.length);
  const ok = await page.evaluate(async () => {
    const vm = (window as any).Alpine.$data(document.querySelector('.ff-app'));
    return [await vm.ensureFeature('../../x'), await vm.ensureFeature('constructor'), await vm.ensureFeature('__proto__'), await vm.ensureFeature('')];
  });
  expect(ok).toEqual([false, false, false, false]);
  expect(chunks).toEqual([]);
  expect(scripts).toEqual([]);
  expect(await page.evaluate(() => document.scripts.length)).toBe(before);
});

// Per-item chunks (editor, chmod): nothing loads at boot, the first open fetches the chunk
// once even on a double invocation (the stub's pending-load guard), a later open reuses it,
// and the stub is a no-op for a null item (no chunk request at all).
for (const c of [
  { name: 'editor', claims: { allow_code_edit: true }, host: 'editor', modal: '.ff-editor-modal',
    open: (vm: any) => { vm.openEditor({ name: 'a.conf', key: 'a.conf', type: 'file' }); return vm.openEditor({ name: 'a.conf', key: 'a.conf', type: 'file' }); },
    nul: (vm: any) => vm.openEditor(null) },
  { name: 'chmod', claims: {}, host: 'chmod', modal: '.ff-chmod-modal',
    open: (vm: any) => { vm.diskDriver = 'sftp'; vm.openChmod({ name: 'a.sh', key: 'a.sh', type: 'file' }); return vm.openChmod({ name: 'a.sh', key: 'a.sh', type: 'file' }); },
    nul: (vm: any) => vm.openChmod(null) },
]) {
  test(`${c.name}: no chunk at boot, one load for a double open, null item is a no-op`, async ({ page }) => {
    const chunks = trackChunks(page);
    const gets: string[] = [];
    page.on('request', (r) => { if (r.method() === 'GET' && /\/api\/fm\/(content|chmod)\?/.test(r.url())) gets.push(r.url()); });
    await page.route('**/vendor/codemirror/**', (r) => r.abort());
    await page.route('**/api/fm/content*', (r) => r.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: { path: 'x', content: 'k=v', size: 3 } }) }));
    await page.route('**/api/fm/chmod*', (r) => r.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: { path: 'x', mode: '644' } }) }));
    await openManager(page, mintTokenWithClaims(c.claims));
    await page.waitForLoadState('networkidle');
    expect(chunks).toEqual([]);
    expect(await page.locator(`[data-ff-host="${c.host}"]`).evaluate((e) => e.children.length)).toBe(0);

    await page.evaluate(`(async () => { const vm = window.Alpine.$data(document.querySelector('.ff-app')); await (${c.nul.toString()})(vm); })()`);
    expect(chunks).toEqual([]);

    await page.route(`**/ui/${c.name}.min.js*`, async (r) => { await new Promise((res) => setTimeout(res, 300)); await r.continue(); });
    await page.evaluate(`(async () => { const vm = window.Alpine.$data(document.querySelector('.ff-app')); await (${c.open.toString()})(vm); })()`);
    await expect(page.locator(c.modal)).toBeVisible();
    expect(chunks).toHaveLength(1);
    // the pending-load guard: a double invocation opens (and reads the file) once
    expect(gets).toHaveLength(1);
    expect(chunks[0]).toMatch(new RegExp(`/assets/ui/${c.name}\\.min\\.js\\?v=[0-9a-f]{10}$`));
    expect(await page.locator(c.modal).count()).toBe(1);
    await page.keyboard.press('Escape');
    await expect(page.locator(c.modal)).toBeHidden();
    await page.evaluate(`(async () => { const vm = window.Alpine.$data(document.querySelector('.ff-app')); await (${c.open.toString()})(vm); })()`);
    await expect(page.locator(c.modal)).toBeVisible();
    expect(chunks).toHaveLength(1);
    expect(await page.locator(c.modal).count()).toBe(1);
  });
}

// The disk is read at click time, not after the chunk arrives: switching disks while the chunk
// loads must not send the read (or the later save) to the other disk.
for (const c of [
  { name: 'editor', claims: { allow_code_edit: true }, modal: '.ff-editor-modal', api: 'content',
    open: "vm.openEditor({ name: 'a.conf', key: 'a.conf', type: 'file' })" },
  { name: 'chmod', claims: {}, modal: '.ff-chmod-modal', api: 'chmod',
    open: "(vm.diskDriver = 'sftp', vm.openChmod({ name: 'a.sh', key: 'a.sh', type: 'file' }))" },
]) {
  test(`${c.name}: a disk switch while the chunk loads does not redirect the read or the write`, async ({ page }) => {
    const calls: { method: string; disk: string | null; body: any }[] = [];
    await page.route('**/vendor/codemirror/**', (r) => r.abort());
    await page.route(`**/api/fm/${c.api}*`, async (r) => {
      const req = r.request();
      calls.push({ method: req.method(), disk: new URL(req.url()).searchParams.get('disk'), body: req.method() === 'GET' ? null : req.postDataJSON() });
      await r.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: { path: 'x', content: 'k=v', size: 3, mode: '644' } }) });
    });
    await openManager(page, mintTokenWithClaims(c.claims));
    await page.waitForLoadState('networkidle');
    await page.route(`**/ui/${c.name}.min.js*`, async (r) => { await new Promise((res) => setTimeout(res, 500)); await r.continue(); });
    await page.evaluate(`(() => { const vm = window.Alpine.$data(document.querySelector('.ff-app')); vm.currentDisk = 'orig'; ${c.open}; setTimeout(() => { vm.currentDisk = 'other'; }, 100); })()`);
    await expect(page.locator(c.modal)).toBeVisible();
    expect(calls[0].method).toBe('GET');
    expect(calls[0].disk).toBe('orig');
    if (c.name === 'editor') {
      await page.locator('#ff-editor-ta').fill('changed');
      await page.locator('.ff-editor-modal .ff-btn-primary').click();
    } else {
      await page.locator('.ff-chmod-modal .ff-btn-primary').click();
    }
    await expect.poll(() => calls.length).toBe(2);
    expect(calls[1].method).not.toBe('GET');
    expect(calls[1].body.disk).toBe('orig');
  });
}

test('editor: a 404 chunk toasts, nothing opens, and the next Edit loads it', async ({ page }) => {
  await page.route('**/vendor/codemirror/**', (r) => r.abort());
  await page.route('**/api/fm/content*', (r) => r.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ data: { path: 'x', content: 'k=v', size: 3 } }) }));
  await openManager(page, mintTokenWithClaims({ allow_code_edit: true }));
  const open = () => page.evaluate(() => (window as any).Alpine.$data(document.querySelector('.ff-app')).openEditor({ name: 'a.conf', key: 'a.conf', type: 'file' }));
  await page.route('**/ui/editor.min.js*', (r) => r.fulfill({ status: 404, body: 'nope' }));
  await open();
  await expect(page.locator('.ff-toast')).toContainText('Could not load this part of the interface');
  await expect(page.locator('.ff-editor-modal')).toHaveCount(0);
  await page.unroute('**/ui/editor.min.js*');
  await open();
  await expect(page.locator('.ff-editor-modal')).toBeVisible();
});
