import { test, expect, type Page } from '@playwright/test';
import { mintToken, mintTokenWithClaims, openManager, createFolder, enterFolder, uploadFile, pngFile, cardByName } from './helpers';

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

// ── embeds (terminal, PDF tools, office, e-sign): one chunk for the four BYO iframes ──────────
const EMBED_CLAIMS = {
  terminal_pty_url: 'http://127.0.0.1:1/__term',
  pdf_tools_url: 'http://127.0.0.1:1/__pdftools',
  office_url: 'http://127.0.0.1:1/__office?u={url}',
  esign_url: 'http://127.0.0.1:1/__esign',
};
const DOC = { name: 'a b.docx', key: 'a b.docx', type: 'file', url: '/files/a%20b.docx?x=1&y=2' };
const SANDBOX = {
  terminal: 'allow-scripts allow-same-origin allow-forms',
  pdftools: 'allow-scripts allow-same-origin allow-forms allow-downloads allow-popups',
  office: 'allow-scripts allow-same-origin allow-forms allow-downloads allow-popups',
  esign: 'allow-scripts allow-same-origin allow-forms allow-downloads allow-popups',
};
const embedCases = [
  { id: 'terminal', open: (vm: any) => { vm.openTerminal(); return vm.openTerminal(); }, src: /\/__term$/, title: 'terminal' },
  { id: 'pdftools', open: (vm: any) => { vm.openPdfTools(); return vm.openPdfTools(); }, src: /\/__pdftools$/, title: 'PDF tools' },
  { id: 'office', open: (vm: any) => { vm.openOffice(DOC); return vm.openOffice(DOC); }, src: /\/__office\?u=.*a%2520b\.docx%3Fx%3D1%26y%3D2$/, title: 'Office' },
  { id: 'esign', open: (vm: any) => { vm.openEsign(DOC); return vm.openEsign(DOC); }, src: /\/__esign$/, title: 'E-signature' },
];
for (const c of embedCases) {
  test(`embeds/${c.id}: no chunk at boot, one chunk and one iframe load for a double open, sandbox unchanged`, async ({ page }) => {
    const chunks = trackChunks(page);
    const loads: string[] = [];
    await page.route('http://127.0.0.1:1/**', (r) => { loads.push(r.request().url()); return r.fulfill({ contentType: 'text/html', body: '<p>embed</p>' }); });
    await openManager(page, mintTokenWithClaims(EMBED_CLAIMS));
    await page.waitForLoadState('networkidle');
    expect(chunks).toEqual([]);
    expect(await page.locator('[data-ff-host="embeds"]').evaluate((e) => e.children.length)).toBe(0);
    const doc = JSON.stringify(DOC);
    const call = `(async () => { const DOC = ${doc}; const vm = window.Alpine.$data(document.querySelector('.ff-app')); await (${c.open.toString()})(vm); })()`;
    // count the stub's chunk requests: the in-flight guard makes a double open ask once
    await page.evaluate(() => { const vm = (window as any).Alpine.$data(document.querySelector('.ff-app')); const w = window as any; w.__ensure = 0; const o = vm.ensureFeature; vm.ensureFeature = function (...a: any[]) { w.__ensure++; return o.apply(this, a); }; });

    await page.route('**/ui/embeds.min.js*', async (r) => { await new Promise((res) => setTimeout(res, 300)); await r.continue(); });
    await page.evaluate(call);
    const frame = page.locator(`.ff-term-modal iframe[title="${c.title}"]`);
    await expect(frame).toBeVisible();
    expect(chunks).toHaveLength(1);
    expect(chunks[0]).toMatch(/\/assets\/ui\/embeds\.min\.js\?v=[0-9a-f]{10}$/);
    await expect(frame).toHaveAttribute('src', c.src);
    await expect(frame).toHaveAttribute('sandbox', SANDBOX[c.id as keyof typeof SANDBOX]);
    await expect(frame).toHaveAttribute('referrerpolicy', 'no-referrer');
    await expect.poll(() => loads.length).toBe(1);
    expect(await page.evaluate(() => (window as any).__ensure)).toBe(1);
    expect(await page.locator('.ff-term-modal').count()).toBe(4);   // the four dialogs, rendered once
    expect(await page.locator('[data-ff-host="embeds"] iframe').count()).toBe(1);

    // Escape closes it, a later open reuses the chunk.
    await page.keyboard.press('Escape');
    await expect(frame).toHaveCount(0);
    await page.evaluate(call);
    await expect(frame).toBeVisible();
    expect(chunks).toHaveLength(1);
    expect(await page.locator('.ff-term-modal').count()).toBe(4);
  });
}

test('embeds: invalid targets are no-ops (no chunk request); a 404 chunk toasts and the next open loads it', async ({ page }) => {
  const chunks = trackChunks(page);
  await page.route('http://127.0.0.1:1/**', (r) => r.fulfill({ contentType: 'text/html', body: '<p>embed</p>' }));
  // no terminal / office claims: nothing is offered, so nothing loads
  await openManager(page, mintTokenWithClaims({ pdf_tools_url: 'javascript:alert(1)', esign_url: 'ftp://x/' }));
  await page.waitForLoadState('networkidle');
  await page.evaluate(() => {
    const vm = (window as any).Alpine.$data(document.querySelector('.ff-app'));
    vm.openTerminal(); vm.openPdfTools(); vm.openOffice({ name: 'a.docx', key: 'a.docx', type: 'file', url: '/x' }); vm.openEsign(null);
  });
  await page.waitForTimeout(300);
  expect(chunks).toEqual([]);

  // a valid token: 404 first, then it loads
  await openManager(page, mintTokenWithClaims(EMBED_CLAIMS));
  await page.route('**/ui/embeds.min.js*', (r) => r.fulfill({ status: 404, body: 'nope' }));
  const open = () => page.evaluate(() => (window as any).Alpine.$data(document.querySelector('.ff-app')).openTerminal());
  await open();
  await expect(page.locator('.ff-toast')).toContainText('Could not load this part of the interface');
  await expect(page.locator('.ff-term-modal')).toHaveCount(0);
  await page.unroute('**/ui/embeds.min.js*');
  await open();
  await expect(page.locator('.ff-term-modal iframe[title="terminal"]')).toBeVisible();
});

test('embeds: a stale chunk that lacks the expected member fails like a 404', async ({ page }) => {
  await openManager(page, mintTokenWithClaims(EMBED_CLAIMS));
  await page.route('**/ui/embeds.min.js*', (r) =>
    r.fulfill({ status: 200, contentType: 'application/javascript', body: "window.FluxFilesUI.__define('embeds', { methods: { _openTerminal() {} }, template: '<i></i>' });" }));
  await page.evaluate(() => (window as any).Alpine.$data(document.querySelector('.ff-app')).openOffice({ name: 'a.docx', key: 'a.docx', type: 'file', url: '/x' }));
  await expect(page.locator('.ff-toast')).toContainText('Could not load this part of the interface');
  expect(await page.evaluate(() => (window as any).Alpine.$data(document.querySelector('.ff-app')).showOffice)).toBe(false);
});

