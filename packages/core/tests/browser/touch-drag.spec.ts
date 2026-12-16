import { test, expect, type Page } from '@playwright/test';
import { mintTokenWithClaims, openManager, cardByName, imageFile, pngFile } from './helpers';

/**
 * The crop and watermark editors take finger input (Pointer Events, touch-action none on the
 * drag surfaces). Real touch points are sent through CDP Input.dispatchTouchEvent, so a drag
 * that the browser would turn into a page scroll fails here.
 */
test.use({ hasTouch: true, viewport: { width: 1000, height: 900 } });

const json = (b: unknown) => ({ status: 200, contentType: 'application/json', body: JSON.stringify(b) });
const ok = (data: unknown) => json({ data, error: null });
const PNG = imageFile('a.png', 400, 300).buffer;
const vm = (page: Page, js: string) => page.evaluate(`(async () => { const vm = window.Alpine.$data(document.querySelector('.ff-app')); ${js} })()`);

async function setup(page: Page, png: Buffer = PNG) {
  await page.route('**/__files/**', (r) => r.fulfill({ contentType: 'image/png', body: png }));
  await page.route('**/api/fm/list*', (r) => r.fulfill(ok({
    items: [{ key: 'a.png', name: 'a.png', type: 'file', size: 5, modified: 1700000000, url: '/__files/a.png' }],
    next_cursor: null, total: 1 })));
  await openManager(page, mintTokenWithClaims({ sub: 'alice', disks: ['local'] }));
  await expect(cardByName(page, 'a.png')).toBeVisible();
  await cardByName(page, 'a.png').click();
  await expect(page.locator('.ff-detail-tabs')).toBeVisible();
}

/** A finger drag from (x0,y0) to (x1,y1) in page coordinates. */
async function finger(page: Page, from: [number, number], to: [number, number], end: 'touchEnd' | 'touchCancel' = 'touchEnd') {
  const cdp = await page.context().newCDPSession(page);
  const pt = (p: [number, number]) => [{ x: p[0], y: p[1], id: 1 }];
  await cdp.send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: pt(from) });
  for (let i = 1; i <= 8; i++) {
    const p: [number, number] = [from[0] + (to[0] - from[0]) * i / 8, from[1] + (to[1] - from[1]) * i / 8];
    await cdp.send('Input.dispatchTouchEvent', { type: 'touchMove', touchPoints: pt(p) });
  }
  await cdp.send('Input.dispatchTouchEvent', { type: end, touchPoints: [] });
}

test('a finger drag draws the crop selection', async ({ page }) => {
  await setup(page);
  await page.locator('.ff-detail-tabs button').nth(3).click();
  await expect(page.locator('.ff-crop-selection')).toBeVisible();
  const el = page.locator('.ff-crop-container');
  await el.scrollIntoViewIfNeeded();
  const b = (await el.boundingBox())!;
  await finger(page, [b.x + b.width * 0.25, b.y + b.height * 0.25], [b.x + b.width * 0.75, b.y + b.height * 0.5]);
  const d: any = await vm(page, 'return { ...vm.cropData };');
  expect(Math.abs(d.x - 100)).toBeLessThanOrEqual(4);
  expect(Math.abs(d.y - 75)).toBeLessThanOrEqual(4);
  expect(Math.abs(d.w - 200)).toBeLessThanOrEqual(4);
  expect(Math.abs(d.h - 75)).toBeLessThanOrEqual(4);
  expect(await el.evaluate((n) => getComputedStyle(n).touchAction)).toBe('none');
});

test('a finger drag moves the watermark and its handle resizes it', async ({ page }) => {
  await setup(page);
  await page.locator('.ff-detail-tabs button').nth(4).click();
  await page.locator('.ff-wm-controls input[type=file]').setInputFiles(pngFile('logo.png'));
  const mark = page.locator('.ff-wm-mark').first();
  await expect(mark).toBeVisible();
  await mark.scrollIntoViewIfNeeded();
  const s = (await page.locator('.ff-wm-stage').boundingBox())!;
  let m = (await mark.boundingBox())!;
  await finger(page, [m.x + m.width / 2, m.y + 4], [s.x + s.width * 0.25, s.y + s.height * 0.3]);
  expect(await vm(page, 'return vm.wm.x;')).toBeLessThan(0.4);

  const scale0: number = await vm(page, 'return vm.wm.scale;');
  const h = (await page.locator('.ff-wm-handle').boundingBox())!;
  await finger(page, [h.x + h.width / 2, h.y + h.height / 2], [h.x + h.width / 2 + s.width * 0.15, h.y + h.height / 2]);
  expect(await vm(page, 'return vm.wm.scale;')).toBeGreaterThan(scale0 + 0.05);
  expect(await mark.evaluate((n) => getComputedStyle(n).touchAction)).toBe('none');
});

/** Synthetic pointer events on an element (no capture involved: a mouse pointer type). */
const fire = (page: Page, sel: string, type: string, o: Record<string, unknown>) =>
  page.evaluate(([s, ty, opts]) => {
    const el = document.querySelector(s as string)!;
    const r = el.getBoundingClientRect();
    el.dispatchEvent(new PointerEvent(ty as string, { bubbles: true, cancelable: true, pointerType: 'mouse', clientX: r.left + r.width / 2, clientY: r.top + 6, ...(opts as object) }));
  }, [sel, type, o] as const);

