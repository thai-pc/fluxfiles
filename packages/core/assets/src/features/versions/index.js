// Chunk "versions": the Version history panel (template.html) of the paid `versioning` module:
// list, restore. Loaded the first time it opens for a file (core/moddialogs.js openVersionHistory()).
// Built by scripts/build-ui.sh into assets/ui/versions.min.js; core keeps showVersions, the
// versionGate / canVersionFile gates the menus read and the openVersionHistory() stub.
// The panel is bound to the file and the disk it was opened on (versionTarget, versionsDisk): a
// disk switch or a new selection while the chunk loads never redirects the list or a restore.
import template from './template.html';

window.FluxFilesUI.__define('versions', {
    state: {
        versionsDisk: '',
        versionTarget: null,        // the file the panel was opened for
        versionEntries: [],
        versionsLoading: false,
        versionsError: '',
        versionsErrorCode: '',
        _versionRestoring: {},      // version id -> a restore is in flight (a double click sends one)
    },
    getters: {
        get versionsErrorIsInstall() { return this._isInstallError(this.versionsErrorCode); },
    },
    methods: {
        // item / disk were read at click time (the stub), not after the chunk loaded.
        _openVersionHistory(item, disk) {
            if (!item || item.type === 'dir') return;
            this.versionsDisk = disk;
            this.versionTarget = item;
            this.showVersions = true;
            this.versionsError = '';
            this.versionsErrorCode = '';
            this.loadVersions();
        },

        closeVersions() {
            this.showVersions = false;
        },

        async loadVersions() {
            if (!this.versionTarget) return;
            this.versionsLoading = true;
            this.versionsError = '';
            this.versionsErrorCode = '';
            try {
                const data = await this.api('GET', '/api/fm/versions?disk=' + encodeURIComponent(this.versionsDisk)
                    + '&path=' + encodeURIComponent(this.versionTarget.key));
                this.versionEntries = Array.isArray(data.versions) ? data.versions : [];
            } catch (e) {
                this.versionEntries = [];
                this.versionsError = e.message || this.t('error.generic');
                this.versionsErrorCode = e.code || '';
            } finally {
                this.versionsLoading = false;
            }
        },

        async restoreVersion(id) {
            if (!this.versionTarget || this._versionRestoring[id]) return;
            if (!window.confirm(this.t('versions.restore_confirm'))) return;
            this._versionRestoring[id] = true;
            try {
                await this.api('POST', '/api/fm/versions/restore', {
                    disk: this.versionsDisk, path: this.versionTarget.key, version_id: id,
                });
                this.showToast(this.t('versions.restored'), 'success');
                this.postMessage('FM_EVENT', { event: 'version:restored', key: this.versionTarget.key, version_id: id });
                await this.loadVersions();
                this.loadFiles();
            } catch (e) {
                this.showToast(e.message || this.t('error.generic'), 'error', 4000);
            } finally {
                delete this._versionRestoring[id];
            }
        },
    },
    template,
});