test('embeds: the document opened is the one clicked, not whatever changed while the chunk loaded', async ({ page }) => {
  await page.route('http://127.0.0.1:1/**', (r) => r.fulfill({ contentType: 'text/html', body: '<p>embed</p>' }));
  await openManager(page, mintTokenWithClaims(EMBED_CLAIMS));
  await page.waitForLoadState('networkidle');
  await page.route('**/ui/embeds.min.js*', async (r) => { await new Promise((res) => setTimeout(res, 500)); await r.continue(); });
  await page.evaluate(`(() => {
    const vm = window.Alpine.$data(document.querySelector('.ff-app'));
    const f = { name: 'first.docx', key: 'first.docx', type: 'file', url: '/files/first.docx' };
    vm.openOffice(f);
    setTimeout(() => { f.url = '/files/other.docx'; f.name = 'other.docx'; vm.detailFile = { name: 'zzz.docx', key: 'zzz.docx', type: 'file', url: '/z' }; }, 100);
  })()`);
  const frame = page.locator('.ff-term-modal iframe[title="Office"]');
  await expect(frame).toBeVisible();
  await expect(frame).toHaveAttribute('src', /first\.docx$/);
  await expect(page.locator('.ff-term-disk').first()).toHaveText('first.docx');
});

test('embeds: _openOffice / _openEsign refuse a src that is not http(s) (defence in depth)', async ({ page }) => {
  await openManager(page, mintTokenWithClaims(EMBED_CLAIMS));
  const r = await page.evaluate(async () => {
    const vm = (window as any).Alpine.$data(document.querySelector('.ff-app'));
    await vm.ensureFeature('embeds', ['_openOffice']);
    vm._openOffice('javascript:alert(1)', 'x'); vm._openEsign('data:text/html,hi', 'y');
    const bad = [vm.showOffice, vm.showEsign, vm.officeSrc, vm.esignSrc];
    vm._openOffice('https://o.example/doc', 'x');
    return { bad, ok: vm.showOffice };
  });
  expect(r.bad).toEqual([false, false, '', '']);
  expect(r.ok).toBe(true);
});

// ── usage (dashboard + duplicate finder) and doctor (connection tests) ─────────────────────────
const USAGE_BODY = { data: {
  quota: { used_bytes: 10, limit_bytes: 0, percent: 0, status: 'ok' }, file_count: 1, content_bytes: 10,
  by_type: [{ type: 'image', size_bytes: 10, count: 1, percent: 100 }], top_folders: [{ path: '/album', size_bytes: 10, count: 1 }],
} };
const DUPES_BODY = { data: { scanned_files: 2, truncated: false, total_wasted: 5, groups: [{ hash: 'h', size: 5, count: 2,
  files: [{ key: 'a.txt', name: 'a.txt', modified: 1 }, { key: 'b.txt', name: 'b.txt', modified: 2 }] }] } };
const DOCTOR_BODY = { data: { summary: 'ok', checks: [{ id: 'write', status: 'ok', message: 'Writable', fix: null }],
  ai: { configured: true, provider: 'claude', model: 'claude-sonnet-5-5' } } };
const AUDIT_BODY = { data: [{ action: 'upload', file_key: 'a.txt', user_id: 'u', created_at: 1700000000 }], error: null };
const SCORE_BODY = { data: { summary: { enabled_count: 1, total_count: 2 }, items: [{ id: 'virus_scan', status: 'on' }, { id: 'c2pa', status: 'off', why_not: 'claim_off', claim_snippet: "'allow_c2pa'=>true" }] }, error: null };
const AUDIT_ADMIN = { perms: ['read', 'write', 'delete', 'audit'], allow_audit_export: true };
const TRASH_BODY = { data: [{ trash_id: 't1', name: 'old.txt', original_key: 'docs/old.txt', deleted_at: 1700000000 }, { trash_id: 't2', name: 'older.txt', original_key: 'older.txt', deleted_at: 1690000000 }], error: null };
const VERSIONS_BODY = { data: { versions: [{ id: 'v1', ts: 1700000000, size: 12, saved_by: 'alice' }, { id: 'v2', ts: 1690000000, size: 7 }] }, error: null };
const VERSION_FILE = "{ key: 'docs/a.txt', name: 'a.txt', type: 'file' }";
const json = (b: unknown) => ({ status: 200, contentType: 'application/json', body: JSON.stringify(b) });
const vmEval = (page: Page, js: string) => page.evaluate(`(async () => { const vm = window.Alpine.$data(document.querySelector('.ff-app')); ${js} })()`);

test('usage: no chunk at boot, one chunk + one data fetch for a double open, a later open reuses the chunk', async ({ page }) => {
  const chunks = trackChunks(page);
  const gets: string[] = [];
  page.on('request', (r) => { if (/\/api\/fm\/usage\?/.test(r.url())) gets.push(r.url()); });
  await page.route('**/api/fm/usage*', (r) => r.fulfill(json(USAGE_BODY)));
  await openManager(page, mintToken());
  await page.waitForLoadState('networkidle');
  expect(chunks).toEqual([]);
  expect(await page.locator('[data-ff-host="usage"]').evaluate((e) => e.children.length)).toBe(0);
  await vmEval(page, 'window.__ensure = 0; const o = vm.ensureFeature; vm.ensureFeature = function (...a) { window.__ensure++; return o.apply(this, a); };');

  await page.route('**/ui/usage.min.js*', async (r) => { await new Promise((res) => setTimeout(res, 300)); await r.continue(); });
  const modal = page.locator('.ff-usage-modal');
  await page.getByRole('button', { name: 'Storage usage' }).first().click();
  await page.getByRole('button', { name: 'Storage usage' }).first().click({ noWaitAfter: true, force: true });
  await expect(modal).toBeVisible();
  await expect(modal.locator('.ff-usage-row')).toHaveCount(1);
  expect(chunks).toHaveLength(1);
  expect(chunks[0]).toMatch(/\/assets\/ui\/usage\.min\.js\?v=[0-9a-f]{10}$/);
  expect(gets).toHaveLength(1);
  expect(await page.evaluate(() => (window as any).__ensure)).toBe(1);
  expect(await page.locator('.ff-usage-modal').count()).toBe(1);

  await page.keyboard.press('Escape');
  await expect(modal).toBeHidden();
  await page.getByRole('button', { name: 'Storage usage' }).first().click();
  await expect(modal).toBeVisible();
  expect(chunks).toHaveLength(1);
  await expect.poll(() => gets.length).toBe(2);   // each open re-reads, as before
});

