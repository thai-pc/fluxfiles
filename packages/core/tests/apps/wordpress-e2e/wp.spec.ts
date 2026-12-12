import { test, expect, type Page } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import { dirname } from 'node:path';
import { fileURLToPath } from 'node:url';
import { pngFile, largePngFile, cardByName, uploadFile } from '../e2e/helpers';

const BASE = 'http://localhost:8888';

// wp-env's default admin credentials. WP login can need a second attempt (the
// test cookie / redirect timing), so submit and confirm via the admin bar rather
// than a strict URL match.
async function loginAdmin(page: Page) {
  for (let attempt = 0; attempt < 2; attempt++) {
    await page.goto(`${BASE}/wp-login.php`, { waitUntil: 'domcontentloaded' });
    if (await page.locator('#wpadminbar').count()) return; // already authenticated
    await page.fill('#user_login', 'admin');
    await page.fill('#user_pass', 'password');
    await Promise.all([
      page.waitForLoadState('domcontentloaded'),
      page.click('#wp-submit'),
    ]);
    await page.goto(`${BASE}/wp-admin/`, { waitUntil: 'domcontentloaded' });
    if (await page.locator('#wpadminbar').count()) return;
  }
  throw new Error('WordPress admin login failed');
}

// Drives the REAL WordPress plugin: the [fluxfiles] shortcode mints a JWT for the
// logged-in WP user (FluxFilesPlugin), loads the bundled SDK, embeds the core UI,
// and every /api/fm/* call is proxied through the WP REST API (FluxFilesApi →
// core FileManager). This is the actual release artifact (built by build-wordpress.sh).
test('wordpress shortcode: embed boots + REST proxy auth (upload renders a card)', async ({ page }) => {
  await loginAdmin(page);
  await page.goto(`${BASE}/files/`);

  const fm = page.frameLocator('iframe');
  await expect(fm.locator('.ff-app')).toBeVisible({ timeout: 25_000 });

  const name = `wp-${Date.now()}.png`;
  await uploadFile(fm, pngFile(name));
  await expect(cardByName(fm, name)).toBeVisible({ timeout: 15_000 });
});

// Phase 6 coverage: setup.sh gates the local disk (fluxfiles_local_private=1), so
// FileManager::list() emits gated /api/fm/stream URLs (file.url / variant urls)
// instead of a static path, and img_base/img_srcset drive /api/fm/img — both
// proxied through the WP REST API (handleStream/handleImg in FluxFilesApi.php).
// Needs a real (>=100px) image: buildSrcset() intentionally blanks img_srcset for
// anything narrower, which the 1x1 pngFile() fixture always triggers.
test('wordpress proxy: gated media stream + on-demand img are served through the REST API', async ({ page }) => {
  await loginAdmin(page);
  await page.goto(`${BASE}/files/`);

  const fm = page.frameLocator('iframe');
  await expect(fm.locator('.ff-app')).toBeVisible({ timeout: 25_000 });

  const name = `wp-stream-${Date.now()}.png`;
  await uploadFile(fm, largePngFile(name));
  const card = cardByName(fm, name);
  await expect(card).toBeVisible({ timeout: 15_000 });

  // Single click opens the detail panel (dblclick is reserved for onSelect).
  await card.click();
  const detailImg = fm.locator('.detail-thumb img');
  await expect(detailImg).toBeVisible({ timeout: 10_000 });

  const streamSrc = await detailImg.getAttribute('src');
  expect(streamSrc).toMatch(/\/wp-json\/fluxfiles\/v1\/api\/fm\/stream\?token=/);
  const streamRes = await page.request.get(new URL(streamSrc!, page.url()).toString());
  expect(streamRes.ok()).toBeTruthy();
  expect(streamRes.headers()['content-type'] || '').toContain('image/');

  const srcset = await detailImg.getAttribute('srcset');
  expect(srcset).toBeTruthy();
  const imgUrl = srcset!.split(',')[0].trim().split(/\s+/)[0];
  expect(imgUrl).toMatch(/\/wp-json\/fluxfiles\/v1\/api\/fm\/img\?token=/);
  const imgRes = await page.request.get(new URL(imgUrl, page.url()).toString());
  expect(imgRes.ok()).toBeTruthy();
  expect(imgRes.headers()['content-type'] || '').toContain('image/');
});

