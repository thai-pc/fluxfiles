// SOURCE of assets/fm.js and assets/fm.min.js. The page serves the generated,
// committed IIFE bundles, NOT this file. After editing run
// `bash scripts/build-ui.sh` and commit the result (CI's "UI assets are fresh" job
// fails otherwise). FLUXFILES_DEBUG=1 serves the readable (unminified) fm.js.

// Base URL of the assets/ directory this very file was served from. The lazy
// loader below (CodeMirror) fetch vendored copies relative to it rather
// than hardcoding '../assets/vendor': under the Laravel and WordPress proxies
// fm.js is served from an absolute route, where a '../' relative to the *page*
// resolves somewhere else entirely. `document.currentScript` is evaluated while
// this file is being parsed, so it is still the <script> tag that loaded us.
const FM_ASSETS_BASE = (function () {
    try {
        const src = document.currentScript && document.currentScript.src;
        if (src) {
            // Strip the filename and any ?v= cache-buster.
            return new URL('.', src.split('?')[0]).href.replace(/\/$/, '');
        }
    } catch (e) { /* fall through */ }
    return '../assets';
})();

// CodeMirror instances, keyed by the raw Alpine component (see _cmGet()).
const _cmStore = new WeakMap();

// Content hashes of the lazily loaded vendor trees (assets/vendor/<name>/). They are
// the ?v= of those files, so a vendor-only update changes the URL even when this
// file is unchanged (the long-lived `immutable` cache can't pin an old
// CodeMirror). Rewritten by scripts/build-ui.sh; tests/unit/test-vendor-ver.php
// fails when they no longer match the files.
const FM_VENDOR_VER = { codemirror: 'c85a77bda6' }; // vendor-ver

// One collator for every name sort. `a.localeCompare(b, undefined, {numeric:true})`
// builds a fresh collator per call, which made a 2,000-row sort ~15x slower.
// Locale `undefined` = the browser default, exactly what localeCompare used.
const FM_COLLATOR = new Intl.Collator(undefined, { numeric: true });

// Decoded JWT payload, memoised per token string. Read by tokenAllows() and every
// *Gate getter during renders (26 call sites); kept outside the Alpine component so
// filling it never writes reactive state while a template is evaluating.
const _tokenPayloadCache = { token: null, payload: {} };