test('doctor: no chunk at boot, one chunk + one report fetch for a double open, a later open reuses the chunk', async ({ page }) => {
  const chunks = trackChunks(page);
  const gets: string[] = [];
  page.on('request', (r) => { if (/\/api\/fm\/disk\/doctor\?/.test(r.url())) gets.push(r.url()); });
  await page.route('**/api/fm/disk/doctor*', (r) => r.fulfill(json(DOCTOR_BODY)));
  await openManager(page, mintToken());
  await page.waitForLoadState('networkidle');
  expect(chunks).toEqual([]);
  expect(await page.locator('[data-ff-host="doctor"]').evaluate((e) => e.children.length)).toBe(0);
  await vmEval(page, 'window.__ensure = 0; const o = vm.ensureFeature; vm.ensureFeature = function (...a) { window.__ensure++; return o.apply(this, a); };');

  await page.route('**/ui/doctor.min.js*', async (r) => { await new Promise((res) => setTimeout(res, 300)); await r.continue(); });
  await vmEval(page, 'vm.openDoctor(); await vm.openDoctor();');
  const modal = page.locator('.ff-doctor-modal');
  await expect(modal.locator('.ff-doctor-check')).toHaveCount(1);
  expect(chunks).toHaveLength(1);
  expect(chunks[0]).toMatch(/\/assets\/ui\/doctor\.min\.js\?v=[0-9a-f]{10}$/);
  expect(gets).toHaveLength(1);
  expect(await page.evaluate(() => (window as any).__ensure)).toBe(1);
  expect(await page.locator('.ff-doctor-modal').count()).toBe(1);

  await page.keyboard.press('Escape');
  await expect(modal).toBeHidden();
  await vmEval(page, 'await vm.openDoctor();');
  await expect(modal).toBeVisible();
  expect(chunks).toHaveLength(1);
  await expect.poll(() => gets.length).toBe(2);
});

for (const c of [
  { name: 'usage', open: 'openUsage', modal: '.ff-usage-modal', flag: 'showUsage', api: 'usage', body: USAGE_BODY, stale: "methods: { closeUsage() {} }" },
  { name: 'doctor', open: 'openDoctor', modal: '.ff-doctor-modal', flag: 'showDoctor', api: 'disk/doctor', body: DOCTOR_BODY, stale: "methods: { closeDoctor() {} }" },
  { name: 'audit', title: 'audit (activity)', open: 'openActivity', modal: '.ff-activity-modal', flag: 'showActivity', api: 'audit', body: AUDIT_BODY, stale: "methods: { closeActivity() {} }" },
  { name: 'audit', title: 'audit (compliance)', open: 'openComplianceScorecard', modal: '.ff-compliance-modal', flag: 'showComplianceScorecard', api: 'compliance/scorecard', body: SCORE_BODY, stale: "methods: { closeComplianceScorecard() {} }" },
  { name: 'trash', open: 'openTrash', modal: '.ff-trash-modal', flag: 'showTrash', api: 'trash/list', body: TRASH_BODY, stale: "methods: { closeTrash() {} }" },
  { name: 'versions', open: 'openVersionHistory', arg: VERSION_FILE, modal: '.ff-versions-modal', flag: 'showVersions', api: 'versions', body: VERSIONS_BODY, stale: "methods: { closeVersions() {} }" },
]) {
  test(`${c.title ?? c.name}: a 404 chunk toasts and fetches nothing; the next open loads it`, async ({ page }) => {
    let hits = 0;
    await page.route(`**/api/fm/${c.api}*`, (r) => { hits++; return r.fulfill(json(c.body)); });
    await openManager(page, mintToken());
    await page.waitForLoadState('networkidle');
    await page.route(`**/ui/${c.name}.min.js*`, (r) => r.fulfill({ status: 404, body: 'nope' }));
    await vmEval(page, `await vm.${c.open}(${c.arg ?? ''});`);
    await expect(page.locator('.ff-toast')).toContainText('Could not load this part of the interface');
    await expect(page.locator(c.modal)).toHaveCount(0);
    expect(hits).toBe(0);
    await page.unroute(`**/ui/${c.name}.min.js*`);
    await vmEval(page, `await vm.${c.open}(${c.arg ?? ''});`);
    await expect(page.locator(c.modal)).toBeVisible();
    expect(hits).toBe(1);
  });

  test(`${c.title ?? c.name}: a stale chunk that lacks the expected member fails like a 404 (no panel, no request)`, async ({ page }) => {
    let hits = 0;
    await page.route(`**/api/fm/${c.api}*`, (r) => { hits++; return r.fulfill(json(c.body)); });
    await openManager(page, mintToken());
    await page.route(`**/ui/${c.name}.min.js*`, (r) =>
      r.fulfill({ status: 200, contentType: 'application/javascript', body: `window.FluxFilesUI.__define('${c.name}', { ${c.stale}, template: '<i></i>' });` }));
    await vmEval(page, `await vm.${c.open}(${c.arg ?? ''});`);
    await expect(page.locator('.ff-toast')).toContainText('Could not load this part of the interface');
    expect(await page.evaluate(`window.Alpine.$data(document.querySelector('.ff-app')).${c.flag}`)).toBe(false);
    expect(hits).toBe(0);
  });
}

// The disk is read at click time, not after the chunk arrives: switching disks while the chunk loads
// (or while the dashboard is open) must not redirect the read, the duplicate scan or the trash move.
test('usage: a disk switch while the chunk loads keeps every request, the scan and "move to trash" on the original disk', async ({ page }) => {
  const calls: { method: string; url: string; disk: string | null; body: any }[] = [];
  await page.route(/\/api\/fm\/(usage|duplicates|trash)(\?|$)/, async (r) => {
    const req = r.request();
    const u = new URL(req.url());
    calls.push({ method: req.method(), url: u.pathname, disk: u.searchParams.get('disk'), body: req.method() === 'POST' ? req.postDataJSON() : null });
    await r.fulfill(json(u.pathname.endsWith('/duplicates') ? DUPES_BODY : (u.pathname.endsWith('/trash') ? { data: { ok: true } } : USAGE_BODY)));
  });
  await openManager(page, mintToken());
  await page.waitForLoadState('networkidle');
  await page.route('**/ui/usage.min.js*', async (r) => { await new Promise((res) => setTimeout(res, 500)); await r.continue(); });
  await vmEval(page, "vm.currentDisk = 'orig'; vm.openUsage(); setTimeout(() => { vm.currentDisk = 'other'; }, 100);");
  const modal = page.locator('.ff-usage-modal');
  await expect(modal).toBeVisible();
  await expect.poll(() => calls.filter((c) => c.url.endsWith('/usage')).length).toBe(1);
  expect(calls.find((c) => c.url.endsWith('/usage'))!.disk).toBe('orig');

  await modal.getByRole('button', { name: 'Find duplicates' }).click();
  await expect(modal.locator('.ff-dupe-group')).toHaveCount(1);
  expect(calls.find((c) => c.url.endsWith('/duplicates'))!.disk).toBe('orig');
  await modal.locator('.ff-dupe-row').nth(1).getByRole('button', { name: 'Move to trash' }).click();
  await expect.poll(() => calls.some((c) => c.url.endsWith('/trash'))).toBe(true);
  const trash = calls.find((c) => c.url.endsWith('/trash'))!;
  expect(trash.body).toEqual({ disk: 'orig', path: 'b.txt' });

  // A top-folder jump goes back to the disk the dashboard shows.
  await page.locator('.ff-usage-folder', { hasText: '/album' }).click();
  await expect(modal).toBeHidden();
  expect(await page.evaluate(() => (window as any).Alpine.$data(document.querySelector('.ff-app')).currentDisk)).toBe('orig');
});

