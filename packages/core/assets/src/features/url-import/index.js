// Chunk "url-import": the "Import from URL" dialog (template.html). Loaded the first time it opens
// (core/trash.js openUrlImport()). Built by scripts/build-ui.sh into assets/ui/url-import.min.js;
// core keeps showUrlImport, the canImport gate and closeUrlImport().
// The disk and the folder are read when Import is clicked.
import template from './template.html';

window.FluxFilesUI.__define('url-import', {
    state: {
        urlImportUrl: '',
        urlImportState: 'input', // 'input' | 'importing' | 'success' | 'error'
        urlImportError: '',
        urlImportResult: null,
        _importSeq: 0,           // an import answered after an account switch is dropped
    },
    open() {
        // Reopened while an import runs: show it, not an empty form.
        if (this.urlImportState !== 'importing') this._resetUrlImport();
        this.showUrlImport = true;
        this.$nextTick(() => { try { this.$refs.urlImportInput?.focus(); } catch (e) {} });
    },
    methods: {
        _resetUrlImport() {
            this.urlImportUrl = '';
            this.urlImportError = '';
            this.urlImportResult = null;
            this.urlImportState = 'input';
        },

        // Another user, tenant or server (core/nav.js _leaveSession): the typed URL goes too.
        _dropUrlImport() {
            this._importSeq++;
            this._resetUrlImport();
        },

        async importUrl() {
            const url = (this.urlImportUrl || '').trim();
            if (!url || this.urlImportState === 'importing') return;
            // allowedTypes in picker mode: judge by the URL's file extension when it has one.
            let importName = '';
            try { importName = decodeURIComponent(new URL(url).pathname.split('/').pop() || ''); } catch (e) { /* server validates the URL */ }
            if (this._typeExt(importName) && !this._typeAllowed({ name: importName, type: 'file' })) {
                this.urlImportState = 'error';
                this.urlImportError = this.t('error.type_not_allowed', { name: importName });
                return;
            }
            this.urlImportState = 'importing';
            this.urlImportError = '';
            const seq = this._importSeq;
            try {
                const res = await this.api('POST', '/api/fm/import-url', {
                    disk: this.currentDisk,
                    path: this.currentPath,
                    url: url
                });
                if (seq !== this._importSeq) return;   // another account by now
                this.urlImportResult = res;
                this.urlImportState = 'success';
                this.showToast(this.t('import.success'), 'success');
                this.postMessage('FM_EVENT', { event: 'import:done', key: res && res.key });
                this.loadFiles();
                this.loadQuota();
            } catch (err) {
                if (seq !== this._importSeq) return;
                this.urlImportState = 'error';
                this.urlImportError = err.message || this.t('error.import_failed');
            }
        },
    },
    template,
});
