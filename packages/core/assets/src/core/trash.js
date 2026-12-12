// Trash (soft-delete) and URL import.
// Part of the fluxFilesApp() component; composed in ../main.js (see lib/compose.js).

export function trashImport() {
    return {
        // Trash (soft-delete) — gated by the 'delete' permission.
        get canManageTrash() {
            const perms = this._tokenPayload().perms;
            return Array.isArray(perms) && perms.includes('delete');
        },

        // ── Import from URL ─────────────────────────────────────────────────
        get canImport() {
            return !!this._tokenPayload().allow_url_import;
        },

        openUrlImport() {
            this.urlImportUrl = '';
            this.urlImportError = '';
            this.urlImportResult = null;
            this.urlImportState = 'input';
            this.showUrlImport = true;
            this.$nextTick(() => { try { this.$refs.urlImportInput?.focus(); } catch (e) {} });
        },
        closeUrlImport() { this.showUrlImport = false; },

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
            try {
                const res = await this.api('POST', '/api/fm/import-url', {
                    disk: this.currentDisk,
                    path: this.currentPath,
                    url: url
                });
                this.urlImportResult = res;
                this.urlImportState = 'success';
                this.showToast(this.t('import.success'), 'success');
                this.postMessage('FM_EVENT', { event: 'import:done', key: res && res.key });
                this.loadFiles();
                this.loadQuota();
            } catch (err) {
                this.urlImportState = 'error';
                this.urlImportError = err.message || this.t('error.import_failed');
            }
        },

        async openTrash() {
            this.showTrash = true;
            this.trashError = '';
            await this.loadTrash();
        },

        async loadTrash() {
            this.trashLoading = true;
            this.trashError = '';
            try {
                const data = await this.api('GET', '/api/fm/trash/list?disk=' + encodeURIComponent(this.currentDisk));
                this.trashEntries = Array.isArray(data) ? data : [];
            } catch (e) {
                this.trashError = e.message || this.t('error.generic');
                this.trashEntries = [];
            } finally {
                this.trashLoading = false;
            }
        },

        closeTrash() {
            this.showTrash = false;
        },

        async restoreItem(id) {
            try {
                const r = await this.api('POST', '/api/fm/trash/restore', { disk: this.currentDisk, trash_id: id });
                this.showToast(this.t('trash.restored'), 'success');
                this.postMessage('FM_EVENT', { event: 'restore:done', key: r && r.key });
                await this.loadTrash();
                this.loadFiles();
                this.loadQuota();
            } catch (e) {
                this.showToast(e.message || this.t('error.generic'), 'error', 4000);
            }
        },

        async purgeItem(id) {
            try {
                await this.api('POST', '/api/fm/trash/purge', { disk: this.currentDisk, trash_id: id });
                this.showToast(this.t('trash.purged'), 'success');
                await this.loadTrash();
                this.loadQuota();
            } catch (e) {
                this.showToast(e.message || this.t('error.generic'), 'error', 4000);
            }
        },

        async emptyTrashAll() {
            try {
                await this.api('POST', '/api/fm/trash/empty', { disk: this.currentDisk });
                this.showToast(this.t('trash.emptied'), 'success');
                await this.loadTrash();
                this.loadQuota();
            } catch (e) {
                this.showToast(e.message || this.t('error.generic'), 'error', 4000);
            }
        },
    };
}
