import { test, expect, type Page } from '@playwright/test';
import { mintTokenWithClaims, openManager, cardByName } from './helpers';

/**
 * The translation split: the page carries the boot strings only, and each lazy chunk's
 * namespaces (assets/src/lib/namespaces.js) are fetched with it from
 * /api/fm/lang/{locale}?ns=. Every chunk is opened cold here in Arabic (RTL), and every
 * t() that finds no string is recorded: a raw translation key must never be painted.
 */
const json = (b: unknown, status = 200) => ({ status, contentType: 'application/json', body: JSON.stringify(b) });
const ok = (data: unknown) => json({ data, error: null });

const CLAIMS = {
  perms: ['read', 'write', 'delete', 'audit'], disks: ['local', 's3'],
  allow_ai_vision: true, allow_ocr: true, allow_virus_scan: true, allow_backup: true, allow_legal_hold: true,
  allow_share: true, allow_intake: true, allow_versioning: true, allow_code_edit: true, allow_url_import: true,
  allow_audit_export: true, allow_optimize: true,
  retention_rules: [{ path: 'tmp', days: 30, action: 'delete' }],
  esign_url: 'http://127.0.0.1:1/__esign', pdf_tools_url: 'http://127.0.0.1:1/__pdf',
};

const ITEMS = [
  { key: 'docs', name: 'docs', type: 'dir' },
  { key: 'a.png', name: 'a.png', type: 'file', size: 5, modified: 1700000000, url: '/__files/a.png' },
  { key: 'a.conf', name: 'a.conf', type: 'file', size: 5, modified: 1700000000, url: '/__files/a.conf' },
];

const app = "window.Alpine.$data(document.querySelector('.ff-app'))";
const run = (page: Page, js: string) => page.evaluate(`(async () => { const vm = ${app}; ${js} })()`);
const FILE = 'vm.files.find((f) => f.key === "a.png")';

// How each chunk is opened, and the element of its host that shows it.
const CHUNKS: { chunk: string; open: string; shows?: string }[] = [
  { chunk: 'about', open: 'await vm.openAbout();' },
  { chunk: 'audit', open: 'await vm.openActivity();' },
  { chunk: 'audit', open: 'await vm.openComplianceScorecard();' },
  { chunk: 'chmod', open: `vm.diskDriver = 'sftp'; await vm.openChmod(${FILE});` },
  { chunk: 'crop', open: `vm.detailFile = ${FILE}; await vm.openImageTab('crop');`, shows: '*' },
  { chunk: 'doctor', open: 'await vm.openDoctor();' },
  { chunk: 'editor', open: 'await vm.openEditor(vm.files.find((f) => f.key === "a.conf"));' },
  { chunk: 'embeds', open: 'await vm.openPdfTools();' },
  { chunk: 'legal-hold', open: `await vm.openLegalHold(${FILE});` },
  { chunk: 'link-create', open: `vm.detailFile = ${FILE}; await vm.openLinkModal('share');` },
  { chunk: 'links', open: 'await vm.openLinks();' },
  { chunk: 'mod-ai-vision', open: `await vm.openModule('ai-vision', ${FILE});` },
  { chunk: 'mod-backup', open: `await vm.openModule('backup', { key: 'docs', name: 'docs', type: 'dir' });` },
  { chunk: 'mod-ocr', open: `await vm.openModule('ocr', ${FILE});` },
  { chunk: 'mod-virus', open: `await vm.openModule('virus-scan', ${FILE});` },
  { chunk: 'retention', open: 'await vm.openRetention();' },
  { chunk: 'trash', open: 'await vm.openTrash();' },
  { chunk: 'url-import', open: 'await vm.openUrlImport();' },
  { chunk: 'usage', open: 'await vm.openUsage();' },
  { chunk: 'versions', open: `await vm.openVersionHistory(${FILE});` },
  { chunk: 'watermark', open: `vm.detailFile = ${FILE}; await vm.openImageTab('watermark');`, shows: '*' },
];

async function mockApi(page: Page) {
  // Everything a panel asks on opening: enough shape to render its empty state.
  await page.route(/\/api\/fm\/(?!lang)/, (r) => r.fulfill(ok({ items: [], links: [], intakes: [], versions: [], entries: [], holds: [], checks: [], summary: 'ok' })));
  await page.route('**/api/fm/list*', (r) => r.fulfill(ok({ items: ITEMS, next_cursor: null, total: ITEMS.length, disk_driver: 'sftp' })));
}

/** Record every key t() could not resolve from now on. */
const watchKeys = (page: Page) => run(page, `
  const raw = window.Alpine.raw(window.Alpine.closestDataStack(document.querySelector('.ff-app'))[0]);
  const t = raw.t;
  window.__missed = [];
  raw.t = function (key, vars) { const out = t.call(this, key, vars); if (out === key) window.__missed.push(key); return out; };
`);

