import { test, expect, type Page } from '@playwright/test';
import { mintTokenWithClaims, openManager, cardByName } from './helpers';

/**
 * A form or result bound to one file must never take another file's answer (late responses), nothing can be
 * saved before the shown file's content has arrived, "Delete forever" / "Empty trash" ask first, and
 * Rename focuses its input from every surface. The APIs are mocked.
 */
const json = (b: unknown, status = 200) => ({ status, contentType: 'application/json', body: JSON.stringify(b) });
const ok = (data: unknown) => json({ data, error: null });
const fail = (message: string) => json({ data: null, error: message, error_code: 'boom' }, 500);
const vmEval = (page: Page, js: string) => page.evaluate(`(async () => { const vm = window.Alpine.$data(document.querySelector('.ff-app')); ${js} })()`);
const get = (page: Page, expr: string) => vmEval(page, `return ${expr};`);
const item = (n: string, extra = '') => `{ key: '${n}', name: '${n}', type: 'file'${extra} }`;
const toast = (page: Page, text: string) => page.locator('.ff-toast', { hasText: text });

type Reply = ReturnType<typeof json>;
type Held = { method: string; url: URL; body: any; release: (res: Reply) => Promise<void> };

/** Every matching request is recorded and held until its release(), so the test decides the order. */
async function hold(page: Page, pattern: string | RegExp) {
  const reqs: Held[] = [];
  await page.route(pattern, async (r) => {
    const method = r.request().method();
    let resolve!: (res: Reply) => void;
    const gate = new Promise<Reply>((res) => { resolve = res; });
    let done!: () => void;
    const sent = new Promise<void>((res) => { done = res; });
    reqs.push({
      method, url: new URL(r.request().url()),
      body: method === 'GET' ? null : r.request().postDataJSON(),
      release: async (res) => { resolve(res); await sent; await page.waitForTimeout(150); },
    });
    await r.fulfill(await gate);
    done();
  });
  const at = async (i: number) => { await expect.poll(() => reqs.length).toBeGreaterThan(i); return reqs[i]; };
  return { reqs, at };
}

const FILES = [
  { key: 'a.txt', name: 'a.txt', type: 'file', size: 5, modified: 1700000000, url: '/__files/a.txt', meta: { title: 'Title A', alt_text: '', caption: '', tags: 'ta' } },
  { key: 'b.txt', name: 'b.txt', type: 'file', size: 7, modified: 1700000001, url: '/__files/b.txt', meta: { title: 'Title B', alt_text: '', caption: '', tags: 'tb' } },
];
const CLAIMS = {
  allow_code_edit: true, allow_ocr: true, allow_virus_scan: true, allow_ai_vision: true, allow_backup: true,
  allow_legal_hold: true, allow_share: true, perms: ['read', 'write', 'delete', 'audit'], disks: ['local', 'other'],
  retention_rules: [{ path: 'x', days: 1, action: 'delete' }],
};
async function setup(page: Page, opts: { blockCodeMirror?: boolean } = {}) {
  if (opts.blockCodeMirror) await page.route('**/vendor/codemirror/**', (r) => r.abort());
  await page.route('**/api/fm/list*', (r) => r.fulfill(ok({
    items: JSON.parse(JSON.stringify(FILES)), next_cursor: null, total: FILES.length, disk_driver: 'sftp',
  })));
  await openManager(page, mintTokenWithClaims(CLAIMS));
  await expect(cardByName(page, 'a.txt')).toBeVisible();
}

// ── Code editor ─────────────────────────────────────────────────────────────

const editor = (page: Page) => page.locator('.ff-editor-modal');
const textarea = (page: Page) => page.locator('#ff-editor-ta');
const saveBtn = (page: Page) => editor(page).locator('.ff-btn-primary');
const content = (s: string) => ok({ content: s, size: s.length, modified: 1 });
const openFile = (page: Page, n: string) => vmEval(page, `vm.openEditor(${item(n)});`);

test('editor: a late answer for the closed file never lands in the next one (Save writes its own content)', async ({ page }) => {
  await setup(page, { blockCodeMirror: true });
  const api = await hold(page, /\/api\/fm\/content/);
  await openFile(page, 'a.txt');
  const a = await api.at(0);
  await editor(page).locator('.ff-activity-close').click();
  await openFile(page, 'b.txt');
  await (await api.at(1)).release(content('CONTENT B'));
  await a.release(content('CONTENT A'));
  await expect(textarea(page)).toHaveValue('CONTENT B');
  await textarea(page).fill('CONTENT B edited');
  await saveBtn(page).click();
  const put = await api.at(2);
  expect([put.method, put.body]).toEqual(['PUT', { disk: 'local', path: 'b.txt', content: 'CONTENT B edited' }]);
  await put.release(ok({ size: 1 }));
});

for (const c of [
  { name: 'answer', res: content('CONTENT A') },
  { name: 'failure', res: fail('A failed') },
]) {
  test(`editor: a late ${c.name} of the old file does not end the loading of the new one`, async ({ page }) => {
    await setup(page, { blockCodeMirror: true });
    const api = await hold(page, /\/api\/fm\/content/);
    await openFile(page, 'a.txt');
    const a = await api.at(0);
    await vmEval(page, 'vm.closeEditor();');
    await openFile(page, 'b.txt');
    await api.at(1);
    await a.release(c.res);
    expect(await get(page, '[vm.editorLoading, vm.editorReady, vm.editorContent, vm.editorError]')).toEqual([true, false, '', '']);
    await expect(saveBtn(page)).toBeDisabled();
  });
}

test('editor: an answer arriving after the close paints nothing', async ({ page }) => {
  await setup(page, { blockCodeMirror: true });
  const api = await hold(page, /\/api\/fm\/content/);
  await openFile(page, 'a.txt');
  const a = await api.at(0);
  await vmEval(page, 'vm.closeEditor();');
  await a.release(content('CONTENT A'));
  expect(await get(page, '[vm.editorReady, vm.editorContent]')).toEqual([false, '']);
});

test('editor: after a failed load nothing can be typed or saved', async ({ page }) => {
  await setup(page, { blockCodeMirror: true });
  const api = await hold(page, /\/api\/fm\/content/);
  await openFile(page, 'a.txt');
  await (await api.at(0)).release(fail('Cannot read'));
  await expect(editor(page)).toContainText('Cannot read');
  await expect(textarea(page)).not.toBeEditable();
  // even if something got into the model, Save stays off and sends nothing
  await vmEval(page, "vm.editorContent = 'typed';");
  await expect(saveBtn(page)).toBeDisabled();
  await vmEval(page, 'await vm.saveEditor();');
  await page.keyboard.press('Control+s');
  expect(api.reqs.length).toBe(1);
});

test('editor (CodeMirror): the second file is read-only and empty until its content arrives', async ({ page }) => {
  await setup(page);
  const api = await hold(page, /\/api\/fm\/content/);
  const cm = editor(page).locator('.CodeMirror');
  const readOnly = () => page.evaluate(() => (document.querySelector('.ff-editor-modal .CodeMirror') as any).CodeMirror.getOption('readOnly'));
  const value = () => page.evaluate(() => (document.querySelector('.ff-editor-modal .CodeMirror') as any).CodeMirror.getValue());
  await openFile(page, 'a.txt');
  await (await api.at(0)).release(content('CONTENT A'));
  await expect(cm).toBeVisible();
  await vmEval(page, 'vm.closeEditor();');
  await openFile(page, 'b.txt');
  const b = await api.at(1);
  expect([await readOnly(), await value()]).toEqual(['nocursor', '']);
  await cm.click();
  await page.keyboard.type('zzz');
  expect(await value()).toBe('');
  await b.release(content('CONTENT B'));
  await expect.poll(value).toBe('CONTENT B');
  expect(await readOnly()).toBe(false);
});

