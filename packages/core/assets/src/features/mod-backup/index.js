// Chunk "mod-backup": the panel (template.html) of the paid `backup` module: sync a folder to
// another of the token's disks. Registered in core/modules.js. Built by scripts/build-ui.sh into
// assets/ui/mod-backup.min.js.
// The panel is bound to the folder and the disk it was opened on (backupTarget, backupDisk).
import template from './template.html';

window.FluxFilesUI.__define('mod-backup', {
    state: {
        showBackup: false,
        backupDisk: '',             // the source disk
        backupTarget: null,         // the folder item ({ key: '' } = disk root)
        backupTo: '',
        backupOverwrite: false,
        backupBusy: false,
        backupResult: null,         // { copied, skipped, errors, bytes, truncated, … }
        backupError: '',
        backupErrorCode: '',
    },
    getters: {
        // Destination choices = the token's OWN disks, minus the source one.
        get backupDisks() { return this._otherDisks(this.backupDisk); },
        get backupErrorIsInstall() { return this._isInstallError(this.backupErrorCode); },
    },
    methods: {
        closeBackup() { this.showBackup = false; },

        async runBackup() {
            if (!this.backupTarget || !this.backupTo || this.backupBusy) return;
            this.backupBusy = true;
            this.backupResult = null;
            this.backupError = '';
            this.backupErrorCode = '';
            const target = this.backupTarget;   // the dialog may be reopened for another folder meanwhile
            const to = this.backupTo;
            try {
                const result = await this.api('POST', '/api/fm/backup', {
                    from_disk: this.backupDisk, to_disk: to,
                    path: target.key || '', overwrite: this.backupOverwrite,
                });
                if (this.backupTarget === target) this.backupResult = result;
                if (this.backupTarget !== target || !this.showBackup) {
                    this.showToast(this.t('backup.title') + ': ' + (target.key || '/') + ' \u2192 ' + to + '. ' + this.t('backup.result', {
                        copied: result.copied, skipped: result.skipped, errors: result.errors, size: this.formatSize(result.bytes || 0),
                    }), result.errors > 0 ? 'error' : 'success', 8000);
                }
                this.postMessage('FM_EVENT', { event: 'backup:done', key: target.key, to, result });
            } catch (e) {
                const message = e.message || this.t('error.generic');
                if (this.backupTarget !== target || !this.showBackup) this.showToast(message, 'error', 4000);
                if (this.backupTarget !== target) return;
                this.backupError = message;
                this.backupErrorCode = e.code || '';
            } finally {
                this.backupBusy = false;
            }
        },
    },
    // Called by openModule() with what was read at click time.
    open(item, disk) {
        this.backupDisk = disk;
        this.backupTarget = item;
        this.backupTo = this.backupDisks[0] || '';
        this.backupOverwrite = false;
        this.backupResult = null;
        this.backupError = '';
        this.backupErrorCode = '';
        this.showBackup = true;
    },
    close() { this.closeBackup(); },
    template,
});
