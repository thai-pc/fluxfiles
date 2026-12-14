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
            // "a" and "a/" are the same tenant root.
            return [this.endpoint, claims.sub, String(claims.prefix || '').replace(/^\/+|\/+$/g, '')].join('|');
        },

        // Another server, user or tenant. A disk switch keeps the panels that are bound to their
        // disk; this closes them too and drops their rows and the storage figures.
        _leaveSession() {
            this._accountGen++;
            this.zipBusy = false;
            this.optimizeBusy = false;
            this.showTrash = false;
            this.showActivity = false;
            this.showComplianceScorecard = false;
            this.showUsage = false;
            this.showVersions = false;
            this.closeNewFolder();
            this.closeUrlImport();
            // The typed URL and the editors' settings, where their chunk is loaded.
            for (const drop of ['_dropUrlImport', '_dropCrop', '_dropWatermark']) if (this[drop]) this[drop]();
            // The embedded tools hold the previous account's session or document.
            this.closeTerminal();
            this.closePdfTools();
            this.closeOffice();
            this.closeEsign();
            // What a lazy panel has loaded (a key exists only once its chunk did). auditDisk goes
            // too, so an integrity check still running cannot fill its result back in.
            const loaded = {
                trashEntries: [], activityEntries: [], versionEntries: [], auditDisk: '',
                fixityResult: null, chainResult: null, fixityError: '', chainError: '', complianceData: null,
            };
            for (const [k, empty] of Object.entries(loaded)) if (this[k]) this[k] = empty;
            this._quotaSeq++;
            this.quotaInfo = null;
            this.quotaPercent = 0;
            this.quotaLabel = '';
            this.modulesUnavailable = [];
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
            // The sidebar tree holds folder names of the old disk; late answers are dropped.
            this._treeGen++;
            this.dirChildren = {};
            this.expandedDirs = {};
            this.treeLoading = {};
            this.desktopContextMenu = null;
            this.mobileActionSheet = null;
            this.showConfirm = false;
            this.showBulkMove = false;
            this.showCrossDisk = false;
            this.closeRename();
            this._closeModules();
            if (this.showChmod) this.closeChmod();
            // Search results are keys of the old disk too.
            this.searchQuery = '';
            this.searchResults = null;
            this._scheduleSearch();
        },
    };
}