test('doctor: a disk switch while the chunk loads keeps the report, "Re-run" and the AI test on the original disk', async ({ page }) => {
  const calls: { url: string; disk: string | null; body: any }[] = [];
  await page.route(/\/api\/fm\/(disk\/doctor|ai\/test)(\?|$)/, async (r) => {
    const req = r.request();
    const u = new URL(req.url());
    calls.push({ url: u.pathname, disk: u.searchParams.get('disk'), body: req.method() === 'POST' ? req.postDataJSON() : null });
    await r.fulfill(json(u.pathname.endsWith('/test') ? { data: { ok: true, latency_ms: 3 }, error: null } : DOCTOR_BODY));
  });
  await openManager(page, mintToken());
  await page.waitForLoadState('networkidle');
  await page.route('**/ui/doctor.min.js*', async (r) => { await new Promise((res) => setTimeout(res, 500)); await r.continue(); });
  await vmEval(page, "vm.currentDisk = 'orig'; vm.openDoctor(); setTimeout(() => { vm.currentDisk = 'other'; }, 100);");
  const modal = page.locator('.ff-doctor-modal');
  await expect(modal.locator('.ff-doctor-check')).toHaveCount(1);
  expect(calls[0].disk).toBe('orig');
  await expect(modal.locator('h3')).toContainText('· orig');

  await modal.getByRole('button', { name: 'Re-run' }).click();
  await expect.poll(() => calls.filter((c) => c.url.endsWith('/doctor')).length).toBe(2);
  expect(calls[1].disk).toBe('orig');
  await modal.locator('.ff-doctor-ai').getByRole('button').click();
  await expect.poll(() => calls.filter((c) => c.url.endsWith('/test')).length).toBe(1);
  expect(calls.find((c) => c.url.endsWith('/test'))!.body).toEqual({ disk: 'orig' });
});

// A stub called from a nested x-data scope (the mobile "More" menu) still mixes the chunk into the
// component and renders into ITS host element, not into a host looked up from the menu's own root.
test.describe('phone: the More menu', () => {
  test.use({ viewport: { width: 390, height: 844 } });
  test('opens Storage usage and the Doctor through the chunks (hosts of the app root)', async ({ page }) => {
    await page.route('**/api/fm/usage*', (r) => r.fulfill(json(USAGE_BODY)));
    await page.route('**/api/fm/disk/doctor*', (r) => r.fulfill(json(DOCTOR_BODY)));
    await openManager(page, mintToken());
    const more = page.locator('.ff-mobile-more .ff-more-btn');
    await more.click();
    await page.locator('.ff-more-menu').getByRole('button', { name: 'Storage usage' }).click();
    await expect(page.locator('.ff-usage-modal')).toBeVisible();
    await page.keyboard.press('Escape');
    await more.click();
    await page.locator('.ff-more-menu').getByRole('button', { name: 'Bucket health' }).click();
    await expect(page.locator('.ff-doctor-modal')).toBeVisible();
    expect(await page.locator('.ff-app > [data-ff-host="usage"] .ff-usage-modal, [data-ff-host="usage"] .ff-usage-modal').count()).toBe(1);
    expect(await page.locator('.ff-mobile-more .ff-usage-modal, .ff-mobile-more .ff-doctor-modal').count()).toBe(0);
  });
});

// Terminal (embeds chunk) from the phone More menu: the same nested x-data scope; this failed on master
// ("Could not load this part of the interface") before the loader resolved the outermost root.
test.describe('phone: the More menu, embeds', () => {
  test.use({ viewport: { width: 390, height: 844 } });
  test('opens the Terminal through the embeds chunk', async ({ page }) => {
    await page.route('http://127.0.0.1:1/**', (r) => r.fulfill({ contentType: 'text/html', body: '<p>embed</p>' }));
    await openManager(page, mintTokenWithClaims(EMBED_CLAIMS));
    await page.locator('.ff-mobile-more .ff-more-btn').click();
    await page.locator('.ff-more-menu').getByRole('button', { name: 'Terminal' }).click();
    await expect(page.locator('.ff-term-modal iframe[title="terminal"]')).toBeVisible();
    await expect(page.locator('.ff-toast', { hasText: 'Could not load' })).toHaveCount(0);
    expect(await page.locator('.ff-mobile-more .ff-term-modal').count()).toBe(0);
  });
});

// ── usage / doctor: state resets and in-flight guards ────────────────────────────────────────────
const countReq = (page: Page, re: RegExp, method = 'GET') => {
  const hits: string[] = [];
  page.on('request', (r) => { if (r.method() === method && re.test(r.url())) hits.push(r.url()); });
  return hits;
};
const delayed = (body: unknown, ms = 400) => async (r: any) => { await new Promise((res) => setTimeout(res, ms)); await r.fulfill(json(body)); };

test('usage: a fast double click on "Move to trash" sends one request', async ({ page }) => {
  await page.route('**/api/fm/usage*', (r) => r.fulfill(json(USAGE_BODY)));
  await page.route('**/api/fm/duplicates*', (r) => r.fulfill(json(DUPES_BODY)));
  await page.route('**/api/fm/trash', delayed({ data: { ok: true } }));
  const posts = countReq(page, /\/api\/fm\/trash$/, 'POST');
  await openManager(page, mintToken());
  await page.getByRole('button', { name: 'Storage usage' }).first().click();
  const modal = page.locator('.ff-usage-modal');
  await modal.getByRole('button', { name: 'Find duplicates' }).click();
  await expect(modal.locator('.ff-dupe-group')).toHaveCount(1);
  await modal.locator('.ff-dupe-row').nth(1).getByRole('button', { name: 'Move to trash' }).dblclick();
  await expect(modal.locator('.ff-dupe-group')).toHaveCount(0);
  await page.waitForTimeout(300);
  expect(posts).toHaveLength(1);
});

test('usage: the duplicate result is dropped on every open; findDuplicates ignores a second call while scanning', async ({ page }) => {
  await page.route('**/api/fm/usage*', (r) => r.fulfill(json(USAGE_BODY)));
  await page.route('**/api/fm/duplicates*', delayed(DUPES_BODY));
  const scans = countReq(page, /\/api\/fm\/duplicates\?/);
  await openManager(page, mintToken());
  await page.getByRole('button', { name: 'Storage usage' }).first().click();
  const modal = page.locator('.ff-usage-modal');
  await expect(modal).toBeVisible();
  await vmEval(page, 'vm.findDuplicates(); vm.findDuplicates();');
  await expect(modal.locator('.ff-dupe-group')).toHaveCount(1);
  expect(scans).toHaveLength(1);
  await page.keyboard.press('Escape');
  await page.getByRole('button', { name: 'Storage usage' }).first().click();
  await expect(modal).toBeVisible();
  expect(await page.evaluate(() => (window as any).Alpine.$data(document.querySelector('.ff-app')).dupes)).toBeNull();
  await expect(modal.getByRole('button', { name: 'Find duplicates' })).toBeVisible();
  await expect(modal.locator('.ff-dupe-group')).toHaveCount(0);
});

test('usage: Refresh is debounced to once a minute', async ({ page }) => {
  await page.route('**/api/fm/usage*', (r) => r.fulfill(json(USAGE_BODY)));
  const refreshes = countReq(page, /\/api\/fm\/usage\?.*refresh=true/);
  await openManager(page, mintToken());
  await page.getByRole('button', { name: 'Storage usage' }).first().click();
  const btn = page.locator('.ff-usage-modal').getByRole('button', { name: 'Refresh' });
  await expect(btn).toBeEnabled();
  await btn.click();
  await expect.poll(() => refreshes.length).toBe(1);
  await expect(btn).toBeDisabled();
  await vmEval(page, 'await vm.refreshUsage(); await vm.refreshUsage();');   // the guard, not just the disabled button
  expect(refreshes).toHaveLength(1);
});

