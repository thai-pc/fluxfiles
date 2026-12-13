// Trash (soft-delete: the panel is the lazy chunk features/trash) and URL import.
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

        // The panel (list, restore, delete forever, empty) is the lazy chunk assets/src/features/trash;
        // this stub loads it on first use. The disk is read at click time, not after the load.
        async openTrash() {
            if (this._trashOpening) return;
            const disk = this.currentDisk;
            this._trashOpening = true;
            let ok;
            try { ok = await this.ensureFeature('trash', ['_openTrash', 'restoreItem', 'purgeItem', 'emptyTrashAll']); } finally { this._trashOpening = false; }
            if (ok) await this._openTrash(disk);
        },
    };
}