// Attachment bridge (3-in-1): the /attach REST route must create a REAL WP attachment
// against the real WP DB, and the URL-rewrite filter must serve it from the FluxFiles
// URL. Exercised through the block editor (which carries a REST nonce), so this covers
// real wp_insert_attachment + WP_Query idempotency + wp_get_attachment_url — none of
// which the stubbed PHP smoke can prove.
//
// Since the 2026-10-23 hardening, /attach only links a file that EXISTS on the disk,
// computes the URL itself (the client's `url` is ignored), and refuses a disk with no
// stable public URL. setup.sh gates the local disk (fluxfiles_local_private=1) for the
// stream/img test, so the success path flips it off for the duration of the test.
function wpCli(...args: string[]) {
  execFileSync('npx', ['--yes', '@wordpress/env', 'run', 'cli', 'wp', ...args],
    { cwd: dirname(fileURLToPath(import.meta.url)), stdio: 'ignore' });
}

async function uploadViaShortcode(page: Page, name: string) {
  await page.goto(`${BASE}/files/`);
  const fm = page.frameLocator('iframe');
  await expect(fm.locator('.ff-app')).toBeVisible({ timeout: 25_000 });
  await uploadFile(fm, pngFile(name));
  await expect(cardByName(fm, name)).toBeVisible({ timeout: 15_000 });
}

async function attachFromEditor(page: Page, body: Record<string, string>) {
  await page.goto(`${BASE}/wp-admin/post-new.php`, { waitUntil: 'domcontentloaded' });
  await page.waitForFunction(() => !!(window as any).wpApiSettings?.nonce, null, { timeout: 20_000 });
  return page.evaluate(async ({ base, body }) => {
    const nonce = (window as any).wpApiSettings.nonce as string;
    const attach = () => fetch(`${base}/wp-json/fluxfiles/v1/api/fm/attach`, {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': nonce },
      body: JSON.stringify(body),
    }).then(async (r) => ({ status: r.status, json: await r.json() }));
    const first = await attach();
    const second = await attach(); // idempotent on (disk,key) → same id
    const id = first.json?.data?.id;
    const media = id
      ? await fetch(`${base}/wp-json/wp/v2/media/${id}`, { credentials: 'same-origin', headers: { 'X-WP-Nonce': nonce } }).then((r) => r.json())
      : null;
    return { status: first.status, error: first.json?.error, firstId: id, secondId: second.json?.data?.id,
      sourceUrl: media?.source_url as string | undefined, altText: media?.alt_text };
  }, { base: BASE, body });
}

test('wordpress attachment bridge: a gated disk or a missing file is refused', async ({ page }) => {
  await loginAdmin(page);
  const name = `wp-attach-gated-${Date.now()}.png`;
  await uploadViaShortcode(page, name);

  const gated = await attachFromEditor(page, { key: name, disk: 'local', name, mime: 'image/png' });
  expect(gated.status).toBe(422);                                  // no stable public URL
  expect(gated.firstId).toBeUndefined();

  const missing = await attachFromEditor(page, { key: `nope-${Date.now()}.png`, disk: 'local', name: 'x.png', mime: 'image/png' });
  expect(missing.status).toBe(404);                                // only files that exist
});

