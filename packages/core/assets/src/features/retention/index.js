// Chunk "retention": the panel (template.html) that previews and applies the token's
// retention_rules (paid `legal-hold` module). Opened by openRetention() (core/moddialogs.js) from
// the Activity panel; the gate (canRetention) stays in core. Built by scripts/build-ui.sh into
// assets/ui/retention.min.js.
// The panel is bound to the disk it was opened on: Apply acts on what the preview listed.
import template from './template.html';

window.FluxFilesUI.__define('retention', {
    state: {
        showRetention: false,
        retentionDisk: '',
        retentionBusy: false,
        retentionMode: '',          // 'preview' | 'apply'
        retentionResult: null,
        retentionError: '',
        retentionErrorCode: '',
        _retentionSeq: 0,           // a preview answering after a reopen is dropped
    },
    getters: {
        // Items the sweep would act on: held files are listed but never touched.
        get retentionActionable() {
            const items = this.retentionResult && this.retentionResult.items;
            return items ? items.filter(it => it.result !== 'held').length : 0;
        },
        get retentionErrorIsInstall() { return this._isInstallError(this.retentionErrorCode); },
    },
    methods: {
        closeRetention() { this.showRetention = false; },

        // Apply only after a preview, and confirm — it trashes/deletes in bulk.
        async runRetention(dryRun) {
            if (this.retentionBusy) return;
            if (!dryRun && !window.confirm(this.t('retention.confirm', { count: this.retentionActionable }))) return;
            this.retentionBusy = true;
            this.retentionMode = dryRun ? 'preview' : 'apply';
            this.retentionError = '';
            this.retentionErrorCode = '';
            const seq = this._retentionSeq;
            try {
                const result = await this.api('POST', '/api/fm/retention/run', { disk: this.retentionDisk, dry_run: dryRun });
                if (seq === this._retentionSeq) this.retentionResult = result;
                if (!dryRun && (seq !== this._retentionSeq || !this.showRetention)) {
                    this.showToast(this.t('retention.applied_summary', { count: result.acted, held: result.held, errors: result.errors }),
                        result.errors > 0 ? 'error' : 'success', 8000);
                }
                if (!dryRun) {
                    this.loadFiles();
                    this.postMessage('FM_EVENT', { event: 'retention:applied', acted: result.acted });
                }
            } catch (e) {
                const message = e.message || this.t('error.generic');
                if (seq !== this._retentionSeq || !this.showRetention) this.showToast(message, 'error', 4000);
                if (seq !== this._retentionSeq) return;
                this.retentionError = message;
                this.retentionErrorCode = e.code || '';
            } finally {
                this.retentionBusy = false;
            }
        },
    },
    // Called by _openPanel() with the disk read at click time.
    open(_, disk) {
        this._retentionSeq++;
        this.retentionDisk = disk;
        this.retentionResult = null;
        this.retentionError = '';
        this.retentionErrorCode = '';
        this.showRetention = true;
    },
    close() { this.closeRetention(); },
    template,
});