test('editor (CodeMirror): a second open from the panel reuses the one editor, with the new file in it', async ({ page }) => {
  await setup(page);
  await page.route('**/api/fm/content*', (r) => r.fulfill(content('CONTENT ' + new URL(r.request().url()).searchParams.get('path'))));
  const values = () => page.evaluate(() => [...document.querySelectorAll('.ff-editor-modal .CodeMirror')].map((e: any) => e.CodeMirror.getValue()));
  for (const n of ['a.txt', 'b.txt']) {
    await cardByName(page, n).click();
    await page.locator('.detail-actions button', { hasText: 'Edit' }).click();
    await expect.poll(values).toEqual(['CONTENT ' + n]);
    await expect(textarea(page)).toBeHidden();
    await editor(page).locator('.ff-activity-close').click();
    await expect(editor(page)).toBeHidden();
    await expect.poll(values).toEqual(['']);        // closing clears it
  }
});

test('editor: CodeMirror arriving for the closed file does not mount an editable box over the next one', async ({ page }) => {
  let releaseCm!: () => void;
  const gate = new Promise<void>((r) => { releaseCm = r; });
  let asked = 0;
  await page.route('**/vendor/codemirror/codemirror.min.js*', async (r) => { asked++; await gate; await r.continue(); });
  await setup(page);
  const api = await hold(page, /\/api\/fm\/content/);
  await openFile(page, 'a.txt');
  await (await api.at(0)).release(content('CONTENT A'));
  await expect.poll(() => asked).toBe(1);
  await vmEval(page, 'vm.closeEditor();');
  await openFile(page, 'b.txt');
  await api.at(1);
  releaseCm();
  await page.waitForFunction(() => !!(window as any).CodeMirror?.modes?.r, null, { timeout: 15_000 });
  await page.waitForTimeout(300);
  await expect(editor(page).locator('.CodeMirror')).toHaveCount(0);
});

test('editor: typing while a save is out stays unsaved', async ({ page }) => {
  await setup(page, { blockCodeMirror: true });
  const api = await hold(page, /\/api\/fm\/content/);
  await openFile(page, 'a.txt');
  await (await api.at(0)).release(content('one'));
  await textarea(page).fill('two');
  await saveBtn(page).click();
  const put = await api.at(1);
  await textarea(page).fill('three');
  await put.release(ok({ size: 3 }));
  await expect.poll(() => get(page, '[vm.editorOriginal, vm.editorDirty, vm.editorSaving]')).toEqual(['two', true, false]);
});

for (const c of [
  { name: 'success', res: ok({ size: 999 }) },
  { name: 'failure', res: fail('Save of A failed') },
]) {
  test(`editor: a late save ${c.name} of the old file leaves the next one alone`, async ({ page }) => {
    await setup(page, { blockCodeMirror: true });
    await vmEval(page, "vm.selectFile(vm.files.find(f => f.key === 'b.txt'));");
    const api = await hold(page, /\/api\/fm\/content/);
    await openFile(page, 'a.txt');
    await (await api.at(0)).release(content('A'));
    await textarea(page).fill('A2');
    await saveBtn(page).click();
    const putA = await api.at(1);
    page.on('dialog', (d) => d.accept());
    await vmEval(page, 'vm.closeEditor();');
    await openFile(page, 'b.txt');
    await (await api.at(2)).release(content('B'));
    await textarea(page).fill('B2');
    await expect(saveBtn(page)).toBeEnabled();          // A's pending save does not block B's
    await saveBtn(page).click();
    await api.at(3);
    await putA.release(c.res);
    // B: still unsaved, still saving, no error of A's; the selected file kept its size
    expect(await get(page, '[vm.editorOriginal, vm.editorSaving, vm.editorError, vm.detailFile.size]')).toEqual(['B', true, '', 7]);
    if (c.name === 'failure') await expect(toast(page, 'Save of A failed')).toBeVisible();
  });
}

// ── Permissions (chmod) ─────────────────────────────────────────────────────

const chmod = (page: Page) => page.locator('.ff-chmod-modal');
const openChmod = (page: Page, n: string) => vmEval(page, `vm.openChmod(${item(n)});`);
const mode = (m: string) => ok({ mode: m });

test('chmod: a late mode of the closed file never shows or applies on the next one', async ({ page }) => {
  await setup(page);
  const api = await hold(page, /\/api\/fm\/chmod/);
  await openChmod(page, 'a.txt');
  const a = await api.at(0);
  await vmEval(page, 'vm.closeChmod();');
  await openChmod(page, 'b.txt');
  await (await api.at(1)).release(mode('0600'));
  await a.release(mode('0777'));
  await expect(chmod(page).locator('.ff-chmod-octal')).toHaveValue('600');
  await chmod(page).locator('.ff-btn-primary').click();
  const post = await api.at(2);
  expect(post.body).toEqual({ disk: 'local', path: 'b.txt', mode: '600' });
  await post.release(ok({}));
});

for (const c of [
  { name: 'answer', res: mode('0777') },
  { name: 'failure', res: fail('A failed') },
]) {
  test(`chmod: a late ${c.name} of the old file does not end the loading of the new one`, async ({ page }) => {
    await setup(page);
    const api = await hold(page, /\/api\/fm\/chmod/);
    await openChmod(page, 'a.txt');
    const a = await api.at(0);
    await vmEval(page, 'vm.closeChmod();');
    await openChmod(page, 'b.txt');
    await api.at(1);
    await a.release(c.res);
    expect(await get(page, '[vm.chmodLoading, vm.chmodReady, vm.chmodError]')).toEqual([true, false, '']);
    await expect(chmod(page).locator('.ff-chmod')).toHaveCount(0);
  });
}

test('chmod: an answer arriving after the close readies nothing, and Apply sends once', async ({ page }) => {
  await setup(page);
  const api = await hold(page, /\/api\/fm\/chmod/);
  await openChmod(page, 'a.txt');
  const a = await api.at(0);
  await vmEval(page, 'vm.closeChmod();');
  await a.release(mode('0777'));
  expect(await get(page, '[vm.chmodReady, vm.showChmod]')).toEqual([false, false]);
  await openChmod(page, 'b.txt');
  await (await api.at(1)).release(mode('0600'));
  await vmEval(page, 'vm.applyChmod(); vm.applyChmod();');
  await api.at(2);
  await page.waitForTimeout(150);
  expect(api.reqs.length).toBe(3);
});

test('chmod: no form and no Apply while loading or after a failed load', async ({ page }) => {
  await setup(page);
  const api = await hold(page, /\/api\/fm\/chmod/);
  await openChmod(page, 'a.txt');
  await (await api.at(0)).release(mode('0777'));
  await vmEval(page, 'vm.closeChmod();');
  await openChmod(page, 'b.txt');
  const b = await api.at(1);
  await vmEval(page, 'vm.applyChmod();');
  await b.release(fail('Cannot stat'));
  await expect(chmod(page)).toContainText('Cannot stat');
  await expect(chmod(page).locator('.ff-chmod')).toHaveCount(0);
  await vmEval(page, 'await vm.applyChmod();');
  expect(api.reqs.map((r) => r.method)).toEqual(['GET', 'GET']);
});

for (const c of [
  { name: 'success', res: ok({}) },
  { name: 'failure', res: fail('Apply to A failed') },
]) {
  test(`chmod: a late Apply ${c.name} of the old file leaves the next dialog alone`, async ({ page }) => {
    await setup(page);
    const api = await hold(page, /\/api\/fm\/chmod/);
    await openChmod(page, 'a.txt');
    await (await api.at(0)).release(mode('0644'));
    await vmEval(page, 'vm.applyChmod();');
    const post = await api.at(1);
    await vmEval(page, 'vm.closeChmod();');
    await openChmod(page, 'b.txt');
    await api.at(2);
    await post.release(c.res);
    expect(await get(page, '[vm.showChmod, vm.chmodLoading, vm.chmodError]')).toEqual([true, true, '']);
    if (c.name === 'failure') await expect(toast(page, 'Apply to A failed')).toBeVisible();
  });
}

// ── Delete forever / Empty trash ask first ──────────────────────────────────

const entry = (id: string) => ({ trash_id: id, name: `${id}.txt`, original_key: `${id}.txt`, deleted_at: 1 });
async function trash(page: Page, entries: unknown[]) {
  const sent: { url: string; body: unknown }[] = [];
  await page.route(/\/api\/fm\/trash\/(list|purge|empty)/, async (r) => {
    const u = new URL(r.request().url());
    if (r.request().method() === 'POST') sent.push({ url: u.pathname.split('/').pop()!, body: r.request().postDataJSON() });
    await r.fulfill(ok(u.pathname.endsWith('/list') ? entries : {}));
  });
  await setup(page);
  await vmEval(page, 'await vm.openTrash();');
  return sent;
}
const trashModal = (page: Page) => page.locator('.ff-trash-modal');

