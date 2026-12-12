// Config / code editor with the lazily loaded CodeMirror 5 (state, then members).
// Part of the fluxFilesApp() component; composed in ../main.js (see lib/compose.js).

export function editorState() {
    return {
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
    };
}

export function editor(_cmStore, FM_ASSETS_BASE, FM_VENDOR_VER) {
    return {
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
    };
}
