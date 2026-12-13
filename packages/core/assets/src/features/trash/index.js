// Chunk "trash": the Trash panel (template.html): list, restore, delete forever, empty trash.
// Loaded the first time it opens (core/trash.js openTrash()). Built by scripts/build-ui.sh into
// assets/ui/trash.min.js; core keeps showTrash, the canManageTrash gate the toolbar and menu read,
// the soft-delete call itself (fileops.js) and the openTrash() stub.
// The panel is bound to the disk it was opened on (trashDisk): a disk switch while the chunk loads
// never redirects the list, a restore, a purge or "Empty trash" to another disk.
import template from './template.html';

window.FluxFilesUI.__define('trash', {
    state: {
        trashDisk: '',
        trashEntries: [],
        trashLoading: false,
        trashError: '',
        _trashBusy: {},     // 'restore:<id>' / 'purge:<id>' / 'empty' -> a request is in flight (a double click sends one)
        _trashSeq: 0,       // only the newest list read may paint (a slow one for another disk must not)
    },
    methods: {
        // disk was read at click time (the stub), not after the chunk loaded.
        async _openTrash(disk) {
            this.trashDisk = disk;
            this.showTrash = true;
            this.trashError = '';
            await this.loadTrash();
        },

        async loadTrash() {
            const seq = ++this._trashSeq;
            this.trashLoading = true;
            this.trashError = '';
            try {
                const data = await this.api('GET', '/api/fm/trash/list?disk=' + encodeURIComponent(this.trashDisk));
                if (seq !== this._trashSeq) return;
                this.trashEntries = Array.isArray(data) ? data : [];
            } catch (e) {
                if (seq !== this._trashSeq) return;
                this.trashError = e.message || this.t('error.generic');
                this.trashEntries = [];
            } finally {
                if (seq === this._trashSeq) this.trashLoading = false;
            }
        },

        closeTrash() {
            this.showTrash = false;
        },

        async restoreItem(id) {
            const k = 'restore:' + id;
            if (this._trashBusy[k]) return;
            this._trashBusy[k] = true;
            try {
                const r = await this.api('POST', '/api/fm/trash/restore', { disk: this.trashDisk, trash_id: id });
                this.showToast(this.t('trash.restored'), 'success');
                this.postMessage('FM_EVENT', { event: 'restore:done', key: r && r.key });
                await this.loadTrash();
                this.loadFiles();
                this.loadQuota();
            } catch (e) {
                this.showToast(e.message || this.t('error.generic'), 'error', 4000);
            } finally {
                delete this._trashBusy[k];
            }
        },

        async purgeItem(id) {
            const k = 'purge:' + id;
            if (this._trashBusy[k]) return;
            this._trashBusy[k] = true;
            try {
                await this.api('POST', '/api/fm/trash/purge', { disk: this.trashDisk, trash_id: id });
                this.showToast(this.t('trash.purged'), 'success');
                await this.loadTrash();
                this.loadQuota();
            } catch (e) {
                this.showToast(e.message || this.t('error.generic'), 'error', 4000);
            } finally {
                delete this._trashBusy[k];
            }
        },

        async emptyTrashAll() {
            if (this._trashBusy.empty) return;
            this._trashBusy.empty = true;
            try {
                await this.api('POST', '/api/fm/trash/empty', { disk: this.trashDisk });
                this.showToast(this.t('trash.emptied'), 'success');
                await this.loadTrash();
                this.loadQuota();
            } catch (e) {
                this.showToast(e.message || this.t('error.generic'), 'error', 4000);
            } finally {
                delete this._trashBusy.empty;
            }
        },
    },
    template,
});
