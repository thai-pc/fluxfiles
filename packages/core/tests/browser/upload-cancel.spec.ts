import { test, expect, type Page, type Route } from '@playwright/test';
import { mintToken, mintTokenWithClaims, openManager, cardByName } from './helpers';

/**
 * Cancelling uploads: a cancel button on the file being sent and one for the whole queue, for
 * plain, tus and S3 multipart uploads. A cancelled file stops sending, its partial server state
 * is cleaned up where an endpoint exists (tus DELETE, chunk/abort), it is reported as cancelled
 * (not as a failure) and files already finished stay. The browser's leave prompt is on only
 * while an upload runs. Every upload route is mocked.
 */
const json = (b: unknown) => ({ status: 200, contentType: 'application/json', body: JSON.stringify(b) });
const ok = (data: unknown) => json({ data, error: null });
const claims = { sub: 'alice', disks: ['local', 's3'], max_upload: 50 };
const vm = (page: Page, js: string) => page.evaluate(`(async () => { const vm = window.Alpine.$data(document.querySelector('.ff-app')); ${js} })()`);
const small = (n: string) => `new File(['x'], '${n}')`;
const big = (n: string, mb = 9) => `new File([new Uint8Array(${mb} * 1024 * 1024)], '${n}')`;
const cancelBtn = (page: Page) => page.locator('.ff-upload-cancel').first();
const cancelAll = (page: Page) => page.locator('.ff-upload-cancel').nth(1);

/** A route that holds each request until release(); a cancelled request's fulfil is ignored. */
async function holdRoute(page: Page, url: string, onHit?: (r: Route) => void) {
  let release!: () => void;
  const gate = new Promise<void>((r) => { release = r; });
  const hits: string[] = [];
  await page.route(url, async (r) => {
    hits.push(r.request().method());
    if (onHit) onHit(r);
    await gate;
    await r.fulfill(ok({ key: 'x' })).catch(() => {});
  });
  return { hits, release };
}

test.beforeEach(async ({ page }) => {
  await openManager(page, mintTokenWithClaims(claims));
});

test('plain upload: Cancel aborts it and reports it as cancelled, not failed', async ({ page }) => {
  const h = await holdRoute(page, '**/api/fm/upload');
  await vm(page, `window.__up = vm.uploadFiles([${small('a.txt')}]);`);
  await expect.poll(() => h.hits.length).toBe(1);
  await cancelBtn(page).click();
  await vm(page, 'await window.__up;');
  await expect(page.locator('.ff-toast')).toContainText('Upload cancelled: a.txt');
  expect(await vm(page, 'return vm.uploading;')).toBe(false);
  h.release();
});

test('queue: Cancel skips only the current file, Cancel all drops the rest', async ({ page }) => {
  const sent: string[] = [];
  let n = 0;
  let release!: () => void;
  const gate = new Promise<void>((r) => { release = r; });
  await page.route('**/api/fm/upload', async (r) => {
    sent.push('x'); n++;
    if (n === 1) { await gate; return r.fulfill(ok({ key: 'a' })).catch(() => {}); }
    return r.fulfill(ok({ key: 'b' }));
  });
  // Cancel (this file) → the second file is still uploaded.
  await vm(page, `window.__up = vm.uploadFiles([${small('a.txt')}, ${small('b.txt')}]);`);
  await expect.poll(() => sent.length).toBe(1);
  await expect(cancelAll(page)).toBeVisible();
  await cancelBtn(page).click();
  await vm(page, 'await window.__up;');
  expect(sent).toHaveLength(2);
  await expect(page.locator('.ff-toast')).toContainText('Upload cancelled: a.txt');
  release();

  // Cancel all → nothing after the current file is sent.
  n = 0; sent.length = 0;
  const gate2 = new Promise<void>((r) => { release = r; });
  await page.unroute('**/api/fm/upload');
  await page.route('**/api/fm/upload', async (r) => { sent.push('x'); await gate2; return r.fulfill(ok({ key: 'a' })).catch(() => {}); });
  await vm(page, `window.__up = vm.uploadFiles([${small('a.txt')}, ${small('b.txt')}, ${small('c.txt')}]);`);
  await expect.poll(() => sent.length).toBe(1);
  await cancelAll(page).click();
  await vm(page, 'await window.__up;');
  expect(sent).toHaveLength(1);
  await expect(page.locator('.ff-toast')).toContainText('3 uploads cancelled');
  release();
});