test('doctor: the AI test result is dropped on every open; runAiTest ignores a second call while running', async ({ page }) => {
  await page.route('**/api/fm/disk/doctor*', (r) => r.fulfill(json(DOCTOR_BODY)));
  await page.route('**/api/fm/ai/test', delayed({ data: { ok: true, latency_ms: 3 }, error: null }));
  const tests = countReq(page, /\/api\/fm\/ai\/test$/, 'POST');
  await openManager(page, mintToken());
  await vmEval(page, 'await vm.openDoctor();');
  const row = page.locator('.ff-doctor-ai');
  await expect(row).toBeVisible();
  await vmEval(page, 'vm.runAiTest(); vm.runAiTest();');
  await expect(row.locator('.ff-doctor-check.is-ok')).toBeVisible();
  expect(tests).toHaveLength(1);
  await page.keyboard.press('Escape');
  await vmEval(page, 'await vm.openDoctor();');
  await expect(row).toBeVisible();
  expect(await page.evaluate(() => (window as any).Alpine.$data(document.querySelector('.ff-app')).aiTestResult)).toBeNull();
  await expect(row.locator('.ff-doctor-check')).toHaveCount(0);
});

// ── audit (activity log + integrity tools + compliance scorecard) ───────────────────────────────
test('audit: no chunk at boot, one chunk + one list fetch for a double open, the scorecard reuses the chunk', async ({ page }) => {
  const chunks = trackChunks(page);
  const lists = countReq(page, /\/api\/fm\/audit\?/);
  const cards = countReq(page, /\/api\/fm\/compliance\/scorecard/);
  await page.route('**/api/fm/audit?*', (r) => r.fulfill(json(AUDIT_BODY)));
  await page.route('**/api/fm/compliance/scorecard', (r) => r.fulfill(json(SCORE_BODY)));
  await openManager(page, mintTokenWithClaims(AUDIT_ADMIN));
  await page.waitForLoadState('networkidle');
  expect(chunks).toEqual([]);
  expect(await page.locator('[data-ff-host="audit"]').evaluate((e) => e.children.length)).toBe(0);
  await vmEval(page, 'window.__ensure = 0; const o = vm.ensureFeature; vm.ensureFeature = function (...a) { window.__ensure++; return o.apply(this, a); };');

  await page.route('**/ui/audit.min.js*', async (r) => { await new Promise((res) => setTimeout(res, 300)); await r.continue(); });
  const modal = page.locator('.ff-activity-modal');
  await page.getByRole('button', { name: 'Activity' }).first().click();
  await page.getByRole('button', { name: 'Activity' }).first().click({ noWaitAfter: true, force: true });
  await expect(modal).toBeVisible();
  await expect(modal.locator('.ff-activity-table tbody tr')).toHaveCount(1);
  expect(chunks).toHaveLength(1);
  expect(chunks[0]).toMatch(/\/assets\/ui\/audit\.min\.js\?v=[0-9a-f]{10}$/);
  expect(lists).toHaveLength(1);
  expect(await page.evaluate(() => (window as any).__ensure)).toBe(1);
  expect(await page.locator('.ff-activity-modal').count()).toBe(1);

  await page.keyboard.press('Escape');
  await expect(modal).toBeHidden();
  await page.getByRole('button', { name: 'Compliance' }).first().click();
  await expect(page.locator('.ff-compliance-modal')).toBeVisible();
  await expect(page.locator('.ff-compliance-row')).toHaveCount(2);
  expect(chunks).toHaveLength(1);
  expect(cards).toHaveLength(1);
  expect(await page.locator('.ff-compliance-modal').count()).toBe(1);
  await page.keyboard.press('Escape');
  await expect(page.locator('.ff-compliance-modal')).toBeHidden();
  await vmEval(page, 'vm.openComplianceScorecard(); await vm.openComplianceScorecard();');
  await expect(page.locator('.ff-compliance-modal')).toBeVisible();
  await expect.poll(() => cards.length).toBe(2);   // one more read for the double open, not two
  await page.waitForTimeout(200);
  expect(cards).toHaveLength(2);
});

// The panel is bound to the disk it was opened on: the integrity check and the log verification go back to it.
test('audit: a disk switch while the chunk loads keeps the integrity check and "Verify log" on the original disk', async ({ page }) => {
  const calls: { method: string; url: string; disk: string | null; body: any }[] = [];
  await page.route(/\/api\/fm\/(audit|fixity)(\/|\?|$)/, async (r) => {
    const req = r.request();
    const u = new URL(req.url());
    calls.push({ method: req.method(), url: u.pathname, disk: u.searchParams.get('disk'), body: req.method() === 'POST' ? req.postDataJSON() : null });
    if (u.pathname.endsWith('/fixity/check')) return r.fulfill(json({ data: { ok: true, checked: 3, complete: true, baselined: 0, unchanged: 3, changed_explained: [], changed_unexplained: [], missing_explained: [], missing_unexplained: [] }, error: null }));
    if (u.pathname.endsWith('/audit/verify')) return r.fulfill(json({ data: { ok: true, configured: true, entries: 4, chained: 4, unchanged: 0, tampered: [], gaps: 0, forks: 0, head: 'x' }, error: null }));
    if (u.pathname.endsWith('/audit/export')) return r.fulfill({ status: 200, contentType: 'application/x-ndjson', body: '{}\n' });
    return r.fulfill(json(AUDIT_BODY));
  });
  await openManager(page, mintTokenWithClaims(AUDIT_ADMIN));
  await page.waitForLoadState('networkidle');
  await page.route('**/ui/audit.min.js*', async (r) => { await new Promise((res) => setTimeout(res, 500)); await r.continue(); });
  await vmEval(page, "vm.currentDisk = 'orig'; vm.openActivity(); setTimeout(() => { vm.currentDisk = 'other'; }, 100);");
  const modal = page.locator('.ff-activity-modal');
  await expect(modal.locator('.ff-activity-table tbody tr')).toHaveCount(1);
  await modal.getByRole('button', { name: 'Integrity check' }).click();
  await expect(modal.locator('.ff-integrity')).toContainText('3');
  await modal.getByRole('button', { name: 'Verify log' }).click();
  await expect(modal.locator('.ff-integrity')).toContainText('Log intact');
  await modal.getByRole('button', { name: 'Export NDJSON' }).click();
  await expect.poll(() => calls.some((c) => c.url.endsWith('/audit/export'))).toBe(true);
  expect(calls.find((c) => c.url.endsWith('/fixity/check'))!.body).toEqual({ disk: 'orig' });
  expect(calls.find((c) => c.url.endsWith('/audit/verify'))!.disk).toBe('orig');
  // a re-open after the switch binds the panel to the disk it is opened on NOW
  await page.keyboard.press('Escape');
  await vmEval(page, 'await vm.openActivity();');
  await modal.getByRole('button', { name: 'Integrity check' }).click();
  await expect.poll(() => calls.filter((c) => c.url.endsWith('/fixity/check')).length).toBe(2);
  expect(calls.filter((c) => c.url.endsWith('/fixity/check'))[1].body).toEqual({ disk: 'other' });
});

