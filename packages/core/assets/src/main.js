// SOURCE of assets/fm.js and assets/fm.min.js. The page serves the generated,
// committed IIFE bundles, NOT this file. After editing run
// `bash scripts/build-ui.sh` and commit the result (CI's "UI assets are fresh" job
// fails otherwise). FLUXFILES_DEBUG=1 serves the readable (unminified) fm.js.

import { compose } from './lib/compose.js';
import { createEnv, FM_COLLATOR } from './core/env.js';
import { state } from './core/state.js';
import { i18n } from './core/i18n.js';
import { boot } from './core/boot.js';
import { api } from './core/api.js';
import { list } from './core/list.js';
import { tree } from './core/tree.js';
import { dnd } from './core/dnd.js';
import { nav } from './core/nav.js';
import { urls } from './core/urls.js';
import { picker } from './core/picker.js';
import { selection } from './core/selection.js';
import { menu } from './core/menu.js';
import { upload } from './core/upload.js';
import { fileops } from './core/fileops.js';
import { imageedit } from './core/imageedit.js';
import { hostCommands } from './core/host.js';
import { tokenGetters } from './core/token.js';
import { diagnostics } from './core/diagnostics.js';
import { trashImport } from './core/trash.js';
import { moduleDialogs } from './core/moddialogs.js';
import { listview } from './core/listview.js';
import { usageAdmin } from './core/usage.js';
import { sharing } from './core/sharing.js';
import { usageView } from './core/usageview.js';
import { tools } from './core/tools.js';

// Base URL of the assets/ directory this very file was served from. The lazy
// loader below (CodeMirror) fetch vendored copies relative to it rather
// than hardcoding '../assets/vendor': under the Laravel and WordPress proxies
// fm.js is served from an absolute route, where a '../' relative to the *page*
// resolves somewhere else entirely. `document.currentScript` is evaluated while
// this file is being parsed, so it is still the <script> tag that loaded us.
const FM_ASSETS_BASE = (function () {
    try {
        const src = document.currentScript && document.currentScript.src;
        if (src) {
            // Strip the filename and any ?v= cache-buster.
            return new URL('.', src.split('?')[0]).href.replace(/\/$/, '');
        }
    } catch (e) { /* fall through */ }
    return '../assets';
})();

// CodeMirror instances, keyed by the raw Alpine component (see _cmGet()).
const _cmStore = new WeakMap();

// Content hashes of the lazily loaded vendor trees (assets/vendor/<name>/). They are
// the ?v= of those files, so a vendor-only update changes the URL even when this
// file is unchanged (the long-lived `immutable` cache can't pin an old
// CodeMirror). Rewritten by scripts/build-ui.sh; tests/unit/test-vendor-ver.php
// fails when they no longer match the files.
const FM_VENDOR_VER = { codemirror: 'c85a77bda6' }; // vendor-ver

// Decoded JWT payload, memoised per token string. Read by tokenAllows() and every
// *Gate getter during renders (26 call sites); kept outside the Alpine component so
// filling it never writes reactive state while a template is evaluating.
const _tokenPayloadCache = { token: null, payload: {} };

