// Chunk "editor": the config / code editor modal (template.html) and its behaviour, with the
// lazily loaded CodeMirror 5. Loaded the first time a file is opened for editing
// (core/editor.js openEditor()). Built by scripts/build-ui.sh into assets/ui/editor.min.js;
// core keeps showEditor, the can-edit getters (the panel and the registry read them) and the stub.
import template from './template.html';

const ui = window.FluxFilesUI;
// The CodeMirror instance is NOT kept on `this`: Alpine would wrap it in a reactive Proxy
// and setValue/undo through the proxy corrupt the document. It lives here, keyed by the
// textarea it replaced; read it via _cmGet(). Never key it by `this`: that is a different
// object for every element a method is called from, so a second open mounted a second editor
// and left the previous file's box in it.
const cmStore = new WeakMap();

ui.__define('editor', {
    state: {
        editorFile: null,
        editorDisk: '',   // the disk the file was opened on; the save goes back to it
        editorContent: '',
        editorOriginal: '',
        editorSession: '',   // server, user and tenant it was opened for (_sessionScope)
        editorEol: '\n',   // the file's line ending: both editors work in \n, the save puts it back
        editorLoading: false,
        editorSaving: false,
        editorError: '',
        editorReady: false, // the shown file's content has arrived: nothing can be typed or saved before
        _editorSeq: 0,      // bumped on open and close: a late answer for another file is dropped
        _cmLoading: null,   // promise that resolves once CodeMirror is on the page
    },
    methods: {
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
            const base = ui.assetsBase + '/vendor/codemirror';
            const css = (href) => new Promise((res) => {
                const l = document.createElement('link');
                l.rel = 'stylesheet'; l.href = ui.withVer(href, ui.vendorVer.codemirror); l.onload = res; l.onerror = res;
                document.head.appendChild(l);
            });
            const js = (src) => new Promise((res, rej) => {
                const s = document.createElement('script');
                s.src = ui.withVer(src, ui.vendorVer.codemirror); s.onload = res; s.onerror = rej;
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

        // The dominant line ending; a mixed file is saved with that one throughout.
        _eolOf(text) {
            const crlf = (text.match(/\r\n/g) || []).length;
            const lf = (text.match(/\n/g) || []).length - crlf;
            const cr = (text.match(/\r/g) || []).length - crlf;
            if (crlf && crlf >= lf && crlf >= cr) return '\r\n';
            return cr > lf ? '\r' : '\n';
        },

        _cmGet() {
            const ta = document.getElementById('ff-editor-ta');
            return (ta && cmStore.get(ta)) || null;
        },

        _mountCM() {
            const ta = document.getElementById('ff-editor-ta');
            if (!ta || !window.CodeMirror || !window.CodeMirror.fromTextArea) return;   // textarea fallback already works
            const mode = this._cmMode(this._fileExt(this.editorFile));
            const dark = document.documentElement.classList.contains('dark');
            let cm = this._cmGet();
            if (cm) {
                cm.setOption('mode', mode);
                cm.setOption('theme', dark ? 'material-darker' : 'default');
                cm.setOption('readOnly', false);
                cm.setValue(this.editorContent);
                cm.clearHistory();
                setTimeout(() => cm.refresh(), 0);
                return;
            }
            cm = window.CodeMirror.fromTextArea(ta, {
                mode, lineNumbers: true, lineWrapping: false, indentUnit: 2, tabSize: 2,
                theme: dark ? 'material-darker' : 'default',
            });
            cmStore.set(ta, cm);
            cm.setValue(this.editorContent);
            cm.on('change', (c) => { this.editorContent = c.getValue(); });
            setTimeout(() => cm.refresh(), 0);
        },

        async _openEditor(file, disk) {
            const seq = ++this._editorSeq;
            this.editorReady = false;
            this.editorSaving = false;   // a save of the previous file may still be out
            this.editorFile = file;
            this.editorDisk = disk;
            this.editorSession = this._sessionScope();
            this.showEditor = true;
            this.editorError = '';
            this.editorContent = '';
            this.editorOriginal = '';
            this.editorLoading = true;
            const cm = this._cmGet();
            if (cm) cm.setOption('readOnly', 'nocursor');   // closeEditor() emptied it
            try {
                const data = await this.api('GET',
                    '/api/fm/content?disk=' + encodeURIComponent(disk) +
                    '&path=' + encodeURIComponent(file.key));
                if (seq !== this._editorSeq) return;
                const raw = data.content || '';
                this.editorEol = this._eolOf(raw);
                // CodeMirror and a textarea both hand back \n: compare like with like.
                this.editorContent = raw.replace(/\r\n?/g, '\n');
                this.editorOriginal = this.editorContent;
                this.editorReady = true;
                this.editorLoading = false;
                // Without CodeMirror the textarea is the editor: not an error to show.
                try { await this._ensureCodeMirror(); } catch (e) { return; }
                this.$nextTick(() => { if (seq === this._editorSeq) this._mountCM(); });
            } catch (e) {
                if (seq !== this._editorSeq) return;
                this.editorLoading = false;
                this.editorError = e.message || this.t('editor.load_failed') || 'Failed to open file';
            }
        },

        closeEditor() {
            if (this.editorDirty &&
                !confirm(this.t('editor.discard_confirm') || 'Discard unsaved changes?')) return;
            this._editorSeq++;
            this.editorReady = false;
            this.showEditor = false;
            this.editorFile = null;
            this.editorError = '';
            const cm = this._cmGet();
            if (cm) cm.setValue('');
        },

        async saveEditor() {
            if (!this.editorFile || !this.editorReady || this.editorSaving || !this.editorDirty) return;
            // Another account or server since it was opened: this path is not ours to write any
            // more. The text stays, to be copied.
            if (this.editorSession !== this._sessionScope()) {
                this.editorError = this.t('editor.session_changed');
                return;
            }
            // The editor may move to another file, or get more typing, while the request is out.
            const seq = this._editorSeq;
            const key = this.editorFile.key;
            const disk = this.editorDisk;
            const content = this.editorContent;
            const eol = this.editorEol;
            this.editorSaving = true;
            this.editorError = '';
            try {
                const data = await this.api('PUT', '/api/fm/content',
                    { disk, path: key, content: content.replace(/\n/g, eol) });
                if (seq === this._editorSeq) this.editorOriginal = content;
                if (this.detailFile && this.detailFile.key === key && this.currentDisk === disk
                    && data && typeof data.size === 'number') {
                    this.detailFile.size = data.size;
                    this._listRev++;
                }
                this.showToast(this.t('editor.saved') || 'Saved');
            } catch (e) {
                const message = e.message || this.t('editor.save_failed') || 'Save failed';
                if (seq === this._editorSeq) this.editorError = message;
                else this.showToast(message, 'error', 4000);
            } finally {
                if (seq === this._editorSeq) this.editorSaving = false;
            }
        },
    },
    getters: {
        get editorDirty() { return this.editorContent !== this.editorOriginal; },
    },
    template,
});
