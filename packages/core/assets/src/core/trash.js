// Trash (soft-delete) and URL import: their panels are the lazy chunks features/trash and url-import.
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

        // The dialog is the lazy chunk assets/src/features/url-import; this stub loads it on first use.
        openUrlImport() {
            return this._openPanel('url-import', () => this.canImport, null);
        },
        closeUrlImport() { this.showUrlImport = false; },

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
