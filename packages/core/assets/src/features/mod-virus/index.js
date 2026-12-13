// Chunk "mod-virus": the on-demand scan panel (template.html) of the paid `virus` module, for files
// stored before scanning was on (or written by a path no scan covers). Uploads are scanned by the
// server, fail-closed; what the upload zone says about that stays in core. Registered in
// core/modules.js. Built by scripts/build-ui.sh into assets/ui/mod-virus.min.js.
// The panel is bound to the file and the disk it was opened on (virusTarget, virusDisk).
import template from './template.html';

window.FluxFilesUI.__define('mod-virus', {
    state: {
        showVirusScan: false,
        virusDisk: '',
        virusTarget: null,
        virusBusy: false,
        virusResult: null,          // { clean, threat, scanned_at }
        virusError: '',
        virusErrorCode: '',
        _virusSeq: 0,               // only the scan of the newest opening may paint
    },
    getters: {
        get virusErrorIsInstall() { return this._isInstallError(this.virusErrorCode); },
    },
    methods: {
        closeVirusScan() { this.showVirusScan = false; },

        async runVirusScan() {
            if (!this.virusTarget || this.virusBusy) return;
            this.virusBusy = true;
            this.virusResult = null;
            this.virusError = '';
            this.virusErrorCode = '';
            const seq = this._virusSeq;
            const target = this.virusTarget;
            try {
                const result = await this.api('POST', '/api/fm/virus/scan', {
                    disk: this.virusDisk, path: target.key,
                });
                // Another file's "clean" must never show under this one. A threat found after the
                // dialog moved on or closed is still said.
                if (seq === this._virusSeq) this.virusResult = result;
                if ((seq !== this._virusSeq || !this.showVirusScan) && result && !result.clean) {
                    this.showToast(target.name + ': ' + this.t('virus.infected', { threat: result.threat || '' }), 'error', 10000);
                }
                this.postMessage('FM_EVENT', {
                    event: 'virus:scanned', key: target.key, clean: !!(result && result.clean),
                });
            } catch (e) {
                const message = e.message || this.t('error.generic');
                if (seq !== this._virusSeq || !this.showVirusScan) this.showToast(message, 'error', 4000);
                if (seq !== this._virusSeq) return;
                this.virusError = message;
                this.virusErrorCode = e.code || '';
            } finally {
                if (seq === this._virusSeq) this.virusBusy = false;
            }
        },
    },
    // Called by openModule() with what was read at click time. Opening starts the scan.
    open(item, disk) {
        this.virusDisk = disk;
        this.virusTarget = item;
        this.virusResult = null;
        this.virusError = '';
        this.virusErrorCode = '';
        this.showVirusScan = true;
        this._virusSeq++;
        this.virusBusy = false;     // a scan of the previous file may still be out
        this.runVirusScan();
    },
    close() { this.closeVirusScan(); },
    template,
});