test('audit: a second click while the chunk loads opens once; runFixity / verifyChain / export ignore a second call in flight', async ({ page }) => {
  const posts = countReq(page, /\/api\/fm\/fixity\/check$/, 'POST');
  const verifies = countReq(page, /\/api\/fm\/audit\/verify\?/);
  const exports = countReq(page, /\/api\/fm\/audit\/export\?/);
  const lists = countReq(page, /\/api\/fm\/audit\?/);
  await page.route('**/api/fm/audit?*', (r) => r.fulfill(json(AUDIT_BODY)));
  await page.route('**/api/fm/fixity/check', delayed({ data: { ok: true, checked: 1, complete: true, changed_unexplained: [], missing_unexplained: [] }, error: null }));
  await page.route('**/api/fm/audit/verify*', delayed({ data: { ok: true, chained: 1, tampered: [], gaps: 0 }, error: null }));
  await page.route('**/api/fm/audit/export*', async (r) => { await new Promise((res) => setTimeout(res, 400)); await r.fulfill({ status: 200, contentType: 'application/x-ndjson', body: '{}\n' }); });
  await openManager(page, mintTokenWithClaims(AUDIT_ADMIN));
  await page.route('**/ui/audit.min.js*', async (r) => { await new Promise((res) => setTimeout(res, 300)); await r.continue(); });
  await vmEval(page, 'vm.openActivity(); vm.openActivity(); await vm.openActivity();');
  await expect(page.locator('.ff-activity-modal')).toBeVisible();
  expect(await page.locator('.ff-activity-modal').count()).toBe(1);
  await expect(page.locator('.ff-activity-table tbody tr')).toHaveCount(1);
  expect(lists).toHaveLength(1);
  await vmEval(page, 'vm.runFixity(); vm.runFixity(); vm.verifyChain(); vm.verifyChain(); vm.downloadAuditExport("csv"); vm.downloadAuditExport("csv");');
  await expect(page.locator('.ff-integrity')).toContainText('Log intact');
  await expect.poll(() => exports.length).toBe(1);
  await page.waitForTimeout(500);
  expect(posts).toHaveLength(1);
  expect(verifies).toHaveLength(1);
  expect(exports).toHaveLength(1);
});

test.describe('phone: the More menu, audit', () => {
  test.use({ viewport: { width: 390, height: 844 } });
  test('opens the Activity log and the Compliance scorecard through the chunk (hosts of the app root)', async ({ page }) => {
    await page.route('**/api/fm/audit?*', (r) => r.fulfill(json(AUDIT_BODY)));
    await page.route('**/api/fm/compliance/scorecard', (r) => r.fulfill(json(SCORE_BODY)));
    await openManager(page, mintTokenWithClaims(AUDIT_ADMIN));
    const more = page.locator('.ff-mobile-more .ff-more-btn');
    await more.click();
    await page.locator('.ff-more-menu').getByRole('button', { name: 'Activity', exact: true }).click();
    await expect(page.locator('.ff-activity-modal')).toBeVisible();
    await expect(page.locator('.ff-activity-table tbody tr')).toHaveCount(1);
    await page.keyboard.press('Escape');
    await expect(page.locator('.ff-activity-modal')).toBeHidden();
    await more.click();
    await page.locator('.ff-more-menu').getByRole('button', { name: 'Compliance', exact: true }).click();
    await expect(page.locator('.ff-compliance-modal')).toBeVisible();
    expect(await page.locator('.ff-mobile-more .ff-activity-modal, .ff-mobile-more .ff-compliance-modal').count()).toBe(0);
    await expect(page.locator('.ff-toast', { hasText: 'Could not load' })).toHaveCount(0);
  });
});

// ── trash + versions ─────────────────────────────────────────────────────────────────────────────
// Deleting a file is a soft-delete (POST /trash) and lives in core: it must never fetch the panel.
test('trash: deleting a file does not load the chunk; the panel loads once for a double open and is reused', async ({ page }) => {
  const chunks = trackChunks(page);
  const lists = countReq(page, /\/api\/fm\/trash\/list\?/);
  const trashes = countReq(page, /\/api\/fm\/trash$/, 'POST');
  await page.route('**/api/fm/trash/list*', (r) => r.fulfill(json(TRASH_BODY)));
  // the soft-delete is NOT mocked: the real server trashes the file, so the card really leaves the list
  await openManager(page, mintToken());
  await page.waitForLoadState('networkidle');
  expect(chunks).toEqual([]);
  expect(await page.locator('[data-ff-host="trash"]').evaluate((e) => e.children.length)).toBe(0);
  expect(await page.locator('[data-ff-host="versions"]').evaluate((e) => e.children.length)).toBe(0);

  // the real delete path (toolbar / confirm), through the first file card
  const folder = `pw-lz-trash-${Date.now()}`;
  await createFolder(page, page, folder);
  await enterFolder(page, folder);
  const fname = `lz-${Date.now()}.png`;
  await uploadFile(page, pngFile(fname));
  const card = cardByName(page, fname);
  await expect(card).toBeVisible({ timeout: 15_000 });
  await card.click();
  await page.locator('.ff-toolbar-context .tb-btn.danger').click();
  await page.locator('.ff-confirm-box .ff-btn-danger').click();
  await expect(card).toHaveCount(0, { timeout: 15_000 });
  expect(trashes.length).toBeGreaterThanOrEqual(1);
  expect(chunks).toEqual([]);   // soft-delete must not load the panel
  expect(lists).toHaveLength(0);

  await vmEval(page, 'window.__ensure = 0; const o = vm.ensureFeature; vm.ensureFeature = function (...a) { window.__ensure++; return o.apply(this, a); };');
  await page.route('**/ui/trash.min.js*', async (r) => { await new Promise((res) => setTimeout(res, 300)); await r.continue(); });
  const trigger = page.getByRole('button', { name: 'Trash', exact: true });
  await trigger.click();
  await trigger.click({ noWaitAfter: true, force: true });
  const modal = page.locator('.ff-trash-modal');
  await expect(modal).toBeVisible();
  await expect(modal.locator('.ff-activity-table tbody tr')).toHaveCount(2);
  expect(chunks).toHaveLength(1);
  expect(chunks[0]).toMatch(/\/assets\/ui\/trash\.min\.js\?v=[0-9a-f]{10}$/);
  expect(lists).toHaveLength(1);
  expect(await page.evaluate(() => (window as any).__ensure)).toBe(1);
  expect(await page.locator('.ff-trash-modal').count()).toBe(1);

  await page.keyboard.press('Escape');
  await expect(modal).toBeHidden();
  await trigger.click();
  await expect(modal).toBeVisible();
  expect(chunks).toHaveLength(1);
  await expect.poll(() => lists.length).toBe(2);   // each open re-reads, as before
  expect(await page.locator('.ff-trash-modal').count()).toBe(1);
});