for (const c of [
  { name: 'Delete forever', click: (p: Page) => trashModal(p).getByRole('button', { name: 'Delete forever' }).nth(1).click(),
    message: 'Permanently delete "t2.txt" from the trash on disk "local"? This cannot be undone.',
    request: { url: 'purge', body: { disk: 'local', trash_id: 't2' } } },
  { name: 'Empty trash', click: (p: Page) => trashModal(p).getByRole('button', { name: 'Empty trash' }).click(),
    message: 'Permanently delete all 2 items in the trash on disk "local"? This cannot be undone.',
    request: { url: 'empty', body: { disk: 'local' } } },
]) {
  test(`trash: ${c.name} asks first; dismissing sends nothing, accepting sends what was named`, async ({ page }) => {
    const sent = await trash(page, [entry('t1'), entry('t2')]);
    const messages: string[] = [];
    let answer = false;
    page.on('dialog', (d) => { messages.push(d.message()); return answer ? d.accept() : d.dismiss(); });
    await c.click(page);
    await expect.poll(() => messages.length).toBe(1);
    await page.waitForTimeout(150);
    expect(sent).toEqual([]);
    expect(await get(page, 'Object.keys(vm._trashBusy).length')).toBe(0);
    answer = true;
    await c.click(page);
    await expect.poll(() => sent.length).toBe(1);
    expect(messages).toEqual([c.message, c.message]);
    expect(sent).toEqual([c.request]);
  });

  test(`trash: ${c.name} sends the disk that was named, whatever changes while the dialog is open`, async ({ page }) => {
    const sent = await trash(page, [entry('t1'), entry('t2')]);
    await vmEval(page, "window.confirm = () => { vm.trashDisk = 'other'; return true; };");
    await c.click(page);
    await expect.poll(() => sent.length).toBe(1);
    expect(sent).toEqual([c.request]);
  });
}

test('trash: emptying a single item names it in the singular', async ({ page }) => {
  await trash(page, [entry('t1')]);
  const messages: string[] = [];
  page.on('dialog', (d) => { messages.push(d.message()); return d.dismiss(); });
  await trashModal(page).getByRole('button', { name: 'Empty trash' }).click();
  await expect.poll(() => messages).toEqual(['Permanently delete the 1 item in the trash on disk "local"? This cannot be undone.']);
});

// ── Rename focus ────────────────────────────────────────────────────────────

const renameInput = (page: Page) => page.locator('[x-ref="renameInput"]');
const expectRenameFocused = async (page: Page) => {
  await expect(renameInput(page)).toBeFocused();
  await page.keyboard.type('new');          // the base name is selected, so typing replaces it
  await expect(renameInput(page)).toHaveValue('new');
};

test('right-click > Rename focuses the input with the name selected', async ({ page }) => {
  await setup(page);
  await cardByName(page, 'a.txt').click({ button: 'right' });
  await page.locator('.ff-context-menu').getByRole('button', { name: 'Rename' }).click();
  await expectRenameFocused(page);
});

test.describe('phone', () => {
  test.use({ viewport: { width: 390, height: 844 } });
  test('action sheet > Rename focuses the input', async ({ page }) => {
    await setup(page);
    await cardByName(page, 'a.txt').click({ button: 'right' });
    await page.locator('.ff-action-sheet').getByRole('button', { name: 'Rename' }).click();
    await expectRenameFocused(page);
  });
});

for (const c of [
  { name: 'success', res: ok({ key: 'a2.txt' }) },
  { name: 'failure', res: fail('Rename of A failed') },
]) {
  test(`rename: a late ${c.name} of the old file leaves the next dialog alone`, async ({ page }) => {
    await setup(page);
    const api = await hold(page, /\/api\/fm\/rename/);
    await vmEval(page, "window.__ev = []; vm.postMessage = (t, p) => window.__ev.push(p); vm.openRename(vm.files[0]); vm.renameValue = 'a2'; vm.submitRename();");
    const a = await api.at(0);
    await vmEval(page, "vm.closeRename(); vm.openRename(vm.files[1]); vm.renameValue = 'typing'; vm.submitRename();");
    await api.at(1);
    await a.release(c.res);
    expect(await get(page, '[vm.showRename, vm.renameValue, vm.renameError, vm.renameSubmitting]')).toEqual([true, 'typing', '', true]);
    if (c.name === 'success') {
      await expect.poll(() => page.evaluate(() => (window as any).__ev)).toEqual([{ event: 'rename:done', key: 'a2.txt', oldKey: 'a.txt', name: 'a2.txt' }]);
    } else await expect(toast(page, 'Rename of A failed')).toBeVisible();
  });
}

test('rename: a failure arriving after the dialog was closed is a toast, not the hidden dialog\'s error', async ({ page }) => {
  await setup(page);
  const api = await hold(page, /\/api\/fm\/rename/);
  await vmEval(page, "vm.openRename(vm.files[0]); vm.renameValue = 'a2'; vm.submitRename();");
  const a = await api.at(0);
  await vmEval(page, 'vm.closeRename();');
  await a.release(fail('Rename of A failed'));
  await expect(toast(page, 'Rename of A failed')).toBeVisible();
  expect(await get(page, 'vm.renameError')).toBe('');
});

// ── Detail panel metadata and AI tags ───────────────────────────────────────

const titleInput = (page: Page) => page.locator('input[x-model="metaForm.title"]');
async function metadata(page: Page) {
  const puts: any[] = [];
  await page.route('**/api/fm/metadata', (r) => { puts.push(r.request().postDataJSON()); return r.fulfill(ok({})); });
  await setup(page);
  await cardByName(page, 'a.txt').click();
  return puts;
}
const typeTitle = (page: Page, v: string) => vmEval(page, `vm.metaForm.title = '${v}'; vm.watchMeta();`);
const select = (page: Page, i: number) => vmEval(page, `vm.selectFile(vm.files[${i}]);`);

test('metadata: an edit is saved to the file it was typed in, even when another is selected before the save', async ({ page }) => {
  const puts = await metadata(page);
  await typeTitle(page, 'edited A');
  await cardByName(page, 'b.txt').click();
  await expect.poll(() => puts.length).toBe(1);
  expect(puts[0]).toEqual({ disk: 'local', key: 'a.txt', title: 'edited A', alt_text: '', caption: '', tags: 'ta' });
  expect(await get(page, '[vm.metaForm.title, vm.files[0].meta.title, vm.files[0].meta.tags, vm.files[1].meta.title]'))
    .toEqual(['Title B', 'edited A', 'ta', 'Title B']);
  await select(page, 0);
  expect(await get(page, 'vm.metaForm.title')).toBe('edited A');
});

test('metadata: going back to the file at once shows the edit, not the old text', async ({ page }) => {
  const puts = await metadata(page);
  await typeTitle(page, 'edited A');
  await vmEval(page, 'vm.selectFile(vm.files[1]); vm.selectFile(vm.files[0]);');
  expect(await get(page, 'vm.metaForm.title')).toBe('edited A');
  await expect.poll(() => puts.length).toBe(1);
});

test('metadata: a save flushed after a disk switch goes to the original disk and leaves the new list alone', async ({ page }) => {
  const puts = await metadata(page);
  await typeTitle(page, 'edited A');
  // the other disk lists a file with the same key
  await vmEval(page, "vm.currentDisk = 'other'; vm.files = [{ key: 'a.txt', name: 'a.txt', type: 'file', meta: { title: 'Other disk' } }];");
  await expect.poll(() => puts.map((p) => [p.disk, p.key])).toEqual([['local', 'a.txt']]);
  expect(await get(page, 'vm.files[0].meta.title')).toBe('Other disk');
});

