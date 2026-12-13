// Context menus and bulk-operation helpers (progress, bulk move, download).
// Part of the fluxFilesApp() component; composed in ../main.js (see lib/compose.js).

export function menu() {
    return {
        // Right-click on a file or folder card: mobile gets the action sheet
        // (bottom drawer), desktop gets a small menu positioned at the cursor.
        itemContextMenu(item, event) {
            if (window.innerWidth <= 768) {
                this.mobileActionSheet = item;
                return;
            }
            const menuW = 190, menuH = 250, pad = 8;
            this.desktopContextMenu = {
                item,
                x: Math.max(pad, Math.min(event.clientX, window.innerWidth - menuW - pad)),
                y: Math.max(pad, Math.min(event.clientY, window.innerHeight - menuH - pad)),
            };
        },

        closeActionSheet() {
            this.mobileActionSheet = null;
        },

        desktopContextMenu: null,   // { item, x, y } or null
        closeDesktopContextMenu() {
            this.desktopContextMenu = null;
        },

        // Bulk progress helper
        startBulk(action, total) {
            this.bulkBusy = true;
            this.bulkAction = action;
            this.bulkTotal = total;
            this.bulkDone = 0;
            this.bulkProgress = 0;
        },

        tickBulk() {
            this.bulkDone++;
            this.bulkProgress = Math.round((this.bulkDone / this.bulkTotal) * 100);
        },

        endBulk() {
            this.bulkBusy = false;
            this.bulkProgress = 0;
            this.bulkTotal = 0;
            this.bulkDone = 0;
            this.bulkAction = '';
        },

        // Bulk move (same disk — to a folder)
        openBulkMove() {
            if (this.selected.length === 0) return;
            this.bulkMoveTarget = this.currentPath;
            this.showBulkMove = true;
        },

        async executeBulkMove() {
            if (!this.bulkMoveTarget && this.bulkMoveTarget !== '') return;

            this.showBulkMove = false;
            const disk = this.currentDisk;
            const dir = this.bulkMoveTarget;
            const items = [...this.selected];
            this.startBulk('Moving', items.length);
            if (!await this._metaSettled()) return this.endBulk();

            var errors = 0;
            for (const file of items) {
                try {
                    const destPath = (dir ? dir + '/' : '') + file.name;
                    await this.api('POST', '/api/fm/move', {
                        disk,
                        from: file.key,
                        to: destPath
                    });
                    this.postMessage('FM_EVENT', { event: 'move:done', key: file.key, to: destPath });
                } catch (err) {
                    errors++;
                    console.error('FluxFiles: Bulk move failed', file.key, err);
                    this.showToast(err.message || this.t('error.generic'), 'error', 4000);
                }
                this.tickBulk();
            }

            this.endBulk();
            if (errors === 0) {
                this.showToast(this.t('common.success'), 'success');
            }
            this.selected = [];
            this.detailFile = null;
            this.loadFiles();
        },

        // Bulk download (sequential) — files only; folders have no direct URL.
        async bulkDownload() {
            const files = this.selected.filter(f => f.type !== 'dir' && f.url);
            if (files.length === 0) return;
            for (const file of files) {
                this.downloadFile(file);
                // Small delay so browser doesn't block multiple downloads
                await new Promise(r => setTimeout(r, 300));
            }
        },
    };
}