test('versions: no chunk at boot, one chunk + one list fetch for a double open, a later open reuses the chunk', async ({ page }) => {
  const chunks = trackChunks(page);
  const lists = countReq(page, /\/api\/fm\/versions\?/);
  await page.route('**/api/fm/versions?*', (r) => r.fulfill(json(VERSIONS_BODY)));
  await openManager(page, mintToken());
  await page.waitForLoadState('networkidle');
  expect(chunks).toEqual([]);
  await vmEval(page, 'window.__ensure = 0; const o = vm.ensureFeature; vm.ensureFeature = function (...a) { window.__ensure++; return o.apply(this, a); };');
  await page.route('**/ui/versions.min.js*', async (r) => { await new Promise((res) => setTimeout(res, 300)); await r.continue(); });
  await vmEval(page, `const f = ${VERSION_FILE}; vm.openVersionHistory(f); await vm.openVersionHistory(f);`);
  const modal = page.locator('.ff-versions-modal');
  await expect(modal.locator('.ff-activity-table tbody tr')).toHaveCount(2);
  expect(chunks).toHaveLength(1);
  expect(chunks[0]).toMatch(/\/assets\/ui\/versions\.min\.js\?v=[0-9a-f]{10}$/);
  expect(lists).toHaveLength(1);
  expect(await page.evaluate(() => (window as any).__ensure)).toBe(1);
  expect(await page.locator('.ff-versions-modal').count()).toBe(1);

  await page.keyboard.press('Escape');
  await expect(modal).toBeHidden();
  await vmEval(page, `await vm.openVersionHistory(${VERSION_FILE});`);
  await expect(modal).toBeVisible();
  expect(chunks).toHaveLength(1);
  await expect.poll(() => lists.length).toBe(2);
});

test('versions: the stub is a no-op for a folder or nothing (no chunk, no request, no panel)', async ({ page }) => {
  const chunks = trackChunks(page);
  const lists = countReq(page, /\/api\/fm\/versions\?/);
  await openManager(page, mintToken());
  await page.waitForLoadState('networkidle');
  await vmEval(page, "await vm.openVersionHistory(null); await vm.openVersionHistory(undefined); await vm.openVersionHistory({ key: 'docs', name: 'docs', type: 'dir' });");
  await page.waitForTimeout(200);
  expect(chunks).toEqual([]);
  expect(lists).toHaveLength(0);
  expect(await vmEval(page, 'return vm.showVersions;')).toBe(false);
});

// The disk (and the file) are read at click time: neither a disk switch nor another selection while the
// chunk loads may redirect the list, a restore, a purge or "Empty trash".
test('trash: a disk switch while the chunk loads keeps the list, Restore, Delete forever and Empty on the original disk', async ({ page }) => {
  const calls: { method: string; url: string; disk: string | null; body: any }[] = [];
  await page.route(/\/api\/fm\/trash\/(list|restore|purge|empty)(\?|$)/, async (r) => {
    const req = r.request();
    const u = new URL(req.url());
    calls.push({ method: req.method(), url: u.pathname, disk: u.searchParams.get('disk'), body: req.method() === 'POST' ? req.postDataJSON() : null });
    await r.fulfill(json(u.pathname.endsWith('/list') ? TRASH_BODY : { data: { key: 'docs/old.txt' }, error: null }));
  });
  await openManager(page, mintToken());
  await page.waitForLoadState('networkidle');
  page.on('dialog', (d) => d.accept());     // Delete forever and Empty trash ask first
  await page.route('**/ui/trash.min.js*', async (r) => { await new Promise((res) => setTimeout(res, 500)); await r.continue(); });
  await vmEval(page, "vm.currentDisk = 'orig'; vm.openTrash(); setTimeout(() => { vm.currentDisk = 'other'; }, 100);");
  const modal = page.locator('.ff-trash-modal');
  await expect(modal.locator('.ff-activity-table tbody tr')).toHaveCount(2);
  expect(calls.find((c) => c.url.endsWith('/list'))!.disk).toBe('orig');
  const rows = modal.locator('.ff-activity-table tbody tr');
  // Each action ends with a re-read that hides the table and disables "Empty trash". A click landing
  // as that happens is dropped, so wait for the re-read itself, not just for the POST being sent.
  const reread = async (n: number) => {
    await expect.poll(() => calls.filter((c) => c.url.endsWith('/list')).length).toBe(n);
    await expect(modal.getByRole('button', { name: 'Empty trash' })).toBeEnabled();
  };
  await rows.nth(0).getByRole('button', { name: 'Restore' }).click();
  await expect.poll(() => calls.some((c) => c.url.endsWith('/restore'))).toBe(true);
  await reread(2);
  await rows.nth(1).getByRole('button', { name: 'Delete forever' }).click();
  await expect.poll(() => calls.some((c) => c.url.endsWith('/purge'))).toBe(true);
  await reread(3);
  await modal.getByRole('button', { name: 'Empty trash' }).click();
  await expect.poll(() => calls.some((c) => c.url.endsWith('/empty'))).toBe(true);
  expect(calls.find((c) => c.url.endsWith('/restore'))!.body).toEqual({ disk: 'orig', trash_id: 't1' });
  expect(calls.find((c) => c.url.endsWith('/purge'))!.body).toEqual({ disk: 'orig', trash_id: 't2' });
  expect(calls.find((c) => c.url.endsWith('/empty'))!.body).toEqual({ disk: 'orig' });
  // every re-read after an action stays on the panel's disk too
  expect(calls.filter((c) => c.url.endsWith('/list')).every((c) => c.disk === 'orig')).toBe(true);
  // a re-open after the switch binds the panel to the disk it is opened on NOW
  await page.keyboard.press('Escape');
  await vmEval(page, 'await vm.openTrash();');
  expect(calls.filter((c) => c.url.endsWith('/list')).pop()!.disk).toBe('other');
});

test('versions: a disk switch or another selection while the chunk loads keeps the list and Restore on the original disk and file', async ({ page }) => {
  const calls: { method: string; url: string; disk: string | null; path: string | null; body: any }[] = [];
  await page.route(/\/api\/fm\/versions(\/restore)?(\?|$)/, async (r) => {
    const req = r.request();
    const u = new URL(req.url());
    calls.push({ method: req.method(), url: u.pathname, disk: u.searchParams.get('disk'), path: u.searchParams.get('path'), body: req.method() === 'POST' ? req.postDataJSON() : null });
    await r.fulfill(json(u.pathname.endsWith('/restore') ? { data: { restored: true }, error: null } : VERSIONS_BODY));
  });
  await openManager(page, mintToken());
  await page.waitForLoadState('networkidle');
  page.on('dialog', (d) => d.accept());
  await page.route('**/ui/versions.min.js*', async (r) => { await new Promise((res) => setTimeout(res, 500)); await r.continue(); });
  await vmEval(page, `vm.currentDisk = 'orig'; vm.openVersionHistory(${VERSION_FILE});
    setTimeout(() => { vm.currentDisk = 'other'; vm.detailFile = { key: 'zzz.txt', name: 'zzz.txt', type: 'file' }; vm.selected = ['zzz.txt']; }, 100);`);
  const modal = page.locator('.ff-versions-modal');
  await expect(modal.locator('.ff-activity-table tbody tr')).toHaveCount(2);
  const list = calls.find((c) => c.url.endsWith('/versions'))!;
  expect([list.disk, list.path]).toEqual(['orig', 'docs/a.txt']);
  await modal.locator('.ff-activity-table tbody tr').first().getByRole('button', { name: 'Restore' }).click();
  await expect.poll(() => calls.some((c) => c.url.endsWith('/restore'))).toBe(true);
  expect(calls.find((c) => c.url.endsWith('/restore'))!.body).toEqual({ disk: 'orig', path: 'docs/a.txt', version_id: 'v1' });
  await expect.poll(() => calls.filter((c) => c.url.endsWith('/versions')).length).toBe(2);
  const reread = calls.filter((c) => c.url.endsWith('/versions'))[1];
  expect([reread.disk, reread.path]).toEqual(['orig', 'docs/a.txt']);
});

