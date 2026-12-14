import { test, expect, type Page, type Route } from '@playwright/test';
import { mintTokenWithClaims, openManager } from './helpers';

/**
 * The code for large uploads (tus, S3 multipart) is the lazy chunk features/large-upload:
 * not loaded at boot, loaded once however many large files are queued, a failed load fails
 * the file (never a plain upload instead), and nothing is sent or resumed after a user switch.
 * Every upload route is mocked.
 */
const json = (b: unknown) => ({ status: 200, contentType: 'application/json', body: JSON.stringify(b) });
const ok = (data: unknown) => json({ data, error: null });
const claims = (sub: string) => ({ sub, disks: ['local', 's3'], max_upload: 50 });
const subOf = (r: Route) => JSON.parse(Buffer.from(r.request().headers().authorization.split('.')[1], 'base64url').toString()).sub as string;
const RESULT = Buffer.from(JSON.stringify({ key: 'x.bin' })).toString('base64');

const vm = (page: Page, js: string) => page.evaluate(`(async () => { const vm = window.Alpine.$data(document.querySelector('.ff-app')); ${js} })()`);
const big = (n: string, mb = 9) => `new File([new Uint8Array(${mb} * 1024 * 1024)], '${n}')`;

async function setup(page: Page) {
  const sent: string[] = [];   // "METHOD sub"
  const plain: string[] = [];
  const chunks: string[] = [];
  page.on('request', (r) => { if (r.url().includes('/ui/large-upload')) chunks.push(r.url()); });
  await page.route('**/api/fm/upload', (r) => { plain.push(subOf(r)); return r.fulfill(ok({ key: 'small.bin' })); });
  await openManager(page, mintTokenWithClaims(claims('alice')));
  return { sent, plain, chunks };
}

// A tus server that accepts everything; `onPatch` may hold or fail a PATCH.
async function mockTus(page: Page, sent: string[], onPatch?: (r: Route) => Promise<boolean>) {
  await page.route('**/api/fm/tus**', async (r) => {
    const m = r.request().method();
    sent.push(`${m} ${subOf(r)}`);
    if (m === 'POST') return r.fulfill({ status: 201, headers: { Location: '/api/fm/tus/u1' }, body: '' });
    if (m === 'HEAD') return r.fulfill({ status: 200, headers: { 'Upload-Offset': '0' }, body: '' });
    if (onPatch && await onPatch(r)) return;
    const offset = Number(r.request().headers()['upload-offset']);
    const size = 9 * 1024 * 1024;
    const next = Math.min(size, offset + 5 * 1024 * 1024);
    return r.fulfill({ status: 204, headers: { 'Upload-Offset': String(next), 'X-FluxFiles-Result': RESULT } });
  });
}

const pushToken = async (page: Page, sub: string) => {
  const token = mintTokenWithClaims(claims(sub));
  await page.evaluate((t) => window.postMessage({ source: 'fluxfiles', v: 1, type: 'FM_TOKEN_UPDATED', payload: { token: t } }, '*'), token);
  await expect.poll(() => vm(page, 'return vm.token;')).toBe(token);
};

test('a small upload never loads the chunk; several large files load it once', async ({ page }) => {
  const s = await setup(page);
  await mockTus(page, s.sent);
  await vm(page, "await vm.uploadFiles([new File(['1'], 'one.txt')]);");
  expect(s.chunks).toEqual([]);
  await vm(page, `await Promise.all([vm.uploadFiles([${big('a.bin')}, ${big('b.bin')}]), vm.uploadFiles([${big('c.bin')}])]);`);
  expect(s.chunks).toHaveLength(1);
  expect(s.sent.filter((x) => x.startsWith('POST'))).toHaveLength(3);
  expect(s.plain).toEqual(['alice']);
});

test('a chunk that cannot be loaded fails the large file visibly, with no plain upload; the next try recovers', async ({ page }) => {
  const s = await setup(page);
  await mockTus(page, s.sent);
  await page.route('**/ui/large-upload.min.js*', (r) => r.fulfill({ status: 404, body: '' }));
  await vm(page, `await vm.uploadFiles([${big('a.bin')}]);`);
  await expect(page.locator('.ff-toast')).toContainText('Could not load this part of the interface');
  expect(s.sent).toEqual([]);
  expect(s.plain).toEqual([]);
  expect(await vm(page, 'return vm.uploading;')).toBe(false);
  await page.unroute('**/ui/large-upload.min.js*');
  await vm(page, `await vm.uploadFiles([${big('a.bin')}]);`);
  expect(s.sent[0]).toBe('POST alice');
  expect(s.plain).toEqual([]);
});

test('virus_unscannable from tus is shown and not retried as a plain upload', async ({ page }) => {
  const s = await setup(page);
  await page.route('**/api/fm/tus', (r) => r.fulfill({ status: 409, contentType: 'application/json',
    body: JSON.stringify({ data: null, error: 'Cannot be scanned', error_code: 'virus_unscannable' }) }));
  await vm(page, `await vm.uploadFiles([${big('a.bin')}]);`);
  const message = await vm(page, "return vm.t('error.virus_unscannable');") as string;
  await expect(page.locator('.ff-toast')).toContainText(message);
  expect(s.plain).toEqual([]);
});

