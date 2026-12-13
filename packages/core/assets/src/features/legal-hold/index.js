// Chunk "legal-hold": the place/release panel (template.html) of the paid `legal-hold` module.
// Enforcement (blocking delete/trash/rename/move on a held path) is free/core and runs
// server-side without any of this UI; the hold badge and tooltip stay in core too. Opened by
// openLegalHold() (core/moddialogs.js). Built by scripts/build-ui.sh into
// assets/ui/legal-hold.min.js.
// The panel is bound to the item and the disk it was opened on (legalHoldTarget, legalHoldDisk).
import template from './template.html';

window.FluxFilesUI.__define('legal-hold', {
    state: {
        showLegalHold: false,
        legalHoldDisk: '',
        legalHoldTarget: null,      // the file/folder the panel was opened for
        legalHoldMode: 'view',      // 'view' | 'place' | 'release'
        legalHoldReason: '',
        legalHoldBusy: false,
        legalHoldError: '',
        legalHoldErrorCode: '',
    },
    getters: {
        get legalHoldErrorIsInstall() { return this._isInstallError(this.legalHoldErrorCode); },
    },
    methods: {
        closeLegalHold() { this.showLegalHold = false; },

        startPlaceLegalHold() {
            this.legalHoldMode = 'place';
            this.legalHoldReason = '';
            this.legalHoldError = '';
            this.legalHoldErrorCode = '';
        },

        startReleaseLegalHold() {
            this.legalHoldMode = 'release';
            this.legalHoldReason = '';
            this.legalHoldError = '';
            this.legalHoldErrorCode = '';
        },

        cancelLegalHoldForm() {
            this.legalHoldMode = 'view';
            this.legalHoldError = '';
            this.legalHoldErrorCode = '';
        },

        async placeLegalHold() {
            if (!this.legalHoldTarget || this.legalHoldBusy || !this.legalHoldReason.trim()) return;
            this.legalHoldBusy = true;
            this.legalHoldError = '';
            this.legalHoldErrorCode = '';
            const target = this.legalHoldTarget;   // the dialog may be reopened for another item meanwhile
            try {
                const data = await this.api('POST', '/api/fm/hold', {
                    disk: this.legalHoldDisk, path: target.key, reason: this.legalHoldReason.trim(),
                });
                Object.assign(target, {
                    on_hold: true, hold_id: data.hold_id, hold_reason: data.reason,
                    hold_placed_by: data.placed_by, hold_placed_at: data.placed_at,
                });
                if (this.legalHoldTarget === target) this.legalHoldMode = 'view';
                this.showToast(this.t('legal_hold.placed'), 'success');
                this.postMessage('FM_EVENT', { event: 'legal_hold:placed', key: target.key, hold_id: data.hold_id });
                this.loadFiles();
            } catch (e) {
                const message = e.message || this.t('error.generic');
                if (this.legalHoldTarget !== target || !this.showLegalHold) this.showToast(message, 'error', 4000);
                if (this.legalHoldTarget !== target) return;
                this.legalHoldError = message;
                this.legalHoldErrorCode = e.code || '';
            } finally {
                this.legalHoldBusy = false;
            }
        },

        async releaseLegalHold() {
            if (!this.legalHoldTarget || !this.legalHoldTarget.hold_id || this.legalHoldBusy || !this.legalHoldReason.trim()) return;
            this.legalHoldBusy = true;
            this.legalHoldError = '';
            this.legalHoldErrorCode = '';
            const target = this.legalHoldTarget;
            try {
                await this.api('POST', '/api/fm/hold/release', {
                    disk: this.legalHoldDisk, hold_id: target.hold_id, reason: this.legalHoldReason.trim(),
                });
                Object.assign(target, {
                    on_hold: false, hold_id: null, hold_reason: null, hold_placed_by: null, hold_placed_at: null,
                });
                if (this.legalHoldTarget === target) this.legalHoldMode = 'view';
                this.showToast(this.t('legal_hold.released'), 'success');
                this.postMessage('FM_EVENT', { event: 'legal_hold:released', key: target.key });
                this.loadFiles();
            } catch (e) {
                const message = e.message || this.t('error.generic');
                if (this.legalHoldTarget !== target || !this.showLegalHold) this.showToast(message, 'error', 4000);
                if (this.legalHoldTarget !== target) return;
                this.legalHoldError = message;
                this.legalHoldErrorCode = e.code || '';
            } finally {
                this.legalHoldBusy = false;
            }
        },
    },
    // Called by _openPanel() with what was read at click time.
    open(item, disk) {
        this.legalHoldDisk = disk;
        this.legalHoldTarget = item;
        this.legalHoldMode = 'view';
        this.legalHoldReason = '';
        this.legalHoldError = '';
        this.legalHoldErrorCode = '';
        this.showLegalHold = true;
    },
    close() { this.closeLegalHold(); },
    template,
});
