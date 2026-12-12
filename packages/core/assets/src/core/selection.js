// Selection: multi-select, shift/ctrl click, select all.
// Part of the fluxFilesApp() component; composed in ../main.js (see lib/compose.js).

export function selection(env) {
    return {
        // Multi-select: send selected items as array (when config.multiple)
        selectMultiple() {
            if (this.selected.length === 0) return;
            // Select the matching items and say which were skipped.
            const okItems = this.selected.filter(f => this._typeAllowed(f));
            if (okItems.length !== this.selected.length) {
                this._refuseTypes(this.selected.filter(f => !this._typeAllowed(f)));
                if (okItems.length === 0) return;
            }
            const payload = okItems.map(item => this._toSelectPayload(item));
            this.postMessage('FM_SELECT', payload);
        },

        toggleSelect(file, event) {
            if (event && (event.ctrlKey || event.metaKey)) {
                const idx = this.selected.findIndex(s => s.key === file.key);
                this._setSelected(idx >= 0
                    ? this.selected.filter((_, i) => i !== idx)
                    : [...this.selected, file]);
            } else {
                this.selected = [file];
                // Show detail panel — user clicks "Select" or picks a variant to confirm
                this.detailFile = file;
                this.selectedVariant = 'original';
                this.activeTab = 'info';
                if (file.meta) {
                    this.metaForm = {
                        title: file.meta.title || '',
                        alt_text: file.meta.alt_text || '',
                        caption: file.meta.caption || ''
                    };
                    this.aiTags = file.meta.tags ? file.meta.tags.split(', ').filter(Boolean) : [];
                } else {
                    this.metaForm = { title: '', alt_text: '', caption: '' };
                    this.aiTags = [];
                }
            }
        },

        // The one place the selection changes. Replaces the backing array and applies only
        // the keys that were added or removed to the reactive selectedMap.
        _setSelected(arr) {
            const next = Array.isArray(arr) ? arr : [];
            const prev = env._selKeys;
            const cur = new Set(next.map(s => s.key));
            for (const k of prev) if (!cur.has(k)) delete this.selectedMap[k];
            for (const k of cur) if (!prev.has(k)) this.selectedMap[k] = true;
            env._selKeys = cur;
            this._sel = next;
        },

        isSelected(file) {
            return !!this.selectedMap[file.key];
        },

        // Select all / deselect all (folders + files)
        selectAll() {
            this.selected = [...this.filteredFolders, ...this.filteredFiles];
        },

        deselectAll() {
            this.selected = [];
            this.detailFile = null;
        },

        startResizeDetail(e) {
            e.preventDefault();
            this._resizeDetail = { startX: e.clientX, startW: this.detailPanelWidth };
            document.addEventListener('mousemove', this._resizeDetailMove);
            document.addEventListener('mouseup', this._resizeDetailUp);
            document.body.style.cursor = 'col-resize';
            document.body.style.userSelect = 'none';
        },

        // Shift+click range select (folders + files in display order)
        shiftSelect(file, event) {
            if (event && event.shiftKey && this.selected.length > 0) {
                const allItems = [...this.filteredFolders, ...this.filteredFiles];
                const lastSelected = this.selected[this.selected.length - 1];
                const lastIdx = allItems.findIndex(f => f.key === lastSelected.key);
                const currIdx = allItems.findIndex(f => f.key === file.key);

                if (lastIdx >= 0 && currIdx >= 0) {
                    const start = Math.min(lastIdx, currIdx);
                    const end = Math.max(lastIdx, currIdx);
                    const range = allItems.slice(start, end + 1);

                    const keys = new Set(this.selected.map(s => s.key));
                    this._setSelected([...this.selected, ...range.filter(f => !keys.has(f.key))]);
                    return true;
                }
            }
            return false;
        },

        handleFileClick(file, event) {
            if (event && event.shiftKey) {
                if (this.shiftSelect(file, event)) return;
            }
            this.toggleSelect(file, event);
        },

        toggleFolderSelect(folder, event) {
            if (event && (event.ctrlKey || event.metaKey)) {
                // Multi-select: toggle folder in selection
                const idx = this.selected.findIndex(s => s.key === folder.key);
                this._setSelected(idx >= 0
                    ? this.selected.filter((_, i) => i !== idx)
                    : [...this.selected, folder]);
            } else {
                // Single click: select only this folder, show in detail
                this.selected = [folder];
                this.detailFile = folder;
                this.activeTab = 'info';
            }
        },
    };
}
