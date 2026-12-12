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

        // Disk switching
        switchDisk(disk) {
            this.currentDisk = disk;
            this.currentPath = '';
            this._updateUrlPath();
            this.loadFiles();
            this.loadQuota();
            this.sidebarOpen = false;
        },
    };
}
