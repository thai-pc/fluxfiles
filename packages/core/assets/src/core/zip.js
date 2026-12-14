// Zip download / extract and the optimize action: gates and click stubs. The requests are the
// lazy chunk features/zip-optimize.
// Part of the fluxFilesApp() component; composed in ../main.js (see lib/compose.js).

export function zipOptimize() {
    return {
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
        // Zip download, extract and optimize run in the lazy chunk features/zip-optimize. The
        // stubs take the disk and the paths at click time; the busy flag is held over the load.
        optimizeFiles(paths) {
            paths = (paths || []).filter(Boolean);
            if (!paths.length || this.optimizeBusy) return Promise.resolve();
            // Optimizing can rename the file (to .webp): pending metadata is saved first.
            return this._fileOp('optimizeBusy', '_optimizeFiles', this.currentDisk, paths, this._metaSettled());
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

        downloadZip(paths, name) {
            paths = (paths || []).filter(Boolean);
            if (!paths.length || this.zipBusy) return Promise.resolve();
            return this._fileOp('zipBusy', '_downloadZip', this.currentDisk, paths, name);
        },

        extractZip(file) {
            if (!file || this.zipBusy) return Promise.resolve();
            return this._fileOp('zipBusy', '_extractZip', this.currentDisk, file.key);
        },

        // `gen` is the account that clicked (_accountGen): after a user switch nothing is sent,
        // and core/nav.js _leaveSession has already cleared the flag.
        async _fileOp(busy, method, ...args) {
            const gen = this._accountGen;
            this[busy] = true;
            const loaded = await this.ensureFeature('zip-optimize', [method]);
            if (gen !== this._accountGen) return;
            if (loaded) return this[method](gen, ...args);
            this[busy] = false;
        },
    };
}