test('wordpress attachment bridge: /attach creates an offloaded attachment (idempotent) + URL rewrite', async ({ page }) => {
  await loginAdmin(page);
  wpCli('option', 'update', 'fluxfiles_local_private', '0');      // public local disk for this test
  try {
    const name = `wp-attach-${Date.now()}.png`;
    await uploadViaShortcode(page, name);
    const result = await attachFromEditor(page, {
      key: name, disk: 'local', name, mime: 'image/png', alt: 'e2e alt',
      url: 'https://attacker.example/not-this.png',                 // must be ignored
    });
    expect(result.status).toBe(200);
    expect(result.firstId).toBeGreaterThan(0);                     // real attachment created
    expect(result.secondId).toBe(result.firstId);                  // idempotent — no duplicate
    expect(result.sourceUrl).toMatch(/^https?:\/\//);              // the server's stable URL…
    expect(result.sourceUrl).toContain(name);
    expect(result.sourceUrl).not.toContain('attacker.example');    // …never the client's
    expect(result.altText).toBe('e2e alt');                        // alt synced
  } finally {
    wpCli('option', 'update', 'fluxfiles_local_private', '1');    // back to what setup.sh set
  }
});

// Native-picker integration (experimental): with fluxfiles_replace_picker on (set in
// setup.sh), the "From FluxFiles" button must be injected into WordPress's own wp.media
// modal — so Featured Image / core Image block / Customizer can reach FluxFiles. We open
// a media frame programmatically and assert the button appears (the fragile part is the
// injection; the select flow reuses the same attach path tested above).
test('wordpress native picker: "From FluxFiles" button is injected into wp.media', async ({ page }) => {
  await loginAdmin(page);
  await page.goto(`${BASE}/wp-admin/post-new.php`, { waitUntil: 'domcontentloaded' });
  // Wait for the native media JS + our integration script to load.
  await page.waitForFunction(() => !!(window as any).wp?.media, null, { timeout: 20_000 });
  // Open a media frame programmatically (same modal Featured Image / blocks use).
  await page.evaluate(() => (window as any).wp.media({ title: 'e2e', multiple: false }).open());
  await expect(page.locator('.media-modal .fluxfiles-from-btn')).toBeVisible({ timeout: 15_000 });
});

// Regression lock for the dead "Download ZIP" button: allow_zip defaults TRUE in
// Claims, so the toolbar renders the button in proxy mode, but /api/fm/zip had no
// WP REST route and every click 404'd. Driven through the iframe's own Alpine state
// (token + endpoint) rather than the toolbar, because downloadZip() is a fetch with
// an Authorization header — exactly what this asserts — and clicking would only add
// selection-UI flakiness on top.
test('wordpress proxy: /api/fm/zip streams a zip through the REST API', async ({ page }) => {
  await loginAdmin(page);
  await page.goto(`${BASE}/files/`);

  const fm = page.frameLocator('iframe');
  await expect(fm.locator('.ff-app')).toBeVisible({ timeout: 25_000 });

  const name = `wp-zip-${Date.now()}.png`;
  await uploadFile(fm, pngFile(name));
  await expect(cardByName(fm, name)).toBeVisible({ timeout: 15_000 });

  const frame = page.frames().find((f) => f.url().includes('/public/'));
  if (!frame) throw new Error('FluxFiles iframe not found');

  const result = await frame.evaluate(async (fileName) => {
    const app = (document.querySelector('.ff-app') as any)?._x_dataStack?.[0];
    if (!app) return { error: 'Alpine state unavailable' };
    const res = await fetch(app.joinUrl('/api/fm/zip'), {
      method: 'POST',
      headers: { Authorization: 'Bearer ' + app.token, 'Content-Type': 'application/json' },
      body: JSON.stringify({ disk: app.currentDisk, paths: [fileName], name: 'e2e' }),
    });
    const buf = res.ok ? new Uint8Array(await res.arrayBuffer()) : new Uint8Array();
    return {
      canZip: app.canZip,
      status: res.status,
      type: res.headers.get('content-type') || '',
      // Local ZIP file header — proves real zip bytes, not a JSON error body.
      magic: Array.from(buf.slice(0, 4)).join(','),
      bytes: buf.length,
    };
  }, name);

  expect(result.canZip).toBe(true);   // the button renders → the route must exist
  expect(result.status).toBe(200);
  expect(result.type).toContain('zip');
  expect(result.magic).toBe('80,75,3,4'); // "PK\x03\x04"
  expect(result.bytes).toBeGreaterThan(0);
});

// Free build: the trimmed zip carries no paid modules, and the share routes are registered only when the
// share module is installed, so the route does not exist: WordPress answers its own 404 rest_no_route
// (not a fatal, not a 200), and the stripped standalone files are gone.
test('wordpress free build: a paid route is not registered and standalone files are not served', async ({ page }) => {
  const res = await page.request.get(`${BASE}/?rest_route=/fluxfiles/v1/api/fm/share/page`);
  expect(res.status()).toBe(404);
  const body = await res.json();
  expect(body.code).toBe('rest_no_route');

  // embed.php / modules-autoload.php / api/index.php are not part of the plugin.
  for (const path of ['embed.php', 'modules-autoload.php', 'api/index.php']) {
    const r = await page.request.get(`${BASE}/wp-content/plugins/fluxfiles/${path}`);
    expect([403, 404]).toContain(r.status());
  }
});

// The code editor uses WordPress's own CodeMirror (no vendored copy in the zip).
test('wordpress free build: the UI page points the editor at wp-includes CodeMirror', async ({ page }) => {
  const res = await page.request.get(`${BASE}/?rest_route=/fluxfiles/v1/public/index.html`);
  expect(res.ok()).toBeTruthy();
  const html = await res.text();
  const m = html.match(/<meta name="fluxfiles-codemirror" content="([^"]+)"/);
  expect(m).toBeTruthy();
  const cfg = JSON.parse(m![1].replace(/&quot;/g, '"').replace(/&#0?39;/g, "'").replace(/&amp;/g, '&'));
  expect(cfg.js[0]).toContain('/wp-includes/js/codemirror/codemirror.min.js');
  expect((await page.request.get(cfg.js[0])).ok()).toBeTruthy();
  expect((await page.request.get(cfg.css[0])).ok()).toBeTruthy();
  const vendored = await page.request.get(`${BASE}/?rest_route=/fluxfiles/v1/assets/vendor/codemirror/codemirror.min.js`);
  expect(vendored.status()).toBe(404);
});

// The WordPress build has no content editor (1.1.3, WordPress.org guideline): every token it
// mints carries allow_code_edit=false, so a .js file never opens one even though WordPress's
// CodeMirror is still wired for the UI (the test above).
test('wordpress free build: a .js file does not open a content editor', async ({ page }) => {
  await loginAdmin(page);
  await page.goto(`${BASE}/files/`);
  const fm = page.frameLocator('iframe');
  await expect(fm.locator('.ff-app')).toBeVisible({ timeout: 25_000 });

  const name = `cm-${Date.now()}.js`;
  await uploadFile(fm, { name, mimeType: 'text/javascript', buffer: Buffer.from('const a = 1;\n') });
  const card = cardByName(fm, name);
  await expect(card).toBeVisible({ timeout: 15_000 });

  await card.click();
  const canEdit = await fm.locator('.ff-app').evaluate((el, n) => {
    const c = (window as any).Alpine.$data(el);
    const f = (c.files || c.items || []).find((x: any) => x.name === n);
    return c.canEditFile(f);
  }, name);
  expect(canEdit).toBe(false);
  await expect(fm.locator('.ff-editor-modal .CodeMirror')).toHaveCount(0);
});

// Settings page: the stored secret is never written into the page source, and the
// private-local switch (the one the readme and the nginx notice point at) is a real field.
test('wordpress settings: the secret is not echoed, private local storage is a setting', async ({ page }) => {
  await loginAdmin(page);
  const res = await page.request.get(`${BASE}/wp-admin/options-general.php?page=fluxfiles`);
  expect(res.ok()).toBeTruthy();
  const html = await res.text();
  expect(html).not.toContain('wp-e2e-secret-0123456789abcdefgh');           // setup.sh's JWT secret
  expect(html).toMatch(/name="fluxfiles_secret"[^>]*value=""/);
  expect(html).toMatch(/name="fluxfiles_local_private"[^>]*value="1"[^>]*checked/); // setup.sh turned it on
});

// The SDK drives one iframe per page: a second [fluxfiles] must say so, not replace the first.
test('wordpress shortcode: a second [fluxfiles] on a page shows a notice, the first stays', async ({ page }) => {
  test.setTimeout(90_000);   // wp-cli + two page loads on a busy Docker VM took 29 s of the default 30 s
  await loginAdmin(page);
  const out = execFileSync('npx', ['--yes', '@wordpress/env', 'run', 'cli', 'wp', 'post', 'create', '--post_type=page',
    '--post_status=publish', '--post_title=Two', '--post_name=two-managers', '--porcelain',
    '--post_content=[fluxfiles disk="local" mode="browser" height="300px"] [fluxfiles disk="local" mode="browser" height="300px"]'],
    { cwd: dirname(fileURLToPath(import.meta.url)) });
  try {
    await page.goto(`${BASE}/two-managers/`);
    await expect(page.frameLocator('iframe').first().locator('.ff-app')).toBeVisible({ timeout: 25_000 });
    expect(await page.locator('iframe').count()).toBe(1);
    await expect(page.locator('.fluxfiles-error')).toContainText('only one file manager');
  } finally {
    wpCli('post', 'delete', out.toString().trim(), '--force');
  }
});

// Block editor: API v3, no React "key" warning, and the URL helper that keeps expiring
// /stream?token= links out of saved posts is loaded in a real editor.
test('wordpress block: API v3, no key warning, token URLs refused by the helper', async ({ page }) => {
  await loginAdmin(page);
  const warnings: string[] = [];
  page.on('console', (m) => { if (/unique "key" prop/.test(m.text())) warnings.push(m.text()); });
  await page.goto(`${BASE}/wp-admin/post-new.php`, { waitUntil: 'domcontentloaded' });
  await page.waitForFunction(() => !!(window as any).wp?.blocks?.getBlockType('fluxfiles/image'), null, { timeout: 25_000 });
  const r = await page.evaluate(() => {
    const w = window as any;
    const t = w.wp.blocks.getBlockType('fluxfiles/image');
    const gated = w.FluxFilesPickerUrl.resolve({ url: 'http://localhost:8888/wp-json/fluxfiles/v1/api/fm/stream?disk=local&path=a.png&token=T', permanent_url: null }, 'http://localhost:8888');
    const ok = w.FluxFilesPickerUrl.resolve({ url: '/wp-content/uploads/fluxfiles/uploads/a.png' }, 'http://localhost:8888');
    w.wp.data.dispatch('core/block-editor').insertBlock(w.wp.blocks.createBlock('fluxfiles/image', { url: 'http://localhost:8888/a.png', id: 5 }));
    return { api: t.apiVersion, gated, ok };
  });
  expect(r.api).toBe(3);
  expect(r.gated).toEqual({ url: '', reason: 'token' });
  expect(r.ok.url).toBe('http://localhost:8888/wp-content/uploads/fluxfiles/uploads/a.png');
  await page.waitForTimeout(1000);
  expect(warnings).toEqual([]);
});

// Lazy UI chunks (assets/ui/<name>.min.js) through the REAL plugin route: fm.js is served by
// /wp-json/fluxfiles/v1/assets/fm.min.js, the chunk is requested from the same route and must
// come back as JavaScript with the immutable cache a stamped ?ver= earns; and the same chunk
// must be reachable in the plain-permalink query form (?rest_route=…) the loader rewrites to.
test('wordpress free build: the About chunk loads once through the asset route (pretty + rest_route forms)', async ({ page }) => {
  // The shortcode iframe is 640 px wide (drawer layout: the footer link lives in the off-canvas sidebar) and
  // its bottom edge is below 720 px, so use a tall viewport and open the drawer first.
  await page.setViewportSize({ width: 1280, height: 1100 });
  await loginAdmin(page);
  const chunks: string[] = [];
  page.on('response', (r) => {
    if (/ui\/about\.min\.js|ui%2Fabout\.min\.js/.test(r.url())) chunks.push(`${r.status()} ${r.headers()['content-type']} ${r.headers()['cache-control']} ${r.url()}`);
  });
  await page.goto(`${BASE}/files/`);
  const fm = page.frameLocator('iframe');
  await expect(fm.locator('.ff-app')).toBeVisible({ timeout: 25_000 });
  expect(chunks).toEqual([]);
  if (await fm.locator('.ff-hamburger').isVisible()) await fm.locator('.ff-hamburger').click();   // off-canvas counts as "visible" to Playwright
  await fm.locator('.ff-about-link').click();
  await expect(fm.getByRole('dialog', { name: 'FluxFiles' })).toBeVisible({ timeout: 10_000 });
  expect(chunks).toHaveLength(1);
  expect(chunks[0]).toMatch(/^200 application\/javascript.*immutable/);
  expect(chunks[0]).toMatch(/\/wp-json\/fluxfiles\/v1\/assets\/ui\/about\.min\.js\?v=[0-9a-f]{10}$/);

  // The query form (WordPress without pretty permalinks), exactly as the loader builds it.
  const url = new URL(chunks[0].split(' ').pop()!);
  const ver = url.searchParams.get('ver') || url.searchParams.get('v');
  const q = await page.request.get(`${BASE}/?rest_route=${encodeURIComponent('/fluxfiles/v1/assets/ui/about.min.js')}&ver=${ver}`);
  expect(q.status()).toBe(200);
  expect(q.headers()['content-type']).toContain('application/javascript');
  expect(q.headers()['cache-control']).toContain('immutable');
  // an unlisted name or a source map is not routed
  expect((await page.request.get(`${BASE}/?rest_route=${encodeURIComponent('/fluxfiles/v1/assets/ui/about.min.js.map')}`)).status()).toBe(404);
});
