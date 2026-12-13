// Initial reactive state (data fields) of the component.
// Part of the fluxFilesApp() component; composed in ../main.js (see lib/compose.js).

export function state(env) {
    const { LOCALE } = env;
    return {
        locale: LOCALE.locale,
        direction: LOCALE.dir,
        _messages: LOCALE.messages,
        _i18nForceReady: false, // safety net: reveal UI even if messages never load

        // State
        currentDisk: 'local',
        currentPath: '',
        files: [],
        folders: [],
        _sel: [],                   // backing array of the `selected` accessor (see _setSelected)
        // { key: true } for every selected item. Cards bind `selectedMap[file.key]`, so a click
        // wakes the one or two cards whose state changed instead of every card in the grid.
        selectedMap: Object.create(null),   // null prototype: a file named `constructor` or `__proto__` must not read as selected
        get selected() { return this._sel; },
        set selected(v) { this._setSelected(v); },
        view: 'grid',
        loading: false,
        loadError: null,            // string|null — set when loadFiles() fails (persistent, vs the transient toast)
        // Sidebar folder tree (lazy expand/collapse)
        expandedDirs: {},           // { dirKey: true } — which nodes are open
        dirChildren: {},            // { dirKey: [{key,name}] } — cached child folders ('' = root)
        treeLoading: {},            // { dirKey: true } — children being fetched
        _askedDisks: null,          // the disks the host or URL asked for, before the token filtered them
        _treeGen: 0,                // bumped on leaving the disk: an older answer must not refill the tree
        // Drag-to-move
        dragItem: null,             // the file/folder being dragged (internal move)
        dragKey: null,              // dragItem.key, read by the cards so only the dragged one re-renders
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
        metaRev: 0,         // bumped whenever a listed row's `meta` is replaced in place (search reads it)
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
        folderRenderCap: 300,   // same cap for the folder cards (a 10k-folder listing was uncapped)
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
        // (the panel, the integrity tools and the Compliance scorecard are the lazy chunk features/audit)
        showActivity: false,
        showComplianceScorecard: false,
        _auditOpening: false,        // a chunk load is in flight: a second click must not open twice
        _complianceOpening: false,

        // Bucket Doctor panel
        showDoctor: false,
        _doctorOpening: false,   // a chunk load is in flight: a second click must not open twice

        // Trash panel (the list and its actions are the lazy chunk features/trash)
        showTrash: false,
        _trashOpening: false,    // a chunk load is in flight: a second click must not open twice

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
    };
}