/** Raw keys on the page (hidden elements included) plus the recorded misses. */
const rawKeys = (page: Page) => page.evaluate(`(() => {
  const vm = ${app};
  const ns = new Set(['common', 'error', 'links', 'audit', 'intake', 'share', 'notify', 'license', 'usage', 'versions', 'trash',
    'doctor', 'ai_test', 'ocr', 'virus', 'backup', 'aivision', 'legal_hold', 'retention', 'compliance', 'watermark', 'crop',
    'editor', 'import', 'toolbar', 'sidebar', 'folder', 'file', 'upload', 'metadata', 'duration', 'optimize', 'zip']);
  const found = [...(window.__missed || [])];
  const check = (s) => { const v = (s || '').trim(); const m = /^([a-z_]+)\\.[a-z0-9_]+(\\.[a-z0-9_]+)*$/.exec(v); if (m && ns.has(m[1])) found.push(v); };
  const root = document.querySelector('.ff-app');
  const walk = document.createTreeWalker(root, NodeFilter.SHOW_TEXT);
  while (walk.nextNode()) check(walk.currentNode.textContent);
  for (const el of root.querySelectorAll('[title], [placeholder], [aria-label]')) {
    check(el.getAttribute('title')); check(el.getAttribute('placeholder')); check(el.getAttribute('aria-label'));
  }
  return [...new Set(found)];
})()`);

async function boot(page: Page, locale: string) {
  await mockApi(page);
  await openManager(page, mintTokenWithClaims(CLAIMS));
  await expect(cardByName(page, 'a.png')).toBeVisible();
  await watchKeys(page);
  if (locale !== 'en') {
    await run(page, `await vm.switchLocale('${locale}');`);
    await expect(page.locator('html')).toHaveAttribute('lang', locale);
  }
}

function langRequests(page: Page): string[] {
  const urls: string[] = [];
  page.on('request', (r) => { if (r.url().includes('/api/fm/lang')) urls.push(decodeURIComponent(r.url())); });
  return urls;
}

test('every chunk has a cold opening here', async ({ page }) => {
  await page.goto('/public/index.html?disk=local');
  const { readdirSync } = await import('node:fs');
  const { fileURLToPath } = await import('node:url');
  const features = readdirSync(fileURLToPath(new URL('../../assets/src/features', import.meta.url)));
  // large-upload has no panel and no namespace of its own; zip-optimize renders nothing.
  expect([...new Set(CHUNKS.map((c) => c.chunk)), 'large-upload', 'zip-optimize'].sort()).toEqual(features.sort());
});

for (const c of CHUNKS) {
  test(`ar: ${c.chunk} opens cold with no raw key (${c.open.split('await vm.')[1].split('(')[0]})`, async ({ page }) => {
    await boot(page, 'ar');
    const langs = langRequests(page);
    await run(page, c.open);
    await expect(page.locator(`[data-ff-host="${c.chunk}"] ${c.shows || '[role="dialog"]'}`).filter({ visible: true }).first()).toBeVisible();
    await expect(page.locator('html')).toHaveAttribute('dir', 'rtl');
    await page.waitForLoadState('networkidle');
    expect(await rawKeys(page)).toEqual([]);
    for (const u of langs) expect(u).toMatch(/\/api\/fm\/lang\/ar\?ns=[a-z_,]+$/);
    await expect(page.locator('.ff-toast', { hasText: 'تعذر تحميل' })).toHaveCount(0);
  });
}

test('the page carries the boot strings only, and a panel adds its own', async ({ page }) => {
  const langs = langRequests(page);
  await boot(page, 'en');
  const state = () => run(page, "return [vm._messages._meta.partial, Object.keys(vm._messages.audit), 'notify' in vm._messages];");
  expect(await state()).toEqual([true, ['title'], false]);
  expect(langs).toEqual([]);

  await run(page, 'await vm.openLinks();');
  await expect(page.locator('[data-ff-host="links"] [role="dialog"]')).toBeVisible();
  expect(langs).toHaveLength(1);
  expect(langs[0]).toMatch(/\/api\/fm\/lang\/en\?ns=intake,links,notify,share$/);
  // The second panel using them asks for nothing.
  await run(page, `vm.detailFile = ${FILE}; await vm.openLinkModal('share');`);
  expect(langs).toHaveLength(1);
});

test('a failed namespace fetch toasts, renders nothing, and the next click retries', async ({ page }) => {
  await boot(page, 'en');
  const dlg = page.locator('[data-ff-host="trash"] [role="dialog"]');
  const nsUrl = /\/api\/fm\/lang\/[a-z]+\?ns=/;
  for (const answer of [
    (r: any) => r.abort('failed'),
    (r: any) => r.fulfill(json({ data: null, error: 'boom' }, 500)),
    (r: any) => r.fulfill(ok({ locale: 'en', dir: 'ltr', messages: { _meta: { partial: true } } })),
  ]) {
    await page.route(nsUrl, answer);
    await run(page, 'await vm.openTrash();');
    await expect(page.locator('.ff-toast')).toContainText('Could not load this part of the interface');
    expect(await dlg.count()).toBe(0);
    expect(await rawKeys(page)).toEqual([]);
    await page.unroute(nsUrl);
  }
  await run(page, 'await vm.openTrash();');
  await expect(dlg).toBeVisible();
  expect(await rawKeys(page)).toEqual([]);
});

