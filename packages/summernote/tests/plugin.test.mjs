import { describe, it, expect, vi, beforeEach } from 'vitest';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { dirname, join } from 'node:path';

const here = dirname(fileURLToPath(import.meta.url));
const pluginCode = readFileSync(join(here, '..', 'plugin.js'), 'utf8');

// Minimal jQuery + Summernote stub. The plugin registers into $.summernote.plugins
// and builds a toolbar button via $.summernote.ui.button().
function makeJQuery() {
  const $ = function () {};
  $.extend = Object.assign;
  $.summernote = {
    plugins: {},
    ui: { button: (def) => ({ def, render: () => ({ __button: def }) }) },
  };
  return $;
}

function loadPlugin({ withSummernote = true, fluxfilesConfig } = {}) {
  globalThis.FluxFiles = { open: vi.fn() };
  const $ = withSummernote ? makeJQuery() : (() => { const j = function () {}; j.extend = Object.assign; return j; })();
  globalThis.window = { jQuery: $ };
  // eslint-disable-next-line no-eval
  (0, eval)(pluginCode);

  if (!withSummernote) return { $, open: globalThis.FluxFiles.open };

  const pluginFn = $.summernote.plugins.fluxfiles;
  // Drive the plugin like Summernote would: call the factory with a context,
  // collect the button the plugin memoizes, then render it.
  const memos = {};
  const editorInvoke = vi.fn();
  const context = {
    options: { fluxfiles: { endpoint: 'http://localhost', token: 'JWT', ...fluxfilesConfig } },
    memo: (name, fn) => { memos[name] = fn; },
    invoke: editorInvoke,
  };
  pluginFn.call({}, context);
  const buttonEl = memos['button.fluxfiles'] && memos['button.fluxfiles']();
  return { $, context, memos, buttonEl, editorInvoke, open: globalThis.FluxFiles.open };
}

// Returns the HTML passed to editor.pasteHTML on the first insert.
function pastedHtml(editorInvoke) {
  const call = editorInvoke.mock.calls.find((c) => c[0] === 'editor.pasteHTML');
  return call ? call[1] : '';
}