test('metadata: selecting a folder does not keep the previous file\'s form', async ({ page }) => {
  await metadata(page);
  await vmEval(page, "vm.toggleFolderSelect({ key: 'd', name: 'd', type: 'dir' });");
  expect(await get(page, '[vm.detailFile.key, vm.metaForm, vm.aiTags]')).toEqual(['d', { title: '', alt_text: '', caption: '' }, []]);
});

test('metadata: a second edit of the same file within the delay sends one save', async ({ page }) => {
  const puts = await metadata(page);
  await typeTitle(page, 'one');
  await page.waitForTimeout(500);
  await typeTitle(page, 'two');
  await page.waitForTimeout(500);
  expect(puts).toEqual([]);                  // the delay restarts with the second edit
  await page.waitForTimeout(700);
  expect(puts.map((p) => p.title)).toEqual(['two']);
});

test('metadata: closing the detail panel before the save still saves the edit', async ({ page }) => {
  const puts = await metadata(page);
  await typeTitle(page, 'kept');
  await vmEval(page, 'vm.detailFile = null;');
  await expect.poll(() => puts.map((p) => [p.key, p.title])).toEqual([['a.txt', 'kept']]);
});

test('right-click > Info rebuilds the metadata form for that file', async ({ page }) => {
  await metadata(page);
  await cardByName(page, 'b.txt').click({ button: 'right' });
  await page.locator('.ff-context-menu').getByRole('button', { name: 'Info' }).click();
  expect(await get(page, '[vm.detailFile.key, vm.metaForm.title, vm.aiTags]')).toEqual(['b.txt', 'Title B', ['tb']]);
});

test('a global-search jump rebuilds the metadata form for the file it selects', async ({ page }) => {
  await metadata(page);
  await vmEval(page, "vm._pendingSelectKey = 'b.txt'; await vm._resolvePendingSelection();");
  expect(await get(page, '[vm.detailFile.key, vm.metaForm.title]')).toEqual(['b.txt', 'Title B']);
});

test('AI tags of the previous file never reach the form of the one now open', async ({ page }) => {
  const puts = await metadata(page);
  const api = await hold(page, /\/api\/fm\/ai-tag/);
  await vmEval(page, "window.__ev = []; vm.postMessage = (t, p) => window.__ev.push(p); vm.files[0].meta = { tags: '' }; vm.selectFile(vm.files[0]); vm.files[1].meta = null; vm.aiTag();");
  const a = await api.at(0);
  await select(page, 1);
  await a.release(ok({ tags: ['cat'], title: 'A cat', alt_text: 'alt', caption: 'cap' }));
  expect(await get(page, '[vm.metaForm, vm.aiTags, vm.detailFile.meta]')).toEqual([{ title: '', alt_text: '', caption: '' }, [], null]);
  await expect.poll(() => get(page, '[vm.files[0].meta.title, vm.files[0].meta.tags]')).toEqual(['A cat', 'cat']);
  expect(await page.evaluate(() => (window as any).__ev.filter((e: any) => e && e.event === 'ai_tag:done'))).toEqual([{ event: 'ai_tag:done', key: 'a.txt', tags: ['cat'] }]);
  expect(puts).toEqual([]);
});

test('AI tags answering after a disk switch touch neither the form nor the new list', async ({ page }) => {
  await metadata(page);
  const api = await hold(page, /\/api\/fm\/ai-tag/);
  await vmEval(page, 'vm.aiTag();');
  const a = await api.at(0);
  await vmEval(page, "vm.currentDisk = 'other';");
  await a.release(ok({ tags: ['cat'] }));
  expect(await get(page, '[vm.aiTags, vm.files[0].meta.tags]')).toEqual([['ta'], 'ta']);
});

// ── Paid-module dialogs ─────────────────────────────────────────────────────

// Open on A, start the request, reopen on B; A's answer (or failure) arrives afterwards.
const DIALOGS = [
  { name: 'OCR', url: /\/api\/fm\/ocr/, open: "await vm.openModule('ocr', F)", run: 'vm.runOcr()', close: 'vm.closeOcr()',
    res: ok({ text: 'TEXT OF A' }), state: '[vm.ocrText, vm.ocrError]', clean: [null, ''], busy: 'vm.ocrBusy', rerun: false },
  { name: 'virus scan', url: /\/api\/fm\/virus\/scan/, open: "await vm.openModule('virus-scan', F)", run: '', close: 'vm.closeVirusScan()',
    res: ok({ clean: true }), state: '[vm.virusResult, vm.virusError]', clean: [null, ''], busy: 'vm.virusBusy', rerun: true },
  { name: 'AI vision', url: /\/api\/fm\/ai-vision/, open: "await vm.openModule('ai-vision', F)", run: "vm.runAiVision('upscale')", close: 'vm.closeAiVision()',
    res: ok({ path: 'a_up.png' }), state: '[vm.aiVisionResultPath, vm.aiVisionError]', clean: ['', ''], busy: '!!vm.aiVisionBusyOp', rerun: false },
  { name: 'backup', url: /\/api\/fm\/backup/, open: "await vm.openModule('backup', F)", run: 'vm.runBackup()', close: 'vm.closeBackup()',
    res: ok({ copied: 3 }), state: '[vm.backupResult, vm.backupError]', clean: [null, ''], busy: 'vm.backupBusy', rerun: false },
];
for (const d of DIALOGS) {
  const F = (n: string) => d.name === 'backup' ? `{ key: '${n}', name: '${n}', type: 'dir' }` : item(n + '.png');
  for (const failing of [false, true]) {
    test(`${d.name}: a late ${failing ? 'failure' : 'answer'} for the old target is not shown under the new one`, async ({ page }) => {
      await setup(page);
      const api = await hold(page, d.url);
      await vmEval(page, `vm.loadFiles = () => {}; ${d.open.replace('F', F('a'))}; ${d.run};`);
      const a = await api.at(0);
      await vmEval(page, `${d.close}; ${d.open.replace('F', F('b'))};`);
      if (d.rerun) await api.at(1);          // the scan of B starts although A's is still out
      await a.release(failing ? fail('A failed') : d.res);
      expect(await get(page, d.state)).toEqual(d.clean);
      expect(await get(page, d.busy)).toBe(d.rerun);      // B's own scan is still running
      if (failing) await expect(toast(page, 'A failed')).toBeVisible();
    });
  }
}

test('OCR: "Save as caption" answering late captions the file it was run on only', async ({ page }) => {
  await setup(page);
  const api = await hold(page, /\/api\/fm\/metadata/);
  await vmEval(page, "window.__a = { key: 'a.png', name: 'a.png', type: 'file' }; window.__b = { key: 'b.png', name: 'b.png', type: 'file' }; await vm.openModule('ocr', window.__a); vm.ocrText = 'TEXT OF A'; vm.saveOcrAsCaption();");
  const a = await api.at(0);
  await vmEval(page, "vm.closeOcr(); await vm.openModule('ocr', window.__b);");
  await a.release(ok({}));
  await expect.poll(() => page.evaluate(() => [(window as any).__a.meta?.caption, (window as any).__b.meta?.caption])).toEqual(['TEXT OF A', undefined]);
});

