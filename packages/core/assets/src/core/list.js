// File listing: load, pagination, render cap, search, navigation.
// Part of the fluxFilesApp() component; composed in ../main.js (see lib/compose.js).

export function list(env) {
    return {
        // Load files (first page)
        // Query string for /api/fm/list: folder, page size, and the active sort and
        // type filter — the server applies them to the WHOLE folder before paging,
        // so "newest first" or "images only" is right beyond the loaded pages.
        _currentListView() {
            return {
                sort: this.sortBy || 'name',
                order: this.sortDir === 'desc' ? 'desc' : 'asc',
                type: this.typeFilter || 'all',
            };
        },

        _listQuery(view) {
            return '/api/fm/list?disk=' + encodeURIComponent(this.currentDisk) +
                '&path=' + encodeURIComponent(this.currentPath) +
                '&limit=' + encodeURIComponent(this.listLimit) +
                '&sort=' + encodeURIComponent(view.sort) +
                '&order=' + encodeURIComponent(view.order) +
                '&type=' + encodeURIComponent(view.type) +
                // Send img_widths, not a per-width srcset that repeats the token (builds it in _srcsetOf).
                '&compact_srcset=1';
        },

        // Make the rows match the toolbar's sort/filter. Called on every change, when
        // a search is cleared, and after each load (the toolbar may have changed while
        // it was in flight — that load used the old view). Re-orders in place when
        // the loaded rows are the whole folder for what's asked; otherwise asks the
        // server again, keeping the grid and the selection on screen.
        _applyListView() {
            if (this.searchResults !== null || this.loading || this.listRefreshing) return;
            const loaded = this._listView;
            if (!loaded) return;
            const want = this._currentListView();
            if (want.sort === loaded.sort && want.order === loaded.order && want.type === loaded.type) return;
            if (this._listComplete && (loaded.type === 'all' || want.type === loaded.type)) {
                this._listOrderLocal = true;   // we hold every row it needs
                return;
            }
            this.loadFiles({ keepView: true });
        },

        async loadFiles(opts = {}) {
            const keepView = !!opts.keepView;
            const gen = ++this._listGen;
            const view = this._currentListView();
            if (keepView) {
                this.listRefreshing = true;
            } else {
                this.loading = true;
            }
            this.loadError = null;
            this.loadMoreError = null;
            this.loadingMore = false;
            // Whatever was loaded no longer describes what this request returns: no
            // in-place re-sort, and no next page off the old cursor, until it lands.
            this._listComplete = false;
            this.listCursor = null;
            if (!keepView) {
                this.listTotal = 0;
                this._resetRenderCaps();
            }
            try {
                const res = await this.api('GET', this._listQuery(view));
                // The user moved on to another folder while this one loaded.
                if (gen !== this._listGen) return;

                // Paginated mode returns {items, next_cursor, total}; legacy mode returns a flat array.
                const items = (Array.isArray(res) ? res : (res?.items || [])).map(i => this._cleanItem(i));
                this.listCursor = Array.isArray(res) ? null : (res?.next_cursor ?? null);
                this.listTotal = Array.isArray(res) ? items.length : (res?.total ?? items.length);
                this.diskDriver = Array.isArray(res) ? '' : (res?.disk_driver ?? '');

                this._listView = view;
                this._listComplete = !this.listCursor;
                this._listOrderLocal = !this.listCursor;   // one page: sort it here, as before
                this.folders = items.filter(i => i.type === 'dir');
                this.files = items.filter(i => i.type === 'file');
                if (keepView) {
                    // Same folder, new order: keep the selection and the open file —
                    // even when they're further down than this first page — unless
                    // the new type filter hides them.
                    const byKey = new Map(items.map(i => [i.key, i]));
                    const keep = (it) => byKey.get(it.key) || (it.type === 'dir' || this._matchTypeFilter(it) ? it : null);
                    this.selected = this.selected.map(keep).filter(Boolean);
                    this.detailFile = this.detailFile ? keep(this.detailFile) : null;
                } else {
                    this.selected = [];
                    this.detailFile = null;
                }

                // Seed the tree cache with the current dir's children (free — we
                // just fetched them) and auto-expand the trail down to here.
                this.dirChildren[this.currentPath] = this.folders.map(d => ({ key: d.key, name: d.name }));
                this.syncTreeToPath();

                // If the target file from a global search isn't on the first page, keep loading until we find it or pages run out.
                if (this._pendingSelectKey) {
                    await this._resolvePendingSelection();
                }
                this.$nextTick(() => this._maybeAutoLoad());
            } catch (err) {
                if (gen !== this._listGen) return;
                console.error('FluxFiles: Failed to load files', err);
                if (keepView) {
                    // A failed re-sort keeps what's on screen (in its old order).
                    this.showToast(err.message || this.t('error.load_failed'), 'error', 4000);
                    return;
                }
                // Persistent inline error (+ retry) so a failed load isn't mistaken
                // for an empty folder once the transient toast fades.
                this.loadError = err.message || this.t('error.load_failed');
                this.folders = [];
                this.files = [];
                this.showToast(this.loadError, 'error', 4000);
            } finally {
                if (gen === this._listGen) {
                    this.loading = false;
                    this.listRefreshing = false;
                    // The toolbar may have changed while this was in flight.
                    if (!this.loadError) this.$nextTick(() => this._applyListView());
                }
            }
        },

        // User-initiated retry after a load error (the Retry button). A manual
        // retry is a fresh start: clear the auto-refresh loop guard so a
        // previously-exhausted budget doesn't make Retry a no-op, drop the
        // expired screen, then reload — which re-asks the host for a token on 401.
        retryLoad() {
            this._refreshAttempts = 0;
            this._refreshPromise = null;
            this.loadError = null;
            if (this.authState === 'expired') {
                this.authRequired = false;
                this.authState = 'ok';
            }
            this.loadFiles();
            this.loadQuota();
        },

        // Load the next page and append to existing folders/files. Resolves true when
        // a page was appended (false: nothing to load, busy, stale or failed).
        async loadMoreFiles() {
            // No cursor while a (re)load is in flight — loadFiles() clears it — so a
            // page can't be asked for off a cursor from the previous order.
            if (!this.listCursor || this.loadingMore || !this._listView) return false;
            const gen = this._listGen;
            this.loadingMore = true;
            this.loadMoreError = null;
            try {
                // The view the cursor came from — not the toolbar's, which may differ.
                const res = await this.api('GET', this._listQuery(this._listView) + '&cursor=' + encodeURIComponent(this.listCursor));
                if (gen !== this._listGen) return false;

                const items = (Array.isArray(res) ? res : (res?.items || [])).map(i => this._cleanItem(i));
                this.listCursor = Array.isArray(res) ? null : (res?.next_cursor ?? null);
                if (!this.listCursor) this._listComplete = true;

                // Dedupe by key in case of overlap.
                const existing = new Set([...this.folders, ...this.files].map(i => i.key));
                for (const it of items) {
                    if (existing.has(it.key)) continue;
                    if (it.type === 'dir') this.folders.push(it);
                    else this.files.push(it);
                }
                // A tall screen may still show the sentinel: keep filling it.
                this.$nextTick(() => this._maybeAutoLoad());
                return true;
            } catch (err) {
                if (gen !== this._listGen) return false;
                if (err && err.code === 'cursor_stale') {
                    // The row the cursor points at is gone (deleted/renamed meanwhile):
                    // its place in a sorted folder can't be recovered — start over,
                    // keeping the grid.
                    this.loadingMore = false;
                    this.loadFiles({ keepView: true });
                    return false;
                }
                console.error('FluxFiles: Failed to load more files', err);
                this.loadMoreError = err.message || this.t('pagination.load_failed');
                return false;
            } finally {
                if (gen === this._listGen) this.loadingMore = false;
            }
        },

        retryLoadMore() {
            this.loadMoreError = null;
            this.loadMoreFiles();
        },

        // Infinite scroll: watch a sentinel under the grid, inside the scrolling
        // .ff-content, and fetch the next page a screen before it comes into view.
        get visibleFiles() {
            const all = this.filteredFiles;
            return (!this.autoLoadSupported || all.length <= this.fileRenderCap) ? all : all.slice(0, this.fileRenderCap);
        },

        get visibleFolders() {
            const all = this.filteredFolders;
            return (!this.autoLoadSupported || all.length <= this.folderRenderCap) ? all : all.slice(0, this.folderRenderCap);
        },

        // Back to the first chunk of cards (a new search, filter or sort starts a new list).
        _resetRenderCaps() {
            this.fileRenderCap = this.RENDER_CHUNK;
            this.folderRenderCap = this.RENDER_CHUNK;
        },

        observeRenderSentinel(el) {
            if (!this.autoLoadSupported) return;
            if (this._renderObserver) this._renderObserver.disconnect();
            this._renderObserver = new IntersectionObserver((entries) => {
                if (entries.some(e => e.isIntersecting)) this._growRender(el);
            }, { root: el.closest('.ff-content'), rootMargin: '0px 0px 800px 0px' });
            this._renderObserver.observe(el);
        },

        // Render one more chunk; the observer only fires on a change of visibility, so
        // re-check by hand after the DOM updated (a tall screen can still show the sentinel).
        _growRender(el) {
            const moreFiles = this.fileRenderCap < this.filteredFiles.length;
            const moreFolders = this.folderRenderCap < this.filteredFolders.length;
            if (!moreFiles && !moreFolders) return;
            if (moreFiles) this.fileRenderCap += this.RENDER_CHUNK;
            if (moreFolders) this.folderRenderCap += this.RENDER_CHUNK;
            this.$nextTick(() => {
                const root = el.closest('.ff-content');
                if (root && el.isConnected && el.offsetParent !== null
                    && el.getBoundingClientRect().top - root.getBoundingClientRect().bottom < 800) {
                    this._growRender(el);
                }
            });
        },

        observeListSentinel(el) {
            this._listSentinel = el;
            if (!this.autoLoadSupported) return;
            if (this._listObserver) this._listObserver.disconnect();
            this._listObserver = new IntersectionObserver((entries) => {
                if (entries.some(e => e.isIntersecting)) this._autoLoadNext();
            }, { root: el.closest('.ff-content'), rootMargin: '0px 0px 600px 0px' });
            this._listObserver.observe(el);
        },

        _autoLoadNext() {
            if (this.loading || this.listRefreshing || this.loadingMore || this.loadMoreError || !this.listCursor) return;
            if (this.searchResults !== null) return;
            this.loadMoreFiles();
        },

        // The observer only fires on a CHANGE of visibility, so after a page lands
        // with the sentinel still in range (big screen, or a filter hiding most of
        // the page) nothing would trigger the next one — check by hand.
        _maybeAutoLoad() {
            const el = this._listSentinel;
            if (!this.autoLoadSupported || !el || !el.isConnected || el.offsetParent === null) return;
            const root = el.closest('.ff-content');
            if (!root) return;
            if (el.getBoundingClientRect().top - root.getBoundingClientRect().bottom < 600) {
                this._autoLoadNext();
            }
        },

        onContentScroll(e) {
            if (this._scrollTicking) return;
            this._scrollTicking = true;
            const el = e.target;
            requestAnimationFrame(() => {
                this._scrollTicking = false;
                this.showBackToTop = el.scrollTop > 900;
            });
        },

        scrollContentTop() {
            const el = document.querySelector('.ff-content');
            if (el) el.scrollTo({ top: 0, behavior: 'smooth' });
        },

        get listProgress() {
            const shown = this.folders.length + this.files.length;
            return this.listTotal > 0 ? Math.min(100, Math.round(shown / this.listTotal * 100)) : 100;
        },

        async _resolvePendingSelection() {
            const key = this._pendingSelectKey;
            if (!key) return;
            let found = this.files.find(f => f && f.key === key);
            // Keep paging until we find it or there are no more pages.
            while (!found && this.listCursor) {
                // A failed page leaves the cursor where it was — stop, don't spin.
                if (!(await this.loadMoreFiles())) break;
                found = this.files.find(f => f && f.key === key);
            }
            this._pendingSelectKey = null;
            if (found) {
                this.selected = [found];
                this.detailFile = found;
            }
        },

        // Global search (across disk via metadata index)
        _scheduleSearch() {
            const q = (this.searchQuery || '').trim();

            // Clear search state when query is empty or too short
            if (q.length < 2) {
                const wasSearching = this.searchResults !== null;
                this.searchResults = null;
                this.searchFolderResults = null;
                this.searchError = '';
                this.searching = false;
                this._searchLastQ = q;
                this._activeSearchId = 0;
                if (this._searchAbort) { this._searchAbort.abort(); this._searchAbort = null; }
                if (this._searchTimer) {
                    clearTimeout(this._searchTimer);
                    this._searchTimer = null;
                }
                // Sort/filter changed while the search results were showing?
                if (wasSearching) this._applyListView();
                return;
            }

            // Debounce
            if (this._searchTimer) clearTimeout(this._searchTimer);
            this._searchTimer = setTimeout(() => {
                this._searchTimer = null;
                this.runSearch(q);
            }, 250);
        },

        async runSearch(q) {
            const query = (q || '').trim();
            if (query.length < 2) return;

            // Avoid duplicate calls for same query
            if (this.searching && this._searchLastQ === query) return;
            this._searchLastQ = query;
            const reqId = ++this._searchSeq;
            this._activeSearchId = reqId;
            this.searching = true;
            this.searchError = '';
            // Cancel the superseded query's file + folder requests.
            if (this._searchAbort) this._searchAbort.abort();
            const ctl = this._searchAbort = (typeof AbortController === 'function' ? new AbortController() : null);
            const signal = ctl ? ctl.signal : undefined;

            try {
                const filesUrl =
                    '/api/fm/search?disk=' + encodeURIComponent(this.currentDisk) +
                    '&q=' + encodeURIComponent(query) +
                    '&limit=' + encodeURIComponent(200);
                const foldersUrl =
                    '/api/fm/search-folders?disk=' + encodeURIComponent(this.currentDisk) +
                    '&q=' + encodeURIComponent(query) +
                    '&limit=' + encodeURIComponent(200);

                const [fileRows, folderRows] = await Promise.all([
                    this.api('GET', filesUrl, undefined, false, signal),
                    this.api('GET', foldersUrl, undefined, false, signal),
                ]);

                // Ignore stale responses when user typed a newer query
                if (this._activeSearchId !== reqId) return;

                // Picker with allowedTypes: search lists only what could be selected.
                this.searchResults = Array.isArray(fileRows)
                    ? fileRows.filter(r => this._typeAllowed({ name: this._searchName(r), mime: r.mime, type: 'file' }))
                    : [];
                this.searchFolderResults = Array.isArray(folderRows) ? folderRows : [];
            } catch (err) {
                if (err && err.name === 'AbortError') return; // superseded
                console.error('FluxFiles: Search failed', err);

                if (this._activeSearchId !== reqId) return;

                this.searchResults = [];
                this.searchFolderResults = [];
                this.searchError = err?.message || 'Search failed';
            } finally {
                if (this._activeSearchId === reqId) {
                    this.searching = false;
                }
            }
        },

        openSearchResult(row) {
            const key = row?.file_key || row?.key;
            if (!key) return;
            const s = String(key);
            const idx = s.lastIndexOf('/');
            const dir = idx >= 0 ? s.slice(0, idx) : '';

            // Exit search view and navigate to folder containing the file
            this.searchQuery = '';
            this.searchResults = null;
            this.searchFolderResults = null;
            this.searchError = '';
            // The server now applies the type filter: one that excludes the hit
            // would page through the whole folder and never find it.
            if (!this._matchTypeFilter({ name: s.split('/').pop(), type: 'file' })) {
                this.typeFilter = 'all';
            }
            this._pendingSelectKey = s;
            this.navigate(dir);
        },

        openSearchFolder(row) {
            const key = row?.dir_key || row?.key;
            if (!key) return;
            const s = String(key);
            this.searchQuery = '';
            this.searchResults = null;
            this.searchFolderResults = null;
            this.searchError = '';
            this.navigate(s);
        },

        // Navigation
        navigate(path) {
            this.currentPath = path;
            this._updateUrlPath();
            this.loadFiles();
            this.sidebarOpen = false;
        },

        _updateUrlPath() {
            if (window.parent !== window) return;
            const url = new URL(window.location.href);
            if (this.currentPath) {
                url.searchParams.set('path', this.currentPath);
            } else {
                url.searchParams.delete('path');
            }
            window.history.replaceState({}, '', url.toString());
        },
    };
}