test('tus upload: Cancel stops the PATCHes and terminates the upload on the server', async ({ page }) => {
  const calls: string[] = [];
  let release!: () => void;
  const gate = new Promise<void>((r) => { release = r; });
  await page.route('**/api/fm/tus**', async (r) => {
    const m = r.request().method();
    calls.push(m);
    if (m === 'POST') return r.fulfill({ status: 201, headers: { Location: '/api/fm/tus/u1' }, body: '' });
    if (m === 'DELETE') return r.fulfill({ status: 204, body: '' });
    await gate;
    await r.fulfill({ status: 204, headers: { 'Upload-Offset': '5242880' } }).catch(() => {});
  });
  await vm(page, `window.__up = vm.uploadFiles([${big('a.bin')}]);`);
  await expect.poll(() => calls.includes('PATCH')).toBe(true);
  await cancelBtn(page).click();
  await vm(page, 'await window.__up;');
  await expect.poll(() => calls.includes('DELETE')).toBe(true);
  expect(calls.filter((m) => m === 'PATCH')).toHaveLength(1);
  await expect(page.locator('.ff-toast')).toContainText('Upload cancelled: a.bin');
  release();
});

test('S3 multipart: Cancel stops the parts and aborts the multipart upload', async ({ page }) => {
  const calls: string[] = [];
  await page.route('**/api/fm/chunk/**', (r) => {
    const op = r.request().url().split('/chunk/')[1];
    calls.push(op);
    if (op === 'init') return r.fulfill(ok({ upload_id: 'm1', key: 'a.bin' }));
    if (op === 'presign') return r.fulfill(ok({ url: '/__s3/part' }));
    return r.fulfill(ok({}));
  });
  // The test server has no `s3` disk: its list/quota would answer 500 and the error toast ("Failed to load
  // files", one toast at a time) can replace the "Upload cancelled" one (CI trace). Answer them here.
  await page.route(/\/api\/fm\/list\?disk=s3/, (r) => r.fulfill(ok({ items: [], next_cursor: null, total: 0 })));
  await page.route(/\/api\/fm\/quota\?disk=s3/, (r) => r.fulfill(ok({ used: 0, limit: 0, files: 0, max_files: 0 })));
  let release!: () => void;
  const gate = new Promise<void>((r) => { release = r; });
  let puts = 0;
  await page.route('**/__s3/part', async (r) => { puts++; await gate; await r.fulfill({ status: 200, headers: { ETag: '"e"' }, body: '' }).catch(() => {}); });
  await vm(page, `vm.currentDisk = 's3'; vm.diskDriver = 's3'; window.__up = vm.uploadFiles([${big('a.bin', 11)}]);`);
  await expect.poll(() => puts).toBe(3);
  await cancelBtn(page).click();
  await vm(page, 'await window.__up;');
  expect(calls).toContain('abort');
  expect(calls).not.toContain('complete');
  await expect(page.locator('.ff-toast')).toContainText('Upload cancelled: a.bin');
  release();
});

test('the leave prompt is on only while an upload runs', async ({ page }) => {
  const prevented = () => page.evaluate(() => {
    const e = new Event('beforeunload', { cancelable: true });
    window.dispatchEvent(e);
    return e.defaultPrevented;
  });
  expect(await prevented()).toBe(false);
  const h = await holdRoute(page, '**/api/fm/upload');
  await vm(page, `window.__up = vm.uploadFiles([${small('a.txt')}]);`);
  await expect.poll(() => h.hits.length).toBe(1);
  expect(await prevented()).toBe(true);
  await cancelBtn(page).click();
  await vm(page, 'await window.__up;');
  expect(await prevented()).toBe(false);
  h.release();
  // Finished normally: also off again.
  await page.unroute('**/api/fm/upload');
  await page.route('**/api/fm/upload', (r) => r.fulfill(ok({ key: 'a' })));
  await vm(page, `await vm.uploadFiles([${small('b.txt')}]);`);
  expect(await prevented()).toBe(false);
});

// The last tus chunk is the one the server finalizes the file on, so it cannot be cancelled any more.
const RESULT = Buffer.from(JSON.stringify({ key: 'a.bin' })).toString('base64');

test('tus: the last chunk can no longer be cancelled; a late abort that finds the file made counts as uploaded', async ({ page }) => {
  const calls: string[] = [];
  let release!: () => void;
  const gate = new Promise<void>((r) => { release = r; });
  await page.route('**/api/fm/tus**', async (r) => {
    const m = r.request().method();
    calls.push(m);
    if (m === 'POST') return r.fulfill({ status: 201, headers: { Location: '/api/fm/tus/u1' }, body: '' });
    if (m === 'DELETE') return r.fulfill({ status: 423, body: '' });   // finalizing
    if (calls.filter((c) => c === 'PATCH').length === 1) return r.fulfill({ status: 204, headers: { 'Upload-Offset': '5242880' } });
    await gate;                                                         // the last chunk, held
    await r.fulfill({ status: 204, headers: { 'Upload-Offset': '9437184', 'X-FluxFiles-Result': RESULT } }).catch(() => {});
  });
  await vm(page, `window.__up = vm.uploadFiles([${big('a.bin')}]);`);
  await expect.poll(() => calls.filter((c) => c === 'PATCH').length).toBe(2);
  await expect(cancelBtn(page)).toBeDisabled();
  await cancelBtn(page).click({ force: true }).catch(() => {});
  expect(calls).not.toContain('DELETE');
  // Force the race the button now prevents: abort while the server is finalizing.
  await vm(page, 'for (const b of vm._uploadBatches) b.ctl.abort();');
  await vm(page, 'await window.__up;');
  expect(calls).toContain('DELETE');
  await expect(page.locator('.ff-toast')).not.toContainText('cancelled');
  release();
});