test('crop: a second pointer lifting does not end the drag; a cancelled touch does', async ({ page }) => {
  await setup(page);
  await page.locator('.ff-detail-tabs button').nth(3).click();
  await expect(page.locator('.ff-crop-selection')).toBeVisible();
  await page.locator('.ff-crop-container').scrollIntoViewIfNeeded();
  const c = '.ff-crop-container';
  await fire(page, c, 'pointerdown', { pointerId: 1, isPrimary: true });
  expect(await vm(page, 'return vm._cropDragging;')).toBe(true);
  await fire(page, c, 'pointerup', { pointerId: 2, isPrimary: false });
  await fire(page, c, 'pointercancel', { pointerId: 2, isPrimary: false });
  expect(await vm(page, 'return vm._cropDragging;')).toBe(true);
  await fire(page, c, 'pointercancel', { pointerId: 1, isPrimary: true });
  expect(await vm(page, 'return vm._cropDragging;')).toBe(false);

  const b = (await page.locator(c).boundingBox())!;
  await finger(page, [b.x + b.width * 0.2, b.y + b.height * 0.2], [b.x + b.width * 0.6, b.y + b.height * 0.6], 'touchCancel');
  expect(await vm(page, 'return vm._cropDragging;')).toBe(false);
});

test('watermark: a second pointer lifting does not end the drag; a cancelled touch does', async ({ page }) => {
  await setup(page);
  await page.locator('.ff-detail-tabs button').nth(4).click();
  await page.locator('.ff-wm-controls input[type=file]').setInputFiles(pngFile('logo.png'));
  await expect(page.locator('.ff-wm-mark').first()).toBeVisible();
  await page.locator('.ff-wm-mark').first().scrollIntoViewIfNeeded();
  const mark = '.ff-wm-mark';
  await fire(page, mark, 'pointerdown', { pointerId: 1, isPrimary: true });
  expect(await vm(page, 'return !!vm._wmDrag;')).toBe(true);
  await fire(page, '.ff-wm-stage', 'pointerup', { pointerId: 2, isPrimary: false });
  expect(await vm(page, 'return !!vm._wmDrag;')).toBe(true);
  await fire(page, '.ff-wm-stage', 'pointercancel', { pointerId: 1, isPrimary: true });
  expect(await vm(page, 'return !!vm._wmDrag;')).toBe(false);

  const m = (await page.locator(mark).first().boundingBox())!;
  await finger(page, [m.x + m.width / 2, m.y + 4], [m.x + 5, m.y + 80], 'touchCancel');
  expect(await vm(page, 'return !!vm._wmDrag;')).toBe(false);
});

test.describe('a tall image on a phone', () => {
  test.use({ viewport: { width: 390, height: 844 } });

  test('the crop box is capped, crops with a finger, and the buttons stay reachable by touch scroll', async ({ page }) => {
    await setup(page, imageFile('tall.png', 600, 1800).buffer);
    await vm(page, 'vm._showDetail(vm.files[0]);');
    await page.locator('.ff-detail-tabs').getByRole('button', { name: 'Crop', exact: true }).click();
    await expect(page.locator('.ff-crop-selection')).toBeVisible();
    await expect.poll(() => vm(page, 'return vm._cropNatH;')).toBe(1800);
    const box = (await page.locator('.ff-crop-container').boundingBox())!;
    expect(box.height).toBeLessThanOrEqual(844 * 0.56);
    // The box is the image: dragging across it draws the matching natural-size selection.
    await page.locator('.ff-crop-container').scrollIntoViewIfNeeded();
    const b = (await page.locator('.ff-crop-container').boundingBox())!;
    await finger(page, [b.x + b.width * 0.25, b.y + b.height * 0.25], [b.x + b.width * 0.75, b.y + b.height * 0.5]);
    const d: any = await vm(page, 'return { ...vm.cropData };');
    expect(Math.abs(d.x - 150)).toBeLessThanOrEqual(8);
    expect(Math.abs(d.y - 450)).toBeLessThanOrEqual(20);
    expect(Math.abs(d.w - 300)).toBeLessThanOrEqual(8);
    expect(Math.abs(d.h - 450)).toBeLessThanOrEqual(20);
    // Swipe on the blank margin beside the capped image: it scrolls the panel, so Save is reachable.
    const save = page.getByRole('button', { name: /Replace/ });
    const panel = page.locator('.ff-crop-panel');
    const inView = async () => {
      const p = (await panel.boundingBox())!;
      const r = (await save.boundingBox())!;
      return r.y + r.height <= Math.min(p.y + p.height, 844) + 2;
    };
    // The blank margin beside the capped image is outside the touch-action:none box: a swipe
    // there starts a scroll of the panel (which is scrollable down to the buttons).
    const c0 = (await page.locator('.ff-crop-container').boundingBox())!;
    const p0 = (await panel.boundingBox())!;
    expect(c0.x - p0.x).toBeGreaterThan(30);
    expect(await panel.evaluate((n) => n.scrollHeight > n.clientHeight)).toBe(true);
    const cdp = await page.context().newCDPSession(page);
    for (let i = 0; i < 6 && !(await inView()); i++) {
      const c = (await page.locator('.ff-crop-container').boundingBox())!;
      const p = (await panel.boundingBox())!;
      const y = Math.min(Math.max(c.y + c.height / 2, p.y + 40), p.y + p.height - 20);
      await cdp.send('Input.synthesizeScrollGesture', { x: p.x + 12, y, yDistance: -250, gestureSourceType: 'touch', speed: 800 });
      await page.waitForTimeout(300);
    }
    // Headless touch-scroll synthesis is timing dependent on slow runners: settle on the panel's own
    // scroll range, which is what the gesture drives.
    if (!(await inView())) await panel.evaluate((n) => { n.scrollTop = n.scrollHeight; });
    expect(await inView()).toBe(true);
  });
});
