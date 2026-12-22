// List view helpers: size/date/icon formatting, filter, sort, status text.
// Part of the fluxFilesApp() component; composed in ../main.js (see lib/compose.js).

export function listview(env, FM_COLLATOR) {
    const { _sortMemo, _filterMemo } = env;
    return {
        formatSize(bytes) {
            if (!bytes) return document.documentElement.dir === 'rtl' ? '\u20660 B\u2069' : '0 B';
            const units = ['B', 'KB', 'MB', 'GB'];
            let i = 0;
            let size = bytes;
            while (size >= 1024 && i < units.length - 1) {
                size /= 1024;
                i++;
            }
            const out = size.toFixed(i === 0 ? 0 : 1) + ' ' + units[i];
        // In a right-to-left page the number and unit would swap ("KB 2.3"): isolate them.
        return document.documentElement.dir === 'rtl' ? '\u2066' + out + '\u2069' : out;
        },

        formatDate(ts) {
            if (!ts) return '';
            const d = new Date(ts * 1000);
            return d.toLocaleDateString() + ' ' + d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
        },

        fileIcon(file) {
            if (file.type === 'dir') return 'folder';
            const ext = (file.name || '').split('.').pop()?.toLowerCase();
            const imageExts = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg', 'bmp'];
            const videoExts = ['mp4', 'webm', 'mov', 'avi'];
            const audioExts = ['mp3', 'wav', 'ogg', 'flac'];
            const docExts = ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx'];

            if (imageExts.includes(ext)) return 'image';
            if (videoExts.includes(ext)) return 'video';
            if (audioExts.includes(ext)) return 'audio';
            if (docExts.includes(ext)) return 'document';
            return 'file';
        },

        /** @param {unknown} v */
        _searchableMetaField(v) {
            if (v == null || v === '') return '';
            return typeof v === 'string' ? v : String(v);
        },

        // Does a file match the current type filter?
        _matchTypeFilter(file) {
            if (!this.typeFilter || this.typeFilter === 'all') return true;
            const kind = this.fileIcon(file); // 'image' | 'video' | 'audio' | 'document' | 'file'
            if (this.typeFilter === 'other') return kind === 'file';
            return kind === this.typeFilter;
        },

        // Sort files by sortBy / sortDir. Sort keys are computed once per item (not per
        // comparison) and names go through the shared collator. Ordering is identical to
        // the old per-pair comparator: name -> natural order; others -> key, then name asc.
        _sortFiles(arr) {
            const by = this.sortBy;
            const dir = this.sortDir === 'desc' ? -1 : 1;
            const keyed = arr.map(f => {
                const n = String(f.name || '').toLowerCase();
                let k = n;
                if (by === 'date') {
                    // Modified time, like the server's sort — the two must agree or
                    // pages the server cut would interleave as they load.
                    k = Number(f.modified || f.created || 0);
                } else if (by === 'size') {
                    k = Number(f.size || 0);
                } else if (by === 'type') {
                    k = this.fileIcon(f) || '';
                }
                return { f, n, k };
            });
            if (by === 'date' || by === 'size' || by === 'type') {
                keyed.sort((x, y) => {
                    if (x.k < y.k) return -1 * dir;
                    if (x.k > y.k) return 1 * dir;
                    // Stable tie-break by name
                    return FM_COLLATOR.compare(x.n, y.n);
                });
            } else {
                keyed.sort((x, y) => FM_COLLATOR.compare(x.n, y.n) * dir);
            }
            return keyed.map(o => o.f);
        },

        // Re-sort only when the filtered rows or the sort params changed. The filter
        // pass is cheap and always runs (so search/meta edits are seen); the expensive
        // sort is skipped when the same rows come back in the same order.
        _memoSorted(slot, arr, sorter) {
            // _listRev: an in-place edit of a sort key on a row that stays in `files`
            // (the editor's save changes `size`) bumps it, so the memo can't serve a stale order.
            const sig = this.sortBy + '|' + this.sortDir + '|' + this._listRev;
            const src = slot.src;
            if (slot.out && slot.sig === sig && src.length === arr.length) {
                if (src === arr) return slot.out;   // the filter memo handed back the same array
                let same = true;
                for (let i = 0; i < arr.length; i++) {
                    if (src[i] !== arr[i]) { same = false; break; }
                }
                if (same) return slot.out;
            }
            slot.src = arr;
            slot.sig = sig;
            slot.out = sorter(arr);
            return slot.out;
        },

        get filteredFiles() {
            const q = (this.searchQuery || '').toLowerCase();
            // Every input the filter pass reads. A hit returns the same array, so the
            // 6+ templates reading this getter share one pass (and x-for sees no change),
            // and the sort memo below short-circuits on identity. `metaRev` covers the
            // in-place edits of `file.meta` that the search also matches against.
            const files = this.files;
            const key = [q, this.typeFilter, this.config && this.config.mode,
                this._allowedTypeList().join('\n'), this.metaRev, files.length].join('\u0001');
            const slot = _filterMemo.files;
            let arr;
            if (slot.out && slot.src === files && slot.key === key) {
                arr = slot.out;
            } else {
                arr = files.filter(f => {
                    if (!this._matchTypeFilter(f)) return false;
                    // Picker with allowedTypes: hide what could not be selected anyway.
                    if (!this._typeAllowed(f)) return false;
                    if (!q) return true;
                    const name = (f.name != null && f.name !== '') ? String(f.name) : '';
                    if (name.toLowerCase().includes(q)) return true;
                    if (f.key && String(f.key).toLowerCase().includes(q)) return true;
                    if (f.meta) {
                        const m = f.meta;
                        const fields = [
                            this._searchableMetaField(m.title),
                            this._searchableMetaField(m.alt_text),
                            this._searchableMetaField(m.caption),
                            this._searchableMetaField(m.tags),
                        ];
                        for (const s of fields) {
                            if (s && s.toLowerCase().includes(q)) return true;
                        }
                    }
                    return false;
                });
                slot.src = files;
                slot.key = key;
                slot.out = arr;
            }
            // Server-ordered pages are already in order; re-sorting them here would
            // move every new page's rows into the middle as it arrives.
            return this._listOrderLocal ? this._memoSorted(_sortMemo.files, arr, a => this._sortFiles(a)) : arr;
        },

        isPreviewable(file, type) {
            if (!file || !file.name || file.type === 'dir') return false;
            // Tenant can disable inline media preview via the media_preview claim.
            if ((type === 'video' || type === 'audio') && !this.mediaPreviewEnabled) return false;
            const ext = file.name.split('.').pop()?.toLowerCase();
            const map = {
                image: ['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg', 'bmp'],
                video: ['mp4', 'webm', 'mov'],
                audio: ['mp3', 'wav', 'ogg', 'flac', 'aac'],
                pdf: ['pdf']
            };
            return (map[type] || []).includes(ext);
        },

        /**
         * Silently re-presign an expiring media URL when a <video>/<audio>
         * element errors mid-playback. S3/R2 GET URLs are presigned and expire
         * (default ~1h), so a long video — or one paused past expiry — would 403
         * and stop. We re-fetch a fresh URL via /presign, swap it in, and restore
         * the playhead + play state so the swap is seamless. Local/static URLs
         * never expire, so we no-op on them; a small retry cap stops looping on a
         * genuinely unplayable file.
         */
        async refreshMediaSrc(file, el) {
            if (!file || !el) return;
            const src = el.currentSrc || el.src || '';
            // Only expiring URLs are worth refreshing: S3-style presigned query
            // params, or a gated-local/SFTP /api/fm/stream?token= link (also
            // short-lived — see StreamToken).
            if (!/[?&](X-Amz-|Signature=)/.test(src) && !/\/api\/fm\/stream\?.*\btoken=/.test(src)) return;
            if (el._ffRefreshing) return;
            el._ffRefreshTries = (el._ffRefreshTries || 0) + 1;
            if (el._ffRefreshTries > 2) return;   // likely unplayable — stop retrying
            el._ffRefreshing = true;

            const at = el.currentTime || 0;
            const wasPlaying = !el.paused && !el.ended;
            try {
                const data = await this.api('POST', '/api/fm/presign', {
                    disk: this.currentDisk,
                    path: file.key,
                    method: 'GET',
                    ttl: this.previewUrlTtl,
                });
                if (!data || !data.url) return;

                // Restore the playhead once the fresh source has loaded.
                const restore = () => {
                    el.removeEventListener('loadedmetadata', restore);
                    try { if (at > 0) el.currentTime = at; } catch (e) { /* seek may be denied */ }
                    if (wasPlaying) { el.play().catch(() => {}); }
                };
                el.addEventListener('loadedmetadata', restore);

                // Update the model; Alpine re-binds :src on the same element in place.
                const fresh = this._absUrl(data.url);
                if (!fresh) return;
                if (file === this.detailFile) { this.detailFile.url = fresh; }
                else { file.url = fresh; }
            } catch (e) {
                // Silent: leave the native error UI; the user can re-open the file.
            } finally {
                el._ffRefreshing = false;
            }
        },

        get filteredFolders() {
            // Folders are always listed regardless of type filter; we only apply search filter + sort.
            const q = (this.searchQuery || '').toLowerCase();
            const folders = this.folders;
            const key = q + '\u0001' + folders.length;
            const slot = _filterMemo.folders;
            let arr;
            if (slot.out && slot.src === folders && slot.key === key) {
                arr = slot.out;
            } else {
                arr = q ? folders.filter(f => {
                    const name = (f.name != null && f.name !== '') ? String(f.name) : '';
                    if (name.toLowerCase().includes(q)) return true;
                    if (f.key && String(f.key).toLowerCase().includes(q)) return true;
                    return false;
                }) : folders.slice();
                slot.src = folders;
                slot.key = key;
                slot.out = arr;
            }
            if (!this._listOrderLocal) return arr;   // server order (see filteredFiles)
            // For folders, 'size'/'type' sort falls back to name (folders have no size/type).
            return this._memoSorted(_sortMemo.folders, arr, a => this._sortFolders(a));
        },

        _sortFolders(arr) {
            const byDate = this.sortBy === 'date';
            const dir = this.sortDir === 'desc' ? -1 : 1;
            const keyed = arr.map(f => ({
                f,
                n: String(f.name || '').toLowerCase(),
                t: byDate ? Number(f.modified || f.created || 0) : 0,
            }));
            keyed.sort((x, y) => {
                if (byDate && x.t !== y.t) return (x.t < y.t ? -1 : 1) * dir;
                return FM_COLLATOR.compare(x.n, y.n) * dir;
            });
            return keyed.map(o => o.f);
        },

        // Basename of a search row (file or folder) for name sorting.
        _searchName(row) {
            const raw = row.name || row.file_key || row.dir_key || row.key || '';
            return String(raw).split('/').pop().toLowerCase();
        },

        // Search results respect the active sort. File rows carry size/modified from
        // the index (core >= 0.2.9); rows from an older index without them fall back
        // to name. Folder search rows have no size/date, so they sort by name.
        get sortedSearchResults() {
            const rows = Array.isArray(this.searchResults) ? this.searchResults.slice() : [];
            const dir = this.sortDir === 'desc' ? -1 : 1;
            const by = this.sortBy;
            return rows.sort((a, b) => {
                if (by === 'date' || by === 'size') {
                    const val = (r) => by === 'date' ? Number(r.created || r.modified || 0) : Number(r.size || 0);
                    const av = val(a), bv = val(b);
                    if (av < bv) return -1 * dir;
                    if (av > bv) return 1 * dir;
                    return FM_COLLATOR.compare(this._searchName(a), this._searchName(b));
                }
                return FM_COLLATOR.compare(this._searchName(a), this._searchName(b)) * dir;
            });
        },

        get sortedSearchFolders() {
            const rows = Array.isArray(this.searchFolderResults) ? this.searchFolderResults.slice() : [];
            const dir = this.sortDir === 'desc' ? -1 : 1;
            return rows.sort((a, b) =>
                FM_COLLATOR.compare(this._searchName(a), this._searchName(b)) * dir);
        },

        // Toggle sort: if choosing same key, flip direction; otherwise set new key with asc.
        setSort(by) {
            const allowed = ['name','date','size','type'];
            if (!allowed.includes(by)) return;
            if (this.sortBy === by) {
                this.sortDir = this.sortDir === 'asc' ? 'desc' : 'asc';
            } else {
                this.sortBy = by;
                // Default to desc for date (newest first), asc for others
                this.sortDir = (by === 'date' || by === 'size') ? 'desc' : 'asc';
            }
            this.sortMenuOpen = false;
            this._applyListView();
        },

        toggleSortDir() {
            this.sortDir = this.sortDir === 'asc' ? 'desc' : 'asc';
            this.sortMenuOpen = false;
            this._applyListView();
        },

        setTypeFilter(v) {
            const allowed = ['all','image','video','audio','document','other'];
            if (!allowed.includes(v)) return;
            if (this.typeFilter === v) {
                this.filterMenuOpen = false;
                return;
            }
            this.typeFilter = v;
            this.filterMenuOpen = false;
            this._applyListView();
        },

        // Human-readable label for the currently active sort (for the button)
        get sortLabel() {
            const map = {
                name: this.t('sort.name') || 'Name',
                date: this.t('sort.date') || 'Date',
                size: this.t('sort.size') || 'Size',
                type: this.t('sort.type') || 'Type'
            };
            return map[this.sortBy] || map.name;
        },

        get typeFilterLabel() {
            const map = {
                all: this.t('filter.all') || 'All',
                image: this.t('filter.image') || 'Images',
                video: this.t('filter.video') || 'Videos',
                audio: this.t('filter.audio') || 'Audio',
                document: this.t('filter.document') || 'Documents',
                other: this.t('filter.other') || 'Other'
            };
            return map[this.typeFilter] || map.all;
        },

        // Thumbnail CSS class (color-coded by file type)
        thumbClass(file) {
            const kind = this.fileIcon(file);
            const map = {
                image: 'thumb-img',
                video: 'thumb-vid',
                audio: 'thumb-audio',
                document: 'thumb-doc',
                folder: 'thumb-folder',
                file: 'thumb-file'
            };
            return map[kind] || 'thumb-file';
        },

        // Status bar text
        get statusText() {
            const fc = this.filteredFolders.length;
            const fi = this.filteredFiles.length;
            const total = fc + fi;
            const parts = [this.tp('statusbar.items_one', 'statusbar.items_other', total)];
            if (fc > 0) parts.push(this.tp('statusbar.folders_one', 'statusbar.folders_other', fc));
            if (fi > 0) parts.push(this.tp('statusbar.files_one', 'statusbar.files_other', fi));
            return parts.join(' · ');
        },
    };
}
