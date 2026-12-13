// Breadcrumbs and disk switching.
// Part of the fluxFilesApp() component; composed in ../main.js (see lib/compose.js).

export function nav() {
    return {
        get breadcrumbs() {
            const parts = this.currentPath.split('/').filter(Boolean);
            const crumbs = [{ name: this.t('common.root') || 'All files', path: '' }];
            let cumulative = '';
            for (const part of parts) {
                cumulative += (cumulative ? '/' : '') + part;
                crumbs.push({ name: part, path: cumulative });
            }
            return crumbs;
        },

        // Server, user and tenant the manager acts for right now.
        _sessionScope() {
            const claims = this._tokenPayload();
            return [this.endpoint, claims.sub, claims.prefix].join('|');
        },

        // Disk switching
        switchDisk(disk) {
            if (disk !== this.currentDisk) this._leaveDisk();
            this.currentDisk = disk;
            this.currentPath = '';
            this._updateUrlPath();
            this.loadFiles();
            this.loadQuota();
            this.sidebarOpen = false;
        },

        // The list, the selection, the detail panel and the open menus and dialogs belong to the
        // disk being left: acting on them afterwards would send its paths to the new disk. They
        // are cleared at once, not when the new list arrives (it may be slow, or fail).
        _leaveDisk() {
            this.selected = [];
            this.detailFile = null;
            this.files = [];
            this.folders = [];
            this.desktopContextMenu = null;
            this.mobileActionSheet = null;
            this.showConfirm = false;
            this.showBulkMove = false;
            this.showCrossDisk = false;
            this.closeRename();
            this.closeAiVision();
            this._closeModules();
            this.closeVirusScan();
            this.closeBackup();
            this.closeLegalHold();
            if (this.showChmod) this.closeChmod();
            // Search results are keys of the old disk too.
            this.searchQuery = '';
            this.searchResults = null;
            this._scheduleSearch();
            if (this.linkModal && this.linkStage !== 'done') this.closeLinkModal();
        },
    };
}
