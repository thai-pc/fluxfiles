// File operations: delete, cross-disk copy/move, new folder, rename, copy URL, download and metadata.
// Part of the fluxFilesApp() component; composed in ../main.js (see lib/compose.js).

export function fileops() {
    return {
        // Delete
        async deleteSelected() {
            this.showConfirm = false;
            this.startBulk('Deleting', this.selected.length);

            var errors = 0;
            for (const file of [...this.selected]) {
                try {
                    // Soft-delete files and folders to trash (restorable).
                    await this.api('POST', '/api/fm/trash', { disk: this.currentDisk, path: file.key });
                    this.postMessage('FM_EVENT', { event: 'trash:done', key: file.key });
                } catch (err) {
                    errors++;
                    console.error('FluxFiles: Delete failed', file.key, err);
                    this.showToast(err.message || this.t('error.generic'), 'error', 4000);
                }
                this.tickBulk();
            }

            this.endBulk();
            if (errors === 0) {
                this.showToast(this.t('trash.moved'), 'success');
            }
            this.selected = [];
            this.detailFile = null;
            this.loadFiles();
        },

        confirmDelete() {
            const folders = this.selected.filter(f => f.type === 'dir');
            const files = this.selected.filter(f => f.type !== 'dir');

            if (folders.length > 0 && this.selected.length === 1) {
                // Single folder delete
                this.confirmMessage = this.t('delete.confirm_folder', { name: folders[0].name });
            } else if (folders.length > 0) {
                // Mixed or multiple folders
                this.confirmMessage = this.t('delete.confirm_bulk_folders', {
                    count: this.selected.length,
                    folders: folders.length
                });
            } else if (files.length === 1) {
                this.confirmMessage = this.t('delete.confirm_file', { name: files[0].name });
            } else {
                this.confirmMessage = this.t('delete.confirm_bulk', { count: this.selected.length });
            }
            this.confirmAction = () => this.deleteSelected();
            this.showConfirm = true;
        },

        // Cross-disk copy/move
        openCrossDisk(mode) {
            if (this.selected.length === 0) return;
            this.crossDiskMode = mode;
            this.crossDiskTarget = '';
            this.crossDiskPath = this.currentPath;
            this.showCrossDisk = true;
        },

        get availableDisks() {
            const disks = (this.config && this.config.disks) || [];
            // If no disk list from config, try common defaults
            if (disks.length === 0) {
                return ['local', 's3', 'r2'].filter(d => d !== this.currentDisk);
            }
            return disks.filter(d => d !== this.currentDisk);
        },

        async executeCrossDisk() {
            if (!this.crossDiskTarget) return;

            const action = this.crossDiskMode === 'move' ? 'cross-move' : 'cross-copy';
            const label = this.crossDiskMode === 'move' ? 'Moving' : 'Copying';
            this.showCrossDisk = false;
            this.startBulk(label, this.selected.length);

            var errors = 0;
            for (const file of [...this.selected]) {
                try {
                    const dstPath = (this.crossDiskPath ? this.crossDiskPath + '/' : '') + file.name;
                    await this.api('POST', '/api/fm/' + action, {
                        src_disk: this.currentDisk,
                        src_path: file.key,
                        dst_disk: this.crossDiskTarget,
                        dst_path: dstPath
                    });
                    this.postMessage('FM_EVENT', {
                        event: action + ':done',
                        key: file.key,
                        src_disk: this.currentDisk,
                        dst_disk: this.crossDiskTarget
                    });
                } catch (err) {
                    errors++;
                    console.error('FluxFiles: Cross-disk ' + this.crossDiskMode + ' failed', file.key, err);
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

        cancelCrossDisk() {
            this.showCrossDisk = false;
        },

        // Create folder
        createFolder() {
            this.newFolderName = '';
            this.newFolderError = '';
            this.showNewFolder = true;
            this.$nextTick(() => {
                const input = this.$refs.newFolderInput;
                if (input) input.focus();
            });
        },

        closeNewFolder() {
            this.showNewFolder = false;
            this.newFolderName = '';
            this.newFolderError = '';
            this.newFolderCreating = false;
        },

        async submitNewFolder() {
            const name = (this.newFolderName || '').trim();
            this.newFolderError = '';

            if (!name) {
                this.newFolderError = this.t('folder.name_required') || 'Please enter a folder name';
                return;
            }
            if (/[<>:"/\\|?*]/.test(name)) {
                this.newFolderError = this.t('folder.invalid_chars') || 'Folder name contains invalid characters';
                return;
            }

            this.newFolderCreating = true;
            try {
                await this.api('POST', '/api/fm/mkdir', {
                    disk: this.currentDisk,
                    path: (this.currentPath ? this.currentPath + '/' : '') + name
                });
                this.postMessage('FM_EVENT', { event: 'folder:created', name: name });
                this.loadFiles();
                this.closeNewFolder();
            } catch (err) {
                console.error('FluxFiles: Create folder failed', err);
                this.newFolderError = err.message || 'Failed to create folder';
            } finally {
                this.newFolderCreating = false;
            }
        },

        // Rename
        _renameSeq: 0,     // bumped on close: a late answer must not touch another file's dialog
        openRename(item) {
            if (!item) return;
            this.renameTarget = item;
            // Files: split off the extension and lock it (only the base is editable).
            // Folders / extensionless files: the whole name is editable.
            const dotIdx = item.type !== 'dir' ? item.name.lastIndexOf('.') : -1;
            if (dotIdx > 0) {
                this.renameValue = item.name.slice(0, dotIdx);
                this.renameExt = item.name.slice(dotIdx); // includes the dot
            } else {
                this.renameValue = item.name;
                this.renameExt = '';
            }
            this.renameError = '';
            this.showRename = true;
            // Read now: a context-menu button (x-if) is removed by its own click, and $refs
            // is resolved through the calling element.
            const refs = this.$refs;
            this.$nextTick(() => {
                const input = refs.renameInput;
                if (input) {
                    input.focus();
                    input.select(); // base name only — extension is shown locked beside it
                }
            });
        },

        closeRename() {
            this._renameSeq++;
            this.showRename = false;
            this.renameTarget = null;
            this.renameValue = '';
            this.renameExt = '';
            this.renameError = '';
            this.renameSubmitting = false;
        },

        async submitRename() {
            const base = (this.renameValue || '').trim();
            this.renameError = '';

            if (!base) {
                this.renameError = this.t('rename.error_empty');
                return;
            }
            // Re-attach the locked extension; the user only edits the base name.
            const name = base + this.renameExt;
            if (/[<>:"/\\|?*]/.test(base)) {
                this.renameError = this.t('rename.error_chars');
                return;
            }
            if (name === this.renameTarget.name) {
                this.closeRename();
                return;
            }

            const seq = this._renameSeq;
            const oldKey = this.renameTarget.key;
            this.renameSubmitting = true;
            try {
                const result = await this.api('POST', '/api/fm/rename', {
                    disk: this.currentDisk,
                    path: oldKey,
                    name: name
                });
                this.postMessage('FM_EVENT', { event: 'rename:done', key: result.key, oldKey, name: name });
                this.showToast(this.t('rename.success'), 'success');
                if (this.detailFile && this.detailFile.key === oldKey) {
                    this.detailFile = null;
                }
                this.selected = [];
                this.loadFiles();
                if (seq === this._renameSeq) this.closeRename();
            } catch (err) {
                console.error('FluxFiles: Rename failed', err);
                const message = err.message || this.t('error.generic');
                if (seq === this._renameSeq) this.renameError = message;
                else this.showToast(message, 'error', 4000);
            } finally {
                if (seq === this._renameSeq) this.renameSubmitting = false;
            }
        },

        /**
         * Copy a string to the clipboard, with the execCommand fallback.
         * `navigator.clipboard` needs a SECURE CONTEXT, so the fallback is what keeps
         * plain `http://localhost` dev (and any non-TLS self-host) working. Returns
         * true when the text actually made it to the clipboard — the one-shot link
         * reveal relies on that answer to decide whether closing needs a confirm.
         */
        async copyText(str) {
            const text = String(str == null ? '' : str);
            try {
                await navigator.clipboard.writeText(text);
                return true;
            } catch {
                try {
                    const ta = document.createElement('textarea');
                    ta.value = text;
                    document.body.appendChild(ta);
                    ta.select();
                    const ok = document.execCommand('copy');
                    document.body.removeChild(ta);
                    return !!ok;
                } catch {
                    return false;
                }
            }
        },

        // Copy URL
        async copyUrl(file) {
            // Build full URL: use active variant if selected
            const url = this._absUrl(this.getActiveUrl(file) || '') || '';
            if (await this.copyText(url)) {
                this.showToast(this.t('copy.copied'), 'success');
            }
        },

        // Download
        downloadFile(file) {
            const a = document.createElement('a');
            a.href = this._absUrl(file.url) || '#';
            a.download = file.name;
            a.target = '_blank';
            a.rel = 'noopener noreferrer';
            document.body.appendChild(a);
            a.click();
            document.body.removeChild(a);
        },

        // Metadata. The debounced save is bound to the file and disk that were typed into, not
        // to whatever is selected when the timer fires. metaForm is still that file's then:
        // every rebuild goes through _showDetail(), which flushes first.
        _metaPending: null,
        watchMeta() {
            const file = this.detailFile;
            if (!file) return;
            clearTimeout(this.metaSaveTimer);
            this._metaPending = { file, disk: this.currentDisk };
            this.metaSaveTimer = setTimeout(() => this.flushMeta(), 800);
        },

        // Send a waiting edit now (also before the form is rebuilt for a selection).
        flushMeta() {
            clearTimeout(this.metaSaveTimer);
            const pending = this._metaPending;
            this._metaPending = null;
            if (pending) this.saveMeta(pending);
        },

        async saveMeta({ file, disk }) {
            const fields = { ...this.metaForm };   // read before any await
            // Local state first, so selecting the file again shows what was typed.
            if (this.currentDisk === disk) {
                file.meta = { ...file.meta, ...fields };
                const idx = this.files.findIndex(f => f.key === file.key);
                if (idx >= 0) this.files[idx].meta = { ...file.meta };
                this.metaRev++;
            }
            this.metaSaving = true;

            try {
                await this.api('PUT', '/api/fm/metadata', { disk, key: file.key, ...fields });
            } catch (err) {
                console.error('FluxFiles: Save metadata failed', err);
                this.showToast(err.message || this.t('error.generic'), 'error', 4000);
            } finally {
                this.metaSaving = false;
            }
        },

        // Open a file in the detail panel: the metadata form and tags must be that file's.
        _showDetail(file) {
            this.flushMeta();
            this.detailFile = file;
            this.selectedVariant = 'original';
            this.activeTab = 'info';
            this.metaForm = {
                title: file.meta?.title || '',
                alt_text: file.meta?.alt_text || '',
                caption: file.meta?.caption || ''
            };
            this.aiTags = file.meta?.tags ? file.meta.tags.split(', ').filter(Boolean) : [];
        },

        hasMetaBadge(file) {
            return file.meta != null;
        },
    };
}