function fluxFilesApp() {
    const env = createEnv();

    // Parts keep the order the members had in the old single object literal. compose()
    // copies descriptors, so getters stay getters (see lib/compose.js).
    return compose({}, state(env), i18n(env), boot(env), api(env), list(env), tree(), dnd(), nav(), urls(), picker(), selection(env), menu(), upload(), fileops(), imageedit(), hostCommands(), {

        // Utility
        // Pick the disk(s) to open from what the host asked for AND what the token allows.
        // Hosts and adapters (SDK, React, Vue) send disk 'local' / disks ['local'] when the
        // integrator passes nothing, and `?token=` alone implied 'local' too, so a token
        // scoped to e.g. ['r2'] opened on 'local' and got "Access denied to this storage
        // disk". A requested disk the token does not grant would be refused by the server
        // anyway, so fall back to the token's first disk. An opaque/claim-less token keeps
        // the request as is (the server's default is ['local']).
        _resolveDisks(requestedDisk, requestedList) {
            const own = this._tokenPayload().disks;
            const asked = Array.isArray(requestedList) ? requestedList.filter(Boolean) : [];
            if (!Array.isArray(own) || !own.length) {
                const list = asked.length ? asked : ['local'];
                return { disk: requestedDisk || list[0], disks: list };
            }
            let list = asked.filter(d => own.includes(d));
            if (!list.length) list = own.slice();
            const disk = (requestedDisk && own.includes(requestedDisk)) ? requestedDisk : list[0];
            if (!list.includes(disk)) list.unshift(disk);
            return { disk, disks: list };
        },
        _tokenPayload() {
            if (_tokenPayloadCache.token === this.token) return _tokenPayloadCache.payload;
            const payload = Object.freeze(this._decodeTokenPayload());
            _tokenPayloadCache.token = this.token;
            _tokenPayloadCache.payload = payload;
            return payload;
        },

        _decodeTokenPayload() {
            try {
                const seg = (this.token || '').split('.')[1] || '';
                const b64 = seg.replace(/-/g, '+').replace(/_/g, '/');
                const pad = b64.length % 4 ? '='.repeat(4 - (b64.length % 4)) : '';
                // atob() yields one char per byte; decode as UTF-8 (Node/jose emit raw UTF-8).
                const bin = atob(b64 + pad);
                const bytes = Uint8Array.from(bin, (c) => c.charCodeAt(0));
                return JSON.parse(new TextDecoder().decode(bytes)) || {};
            } catch (_) {
                return {};
            }
        },
    }, tokenGetters(), diagnostics(), trashImport(), moduleDialogs(), listview(env, FM_COLLATOR), usageAdmin(), sharing(), usageView(), tools(FM_ASSETS_BASE), {
        // ── Config / code editor — read/edit a file's text content ──────────
        showEditor: false,
        editorFile: null,
        editorContent: '',
        editorOriginal: '',
        editorLoading: false,
        editorSaving: false,
        editorError: '',
        // The CodeMirror instance is NOT kept on `this`: Alpine would wrap it in a
        // reactive Proxy and setValue/undo through the proxy corrupt the document.
        // It lives in _cmStore (keyed by the raw component); read it via _cmGet().
        _cmLoading: null,   // promise that resolves once CodeMirror is on the page

        // ── Image preview zoom (lightbox) ───────────────────────────────────
        zoom: { scale: 1, x: 0, y: 0, dragging: false, _sx: 0, _sy: 0, _ox: 0, _oy: 0 },

        resetZoom() { this.zoom.scale = 1; this.zoom.x = 0; this.zoom.y = 0; this.zoom.dragging = false; },

        // Viewport-center of the lightbox (fixed regardless of the image transform).
        _lbCenter() {
            const lb = document.querySelector('.ff-preview-lightbox');
            const r = lb ? lb.getBoundingClientRect() : { left: 0, top: 0, width: window.innerWidth, height: window.innerHeight };
            return { cx: r.left + r.width / 2, cy: r.top + r.height / 2 };
        },
        // Zoom to `s1`, keeping the point under (clientX, clientY) fixed on screen.
        zoomTo(s1, clientX, clientY) {
            s1 = Math.min(5, Math.max(1, Math.round(s1 * 100) / 100));
            const { cx, cy } = this._lbCenter();
            const dx = clientX - cx, dy = clientY - cy;
            const s0 = this.zoom.scale;
            const vx = (dx - this.zoom.x) / s0, vy = (dy - this.zoom.y) / s0;
            this.zoom.scale = s1;
            if (s1 === 1) { this.zoom.x = 0; this.zoom.y = 0; }
            else { this.zoom.x = dx - s1 * vx; this.zoom.y = dy - s1 * vy; }
        },
        zoomWheel(e) { this.zoomTo(this.zoom.scale + (e.deltaY < 0 ? 0.25 : -0.25), e.clientX, e.clientY); },
        // Click an unzoomed image → zoom to 2× toward the cursor; the +/−/reset
        // buttons zoom toward the centre.
        zoomClick(e) { if (this.zoom.scale === 1) this.zoomTo(2, e.clientX, e.clientY); },
        zoomToggle(e) { this.zoom.scale > 1 ? this.resetZoom() : this.zoomTo(2, e.clientX, e.clientY); },
        zoomStep(delta) { const c = this._lbCenter(); this.zoomTo(this.zoom.scale + delta, c.cx, c.cy); },

        startPan(e) {
            if (this.zoom.scale <= 1) return;
            this.zoom.dragging = true;
            this.zoom._sx = e.clientX; this.zoom._sy = e.clientY;
            this.zoom._ox = this.zoom.x; this.zoom._oy = this.zoom.y;
        },
        panMove(e) {
            if (!this.zoom.dragging) return;
            this.zoom.x = this.zoom._ox + (e.clientX - this.zoom._sx);
            this.zoom.y = this.zoom._oy + (e.clientY - this.zoom._sy);
        },
        endPan() { this.zoom.dragging = false; },
        // Close the lightbox (and reset zoom for next time).
        closePreview() { this.previewFullscreen = false; this.resetZoom(); },

        // ── Full-window PDF viewer ───────────────────────────────────────────
        // The detail panel's <embed> is thumbnail-sized; this opens the same PDF
        // in an overlay that fills the window, with the browser's own viewer
        // (pages, zoom, search, print). Touch devices open a new tab instead:
        // mobile browsers barely render a PDF inside <embed>.
        async openPdfViewer() {
            const f = this.detailFile;
            if (!f || !f.url) return;
            await this._freshPreviewUrl(f);
            if (window.matchMedia && window.matchMedia('(pointer: coarse)').matches) {
                this.openPdfInTab();
                return;
            }
            this.pdfViewer = true;
        },
        closePdfViewer() {
            if (!this.pdfViewer) return;
            if (this._fsElement() === this.$refs.pdfViewer) {
                const exit = document.exitFullscreen || document.webkitExitFullscreen;
                if (exit) exit.call(document);
            }
            this.pdfViewer = false;
        },
        togglePdfFullscreen() {
            const el = this.$refs.pdfViewer;
            if (!el) return;
            if (this._fsElement()) {
                const exit = document.exitFullscreen || document.webkitExitFullscreen;
                if (exit) exit.call(document);
                return;
            }
            const req = el.requestFullscreen || el.webkitRequestFullscreen;
            if (!req) { this.showToast(this.t('toolbar.fullscreen_blocked') || 'Fullscreen is not available here', 'error'); return; }
            const p = req.call(el);
            // In an embedded iframe this rejects unless the host allows fullscreen.
            if (p && p.catch) p.catch(() => this.showToast(this.t('toolbar.fullscreen_blocked') || 'Fullscreen is not available here', 'error'));
        },
        openPdfInTab() {
            const f = this.detailFile;
            if (f && this._absUrl(f.url)) window.open(this._absUrl(f.url), '_blank', 'noopener');
        },
        // An S3/R2 presigned URL or a gated /stream?token= link may have expired
        // since the listing loaded; re-presign it before opening it full-window.
        async _freshPreviewUrl(file) {
            const src = file.url || '';
            if (!/[?&](X-Amz-|Signature=)/.test(src) && !/\/api\/fm\/stream\?.*\btoken=/.test(src)) return;
            try {
                const data = await this.api('POST', '/api/fm/presign', {
                    disk: this.currentDisk, path: file.key, method: 'GET', ttl: this.previewUrlTtl,
                });
                if (data && data.url) { const u = this._absUrl(data.url); if (u) file.url = u; }
            } catch (e) { /* keep the old URL; the viewer shows its own error */ }
        },

        // ── Zip download / extract ──────────────────────────────────────────
        zipBusy: false,

        // Zip download needs allow_zip and a downloadable token (allow_download).
        // ── Optimization (paid module) ──────────────────────────────────────
        optimizeBusy: false,
        // The token must allow optimize (default false). The server still gates on
        // the module being installed + licensed → a 501/402 surfaces as a toast.
        get canOptimize() {
            return this.tokenAllows('allow_optimize', false);
        },
        // An optimizable image (raster; SVG/animated are skipped server-side anyway)
        // or a PDF (Ghostscript on the server; a 501 surfaces as a toast if absent).
        canOptimizeFile(file) {
            if (!file || file.type === 'dir') return false;
            return this.canOptimize && ['jpg','jpeg','png','gif','webp','bmp','tiff','pdf'].includes(this._fileExt(file));
        },
        // Bulk: show when 2+ optimizable images are selected.
        get showBulkOptimize() {
            return this.canOptimize && this.selected.length > 1 && this.selected.every(s => this.canOptimizeFile(s));
        },
        async optimizeFiles(paths) {
            paths = (paths || []).filter(Boolean);
            if (!paths.length || this.optimizeBusy) return;
            this.optimizeBusy = true;
            try {
                const body = paths.length === 1
                    ? { disk: this.currentDisk, path: paths[0] }
                    : { disk: this.currentDisk, paths };
                // The optimize module recompresses to WebP. (AVIF is delivered free
                // on-the-fly by /api/fm/img, so there's no at-rest format choice.)
                let data = await this.api('POST', '/api/fm/optimize', body);
                let saved = data.total_saved_bytes != null ? data.total_saved_bytes : (data.saved_bytes || 0);
                // A long batch stops at the server's time budget and lists the rest.
                for (let guard = 0; data.truncated && Array.isArray(data.remaining) && data.remaining.length && guard < 50; guard++) {
                    const rest = data.remaining;
                    try {
                        data = await this.api('POST', '/api/fm/optimize', rest.length === 1
                            ? { disk: this.currentDisk, path: rest[0] }
                            : { disk: this.currentDisk, paths: rest });
                    } catch (e) {
                        break; // one bad leftover file must not turn the batch's savings into an error
                    }
                    saved += data.total_saved_bytes != null ? data.total_saved_bytes : (data.saved_bytes || 0);
                }
                if (saved > 0) {
                    this.showToast(this.t('optimize.saved', { size: this.formatSize(saved), pct: data.saved_pct != null ? data.saved_pct : '' }) || ('Saved ' + this.formatSize(saved)));
                } else {
                    this.showToast(this.t('optimize.no_gain') || 'Already optimized');
                }
                this.loadFiles();
            } catch (e) {
                this.showToast(e.message || (this.t('optimize.failed') || 'Optimize failed'), 'error');
            } finally {
                this.optimizeBusy = false;
            }
        },

        // Effective download permission. A watermark OVERLAY couples to preview-only
        // (the server forces allow_download off), but the raw token claim still reads
        // true — so mirror the coupling here, otherwise download/zip would wrongly
        // show for a watermark token.
        get effAllowDownload() {
            if (this._tokenPayload().watermark_enabled) return false;
            return this.tokenAllows('allow_download', true);
        },
        get canZip() {
            return this.tokenAllows('allow_zip', true) && this.effAllowDownload;
        },
        // Offer "Download ZIP" for a multi-selection or when a folder is selected
        // (a folder/multi-pick can't be saved as individual files in one click).
        get showBulkZip() {
            return this.canZip && (this.selected.length > 1 || this.selected.some(s => s && s.type === 'dir'));
        },
        // The plain "Download" (individual) is best for a single file. When zip is
        // available we hide it for multi/folder picks (the browser blocks N parallel
        // downloads, and folders have no direct URL) — Download ZIP covers those.
        // When zip is unavailable, fall back to the old per-file behaviour.
        get showBulkDownload() {
            if (!this.canZip) return this.selected.length > 0;
            return this.selected.length === 1 && this.selected[0] && this.selected[0].type !== 'dir';
        },
        get canExtract() {
            return this.tokenAllows('allow_extract', true);
        },
        canExtractFile(file) {
            if (!file || file.type === 'dir') return false;
            const name = (file.name || file.key || '').toLowerCase();
            return this.canExtract && name.endsWith('.zip');
        },

        // Download a selection (files/folders) as a zip. POSTs to /api/fm/zip and
        // saves the streamed blob (an <a download> can't send the Bearer header).
        async downloadZip(paths, name) {
            paths = (paths || []).filter(Boolean);
            if (!paths.length || this.zipBusy) return;
            this.zipBusy = true;
            try {
                const res = await this.apiRaw('POST', '/api/fm/zip', { disk: this.currentDisk, paths, name: name || null });
                const blob = await res.blob();
                const url = URL.createObjectURL(blob);
                const a = document.createElement('a');
                a.href = url;
                a.download = ((name || 'files').replace(/\.zip$/i, '')) + '.zip';
                document.body.appendChild(a);
                a.click();
                a.remove();
                setTimeout(() => URL.revokeObjectURL(url), 2000);
            } catch (e) {
                this.showToast(e.message || (this.t('zip.failed') || 'Zip failed'), 'error');
            } finally {
                this.zipBusy = false;
            }
        },

        // Extract a .zip in place; reloads the listing so the new folder appears.
        async extractZip(file) {
            if (!file || this.zipBusy) return;
            this.zipBusy = true;
            try {
                const data = await this.api('POST', '/api/fm/extract', { disk: this.currentDisk, path: file.key });
                this.showToast(this.t('zip.extracted', { n: data.extracted }) || ('Extracted ' + data.extracted + ' files'));
                this.loadFiles();
            } catch (e) {
                this.showToast(e.message || (this.t('zip.extract_failed') || 'Extract failed'), 'error');
            } finally {
                this.zipBusy = false;
            }
        },

        // The Edit button shows for a text file when the token allows code editing.
        // allow_code_edit defaults FALSE (editing config/executables is opt-in).
        get canEditContent() {
            return this.tokenAllows('allow_code_edit', false);
        },
        _fileExt(file) {
            const name = (file?.name || file?.key || '').toLowerCase();
            const i = name.lastIndexOf('.');
            // Dotfiles like ".env" / ".htaccess": treat the whole name as the ext.
            return i > 0 ? name.slice(i + 1) : (name.startsWith('.') ? name.slice(1) : '');
        },
        // Extensions we treat as text-editable (config + common code/markup).
        editorExtensions: [
            'txt','text','md','markdown','json','json5','yaml','yml','xml','svg',
            'html','htm','vue','css','scss','sass','less','js','mjs','cjs','jsx','ts','tsx',
            'php','phtml','phps','py','rb','pl','pm','lua','sh','bash','zsh','fish',
            'env','ini','conf','cfg','config','toml','properties','sql','log','csv','tsv',
            'htaccess','htpasswd','gitignore','gitattributes','dockerignore','dockerfile',
            'c','h','cpp','cc','hpp','cs','java','go','rs','swift','kt','kts','r','jl','tf','tfvars',
            'graphql','gql','editorconfig','babelrc','eslintrc','prettierrc','npmrc',
        ],
        isTextFile(file) {
            if (!file || file.type === 'dir') return false;
            const name = (file.name || file.key || '').toLowerCase();
            if (name === 'dockerfile' || name === 'makefile' || name === 'procfile') return true;
            return this.editorExtensions.includes(this._fileExt(file));
        },
        canEditFile(file) {
            return this.canEditContent && this.isTextFile(file);
        },

        // CodeMirror 5 mode-module name for an extension (null → plain text).
        _cmMode(ext) {
            const m = {
                js:'javascript', mjs:'javascript', cjs:'javascript', json:'application/json',
                json5:'javascript', ts:'text/typescript', tsx:'jsx', jsx:'jsx',
                php:'application/x-httpd-php', phtml:'application/x-httpd-php', phps:'application/x-httpd-php',
                py:'python', rb:'ruby', pl:'perl', pm:'perl', lua:'lua', go:'go', rs:'rust',
                java:'text/x-java', c:'text/x-csrc', h:'text/x-csrc', cpp:'text/x-c++src',
                cc:'text/x-c++src', hpp:'text/x-c++src', cs:'text/x-csharp', swift:'swift',
                kt:'text/x-kotlin', kts:'text/x-kotlin', r:'r',
                sh:'shell', bash:'shell', zsh:'shell', fish:'shell', env:'shell',
                conf:'shell', cfg:'shell', config:'shell', ini:'properties', properties:'properties',
                toml:'toml', css:'css', scss:'text/x-scss', sass:'text/x-sass', less:'text/x-less',
                html:'htmlmixed', htm:'htmlmixed', vue:'htmlmixed', xml:'xml', svg:'xml',
                md:'markdown', markdown:'markdown', yaml:'yaml', yml:'yaml', sql:'sql',
                dockerfile:'dockerfile', graphql:'application/graphql', gql:'application/graphql',
            };
            return m[ext] || null;
        },

        // Lazy-load CodeMirror 5 (core CSS/JS + the common modes) on first edit, so
        // it never weighs on initial page load. Failure is non-fatal: the bound
        // <textarea> is the fallback editor.
        //
        // Served from FluxFiles' OWN vendored copy (assets/vendor/codemirror/,
        // 5.65.16) — served locally rather than from a CDN because
        // these ~25 scripts execute in the origin that holds the main JWT in
        // memory, and the CDN tags carried no `integrity`, so a compromised or
        // MITM'd cdnjs response was arbitrary code next to the token.
        //
        // A host that already ships CodeMirror (WordPress bundles it under
        // wp-includes/js/codemirror/) can point the page at that copy instead with
        // <meta name="fluxfiles-codemirror" content='{"css":[...],"js":[...]}'>.
        // Modes that copy lacks simply fall back to plain text.
        _hostCodeMirror() {
            try {
                const el = document.head.querySelector('meta[name="fluxfiles-codemirror"]');
                const cfg = el ? JSON.parse(el.getAttribute('content') || '') : null;
                const ok = (a) => Array.isArray(a) && a.every((u) => typeof u === 'string' && /^(https?:\/\/|\/(?!\/))/.test(u));
                if (cfg && ok(cfg.js || []) && ok(cfg.css || []) && (cfg.js || []).length) return cfg;
            } catch (e) { /* ignore: use the vendored copy */ }
            return null;
        },
        _ensureCodeMirror() {
            if (window.CodeMirror && window.CodeMirror.fromTextArea) return Promise.resolve();
            if (this._cmLoading) return this._cmLoading;
            const host = this._hostCodeMirror();
            if (host) {
                this._cmLoading = (async () => {
                    for (const href of (host.css || [])) {
                        await new Promise((res) => {
                            const l = document.createElement('link');
                            l.rel = 'stylesheet'; l.href = href; l.onload = res; l.onerror = res;
                            document.head.appendChild(l);
                        });
                    }
                    for (const src of host.js) {
                        // A script that fails to load is not fatal: the caller falls back to the textarea.
                        await new Promise((res) => {
                            const s = document.createElement('script');
                            s.src = src; s.onload = res; s.onerror = res;
                            document.head.appendChild(s);
                        });
                    }
                    // WordPress exposes its copy as wp.CodeMirror.
                    // (WordPress also defines a window.CodeMirror stub without fromTextArea, so test for that.)
                    if (!(window.CodeMirror && window.CodeMirror.fromTextArea) && window.wp && window.wp.CodeMirror) window.CodeMirror = window.wp.CodeMirror;
                    return true;
                })();
                return this._cmLoading;
            }
            const base = FM_ASSETS_BASE + '/vendor/codemirror';
            const css = (href) => new Promise((res) => {
                const l = document.createElement('link');
                l.rel = 'stylesheet'; l.href = href + ('?v=' + FM_VENDOR_VER.codemirror); l.onload = res; l.onerror = res;
                document.head.appendChild(l);
            });
            const js = (src) => new Promise((res, rej) => {
                const s = document.createElement('script');
                s.src = src + ('?v=' + FM_VENDOR_VER.codemirror); s.onload = res; s.onerror = rej;
                document.head.appendChild(s);
            });
            this._cmLoading = (async () => {
                await Promise.all([
                    css(base + '/codemirror.min.css'),
                    css(base + '/theme/material-darker.min.css'),
                ]);
                await js(base + '/codemirror.min.js');
                // The 'simple mode' addon must load before modes built on it
                // (rust, dockerfile) — otherwise they throw `defineSimpleMode is
                // not a function` at load. Non-fatal but noisy; load it first.
                try { await js(base + '/addon/mode/simple.min.js'); } catch (e) { /* skip */ }
                // Order matters: htmlmixed needs xml/javascript/css; php needs clike+htmlmixed.
                const modes = [
                    'xml','javascript','css','clike','htmlmixed','php','jsx','python','ruby',
                    'perl','shell','go','rust','lua','swift','sql','yaml','markdown','toml',
                    'properties','dockerfile','r',
                ];
                for (const mode of modes) {
                    try { await js(base + '/mode/' + mode + '/' + mode + '.min.js'); } catch (e) { /* skip */ }
                }
                return true;
            })();
            return this._cmLoading;
        },

        _cmGet() { return _cmStore.get(window.Alpine.raw(this)) || null; },

        _mountCM() {
            const ta = document.getElementById('ff-editor-ta');
            if (!ta || !window.CodeMirror || !window.CodeMirror.fromTextArea) return;   // textarea fallback already works
            const mode = this._cmMode(this._fileExt(this.editorFile));
            const dark = document.documentElement.classList.contains('dark');
            let cm = this._cmGet();
            if (cm) {
                cm.setOption('mode', mode);
                cm.setOption('theme', dark ? 'material-darker' : 'default');
                cm.setValue(this.editorContent);
                cm.clearHistory();
                setTimeout(() => cm.refresh(), 0);
                return;
            }
            cm = window.CodeMirror.fromTextArea(ta, {
                mode, lineNumbers: true, lineWrapping: false, indentUnit: 2, tabSize: 2,
                theme: dark ? 'material-darker' : 'default',
            });
            _cmStore.set(window.Alpine.raw(this), cm);
            cm.setValue(this.editorContent);
            cm.on('change', (c) => { this.editorContent = c.getValue(); });
            setTimeout(() => cm.refresh(), 0);
        },

        async openEditor(file) {
            if (!file || !this.canEditFile(file)) return;
            this.editorFile = file;
            this.showEditor = true;
            this.editorError = '';
            this.editorContent = '';
            this.editorOriginal = '';
            this.editorLoading = true;
            try {
                const data = await this.api('GET',
                    '/api/fm/content?disk=' + encodeURIComponent(this.currentDisk) +
                    '&path=' + encodeURIComponent(file.key));
                this.editorContent = data.content || '';
                this.editorOriginal = this.editorContent;
                this.editorLoading = false;
                await this._ensureCodeMirror();
                this.$nextTick(() => this._mountCM());
            } catch (e) {
                this.editorLoading = false;
                this.editorError = e.message || this.t('editor.load_failed') || 'Failed to open file';
            }
        },

        get editorDirty() { return this.editorContent !== this.editorOriginal; },

        closeEditor() {
            if (this.editorDirty &&
                !confirm(this.t('editor.discard_confirm') || 'Discard unsaved changes?')) return;
            this.showEditor = false;
            this.editorFile = null;
            this.editorError = '';
            const cm = this._cmGet();
            if (cm) cm.setValue('');
        },

        async saveEditor() {
            if (!this.editorFile || this.editorSaving || !this.editorDirty) return;
            this.editorSaving = true;
            this.editorError = '';
            try {
                const data = await this.api('PUT', '/api/fm/content', {
                    disk: this.currentDisk, path: this.editorFile.key, content: this.editorContent,
                });
                this.editorOriginal = this.editorContent;
                if (this.detailFile && data && typeof data.size === 'number') {
                    this.detailFile.size = data.size;
                    this._listRev++;
                }
                this.showToast(this.t('editor.saved') || 'Saved');
            } catch (e) {
                this.editorError = e.message || this.t('editor.save_failed') || 'Save failed';
            } finally {
                this.editorSaving = false;
            }
        },

        async loadQuota() {
            try {
                const data = await this.api('GET',
                    '/api/fm/quota?disk=' + encodeURIComponent(this.currentDisk));
                if (data) {
                    this.quotaInfo = data;
                    // SFTP (and other remote disks with no cheap usage): the server
                    // reports supported:false instead of running a slow recursive
                    // walk. Hide the storage meter rather than show a misleading 0.
                    this.quotaSupported = data.supported !== false;
                    if (!this.quotaSupported) {
                        this.quotaPercent = 0;
                        this.quotaLabel = '';
                        return;
                    }
                    // used_mb is rounded server-side, so anything under 1 MB reads as 0:
                    // prefer the exact used_bytes when the server sends it.
                    const usedBytes = typeof data.used_bytes === 'number'
                        ? data.used_bytes : (data.used_mb || 0) * 1024 * 1024;
                    const usedMb = usedBytes / (1024 * 1024);
                    const maxMb = data.max_mb || 0;
                    if (maxMb > 0) {
                        this.quotaPercent = Math.min(100, Math.round((usedMb / maxMb) * 100));
                        // Exact usage (formatSize) over the limit: "214 KB / 20 MB", never a rounded "0 / 20 MB".
                        this.quotaLabel = this.formatSize(usedBytes) + ' / '
                            + (maxMb >= 1024 ? (maxMb / 1024).toFixed(0) + ' GB' : Math.round(maxMb) + ' MB');
                    } else {
                        this.quotaPercent = 0;
                        this.quotaLabel = this.t('quota.used', { size: this.formatSize(usedBytes) });
                    }
                }
            } catch (_) {
                // Quota not available, that's ok
            }
        }
    });
}

// The bundle is an IIFE, so expose the component factory that index.html
// references from x-data="fluxFilesApp()".
window.fluxFilesApp = fluxFilesApp;
