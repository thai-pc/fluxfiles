// Config / code editor: the can-edit gate and the open stub. The modal, CodeMirror loading,
// save and close live in the lazy chunk assets/src/features/editor (loaded on first use).
// Part of the fluxFilesApp() component; composed in ../main.js (see lib/compose.js).

export function editorState() {
    return {
        // Read by the Escape/overlay handlers in the chunk's template and by nothing else
        // before it loads; kept in core like every showX flag.
        showEditor: false,
        _editorOpening: false,   // a chunk load is in flight: a second click must not open twice
    };
}

export function editor() {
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

        async openEditor(file) {
            if (!file || !this.canEditFile(file) || this._editorOpening) return;
            // Read at click time, like the pre-chunk code did: the chunk may take a moment to load.
            const disk = this.currentDisk;
            this._editorOpening = true;
            let ok;
            try { ok = await this.ensureFeature('editor', ['_openEditor']); } finally { this._editorOpening = false; }
            if (ok) await this._openEditor(file, disk);
        },
    };
}
