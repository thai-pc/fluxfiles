// Usage dashboard view helpers (refresh debounce, quota meter, type labels).
// Part of the fluxFilesApp() component; composed in ../main.js (see lib/compose.js).

export function usageView() {
    return {
        get usageRefreshReady() { return Date.now() - this._usageRefreshAt >= 60000; },

        // Quota status → meter colour class.
        get usageStatusClass() {
            const s = this.usageInfo && this.usageInfo.quota && this.usageInfo.quota.status;
            return s === 'critical' ? 'is-critical' : (s === 'warning' ? 'is-warning' : 'is-ok');
        },

        // Localised label for a type-group key (image/video/.../other).
        usageTypeLabel(type) {
            const k = this.t('usage.' + type);
            return k === 'usage.' + type ? type : k;
        },

        // Jump from a top-folder row into that folder in the manager.
        usageGoFolder(path) {
            this.closeUsage();
            this.navigate(path === '/' ? '' : path.replace(/^\//, ''));
        },
    };
}