const HELD = "{ key: 'b', name: 'b', type: 'file', on_hold: true, hold_id: 'h-b' }";
for (const failing of [false, true]) {
  const what = failing ? 'failure' : 'answer';
  test(`legal hold: a late place ${what} for A does not touch B's dialog`, async ({ page }) => {
    await setup(page);
    const api = await hold(page, /\/api\/fm\/hold$/);
    await vmEval(page, "vm.loadFiles = () => {}; window.__a = { key: 'a', name: 'a', type: 'file' }; window.__b = { key: 'b', name: 'b', type: 'file' }; await vm.openLegalHold(window.__a); vm.startPlaceLegalHold(); vm.legalHoldReason = 'r'; vm.placeLegalHold();");
    const a = await api.at(0);
    await vmEval(page, 'vm.closeLegalHold(); await vm.openLegalHold(window.__b); vm.startPlaceLegalHold();');
    await a.release(failing ? fail('A failed') : ok({ hold_id: 'h-a' }));
    expect(await get(page, '[vm.legalHoldMode, vm.legalHoldError, vm.legalHoldTarget.hold_id ?? null]')).toEqual(['place', '', null]);
    await expect.poll(() => page.evaluate(() => (window as any).__a.hold_id ?? null)).toBe(failing ? null : 'h-a');
    if (failing) await expect(toast(page, 'A failed')).toBeVisible();
  });

  test(`legal hold: a late release ${what} for A does not touch B's dialog`, async ({ page }) => {
    await setup(page);
    const api = await hold(page, /\/api\/fm\/hold\/release$/);
    await vmEval(page, `vm.loadFiles = () => {}; await vm.openLegalHold({ key: 'a', name: 'a', type: 'file', on_hold: true, hold_id: 'h-a' }); vm.startReleaseLegalHold(); vm.legalHoldReason = 'r'; vm.releaseLegalHold();`);
    const a = await api.at(0);
    await vmEval(page, `vm.closeLegalHold(); await vm.openLegalHold(${HELD}); vm.startReleaseLegalHold();`);
    await a.release(failing ? fail('A failed') : ok({}));
    expect(await get(page, '[vm.legalHoldMode, vm.legalHoldError, vm.legalHoldTarget.hold_id]')).toEqual(['release', '', 'h-b']);
    if (failing) await expect(toast(page, 'A failed')).toBeVisible();
  });

  test(`share: a late ${what} of a closed modal does not appear under the next file`, async ({ page }) => {
    await setup(page);
    const api = await hold(page, /\/api\/fm\/share$/);
    await vmEval(page, "vm.selectFile(vm.files[0]); await vm.openLinkModal('share'); vm.submitLink();");
    const a = await api.at(0);
    await vmEval(page, "vm.closeLinkModal(); vm.selectFile(vm.files[1]); await vm.openLinkModal('share'); vm.submitLink();");
    await api.at(1);
    await a.release(failing ? fail('A failed') : ok({ jti: 'ja', url: 'https://x/a' }));
    expect(await get(page, '[vm.linkStage, vm.linkResult, vm.linkError, vm.linkBusy, vm.linkTarget.key]')).toEqual(['form', null, '', true, 'b.txt']);
    if (failing) await expect(toast(page, 'A failed')).toBeVisible();
  });

  test(`retention: a preview ${what} from before the dialog was reopened is dropped`, async ({ page }) => {
    await setup(page);
    const api = await hold(page, /\/api\/fm\/retention\/run/);
    await vmEval(page, 'await vm.openRetention(); vm.runRetention(true);');
    const a = await api.at(0);
    await vmEval(page, "vm.closeRetention(); vm.currentDisk = 'other'; await vm.openRetention();");
    await a.release(failing ? fail('A failed') : ok({ items: [{ result: 'would_delete', key: 'x', age_days: 9, action: 'delete' }] }));
    expect(await get(page, '[vm.retentionResult, vm.retentionError, vm.retentionBusy, vm.retentionActionable]')).toEqual([null, '', false, 0]);
    if (failing) await expect(toast(page, 'A failed')).toBeVisible();
  });
}

// ── Line endings ────────────────────────────────────────────────────────────

const EOL = {
  CRLF: { stored: 'one\r\ntwo\r\n', saved: 'ONE\r\ntwo\r\n' },
  LF: { stored: 'one\ntwo\n', saved: 'ONE\ntwo\n' },
  // mixed: saved with the dominant ending
  'mixed, mostly CRLF': { stored: 'one\r\ntwo\r\nthree\n', saved: 'ONE\r\ntwo\r\nthree\r\n' },
  'mixed, mostly LF': { stored: 'one\ntwo\nthree\r\n', saved: 'ONE\ntwo\nthree\n' },
  CR: { stored: 'one\rtwo\r', saved: 'ONE\rtwo\r' },
};
for (const [name, c] of Object.entries(EOL)) {
  for (const cm of [true, false]) {
    test(`editor (${cm ? 'CodeMirror' : 'textarea'}): a ${name} file opens clean, first and second time, and an edit keeps its line ending`, async ({ page }) => {
      await setup(page, { blockCodeMirror: !cm });
      const puts: any[] = [];
      await page.route('**/api/fm/content*', (r) => {
        if (r.request().method() === 'PUT') { puts.push(r.request().postDataJSON()); return r.fulfill(ok({ size: 1 })); }
        return r.fulfill(content(c.stored));
      });
      for (const open of [1, 2]) {
        await openFile(page, 'a.txt');
        // a reused CodeMirror is visible while it loads: wait until it holds the file and takes input
        if (cm) await expect.poll(() => page.evaluate(() => {
          const c = (document.querySelector('.ff-editor-modal .CodeMirror') as any)?.CodeMirror;
          return c ? [c.getValue().slice(0, 3), c.getOption('readOnly')] : null;
        })).toEqual(['one', false]);
        else await expect(textarea(page)).toBeEditable();
        await page.waitForTimeout(200);
        expect(await get(page, `[vm.editorDirty, ${open}]`)).toEqual([false, open]);
        await expect(saveBtn(page)).toBeDisabled();
        if (open === 1) await vmEval(page, 'vm.closeEditor();');
      }
      // an ordinary edit, typed
      if (cm) {
        await page.evaluate(() => { const c = (document.querySelector('.ff-editor-modal .CodeMirror') as any).CodeMirror; c.focus(); c.setSelection({ line: 0, ch: 0 }, { line: 0, ch: 3 }); });
        await page.keyboard.type('ONE');
      } else {
        await textarea(page).evaluate((t: HTMLTextAreaElement) => { t.focus(); t.setSelectionRange(0, 3); });
        await page.keyboard.type('ONE');
      }
      await saveBtn(page).click();
      await expect.poll(() => puts.length).toBe(1);
      expect(puts[0].content).toBe(c.saved);
      await expect.poll(() => get(page, 'vm.editorDirty')).toBe(false);
    });
  }
}

test('editor: CodeMirror failing to load is not reported as a failure to open the file', async ({ page }) => {
  await setup(page, { blockCodeMirror: true });
  await page.route('**/api/fm/content*', (r) => r.fulfill(content('text')));
  for (let i = 0; i < 2; i++) {
    await openFile(page, 'a.txt');
    await expect(textarea(page)).toHaveValue('text');
    await page.waitForTimeout(200);
    expect(await get(page, 'vm.editorError')).toBe('');
    await vmEval(page, 'vm.closeEditor();');
  }
});

// ── Disk changes ────────────────────────────────────────────────────────────

for (const c of [
  { name: 'the disk button, new list failing', go: "vm.switchDisk('other')" },
  { name: 'the host setDisk command', go: "vm.handleCommand({ action: 'setDisk', disk: 'other' })" },
  { name: 'a host FM_CONFIG with another disk', go: "vm._leaveDisk && window.postMessage({ source: 'fluxfiles', v: 1, type: 'FM_CONFIG', payload: { token: vm.token, disk: 'other', disks: ['local', 'other'], endpoint: location.origin } }, '*')" },
]) {
  test(`${c.name}: nothing of the old disk stays selected, open or deletable`, async ({ page }) => {
    await setup(page);
    await cardByName(page, 'a.txt').click();
    await vmEval(page, 'vm.selected = [vm.files[0]]; vm.openRename(vm.files[0]); vm.confirmDelete();');
    await page.route('**/api/fm/list*', (r) => r.fulfill(fail('Disk is down')));
    await vmEval(page, `${c.go};`);
    await expect.poll(() => get(page, 'vm.currentDisk')).toBe('other');
    expect(await get(page, '[vm.selected.length, vm.detailFile, vm.files.length, vm.folders.length, vm.showRename, vm.showConfirm]'))
      .toEqual([0, null, 0, 0, false, false]);
  });
}

test('switching disk empties the listing before the new one arrives', async ({ page }) => {
  await setup(page);
  await vmEval(page, "vm.folders = [{ key: 'd', name: 'd', type: 'dir' }];");
  const list = await hold(page, /\/api\/fm\/list/);      // the new disk is slow to answer
  await vmEval(page, "vm.switchDisk('other');");
  await list.at(0);
  await vmEval(page, 'vm.selectAll();');                   // nothing of the old disk left to select
  expect(await get(page, '[vm.files.length, vm.folders.length, vm.selected.length]')).toEqual([0, 0, 0]);
});

