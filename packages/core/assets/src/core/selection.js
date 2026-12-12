// Selection: multi-select, shift/ctrl click, select all.
// Part of the fluxFilesApp() component; composed in ../main.js (see lib/compose.js).

export function selection(env) {
    const { _selMemo } = env;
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
                if (idx >= 0) {
                    this.selected.splice(idx, 1);
                } else {
                    this.selected.push(file);
                }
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

        isSelected(file) {
            const sel = this.selected;
            if (_selMemo.arr !== sel || _selMemo.len !== sel.length) {
                _selMemo.arr = sel;
                _selMemo.len = sel.length;
                _selMemo.keys = new Set(sel.map(s => s.key));
            }
            return _selMemo.keys.has(file.key);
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
                    for (const f of range) {
                        if (!keys.has(f.key)) {
                            this.selected.push(f);
                        }
                    }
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
                if (idx >= 0) {
                    this.selected.splice(idx, 1);
                } else {
                    this.selected.push(folder);
                }
            } else {
                // Single click: select only this folder, show in detail
                this.selected = [folder];
                this.detailFile = folder;
                this.activeTab = 'info';
            }
        },
    };
}