function fluxFilesApp() {
    // Memo slots for the sorted list getters (kept out of the reactive state on
    // purpose: writing them from a getter would re-trigger the effects reading it).
    const _sortMemo = { files: { src: null, sig: '', out: null }, folders: { src: null, sig: '', out: null } };
    // Set of selected keys behind isSelected(), rebuilt when `selected` changes
    // identity or length (every mutation site replaces it or push/splices it).
    const _selMemo = { arr: null, len: -1, keys: null };
    const LOCALE = window.__FM_LOCALE__ || { locale: 'en', dir: 'ltr', messages: {} };

    return {
        // i18n
        locale: LOCALE.locale,
        direction: LOCALE.dir,
        _messages: LOCALE.messages,
        _i18nForceReady: false, // safety net: reveal UI even if messages never load

        // State
        currentDisk: 'local',
        currentPath: '',
        files: [],
        folders: [],
        selected: [],
        view: 'grid',
        loading: false,
        loadError: null,            // string|null — set when loadFiles() fails (persistent, vs the transient toast)
        // Sidebar folder tree (lazy expand/collapse)
        expandedDirs: {},           // { dirKey: true } — which nodes are open
        dirChildren: {},            // { dirKey: [{key,name}] } — cached child folders ('' = root)
        treeLoading: {},            // { dirKey: true } — children being fetched
        // Drag-to-move
        dragItem: null,             // the file/folder being dragged (internal move)
        dropTarget: null,           // dir key currently hovered as a drop target
        token: '',
        endpoint: '',
        config: {},
        searchQuery: '',
        // Sort + filter state (persisted per-session)
        // Default to newest-first by date: with many folders/files it's easier to
        // scan recent items than to hunt alphabetically. Overridable + remembered.
        sortBy: 'date',     // 'name' | 'date' | 'size' | 'type'
        sortDir: 'desc',    // 'asc' | 'desc'
        _listRev: 0,        // bumped when a listed row's sort key changes in place (see _memoSorted)
        typeFilter: 'all',  // 'all' | 'image' | 'video' | 'audio' | 'document' | 'other'
        sortMenuOpen: false,
        filterMenuOpen: false,
        searchResults: null, // null | array (files)
        searchFolderResults: null, // null | array (folders)
        searching: false,
        searchError: '',
        _searchTimer: null,
        _searchLastQ: '',
        _searchSeq: 0,
        _searchAbort: null,
        _activeSearchId: 0,
        _pendingSelectKey: null,
        // Pagination state for /api/fm/list. Pages are small so the first screen
        // renders fast; the rest streams in as the user scrolls (infinite scroll).
        listLimit: 200,
        listCursor: null,    // null = no more pages or not paginated
        listTotal: 0,
        loadingMore: false,
        loadMoreError: null, // a failed page pauses auto-loading until Retry
        _listGen: 0,         // bumped per folder load; a stale page is dropped
        _listObserver: null,
        _listSentinel: null,
        autoLoadSupported: typeof IntersectionObserver !== 'undefined',
        // Incremental grid render: only the first `fileRenderCap` file cards are in the
        // DOM (2,000 files was ~52k nodes); a sentinel under the grid raises it by
        // RENDER_CHUNK while it is scrolled into view. Data-level features (select all,
        // shift-range, counts, drag of the selection) work on filteredFiles, not the DOM.
        RENDER_CHUNK: 300,
        fileRenderCap: 300,
        _renderObserver: null,
        showBackToTop: false,
        _scrollTicking: false,
        // The sort/order/type the loaded rows were fetched with. Every later page
        // must be asked for with the SAME view — a cursor only means something in
        // the order it came from (resuming it under another sort skips files).
        _listView: null,
        // Every row of the folder for _listView.type is loaded (no next page).
        _listComplete: false,
        // Render in the browser's own order? True when the whole folder arrived in
        // one page, or after a re-sort done locally; false while rows are pages the
        // server ordered — re-sorting those would make each new page jump in.
        _listOrderLocal: true,
        listRefreshing: false, // re-sorting on the server: dim the grid, keep it
        detailFile: null,
        selectedVariant: 'original',
        activeTab: 'info',
        showConfirm: false,
        confirmAction: null,
        confirmMessage: '',

        // Cross-disk state
        showCrossDisk: false,
        crossDiskMode: 'copy', // 'copy' or 'move'
        crossDiskTarget: '',
        crossDiskPath: '',

        // Bulk operation state
        bulkBusy: false,
        bulkProgress: 0,
        bulkTotal: 0,
        bulkDone: 0,
        bulkAction: '',
        showBulkMove: false,
        bulkMoveTarget: '',

        // New folder modal
        showNewFolder: false,
        newFolderName: '',
        newFolderError: '',
        newFolderCreating: false,

        // Rename modal
        showRename: false,
        renameTarget: null,
        renameValue: '',     // editable base name (extension stripped for files)
        renameExt: '',       // locked extension suffix incl. dot (e.g. ".png"); '' for folders/extensionless
        renameError: '',
        renameSubmitting: false,

        // Activity log (audit) panel
        showActivity: false,
        activityEntries: [],
        activityLoading: false,
        activityError: '',
        activityFilter: { action: '', path: '', from: '', to: '' },
        auditExportBusy: false,

        // Compliance Readiness Scorecard (docs/design/COMPLIANCE-SCORECARD-DESIGN.md) —
        // free/core, read-only, gated by the same `audit` perm as the Activity log.
        showComplianceScorecard: false,
        complianceData: null,
        complianceLoading: false,
        complianceError: '',

        // Bucket Doctor panel
        showDoctor: false,
        doctorReport: null,
        doctorLoading: false,
        doctorError: '',
        aiTestResult: null,
        aiTesting: false,

        // Trash panel
        showTrash: false,
        trashEntries: [],
        trashLoading: false,
        trashError: '',

        // Import from URL
        showUrlImport: false,
        urlImportUrl: '',
        urlImportState: 'input', // 'input' | 'importing' | 'success' | 'error'
        urlImportError: '',
        urlImportResult: null,

        // Auth state
        authRequired: false,
        authState: 'ok', // 'ok' | 'missing' | 'expired' | 'refreshing'
        _refreshPromise: null, // coalesces concurrent refresh requests
        _refreshAttempts: 0, // prevents infinite refresh loops

        // Toast state
        toastMessage: '',
        toastType: 'success', // 'success' | 'error' | 'info'
        toastVisible: false,
        _toastTimer: null,

        // Theme: 'light' | 'dark' | 'auto'
        theme: 'auto',
        isDark: false,
        _themeMediaQuery: null,
        _themeMediaHandler: null,

        // Mobile: sidebar drawer + mobile UI state
        sidebarOpen: false,
        mobileSearchOpen: false,
        mobileActionSheet: null, // null or file/folder object for action sheet

        // Detail panel: resizable width (desktop), persisted
        detailPanelWidth: 350,
        _resizeDetail: null, // { startX, startW } when dragging

        // Preview lightbox
        previewFullscreen: false,
        lightboxWarm: '', // key of the image whose lightbox may load before it is opened
        pdfViewer: false,

        // Upload state
        uploadProgress: 0,
        uploading: false,
        uploadCurrentName: '',   // file currently being sent
        uploadCurrentIndex: 0,   // 1-based index within the batch
        uploadTotal: 0,          // total files in the batch
        uploadPhase: 'uploading',
            uploadWait: 0,          // seconds left waiting for the write rate limit // 'uploading' (bytes in flight) | 'processing' (server working)
        dragActive: false,

        // AI tag state
        aiTagging: false,
        aiTags: [],

        // Metadata state
        metaForm: { title: '', alt_text: '', caption: '' },
        metaSaving: false,
        metaSaveTimer: null,
        seoSectionExpanded: true, // accordion: collapse SEO fields to save space

        // Watermark editor state (drag-and-drop, free)
        wmLoaded: 0,
        wm: { type: 'logo', logo: '', text: '', x: 0.7, y: 0.85, scale: 0.25, opacity: 0.6, font_size: 24, color: '#ffffff' },
        wmSaving: false,
        _wmDrag: null, // { resize, ox, oy, startScale, startX }

        // Crop state
        cropActive: false,
        cropSaving: false,
        cropData: { x: 0, y: 0, w: 0, h: 0 },
        cropAspect: null, // null = free, '1:1', '16:9', '4:3'
        _cropDragging: false,
        _cropStart: { x: 0, y: 0 },
        _cropImgRect: null,
        _cropNatW: 0,
        _cropNatH: 0,

        // i18n helpers
        t(key, vars) {
            const parts = key.split('.');
            let val = this._messages;
            for (const p of parts) {
                val = val?.[p];
                if (val === undefined) return key;
            }
            if (typeof val !== 'string') return key;
            if (!vars) return val;
            return val.replace(/\{(\w+)\}/g, (_, k) => vars[k] !== undefined ? vars[k] : '{' + k + '}');
        },

        tp(singularKey, pluralKey, n, vars) {
            const key = n === 1 ? singularKey : pluralKey;
            return this.t(key, { ...vars, count: n });
        },

        // True once translation messages are available, so the UI can stay
        // behind a boot spinner until then instead of painting raw i18n keys
        // (happens when index.html is served without the server-side
        // __FM_LOCALE__ injection). Server-injected pages are ready on frame 1.
        get i18nReady() {
            return this._i18nForceReady || Object.keys(this._messages || {}).length > 0;
        },

        async switchLocale(newLocale) {
            if (newLocale === this.locale && Object.keys(this._messages).length > 1) return;
            try {
                const res = await fetch(this.joinUrl('/api/fm/lang/' + encodeURIComponent(newLocale)));
                if (!res.ok) return;
                const json = await res.json();
                const data = json.data;
                if (data && data.messages) {
                    this._messages = data.messages;
                    this.locale = data.locale;
                    this.direction = data.dir;
                    document.documentElement.dir = data.dir;
                    document.documentElement.lang = data.locale;
                }
            } catch (err) {
                console.error('FluxFiles: switchLocale failed', err);
            }
        },

        // Trusted parent origin (set on first FM_CONFIG message)
        _parentOrigin: null,

        // Init
        init() {
            // Safety net: never trap the UI behind the boot spinner. If messages
            // can't be fetched (offline, route error), reveal anyway after 3s —
            // raw keys are a last resort, an infinite spinner is worse.
            if (!this.i18nReady) {
                setTimeout(() => { this._i18nForceReady = true; }, 3000);
            }

            // Restore detail panel width from localStorage
            try {
                const w = parseInt(localStorage.getItem('fluxfiles_detail_width'), 10);
                if (w >= 280 && w <= 600) this.detailPanelWidth = w;
            } catch (_) {}

            // Restore sort + filter preferences
            try {
                const sb = localStorage.getItem('fluxfiles_sort_by');
                if (sb && ['name','date','size','type'].includes(sb)) this.sortBy = sb;
                const sd = localStorage.getItem('fluxfiles_sort_dir');
                if (sd === 'asc' || sd === 'desc') this.sortDir = sd;
                const tf = localStorage.getItem('fluxfiles_type_filter');
                if (tf && ['all','image','video','audio','document','other'].includes(tf)) this.typeFilter = tf;
            } catch (_) {}

            // Persist whenever they change
            this.$watch('sortBy', (v) => { try { localStorage.setItem('fluxfiles_sort_by', v); } catch (_) {} });
            this.$watch('sortDir', (v) => { try { localStorage.setItem('fluxfiles_sort_dir', v); } catch (_) {} });
            this.$watch('typeFilter', (v) => { try { localStorage.setItem('fluxfiles_type_filter', v); } catch (_) {} });

            // White-label: title + accent follow the token (also on refresh).
            this.applyBranding();
            this.$watch('token', () => this.applyBranding());

            // Close preview lightbox when detail file is cleared
            this.$watch('detailFile', (v) => { if (!v) { this.previewFullscreen = false; this.closePdfViewer(); } });

            // Detail panel resize (desktop)
            this._resizeDetailMove = (e) => {
                if (!this._resizeDetail) return;
                const delta = this._resizeDetail.startX - e.clientX; // drag left = positive = wider
                let w = this._resizeDetail.startW + delta;
                w = Math.max(280, Math.min(600, w));
                this.detailPanelWidth = w;
            };
            this._resizeDetailUp = () => {
                if (!this._resizeDetail) return;
                this._resizeDetail = null;
                document.removeEventListener('mousemove', this._resizeDetailMove);
                document.removeEventListener('mouseup', this._resizeDetailUp);
                document.body.style.cursor = '';
                document.body.style.userSelect = '';
                try { localStorage.setItem('fluxfiles_detail_width', String(this.detailPanelWidth)); } catch (_) {}
            };

            // Global drag-and-drop guard. The dropzone is a small target; without
            // this, a file dropped anywhere else (e.g. a .zip onto the file grid)
            // triggers the browser's default "open the file" behaviour, which
            // navigates away and replaces the whole app with the raw file. Block
            // that everywhere, and treat a drop anywhere in the manager as an
            // upload (the dropzone keeps handling its own drops).
            window.addEventListener('dragover', (e) => { e.preventDefault(); });
            window.addEventListener('drop', (e) => {
                if (e.target && e.target.closest && e.target.closest('.ff-dropzone')) return;
                e.preventDefault();
                const dropped = e.dataTransfer && e.dataTransfer.files;
                if (dropped && dropped.length && this.token) this.uploadFiles(dropped);
            });

            window.addEventListener('message', (e) => {
                // Validate sender identity FIRST: only the real parent window can ever
                // reach this handler, from the very first message (including the initial
                // FM_CONFIG handshake). Without this, any same-page sibling frame/script
                // that merely knows the iframe's DOM id could win the FM_CONFIG race and
                // get _parentOrigin locked to an attacker origin (origin strings alone
                // don't prove the message came from the window we think it did).
                if (e.source !== window.parent) return;
                // Validate origin: trust first FM_CONFIG sender, then lock to that origin
                if (this._parentOrigin && e.origin !== this._parentOrigin) return;

                const msg = e.data;
                if (!msg || msg.source !== 'fluxfiles') return;

                if (msg.type === 'FM_CONFIG') {
                    if (!this._parentOrigin) this._parentOrigin = e.origin;
                    const p = msg.payload;

                    // Idempotency guard: chatty hosts (React/Vue re-renders, double
                    // sends) can post the same FM_CONFIG repeatedly. Only (re)load when
                    // something that affects the listing actually changed — otherwise a
                    // duplicate config would re-fire list + quota + lang every time.
                    const sig = [p.token || '', p.disk || 'local', p.path || '', p.locale || '', p.endpoint || ''].join('|');
                    const changed = sig !== this._lastConfigSig;
                    this._lastConfigSig = sig;

                    this.token = p.token || '';
                    const pick = this._resolveDisks(p.disk || 'local', Array.isArray(p.disks) ? p.disks : null);
                    this.currentDisk = pick.disk;
                    this.endpoint = p.endpoint || '';
                    this.config = Object.assign({}, p, { disks: pick.disks });
                    if (p.path !== undefined) this.currentPath = p.path || '';
                    this.authRequired = false;
                    this._initTheme();

                    if (!changed) return; // same config already applied — no reload

                    // Handle locale from host app
                    // Priority: explicit SDK locale > server-injected locale > default 'en'
                    if (p.locale && p.locale !== 'auto') {
                        // Host app explicitly requested a locale
                        this.switchLocale(p.locale);
                    }
                    // else: keep server-injected locale (FLUXFILES_LOCALE) or default 'en'

                    this.loadFiles();
                    this.loadQuota();
                    this.loadModulesUnavailable();
                }

                // Host proactively pushed a new token (e.g. background refresh,
                // or in response to the expired screen's Retry).
                if (msg.type === 'FM_TOKEN_UPDATED' && msg.payload?.token) {
                    this.token = msg.payload.token;
                    this.authRequired = false;
                    this.authState = 'ok';
                    this._refreshAttempts = 0;
                    // A fresh token arrived while a load was broken → recover the view.
                    if (this.loadError) {
                        this.loadError = null;
                        this.loadFiles();
                        this.loadQuota();
                    }
                }

                // FM_COMMAND acts with the current token (crossMove, aiTag…), so it
                // needs an established parent origin — the FM_CONFIG lock above or a
                // __FM_BOOT__ parentOrigin. A server-injected boot without one never
                // locks, so otherwise any page framing the UI could drive it.
                if (msg.type === 'FM_COMMAND' && this._parentOrigin) {
                    this.handleCommand(msg.payload);
                }
            });

            // Theme: localStorage > config > auto
            this._initTheme();

            // Notify parent we're ready
            // Set document direction
            document.documentElement.dir = this.direction;
            document.documentElement.lang = this.locale;

            this.postMessage('FM_READY', {
                locale: this.locale,
                capabilities: ['list', 'upload', 'delete', 'move', 'copy', 'mkdir', 'presign', 'metadata', 'cross-copy', 'cross-move', 'bulk-ops', 'ai-tag', 'i18n']
            });

            // Server-injected boot (self-hosted single-tenant / public demo): a page may
            // set window.__FM_BOOT__ = { token, endpoint?, disk?, disks?, path?, theme?,
            // locale?, maxUploadMb?, maxFiles? } so the UI boots WITHOUT a ?token= URL
            // (no address-bar leak) and WITHOUT waiting for a postMessage parent. The
            // hardened demo (demo.php) injects a heavily-scoped, short-TTL demo token here.
            if (window.__FM_BOOT__ && window.__FM_BOOT__.token) {
                const boot = window.__FM_BOOT__;
                // A server-injected boot can name the host page it is framed by, so
                // FM_SELECT/FM_EVENT reach it without the FM_CONFIG handshake. Only
                // a real origin is accepted — never '*'.
                if (!this._parentOrigin && typeof boot.parentOrigin === 'string'
                    && /^https?:\/\/[^/]+$/.test(boot.parentOrigin)) {
                    this._parentOrigin = boot.parentOrigin;
                }
                this.endpoint = boot.endpoint || window.location.origin;
                this.token = boot.token;
                if (boot.path) this.currentPath = boot.path;
                const bootPick = this._resolveDisks(boot.disk || '', boot.disks ? boot.disks.split(',') : (boot.disk ? [boot.disk] : null));
                this.currentDisk = bootPick.disk;
                this.config = {
                    disks: bootPick.disks,
                    theme: boot.theme || null,
                    multiple: boot.multiple !== false,
                    maxUploadMb: boot.maxUploadMb || null,
                    maxFiles: boot.maxFiles || null
                };
                this._initTheme();
                (async () => {
                    if (boot.locale) {
                        await this.switchLocale(boot.locale);
                    } else if (!this.i18nReady) {
                        try {
                            const res = await fetch(this.joinUrl('/api/fm/lang'));
                            const sl = res.headers.get('Content-Language') || 'en';
                            if (sl !== 'en' || !this.i18nReady) await this.switchLocale(sl);
                        } catch (_) { /* keep default */ }
                    }
                    this.loadFiles();
                    this.loadQuota();
                    this.loadModulesUnavailable();
                })();
                return;
            }

            // Standalone mode: not in iframe, load locale + files directly
            if (window.parent === window) {
                this.endpoint = window.location.origin;

                // SSO bridge, step 4: /api/fm/sso/callback redirects back here with
                // #boot=<one-time token> in the URL FRAGMENT — fragments are never
                // sent to the server or written to access/Referer logs, unlike a
                // query string. Strip it immediately (same defensive move as the
                // ?token= handling below) so a reload/back-nav/copied link can't
                // replay it, then exchange it for the real JWT over a POST body in
                // initLocale() below. The real JWT itself never touches a URL.
                let ssoBootToken = null;
                if (window.location.hash.indexOf('#boot=') === 0) {
                    ssoBootToken = decodeURIComponent(window.location.hash.slice('#boot='.length));
                    try {
                        const u = new URL(window.location.href);
                        u.hash = '';
                        window.history.replaceState({}, '', u.toString());
                    } catch (e) { /* non-fatal */ }
                }

                const params = new URLSearchParams(window.location.search);
                // Dev-only: the server injects window.__FM_DEV__ when FLUXFILES_DEV_TOKEN_URL (or FLUXFILES_DEBUG) is on.
                // Otherwise a `?token=` is ignored (a full JWT in the query string lands in
                // access/proxy logs) but still stripped, so the normal auth screen shows.
                if (params.get('token')) {
                    if (window.__FM_DEV__ === true) this.token = params.get('token');
                    // Security: don't leave a full-privilege JWT in the address bar /
                    // browser history / copy buffer. It's in memory now; strip it from
                    // the URL immediately so a back-nav or copied link can't leak it.
                    try {
                        const u = new URL(window.location.href);
                        u.searchParams.delete('token');
                        window.history.replaceState({}, '', u.toString());
                    } catch (e) { /* non-fatal */ }
                }
                const urlPick = this._resolveDisks(params.get('disk') || '', params.get('disks') ? params.get('disks').split(',') : null);
                this.currentDisk = urlPick.disk;
                const urlPath = params.get('path');
                if (urlPath !== null && urlPath !== '') this.currentPath = urlPath;
                this.config = {
                    disks: urlPick.disks,
                    theme: params.get('theme') || null,
                    multiple: params.get('multiple') === '1' || params.get('multiple') === 'true',
                    maxUploadMb: params.get('maxUploadMb') ? parseInt(params.get('maxUploadMb'), 10) : null,
                    maxFiles: params.get('maxFiles') ? parseInt(params.get('maxFiles'), 10) : null
                };
                this._initTheme();

                // Locale priority: ?locale= > FLUXFILES_LOCALE on server > default 'en'
                const urlLocale = params.get('locale') || params.get('lang');
                const initLocale = async () => {
                    if (urlLocale) {
                        await this.switchLocale(urlLocale);
                    } else if (!this.i18nReady) {
                        // Only when the page was NOT server-injected: an injected page
                        // already carries the resolved locale + messages, so asking
                        // /api/fm/lang for Content-Language would be a wasted
                        // round-trip serialised in front of loadFiles().
                        try {
                            const res = await fetch(this.joinUrl('/api/fm/lang'));
                            const serverLocale = res.headers.get('Content-Language') || 'en';
                            // Load messages when the server resolved a non-default
                            // locale, OR when this page was served without the
                            // __FM_LOCALE__ injection (messages still empty) —
                            // otherwise English would render raw keys forever.
                            if (serverLocale !== 'en' || !this.i18nReady) {
                                await this.switchLocale(serverLocale);
                            }
                        } catch (_) {
                            // keep default 'en'
                        }
                    }
                    if (ssoBootToken && !this.token) {
                        try {
                            const res = await fetch(this.joinUrl('/api/fm/sso/exchange'), {
                                method: 'POST',
                                headers: { 'Content-Type': 'application/json' },
                                body: JSON.stringify({ token: ssoBootToken }),
                            });
                            const json = await res.json();
                            if (json.error || !json.data || !json.data.token) {
                                const msg = json.error_code ? this.t('error.' + json.error_code) : null;
                                throw new Error((msg && msg !== 'error.' + json.error_code) ? msg : (json.error || 'SSO exchange failed'));
                            }
                            // Held in memory only (this.token), never persisted — same
                            // rule as every other token path in this file.
                            this.token = json.data.token;
                        } catch (e) {
                            this.showToast(e.message || (this.t('error.sso_boot_token_invalid') || 'Your sign-in link has expired. Please sign in again.'), 'error', 4000);
                        }
                    }

                    if (this.token) {
                        this.loadFiles();
                        this.loadQuota();
                        this.loadModulesUnavailable();
                        // Standalone-only (the toolbar badge never renders framed, see
                        // licenseBadgeVisible). This feeds the operator's own licence badge
                        // (grace / expiry warnings), so it runs unless pro_hints is EXPLICITLY
                        // false — unlike proGate()'s upsell, which needs pro_hints: true. An
                        // embedded end-customer's browser never fetches the operator's status.
                        if (window.parent === window && this.tokenAllows('pro_hints', true) !== false) {
                            this.loadLicense();
                        }
                    } else {
                        this.authState = 'missing';
                        this.authRequired = true;
                    }
                };
                initLocale();
            }
        },

        // Toast helper
        showToast(message, type = 'success', duration = 2500) {
            if (this._toastTimer) clearTimeout(this._toastTimer);
            this.toastMessage = message;
            this.toastType = type;
            this.toastVisible = true;
            this._toastTimer = setTimeout(() => { this.toastVisible = false; }, duration);
        },

        // PostMessage helper — serialize payload to avoid "Proxy object could not be cloned"
        //
        // targetOrigin is '*' for exactly one message: FM_READY, the handshake that
        // has to reach a parent whose origin we do not know yet (it is what invites
        // the FM_CONFIG reply that locks _parentOrigin). Its payload is deliberately
        // non-sensitive — version, locale, capability names.
        //
        // Every other message can carry file keys, names, presigned URLs and event
        // detail, so it is dropped rather than broadcast when the origin is still
        // unknown. That case is reachable: the server-injected __FM_BOOT__ branch
        // returns without ever setting _parentOrigin, so a page that framed us
        // without handshaking used to receive every FM_SELECT/FM_EVENT. A boot
        // payload can name its host explicitly via __FM_BOOT__.parentOrigin.
        postMessage(type, payload) {
            if (window.parent && window.parent !== window) {
                const target = this._parentOrigin || (type === 'FM_READY' ? '*' : '');
                if (!target) return;
                let safePayload;
                try {
                    safePayload = JSON.parse(JSON.stringify(payload ?? {}));
                } catch (_) {
                    safePayload = {};
                }
                window.parent.postMessage({
                    source: 'fluxfiles',
                    type: type,
                    v: 1,
                    id: 'ff-' + Math.random().toString(36).substr(2, 9),
                    payload: safePayload
                }, target);
            }
        },

        // Join the configured endpoint with a path that may already carry a `?`-
        // prefixed query string. Plain endpoints like `https://files.example.com`
        // concatenate cleanly, but proxy endpoints such as WordPress's
        // `…/index.php?rest_route=/fluxfiles/v1` already contain a `?`, so we
        // promote any subsequent `?` in `path` to `&` to avoid double-`?` URLs
        // that PHP would parse as one giant rest_route value.
        joinUrl(path) {
            const base = this.endpoint || '';
            if (base.indexOf('?') !== -1) {
                const qIdx = path.indexOf('?');
                if (qIdx !== -1) {
                    return base + path.slice(0, qIdx) + '&' + path.slice(qIdx + 1);
                }
            }
            return base + path;
        },

        // Authenticated fetch shared by api() and apiRaw(): the bearer header, then on a
        // 401 one token refresh (the shared queue) and a single retry.
        async _fetchAuthed(method, path, body, signal = undefined, _isRetry = false) {
            const opts = {
                method: method,
                signal: signal,
                headers: {
                    'Authorization': 'Bearer ' + this.token
                }
            };

            if (body instanceof FormData) {
                opts.body = body;
            } else if (body) {
                opts.headers['Content-Type'] = 'application/json';
                opts.body = JSON.stringify(body);
            }

            const res = await fetch(this.joinUrl(path), opts);

            // 401 — token expired or invalid. Only run the shared
            // refresh/expiry machinery when a token was actually attached:
            // an anonymous pre-login probe (e.g. the license-info fetch on
            // the method-cards screen) legitimately gets a 401 with no
            // session having ever existed, and must not be misread as an
            // existing session expiring (that would wrongly flip authState
            // away from 'missing' into 'refreshing'/'expired').
            if (res.status === 401 && !_isRetry) {
                if (!this.token) {
                    throw new Error('Unauthorized');
                }
                const refreshed = await this._handleTokenExpired();
                if (refreshed) {
                    // Retry the original request with new token
                    return this._fetchAuthed(method, path, body, signal, true);
                }
                // Refresh failed — throw so caller's catch handles it
                throw new Error('Session expired');
            }
            return res;
        },

        // The Error for an API error envelope: the localized message for its code when
        // there is one, with code/params/Retry-After for callers that branch on them.
        _apiError(json, res) {
            // Try i18n error code first, fall back to raw message
            var msg = null;
            if (json.error_code) {
                msg = this.t('error.' + json.error_code, json.error_params || {});
                if (msg === 'error.' + json.error_code) {
                    msg = null; // key not found, fall back
                }
                // ModuleRegistry builds the paid-module refusal code at runtime
                // (`$claim . '_forbidden'`), so there is no literal for the i18n
                // guard to find and a per-module key would have to be re-added for
                // every new module. One generic key + {module} covers all of them.
                if (msg === null && /^allow_[a-z0-9_]+_forbidden$/.test(json.error_code)) {
                    var generic = this.t('error.module_forbidden', json.error_params || {});
                    if (generic !== 'error.module_forbidden') {
                        msg = generic;
                    }
                }
            }
            const err = new Error(msg || json.error);
            err.code = json.error_code || null;       // let callers branch on the code
            err.params = json.error_params || null;
            err.retryAfter = parseInt(res.headers.get('Retry-After') || '0', 10);
            return err;
        },

        // A response that is not our JSON envelope (a proxy's HTML 413/502/504 page):
        // a readable message with the HTTP status, never the parser's "Unexpected token".
        _badResponseError(res) {
            const msg = this.t('error.bad_response', { status: res.status });
            const err = new Error(msg === 'error.bad_response' ? ('Unexpected server response (HTTP ' + res.status + ')') : msg);
            err.code = 'bad_response';
            err.status = res.status;
            return err;
        },

        // API helper — with 401 detection, token refresh queue, and retry
        async api(method, path, body, _isRetry = false, signal = undefined) {
            const res = await this._fetchAuthed(method, path, body, signal, _isRetry);

            let json;
            try {
                json = await res.json();
            } catch (_) {
                throw this._badResponseError(res);
            }

            if (json && json.error) {
                throw this._apiError(json, res);
            }

            // Reset refresh attempts on any successful request
            this._refreshAttempts = 0;
            // Any successful write may change usage: refresh the storage meter once the
            // burst settles (bulk actions fire many writes; one /quota call covers them).
            if (method !== 'GET' && path.indexOf('/api/fm/') === 0) this.scheduleQuotaRefresh();
            return json ? json.data : null;
        },

        // Like api() for routes that answer with a body to download (zip, audit
        // export): the same token refresh and error messages, but the Response is
        // returned as is on success.
        async apiRaw(method, path, body) {
            const res = await this._fetchAuthed(method, path, body);
            if (!res.ok) {
                let json = null;
                try { json = await res.json(); } catch (_) { /* not our envelope */ }
                throw json && json.error ? this._apiError(json, res) : this._badResponseError(res);
            }
            this._refreshAttempts = 0;
            return res;
        },

        scheduleQuotaRefresh() {
            if (!this.quotaInfo) return;    // meter never loaded (or unsupported): nothing to update
            clearTimeout(this._quotaRefreshTimer);
            this._quotaRefreshTimer = setTimeout(() => this.loadQuota(), 400);
        },

        /**
         * Handle token expiration:
         * 1. Notify host app via FM_TOKEN_REFRESH
         * 2. Wait for FM_TOKEN_UPDATED with new token (or timeout)
         * 3. If host doesn't respond, show auth expired screen
         *
         * Multiple concurrent 401s coalesce into ONE refresh request.
         * Returns true if token was refreshed, false if not.
         */
        async _handleTokenExpired() {
            // Coalesce FIRST: concurrent 401s (list + quota + variants…) share ONE
            // refresh cycle. They must wait on the in-flight refresh rather than
            // each spending the attempt budget — otherwise a few parallel requests
            // exhaust it instantly and the manual Retry can never refresh.
            if (this._refreshPromise) {
                return this._refreshPromise;
            }

            // Prevent infinite AUTO-refresh loops (counted per cycle, not per request).
            this._refreshAttempts++;
            if (this._refreshAttempts > 2) {
                this._showAuthExpired();
                return false;
            }

            this.authState = 'refreshing';

            this._refreshPromise = new Promise((resolve) => {
                // Ask host app for a new token
                this.postMessage('FM_TOKEN_REFRESH', {
                    reason: 'expired',
                    disk: this.currentDisk,
                    path: this.currentPath
                });

                // Listen for response (with timeout)
                const timeout = setTimeout(() => {
                    cleanup();
                    this._showAuthExpired();
                    resolve(false);
                }, 10000); // 10s timeout

                const handler = (e) => {
                    // Same identity gate as the main listener: only the real parent
                    // window may deliver FM_TOKEN_UPDATED/FM_TOKEN_FAILED here.
                    if (e.source !== window.parent) return;
                    if (this._parentOrigin && e.origin !== this._parentOrigin) return;
                    const msg = e.data;
                    if (!msg || msg.source !== 'fluxfiles') return;

                    if (msg.type === 'FM_TOKEN_UPDATED' && msg.payload?.token) {
                        cleanup();
                        this.token = msg.payload.token;
                        this.authRequired = false;
                        this.authState = 'ok';
                        this.postMessage('FM_EVENT', { event: 'auth:refreshed' });
                        resolve(true);
                    }

                    if (msg.type === 'FM_TOKEN_FAILED') {
                        cleanup();
                        this._showAuthExpired();
                        resolve(false);
                    }
                };

                const cleanup = () => {
                    clearTimeout(timeout);
                    window.removeEventListener('message', handler);
                    this._refreshPromise = null;
                };

                window.addEventListener('message', handler);
            });

            return this._refreshPromise;
        },

        _showAuthExpired() {
            this.authState = 'expired';
            this.authRequired = true;
            this._refreshPromise = null;
            this.postMessage('FM_EVENT', { event: 'auth:expired' });
        },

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
                this.fileRenderCap = this.RENDER_CHUNK;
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
            if (this.fileRenderCap >= this.filteredFiles.length) return;
            this.fileRenderCap += this.RENDER_CHUNK;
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

        // ── Sidebar folder tree (lazy expand/collapse) ──────────────────────
        // Fetch a directory's child folders once and cache them ('' = root).
        async loadDirChildren(key) {
            if (this.dirChildren[key] !== undefined || this.treeLoading[key]) return;
            this.treeLoading[key] = true;
            try {
                const res = await this.api('GET',
                    '/api/fm/list?disk=' + encodeURIComponent(this.currentDisk) +
                    '&path=' + encodeURIComponent(key) +
                    '&limit=' + encodeURIComponent(this.listLimit) + '&dirs_only=1');
                const items = Array.isArray(res) ? res : (res?.items || []);
                this.dirChildren[key] = items
                    .filter(i => i.type === 'dir')
                    .map(d => ({ key: d.key, name: d.name }));
            } catch (e) {
                this.dirChildren[key] = []; // best-effort: one bad node shouldn't break the tree
            } finally {
                delete this.treeLoading[key];
            }
        },

        async toggleDir(key) {
            if (this.expandedDirs[key]) {
                delete this.expandedDirs[key];
            } else {
                this.expandedDirs[key] = true;
                await this.loadDirChildren(key);
            }
        },

        // Auto-expand the trail down to the current folder so the tree always
        // shows where you are (the breadcrumb's vertical twin) while still
        // letting you open sibling branches.
        async syncTreeToPath() {
            await this.loadDirChildren('');
            const parts = this.currentPath.split('/').filter(Boolean);
            let cum = '';
            for (const p of parts) {
                cum = cum ? cum + '/' + p : p;
                this.expandedDirs[cum] = true;
                await this.loadDirChildren(cum);
            }
        },

        // Flatten the expanded tree into renderable rows (Alpine has no recursion).
        get flatTree() {
            const rows = [];
            const walk = (key, depth) => {
                for (const child of (this.dirChildren[key] || [])) {
                    const loaded = this.dirChildren[child.key];
                    rows.push({
                        key: child.key,
                        name: child.name,
                        depth,
                        expanded: !!this.expandedDirs[child.key],
                        loading: !!this.treeLoading[child.key],
                        // Unknown until loaded → show the chevron optimistically.
                        hasChildren: loaded === undefined ? true : loaded.length > 0,
                    });
                    if (this.expandedDirs[child.key]) walk(child.key, depth + 1);
                }
            };
            walk('', 0);
            return rows;
        },

        // ── Drag a file/folder onto a folder (sidebar or grid) to move it ────
        onItemDragStart(item, ev) {
            this.dragItem = item;
            try {
                ev.dataTransfer.effectAllowed = 'move';
                ev.dataTransfer.setData('application/x-fluxfiles', item.key);
            } catch (e) { /* some browsers restrict setData */ }
        },
        onItemDragEnd() { this.dragItem = null; this.dropTarget = null; },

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

            this.startBulk('Moving', moves.length);
            let errors = 0;
            for (const it of moves) {
                try {
                    const dest = (targetDir ? targetDir + '/' : '') + it.name;
                    await this.api('POST', '/api/fm/move', { disk: this.currentDisk, from: it.key, to: dest });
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

        // Make a URL absolute the way the browser would for this document
        // (document.baseURI), so root-relative '/storage/...' resolves against the
        // origin serving this iframe: core, or the Laravel/WordPress app that
        // proxies it and serves the same storage. Unresolved, it would resolve
        // against the HOST page and 404. Absolute http(s) URLs (S3/R2/CDN) are
        // kept; anything that is not http(s) (javascript:, data:, ...; leading
        // whitespace/control chars included) is dropped to ''. Non-strings pass through.
        _absUrl(u) {
            if (typeof u !== 'string') return u;
            const t = u.replace(/^[\u0000-\u0020]+/, '');
            if (t === '') return '';
            try {
                const r = new URL(t, document.baseURI);
                return (r.protocol === 'http:' || r.protocol === 'https:') ? r.href : '';
            } catch (e) { return ''; }
        },
        // A listing asked with compact_srcset carries img_widths + img_base instead of the
        // srcset string; build the same "base&width=320 320w, …" here, once per use.
        _srcsetOf(file) {
            if (!file) return '';
            if (file.img_srcset) return file.img_srcset;
            if (!file.img_base || !Array.isArray(file.img_widths)) return '';
            return file.img_widths.map(w => file.img_base + '&width=' + w + ' ' + w + 'w').join(', ');
        },
        // img_srcset is "url 320w, url 640w": absolutize each candidate URL.
        _absSrcset(v) {
            if (typeof v !== 'string' || v === '') return v;
            return v.split(',').map(c => {
                const t = c.trim();
                const i = t.search(/\s/);
                const u = this._absUrl(i < 0 ? t : t.slice(0, i));
                return u ? (i < 0 ? u : u + t.slice(i)) : '';
            }).filter(Boolean).join(', ');
        },
        // Listing items come from the server (or, for a BYOB disk, from a bucket the
        // operator does not fully control): run every field later bound to an href/src/
        // window.open through _absUrl() once (poster is left alone: a data: image URI by design, only ever an <img src>), so a javascript:/data: value never
        // reaches the DOM. Mutates in place and returns the item.
        _cleanItem(it) {
            if (!it || typeof it !== 'object') return it;
            for (const k of ['url', 'permanent_url', 'img_base']) {
                if (typeof it[k] === 'string') it[k] = this._absUrl(it[k]);
            }
            if (it.variants && typeof it.variants === 'object') it.variants = this._absVariants(it.variants);
            return it;
        },
        _absVariants(vs) {
            if (!vs || typeof vs !== 'object') return vs || null;
            const out = {};
            for (const k of Object.keys(vs)) {
                const v = vs[k];
                out[k] = (v && typeof v === 'object') ? Object.assign({}, v, { url: this._absUrl(v.url) }) : v;
            }
            return out;
        },

        // allowedTypes (SDK option): UI convenience only, NOT a security boundary —
        // the server enforces the JWT allowed_ext claim. Entries are extensions
        // ('.pdf', 'pdf') or MIME types / patterns ('image/*', 'application/pdf').
        _allowedTypeList() {
            const a = this.config && this.config.allowedTypes;
            if (!Array.isArray(a)) return [];
            return a.map(x => String(x || '').trim().toLowerCase()).filter(Boolean);
        },
        _typeExt(name) {
            const n = String(name || '');
            const i = n.lastIndexOf('.');
            return i >= 0 ? n.slice(i + 1).toLowerCase() : '';
        },
        // MIME candidates for a file: the stored one AND the extension's. A stored
        // type can be generic (application/octet-stream) or wrong for the extension
        // (libmagic says text/plain for an SVG), so a pattern matches on either.
        _fileMimes(file) {
            const out = [];
            const m = file && (file.mime || (file.meta && file.meta.mime));
            if (typeof m === 'string' && m.indexOf('/') > 0) out.push(m.toLowerCase());
            const map = {
                jpg: 'image/jpeg', jpeg: 'image/jpeg', jfif: 'image/jpeg', png: 'image/png', gif: 'image/gif',
                webp: 'image/webp', avif: 'image/avif', svg: 'image/svg+xml', bmp: 'image/bmp', ico: 'image/x-icon',
                heic: 'image/heic', heif: 'image/heif', tif: 'image/tiff', tiff: 'image/tiff',
                mp4: 'video/mp4', m4v: 'video/x-m4v', webm: 'video/webm', mov: 'video/quicktime',
                mkv: 'video/x-matroska', avi: 'video/x-msvideo', ogv: 'video/ogg',
                mp3: 'audio/mpeg', m4a: 'audio/mp4', wav: 'audio/wav', ogg: 'audio/ogg', oga: 'audio/ogg',
                flac: 'audio/flac', aac: 'audio/aac', opus: 'audio/opus',
                pdf: 'application/pdf', zip: 'application/zip', json: 'application/json', xml: 'application/xml',
                doc: 'application/msword',
                docx: 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                xls: 'application/vnd.ms-excel',
                xlsx: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                ppt: 'application/vnd.ms-powerpoint',
                pptx: 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
                odt: 'application/vnd.oasis.opendocument.text',
                ods: 'application/vnd.oasis.opendocument.spreadsheet',
                odp: 'application/vnd.oasis.opendocument.presentation',
                rtf: 'application/rtf', gz: 'application/gzip', tar: 'application/x-tar', '7z': 'application/x-7z-compressed',
                txt: 'text/plain', csv: 'text/csv', html: 'text/html', htm: 'text/html', md: 'text/markdown', css: 'text/css'
            };
            const em = map[this._typeExt(file && file.name)];
            if (em && out.indexOf(em) < 0) out.push(em);
            return out;
        },
        // allowedTypes narrows SELECTION in picker mode only; browser mode is never
        // restricted. Folders always pass (navigation); files must match one entry.
        _typeAllowed(file) {
            const list = this._allowedTypeList();
            if (!list.length || !file || file.type === 'dir') return true;
            if (!this.config || this.config.mode !== 'picker') return true;
            const ext = this._typeExt(file.name);
            const mimes = this._fileMimes(file);
            return list.some(t => {
                if (t.indexOf('/') >= 0) {
                    return mimes.some(m => t.slice(-2) === '/*' ? m.indexOf(t.slice(0, -1)) === 0 : m === t);
                }
                return ext !== '' && ext === t.replace(/^\*?\./, '');
            });
        },
        // Value for <input type=file accept>.
        get uploadAccept() {
            if (!this.config || this.config.mode !== 'picker') return '';
            return this._allowedTypeList().map(t => t.indexOf('/') >= 0 || t.charAt(0) === '.' ? t : '.' + t.replace(/^\*\./, '')).join(',');
        },
        _refuseType(file) {
            this.showToast(this.t('error.type_not_allowed', { name: (file && file.name) || '' }), 'error', 4000);
        },
        // Several skipped files: name the first few.
        _refuseTypes(files) {
            const names = files.map(f => f.name || '').filter(Boolean);
            const shown = names.slice(0, 3).join(', ') + (names.length > 3 ? ', …' : '');
            this.showToast(this.t('error.type_not_allowed_many', { names: shown }), 'error', 5000);
        },

        // Build FM_SELECT payload from file/folder
        _toSelectPayload(item) {
            return {
                url: this._absUrl(item.url),
                key: item.key,
                name: item.name,
                path: item.key,      // backward compat
                basename: item.name, // backward compat
                size: item.size,
                disk: this.currentDisk,
                created: item.created || null,   // unix seconds (stable upload/mkdir time)
                modified: item.modified || null, // unix seconds (live storage mtime)
                permanent_url: this._absUrl(item.permanent_url) || null,
                mime: item.mime || (item.meta && item.meta.mime) || null,
                width: item.width || (item.meta && item.meta.width) || null,
                height: item.height || (item.meta && item.meta.height) || null,
                meta: item.meta || null,
                variants: this._absVariants(item.variants),
                // On-demand WebP: img_base lets the host build any size via
                // FluxFiles.imgUrl(file, {width, quality}); img_srcset/img_sizes are
                // a ready responsive set. Present only for images when WebP is on.
                img_base: this._absUrl(item.img_base) || null,
                img_srcset: this._absSrcset(this._srcsetOf(item)) || null,
                img_sizes: item.img_sizes || null,
                type: item.type || 'file',
                is_dir: item.type === 'dir'
            };
        },

        // File selection (single — from detail panel)
        selectFile(file) {
            if (!this._typeAllowed(file)) { this._refuseType(file); return; }
            this.detailFile = file;
            this.selectedVariant = 'original';
            this.activeTab = 'info';

            // Load metadata into form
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

            // Notify parent (single object)
            this.postMessage('FM_SELECT', this._toSelectPayload(file));
        },

        // Get URL for currently selected variant (or original)
        getActiveUrl(file) {
            if (!file) return '';
            if (this.selectedVariant !== 'original' && file.variants && file.variants[this.selectedVariant]) {
                return file.variants[this.selectedVariant].url;
            }
            return file.url;
        },

        // Build a (watermarked) on-demand WebP URL from img_base at a given width.
        // img_base already carries its per-file token; width 0 = natural size.
        imgAt(file, width) {
            if (!file || !file.img_base) return '';
            return file.img_base + (width ? '&width=' + width : '');
        },
        // True when the token is preview-only (e.g. a watermark overlay): the clean
        // url/variants are withheld and only the watermarked img_base is served.
        isPreviewOnly(file) {
            return !!(file && !file.url && (!file.variants || !file.variants.thumb) && file.img_base);
        },
        // Best URL to DISPLAY an image at full size (detail/lightbox): the clean
        // original when available (unchanged behaviour), then a large variant, else
        // the watermarked img_base (preview-only tokens) so images never break.
        displayUrl(file, width) {
            if (!file) return '';
            if (file.url) return file.url;
            if (file.variants && file.variants.large && file.variants.large.url) {
                return file.variants.large.url;
            }
            return this.imgAt(file, width || 0);
        },

        previewUrl(file, preferred = 'thumb') {
            if (!file) return '';
            if (file.variants) {
                if (preferred && file.variants[preferred] && file.variants[preferred].url) {
                    return file.variants[preferred].url;
                }
                if (file.variants.thumb && file.variants.thumb.url) {
                    return file.variants.thumb.url;
                }
            }
            // No stored variant (files that did not come through our upload, e.g. FTP or an
            // existing bucket): a resized /img thumbnail, not the multi-MB original.
            if (file.url) return preferred === 'thumb' && this.thumbViaImg(file) ? this.imgAt(file, 400) : file.url;
            // Preview-only (watermark overlay): fall back to the watermarked WebP so
            // the card/preview still renders instead of showing a broken image.
            return this.imgAt(file, preferred === 'thumb' ? 400 : 0);
        },

        // Worth resizing for the grid: big enough to matter, and not a GIF (an animated one
        // comes back from /img as the untouched original, uncached).
        thumbViaImg(file) {
            return !!(file.img_base && !file._thumbOrig && file.size > 204800 && !/\.gif$/i.test(file.name || ''));
        },
        // A grid thumbnail failed: /img can refuse (rate limit, undecodable), the original can't.
        thumbFailed(file, el) {
            if (this._isImgUrlOf(file, el) && file.url && !file._thumbOrig) { file._thumbOrig = true; return; }
            el.classList.add('is-loaded', 'is-error');
        },
        // srcset for the detail panel and lightbox. Never the stored variants: one can be
        // older than the file (an in-place crop, a file replaced outside FluxFiles), while
        // /img is keyed on the source. If /img refuses (rate limit), the original takes over.
        viewSrcset(file) { return (file && !file._viewOrig && this._srcsetOf(file)) || null; },
        viewFailed(file, el) {
            if (file && file.url && !file._viewOrig && this._isImgUrlOf(file, el)) file._viewOrig = true;
        },
        // The lightbox <img> exists while hidden; only load it once opened or hovered.
        lightboxFile() {
            var f = this.detailFile;
            return f && (this.previewFullscreen || this.lightboxWarm === f.key) ? f : null;
        },
        _isImgUrlOf(file, el) {
            var t = file && file.img_base ? file.img_base.split('token=')[1] : '';
            return !!t && (el.currentSrc || el.src || '').indexOf(t) !== -1;
        },

        // Select a specific variant (thumb/medium/large) or 'original'
        selectVariant(file, size) {
            if (!this._typeAllowed(file)) { this._refuseType(file); return; }
            this.selectedVariant = size;
            var payload = this._toSelectPayload(file);
            if (size !== 'original' && file.variants && file.variants[size]) {
                payload.url = this._absUrl(file.variants[size].url);
                payload.key = file.variants[size].key;
                payload.variant = size;
            } else {
                payload.variant = 'original';
            }
            this.postMessage('FM_SELECT', payload);
            this.showToast(this.t('variants.selected', { size: size === 'original' ? this.t('variants.original') : this.t('variants.' + size) }), 'success');
        },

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
            this.startBulk('Moving', this.selected.length);

            var errors = 0;
            for (const file of [...this.selected]) {
                try {
                    const destPath = (this.bulkMoveTarget ? this.bulkMoveTarget + '/' : '') + file.name;
                    await this.api('POST', '/api/fm/move', {
                        disk: this.currentDisk,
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

        // Upload

        // Run one upload request, waiting out the server's per-minute write limit.
        // Only that request is repeated, so a multipart upload keeps its parts.
        // A rejected request is not counted by the limiter, so waiting is enough.
        async _retryRateLimited(request) {
            for (let attempt = 1; ; attempt++) {
                try {
                    return await request();
                } catch (err) {
                    if (!err || err.code !== 'rate_limited' || attempt > 5) throw err;
                    for (let left = Math.min(err.retryAfter || 60, 120); left > 0; left--) {
                        this.uploadWait = left;
                        await new Promise((z) => setTimeout(z, 1000));
                    }
                    this.uploadWait = 0;
                }
            }
        },

        async uploadFiles(fileList) {
            if (!fileList || fileList.length === 0) return;
            let files = Array.from(fileList);

            // allowedTypes in picker mode (UI convenience; dropped files bypass the input's accept).
            const typeBad = files.filter(f => !this._typeAllowed({ name: f.name, mime: f.type, type: 'file' }));
            if (typeBad.length) {
                this._refuseTypes(typeBad);
                files = files.filter(f => !typeBad.includes(f));
                if (files.length === 0) return;
            }

            // Client-side size guard (MB). The server also enforces max_upload, but
            // checking here avoids uploading bytes that will be rejected with 413.
            const maxMb = (this.config && typeof this.config.maxUploadMb === 'number')
                ? this.config.maxUploadMb : 0;
            if (maxMb > 0) {
                const tooBig = files.filter(f => f.size > maxMb * 1024 * 1024);
                if (tooBig.length) {
                    this.showToast(this.t('error.upload_too_large', { max: maxMb + 'MB' }), 'error', 4000);
                    files = files.filter(f => f.size <= maxMb * 1024 * 1024);
                }
                if (files.length === 0) return;
            }

            // Client-side file-count guard. The server enforces the true total under
            // the prefix; this catches an oversized batch early. Cap the batch to
            // maxFiles so a single drop of too many files is rejected up front.
            const maxFiles = (this.config && typeof this.config.maxFiles === 'number')
                ? this.config.maxFiles : 0;
            if (maxFiles > 0 && files.length > maxFiles) {
                this.showToast(this.t('error.too_many_files', { max: maxFiles }), 'error', 4000);
                files = files.slice(0, maxFiles);
            }

            const total = files.length;
            // The destination is fixed for the whole batch: it can run for minutes
            // (rate-limit waits) while the user browses to another folder.
            const disk = this.currentDisk;
            const path = this.currentPath;
            const driver = this.diskDriver;

            this.uploading = true;
            this.uploadProgress = 0;
            this.uploadTotal = total;

            // Overall % = (fully-done files + current file's byte fraction) / total.
            const setOverall = (index, frac) => {
                this.uploadProgress = Math.min(100, Math.round(((index + frac) / total) * 100));
            };

            let succeeded = 0;
            let autoSavedBytes = 0; // bytes the server auto-optimized away on upload
            let scannedClean = 0;   // uploads the server virus-scanned and found clean
            let aiFailCode = '';    // first auto-tag failure code of this batch (one toast, not N)
            for (let i = 0; i < total; i++) {
                const file = files[i];
                this.uploadCurrentIndex = i + 1;
                this.uploadCurrentName = file.name;
                this.uploadPhase = 'uploading';
                setOverall(i, 0);

                try {
                    const onFrac = (frac) => {
                        // Bytes done but awaiting the response → server is processing
                        // (e.g. generating WebP variants for images).
                        this.uploadPhase = frac >= 1 ? 'processing' : 'uploading';
                        setOverall(i, Math.max(0, Math.min(1, frac)));
                    };

                    let res = null;
                    const plain = () => this._retryRateLimited(() => this.uploadOne(file, disk, path, onFrac));
                    if (file.size > 10 * 1024 * 1024 && disk !== 'local' && driver === 's3' && this.tokenAllows('allow_chunk_upload', true)) {
                        res = await this.chunkUpload(file, disk, path, onFrac);
                    } else if (file.size > 8 * 1024 * 1024) {
                        // Resumable (tus) for local/SFTP: no PHP post_max_size ceiling and a
                        // dropped connection resumes. null → this server has no tus endpoint
                        // (e.g. an older core, or a Laravel/WordPress proxy) → plain upload.
                        res = await this.tusUpload(file, disk, path, onFrac);
                        if (res === null) res = await plain();
                    } else {
                        res = await plain();
                    }
                    // Server auto-optimized the image on upload (paid module) → tally savings.
                    if (res && res.optimized && res.saved_bytes > 0) autoSavedBytes += res.saved_bytes;
                    if (res && res.virus_scanned) scannedClean++;
                    if (res && res.ai_error && !aiFailCode) aiFailCode = String(res.ai_error);

                    succeeded++;
                    setOverall(i + 1, 0); // snap to the file boundary
                    this.postMessage('FM_EVENT', { event: 'upload:done', name: file.name });
                } catch (err) {
                    console.error('FluxFiles: Upload failed', file.name, err);
                    this.showToast((err && err.message) || this.t('error.generic'), 'error', 4000);
                    // Still advance the bar so it reflects items processed, not just succeeded.
                    setOverall(i + 1, 0);
                }
            }

            this.uploading = false;
            this.uploadProgress = 0;
            this.uploadCurrentName = '';
            this.uploadCurrentIndex = 0;
            this.uploadTotal = 0;
            this.uploadPhase = 'uploading';
            if (scannedClean > 0 && autoSavedBytes === 0) {
                this.showToast(this.t('virus.uploads_clean', { count: scannedClean }), 'success');
            }
            if (autoSavedBytes > 0) {
                this.showToast(
                    this.t('optimize.auto_saved', { size: this.formatSize(autoSavedBytes) })
                        || ('Optimized — saved ' + this.formatSize(autoSavedBytes)),
                    'success'
                );
            }
            // Last, so it is not overwritten by the success toasts above (single toast slot).
            if (aiFailCode) {
                const k = 'error.' + aiFailCode;
                const m = this.t(k);
                this.showToast(this.t('ai_test.upload_failed', { message: m === k ? aiFailCode : m }), 'info', 5000);
            }
            this.loadFiles();
            this.scheduleQuotaRefresh();    // uploads go through XHR, not api()
        },

        // ── Resumable upload (tus 1.0 core + creation/termination) ─────────────
        // Sequential PATCH chunks; on a network error, 409 (offset drift) or 5xx it
        // asks the server where it got to (HEAD) and resumes; a 413 from a proxy's
        // body-size limit halves the chunk. Returns the finished file (from the
        // X-FluxFiles-Result header), or null when the server has no tus endpoint.
        async tusUpload(file, disk, path, onFrac, _isRetry = false) {
            const b64 = (str) => btoa(unescape(encodeURIComponent(str)));
            const hdrs = (extra = {}) => ({ 'Authorization': 'Bearer ' + this.token, 'Tus-Resumable': '1.0.0', ...extra });
            const fail = async (r) => {
                let json = null;
                try { json = await r.json(); } catch (_) { /* tus statuses carry no body */ }
                let msg = json && json.error_code ? this.t('error.' + json.error_code, json.error_params || {}) : null;
                if (json && msg === 'error.' + json.error_code) msg = null;
                const err = new Error(msg || (json && json.error) || ('HTTP ' + r.status));
                err.code = json && json.error_code;
                return err;
            };

            // Only creation counts against the write limit (PATCH has its own bucket).
            // A 429 without Retry-After (too many unfinished uploads) is not waited out.
            const created = await this._retryRateLimited(async () => {
                const r = await fetch(this.joinUrl('/api/fm/tus'), {
                    method: 'POST',
                    headers: hdrs({
                        'Upload-Length': String(file.size),
                        'Upload-Metadata': 'filename ' + b64(file.name) + ',path ' + b64(path || '') + ',disk ' + b64(disk),
                    }),
                });
                if (r.status === 429) {
                    const err = await fail(r);
                    err.retryAfter = parseInt(r.headers.get('Retry-After') || '0', 10);
                    if (!err.retryAfter) err.code = null;
                    throw err;
                }
                return r;
            });
            if (created.status === 404 || created.status === 405 || created.status === 501) return null;
            if (created.status === 401 && !_isRetry && await this._handleTokenExpired()) {
                return this.tusUpload(file, disk, path, onFrac, true);
            }
            if (created.status !== 201) throw await fail(created);
            const url = this.joinUrl(created.headers.get('Location'));

            let offset = 0;
            let chunk = 5 * 1024 * 1024;
            let retries = 0;
            while (offset < file.size) {
                let r = null;
                try {
                    r = await fetch(url, {
                        method: 'PATCH',
                        headers: hdrs({ 'Content-Type': 'application/offset+octet-stream', 'Upload-Offset': String(offset) }),
                        body: file.slice(offset, offset + chunk),
                    });
                } catch (_) {
                    r = null; // network drop — resync below
                }
                if (r && r.status === 204) {
                    offset = parseInt(r.headers.get('Upload-Offset') || '0', 10);
                    onFrac(file.size ? offset / file.size : 1);
                    retries = 0;
                    if (offset >= file.size) {
                        const done = r.headers.get('X-FluxFiles-Result');
                        return done ? JSON.parse(decodeURIComponent(escape(atob(done)))) : {};
                    }
                    continue;
                }
                if (r && r.status === 413 && chunk > 256 * 1024) { chunk = Math.floor(chunk / 2); continue; }
                if (r && r.status === 401 && await this._handleTokenExpired()) continue;
                if (r && r.status >= 400 && r.status < 500 && ![409, 423].includes(r.status)) throw await fail(r);
                if (++retries > 5) throw (r ? await fail(r) : new Error(this.t('error.generic')));
                await new Promise((z) => setTimeout(z, 500 * retries));
                const head = await fetch(url, { method: 'HEAD', headers: hdrs() }).catch(() => null);
                if (head && head.status === 200) offset = parseInt(head.headers.get('Upload-Offset') || '0', 10);
            }
            return {};
        },

        // Single-file upload over XHR so we get real byte-level upload progress
        // (fetch() can't report upload progress). Mirrors api()'s 401 token-refresh
        // retry and i18n error-code mapping.
        uploadOne(file, disk, path, onProgress, _isRetry = false) {
            return new Promise((resolve, reject) => {
                const form = new FormData();
                form.append('disk', disk);
                form.append('path', path);
                form.append('file', file);

                const xhr = new XMLHttpRequest();
                xhr.open('POST', this.joinUrl('/api/fm/upload'));
                xhr.setRequestHeader('Authorization', 'Bearer ' + this.token);

                xhr.upload.onprogress = (e) => {
                    if (e.lengthComputable && onProgress) onProgress(e.loaded / e.total);
                };
                // Whole body sent → hand off to the server (variant generation, etc.).
                xhr.upload.onload = () => { if (onProgress) onProgress(1); };

                xhr.onerror = () => reject(new Error(this.t('error.generic') || 'Upload failed'));
                xhr.onload = async () => {
                    // 401 → coalesced token refresh + single retry, like api().
                    if (xhr.status === 401 && !_isRetry) {
                        const refreshed = await this._handleTokenExpired();
                        if (refreshed) {
                            try { resolve(await this.uploadOne(file, disk, path, onProgress, true)); }
                            catch (e) { reject(e); }
                        } else {
                            reject(new Error('Session expired'));
                        }
                        return;
                    }

                    let json = null;
                    try { json = JSON.parse(xhr.responseText); } catch (_) {}

                    if (xhr.status >= 200 && xhr.status < 300 && json && !json.error) {
                        this._refreshAttempts = 0;
                        resolve(json.data);
                        return;
                    }

                    // Prefer i18n error code, fall back to raw message.
                    let msg = null;
                    if (json && json.error_code) {
                        msg = this.t('error.' + json.error_code, json.error_params || {});
                        if (msg === 'error.' + json.error_code) msg = null;
                    }
                    const err = new Error(msg || (json && json.error) || ('HTTP ' + xhr.status));
                    if (xhr.status === 429) {
                        err.code = (json && json.error_code) || null;
                        err.retryAfter = parseInt(xhr.getResponseHeader('Retry-After') || '0', 10);
                    }
                    reject(err);
                };

                xhr.send(form);
            });
        },

        handleDrop(event) {
            event.preventDefault();
            this.dragActive = false;
            const files = event.dataTransfer?.files;
            if (files) this.uploadFiles(files);
        },

        triggerUpload() {
            this.$refs.fileInput?.click();
        },

        handleFileInput(event) {
            this.uploadFiles(event.target.files);
            event.target.value = '';
        },

        // Chunk upload for large files (>10MB) on S3/R2
        async chunkUpload(file, disk, path, onProgress) {
            const CHUNK_SIZE = 5 * 1024 * 1024; // 5MB
            const MAX_CONCURRENT = 3;
            let key = (path ? path + '/' : '') + file.name;

            // Initiate multipart upload
            const initData = await this._retryRateLimited(() => this.api('POST', '/api/fm/chunk/init', { disk, path: key, size: file.size }));
            const uploadId = initData.upload_id;
            key = initData.key || key;
            const totalParts = Math.ceil(file.size / CHUNK_SIZE);

            const parts = [];
            let completedParts = 0;

            // Upload chunks with concurrency limit
            const uploadPart = async (partNumber) => {
                const start = (partNumber - 1) * CHUNK_SIZE;
                const end = Math.min(start + CHUNK_SIZE, file.size);
                const chunk = file.slice(start, end);

                // Get presigned URL for this part
                const presignData = await this._retryRateLimited(() => this.api('POST', '/api/fm/chunk/presign', {
                    disk, key, upload_id: uploadId, part_number: partNumber, size: file.size
                }));

                // Upload chunk directly to S3/R2 — retry a couple of times on a
                // transient failure before giving up. Without checking res.ok, a
                // failed PUT (e.g. a 403 from an expired presigned URL, or a proxy
                // error page) still had its null ETag pushed into `parts`, and
                // chunk/complete would report the upload as done with a missing or
                // corrupt part.
                let res, lastErr;
                for (let attempt = 1; attempt <= 3; attempt++) {
                    try {
                        res = await fetch(presignData.url, { method: 'PUT', body: chunk });
                        if (res.ok) { lastErr = null; break; }
                        lastErr = new Error(`Part ${partNumber} upload failed (HTTP ${res.status})`);
                    } catch (err) {
                        res = null;
                        lastErr = err;
                    }
                    if (attempt < 3) await new Promise(r => setTimeout(r, 500 * attempt));
                }
                if (lastErr) throw lastErr;

                completedParts++;
                if (onProgress) onProgress(completedParts / totalParts);

                return {
                    PartNumber: partNumber,
                    ETag: res.headers.get('ETag')
                };
            };

            try {
                // Process in batches of MAX_CONCURRENT
                for (let i = 0; i < totalParts; i += MAX_CONCURRENT) {
                    const batch = [];
                    for (let j = i; j < Math.min(i + MAX_CONCURRENT, totalParts); j++) {
                        batch.push(uploadPart(j + 1));
                    }
                    const results = await Promise.all(batch);
                    parts.push(...results);
                }

                // Complete the multipart upload
                await this._retryRateLimited(() => this.api('POST', '/api/fm/chunk/complete', {
                    disk, key, upload_id: uploadId, parts
                }));

                return true;
            } catch (err) {
                // Abort on failure
                try {
                    await this._retryRateLimited(() => this.api('POST', '/api/fm/chunk/abort', { disk, key, upload_id: uploadId }));
                } catch (_) {}
                throw err;
            }
        },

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
            this.$nextTick(() => {
                const input = this.$refs.renameInput;
                if (input) {
                    input.focus();
                    input.select(); // base name only — extension is shown locked beside it
                }
            });
        },

        closeRename() {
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

            this.renameSubmitting = true;
            try {
                const result = await this.api('POST', '/api/fm/rename', {
                    disk: this.currentDisk,
                    path: this.renameTarget.key,
                    name: name
                });
                this.postMessage('FM_EVENT', { event: 'rename:done', key: result.key, oldKey: this.renameTarget.key, name: name });
                this.showToast(this.t('rename.success'), 'success');
                if (this.detailFile && this.detailFile.key === this.renameTarget.key) {
                    this.detailFile = null;
                }
                this.selected = [];
                this.loadFiles();
                this.closeRename();
            } catch (err) {
                console.error('FluxFiles: Rename failed', err);
                this.renameError = err.message || this.t('error.generic');
            } finally {
                this.renameSubmitting = false;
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

        // Metadata
        watchMeta() {
            clearTimeout(this.metaSaveTimer);
            this.metaSaveTimer = setTimeout(() => this.saveMeta(), 800);
        },

        async saveMeta() {
            if (!this.detailFile) return;
            this.metaSaving = true;

            try {
                await this.api('PUT', '/api/fm/metadata', {
                    disk: this.currentDisk,
                    key: this.detailFile.key,
                    ...this.metaForm
                });

                // Update local state
                this.detailFile.meta = { ...this.metaForm };
                const idx = this.files.findIndex(f => f.key === this.detailFile.key);
                if (idx >= 0) {
                    this.files[idx].meta = { ...this.metaForm };
                }
            } catch (err) {
                console.error('FluxFiles: Save metadata failed', err);
                this.showToast(err.message || this.t('error.generic'), 'error', 4000);
            } finally {
                this.metaSaving = false;
            }
        },

        hasMetaBadge(file) {
            return file.meta != null;
        },

        // AI Tag
        async aiTag() {
            if (!this.detailFile) return;
            this.aiTagging = true;
            try {
                const result = await this.api('POST', '/api/fm/ai-tag', {
                    disk: this.currentDisk,
                    path: this.detailFile.key
                });
                if (result && result.tags) {
                    this.aiTags = result.tags;
                    if (result.title && !this.metaForm.title) this.metaForm.title = result.title;
                    if (result.alt_text && !this.metaForm.alt_text) this.metaForm.alt_text = result.alt_text;
                    if (result.caption && !this.metaForm.caption) this.metaForm.caption = result.caption;

                    this.detailFile.meta = {
                        ...this.metaForm,
                        tags: result.tags.join(', ')
                    };

                    const idx = this.files.findIndex(f => f.key === this.detailFile.key);
                    if (idx >= 0) {
                        this.files[idx].meta = { ...this.detailFile.meta };
                    }
                }
                this.postMessage('FM_EVENT', {
                    event: 'ai_tag:done',
                    key: this.detailFile.key,
                    tags: result.tags || []
                });
            } catch (err) {
                console.error('FluxFiles: AI tag failed', err);
                this.showToast(this.t('ai.failed', { message: err.message }) || ('AI tagging failed: ' + err.message), 'error', 4000);
            } finally {
                this.aiTagging = false;
            }
        },

        removeTag(index) {
            this.aiTags.splice(index, 1);
            if (this.detailFile) {
                const tagsStr = this.aiTags.join(', ');
                this.detailFile.meta = { ...this.metaForm, tags: tagsStr };
                // Save updated tags
                this.api('PUT', '/api/fm/metadata', {
                    disk: this.currentDisk,
                    key: this.detailFile.key,
                    ...this.metaForm,
                    tags: tagsStr
                }).catch(err => console.error('FluxFiles: Save tags failed', err));
            }
        },

        // Crop
        initCrop() {
            this.cropActive = true;
            this.cropData = { x: 0, y: 0, w: 0, h: 0 };
            this.cropAspect = null;

            this.$nextTick(() => {
                const img = this.$refs.cropImage;
                if (!img) return;

                const load = () => {
                    this._cropNatW = img.naturalWidth;
                    this._cropNatH = img.naturalHeight;
                    // Default selection: center 80%
                    const margin = 0.1;
                    this.cropData = {
                        x: Math.round(this._cropNatW * margin),
                        y: Math.round(this._cropNatH * margin),
                        w: Math.round(this._cropNatW * (1 - margin * 2)),
                        h: Math.round(this._cropNatH * (1 - margin * 2))
                    };
                };

                if (img.complete) load();
                else img.onload = load;
            });
        },

        cancelCrop() {
            this.cropActive = false;
        },

        // Convert crop selection from natural coords to display % for the overlay
        get cropStyle() {
            if (!this._cropNatW || !this._cropNatH) return {};
            const d = this.cropData;
            return {
                left: (d.x / this._cropNatW * 100) + '%',
                top: (d.y / this._cropNatH * 100) + '%',
                width: (d.w / this._cropNatW * 100) + '%',
                height: (d.h / this._cropNatH * 100) + '%'
            };
        },

        cropMouseDown(e) {
            const container = this.$refs.cropContainer;
            if (!container) return;
            this._cropImgRect = container.getBoundingClientRect();

            const relX = (e.clientX - this._cropImgRect.left) / this._cropImgRect.width;
            const relY = (e.clientY - this._cropImgRect.top) / this._cropImgRect.height;

            this._cropStart = {
                x: Math.round(relX * this._cropNatW),
                y: Math.round(relY * this._cropNatH)
            };
            this._cropDragging = true;
            this.cropData = { x: this._cropStart.x, y: this._cropStart.y, w: 0, h: 0 };

            e.preventDefault();
        },

        cropMouseMove(e) {
            if (!this._cropDragging || !this._cropImgRect) return;

            const rect = this._cropImgRect;
            const relX = Math.max(0, Math.min(1, (e.clientX - rect.left) / rect.width));
            const relY = Math.max(0, Math.min(1, (e.clientY - rect.top) / rect.height));

            let curX = Math.round(relX * this._cropNatW);
            let curY = Math.round(relY * this._cropNatH);

            let x = Math.min(this._cropStart.x, curX);
            let y = Math.min(this._cropStart.y, curY);
            let w = Math.abs(curX - this._cropStart.x);
            let h = Math.abs(curY - this._cropStart.y);

            // Apply aspect ratio constraint
            if (this.cropAspect) {
                const [aw, ah] = this.cropAspect.split(':').map(Number);
                const ratio = aw / ah;
                const newH = Math.round(w / ratio);
                if (newH + y <= this._cropNatH) {
                    h = newH;
                } else {
                    h = this._cropNatH - y;
                    w = Math.round(h * ratio);
                }
            }

            // Clamp
            w = Math.min(w, this._cropNatW - x);
            h = Math.min(h, this._cropNatH - y);

            this.cropData = { x, y, w, h };
            e.preventDefault();
        },

        cropMouseUp() {
            this._cropDragging = false;
        },

        setCropAspect(aspect) {
            this.cropAspect = aspect;
            // Re-apply to current selection
            if (aspect && this.cropData.w > 0) {
                const [aw, ah] = aspect.split(':').map(Number);
                const ratio = aw / ah;
                let w = this.cropData.w;
                let h = Math.round(w / ratio);
                if (h + this.cropData.y > this._cropNatH) {
                    h = this._cropNatH - this.cropData.y;
                    w = Math.round(h * ratio);
                }
                this.cropData.w = Math.min(w, this._cropNatW - this.cropData.x);
                this.cropData.h = Math.min(h, this._cropNatH - this.cropData.y);
            }
        },

        get cropInfo() {
            const d = this.cropData;
            if (d.w <= 0 || d.h <= 0) return '';
            return d.w + ' x ' + d.h + 'px';
        },

        async saveCrop(mode) {
            const d = this.cropData;
            if (d.w <= 0 || d.h <= 0) return;

            this.cropSaving = true;
            try {
                const body = {
                    disk: this.currentDisk,
                    path: this.detailFile.key,
                    x: d.x,
                    y: d.y,
                    width: d.w,
                    height: d.h
                };

                // 'replace' overwrites, 'copy' saves as new file
                if (mode === 'copy') {
                    const ext = this.detailFile.name.split('.').pop();
                    const base = this.detailFile.name.replace(/\.[^.]+$/, '');
                    body.save_path = (this.currentPath ? this.currentPath + '/' : '') + base + '_cropped.' + ext;
                }

                const result = await this.api('POST', '/api/fm/crop', body);

                this.postMessage('FM_EVENT', {
                    event: 'crop:done',
                    key: result.key,
                    width: result.width,
                    height: result.height
                });

                this.cropActive = false;
                this.loadFiles();
            } catch (err) {
                console.error('FluxFiles: Crop failed', err);
                this.showToast(this.t('crop.failed', { message: err.message }) || ('Crop failed: ' + err.message), 'error', 4000);
            } finally {
                this.cropSaving = false;
            }
        },

        // Headless crop for the FM_COMMAND('crop', {x,y,width,height,save_path}) remote
        // API (React/Vue useFluxFiles().crop()) — crops the currently open detail file
        // without requiring the interactive crop tab UI to be open.
        async remoteCrop(payload) {
            if (!this.detailFile) return;
            const x = Math.round(Number(payload.x)) || 0;
            const y = Math.round(Number(payload.y)) || 0;
            const width = Math.round(Number(payload.width)) || 0;
            const height = Math.round(Number(payload.height)) || 0;
            if (width <= 0 || height <= 0) return;

            try {
                const body = { disk: this.currentDisk, path: this.detailFile.key, x, y, width, height };
                if (payload.save_path) {
                    body.save_path = payload.save_path;
                }
                const result = await this.api('POST', '/api/fm/crop', body);

                this.postMessage('FM_EVENT', {
                    event: 'crop:done',
                    key: result.key,
                    width: result.width,
                    height: result.height
                });

                this.loadFiles();
            } catch (err) {
                console.error('FluxFiles: Remote crop failed', err);
                this.showToast(this.t('crop.failed', { message: err.message }) || ('Crop failed: ' + err.message), 'error', 4000);
            }
        },

        // ── Watermark editor (drag-and-drop, free) ──────────────────────────
        initWatermark() {
            // Keep the chosen logo/text across re-opens; just reset position sanely
            // (a touch off the bottom-right so the mark stays fully on the preview).
            this.wm.x = 0.65; this.wm.y = 0.7;
        },
        get wmReady() {
            return this.wm.type === 'logo' ? !!this.wm.logo : this.wm.text.trim() !== '';
        },
        // Display font-size (px) on the scaled preview, derived from the on-image size.
        get wmTextPx() {
            const img = this.$refs.wmStage && this.$refs.wmStage.querySelector('img');
            // wmLoaded is read only to run again when the image has loaded (its size is not reactive).
            if (!this.wmLoaded || !img || !img.naturalWidth) return this.wm.font_size;
            return Math.max(6, this.wm.font_size * (img.clientWidth / img.naturalWidth));
        },
        wmLoadLogo(e) {
            const f = e.target.files && e.target.files[0];
            if (!f) return;
            const r = new FileReader();
            r.onload = () => { this.wm.logo = r.result; };
            r.readAsDataURL(f);
        },
        wmDragStart(e, resize) {
            const rect = this.$refs.wmStage.getBoundingClientRect();
            this._wmDrag = {
                resize: resize,
                rect: rect,
                // pointer offset within the mark, as a fraction of the stage
                ox: (e.clientX - rect.left) / rect.width - this.wm.x,
                oy: (e.clientY - rect.top) / rect.height - this.wm.y,
                startScale: this.wm.scale,
                startPx: e.clientX,
            };
        },
        wmDragMove(e) {
            const d = this._wmDrag;
            if (!d) return;
            const clamp = (v) => Math.max(0, Math.min(1, v));
            if (d.resize) {
                // Drag right → grow logo width (fraction of stage), clamp 0.05–0.9.
                const delta = (e.clientX - d.startPx) / d.rect.width;
                this.wm.scale = Math.max(0.05, Math.min(0.9, d.startScale + delta));
            } else {
                this.wm.x = clamp((e.clientX - d.rect.left) / d.rect.width - d.ox);
                this.wm.y = clamp((e.clientY - d.rect.top) / d.rect.height - d.oy);
            }
        },
        wmDragEnd() { this._wmDrag = null; },

        async saveWatermark(mode) {
            if (!this.wmReady || this.wmSaving) return;
            this.wmSaving = true;
            try {
                const body = {
                    disk: this.currentDisk,
                    path: this.detailFile.key,
                    type: this.wm.type,
                    x: this.wm.x, y: this.wm.y,
                    opacity: this.wm.opacity,
                };
                if (this.wm.type === 'logo') {
                    body.logo_data = this.wm.logo; // data: URI; server strips the prefix
                    body.scale = this.wm.scale;
                } else {
                    body.text = this.wm.text;
                    body.font_size = this.wm.font_size;
                    body.color = this.wm.color;
                }
                if (mode === 'copy') {
                    const ext = this.detailFile.name.split('.').pop();
                    const base = this.detailFile.name.replace(/\.[^.]+$/, '');
                    body.dest = (this.currentPath ? this.currentPath + '/' : '') + base + '_wm.' + ext;
                }
                const result = await this.api('POST', '/api/fm/watermark', body);
                this.postMessage('FM_EVENT', { event: 'watermark:done', key: result.key });
                this.showToast(this.t('watermark.done') || 'Watermark applied', 'success');
                this.activeTab = 'info';
                this.loadFiles();
            } catch (err) {
                console.error('FluxFiles: Watermark failed', err);
                this.showToast(err.message || (this.t('watermark.failed') || 'Watermark failed'), 'error', 4000);
            } finally {
                this.wmSaving = false;
            }
        },

        // Non-destructive: restore the kept original (removes an in-place burned mark).
        async removeWatermark() {
            if (this.wmSaving || !this.detailFile) return;
            this.wmSaving = true;
            try {
                const result = await this.api('POST', '/api/fm/watermark/remove', {
                    disk: this.currentDisk, path: this.detailFile.key,
                });
                this.postMessage('FM_EVENT', { event: 'watermark:removed', key: result.key });
                this.showToast(this.t('watermark.removed') || 'Watermark removed', 'success');
                this.activeTab = 'info';
                this.loadFiles();
            } catch (err) {
                console.error('FluxFiles: Watermark removal failed', err);
                this.showToast(err.message || 'Failed to remove watermark', 'error', 4000);
            } finally {
                this.wmSaving = false;
            }
        },

        // Commands from parent
        handleCommand(payload) {
            switch (payload.action) {
                case 'navigate':
                    this.navigate(payload.path || '');
                    break;
                case 'setDisk':
                    this.switchDisk(payload.disk || 'local');
                    break;
                case 'refresh':
                    this.loadFiles();
                    break;
                case 'search':
                    this.searchQuery = payload.q || '';
                    this._scheduleSearch();
                    break;
                case 'crossCopy':
                    this.crossDiskTarget = payload.dst_disk || '';
                    this.crossDiskPath = payload.dst_path || this.currentPath;
                    this.crossDiskMode = 'copy';
                    if (this.selected.length > 0 && this.crossDiskTarget) {
                        this.executeCrossDisk();
                    }
                    break;
                case 'crossMove':
                    this.crossDiskTarget = payload.dst_disk || '';
                    this.crossDiskPath = payload.dst_path || this.currentPath;
                    this.crossDiskMode = 'move';
                    if (this.selected.length > 0 && this.crossDiskTarget) {
                        this.executeCrossDisk();
                    }
                    break;
                case 'setLocale':
                    if (payload.locale) {
                        this.switchLocale(payload.locale);
                    }
                    break;
                case 'aiTag':
                    if (this.detailFile) {
                        this.aiTag();
                    }
                    break;
                case 'crop':
                    this.remoteCrop(payload);
                    break;
                case 'close':
                    this.closeManager();
                    break;
            }
        },

        // Theme
        applyTheme(theme) {
            this.theme = theme || 'auto';
            this._updateThemeClass();
            if (typeof localStorage !== 'undefined') {
                localStorage.setItem('fluxfiles_theme', this.theme);
            }
        },

        toggleTheme() {
            const root = document.documentElement;
            const isDark = root.classList.contains('dark');
            this.applyTheme(isDark ? 'light' : 'dark');
        },

        // ── Fullscreen the whole app (like a video's fullscreen button) ──────
        isFullscreen: false,
        _fsElement() { return document.fullscreenElement || document.webkitFullscreenElement || null; },
        toggleFullscreen() {
            if (!this._fsElement()) {
                const el = document.documentElement;
                const req = el.requestFullscreen || el.webkitRequestFullscreen;
                if (!req) { this.showToast(this.t('toolbar.fullscreen_blocked') || 'Fullscreen is not available here', 'error'); return; }
                const p = req.call(el);
                // In an embedded iframe this rejects unless the host allows fullscreen.
                if (p && p.catch) p.catch(() => this.showToast(this.t('toolbar.fullscreen_blocked') || 'Fullscreen is not available here', 'error'));
            } else {
                const exit = document.exitFullscreen || document.webkitExitFullscreen;
                if (exit) exit.call(document);
            }
        },
        syncFullscreen() { this.isFullscreen = !!this._fsElement(); },

        _updateThemeClass() {
            const root = document.documentElement;
            let isDark = false;
            if (this.theme === 'dark') {
                isDark = true;
            } else if (this.theme === 'light') {
                isDark = false;
            } else {
                // auto — system preference
                isDark = window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches;
            }
            this.isDark = isDark;
            if (isDark) {
                root.classList.add('dark');
            } else {
                root.classList.remove('dark');
            }
            // Tell the host the RESOLVED theme (dark/light, never 'auto') so a modal
            // wrapper's chrome — which lives in the host origin and can't read this
            // cross-origin iframe's class — can match it at RUNTIME, not just at boot.
            // Fires on toggle, host config change, and system change while in 'auto'.
            // postMessage() is a no-op outside an iframe, so this is safe standalone.
            this.postMessage('FM_THEME', { theme: isDark ? 'dark' : 'light' });
        },

        _initTheme() {
            const stored = typeof localStorage !== 'undefined' ? localStorage.getItem('fluxfiles_theme') : null;
            // An explicit 'dark'/'light' from the host (URL ?theme= or FM_CONFIG) is a
            // deliberate override and wins so the embed matches the host app. A null or
            // 'auto' config means "no opinion" — fall back to the user's saved choice,
            // then to system preference. (Override is not persisted to localStorage;
            // only toggleTheme/user action writes it, so the host can stop forcing later.)
            const configTheme = this.config.theme;
            const override = (configTheme === 'dark' || configTheme === 'light') ? configTheme : null;
            this.theme = override || stored || 'auto';
            this._updateThemeClass();

            // Listen to system preference when theme is 'auto'
            if (this._themeMediaQuery) {
                this._themeMediaQuery.removeEventListener('change', this._themeMediaHandler);
                this._themeMediaQuery = null;
            }
            if (this.theme === 'auto' && window.matchMedia) {
                const mq = window.matchMedia('(prefers-color-scheme: dark)');
                this._themeMediaHandler = () => { this._updateThemeClass(); };
                mq.addEventListener('change', this._themeMediaHandler);
                this._themeMediaQuery = mq;
            }
        },

        // Close
        closeManager() {
            this.postMessage('FM_CLOSE', {});
        },

        // Utility
        // Activity log (audit) — decode the JWT payload client-side (cosmetic only;
        // the server enforces the 'audit' permission) to know whether to show it.
        // Pick the disk(s) to open from what the host asked for AND what the token allows.
        // Hosts and adapters (SDK, React, Vue) send disk 'local' / disks ['local'] when the
        // integrator passes nothing, and `?token=` alone implied 'local' too, so a token
        // scoped to e.g. ['r2'] opened on 'local' and got "Access denied to this storage
        // disk". A requested disk the token does not grant would be refused by the server
        // anyway, so fall back to the token's first disk. An opaque/claim-less token keeps
        // the request as is (the server's default is ['local']).
        _resolveDisks(requestedDisk, requestedList) {
            const own = this._tokenPayload().disks;
            const asked = Array.isArray(requestedList) ? requestedList.filter(Boolean) : [];
            if (!Array.isArray(own) || !own.length) {
                const list = asked.length ? asked : ['local'];
                return { disk: requestedDisk || list[0], disks: list };
            }
            let list = asked.filter(d => own.includes(d));
            if (!list.length) list = own.slice();
            const disk = (requestedDisk && own.includes(requestedDisk)) ? requestedDisk : list[0];
            if (!list.includes(disk)) list.unshift(disk);
            return { disk, disks: list };
        },
        _tokenPayload() {
            if (_tokenPayloadCache.token === this.token) return _tokenPayloadCache.payload;
            const payload = Object.freeze(this._decodeTokenPayload());
            _tokenPayloadCache.token = this.token;
            _tokenPayloadCache.payload = payload;
            return payload;
        },

        _decodeTokenPayload() {
            try {
                const seg = (this.token || '').split('.')[1] || '';
                const b64 = seg.replace(/-/g, '+').replace(/_/g, '/');
                const pad = b64.length % 4 ? '='.repeat(4 - (b64.length % 4)) : '';
                // atob() yields one char per byte; decode as UTF-8 (Node/jose emit raw UTF-8).
                const bin = atob(b64 + pad);
                const bytes = Uint8Array.from(bin, (c) => c.charCodeAt(0));
                return JSON.parse(new TextDecoder().decode(bytes)) || {};
            } catch (_) {
                return {};
            }
        },

        get canAudit() {
            const perms = this._tokenPayload().perms;
            return Array.isArray(perms) && perms.includes('audit');
        },

        // Inline video/audio preview is on unless the token disables it.
        get mediaPreviewEnabled() {
            const v = this._tokenPayload().media_preview;
            return v === undefined ? true : !!v;
        },

        // TTL (seconds) used when re-presigning an expiring media URL. Falls back
        // to 2h when the token doesn't set preview_url_ttl.
        get previewUrlTtl() {
            const t = parseInt(this._tokenPayload().preview_url_ttl, 10);
            return (t && t > 0) ? t : 7200;
        },

        // Max file size (MB) eligible for inline media preview; larger files show
        // a download placeholder instead. Falls back to 500MB.
        get maxPreviewMb() {
            const m = parseInt(this._tokenPayload().max_preview_mb, 10);
            return (m && m > 0) ? m : 500;
        },

        // True when a media file is too big to preview inline (size known + over cap).
        mediaTooLarge(file) {
            if (!file || !file.size) return false;
            return file.size > this.maxPreviewMb * 1024 * 1024;
        },

        async openActivity() {
            this.showActivity = true;
            this.activityError = '';
            await this.loadActivity();
        },

        async loadActivity() {
            this.activityLoading = true;
            this.activityError = '';
            try {
                const q = new URLSearchParams({ limit: '200' });
                const f = this.activityFilter;
                if (f.action) q.set('action', f.action);
                if (f.path) q.set('path', f.path);
                if (f.from) { const t = Date.parse(f.from); if (!isNaN(t)) q.set('from', String(Math.floor(t / 1000))); }
                if (f.to) { const t = Date.parse(f.to); if (!isNaN(t)) q.set('to', String(Math.floor(t / 1000))); }
                const data = await this.api('GET', '/api/fm/audit?' + q.toString());
                this.activityEntries = Array.isArray(data) ? data : [];
            } catch (e) {
                this.activityError = e.message || this.t('error.generic');
                this.activityEntries = [];
            } finally {
                this.activityLoading = false;
            }
        },

        closeActivity() {
            this.showActivity = false;
        },

        async openComplianceScorecard() {
            this.showComplianceScorecard = true;
            this.complianceError = '';
            await this.loadComplianceScorecard();
        },

        async loadComplianceScorecard() {
            this.complianceLoading = true;
            this.complianceError = '';
            try {
                const data = await this.api('GET', '/api/fm/compliance/scorecard');
                this.complianceData = data || null;
            } catch (e) {
                this.complianceError = e.message || this.t('error.generic');
                this.complianceData = null;
            } finally {
                this.complianceLoading = false;
            }
        },

        closeComplianceScorecard() {
            this.showComplianceScorecard = false;
        },

        // Localised label for a compliance item id (virus_scan/c2pa/…). Falls
        // back to the raw id so a new server-side row never shows blank.
        complianceItemLabel(id) {
            const k = 'compliance.item.' + id;
            const v = this.t(k);
            return v === k ? id : v;
        },

        // Localised reason string for an `off`/`locked` row's `why_not` code.
        complianceReasonLabel(whyNot) {
            if (!whyNot) return '';
            const k = 'compliance.reason_' + whyNot;
            const v = this.t(k);
            return v === k ? whyNot : v;
        },

        async copyComplianceSnippet(snippet) {
            if (!snippet) return;
            await this._copyText(snippet);
        },

        // Bucket Doctor — diagnose the current disk's backend (write perm gated
        // server-side; the button is shown when the token can write).
        get canDiagnose() {
            const perms = this._tokenPayload().perms;
            return Array.isArray(perms) && perms.includes('write');
        },

        async openDoctor() {
            this.showDoctor = true;
            this.doctorReport = null;
            this.doctorError = '';
            this.aiTestResult = null; // never auto-runs: every AI test is a paid provider call
            await this.loadDoctor();
        },

        // Localised label for a doctor check id (reachability/write/…); the raw id
        // is the fallback when a translation is missing. The check `message`/`fix`
        // stay in English (they carry the provider's own technical/AWS detail).
        doctorLabel(id) {
            const k = 'doctor.check.' + id;
            const v = this.t(k);
            return v === k ? id : v;
        },
        // Localised label for an audit action code (upload/rename/chmod/…). Falls
        // back to the raw code so a new server action never shows blank.
        auditActionLabel(action) {
            if (!action) return '—';
            const k = 'audit.action.' + action;
            const v = this.t(k);
            return v === k ? action : v;
        },

        async loadDoctor() {
            this.doctorLoading = true;
            this.doctorError = '';
            try {
                const data = await this.api('GET', '/api/fm/disk/doctor?disk=' + encodeURIComponent(this.currentDisk));
                this.doctorReport = data || null;
            } catch (e) {
                this.doctorError = e.message || this.t('error.generic');
                this.doctorReport = null;
            } finally {
                this.doctorLoading = false;
            }
        },

        // Manual AI connection test (one tiny real vision call, 2/min server-side).
        // A failed test is HTTP 200 with ok:false; only the gate itself throws.
        async runAiTest() {
            if (this.aiTesting) return;
            this.aiTesting = true;
            this.aiTestResult = null;
            try {
                this.aiTestResult = await this.api('POST', '/api/fm/ai/test', { disk: this.currentDisk });
            } catch (e) {
                this.aiTestResult = { ok: false, code: null, message: e.message || this.t('error.generic') };
            } finally {
                this.aiTesting = false;
            }
        },

        // Localised line for an AI test failure: the error.<code> headline.
        aiTestMessage(r) {
            if (!r || r.ok) return '';
            const k = 'error.' + r.code;
            const v = r.code ? this.t(k, r.params || {}) : '';
            return v && v !== k ? v : (r.message || this.t('error.generic'));
        },

        // Localised fix hint by code. The "model not found" hint that depends on the
        // default model (none, or the failing one) is server-written English: keep it.
        aiTestHint(r) {
            if (!r || r.ok || !r.code) return '';
            const p = r.params || {};
            const generic = r.code === 'ai_model_not_found'
                && (p.reason === 'api_version' || !p.default_model || p.model === p.default_model);
            const k = 'ai_test.hint.' + r.code;
            const v = generic ? k : this.t(k, p);
            return v !== k ? v : (r.hint || '');
        },

        closeDoctor() {
            this.showDoctor = false;
        },

        async _copyText(text) {
            try {
                await navigator.clipboard.writeText(text);
            } catch (_) {
                const ta = document.createElement('textarea');
                ta.value = text;
                document.body.appendChild(ta);
                ta.select();
                document.execCommand('copy');
                document.body.removeChild(ta);
            }
            this.showToast(this.t('copy.copied'), 'success');
        },

        // Trash (soft-delete) — gated by the 'delete' permission.
        get canManageTrash() {
            const perms = this._tokenPayload().perms;
            return Array.isArray(perms) && perms.includes('delete');
        },

        // ── Import from URL ─────────────────────────────────────────────────
        get canImport() {
            return !!this._tokenPayload().allow_url_import;
        },

        openUrlImport() {
            this.urlImportUrl = '';
            this.urlImportError = '';
            this.urlImportResult = null;
            this.urlImportState = 'input';
            this.showUrlImport = true;
            this.$nextTick(() => { try { this.$refs.urlImportInput?.focus(); } catch (e) {} });
        },
        closeUrlImport() { this.showUrlImport = false; },

        async importUrl() {
            const url = (this.urlImportUrl || '').trim();
            if (!url || this.urlImportState === 'importing') return;
            // allowedTypes in picker mode: judge by the URL's file extension when it has one.
            let importName = '';
            try { importName = decodeURIComponent(new URL(url).pathname.split('/').pop() || ''); } catch (e) { /* server validates the URL */ }
            if (this._typeExt(importName) && !this._typeAllowed({ name: importName, type: 'file' })) {
                this.urlImportState = 'error';
                this.urlImportError = this.t('error.type_not_allowed', { name: importName });
                return;
            }
            this.urlImportState = 'importing';
            this.urlImportError = '';
            try {
                const res = await this.api('POST', '/api/fm/import-url', {
                    disk: this.currentDisk,
                    path: this.currentPath,
                    url: url
                });
                this.urlImportResult = res;
                this.urlImportState = 'success';
                this.showToast(this.t('import.success'), 'success');
                this.postMessage('FM_EVENT', { event: 'import:done', key: res && res.key });
                this.loadFiles();
                this.loadQuota();
            } catch (err) {
                this.urlImportState = 'error';
                this.urlImportError = err.message || this.t('error.import_failed');
            }
        },

        async openTrash() {
            this.showTrash = true;
            this.trashError = '';
            await this.loadTrash();
        },

        async loadTrash() {
            this.trashLoading = true;
            this.trashError = '';
            try {
                const data = await this.api('GET', '/api/fm/trash/list?disk=' + encodeURIComponent(this.currentDisk));
                this.trashEntries = Array.isArray(data) ? data : [];
            } catch (e) {
                this.trashError = e.message || this.t('error.generic');
                this.trashEntries = [];
            } finally {
                this.trashLoading = false;
            }
        },

        closeTrash() {
            this.showTrash = false;
        },

        async restoreItem(id) {
            try {
                const r = await this.api('POST', '/api/fm/trash/restore', { disk: this.currentDisk, trash_id: id });
                this.showToast(this.t('trash.restored'), 'success');
                this.postMessage('FM_EVENT', { event: 'restore:done', key: r && r.key });
                await this.loadTrash();
                this.loadFiles();
                this.loadQuota();
            } catch (e) {
                this.showToast(e.message || this.t('error.generic'), 'error', 4000);
            }
        },

        async purgeItem(id) {
            try {
                await this.api('POST', '/api/fm/trash/purge', { disk: this.currentDisk, trash_id: id });
                this.showToast(this.t('trash.purged'), 'success');
                await this.loadTrash();
                this.loadQuota();
            } catch (e) {
                this.showToast(e.message || this.t('error.generic'), 'error', 4000);
            }
        },

        async emptyTrashAll() {
            try {
                await this.api('POST', '/api/fm/trash/empty', { disk: this.currentDisk });
                this.showToast(this.t('trash.emptied'), 'success');
                await this.loadTrash();
                this.loadQuota();
            } catch (e) {
                this.showToast(e.message || this.t('error.generic'), 'error', 4000);
            }
        },

        // ── Version history (paid `versioning` module) ────────────────────────
        showVersions: false,
        versionTarget: null,        // the file the panel was opened for
        versionEntries: [],
        versionsLoading: false,
        versionsError: '',
        versionsErrorCode: '',

        openVersionHistory(item) {
            if (!item || item.type === 'dir') return;
            this.versionTarget = item;
            this.showVersions = true;
            this.versionsError = '';
            this.versionsErrorCode = '';
            this.loadVersions();
        },

        closeVersions() {
            this.showVersions = false;
        },

        async loadVersions() {
            if (!this.versionTarget) return;
            this.versionsLoading = true;
            this.versionsError = '';
            this.versionsErrorCode = '';
            try {
                const data = await this.api('GET', '/api/fm/versions?disk=' + encodeURIComponent(this.currentDisk)
                    + '&path=' + encodeURIComponent(this.versionTarget.key));
                this.versionEntries = Array.isArray(data.versions) ? data.versions : [];
            } catch (e) {
                this.versionEntries = [];
                this.versionsError = e.message || this.t('error.generic');
                this.versionsErrorCode = e.code || '';
            } finally {
                this.versionsLoading = false;
            }
        },

        async restoreVersion(id) {
            if (!this.versionTarget) return;
            if (!window.confirm(this.t('versions.restore_confirm'))) return;
            try {
                await this.api('POST', '/api/fm/versions/restore', {
                    disk: this.currentDisk, path: this.versionTarget.key, version_id: id,
                });
                this.showToast(this.t('versions.restored'), 'success');
                this.postMessage('FM_EVENT', { event: 'version:restored', key: this.versionTarget.key, version_id: id });
                await this.loadVersions();
                this.loadFiles();
            } catch (e) {
                this.showToast(e.message || this.t('error.generic'), 'error', 4000);
            }
        },

        get versionsErrorIsInstall() { return this._isInstallError(this.versionsErrorCode); },

        // ── AI Vision (paid `ai` module: bg-remove / upscale / smart-crop) ────
        // Paid `ai` module; gated the same way as every other paid module.
        showAiVision: false,
        aiVisionTarget: null,       // the file the panel was opened for
        aiVisionBusyOp: '',         // '' | 'bg_remove' | 'upscale' | 'smart_crop'
        aiVisionError: '',
        aiVisionErrorCode: '',
        aiVisionResultPath: '',     // path of the last successfully produced file

        // Raster-only, matches ImageOptimizer::isImage() server-side exactly
        // (no svg — /api/fm/ai-vision would 415 not_image on it).
        canAiVisionFile(file) {
            return this.aiVisionGate === 'on' && this._hasPerm('write') && !!file && file.type !== 'dir'
                && ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp'].includes(this._fileExt(file));
        },

        openAiVision(item) {
            if (!this.canAiVisionFile(item)) return;
            this.aiVisionTarget = item;
            this.showAiVision = true;
            this.aiVisionError = '';
            this.aiVisionErrorCode = '';
            this.aiVisionResultPath = '';
        },

        closeAiVision() {
            this.showAiVision = false;
        },

        async runAiVision(op) {
            if (!this.aiVisionTarget || this.aiVisionBusyOp) return;
            this.aiVisionBusyOp = op;
            this.aiVisionError = '';
            this.aiVisionErrorCode = '';
            this.aiVisionResultPath = '';
            try {
                const data = await this.api('POST', '/api/fm/ai-vision', {
                    disk: this.currentDisk, path: this.aiVisionTarget.key, op,
                });
                this.aiVisionResultPath = data.path || '';
                this.showToast(this.t('aivision.done'), 'success');
                this.postMessage('FM_EVENT', { event: 'aivision:done', key: this.aiVisionTarget.key, op, result: this.aiVisionResultPath });
                this.loadFiles();
            } catch (e) {
                this.aiVisionError = e.message || this.t('error.generic');
                this.aiVisionErrorCode = e.code || '';
            } finally {
                this.aiVisionBusyOp = '';
            }
        },

        get aiVisionErrorIsInstall() { return this._isInstallError(this.aiVisionErrorCode); },

        // ── OCR (paid `ocr` module: extract text from an image) ────────────────
        // Same three-state proGate + per-file surfacing as AI Vision. The server
        // runs tesseract on raster images only, so the UI offers it for those.
        showOcr: false,
        ocrTarget: null,
        ocrLang: 'eng',
        ocrBusy: false,
        ocrSaving: false,
        ocrText: null,              // null = not run yet; '' = ran, found no text
        ocrError: '',
        ocrErrorCode: '',
        // Tesseract language packs most installs ship (`eng` always). The server
        // sanitizes the value, so an uninstalled pack fails cleanly, not unsafely.
        ocrLanguages: ['eng', 'vie', 'fra', 'deu', 'spa', 'por', 'ita', 'nld', 'tur', 'rus', 'ara', 'hin', 'tha', 'jpn', 'kor', 'chi_sim'],

        canOcrFile(file) {
            return this.ocrGate === 'on' && this._hasPerm('write') && !!file && file.type !== 'dir'
                && ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'tif', 'tiff'].includes(this._fileExt(file));
        },

        openOcr(item) {
            if (!this.canOcrFile(item)) return;
            this.ocrTarget = item;
            this.ocrText = null;
            this.ocrError = '';
            this.ocrErrorCode = '';
            this.showOcr = true;
        },

        closeOcr() { this.showOcr = false; },

        async runOcr() {
            if (!this.ocrTarget || this.ocrBusy) return;
            this.ocrBusy = true;
            this.ocrError = '';
            this.ocrErrorCode = '';
            try {
                const data = await this.api('POST', '/api/fm/ocr', {
                    disk: this.currentDisk, path: this.ocrTarget.key, lang: this.ocrLang,
                });
                this.ocrText = (data && typeof data.text === 'string') ? data.text.trim() : '';
                this.postMessage('FM_EVENT', { event: 'ocr:done', key: this.ocrTarget.key, chars: this.ocrText.length });
            } catch (e) {
                this.ocrError = e.message || this.t('error.generic');
                this.ocrErrorCode = e.code || '';
            } finally {
                this.ocrBusy = false;
            }
        },

        async copyOcrText() {
            try {
                await navigator.clipboard.writeText(this.ocrText || '');
                this.showToast(this.t('ocr.copied'), 'success');
            } catch (_) {
                this.showToast(this.t('error.generic'), 'error');
            }
        },

        // Keep the extracted text WITH the file so search finds the image by its
        // words. Sends the other metadata fields unchanged — PUT /metadata
        // replaces all four, so omitting one would wipe it.
        async saveOcrAsCaption() {
            if (!this.ocrTarget || !this.ocrText || this.ocrSaving) return;
            this.ocrSaving = true;
            const m = this.ocrTarget.meta || {};
            const caption = this.ocrText.slice(0, 4000);
            try {
                await this.api('PUT', '/api/fm/metadata', {
                    disk: this.currentDisk, key: this.ocrTarget.key,
                    title: m.title ?? null, alt_text: m.alt_text ?? null, tags: m.tags ?? null, caption,
                });
                this.ocrTarget.meta = { ...m, caption };
                if (this.detailFile && this.detailFile.key === this.ocrTarget.key) {
                    this.detailFile.meta = { ...m, caption };
                    this.metaForm = { ...this.metaForm, caption };
                }
                this.showToast(this.t('ocr.saved'), 'success');
            } catch (e) {
                this.showToast(e.message || this.t('error.generic'), 'error', 4000);
            } finally {
                this.ocrSaving = false;
            }
        },

        get ocrErrorIsInstall() { return this._isInstallError(this.ocrErrorCode); },

        // ── Virus scan (paid `virus` module) ──────────────────────────────────
        // Uploads are scanned server-side automatically when the token carries
        // allow_virus_scan (fail-closed — see FileManager::assertNoVirus()); this
        // adds an on-demand "scan now" for files already stored (uploaded before
        // scanning was on, or via a direct-to-bucket path no scan covers).
        showVirusScan: false,
        virusTarget: null,
        virusBusy: false,
        virusResult: null,          // { clean, threat, scanned_at }
        virusError: '',
        virusErrorCode: '',

        // Effective per-file upload cap shown in the drop zone: the boot/URL maxUploadMb,
        // else the token's max_upload claim (what the server enforces), else the 10 MB default.
        get uploadMaxLabel() {
            const c = this.config && this.config.maxUploadMb;
            const t = parseInt(this._tokenPayload().max_upload, 10);
            return ((c > 0 ? c : (t > 0 ? t : 10))) + 'MB';
        },

        get uploadsAreScanned() { return this.tokenAllows('allow_virus_scan', false); },

        canVirusScanFile(file) {
            return this.virusGate === 'on' && this._hasPerm('read') && !!file && file.type !== 'dir';
        },

        openVirusScan(item) {
            if (!this.canVirusScanFile(item)) return;
            this.virusTarget = item;
            this.virusResult = null;
            this.virusError = '';
            this.virusErrorCode = '';
            this.showVirusScan = true;
            this.runVirusScan();
        },

        closeVirusScan() { this.showVirusScan = false; },

        async runVirusScan() {
            if (!this.virusTarget || this.virusBusy) return;
            this.virusBusy = true;
            this.virusResult = null;
            this.virusError = '';
            this.virusErrorCode = '';
            try {
                this.virusResult = await this.api('POST', '/api/fm/virus/scan', {
                    disk: this.currentDisk, path: this.virusTarget.key,
                });
                this.postMessage('FM_EVENT', {
                    event: 'virus:scanned', key: this.virusTarget.key,
                    clean: !!(this.virusResult && this.virusResult.clean),
                });
            } catch (e) {
                this.virusError = e.message || this.t('error.generic');
                this.virusErrorCode = e.code || '';
            } finally {
                this.virusBusy = false;
            }
        },

        get virusErrorIsInstall() { return this._isInstallError(this.virusErrorCode); },

        // ── Backup (paid `backup` module: sync a folder to another disk) ──────
        showBackup: false,
        backupTarget: null,         // the folder item ({ key: '' } = disk root)
        backupTo: '',
        backupOverwrite: false,
        backupBusy: false,
        backupResult: null,         // { copied, skipped, errors, bytes, truncated, … }
        backupError: '',
        backupErrorCode: '',

        // Destination choices = the token's OWN disks (the server re-checks), minus
        // the current one. Falls back to the configured list when the token is opaque.
        get backupDisks() {
            const own = this._tokenPayload().disks;
            const list = Array.isArray(own) && own.length ? own : ((this.config && this.config.disks) || []);
            return list.filter(d => d !== this.currentDisk);
        },

        canBackupFolder(item) {
            return this.backupGate === 'on' && this._hasPerm('read') && this._hasPerm('write')
                && !!item && item.type === 'dir' && this.backupDisks.length > 0;
        },

        openBackup(item) {
            if (!this.canBackupFolder(item)) return;
            this.backupTarget = item;
            this.backupTo = this.backupDisks[0] || '';
            this.backupOverwrite = false;
            this.backupResult = null;
            this.backupError = '';
            this.backupErrorCode = '';
            this.showBackup = true;
        },

        closeBackup() { this.showBackup = false; },

        async runBackup() {
            if (!this.backupTarget || !this.backupTo || this.backupBusy) return;
            this.backupBusy = true;
            this.backupResult = null;
            this.backupError = '';
            this.backupErrorCode = '';
            try {
                this.backupResult = await this.api('POST', '/api/fm/backup', {
                    from_disk: this.currentDisk, to_disk: this.backupTo,
                    path: this.backupTarget.key || '', overwrite: this.backupOverwrite,
                });
                this.postMessage('FM_EVENT', { event: 'backup:done', key: this.backupTarget.key, to: this.backupTo, result: this.backupResult });
            } catch (e) {
                this.backupError = e.message || this.t('error.generic');
                this.backupErrorCode = e.code || '';
            } finally {
                this.backupBusy = false;
            }
        },

        get backupErrorIsInstall() { return this._isInstallError(this.backupErrorCode); },

        // ── Legal hold (paid `legal-hold` module: place/release) ───────────────
        // Enforcement (blocking delete/trash/rename/move on a held path) is
        // free/core and already runs server-side without any of this UI; see
        // FileManager::assertNoActiveHold(). This is only the admin-facing
        // place/release surface, gated by canLegalHoldFile() (`audit` perm).
        showLegalHold: false,
        legalHoldTarget: null,   // the file/folder the panel was opened for
        legalHoldMode: 'view',   // 'view' | 'place' | 'release'
        legalHoldReason: '',
        legalHoldBusy: false,
        legalHoldError: '',
        legalHoldErrorCode: '',

        openLegalHold(item) {
            if (!this.canLegalHoldFile(item)) return;
            this.legalHoldTarget = item;
            this.legalHoldMode = 'view';
            this.legalHoldReason = '';
            this.legalHoldError = '';
            this.legalHoldErrorCode = '';
            this.showLegalHold = true;
        },

        closeLegalHold() {
            this.showLegalHold = false;
        },

        startPlaceLegalHold() {
            this.legalHoldMode = 'place';
            this.legalHoldReason = '';
            this.legalHoldError = '';
            this.legalHoldErrorCode = '';
        },

        startReleaseLegalHold() {
            this.legalHoldMode = 'release';
            this.legalHoldReason = '';
            this.legalHoldError = '';
            this.legalHoldErrorCode = '';
        },

        cancelLegalHoldForm() {
            this.legalHoldMode = 'view';
            this.legalHoldError = '';
            this.legalHoldErrorCode = '';
        },

        async placeLegalHold() {
            if (!this.legalHoldTarget || this.legalHoldBusy || !this.legalHoldReason.trim()) return;
            this.legalHoldBusy = true;
            this.legalHoldError = '';
            this.legalHoldErrorCode = '';
            try {
                const data = await this.api('POST', '/api/fm/hold', {
                    disk: this.currentDisk, path: this.legalHoldTarget.key, reason: this.legalHoldReason.trim(),
                });
                Object.assign(this.legalHoldTarget, {
                    on_hold: true, hold_id: data.hold_id, hold_reason: data.reason,
                    hold_placed_by: data.placed_by, hold_placed_at: data.placed_at,
                });
                this.legalHoldMode = 'view';
                this.showToast(this.t('legal_hold.placed'), 'success');
                this.postMessage('FM_EVENT', { event: 'legal_hold:placed', key: this.legalHoldTarget.key, hold_id: data.hold_id });
                this.loadFiles();
            } catch (e) {
                this.legalHoldError = e.message || this.t('error.generic');
                this.legalHoldErrorCode = e.code || '';
            } finally {
                this.legalHoldBusy = false;
            }
        },

        async releaseLegalHold() {
            if (!this.legalHoldTarget || !this.legalHoldTarget.hold_id || this.legalHoldBusy || !this.legalHoldReason.trim()) return;
            this.legalHoldBusy = true;
            this.legalHoldError = '';
            this.legalHoldErrorCode = '';
            try {
                await this.api('POST', '/api/fm/hold/release', {
                    disk: this.currentDisk, hold_id: this.legalHoldTarget.hold_id, reason: this.legalHoldReason.trim(),
                });
                Object.assign(this.legalHoldTarget, {
                    on_hold: false, hold_id: null, hold_reason: null, hold_placed_by: null, hold_placed_at: null,
                });
                this.legalHoldMode = 'view';
                this.showToast(this.t('legal_hold.released'), 'success');
                this.postMessage('FM_EVENT', { event: 'legal_hold:released', key: this.legalHoldTarget.key });
                this.loadFiles();
            } catch (e) {
                this.legalHoldError = e.message || this.t('error.generic');
                this.legalHoldErrorCode = e.code || '';
            } finally {
                this.legalHoldBusy = false;
            }
        },

        get legalHoldErrorIsInstall() { return this._isInstallError(this.legalHoldErrorCode); },

        formatSize(bytes) {
            if (!bytes) return '0 B';
            const units = ['B', 'KB', 'MB', 'GB'];
            let i = 0;
            let size = bytes;
            while (size >= 1024 && i < units.length - 1) {
                size /= 1024;
                i++;
            }
            return size.toFixed(i === 0 ? 0 : 1) + ' ' + units[i];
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
            const arr = this.files.filter(f => {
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
            const arr = q ? this.folders.filter(f => {
                const name = (f.name != null && f.name !== '') ? String(f.name) : '';
                if (name.toLowerCase().includes(q)) return true;
                if (f.key && String(f.key).toLowerCase().includes(q)) return true;
                return false;
            }) : this.folders.slice();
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

        // Quota
        quotaInfo: null,
        quotaPercent: 0,
        quotaLabel: '',
        quotaSupported: true, // false on SFTP (no cheap recursive usage scan)

        // Usage dashboard
        showUsage: false,
        usageInfo: null,
        usageLoading: false,
        usageError: '',
        _usageRefreshAt: 0,

        // Commercial edition / license status (server-wide; free core → edition:free)
        licenseInfo: null,

        // ── Integrity tools (audit-export module) ──────────────────────────────
        fixityBusy: false,
        fixityResult: null,
        fixityError: '',
        chainBusy: false,
        chainResult: null,
        chainError: '',

        // /audit/verify is per-DISK, so the server only serves an unscoped token.
        get canVerifyChain() {
            return this.auditExportGate === 'on' && String(this._tokenPayload().prefix || '').replace(/\//g, '') === '';
        },

        async runFixity() {
            if (this.fixityBusy) return;
            this.fixityBusy = true;
            this.fixityError = '';
            try {
                this.fixityResult = await this.api('POST', '/api/fm/fixity/check', { disk: this.currentDisk });
                this.loadActivity();
            } catch (e) {
                this.fixityResult = null;
                this.fixityError = e.message || this.t('error.generic');
            } finally {
                this.fixityBusy = false;
            }
        },

        async verifyChain() {
            if (this.chainBusy) return;
            this.chainBusy = true;
            this.chainError = '';
            try {
                this.chainResult = await this.api('GET', '/api/fm/audit/verify?disk=' + encodeURIComponent(this.currentDisk));
            } catch (e) {
                this.chainResult = null;
                this.chainError = e.message || this.t('error.generic');
            } finally {
                this.chainBusy = false;
            }
        },

        // ── Retention rules (legal-hold module) ────────────────────────────────
        showRetention: false,
        retentionBusy: false,
        retentionMode: '',          // 'preview' | 'apply'
        retentionResult: null,
        retentionError: '',
        retentionErrorCode: '',

        get retentionRules() {
            const r = this._tokenPayload().retention_rules;
            return Array.isArray(r) ? r : [];
        },
        get canRetention() {
            return this.legalHoldGate === 'on' && this._hasPerm('delete') && this.retentionRules.length > 0;
        },
        openRetention() {
            this.retentionResult = null;
            this.retentionError = '';
            this.retentionErrorCode = '';
            this.showRetention = true;
        },
        closeRetention() { this.showRetention = false; },
        // Items the sweep would act on: held files are listed but never touched.
        get retentionActionable() {
            const items = this.retentionResult && this.retentionResult.items;
            return items ? items.filter(it => it.result !== 'held').length : 0;
        },

        // Apply only after a preview, and confirm — it trashes/deletes in bulk.
        async runRetention(dryRun) {
            if (this.retentionBusy) return;
            if (!dryRun && !window.confirm(this.t('retention.confirm', { count: this.retentionActionable }))) return;
            this.retentionBusy = true;
            this.retentionMode = dryRun ? 'preview' : 'apply';
            this.retentionError = '';
            this.retentionErrorCode = '';
            try {
                this.retentionResult = await this.api('POST', '/api/fm/retention/run', { disk: this.currentDisk, dry_run: dryRun });
                if (!dryRun) {
                    this.loadFiles();
                    this.postMessage('FM_EVENT', { event: 'retention:applied', acted: this.retentionResult.acted });
                }
            } catch (e) {
                this.retentionError = e.message || this.t('error.generic');
                this.retentionErrorCode = e.code || '';
            } finally {
                this.retentionBusy = false;
            }
        },
        get retentionErrorIsInstall() { return this._isInstallError(this.retentionErrorCode); },

        // ── Duplicate finder (usage dashboard) ─────────────────────────────────
        dupes: null,            // { groups, total_wasted, scanned_files, truncated }
        dupesBusy: false,
        dupesError: '',

        async findDuplicates() {
            if (this.dupesBusy) return;
            this.dupesBusy = true;
            this.dupesError = '';
            try {
                this.dupes = await this.api('GET', '/api/fm/duplicates?disk=' + encodeURIComponent(this.currentDisk));
            } catch (e) {
                this.dupesError = e.message || this.t('error.generic');
            } finally {
                this.dupesBusy = false;
            }
        },

        // Soft-delete one copy (restorable from Trash). The last copy of a group is
        // never offered — the button hides once a group is down to one file.
        async trashDuplicate(group, file) {
            if (!group || group.files.length < 2) return;
            try {
                await this.api('POST', '/api/fm/trash', { disk: this.currentDisk, path: file.key });
                group.files = group.files.filter(f => f.key !== file.key);
                group.count = group.files.length;
                this.dupes.total_wasted = Math.max(0, this.dupes.total_wasted - group.size);
                if (group.files.length < 2) {
                    this.dupes.groups = this.dupes.groups.filter(g => g !== group);
                }
                this.showToast(this.t('usage.dupes_trashed'), 'success');
                this.postMessage('FM_EVENT', { event: 'trash:done', key: file.key });
                this.loadFiles();
            } catch (e) {
                this.showToast(e.message || this.t('error.generic'), 'error', 4000);
            }
        },

        async openUsage() {
            this.showUsage = true;
            this.dupes = null;          // per-disk result; recomputed on demand
            this.dupesError = '';
            // License status is standalone-admin-only (see licenseBadgeVisible below) —
            // an embedded end-customer must never trigger the license fetch just by
            // opening the usage dashboard, or the badge would leak into their session.
            const tasks = [this.loadUsage()];
            if (window.parent === window) tasks.push(this.loadLicense());
            if (this.canSeeLicensePanel) tasks.push(this.loadLicenseStatus());
            await Promise.all(tasks);
        },

        // Operator licence panel (GET /license/status): per paid module, the step still
        // missing. The server only answers the `audit` permission with an unscoped token,
        // and the UI asks only then, so a tenant or embedded end user never sees it.
        licenseStatus: null,
        get canSeeLicensePanel() {
            return this.canAudit && String(this._tokenPayload().prefix || '').replace(/\//g, '') === '';
        },
        async loadLicenseStatus() {
            if (!this.canSeeLicensePanel) return;
            try {
                const data = await this.api('GET', '/api/fm/license/status');
                this.licenseStatus = data && Array.isArray(data.modules) ? data : null;
            } catch (_) {
                this.licenseStatus = null;   // WordPress has no such route; an older proxy neither
            }
        },
        licenseHint(m) {
            if (m.next === 'key') return 'fluxfiles activate';
            if (m.next === 'install') return this.t('license.panel.hint.install', { module: m.id });
            if (m.next === 'token') return this.t('license.panel.hint.token', { claim: m.claim || '' });
            if (m.next === 'update') return this.t('license.panel.hint.update', { module: m.id });
            if (m.next === 'core') return this.t('license.panel.hint.core');
            return '';
        },

        _licenseFetched: false,   // a DEFINITIVE answer arrived (not the error fallback)
        _licenseInFlight: null,
        // Paid modules this token turns on but the server cannot serve (not installed /
        // not licensed): their buttons are hidden instead of failing with a licence error
        // in front of an end user. [] until answered, and on any failure (an older proxy
        // without the route keeps today's behaviour). Never carries edition or expiry.
        modulesUnavailable: [],

        /**
         * Fetch the non-sensitive license summary once, for the dashboard banner and
         * the paid-module UI gate.
         *
         * Two things this must not do. It must not pin the error fallback as if it
         * were an answer — a transient failure would otherwise make a genuinely
         * licensed server read as Free for the rest of the session — so only a real
         * response sets `_licenseFetched` and a failure stays retryable. And it must
         * not fan out: proGate() can call this from a render, so concurrent callers
         * share one in-flight promise.
         */
        async loadLicense() {
            if (this._licenseFetched) return;
            if (this._licenseInFlight) return this._licenseInFlight;
            this._licenseInFlight = (async () => {
                try {
                    this.licenseInfo = await this.api('GET', '/api/fm/license');
                    this._licenseFetched = true;
                } catch (_) {
                    // Unknown, not "free": a licensed server whose licence call failed once
                    // must not show locked "Pro" teasers for the rest of the session.
                    this.licenseInfo = { edition: 'free', status: 'free', unknown: true };
                } finally {
                    this._licenseInFlight = null;
                }
            })();
            return this._licenseInFlight;
        },
        /** Once per session, and only when the token enables at least one paid-module UI. */
        async loadModulesUnavailable() {
            const claims = ['allow_share', 'allow_intake', 'allow_versioning', 'allow_ai_vision', 'allow_ocr',
                'allow_virus_scan', 'allow_backup', 'allow_audit_export', 'allow_legal_hold'];
            if (!claims.some(c => this.tokenAllows(c, false))) return;
            try {
                const res = await this.api('GET', '/api/fm/modules/unavailable');
                this.modulesUnavailable = Array.isArray(res && res.unavailable) ? res.unavailable : [];
            } catch (_) {
                this.modulesUnavailable = [];
            }
        },
        // Show a renew/grace nudge only when it actually matters.
        get licenseNeedsAttention() {
            const s = this.licenseInfo && this.licenseInfo.status;
            return s === 'grace' || s === 'expired' || s === 'perpetual';
        },
        // Same conditions as the usage modal's banner (licenseNeedsAttention + the
        // inline active/renew-soon check), surfaced as a toolbar dot. Standalone-only:
        // explicitly re-checked here (not just relied on via callers never populating
        // licenseInfo while framed) so the operator's license/subscription status can
        // never leak to an embedded end-customer, regardless of how licenseInfo got set.
        get licenseBadgeVisible() {
            if (window.parent !== window) return false;
            return this.licenseNeedsAttention
                || (this.licenseInfo && this.licenseInfo.status === 'active'
                    && this.licenseInfo.days_left != null && this.licenseInfo.days_left <= 30);
        },
        closeUsage() { this.showUsage = false; },

        // ══ Share links & Upload portals (paid modules: share / intake) ══════
        //
        // Paid-module UI gate — three states, discriminated by LICENSE, not only by claim.
        //
        //   'on'     claim on               → the full panel (the server still enforces).
        //   'hidden' claim off, but this server IS licensed for the module → render nothing.
        //            The operator has deliberately withheld the feature from this tenant;
        //            advertising it inside their product would sell against them.
        //   'locked' claim off AND the server is unlicensed AND we are NOT framed
        //            (top-level /public/, i.e. the Docker evaluation) AND the token opts in with pro_hints
        //            → a small "Pro" affordance with a docs link.
        //
        // This is NOT the optimize/terminal precedent (claim-gated, invisible when off) and
        // that is on purpose: those are capability toggles whose absence is meant to be
        // invisible; Share/Intake IS the SKU, and an unlicensed server has no paying
        // operator to embarrass. The departure is bounded to the unlicensed, unframed case.
        // Do not "simplify" this to tokenAllows() alone. See fluxfiles-private-docs: design/OPERATOR-SHARE-INTAKE-UI.md §5.1.
        proGate(claim, moduleId) {
            // Order matters: it short-circuits so the common paths cost ZERO extra requests.
            // Claim on: show it, unless the server said it cannot serve this module (then a
            // click would only surface a licence/install error to the end user).
            if (this.tokenAllows(claim, false)) return this.modulesUnavailable.includes(moduleId) ? 'hidden' : 'on';
            if (window.parent !== window) return 'hidden';          // every embedded/adapter path exits here
            if (this.tokenAllows('pro_hints', false) !== true) return 'hidden';  // opt-in (default off since core 1.8.2)
            if (this.licenseInfo === null) {
                // Not known yet: kick the (memoized) fetch and stay hidden for this tick.
                // Alpine re-renders when it resolves, so this settles without a watcher.
                this.loadLicense();
                return 'hidden';
            }
            if (this.licenseInfo.unknown) return 'hidden';           // the licence call failed: advertise nothing
            const mods = Array.isArray(this.licenseInfo.modules) ? this.licenseInfo.modules : [];
            return mods.includes(moduleId) ? 'hidden' : 'locked';
        },
        get shareGate() { return this.proGate('allow_share', 'share'); },
        get intakeGate() { return this.proGate('allow_intake', 'intake'); },
        get versionGate() { return this.proGate('allow_versioning', 'versioning'); },
        // AI Vision (paid module: ai) — no toolbar entry of its own, surfaced
        // per-file (detail panel / context menu / action sheet) like Versioning.
        get aiVisionGate() { return this.proGate('allow_ai_vision', 'ai'); },
        // OCR / Virus / Backup (paid modules) — per-file / per-folder surfacing,
        // same three-state gate as AI Vision.
        get ocrGate() { return this.proGate('allow_ocr', 'ocr'); },
        get virusGate() { return this.proGate('allow_virus_scan', 'virus'); },
        get backupGate() { return this.proGate('allow_backup', 'backup'); },
        // Audit export (paid module: audit-export) — surfaced only inside the
        // Activity Log panel, which is itself gated by canAudit (the `audit` perm).
        // Unlike Share/Intake this has no toolbar entry point of its own, so
        // 'locked' just renders the same Pro-teaser inline instead of a separate button.
        get auditExportGate() { return this.proGate('allow_audit_export', 'audit-export'); },
        // Legal hold (paid module: legal-hold) — enforcement (blocking delete/
        // trash/rename/move on a held path) is free/core and runs regardless of
        // this gate; this only guards the PLACE/RELEASE UI. Visibility of the
        // affordance itself is further limited to the `audit` perm below
        // (canLegalHoldFile), same posture as Audit Export. See
        // fluxfiles-private-docs: design/RETENTION-LEGAL-HOLD-DESIGN.md §8.
        get legalHoldGate() { return this.proGate('allow_legal_hold', 'legal-hold'); },
        // GET /api/fm/audit/export streams a raw NDJSON/CSV file, not the JSON
        // envelope — fetch + blob + a synthetic <a download>, same pattern as
        // downloadZip() (an <a href> navigation can't send the Bearer header, and
        // the JWT must never appear in the URL as a query param either).
        async downloadAuditExport(format) {
            if (this.auditExportBusy) return;
            this.auditExportBusy = true;
            try {
                const q = new URLSearchParams({ format });
                const f = this.activityFilter;
                if (f.action) q.set('action', f.action);
                if (f.path) q.set('path', f.path);
                if (f.from) { const t = Date.parse(f.from); if (!isNaN(t)) q.set('from', String(Math.floor(t / 1000))); }
                if (f.to) { const t = Date.parse(f.to); if (!isNaN(t)) q.set('to', String(Math.floor(t / 1000))); }
                const res = await this.apiRaw('GET', '/api/fm/audit/export?' + q.toString());
                const blob = await res.blob();
                const url = URL.createObjectURL(blob);
                const a = document.createElement('a');
                a.href = url;
                a.download = 'audit-export.' + (format === 'csv' ? 'csv' : 'ndjson');
                document.body.appendChild(a);
                a.click();
                a.remove();
                setTimeout(() => URL.revokeObjectURL(url), 2000);
            } catch (e) {
                this.showToast(e.message || (this.t('audit.export_failed') || 'Audit export failed'), 'error');
            } finally {
                this.auditExportBusy = false;
            }
        },
        // The toolbar entry point exists if EITHER feature is usable or advertisable.
        // Versioning has no toolbar 'on' behavior of its own (it's opened per-file from
        // the detail panel / context menu), but its 'locked' teaser rides the same pill
        // rather than adding a second affordance — see fluxfiles-private-docs: design/OPERATOR-SHARE-INTAKE-UI.md
        // "one affordance per app, not one per file".
        get linksToolbarState() {
            if (this.shareGate === 'on' || this.intakeGate === 'on') return 'on';
            if (this.shareGate === 'locked' || this.intakeGate === 'locked' || this.versionGate === 'locked') return 'locked';
            return 'hidden';
        },
        // Capability preconditions, ANDed with the gate (not part of it):
        // Share needs `read` and a FILE; Intake needs `write` and a FOLDER.
        _hasPerm(p) {
            const perms = this._tokenPayload().perms;
            return Array.isArray(perms) && perms.includes(p);
        },
        get canShareFile() {
            return this.shareGate === 'on' && this._hasPerm('read')
                && !!this.detailFile && this.detailFile.type !== 'dir';
        },
        get canPortalFolder() {
            return this.intakeGate === 'on' && this._hasPerm('write')
                && !!this.detailFile && this.detailFile.type === 'dir';
        },
        get canVersionFile() {
            return this.versionGate === 'on'
                && !!this.detailFile && this.detailFile.type !== 'dir';
        },
        // Legal hold: `audit` perm only (an admin/compliance action, not a
        // general file operation) — files AND folders both, unlike AI Vision.
        // Not gated by legalHoldGate itself: an admin can always SEE an
        // existing hold's detail (free/core visibility, §2); only placing/
        // releasing needs the paid gate, checked separately inside the modal.
        canLegalHoldFile(file) {
            return this._hasPerm('audit') && !!file;
        },
        // Non-sensitive tooltip for everyone; admins (audit perm) get the full
        // reason/placed-by/placed-at detail already present on the item from
        // the free/unconditional /list enrichment (on_hold/hold_id/hold_reason/
        // hold_placed_by/hold_placed_at — fluxfiles-private-docs: design/RETENTION-LEGAL-HOLD-DESIGN.md §4.2).
        holdTooltip(file) {
            if (!file || !file.on_hold) return '';
            if (this._hasPerm('audit') && file.hold_placed_at) {
                return this.t('legal_hold.badge_tooltip_admin', {
                    date: this.formatDate(file.hold_placed_at),
                    name: file.hold_placed_by || '',
                });
            }
            return this.t('legal_hold.badge_tooltip_user');
        },
        // Delete/move-to-trash is blocked server-side on any held item regardless
        // of this — this only disables the button up front so a plain collaborator
        // gets the "why can't I" signal at the point of the attempted action
        // instead of after a failed request (design §8). Bulk selection disables
        // the whole action if ANY selected item is held, rather than silently
        // dropping the held ones and deleting the rest.
        get selectionHasHold() {
            return this.selected.some(f => f && f.on_hold);
        },

        showLocked: false,          // the "Pro" teaser modal (issues no API calls)
        openLocked() { this.showLocked = true; },
        closeLocked() { this.showLocked = false; },

        // ── Create modal (one shell, two configurations) ─────────────────────
        linkModal: null,            // null | 'share' | 'intake'
        linkStage: 'form',          // 'form' | 'done' | 'error'
        linkBusy: false,
        linkError: '',
        linkErrorCode: '',
        linkResult: null,           // { jti, expires, url, has_password }
        linkCopied: false,
        linkTarget: null,           // the file/folder the modal was opened for
        linkForm: { label: '', ttl: 0, password: '', max_downloads: '', max_files: '', max_mb: '', allowed_ext: '' },
        linkFormError: '',          // retryable, in-form validation message (client or 400/403 from the server)
        linkSentTo: '',             // masked client address when the request mail went out (done screen)
        linkSendFailed: false,      // send_now was asked for but the server reported sent:false

        // ── E-mail notices + document requests (create modal) ───────────────
        // Recipients the operator vouched for in the token (`notify_to`, array or comma string).
        get notifyAddrs() {
            const v = this._tokenPayload().notify_to;
            const a = Array.isArray(v) ? v : String(v || '').split(',');
            return a.map((x) => String(x).trim().toLowerCase()).filter(Boolean);
        },
        get notifyDomains() {
            const v = this._tokenPayload().notify_recipient_domains;
            return Array.isArray(v) ? v.map((x) => String(x).trim().toLowerCase()).filter(Boolean) : [];
        },
        get notifyAvailable() { return this.notifyAddrs.length > 0 || this.notifyDomains.length > 0; },
        _isEmail(v) { return /^[^\s@<>,;]+@[^\s@<>,;]+\.[^\s@<>,;]+$/.test(v) && v.length <= 254; },
        _maskEmail(v) {
            const i = String(v).indexOf('@');
            return i < 1 ? '' : String(v).charAt(0) + '***' + String(v).slice(i);
        },
        _notifyFormDefaults() {
            return {
                notifyOn: this.notifyAddrs.length > 0,
                notifyTo: this.notifyAddrs.slice(),
                notifyExtra: '',
                reqOpen: false,
                reqItems: [{ label: '', required: true }],
                reqDue: '',
                reqEmail: '',
                reqSendNow: true,
                reqMessage: '',
            };
        },
        addReqItem() {
            if (this.linkForm.reqItems.length < 20) this.linkForm.reqItems.push({ label: '', required: true });
        },
        removeReqItem(i) {
            this.linkForm.reqItems.splice(i, 1);
            if (!this.linkForm.reqItems.length) this.linkForm.reqItems.push({ label: '', required: true });
        },
        // Returns { body } fragments or { error } — the server stays authoritative.
        _buildNotify() {
            const f = this.linkForm;
            const addrs = this.notifyAddrs;
            if (!this.notifyAvailable) return {};
            if (!f.notifyOn) return addrs.length ? { notify: { enabled: false } } : {};
            const extra = String(f.notifyExtra || '').split(/[,\s;]+/).map((x) => x.trim().toLowerCase()).filter(Boolean);
            if (extra.some((x) => !this._isEmail(x))) return { error: this.t('notify.ui.err_address') };
            const to = f.notifyTo.filter((x) => addrs.includes(x)).concat(extra.filter((x) => !addrs.includes(x)));
            if (!to.length) return { error: this.t('notify.ui.err_none') };
            const all = to.length === addrs.length && addrs.every((x) => to.includes(x));
            if (all) return {};      // the server default
            return { notify: addrs.length ? { to } : { enabled: true, to } };
        },
        _buildRequest(ttl) {
            const f = this.linkForm;
            if (!f.reqOpen) return {};
            const R = (k, p) => this.t('intake.request.' + k, p || {});
            const seen = new Set();
            const items = [];
            for (const it of f.reqItems) {
                const label = String(it.label || '').replace(/[\u0000-\u001f\u007f]/g, '').trim();
                if (!label) continue;
                if (label.length > 80) return { error: R('err_label') };
                const k = label.toLowerCase();
                if (seen.has(k)) return { error: R('err_unique') };
                seen.add(k);
                items.push({ label, required: !!it.required });
            }
            if (!items.length) return { error: R('err_items') };
            if (items.length > 20) return { error: R('err_items') };
            const req = { items };
            if (f.reqDue) {
                const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(f.reqDue);
                if (!m) return { error: R('err_due') };
                const due = Math.floor(new Date(+m[1], +m[2] - 1, +m[3], 23, 59, 59).getTime() / 1000);
                const now = Math.floor(Date.now() / 1000);
                if (due <= now + 3600 || (ttl && due > now + ttl)) return { error: R('err_due') };
                req.due_at = due;
            }
            const email = String(f.reqEmail || '').trim().toLowerCase();
            if (email) {
                if (!this._isEmail(email)) return { error: R('err_email') };
                req.requestee = email;
                if (f.reqSendNow) req.send_now = true;
            }
            const msg = String(f.reqMessage || '').trim();
            if (msg.length > 1000) return { error: R('err_message') };
            if (msg) req.message = msg;
            return { request: req };
        },

        // TTL choices differ per feature; values are seconds and the module clamps anyway.
        get linkTtlChoices() {
            return this.linkModal === 'intake'
                ? [{ k: '24h', v: 86400 }, { k: '7d', v: 604800 }, { k: '30d', v: 2592000 }, { k: '90d', v: 7776000 }]
                : [{ k: '1h', v: 3600 }, { k: '24h', v: 86400 }, { k: '7d', v: 604800 }, { k: '30d', v: 2592000 }];
        },

        openLinkModal(kind) {
            const f = this.detailFile;
            if (!f) return;
            this.linkModal = kind;
            this.linkTarget = f;
            this.linkStage = 'form';
            this.linkBusy = false;
            this.linkError = '';
            this.linkErrorCode = '';
            this.linkResult = null;
            this.linkCopied = false;
            this.linkForm = {
                label: '', password: '', max_downloads: '', max_files: '', max_mb: '', allowed_ext: '',
                ttl: 604800,   // 7d — offered by both choice lists, so the <select> always matches
                ...this._notifyFormDefaults(),
            };
            this.linkFormError = '';
            this.linkSentTo = '';
            this.linkSendFailed = false;
        },

        closeLinkModal() {
            // The token is shown once and never stored, so closing the reveal without a
            // copy loses the link for good — confirm rather than silently discard it.
            if (this.linkStage === 'done' && !this.linkCopied && this.linkResult && this.linkResult.url) {
                if (!window.confirm(this.t('links.close_confirm'))) return;
            }
            this.linkModal = null;
            this.linkResult = null;      // drop the one-shot token/url from memory
            this.linkTarget = null;
        },

        async submitLink() {
            if (this.linkBusy) return;   // a double click must never mint two live links
            this.linkBusy = true;
            this.linkError = '';
            this.linkErrorCode = '';
            const kind = this.linkModal;
            const num = (v) => {
                const n = parseInt(v, 10);
                return Number.isFinite(n) && n > 0 ? n : undefined;
            };
            // The key goes out exactly as list() returned it (prefix-relative); the
            // modules re-scope it. The UI never builds an absolute path.
            const body = { disk: this.currentDisk, path: this.linkTarget ? this.linkTarget.key : '' };
            if (this.linkForm.label) body.label = this.linkForm.label;
            if (this.linkForm.ttl) body.ttl = this.linkForm.ttl;
            if (this.linkForm.password) body.password = this.linkForm.password;   // POST body only, never a query string
            if (kind === 'share') {
                const md = num(this.linkForm.max_downloads); if (md) body.max_downloads = md;
            } else {
                const mf = num(this.linkForm.max_files); if (mf) body.max_files = mf;
                const mm = num(this.linkForm.max_mb); if (mm) body.max_mb = mm;
                const ext = String(this.linkForm.allowed_ext || '')
                    .split(/[,\s]+/).map((s) => s.trim().toLowerCase()).filter(Boolean);
                if (ext.length) body.allowed_ext = ext;
            }
            this.linkFormError = '';
            const nt = this._buildNotify();
            const rq = kind === 'intake' ? this._buildRequest(parseInt(this.linkForm.ttl, 10) || 0) : {};
            if (nt.error || rq.error) {
                this.linkFormError = nt.error || rq.error;
                this.linkBusy = false;
                return;
            }
            if (nt.notify) body.notify = nt.notify;
            if (rq.request) body.request = rq.request;
            try {
                const res = await this.api('POST', kind === 'share' ? '/api/fm/share' : '/api/fm/intake', body);
                this.linkResult = res || {};
                this.linkSentTo = (rq.request && rq.request.send_now && res && res.request && res.request.sent)
                    ? this._maskEmail(rq.request.requestee) : '';
                this.linkSendFailed = !!(rq.request && rq.request.send_now && !this.linkSentTo);
                this.linkStage = 'done';
                this.showToast(this.t(kind === 'share' ? 'share.created' : 'intake.created'), 'success');
                // Never emit the token or the url — a host that wants the link asks the API.
                this.postMessage('FM_EVENT', {
                    event: kind === 'share' ? 'share:created' : 'intake:created',
                    jti: res && res.jti, expires: res && res.expires, has_password: !!(res && res.has_password),
                });
            } catch (e) {
                // A bad recipient / request is the operator's to fix: keep the form open.
                if (['notify_recipient_denied', 'notify_invalid_address', 'intake_request_invalid',
                    'intake_request_no_url'].includes(e.code)) {
                    this.linkFormError = e.message || this.t('error.generic');
                    return;
                }
                // 501/402/403 are terminal, not retryable — render them in the modal body
                // and hide submit, rather than as a transient toast.
                this.linkStage = 'error';
                this.linkError = e.message || this.t('error.generic');
                this.linkErrorCode = e.code || '';
            } finally {
                this.linkBusy = false;
            }
        },

        // "Your install/licence is wrong" — earns the docs link. Deliberately does NOT
        // fall back to the locked affordance: the claim IS on, so the operator's install
        // is broken and saying so is the useful message.
        _isInstallError(code) {
            return ['module_not_installed', 'license_required', 'license_expired', 'module_not_in_plan'].includes(code);
        },
        get linkErrorIsInstall() { return this._isInstallError(this.linkErrorCode); },
        get linksErrorIsInstall() { return this._isInstallError(this.linksErrorCode); },

        async copyLinkUrl() {
            const url = this.linkResult && this.linkResult.url;
            if (!url) return;
            if (await this.copyText(url)) {
                this.linkCopied = true;
                this.showToast(this.t('copy.copied'), 'success');
            }
        },

        // ── Links panel (list + revoke) ──────────────────────────────────────
        showLinks: false,
        linksTab: 'share',
        linksLoading: false,
        linksError: '',
        linksErrorCode: '',     // kept apart from the create modal's own error state
        shareList: [],
        intakeList: [],

        async openLinks() {
            this.showLinks = true;
            // With exactly one feature enabled the tab bar is hidden, so open on it.
            this.linksTab = this.shareGate === 'on' ? 'share' : 'intake';
            await this.loadLinks();
        },
        closeLinks() { this.showLinks = false; },

        async setLinksTab(tab) {
            this.linksTab = tab;
            await this.loadLinks();
        },

        async loadLinks() {
            this.linksLoading = true;
            this.linksError = '';
            this.linksErrorCode = '';
            const isShare = this.linksTab === 'share';
            if (isShare ? this.shareGate !== 'on' : this.intakeGate !== 'on') {
                this.linksLoading = false;
                return;
            }
            const path = (isShare ? '/api/fm/share/list?disk=' : '/api/fm/intake/list?disk=')
                + encodeURIComponent(this.currentDisk);
            try {
                const data = await this.api('GET', path);
                const rows = Array.isArray(data) ? data : [];
                if (isShare) { this.shareList = rows; } else { this.intakeList = rows; }
            } catch (e) {
                this.linksError = e.message || this.t('links.load_error');
                this.linksErrorCode = e.code || '';
                if (isShare) { this.shareList = []; } else { this.intakeList = []; }
            } finally {
                this.linksLoading = false;
            }
        },

        async revokeLink(jti) {
            const isShare = this.linksTab === 'share';
            if (!window.confirm(this.t(isShare ? 'share.revoke_confirm' : 'intake.revoke_confirm'))) return;
            try {
                await this.api('POST', isShare ? '/api/fm/share/revoke' : '/api/fm/intake/revoke',
                    { disk: this.currentDisk, jti });
                this.showToast(this.t('links.revoked'), 'success');
                await this.loadLinks();
            } catch (e) {
                this.showToast(e.message || this.t('error.generic'), 'error', 4000);
            }
        },

        // Bell badge: stop / resume e-mails about one record. The server writes the flag
        // outside the sealed block; the row is updated from its answer.
        // Bell tooltip: owner recipients, the client of a document request, or both.
        notifyTip(row) {
            if (row.notify_muted) return this.t('notify.ui.muted_tip');
            const n = row.notify_recipients ?? 0;
            if (!row.notify_client) return this.t('notify.ui.on_tip', { n });
            return n > 0 ? this.t('notify.ui.both_tip', { n }) : this.t('notify.ui.client_tip');
        },
        async toggleNotifyMute(row) {
            if (!row || row._muteBusy) return;
            const want = !row.notify_muted;
            // Muting a request portal also stops the client's reminders: say so first.
            if (want && row.notify_client && !window.confirm(this.t('notify.ui.mute_client_confirm'))) return;
            row._muteBusy = true;
            try {
                const res = await this.api('POST', '/api/fm/notify/mute',
                    { module: this.linksTab, disk: this.currentDisk, jti: row.jti, muted: want });
                row.notify_muted = res && typeof res.muted === 'boolean' ? res.muted : want;
                this.showToast(this.t(row.notify_muted ? (row.notify_client ? 'notify.ui.muted_client' : 'notify.ui.muted') : 'notify.ui.unmuted'), 'success');
            } catch (e) {
                this.showToast(e.message || this.t('error.generic'), 'error', 4000);
            } finally {
                row._muteBusy = false;
            }
        },

        get canNotifyTest() { return this.notifyAddrs.length > 0; },
        notifyTestBusy: false,
        async sendNotifyTest() {
            if (this.notifyTestBusy) return;
            this.notifyTestBusy = true;
            try {
                const res = await this.api('POST', '/api/fm/notify/test', {}) || {};
                if (res.sent) {
                    this.showToast(this.t('notify.ui.test_sent', { transport: res.transport || '' }), 'success', 4000);
                } else {
                    this.showToast(this.t('notify.ui.test_failed', { transport: res.transport || '', error: res.error || '' }), 'error', 6000);
                }
            } catch (e) {
                this.showToast(e.message || this.t('error.generic'), 'error', 5000);
            } finally {
                this.notifyTestBusy = false;
            }
        },

        // Intake request column: "2/3 documents" + due date + overdue / complete badges.
        requestProgress(r) {
            const q = r && r.request;
            if (!q) return '';
            const total = q.items_required > 0 ? q.items_required : q.items_total;
            const done = q.items_required > 0 ? q.items_done_required : 0;
            return this.t('intake.request.progress', { done, total });
        },

        // An entry past its expiry still lists (revoking it is harmless and clears it).
        isLinkExpired(row) {
            return !!(row && row.expires && (row.expires * 1000) < Date.now());
        },

        async loadUsage(refresh) {
            this.usageLoading = true;
            this.usageError = '';
            try {
                let path = '/api/fm/usage?disk=' + encodeURIComponent(this.currentDisk);
                if (refresh) { path += '&refresh=true'; }
                this.usageInfo = await this.api('GET', path);
            } catch (e) {
                this.usageError = e.message || 'Failed to load usage';
            } finally {
                this.usageLoading = false;
            }
        },

        // Refresh button: force a recompute, debounced to 60s (the server also
        // rate-limits ?refresh=true to 2/min as a backstop).
        async refreshUsage() {
            const now = Date.now();
            if (now - this._usageRefreshAt < 60000) { return; }
            this._usageRefreshAt = now;
            await this.loadUsage(true);
        },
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

        // ── File permissions (chmod) — SFTP disks only ──────────────────────
        diskDriver: '',
        showChmod: false,
        chmodFile: null,
        chmodBits: 0,          // 0-511 (octal 000-777)
        chmodLoading: false,
        chmodError: '',
        chmodText: '644',      // the editable octal field (typed value, may be mid-edit)
        // Common modes for one-click setting (file 6xx, dir/exec 7xx).
        chmodPresets: ['600', '640', '644', '700', '750', '755'],

        // chmod is offered only on an SFTP disk and the token allows it.
        get canChmod() {
            return this.diskDriver === 'sftp' && this.tokenAllows('allow_chmod', !this.tokenAllows('owner_only', false));
        },
        // Read a tri-state boolean claim from the token (default when unset).
        tokenAllows(claim, dflt) {
            const v = this._tokenPayload()[claim];
            return v === undefined ? dflt : !!v;
        },

        // ── Terminal (BYO PTY embed) ─────────────────────────────────────────
        // FluxFiles ships no terminal of its own: the entry shows only when the token
        // carries `terminal_pty_url` (the operator's own ttyd/gotty/wetty).
        showTerminal: false,

        // Self-hosted PTY server URL from the token. Only http(s) is honored (no
        // javascript:/data:). Empty → no terminal entry.
        get termPtyUrl() {
            const u = String((this._tokenPayload() || {}).terminal_pty_url || '');
            return /^https?:\/\//i.test(u) ? u : '';
        },
        get canTerminal() {
            return this.termPtyUrl !== '';
        },

        // ── About dialog + light white-label (free, pure UI) ─────────────────
        // Claims `about`, `brand_name`, `brand_logo_url`, `accent_color` come from the
        // token (same pattern as terminal_pty_url). The rules below mirror
        // Claims::sanitize{BrandName,LogoUrl,AccentColor} — keep them in sync. The name
        // is only ever rendered via x-text (textContent), never as HTML; the accent is
        // applied as a CSS custom property value, never concatenated into CSS text.
        showAbout: false,
        _aboutOpener: null,
        // Third-party notices: a copy of THIRD-PARTY-NOTICES.md ships as a plain-text asset
        // next to fm.js (tests/unit/test-notices-asset.php keeps it identical), so the link
        // matches the installed version without the UI ever knowing that version.
        get aboutNoticesUrl() {
            return FM_ASSETS_BASE + '/THIRD-PARTY-NOTICES.txt';
        },
        // Product docs on the landing site, in the UI language (the landing's 16 languages
        // equal lang/*.json; English lives at the root). Unknown language -> English.
        get aboutDocsUrl() {
            const base = 'https://fluxfiles.thai-pc.com/';
            const l = String(this.locale || '').toLowerCase().split(/[-_]/)[0];
            const langs = ['ar', 'de', 'es', 'fr', 'hi', 'it', 'ja', 'ko', 'nl', 'pt', 'ru', 'th', 'tr', 'vi', 'zh'];
            return base + (langs.includes(l) ? l + '/' : '') + 'docs/';
        },

        get aboutEnabled() {
            const v = (this._tokenPayload() || {}).about;
            return v === undefined || v === null ? true : !!v;
        },
        get brandName() {
            let v = (this._tokenPayload() || {}).brand_name;
            if (typeof v !== 'string') return '';
            v = v.replace(/<[^>]*>/g, '').replace(/[<>]/g, '').replace(/[\u0000-\u001F\u007F\s]+/g, ' ').trim();
            return Array.from(v).slice(0, 60).join('');
        },
        get brandTitle() { return this.brandName || 'FluxFiles'; },
        get brandLogoUrl() {
            const v = (this._tokenPayload() || {}).brand_logo_url;
            if (typeof v !== 'string') return '';
            const u = v.trim();
            return new TextEncoder().encode(u).length <= 2048 && /^https:\/\/[^\s\u0000-\u001F\u007F"'<>\\]+$/i.test(u) ? u : '';
        },
        get brandAccent() {
            const v = (this._tokenPayload() || {}).accent_color;
            return typeof v === 'string' && /^#(?:[0-9a-f]{3}|[0-9a-f]{6})$/i.test(v.trim()) ? v.trim() : '';
        },
        // Re-run whenever the token changes (refresh / FM_CONFIG): title + accent.
        applyBranding() {
            document.title = this.brandTitle;
            const root = document.documentElement;
            const accent = this.brandAccent;
            if (accent) {
                root.style.setProperty('--ff-primary', accent);
                root.classList.add('ff-branded');
            } else {
                root.style.removeProperty('--ff-primary');
                root.classList.remove('ff-branded');
            }
        },
        openAbout(ev) {
            if (!this.aboutEnabled) return;
            this._aboutOpener = (ev && ev.currentTarget) || document.activeElement;
            this.showAbout = true;
            this.$nextTick(() => { const b = this.$refs.aboutClose; if (b) b.focus(); });
        },
        closeAbout() {
            this.showAbout = false;
            const o = this._aboutOpener;
            this._aboutOpener = null;
            if (o && typeof o.focus === 'function') o.focus();
        },
        // Keep Tab/Shift+Tab inside the dialog while it is open.
        trapAboutFocus(ev) {
            const box = this.$refs.aboutDialog;
            if (!box) return;
            const f = Array.from(box.querySelectorAll('a[href], button:not([disabled])')).filter((el) => el.offsetParent !== null);
            if (!f.length) return;
            const first = f[0], last = f[f.length - 1];
            if (ev.shiftKey && document.activeElement === first) { ev.preventDefault(); last.focus(); }
            else if (!ev.shiftKey && document.activeElement === last) { ev.preventDefault(); first.focus(); }
            else if (!box.contains(document.activeElement)) { ev.preventDefault(); first.focus(); }
        },

        // Optional self-hosted PDF-tools URL (Stirling-PDF) from the token. When set, a
        // "PDF tools" button embeds it — merge/split/OCR/convert on the operator's own
        // server. Free BYO-embed, http(s) only. Empty → no button.
        showPdfTools: false,
        get pdfToolsUrl() {
            const u = String((this._tokenPayload() || {}).pdf_tools_url || '');
            return /^https?:\/\//i.test(u) ? u : '';
        },
        openPdfTools() { if (this.pdfToolsUrl) this.showPdfTools = true; },
        closePdfTools() { this.showPdfTools = false; },

        // Optional self-hosted office suite URL (Collabora/OnlyOffice) from the token.
        // Unlike PDF (a tools UI at the root), an office suite opens a SPECIFIC document,
        // so office_url may carry a `{url}` placeholder that we substitute with the
        // selected file's URL — the operator's page (which they build) does the WOPI/
        // editor wiring. Free BYO-embed, http(s) only. Empty → no button.
        showOffice: false,
        officeSrc: '',
        officeFileName: '',
        get officeUrl() {
            const u = String((this._tokenPayload() || {}).office_url || '');
            return /^https?:\/\//i.test(u) ? u : '';
        },
        // Office document types the "Open in Office" action offers.
        _officeExts: ['doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'odt', 'ods', 'odp', 'rtf'],
        canOpenOffice(file) {
            if (!this.officeUrl || !file || file.type === 'dir' || !file.url) return false;
            const ext = (file.name || '').split('.').pop().toLowerCase();
            return this._officeExts.indexOf(ext) !== -1;
        },
        openOffice(file) {
            if (!this.canOpenOffice(file)) return;
            // Substitute {url} with the file's (presigned) URL; if no placeholder, the
            // operator's server is embedded as-is.
            const base = this.officeUrl;
            this.officeSrc = base.indexOf('{url}') !== -1
                ? base.replace('{url}', encodeURIComponent(this._absUrl(file.url) || ''))
                : base;
            this.officeFileName = file.name || '';
            this.showOffice = true;
        },
        closeOffice() { this.showOffice = false; this.officeSrc = ''; },

        // Optional self-hosted e-signature URL (DocuSeal) from the token. Signs a
        // specific document, so esign_url may carry a `{url}` placeholder substituted
        // with the selected file's URL — the operator's page builds the signing request.
        // Free BYO-embed, http(s) only. Empty → no button.
        showEsign: false,
        esignSrc: '',
        esignFileName: '',
        get esignUrl() {
            const u = String((this._tokenPayload() || {}).esign_url || '');
            return /^https?:\/\//i.test(u) ? u : '';
        },
        _esignExts: ['pdf', 'doc', 'docx', 'odt'],
        canEsign(file) {
            if (!this.esignUrl || !file || file.type === 'dir' || !file.url) return false;
            const ext = (file.name || '').split('.').pop().toLowerCase();
            return this._esignExts.indexOf(ext) !== -1;
        },
        openEsign(file) {
            if (!this.canEsign(file)) return;
            const base = this.esignUrl;
            this.esignSrc = base.indexOf('{url}') !== -1
                ? base.replace('{url}', encodeURIComponent(this._absUrl(file.url) || ''))
                : base;
            this.esignFileName = file.name || '';
            this.showEsign = true;
        },
        closeEsign() { this.showEsign = false; this.esignSrc = ''; },

        openTerminal() {
            if (this.canTerminal) this.showTerminal = true;
        },
        closeTerminal() {
            this.showTerminal = false;
        },

        async openChmod(file) {
            if (!file) return;
            this.chmodFile = file;
            this.showChmod = true;
            this.chmodError = '';
            this.chmodLoading = true;
            try {
                const data = await this.api('GET',
                    '/api/fm/chmod?disk=' + encodeURIComponent(this.currentDisk) +
                    '&path=' + encodeURIComponent(file.key));
                this.chmodBits = parseInt(data.mode, 8) || 0;
                this.chmodText = this.chmodOctal;
            } catch (e) {
                this.chmodError = e.message || 'Failed to read permissions';
            } finally {
                this.chmodLoading = false;
            }
        },
        closeChmod() { this.showChmod = false; this.chmodFile = null; },

        // Toggle one rwx bit. who: 0=owner,1=group,2=world; perm: 4=r,2=w,1=x.
        chmodToggle(who, perm) {
            const mask = perm << ((2 - who) * 3);
            this.chmodBits ^= mask;
            this.chmodText = this.chmodOctal; // keep the typed field in sync
        },
        chmodHas(who, perm) {
            const mask = perm << ((2 - who) * 3);
            return (this.chmodBits & mask) !== 0;
        },
        get chmodOctal() {
            return ((this.chmodBits >> 6) & 7).toString() + ((this.chmodBits >> 3) & 7).toString() + (this.chmodBits & 7).toString();
        },
        // Symbolic rwx string (e.g. "rwxr-xr-x") — universal, needs no translation.
        get chmodSymbolic() {
            let s = '';
            for (let who = 0; who < 3; who++) {
                const b = (this.chmodBits >> ((2 - who) * 3)) & 7;
                s += (b & 4 ? 'r' : '-') + (b & 2 ? 'w' : '-') + (b & 1 ? 'x' : '-');
            }
            return s;
        },
        // Set bits from an octal string ("755", "0644"); ignores junk so the
        // editable field can be typed into freely without throwing or jumping.
        chmodSetOctal(oct) {
            const m = String(oct).trim().match(/^0?([0-7]{1,3})$/);
            if (!m) return;
            this.chmodBits = parseInt(m[1].padStart(3, '0'), 8) & 0o777;
        },
        // A preset click sets both the bits and the visible field.
        chmodPreset(oct) { this.chmodSetOctal(oct); this.chmodText = this.chmodOctal; },
        chmodIsPreset(oct) { return this.chmodOctal === oct; },

        async applyChmod() {
            if (!this.chmodFile) return;
            this.chmodLoading = true;
            this.chmodError = '';
            try {
                await this.api('POST', '/api/fm/chmod', {
                    disk: this.currentDisk, path: this.chmodFile.key, mode: this.chmodOctal,
                });
                this.showToast(this.t('chmod.applied') || 'Permissions updated');
                this.closeChmod();
            } catch (e) {
                this.chmodError = e.message || 'Failed to set permissions';
            } finally {
                this.chmodLoading = false;
            }
        },

        // ── Config / code editor — read/edit a file's text content ──────────
        showEditor: false,
        editorFile: null,
        editorContent: '',
        editorOriginal: '',
        editorLoading: false,
        editorSaving: false,
        editorError: '',
        // The CodeMirror instance is NOT kept on `this`: Alpine would wrap it in a
        // reactive Proxy and setValue/undo through the proxy corrupt the document.
        // It lives in _cmStore (keyed by the raw component); read it via _cmGet().
        _cmLoading: null,   // promise that resolves once CodeMirror is on the page

        // ── Image preview zoom (lightbox) ───────────────────────────────────
        zoom: { scale: 1, x: 0, y: 0, dragging: false, _sx: 0, _sy: 0, _ox: 0, _oy: 0 },

        resetZoom() { this.zoom.scale = 1; this.zoom.x = 0; this.zoom.y = 0; this.zoom.dragging = false; },

        // Viewport-center of the lightbox (fixed regardless of the image transform).
        _lbCenter() {
            const lb = document.querySelector('.ff-preview-lightbox');
            const r = lb ? lb.getBoundingClientRect() : { left: 0, top: 0, width: window.innerWidth, height: window.innerHeight };
            return { cx: r.left + r.width / 2, cy: r.top + r.height / 2 };
        },
        // Zoom to `s1`, keeping the point under (clientX, clientY) fixed on screen.
        zoomTo(s1, clientX, clientY) {
            s1 = Math.min(5, Math.max(1, Math.round(s1 * 100) / 100));
            const { cx, cy } = this._lbCenter();
            const dx = clientX - cx, dy = clientY - cy;
            const s0 = this.zoom.scale;
            const vx = (dx - this.zoom.x) / s0, vy = (dy - this.zoom.y) / s0;
            this.zoom.scale = s1;
            if (s1 === 1) { this.zoom.x = 0; this.zoom.y = 0; }
            else { this.zoom.x = dx - s1 * vx; this.zoom.y = dy - s1 * vy; }
        },
        zoomWheel(e) { this.zoomTo(this.zoom.scale + (e.deltaY < 0 ? 0.25 : -0.25), e.clientX, e.clientY); },
        // Click an unzoomed image → zoom to 2× toward the cursor; the +/−/reset
        // buttons zoom toward the centre.
        zoomClick(e) { if (this.zoom.scale === 1) this.zoomTo(2, e.clientX, e.clientY); },
        zoomToggle(e) { this.zoom.scale > 1 ? this.resetZoom() : this.zoomTo(2, e.clientX, e.clientY); },
        zoomStep(delta) { const c = this._lbCenter(); this.zoomTo(this.zoom.scale + delta, c.cx, c.cy); },

        startPan(e) {
            if (this.zoom.scale <= 1) return;
            this.zoom.dragging = true;
            this.zoom._sx = e.clientX; this.zoom._sy = e.clientY;
            this.zoom._ox = this.zoom.x; this.zoom._oy = this.zoom.y;
        },
        panMove(e) {
            if (!this.zoom.dragging) return;
            this.zoom.x = this.zoom._ox + (e.clientX - this.zoom._sx);
            this.zoom.y = this.zoom._oy + (e.clientY - this.zoom._sy);
        },
        endPan() { this.zoom.dragging = false; },
        // Close the lightbox (and reset zoom for next time).
        closePreview() { this.previewFullscreen = false; this.resetZoom(); },

        // ── Full-window PDF viewer ───────────────────────────────────────────
        // The detail panel's <embed> is thumbnail-sized; this opens the same PDF
        // in an overlay that fills the window, with the browser's own viewer
        // (pages, zoom, search, print). Touch devices open a new tab instead:
        // mobile browsers barely render a PDF inside <embed>.
        async openPdfViewer() {
            const f = this.detailFile;
            if (!f || !f.url) return;
            await this._freshPreviewUrl(f);
            if (window.matchMedia && window.matchMedia('(pointer: coarse)').matches) {
                this.openPdfInTab();
                return;
            }
            this.pdfViewer = true;
        },
        closePdfViewer() {
            if (!this.pdfViewer) return;
            if (this._fsElement() === this.$refs.pdfViewer) {
                const exit = document.exitFullscreen || document.webkitExitFullscreen;
                if (exit) exit.call(document);
            }
            this.pdfViewer = false;
        },
        togglePdfFullscreen() {
            const el = this.$refs.pdfViewer;
            if (!el) return;
            if (this._fsElement()) {
                const exit = document.exitFullscreen || document.webkitExitFullscreen;
                if (exit) exit.call(document);
                return;
            }
            const req = el.requestFullscreen || el.webkitRequestFullscreen;
            if (!req) { this.showToast(this.t('toolbar.fullscreen_blocked') || 'Fullscreen is not available here', 'error'); return; }
            const p = req.call(el);
            // In an embedded iframe this rejects unless the host allows fullscreen.
            if (p && p.catch) p.catch(() => this.showToast(this.t('toolbar.fullscreen_blocked') || 'Fullscreen is not available here', 'error'));
        },
        openPdfInTab() {
            const f = this.detailFile;
            if (f && this._absUrl(f.url)) window.open(this._absUrl(f.url), '_blank', 'noopener');
        },
        // An S3/R2 presigned URL or a gated /stream?token= link may have expired
        // since the listing loaded; re-presign it before opening it full-window.
        async _freshPreviewUrl(file) {
            const src = file.url || '';
            if (!/[?&](X-Amz-|Signature=)/.test(src) && !/\/api\/fm\/stream\?.*\btoken=/.test(src)) return;
            try {
                const data = await this.api('POST', '/api/fm/presign', {
                    disk: this.currentDisk, path: file.key, method: 'GET', ttl: this.previewUrlTtl,
                });
                if (data && data.url) { const u = this._absUrl(data.url); if (u) file.url = u; }
            } catch (e) { /* keep the old URL; the viewer shows its own error */ }
        },

        // ── Zip download / extract ──────────────────────────────────────────
        zipBusy: false,

        // Zip download needs allow_zip and a downloadable token (allow_download).
        // ── Optimization (paid module) ──────────────────────────────────────
        optimizeBusy: false,
        // The token must allow optimize (default false). The server still gates on
        // the module being installed + licensed → a 501/402 surfaces as a toast.
        get canOptimize() {
            return this.tokenAllows('allow_optimize', false);
        },
        // An optimizable image (raster; SVG/animated are skipped server-side anyway)
        // or a PDF (Ghostscript on the server; a 501 surfaces as a toast if absent).
        canOptimizeFile(file) {
            if (!file || file.type === 'dir') return false;
            return this.canOptimize && ['jpg','jpeg','png','gif','webp','bmp','tiff','pdf'].includes(this._fileExt(file));
        },
        // Bulk: show when 2+ optimizable images are selected.
        get showBulkOptimize() {
            return this.canOptimize && this.selected.length > 1 && this.selected.every(s => this.canOptimizeFile(s));
        },
        async optimizeFiles(paths) {
            paths = (paths || []).filter(Boolean);
            if (!paths.length || this.optimizeBusy) return;
            this.optimizeBusy = true;
            try {
                const body = paths.length === 1
                    ? { disk: this.currentDisk, path: paths[0] }
                    : { disk: this.currentDisk, paths };
                // The optimize module recompresses to WebP. (AVIF is delivered free
                // on-the-fly by /api/fm/img, so there's no at-rest format choice.)
                let data = await this.api('POST', '/api/fm/optimize', body);
                let saved = data.total_saved_bytes != null ? data.total_saved_bytes : (data.saved_bytes || 0);
                // A long batch stops at the server's time budget and lists the rest.
                for (let guard = 0; data.truncated && Array.isArray(data.remaining) && data.remaining.length && guard < 50; guard++) {
                    const rest = data.remaining;
                    try {
                        data = await this.api('POST', '/api/fm/optimize', rest.length === 1
                            ? { disk: this.currentDisk, path: rest[0] }
                            : { disk: this.currentDisk, paths: rest });
                    } catch (e) {
                        break; // one bad leftover file must not turn the batch's savings into an error
                    }
                    saved += data.total_saved_bytes != null ? data.total_saved_bytes : (data.saved_bytes || 0);
                }
                if (saved > 0) {
                    this.showToast(this.t('optimize.saved', { size: this.formatSize(saved), pct: data.saved_pct != null ? data.saved_pct : '' }) || ('Saved ' + this.formatSize(saved)));
                } else {
                    this.showToast(this.t('optimize.no_gain') || 'Already optimized');
                }
                this.loadFiles();
            } catch (e) {
                this.showToast(e.message || (this.t('optimize.failed') || 'Optimize failed'), 'error');
            } finally {
                this.optimizeBusy = false;
            }
        },

        // Effective download permission. A watermark OVERLAY couples to preview-only
        // (the server forces allow_download off), but the raw token claim still reads
        // true — so mirror the coupling here, otherwise download/zip would wrongly
        // show for a watermark token.
        get effAllowDownload() {
            if (this._tokenPayload().watermark_enabled) return false;
            return this.tokenAllows('allow_download', true);
        },
        get canZip() {
            return this.tokenAllows('allow_zip', true) && this.effAllowDownload;
        },
        // Offer "Download ZIP" for a multi-selection or when a folder is selected
        // (a folder/multi-pick can't be saved as individual files in one click).
        get showBulkZip() {
            return this.canZip && (this.selected.length > 1 || this.selected.some(s => s && s.type === 'dir'));
        },
        // The plain "Download" (individual) is best for a single file. When zip is
        // available we hide it for multi/folder picks (the browser blocks N parallel
        // downloads, and folders have no direct URL) — Download ZIP covers those.
        // When zip is unavailable, fall back to the old per-file behaviour.
        get showBulkDownload() {
            if (!this.canZip) return this.selected.length > 0;
            return this.selected.length === 1 && this.selected[0] && this.selected[0].type !== 'dir';
        },
        get canExtract() {
            return this.tokenAllows('allow_extract', true);
        },
        canExtractFile(file) {
            if (!file || file.type === 'dir') return false;
            const name = (file.name || file.key || '').toLowerCase();
            return this.canExtract && name.endsWith('.zip');
        },

        // Download a selection (files/folders) as a zip. POSTs to /api/fm/zip and
        // saves the streamed blob (an <a download> can't send the Bearer header).
        async downloadZip(paths, name) {
            paths = (paths || []).filter(Boolean);
            if (!paths.length || this.zipBusy) return;
            this.zipBusy = true;
            try {
                const res = await this.apiRaw('POST', '/api/fm/zip', { disk: this.currentDisk, paths, name: name || null });
                const blob = await res.blob();
                const url = URL.createObjectURL(blob);
                const a = document.createElement('a');
                a.href = url;
                a.download = ((name || 'files').replace(/\.zip$/i, '')) + '.zip';
                document.body.appendChild(a);
                a.click();
                a.remove();
                setTimeout(() => URL.revokeObjectURL(url), 2000);
            } catch (e) {
                this.showToast(e.message || (this.t('zip.failed') || 'Zip failed'), 'error');
            } finally {
                this.zipBusy = false;
            }
        },

        // Extract a .zip in place; reloads the listing so the new folder appears.
        async extractZip(file) {
            if (!file || this.zipBusy) return;
            this.zipBusy = true;
            try {
                const data = await this.api('POST', '/api/fm/extract', { disk: this.currentDisk, path: file.key });
                this.showToast(this.t('zip.extracted', { n: data.extracted }) || ('Extracted ' + data.extracted + ' files'));
                this.loadFiles();
            } catch (e) {
                this.showToast(e.message || (this.t('zip.extract_failed') || 'Extract failed'), 'error');
            } finally {
                this.zipBusy = false;
            }
        },

        // The Edit button shows for a text file when the token allows code editing.
        // allow_code_edit defaults FALSE (editing config/executables is opt-in).
        get canEditContent() {
            return this.tokenAllows('allow_code_edit', false);
        },
        _fileExt(file) {
            const name = (file?.name || file?.key || '').toLowerCase();
            const i = name.lastIndexOf('.');
            // Dotfiles like ".env" / ".htaccess": treat the whole name as the ext.
            return i > 0 ? name.slice(i + 1) : (name.startsWith('.') ? name.slice(1) : '');
        },
        // Extensions we treat as text-editable (config + common code/markup).
        editorExtensions: [
            'txt','text','md','markdown','json','json5','yaml','yml','xml','svg',
            'html','htm','vue','css','scss','sass','less','js','mjs','cjs','jsx','ts','tsx',
            'php','phtml','phps','py','rb','pl','pm','lua','sh','bash','zsh','fish',
            'env','ini','conf','cfg','config','toml','properties','sql','log','csv','tsv',
            'htaccess','htpasswd','gitignore','gitattributes','dockerignore','dockerfile',
            'c','h','cpp','cc','hpp','cs','java','go','rs','swift','kt','kts','r','jl','tf','tfvars',
            'graphql','gql','editorconfig','babelrc','eslintrc','prettierrc','npmrc',
        ],
        isTextFile(file) {
            if (!file || file.type === 'dir') return false;
            const name = (file.name || file.key || '').toLowerCase();
            if (name === 'dockerfile' || name === 'makefile' || name === 'procfile') return true;
            return this.editorExtensions.includes(this._fileExt(file));
        },
        canEditFile(file) {
            return this.canEditContent && this.isTextFile(file);
        },

        // CodeMirror 5 mode-module name for an extension (null → plain text).
        _cmMode(ext) {
            const m = {
                js:'javascript', mjs:'javascript', cjs:'javascript', json:'application/json',
                json5:'javascript', ts:'text/typescript', tsx:'jsx', jsx:'jsx',
                php:'application/x-httpd-php', phtml:'application/x-httpd-php', phps:'application/x-httpd-php',
                py:'python', rb:'ruby', pl:'perl', pm:'perl', lua:'lua', go:'go', rs:'rust',
                java:'text/x-java', c:'text/x-csrc', h:'text/x-csrc', cpp:'text/x-c++src',
                cc:'text/x-c++src', hpp:'text/x-c++src', cs:'text/x-csharp', swift:'swift',
                kt:'text/x-kotlin', kts:'text/x-kotlin', r:'r',
                sh:'shell', bash:'shell', zsh:'shell', fish:'shell', env:'shell',
                conf:'shell', cfg:'shell', config:'shell', ini:'properties', properties:'properties',
                toml:'toml', css:'css', scss:'text/x-scss', sass:'text/x-sass', less:'text/x-less',
                html:'htmlmixed', htm:'htmlmixed', vue:'htmlmixed', xml:'xml', svg:'xml',
                md:'markdown', markdown:'markdown', yaml:'yaml', yml:'yaml', sql:'sql',
                dockerfile:'dockerfile', graphql:'application/graphql', gql:'application/graphql',
            };
            return m[ext] || null;
        },

        // Lazy-load CodeMirror 5 (core CSS/JS + the common modes) on first edit, so
        // it never weighs on initial page load. Failure is non-fatal: the bound
        // <textarea> is the fallback editor.
        //
        // Served from FluxFiles' OWN vendored copy (assets/vendor/codemirror/,
        // 5.65.16) — served locally rather than from a CDN because
        // these ~25 scripts execute in the origin that holds the main JWT in
        // memory, and the CDN tags carried no `integrity`, so a compromised or
        // MITM'd cdnjs response was arbitrary code next to the token.
        //
        // A host that already ships CodeMirror (WordPress bundles it under
        // wp-includes/js/codemirror/) can point the page at that copy instead with
        // <meta name="fluxfiles-codemirror" content='{"css":[...],"js":[...]}'>.
        // Modes that copy lacks simply fall back to plain text.
        _hostCodeMirror() {
            try {
                const el = document.head.querySelector('meta[name="fluxfiles-codemirror"]');
                const cfg = el ? JSON.parse(el.getAttribute('content') || '') : null;
                const ok = (a) => Array.isArray(a) && a.every((u) => typeof u === 'string' && /^(https?:\/\/|\/(?!\/))/.test(u));
                if (cfg && ok(cfg.js || []) && ok(cfg.css || []) && (cfg.js || []).length) return cfg;
            } catch (e) { /* ignore: use the vendored copy */ }
            return null;
        },
        _ensureCodeMirror() {
            if (window.CodeMirror && window.CodeMirror.fromTextArea) return Promise.resolve();
            if (this._cmLoading) return this._cmLoading;
            const host = this._hostCodeMirror();
            if (host) {
                this._cmLoading = (async () => {
                    for (const href of (host.css || [])) {
                        await new Promise((res) => {
                            const l = document.createElement('link');
                            l.rel = 'stylesheet'; l.href = href; l.onload = res; l.onerror = res;
                            document.head.appendChild(l);
                        });
                    }
                    for (const src of host.js) {
                        // A script that fails to load is not fatal: the caller falls back to the textarea.
                        await new Promise((res) => {
                            const s = document.createElement('script');
                            s.src = src; s.onload = res; s.onerror = res;
                            document.head.appendChild(s);
                        });
                    }
                    // WordPress exposes its copy as wp.CodeMirror.
                    // (WordPress also defines a window.CodeMirror stub without fromTextArea, so test for that.)
                    if (!(window.CodeMirror && window.CodeMirror.fromTextArea) && window.wp && window.wp.CodeMirror) window.CodeMirror = window.wp.CodeMirror;
                    return true;
                })();
                return this._cmLoading;
            }
            const base = FM_ASSETS_BASE + '/vendor/codemirror';
            const css = (href) => new Promise((res) => {
                const l = document.createElement('link');
                l.rel = 'stylesheet'; l.href = href + ('?v=' + FM_VENDOR_VER.codemirror); l.onload = res; l.onerror = res;
                document.head.appendChild(l);
            });
            const js = (src) => new Promise((res, rej) => {
                const s = document.createElement('script');
                s.src = src + ('?v=' + FM_VENDOR_VER.codemirror); s.onload = res; s.onerror = rej;
                document.head.appendChild(s);
            });
            this._cmLoading = (async () => {
                await Promise.all([
                    css(base + '/codemirror.min.css'),
                    css(base + '/theme/material-darker.min.css'),
                ]);
                await js(base + '/codemirror.min.js');
                // The 'simple mode' addon must load before modes built on it
                // (rust, dockerfile) — otherwise they throw `defineSimpleMode is
                // not a function` at load. Non-fatal but noisy; load it first.
                try { await js(base + '/addon/mode/simple.min.js'); } catch (e) { /* skip */ }
                // Order matters: htmlmixed needs xml/javascript/css; php needs clike+htmlmixed.
                const modes = [
                    'xml','javascript','css','clike','htmlmixed','php','jsx','python','ruby',
                    'perl','shell','go','rust','lua','swift','sql','yaml','markdown','toml',
                    'properties','dockerfile','r',
                ];
                for (const mode of modes) {
                    try { await js(base + '/mode/' + mode + '/' + mode + '.min.js'); } catch (e) { /* skip */ }
                }
                return true;
            })();
            return this._cmLoading;
        },

        _cmGet() { return _cmStore.get(window.Alpine.raw(this)) || null; },

        _mountCM() {
            const ta = document.getElementById('ff-editor-ta');
            if (!ta || !window.CodeMirror || !window.CodeMirror.fromTextArea) return;   // textarea fallback already works
            const mode = this._cmMode(this._fileExt(this.editorFile));
            const dark = document.documentElement.classList.contains('dark');
            let cm = this._cmGet();
            if (cm) {
                cm.setOption('mode', mode);
                cm.setOption('theme', dark ? 'material-darker' : 'default');
                cm.setValue(this.editorContent);
                cm.clearHistory();
                setTimeout(() => cm.refresh(), 0);
                return;
            }
            cm = window.CodeMirror.fromTextArea(ta, {
                mode, lineNumbers: true, lineWrapping: false, indentUnit: 2, tabSize: 2,
                theme: dark ? 'material-darker' : 'default',
            });
            _cmStore.set(window.Alpine.raw(this), cm);
            cm.setValue(this.editorContent);
            cm.on('change', (c) => { this.editorContent = c.getValue(); });
            setTimeout(() => cm.refresh(), 0);
        },

        async openEditor(file) {
            if (!file || !this.canEditFile(file)) return;
            this.editorFile = file;
            this.showEditor = true;
            this.editorError = '';
            this.editorContent = '';
            this.editorOriginal = '';
            this.editorLoading = true;
            try {
                const data = await this.api('GET',
                    '/api/fm/content?disk=' + encodeURIComponent(this.currentDisk) +
                    '&path=' + encodeURIComponent(file.key));
                this.editorContent = data.content || '';
                this.editorOriginal = this.editorContent;
                this.editorLoading = false;
                await this._ensureCodeMirror();
                this.$nextTick(() => this._mountCM());
            } catch (e) {
                this.editorLoading = false;
                this.editorError = e.message || this.t('editor.load_failed') || 'Failed to open file';
            }
        },

        get editorDirty() { return this.editorContent !== this.editorOriginal; },

        closeEditor() {
            if (this.editorDirty &&
                !confirm(this.t('editor.discard_confirm') || 'Discard unsaved changes?')) return;
            this.showEditor = false;
            this.editorFile = null;
            this.editorError = '';
            const cm = this._cmGet();
            if (cm) cm.setValue('');
        },

        async saveEditor() {
            if (!this.editorFile || this.editorSaving || !this.editorDirty) return;
            this.editorSaving = true;
            this.editorError = '';
            try {
                const data = await this.api('PUT', '/api/fm/content', {
                    disk: this.currentDisk, path: this.editorFile.key, content: this.editorContent,
                });
                this.editorOriginal = this.editorContent;
                if (this.detailFile && data && typeof data.size === 'number') {
                    this.detailFile.size = data.size;
                    this._listRev++;
                }
                this.showToast(this.t('editor.saved') || 'Saved');
            } catch (e) {
                this.editorError = e.message || this.t('editor.save_failed') || 'Save failed';
            } finally {
                this.editorSaving = false;
            }
        },

        async loadQuota() {
            try {
                const data = await this.api('GET',
                    '/api/fm/quota?disk=' + encodeURIComponent(this.currentDisk));
                if (data) {
                    this.quotaInfo = data;
                    // SFTP (and other remote disks with no cheap usage): the server
                    // reports supported:false instead of running a slow recursive
                    // walk. Hide the storage meter rather than show a misleading 0.
                    this.quotaSupported = data.supported !== false;
                    if (!this.quotaSupported) {
                        this.quotaPercent = 0;
                        this.quotaLabel = '';
                        return;
                    }
                    // used_mb is rounded server-side, so anything under 1 MB reads as 0:
                    // prefer the exact used_bytes when the server sends it.
                    const usedBytes = typeof data.used_bytes === 'number'
                        ? data.used_bytes : (data.used_mb || 0) * 1024 * 1024;
                    const usedMb = usedBytes / (1024 * 1024);
                    const maxMb = data.max_mb || 0;
                    if (maxMb > 0) {
                        this.quotaPercent = Math.min(100, Math.round((usedMb / maxMb) * 100));
                        // Exact usage (formatSize) over the limit: "214 KB / 20 MB", never a rounded "0 / 20 MB".
                        this.quotaLabel = this.formatSize(usedBytes) + ' / '
                            + (maxMb >= 1024 ? (maxMb / 1024).toFixed(0) + ' GB' : Math.round(maxMb) + ' MB');
                    } else {
                        this.quotaPercent = 0;
                        this.quotaLabel = this.t('quota.used', { size: this.formatSize(usedBytes) });
                    }
                }
            } catch (_) {
                // Quota not available, that's ok
            }
        }
    };
}

// The bundle is an IIFE, so expose the component factory that index.html
// references from x-data="fluxFilesApp()".
window.fluxFilesApp = fluxFilesApp;