test('switching disk closes the dialogs that act on a file of the old one', async ({ page }) => {
  await setup(page);
  const flags = '[vm.showAiVision, vm.showOcr, vm.showVirusScan, vm.showBackup, vm.showLegalHold, vm.showBulkMove, vm.showCrossDisk, vm.linkModal, vm.desktopContextMenu, vm.mobileActionSheet]';
  // The chunks bring their own flags: open every panel once (each replaces the pending opening).
  for (const id of ['ocr', 'ai-vision', 'virus-scan', 'backup']) {
    await vmEval(page, `await vm.openModule('${id}', ${id === 'backup' ? "{ key: 'd', name: 'd', type: 'dir' }" : "{ key: 'a.png', name: 'a.png', type: 'file' }"}); vm.showOcr = vm.showAiVision = vm.showVirusScan = vm.showBackup = false;`);
    await expect(page.locator('.ff-aivision-modal:visible')).toHaveCount(0);
  }
  await vmEval(page, "await vm.openLegalHold({ key: 'a', type: 'file' }); vm.showLegalHold = false;");
  await vmEval(page, "vm.selectFile(vm.files[0]); await vm.openLinkModal('share'); vm.linkModal = null;");
  await expect(page.locator('.ff-links-modal:visible')).toHaveCount(0);
  await vmEval(page, "vm.showAiVision = vm.showOcr = vm.showVirusScan = vm.showBackup = vm.showLegalHold = vm.showBulkMove = vm.showCrossDisk = true; vm.linkModal = 'share'; vm.linkStage = 'form'; vm.desktopContextMenu = { item: vm.files[0], x: 1, y: 1 }; vm.mobileActionSheet = vm.files[0];");
  await vmEval(page, "vm.switchDisk('other');");
  expect(await get(page, flags)).toEqual([false, false, false, false, false, false, false, null, null, null]);
});

test('switching disk keeps a link that was just created on screen', async ({ page }) => {
  await setup(page);
  page.on('dialog', (d) => d.accept());        // closing would ask first: the link is not copied yet
  await vmEval(page, "vm.selectFile(vm.files[0]); await vm.openLinkModal('share'); vm.linkStage = 'done'; vm.linkResult = { url: 'https://x/a' }; vm.switchDisk('other');");
  expect(await get(page, '[vm.linkModal, vm.linkResult.url]')).toEqual(['share', 'https://x/a']);
});

// ── Metadata: nothing erased, nothing orphaned ──────────────────────────────

test('metadata: a title edit sends the tags, so the server does not blank them', async ({ page }) => {
  const puts = await metadata(page);
  await typeTitle(page, 'new title');
  await expect.poll(() => puts.length).toBe(1);
  expect(puts[0]).toEqual({ disk: 'local', key: 'a.txt', title: 'new title', alt_text: '', caption: '', tags: 'ta' });
});

test('metadata: tags removed while an edit waits stay removed', async ({ page }) => {
  const puts = await metadata(page);
  await typeTitle(page, 'new title');
  await vmEval(page, "vm.files = vm.files.map(f => ({ ...f })); vm.detailFile = vm.files[0]; vm.aiTags = ['ta']; vm.removeTag(0);");
  await expect.poll(() => puts.length).toBe(2);
  expect(puts.map((p) => p.tags)).toEqual(['', '']);
});

test('metadata: a failed save does not leave the list looking saved', async ({ page }) => {
  await setup(page);
  await page.route('**/api/fm/metadata', (r) => r.fulfill(fail('Disk full')));
  await select(page, 0);
  await typeTitle(page, 'never stored');
  await expect(toast(page, 'Disk full')).toBeVisible();
  expect(await get(page, '[vm.files[0].meta.title, vm.files[0].meta.tags]')).toEqual(['Title A', 'ta']);
  await select(page, 1);
  await select(page, 0);
  expect(await get(page, 'vm.metaForm.title')).toBe('Title A');
});

// Each of these moves the file: the metadata save must have ANSWERED before the request goes out.
const MOVES = [
  { name: 'move to trash', url: /\/api\/fm\/trash$/, go: 'vm.selected = [vm.files[0]]; vm.deleteSelected()' },
  { name: 'rename', url: /\/api\/fm\/rename$/, go: "vm.openRename(vm.files[0]); vm.renameValue = 'z'; vm.submitRename()" },
  { name: 'bulk move', url: /\/api\/fm\/move$/, go: "vm.selected = [vm.files[0]]; vm.bulkMoveTarget = 'dir'; vm.executeBulkMove()" },
  { name: 'drag and drop move', url: /\/api\/fm\/move$/, go: "vm.moveItemsTo([vm.files[0]], 'dir')" },
  { name: 'move across disks', url: /\/api\/fm\/cross-move$/, go: "vm.selected = [vm.files[0]]; vm.crossDiskMode = 'move'; vm.crossDiskTarget = 'other'; vm.executeCrossDisk()" },
  { name: 'duplicate to trash', url: /\/api\/fm\/trash$/, go: "await vm.openUsage(); vm.trashDuplicate({ size: 1, files: [vm.files[0], vm.files[1]] }, vm.files[0])" },
  { name: 'optimize', url: /\/api\/fm\/optimize$/, go: "vm.optimizeFiles(['a.txt'])" },
];
for (const m of MOVES) {
  test(`metadata: ${m.name} within the delay waits for the save to be answered`, async ({ page }) => {
    await setup(page);
    await page.route('**/api/fm/usage*', (r) => r.fulfill(ok({ quota: { used_bytes: 1, limit_bytes: 0, percent: 0, status: 'ok' }, file_count: 1, by_type: [], top_folders: [] })));
    const save = await hold(page, /\/api\/fm\/metadata$/);
    const move = await hold(page, m.url);
    await select(page, 0);
    await vmEval(page, "vm.metaForm.title = 't'; vm.watchMeta();");
    await vmEval(page, `vm.loadFiles = () => {}; ${m.go.replace(/^await (vm\.openUsage\(\));/, 'await $1;')};`);
    const put = await save.at(0);
    await page.waitForTimeout(300);
    expect(move.reqs.length).toBe(0);
    // the move still goes to the disk it was asked on (a rename is cancelled with its dialog instead)
    if (m.name !== 'rename') await vmEval(page, "vm.switchDisk('other');");
    await put.release(ok({}));
    const sent = await move.at(0);
    expect(sent.body.disk ?? sent.body.src_disk).toBe('local');
    await sent.release(ok({ key: 'z.txt' }));
  });
}

// The timer already fired: the save is out, not waiting.
test('metadata: a move also waits for a save that is already on its way', async ({ page }) => {
  await setup(page);
  const save = await hold(page, /\/api\/fm\/metadata$/);
  const move = await hold(page, /\/api\/fm\/trash$/);
  await select(page, 0);
  await vmEval(page, "vm.metaForm.title = 't'; vm.watchMeta();");
  const put = await save.at(0);
  await vmEval(page, 'vm.loadFiles = () => {}; vm.selected = [vm.files[0]]; vm.deleteSelected();');
  await page.waitForTimeout(300);
  expect(move.reqs.length).toBe(0);
  await put.release(ok({}));
  await (await move.at(0)).release(ok({}));
});

// A disk switch in the middle of a batch must not send the rest to the other disk.
const BATCHES = [
  { name: 'trash', url: /\/api\/fm\/trash$/, go: 'vm.deleteSelected()', disk: (b: any) => b.disk },
  { name: 'bulk move', url: /\/api\/fm\/move$/, go: "vm.bulkMoveTarget = 'dir'; vm.executeBulkMove()", disk: (b: any) => b.disk },
  { name: 'drag and drop move', url: /\/api\/fm\/move$/, go: "vm.moveItemsTo([...vm.selected], 'dir')", disk: (b: any) => b.disk },
  { name: 'cross-disk move', url: /\/api\/fm\/cross-move$/, go: "vm.crossDiskMode = 'move'; vm.crossDiskTarget = 'third'; vm.crossDiskPath = ''; vm.executeCrossDisk()", disk: (b: any) => b.src_disk },
];
for (const b of BATCHES) {
  test(`${b.name}: a disk switch mid-batch keeps every request on the disk it started on`, async ({ page }) => {
    await setup(page);
    const api = await hold(page, b.url);
    await vmEval(page, `vm.loadFiles = () => {}; vm.selected = [vm.files[0], vm.files[1]]; ${b.go};`);
    const first = await api.at(0);
    await vmEval(page, "vm.switchDisk('other');");
    await first.release(ok({}));
    const second = await api.at(1);
    await second.release(ok({}));
    expect([b.disk(first.body), b.disk(second.body)]).toEqual(['local', 'local']);
  });
}