test('switching language keeps what was fetched, also for a panel opened during the switch', async ({ page }) => {
  await boot(page, 'en');
  await run(page, 'await vm.openTrash();');
  const trash = page.locator('[data-ff-host="trash"] [role="dialog"]');
  await expect(trash).toBeVisible();

  // The switch is held while the Links panel loads its namespaces in the old language.
  let release!: () => void;
  const gate = new Promise<void>((r) => { release = r; });
  await page.route(/\/api\/fm\/lang\/vi\?ns=/, async (r) => { await gate; await r.continue(); });
  await run(page, "window.__switch = vm.switchLocale('vi');");
  await run(page, 'await vm.openLinks();');
  await expect(page.locator('[data-ff-host="links"] [role="dialog"]')).toBeVisible();
  release();
  await run(page, 'await window.__switch;');

  expect(await run(page, "return [vm.locale, vm.t('notify.ui.test_btn') !== 'notify.ui.test_btn', vm.t('trash.restore') !== 'trash.restore'];")).toEqual(['vi', true, true]);
  await expect(page.locator('[data-ff-host="links"]')).toContainText('Liên kết');
  expect(await rawKeys(page)).toEqual([]);
});

test('the newest of two language switches wins', async ({ page }) => {
  await boot(page, 'en');
  await page.route(/\/api\/fm\/lang\/vi\?/, async (r) => { await new Promise((res) => setTimeout(res, 500)); await r.continue(); });
  await run(page, "const a = vm.switchLocale('vi'); const b = vm.switchLocale('ar'); await Promise.all([a, b]);");
  expect(await run(page, 'return [vm.locale, vm.direction];')).toEqual(['ar', 'rtl']);
  await run(page, "const a = vm.switchLocale('vi'); const b = vm.switchLocale('ar'); await Promise.all([a, b]);");
  expect(await run(page, 'return vm.locale;')).toEqual('ar');
});

test('a server that ignores ?ns= answers the whole file, and the panel still opens', async ({ page }) => {
  await boot(page, 'en');
  await page.route(/\/api\/fm\/lang\/[a-z]+\?ns=/, async (r) => {
    await r.fulfill({ response: await r.fetch({ url: r.request().url().split('?')[0] }) });
  });
  await run(page, 'await vm.openTrash();');
  await expect(page.locator('[data-ff-host="trash"] [role="dialog"]')).toBeVisible();
  expect(await run(page, 'return !!vm._messages._meta.partial;')).toBe(false);
  expect(await rawKeys(page)).toEqual([]);
});

test('FM_CONFIG locale inside the embed: labels and a cold panel are translated', async ({ page }) => {
  await mockApi(page);
  const token = mintTokenWithClaims(CLAIMS);
  const host = `<!doctype html><html><body>
    <iframe id="fm" src="/public/index.html" style="width:1100px;height:700px;border:0"></iframe>
    <script>
      window.addEventListener('message', function (e) {
        var m = e.data; if (!m || m.source !== 'fluxfiles' || m.type !== 'FM_READY') return;
        document.getElementById('fm').contentWindow.postMessage({
          source: 'fluxfiles', type: 'FM_CONFIG', v: 1, id: 'host-1',
          payload: { token: ${JSON.stringify(token)}, disk: 'local', endpoint: location.origin, locale: 'ar' }
        }, '*');
      });
    </script>
  </body></html>`;
  await page.route('**/__locale_split_host', (route) => route.fulfill({ contentType: 'text/html', body: host }));
  await page.goto('/__locale_split_host');
  const frame = page.frameLocator('#fm');
  await expect(frame.locator('html')).toHaveAttribute('dir', 'rtl');
  await expect(cardByName(frame, 'a.png')).toBeVisible();
  const inner = page.frame({ url: /public\/index\.html/ })!;
  await inner.evaluate(`(async () => { await ${app}.openTrash(); })()`);
  await expect(frame.locator('[data-ff-host="trash"] [role="dialog"]')).toContainText('سلة');
});

test('the lang route validates ns and is revalidated on every use', async ({ request }) => {
  const res = await request.get('/api/fm/lang/ar?ns=trash,unknown_name');
  expect(res.headers()['cache-control']).toContain('no-cache');
  const body = await res.json();
  expect(Object.keys(body.data.messages)).toEqual(['trash', '_meta']);
  expect(body.data.dir).toBe('rtl');
  for (const bad of ['ns=', 'ns=../en', 'ns=a,,b', 'ns[]=trash', `ns=${'a'.repeat(40)}`]) {
    expect((await request.get(`/api/fm/lang/en?${bad}`)).status(), bad).toBe(400);
  }
  expect((await request.get('/api/fm/lang/xx?ns=trash')).status()).toBe(404);
});