test('tus (real server): Cancel is disabled while the last chunk is finalizing, and the file is created', async ({ page }) => {
  await openManager(page, mintToken());
  const name = `cancel-last-${Date.now()}.bin`;
  let patches = 0;
  let release!: () => void;
  const gate = new Promise<void>((r) => { release = r; });
  await page.route('**/api/fm/tus/**', async (r) => {
    if (r.request().method() === 'PATCH' && ++patches === 2) await gate;
    await r.continue();
  });
  await vm(page, `const b = new Uint8Array(9 * 1024 * 1024); crypto.getRandomValues(b.subarray(0, 4096));
    window.__up = vm.uploadFiles([new File([b], '${name}')]);`);
  await expect.poll(() => patches).toBe(2);
  await expect(cancelBtn(page)).toBeDisabled();
  release();
  await vm(page, 'await window.__up;');
  await expect(cardByName(page, name)).toBeVisible({ timeout: 15_000 });
  await expect(page.locator('.ff-toast')).not.toContainText('cancelled');
});

test('tus: a cancel while creation is in flight terminates the upload it creates', async ({ page }) => {
  const calls: string[] = [];
  let release!: () => void;
  const gate = new Promise<void>((r) => { release = r; });
  await page.route('**/api/fm/tus**', async (r) => {
    const m = r.request().method();
    calls.push(m);
    if (m === 'POST') { await gate; return r.fulfill({ status: 201, headers: { Location: '/api/fm/tus/u1' }, body: '' }); }
    if (m === 'DELETE') return r.fulfill({ status: 204, body: '' });
    return r.fulfill({ status: 204, headers: { 'Upload-Offset': '5242880' } });
  });
  await vm(page, `window.__up = vm.uploadFiles([${big('a.bin')}]);`);
  await expect.poll(() => calls.length).toBe(1);
  await cancelBtn(page).click();
  release();
  await vm(page, 'await window.__up;');
  expect(calls).toEqual(['POST', 'DELETE']);
});

test('the cancel buttons fit narrow screens in every locale (incl. RTL)', async ({ page }) => {
  const h = await holdRoute(page, '**/api/fm/upload');
  await vm(page, `window.__up = vm.uploadFiles([new File(['x'], 'a-rather-long-file-name-for-a-phone.txt'), ${small('b.txt')}]);`);
  await expect.poll(() => h.hits.length).toBe(1);
  for (const lang of ['en', 'de', 'fr', 'vi', 'ar']) {
    await vm(page, `await vm.switchLocale('${lang}');`);
    for (const width of [320, 360, 390]) {
      await page.setViewportSize({ width, height: 800 });
      const m = await page.evaluate(() => {
        const zone = document.querySelector('.ff-dropzone') as HTMLElement;
        const btns = [...document.querySelectorAll('.ff-upload-cancel')].filter((b) => (b as HTMLElement).offsetParent) as HTMLElement[];
        const name = document.querySelector('.ff-upload-name') as HTMLElement;
        const z = zone.getBoundingClientRect();
        return {
          overflow: zone.scrollWidth - zone.clientWidth,
          buttons: btns.length,
          out: btns.some((b) => { const r = b.getBoundingClientRect(); return r.left < z.left - 1 || r.right > z.right + 1 || b.scrollWidth > b.clientWidth + 1; }),
          nameW: name.getBoundingClientRect().width,
          page: document.documentElement.scrollWidth - window.innerWidth,
        };
      });
      expect(m, `${lang} @ ${width}`).toMatchObject({ buttons: 2, out: false });
      expect(m.overflow, `${lang} @ ${width}`).toBeLessThanOrEqual(1);
      expect(m.page, `${lang} @ ${width}`).toBeLessThanOrEqual(0);
      expect(m.nameW, `${lang} @ ${width}`).toBeGreaterThanOrEqual(60);
    }
  }
  await cancelAll(page).click();
  await vm(page, 'await window.__up;');
  h.release();
});

test('the cancel buttons are labelled with the file, and focus moves to the drop zone afterwards', async ({ page }) => {
  const h = await holdRoute(page, '**/api/fm/upload');
  await vm(page, `window.__up = vm.uploadFiles([${small('a.txt')}]);`);
  await expect.poll(() => h.hits.length).toBe(1);
  await expect(cancelBtn(page)).toHaveAttribute('aria-label', 'Cancel: a.txt');
  await cancelBtn(page).focus();
  await cancelBtn(page).press('Enter');
  await vm(page, 'await window.__up;');
  await expect(page.locator('.ff-dropzone')).toBeFocused();
  h.release();
});