describe('Summernote FluxFiles plugin', () => {
  beforeEach(() => { delete globalThis.window; delete globalThis.FluxFiles; });

  it('registers into $.summernote.plugins and memoizes a toolbar button', () => {
    const { $, memos, buttonEl } = loadPlugin();
    expect(typeof $.summernote.plugins.fluxfiles).toBe('function');
    expect(typeof memos['button.fluxfiles']).toBe('function');
    expect(buttonEl).toBeTruthy();
    expect(typeof buttonEl.__button.click).toBe('function');
    expect(String(buttonEl.__button.contents)).toContain('M10 16.5v-7h4.5M10 13h3.5'); // F-folder icon
  });

  it('hands the editor container to the button, which its tooltip needs', () => {
    loadPlugin();
    const container = {};
    let button;
    globalThis.window.jQuery.summernote.plugins.fluxfiles.call({}, {
      options: { container, fluxfiles: {} },
      memo: (name, fn) => { button = fn(); },
      invoke: vi.fn(),
    });
    expect(button.__button.container).toBe(container);
  });

  it('button click opens FluxFiles with the configured endpoint/token', () => {
    const { buttonEl, open } = loadPlugin();
    buttonEl.__button.click();
    expect(open).toHaveBeenCalled();
    const cfg = open.mock.calls[0][0];
    expect(cfg.endpoint).toBe('http://localhost');
    expect(cfg.token).toBe('JWT');
    expect(cfg.mode).toBe('picker');
  });

  it('forwards allowedTypes/path from options.fluxfiles to FluxFiles.open', () => {
    const { buttonEl, open } = loadPlugin({ fluxfilesConfig: { allowedTypes: ['jpg', 'png'], path: 'uploads/2026' } });
    buttonEl.__button.click();
    const cfg = open.mock.calls[0][0];
    expect(cfg.allowedTypes).toEqual(['jpg', 'png']);
    expect(cfg.path).toBe('uploads/2026');
  });

  it('saves the editing range on open and restores it (+focus) before inserting', () => {
    const { buttonEl, editorInvoke, open } = loadPlugin();
    buttonEl.__button.click();
    // saveRange happens when the picker opens (modal steals focus).
    expect(editorInvoke).toHaveBeenCalledWith('editor.saveRange');
    open.mock.calls[0][0].onSelect({ url: 'https://cdn/a.png', name: 'a.png', mime: 'image/png' });
    const order = editorInvoke.mock.calls.map((c) => c[0]);
    // restoreRange + focus must precede the first pasteHTML.
    expect(order).toContain('editor.restoreRange');
    expect(order).toContain('editor.focus');
    expect(order.indexOf('editor.restoreRange')).toBeLessThan(order.indexOf('editor.pasteHTML'));
    expect(order.indexOf('editor.focus')).toBeLessThan(order.indexOf('editor.pasteHTML'));
  });

  it('onSelect inserts an <img> via editor.pasteHTML', () => {
    const { buttonEl, editorInvoke, open } = loadPlugin();
    buttonEl.__button.click();
    const cfg = open.mock.calls[0][0];
    cfg.onSelect({ url: 'https://cdn/a.png', name: 'a.png', type: 'image' });
    expect(pastedHtml(editorInvoke)).toContain('<img src="https://cdn/a.png"');
  });

  it('refuses a preview-only image (watermark overlay / allow_download=false) and warns', () => {
    const warn = vi.spyOn(console, 'warn').mockImplementation(() => {});
    const { buttonEl, editorInvoke, open } = loadPlugin();
    buttonEl.__button.click();
    open.mock.calls[0][0].onSelect({ name: 'marked.png', mime: 'image/png', img_base: '/api/fm/img?token=t', url: undefined, permanent_url: null });
    // No pasteHTML call for the preview-only image.
    expect(pastedHtml(editorInvoke)).toBe('');
    expect(warn).toHaveBeenCalled();
    warn.mockRestore();
  });

  it('uses meta.alt_text for alt and adds width/height from the payload', () => {
    const { buttonEl, editorInvoke, open } = loadPlugin();
    buttonEl.__button.click();
    open.mock.calls[0][0].onSelect({ url: 'https://cdn/a.png', name: 'a.png', mime: 'image/png', width: 800, height: 600, meta: { alt_text: 'A sunset' } });
    const html = pastedHtml(editorInvoke);
    expect(html).toContain('alt="A sunset"');
    expect(html).toContain('width="800"');
    expect(html).toContain('height="600"');
  });

  it('detects images by MIME even without an image extension', () => {
    const { buttonEl, editorInvoke, open } = loadPlugin();
    buttonEl.__button.click();
    open.mock.calls[0][0].onSelect({ url: 'https://cdn/photo', name: 'photo', mime: 'image/jpeg' });
    expect(pastedHtml(editorInvoke)).toMatch(/^<img /);
  });

  it('inserts a non-image as an <a> link using meta.title', () => {
    const { buttonEl, editorInvoke, open } = loadPlugin();
    buttonEl.__button.click();
    open.mock.calls[0][0].onSelect({ url: 'https://cdn/report.pdf', name: 'report.pdf', mime: 'application/pdf', meta: { title: 'Q1 Report' } });
    const html = pastedHtml(editorInvoke);
    expect(html).toContain('<a href="https://cdn/report.pdf"');
    expect(html).toContain('>Q1 Report</a>');
  });

  it('warns when inserting a presigned (expiring) URL', () => {
    const warn = vi.spyOn(console, 'warn').mockImplementation(() => {});
    const { buttonEl, open } = loadPlugin();
    buttonEl.__button.click();
    open.mock.calls[0][0].onSelect({ url: 'https://s3/a.png?X-Amz-Signature=abc', name: 'a.png', mime: 'image/png' });
    expect(warn).toHaveBeenCalled();
    warn.mockRestore();
  });

  it('prefers permanent_url over a presigned url (and does not warn)', () => {
    const warn = vi.spyOn(console, 'warn').mockImplementation(() => {});
    const { buttonEl, editorInvoke, open } = loadPlugin();
    buttonEl.__button.click();
    open.mock.calls[0][0].onSelect({ url: 'https://s3/a.png?X-Amz-Signature=x', permanent_url: 'https://cdn/a.png', name: 'a.png', mime: 'image/png' });
    const html = pastedHtml(editorInvoke);
    expect(html).toContain('https://cdn/a.png');
    expect(html).not.toContain('X-Amz-');
    expect(warn).not.toHaveBeenCalled();
    warn.mockRestore();
  });

  it('escapes a `"` in alt_text so it cannot break out of the alt attribute (stored XSS)', () => {
    const { buttonEl, editorInvoke, open } = loadPlugin();
    buttonEl.__button.click();
    open.mock.calls[0][0].onSelect({ url: '/nonexistent.png', name: 'a.png', mime: 'image/png', meta: { alt_text: 'x" onerror="window.__XSS=1" y="' } });
    const html = pastedHtml(editorInvoke);
    expect(html).not.toContain('onerror="window.__XSS=1"');
    expect(html).toContain('alt="x&quot; onerror=&quot;window.__XSS=1&quot; y=&quot;"');
  });

  it('escapes a `"` in the link href/URL so it cannot break out of the href attribute', () => {
    const { buttonEl, editorInvoke, open } = loadPlugin();
    buttonEl.__button.click();
    open.mock.calls[0][0].onSelect({ url: '/x" onerror="window.__XSS=1" y="', name: 'report.pdf', mime: 'application/pdf' });
    const html = pastedHtml(editorInvoke);
    expect(html).not.toContain('onerror="window.__XSS=1"');
    // The URL is parsed (absolutized), so the quotes arrive percent-encoded, still inert.
    expect(html).toMatch(/href="https?:\/\/[^"]*\/x%22%20onerror=%22window\.__XSS=1%22%20y=%22"/);
  });

  it('absolutizes a root-relative url against the endpoint and never inserts an expiring token url', () => {
    const { buttonEl, editorInvoke, open } = loadPlugin();
    buttonEl.__button.click();
    const cfg = open.mock.calls[0][0];
    cfg.onSelect({ url: '/storage/uploads/a.pdf', name: 'a.pdf', mime: 'application/pdf' });
    expect(pastedHtml(editorInvoke)).toContain('href="http://localhost/storage/uploads/a.pdf"');
  });

  it('refuses a selection whose only url is an expiring /img or /stream token url', () => {
    const { buttonEl, editorInvoke, open } = loadPlugin();
    buttonEl.__button.click();
    const cfg = open.mock.calls[0][0];
    cfg.onSelect({ url: 'http://localhost/api/fm/img?token=T', name: 'a.png', mime: 'image/png' });
    cfg.onSelect({ url: 'http://localhost/api/fm/stream?x=1&token=T', name: 'a.mp4' });
    expect(editorInvoke.mock.calls.filter(c => c[0] === 'editor.pasteHTML')).toHaveLength(0);
  });

  it('tells the user (alert) when a tokenized-only file is refused', () => {
    const { buttonEl, editorInvoke, open } = loadPlugin();
    globalThis.window.alert = vi.fn();
    buttonEl.__button.click();
    open.mock.calls[0][0].onSelect({ url: 'http://localhost/api/fm/stream?token=T', permanent_url: null, name: 'a.mp4' });
    expect(pastedHtml(editorInvoke)).toBe('');
    expect(globalThis.window.alert).toHaveBeenCalledTimes(1);
    expect(globalThis.window.alert.mock.calls[0][0]).toMatch(/expiring link/);
  });

  it('never inserts a non-http(s) url (javascript:, data:, leading whitespace, mixed case)', () => {
    const { buttonEl, editorInvoke, open } = loadPlugin();
    globalThis.window.alert = vi.fn();
    buttonEl.__button.click();
    const cfg = open.mock.calls[0][0];
    for (const u of ['javascript:alert(1)', ' \tjava\nscript:alert(1)', '\u0001JaVaScRiPt:alert(1)', 'data:text/html,x', 'vbscript:x']) {
      cfg.onSelect({ url: u, name: 'a.png', mime: 'image/png' });
    }
    expect(pastedHtml(editorInvoke)).toBe('');
  });

  it('reports several refusals of one selection in ONE alert, names as plain text', () => {
    const { buttonEl, open } = loadPlugin();
    globalThis.window.alert = vi.fn();
    buttonEl.__button.click();
    const cfg = open.mock.calls[0][0];
    cfg.onSelect([
      { url: 'http://localhost/api/fm/stream?token=T', permanent_url: null, name: '<b>one</b>.mp4' },
      { url: 'http://localhost/api/fm/stream?token=T', permanent_url: null, name: 'two.mp4' },
    ]);
    expect(globalThis.window.alert).toHaveBeenCalledTimes(1);
    const msg = globalThis.window.alert.mock.calls[0][0];
    expect(msg).toContain('<b>one</b>.mp4'); // alert() is plain text: no escaping needed
    expect(msg).toContain('two.mp4');
  });

  it('skips folders (is_dir): no insert, no range restore', () => {
    const { buttonEl, editorInvoke, open } = loadPlugin();
    buttonEl.__button.click();   // this saves the range
    open.mock.calls[0][0].onSelect({ name: 'folder', is_dir: true });
    const calls = editorInvoke.mock.calls.map((c) => c[0]);
    expect(calls).not.toContain('editor.pasteHTML');   // nothing inserted
    expect(calls).not.toContain('editor.restoreRange'); // editor left untouched
  });

  it('bails quietly (logs, no throw) when Summernote is absent', () => {
    const err = vi.spyOn(console, 'error').mockImplementation(() => {});
    expect(() => loadPlugin({ withSummernote: false })).not.toThrow();
    expect(err).toHaveBeenCalled();
    err.mockRestore();
  });
});