// ── Late results that matter are not silent ─────────────────────────────────

const PNG = (n: string) => item(n + '.png');
for (const c of [
  { name: 'reopened on another file', then: `await vm.openModule('virus-scan', ${PNG('b')});`, scans: 2 },
  { name: 'closed', then: '', scans: 1 },
]) {
  test(`virus scan: a threat found after the dialog was ${c.name} is a toast naming the file`, async ({ page }) => {
    await setup(page);
    const api = await hold(page, /\/api\/fm\/virus\/scan/);
    await vmEval(page, `await vm.openModule('virus-scan', ${PNG('a')});`);
    const a = await api.at(0);
    await vmEval(page, `vm.closeVirusScan(); ${c.then}`);
    if (c.scans === 2) await api.at(1);
    await a.release(ok({ clean: false, threat: 'Eicar' }));
    await expect(toast(page, 'a.png: Threat found: Eicar')).toBeVisible();
  });
}

for (const d of [
  { name: 'virus scan', url: /\/api\/fm\/virus\/scan/, open: `await vm.openModule('virus-scan', ${PNG('a')})`, close: 'vm.closeVirusScan()' },
  { name: 'backup', url: /\/api\/fm\/backup/, open: "await vm.openModule('backup', { key: 'a', name: 'a', type: 'dir' }); vm.runBackup()", close: 'vm.closeBackup()' },
  { name: 'legal hold place', url: /\/api\/fm\/hold$/, open: "await vm.openLegalHold({ key: 'a', type: 'file' }); vm.startPlaceLegalHold(); vm.legalHoldReason = 'r'; vm.placeLegalHold()", close: 'vm.closeLegalHold()' },
  { name: 'legal hold release', url: /\/api\/fm\/hold\/release$/, open: "await vm.openLegalHold({ key: 'a', type: 'file', on_hold: true, hold_id: 'h' }); vm.startReleaseLegalHold(); vm.legalHoldReason = 'r'; vm.releaseLegalHold()", close: 'vm.closeLegalHold()' },
  { name: 'retention', url: /\/api\/fm\/retention\/run/, open: 'await vm.openRetention(); vm.runRetention(true)', close: 'vm.closeRetention()' },
]) {
  test(`${d.name}: a failure arriving after the dialog was closed is a toast`, async ({ page }) => {
    await setup(page);
    const api = await hold(page, d.url);
    await vmEval(page, `${d.open};`);
    const a = await api.at(0);
    await vmEval(page, `${d.close};`);
    await a.release(fail('It did not happen'));
    await expect(toast(page, 'It did not happen')).toBeVisible();
  });
}

for (const c of [
  { name: 'closed', then: '' },
  { name: 'reopened for another folder', then: "await vm.openModule('backup', { key: 'b', name: 'b', type: 'dir' });" },
]) {
  test(`backup: a result arriving after the dialog was ${c.name} is a toast`, async ({ page }) => {
    await setup(page);
    const api = await hold(page, /\/api\/fm\/backup/);
    await vmEval(page, "await vm.openModule('backup', { key: 'a', name: 'a', type: 'dir' }); vm.runBackup();");
    const a = await api.at(0);
    await vmEval(page, `vm.closeBackup(); ${c.then}`);
    await a.release(ok({ copied: 3, skipped: 0, errors: 0, bytes: 10 }));
    await expect(toast(page, 'Back up folder: a → other. Copied 3, skipped 0, errors 0')).toBeVisible();
  });
}

for (const c of [
  { name: 'closed', then: '' },
  { name: 'reopened', then: 'await vm.openRetention();' },
]) {
  test(`retention: an Apply answering after the dialog was ${c.name} is a toast`, async ({ page }) => {
    await setup(page);
    page.on('dialog', (d) => d.accept());
    const api = await hold(page, /\/api\/fm\/retention\/run/);
    await vmEval(page, 'vm.loadFiles = () => {}; await vm.openRetention(); vm.runRetention(false);');
    const a = await api.at(0);
    await vmEval(page, `vm.closeRetention(); ${c.then}`);
    await a.release(ok({ acted: 4, held: 1, errors: 0, items: [] }));
    await expect(toast(page, 'Done: 4 file(s) processed, 1 on legal hold skipped, 0 error(s).')).toBeVisible();
  });
}

test('share: a link created after the modal was closed points to the Links list', async ({ page }) => {
  await setup(page);
  const api = await hold(page, /\/api\/fm\/share$/);
  await vmEval(page, "vm.selectFile(vm.files[0]); await vm.openLinkModal('share'); vm.submitLink();");
  const a = await api.at(0);
  await vmEval(page, 'vm.closeLinkModal();');
  await a.release(ok({ jti: 'ja', url: 'https://x/a' }));
  await expect(toast(page, 'You can revoke it under Links.')).toBeVisible();
});

// ── Host config re-sends ────────────────────────────────────────────────────

/** What a React/Vue host posts: the whole config again on any prop change. */
const BASE_CONFIG = { disk: 'local', disks: ['local', 'other'], path: '', mode: 'picker', multiple: false, theme: null, locale: null };
async function hostConfig(page: Page, over: Record<string, unknown> = {}, token?: string) {
  await page.evaluate(([cfg, t]) => {
    const vm = (window as any).Alpine.$data(document.querySelector('.ff-app'));
    (window as any).__token ??= vm.token;
    window.postMessage({ source: 'fluxfiles', v: 1, type: 'FM_CONFIG',
      payload: { ...(cfg as object), token: t || (window as any).__token, endpoint: location.origin } }, '*');
  }, [{ ...BASE_CONFIG, ...over }, token ?? null] as const);
  await page.waitForTimeout(300);
}
const view = (page: Page) => get(page, '[vm.currentDisk, vm.currentPath, vm.files.length, vm.selected.length]');

/** Embedded: config applied once, then the user moves to another disk and folder and selects a file. */
async function userMovedAway(page: Page) {
  await setup(page);
  await hostConfig(page);
  await vmEval(page, "vm.switchDisk('other');");
  await vmEval(page, "vm.navigate('sub');");
  await expect.poll(() => view(page)).toEqual(['other', 'sub', 2, 0]);
  await vmEval(page, 'vm.selected = [vm.files[0]];');
}

for (const c of [
  { name: 'the same config', over: {} },
  { name: 'only another theme', over: { theme: 'dark' } },
  { name: 'only multiple changed', over: { multiple: true } },
  { name: 'only the disk list changed, current disk still on it', over: { disks: ['other', 'local'] } },
]) {
  test(`config re-send, ${c.name}: the disk, folder, files and selection stay`, async ({ page }) => {
    await userMovedAway(page);
    let lists = 0;
    page.on('request', (r) => { if (r.url().includes('/api/fm/list')) lists++; });
    await hostConfig(page, c.over);
    expect(await view(page)).toEqual(['other', 'sub', 2, 1]);
    expect(lists).toBe(0);
    if (c.over.multiple) expect(await get(page, 'vm.config.multiple')).toBe(true);
  });
}

test('config re-send that removes the current disk: moves to an offered one and lists it', async ({ page }) => {
  await userMovedAway(page);
  const lists: string[] = [];
  page.on('request', (r) => { if (r.url().includes('/api/fm/list')) lists.push(new URL(r.url()).searchParams.get('disk')!); });
  await hostConfig(page, { disks: ['local'] });
  await expect.poll(() => view(page)).toEqual(['local', '', 2, 0]);
  expect(lists).toContain('local');
  expect(lists).not.toContain('other');
});

