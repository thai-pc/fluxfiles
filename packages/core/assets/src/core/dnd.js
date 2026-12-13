// Drag a file/folder onto a folder (sidebar or grid) to move it.
// Part of the fluxFilesApp() component; composed in ../main.js (see lib/compose.js).

export function dnd() {
    return {
        // ── Drag a file/folder onto a folder (sidebar or grid) to move it ────
        onItemDragStart(item, ev) {
            this.dragItem = item;
            this.dragKey = item.key;
            try {
                ev.dataTransfer.effectAllowed = 'move';
                ev.dataTransfer.setData('application/x-fluxfiles', item.key);
            } catch (e) { /* some browsers restrict setData */ }
        },
        onItemDragEnd() { this.dragItem = null; this.dragKey = null; this.dropTarget = null; },

        // Only react to OUR internal drags — an OS file drag (upload) has no dragItem.
        onFolderDragOver(key, ev) {
            if (!this.dragItem) return;
            ev.preventDefault();
            try { ev.dataTransfer.dropEffect = 'move'; } catch (e) {}
            this.dropTarget = key;
        },
        onFolderDragLeave(key) { if (this.dropTarget === key) this.dropTarget = null; },

        async onFolderDrop(targetKey, ev) {
            if (!this.dragItem) return;           // external file drop → leave it to the upload dropzone
            if (ev) ev.preventDefault();
            const dragged = this.dragItem;
            this.dragItem = null;
            this.dragKey = null;
            this.dropTarget = null;
            // Move the whole selection if the dragged item is part of a multi-select.
            const items = (this.selected.some(s => s.key === dragged.key) && this.selected.length > 1)
                ? [...this.selected] : [dragged];
            await this.moveItemsTo(items, targetKey);
        },

        async moveItemsTo(items, targetDir) {
            // Filter out no-ops and illegal moves up front so the progress count is honest.
            const moves = items.filter((it) => {
                const parent = it.key.includes('/') ? it.key.slice(0, it.key.lastIndexOf('/')) : '';
                if (parent === targetDir) return false;                      // already there
                if (it.type === 'dir' && (targetDir === it.key || targetDir.startsWith(it.key + '/'))) {
                    this.showToast(this.t('error.move_into_self') || 'Cannot move a folder into itself', 'error', 4000);
                    return false;
                }
                return true;
            });
            if (moves.length === 0) return;

            const disk = this.currentDisk;
            this.startBulk('Moving', moves.length);
            if (!await this._metaSettled()) return this.endBulk();
            let errors = 0;
            for (const it of moves) {
                try {
                    const dest = (targetDir ? targetDir + '/' : '') + it.name;
                    await this.api('POST', '/api/fm/move', { disk, from: it.key, to: dest });
                    this.postMessage('FM_EVENT', { event: 'move:done', key: it.key, to: dest });
                } catch (err) {
                    errors++;
                    console.error('FluxFiles: move failed', it.key, err);
                    this.showToast(err.message || this.t('error.generic'), 'error', 4000);
                }
                this.tickBulk();
            }
            this.endBulk();
            if (errors === 0) this.showToast(this.t('common.success'), 'success');
            this.selected = [];
            this.detailFile = null;
            this.dirChildren = {};   // invalidate the tree cache (moved subtrees changed)
            this.loadFiles();
        },
    };
}