// A request held until release(): nothing answers (and nothing re-renders) while the clicks land.
const held = () => { let release!: () => void; const gate = new Promise<void>((r) => { release = r; }); return { gate, release }; };
const holdRoute = async (page: Page, url: string | RegExp, body: unknown) => {
  const h = held();
  await page.route(url, async (r) => { await h.gate; await r.fulfill(json(body)); });
  return h;
};

test('trash / versions: a second click while the chunk loads opens once; Restore, Delete forever, Empty and version Restore ignore a second click in flight', async ({ page }) => {
  const posts = { restore: countReq(page, /\/api\/fm\/trash\/restore$/, 'POST'), purge: countReq(page, /\/api\/fm\/trash\/purge$/, 'POST'),
    empty: countReq(page, /\/api\/fm\/trash\/empty$/, 'POST'), vrestore: countReq(page, /\/api\/fm\/versions\/restore$/, 'POST') };
  const lists = countReq(page, /\/api\/fm\/trash\/list\?/);
  await page.route('**/api/fm/trash/list*', (r) => r.fulfill(json(TRASH_BODY)));
  const restore = await holdRoute(page, '**/api/fm/trash/restore', { data: { key: 'x' }, error: null });
  const purge = await holdRoute(page, '**/api/fm/trash/purge', { data: { ok: true }, error: null });
  const empty = await holdRoute(page, '**/api/fm/trash/empty', { data: { ok: true }, error: null });
  await page.route('**/api/fm/versions?*', (r) => r.fulfill(json(VERSIONS_BODY)));
  const vrestore = await holdRoute(page, '**/api/fm/versions/restore', { data: { restored: true }, error: null });
  await openManager(page, mintToken());
  page.on('dialog', (d) => d.accept());
  await page.route('**/ui/trash.min.js*', async (r) => { await new Promise((res) => setTimeout(res, 300)); await r.continue(); });
  await vmEval(page, 'vm.openTrash(); vm.openTrash(); await vm.openTrash();');
  const modal = page.locator('.ff-trash-modal');
  await expect(modal.locator('.ff-activity-table tbody tr')).toHaveCount(2);
  expect(await page.locator('.ff-trash-modal').count()).toBe(1);
  expect(lists).toHaveLength(1);
  const rows = modal.locator('.ff-activity-table tbody tr');
  const twice = async (b: ReturnType<typeof rows.getByRole>) => { await b.click(); await b.click(); };
  await twice(rows.nth(0).getByRole('button', { name: 'Restore' }));
  await twice(rows.nth(1).getByRole('button', { name: 'Delete forever' }));
  await twice(modal.getByRole('button', { name: 'Empty trash' }));
  await page.waitForTimeout(200);
  expect([posts.restore.length, posts.purge.length, posts.empty.length]).toEqual([1, 1, 1]);
  restore.release(); purge.release(); empty.release();
  await expect.poll(() => vmEval(page, 'return Object.keys(vm._trashBusy).length;')).toBe(0);
  await page.keyboard.press('Escape');

  await vmEval(page, `await vm.openVersionHistory(${VERSION_FILE});`);
  const vrow = page.locator('.ff-versions-modal .ff-activity-table tbody tr').first();
  await expect(vrow).toBeVisible();
  await twice(vrow.getByRole('button', { name: 'Restore' }));
  await page.waitForTimeout(200);
  expect(posts.vrestore).toHaveLength(1);
  vrestore.release();
});

// The guards are per row, not one shared flag: a restore in flight must not swallow the next row's.
test('trash / versions: a request in flight for one row does not block the same action on another row', async ({ page }) => {
  const sent: { url: string; body: any }[] = [];
  await page.route('**/api/fm/trash/list*', (r) => r.fulfill(json(TRASH_BODY)));
  await page.route('**/api/fm/versions?*', (r) => r.fulfill(json(VERSIONS_BODY)));
  const h = held();
  await page.route(/\/api\/fm\/(trash\/(restore|purge)|versions\/restore)$/, async (r) => {
    sent.push({ url: new URL(r.request().url()).pathname, body: r.request().postDataJSON() });
    await h.gate;
    await r.fulfill(json({ data: { ok: true }, error: null }));
  });
  await openManager(page, mintToken());
  page.on('dialog', (d) => d.accept());
  await vmEval(page, 'await vm.openTrash();');
  const rows = page.locator('.ff-trash-modal .ff-activity-table tbody tr');
  await expect(rows).toHaveCount(2);
  for (const name of ['Restore', 'Delete forever']) for (const n of [0, 1]) await rows.nth(n).getByRole('button', { name }).click();
  await expect.poll(() => sent.length).toBe(4);
  expect(sent.map((c) => c.body.trash_id)).toEqual(['t1', 't2', 't1', 't2']);
  await page.keyboard.press('Escape');

  await vmEval(page, `await vm.openVersionHistory(${VERSION_FILE});`);
  const vrows = page.locator('.ff-versions-modal .ff-activity-table tbody tr');
  await expect(vrows).toHaveCount(2);
  for (const n of [0, 1]) await vrows.nth(n).getByRole('button', { name: 'Restore' }).click();
  await expect.poll(() => sent.length).toBe(6);
  expect(sent.slice(4).map((c) => c.body.version_id)).toEqual(['v1', 'v2']);
  h.release();
});

test.describe('phone: the More menu, trash', () => {
  test.use({ viewport: { width: 390, height: 844 } });
  test('opens the Trash panel through the chunk (host of the app root, not the More menu scope)', async ({ page }) => {
    await page.route('**/api/fm/trash/list*', (r) => r.fulfill(json(TRASH_BODY)));
    const chunks = trackChunks(page);
    await openManager(page, mintToken());
    await page.locator('.ff-mobile-more .ff-more-btn').click();
    await page.locator('.ff-more-menu').getByRole('button', { name: 'Trash', exact: true }).click();
    await expect(page.locator('.ff-trash-modal')).toBeVisible();
    await expect(page.locator('.ff-trash-modal .ff-activity-table tbody tr')).toHaveCount(2);
    expect(chunks).toHaveLength(1);
    expect(await page.locator('.ff-mobile-more .ff-trash-modal').count()).toBe(0);
    await page.keyboard.press('Escape');
    await expect(page.locator('.ff-trash-modal')).toBeHidden();
    await expect(page.locator('.ff-toast', { hasText: 'Could not load' })).toHaveCount(0);
  });
});
