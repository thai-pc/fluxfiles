// Zip download / extract and the optimize action.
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
        async optimizeFiles(paths) {
            paths = (paths || []).filter(Boolean);
            if (!paths.length || this.optimizeBusy) return;
            this.optimizeBusy = true;
            const disk = this.currentDisk;
            // Optimizing can rename the file (to .webp).
            if (!await this._metaSettled()) { this.optimizeBusy = false; return; }
            try {
                const body = paths.length === 1
                    ? { disk, path: paths[0] }
                    : { disk, paths };
                // The optimize module recompresses to WebP. (AVIF is delivered free
                // on-the-fly by /api/fm/img, so there's no at-rest format choice.)
                let data = await this.api('POST', '/api/fm/optimize', body);
                let saved = data.total_saved_bytes != null ? data.total_saved_bytes : (data.saved_bytes || 0);
                // A long batch stops at the server's time budget and lists the rest.
                for (let guard = 0; data.truncated && Array.isArray(data.remaining) && data.remaining.length && guard < 50; guard++) {
                    const rest = data.remaining;
                    try {
                        data = await this.api('POST', '/api/fm/optimize', rest.length === 1
                            ? { disk, path: rest[0] }
                            : { disk, paths: rest });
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
    };
}