test('switching disk drops the search results of the old one', async ({ page }) => {
  await setup(page);
  await page.route('**/api/fm/search?*', (r) => r.fulfill(ok([{ file_key: 'found.txt', title: 'found' }])));
  await page.route('**/api/fm/search-folders*', (r) => r.fulfill(ok([])));
  await vmEval(page, "vm.searchQuery = 'found'; await vm.runSearch('found');");
  await expect.poll(() => get(page, 'vm.searchResults?.length ?? null')).toBe(1);
  await vmEval(page, "vm.switchDisk('other');");
  await page.waitForTimeout(400);
  expect(await get(page, '[vm.searchQuery, vm.searchResults, vm.searchFolderResults]')).toEqual(['', null, null]);
});

test('switching disk closes the permissions dialog', async ({ page }) => {
  await setup(page);
  await page.route('**/api/fm/chmod*', (r) => r.fulfill(mode('0644')));
  await openChmod(page, 'a.txt');
  await expect(chmod(page).locator('.ff-chmod-octal')).toHaveValue('644');
  await vmEval(page, "vm.switchDisk('other');");
  await expect(chmod(page)).toBeHidden();
});

// ── The editor and another account ──────────────────────────────────────────

for (const c of [
  { name: 'another user', token: () => mintTokenWithClaims({ ...CLAIMS, sub: 'someone-else' }), over: {} },
  { name: 'another tenant prefix', token: () => mintTokenWithClaims({ ...CLAIMS, prefix: 'tenant-b' }), over: {} },
]) {
  test(`editor: after a config for ${c.name}, the text stays but cannot be saved there`, async ({ page }) => {
    await setup(page, { blockCodeMirror: true });
    await hostConfig(page);
    const puts: any[] = [];
    await page.route('**/api/fm/content*', (r) => {
      if (r.request().method() === 'PUT') { puts.push(1); return r.fulfill(ok({ size: 1 })); }
      return r.fulfill(content('old text'));
    });
    await openFile(page, 'a.txt');
    await textarea(page).fill('edited by the first account');
    await hostConfig(page, c.over, c.token());
    await saveBtn(page).click();
    await expect(editor(page)).toContainText('cannot be saved');
    await textarea(page).press('Control+s');
    await page.waitForTimeout(300);
    expect(puts).toEqual([]);
    await expect(textarea(page)).toHaveValue('edited by the first account');
  });
}

test('editor: a new token for the same user still saves', async ({ page }) => {
  await setup(page, { blockCodeMirror: true });
  await hostConfig(page);
  const puts: any[] = [];
  await page.route('**/api/fm/content*', (r) => {
    if (r.request().method() === 'PUT') { puts.push(1); return r.fulfill(ok({ size: 1 })); }
    return r.fulfill(content('old text'));
  });
  await openFile(page, 'a.txt');
  await textarea(page).fill('new text');
  await hostConfig(page, {}, mintTokenWithClaims({ ...CLAIMS, iat: 1 }));
  await saveBtn(page).click();
  await expect.poll(() => puts.length).toBe(1);
});

test('config re-send: a token refreshed since the last config is not replaced by the old one', async ({ page }) => {
  await setup(page);
  await hostConfig(page);
  const fresh = mintTokenWithClaims({ ...CLAIMS, iat: 1 });
  await page.evaluate((t) => window.postMessage({ source: 'fluxfiles', v: 1, type: 'FM_TOKEN_UPDATED', payload: { token: t } }, '*'), fresh);
  await expect.poll(() => get(page, 'vm.token')).toBe(fresh);
  await hostConfig(page, { theme: 'dark' });
  expect(await get(page, 'vm.token')).toBe(fresh);
});

test('config re-send with only a new token: later requests carry it', async ({ page }) => {
  await setup(page);
  await hostConfig(page);
  const fresh = mintTokenWithClaims({ ...CLAIMS, iat: 1 });
  const sent: string[] = [];
  page.on('request', (r) => { if (r.url().includes('/api/fm/list')) sent.push(r.headers()['authorization']); });
  await hostConfig(page, {}, fresh);
  await expect.poll(() => sent.at(-1)).toBe(`Bearer ${fresh}`);
  await vmEval(page, "vm.navigate('sub');");
  await expect.poll(() => sent.length).toBeGreaterThan(1);
  expect(sent.at(-1)).toBe(`Bearer ${fresh}`);
});

test('duplicate to trash: the dashboard reopened on another disk during the wait does not change the disk', async ({ page }) => {
  await setup(page);
  await page.route('**/api/fm/usage*', (r) => r.fulfill(ok({ quota: { used_bytes: 1, limit_bytes: 0, percent: 0, status: 'ok' }, file_count: 1, by_type: [], top_folders: [] })));
  const save = await hold(page, /\/api\/fm\/metadata$/);
  const trash = await hold(page, /\/api\/fm\/trash$/);
  await select(page, 0);
  await typeTitle(page, 't');
  await vmEval(page, 'vm.loadFiles = () => {}; await vm.openUsage(); vm.trashDuplicate({ size: 1, files: [vm.files[0], vm.files[1]] }, vm.files[0]);');
  const put = await save.at(0);
  await vmEval(page, "vm.closeUsage(); vm.switchDisk('other'); await vm.openUsage(); vm.dupes = { total_wasted: 9, groups: [{ size: 9, count: 2, files: [{ key: 'a.txt' }, { key: 'c.txt' }] }] };");
  await expect.poll(() => get(page, 'vm.usageDisk')).toBe('other');
  await put.release(ok({}));
  const sent = await trash.at(0);
  expect(sent.body).toEqual({ disk: 'local', path: 'a.txt' });
  await sent.release(ok({}));
  // the newly opened panel is left as it was
  expect(await get(page, '[vm.dupes.total_wasted, vm.dupes.groups.length, vm.dupes.groups[0].files.length]')).toEqual([9, 1, 2]);
});

// ── A metadata save that hangs ──────────────────────────────────────────────

test('metadata: a hung save holds a move for 10 seconds, not for ever', async ({ page }) => {
  await setup(page);
  const save = await hold(page, /\/api\/fm\/metadata$/);
  const move = await hold(page, /\/api\/fm\/trash$/);
  await select(page, 0);
  await typeTitle(page, 't');
  await save.at(0);
  await vmEval(page, 'vm.loadFiles = () => {}; vm.selected = [vm.files[0]]; vm.deleteSelected();');
  await page.waitForTimeout(6000);
  expect(move.reqs.length).toBe(0);
  await expect.poll(() => move.reqs.length, { timeout: 8000 }).toBe(1);
});

test('rename: cancelled while it waits for the metadata save, it is not sent', async ({ page }) => {
  await setup(page);
  const save = await hold(page, /\/api\/fm\/metadata$/);
  const api = await hold(page, /\/api\/fm\/rename$/);
  await select(page, 0);
  await typeTitle(page, 't');
  await vmEval(page, "vm.openRename(vm.files[0]); vm.renameValue = 'z'; vm.submitRename();");
  const put = await save.at(0);
  await vmEval(page, 'vm.closeRename();');
  await put.release(ok({}));
  await page.waitForTimeout(300);
  expect(api.reqs.length).toBe(0);
});

// The account changed while the save was out: the paths picked before are not sent with the new token.
for (const m of MOVES.filter((x) => x.name !== 'rename')) {
  test(`${m.name}: dropped when the account changes while it waits for the metadata save`, async ({ page }) => {
    await setup(page);
    await page.route('**/api/fm/usage*', (r) => r.fulfill(ok({ quota: { used_bytes: 1, limit_bytes: 0, percent: 0, status: 'ok' }, file_count: 1, by_type: [], top_folders: [] })));
    const save = await hold(page, /\/api\/fm\/metadata$/);
    const move = await hold(page, m.url);
    await select(page, 0);
    await typeTitle(page, 't');
    await vmEval(page, `vm.loadFiles = () => {}; ${m.go};`);
    const put = await save.at(0);
    await vmEval(page, `vm.token = '${mintTokenWithClaims({ ...CLAIMS, sub: 'someone-else' })}';`);
    await put.release(ok({}));
    await page.waitForTimeout(300);
    expect(move.reqs.length).toBe(0);
    expect(await get(page, '[vm.bulkBusy, vm.optimizeBusy]')).toEqual([false, false]);
  });
}