test('a user switch while the chunk loads sends nothing', async ({ page }) => {
  const s = await setup(page);
  await mockTus(page, s.sent);
  let release!: () => void;
  const gate = new Promise<void>((r) => { release = r; });
  await page.route('**/ui/large-upload.min.js*', async (r) => { await gate; await r.continue(); });
  await vm(page, `window.__up = vm.uploadFiles([${big('a.bin')}, ${big('b.bin')}]);`);
  await expect.poll(() => s.chunks.length).toBe(1);
  await pushToken(page, 'bob');
  release();
  await vm(page, 'await window.__up;');
  expect(s.sent).toEqual([]);
  expect(s.plain).toEqual([]);
});

for (const next of ['alice', 'bob']) {
  test(`a tus "no endpoint" answer that arrives after ${next === 'alice' ? 'a same-user token refresh falls back to a plain upload' : 'a user switch sends nothing'}`, async ({ page }) => {
    const s = await setup(page);
    let release!: () => void;
    const gate = new Promise<void>((r) => { release = r; });
    let held = false;
    await page.route('**/api/fm/tus', async (r) => { held = true; await gate; await r.fulfill({ status: 404, body: '' }); });
    await vm(page, `window.__up = vm.uploadFiles([${big('a.bin')}]);`);
    await expect.poll(() => held).toBe(true);
    await pushToken(page, next);
    release();
    await vm(page, 'await window.__up;');
    expect(s.plain).toEqual(next === 'alice' ? ['alice'] : []);
  });
}

for (const dropped of [false, true]) {
  test(`a user switch during a resumable upload sends no further ${dropped ? 'resume request' : 'part'}`, async ({ page }) => {
    const s = await setup(page);
    let release!: () => void;
    const gate = new Promise<void>((r) => { release = r; });
    await mockTus(page, s.sent, async (r) => {
      await gate;
      if (!dropped) return false;           // the first part is accepted, then the switch is noticed
      await r.abort('failed');              // network drop: a HEAD resume would follow
      return true;
    });
    await vm(page, `window.__up = vm.uploadFiles([${big('a.bin')}]);`);
    await expect.poll(() => s.sent).toEqual(['POST alice', 'PATCH alice']);
    await pushToken(page, 'bob');
    release();
    await vm(page, 'await window.__up;');
    expect(s.sent).toEqual(['POST alice', 'PATCH alice']);
  });
}

for (const switched of [false, true]) {
  test(`S3 multipart ${switched ? 'stops at a user switch, without presigning or aborting as the new user' : 'runs from the chunk'}`, async ({ page }) => {
    const s = await setup(page);
    const calls: string[] = [];
    let release!: () => void;
    const gate = new Promise<void>((r) => { release = r; });
    await page.route('**/api/fm/chunk/**', async (r) => {
      const op = r.request().url().split('/chunk/')[1];
      calls.push(`${op} ${subOf(r)}`);
      if (op === 'init') return r.fulfill(ok({ upload_id: 'm1', key: 'a.bin' }));
      if (op === 'presign') return r.fulfill(ok({ url: '/__s3/part' }));
      return r.fulfill(ok({}));
    });
    await page.route('**/__s3/part', async (r) => { if (switched) await gate; await r.fulfill({ status: 200, headers: { ETag: '"e"' }, body: '' }); });
    await vm(page, `vm.currentDisk = 's3'; vm.diskDriver = 's3'; window.__up = vm.uploadFiles([${big('a.bin', 11)}]);`);
    if (switched) {
      await expect.poll(() => calls.length).toBe(4);   // init + three presigns, their PUTs held
      await pushToken(page, 'bob');
      release();
    }
    await vm(page, 'await window.__up;');
    expect(s.chunks).toHaveLength(1);
    expect(s.plain).toEqual([]);
    expect(calls).toEqual(['init alice', 'presign alice', 'presign alice', 'presign alice', ...(switched ? [] : ['complete alice'])]);
  });
}

test('a large file dropped outside the dropzone loads the chunk and uploads', async ({ page }) => {
  const s = await setup(page);
  await mockTus(page, s.sent);
  await page.evaluate(() => {
    const data = new DataTransfer();
    data.items.add(new File([new Uint8Array(9 * 1024 * 1024)], 'dropped.bin'));
    document.querySelector('.ff-status-bar')!.dispatchEvent(new DragEvent('drop', { bubbles: true, cancelable: true, dataTransfer: data }));
  });
  await expect.poll(() => s.sent.filter((x) => x.startsWith('PATCH')).length).toBe(2);
  expect(s.chunks).toHaveLength(1);
  expect(s.plain).toEqual([]);
});
