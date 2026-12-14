// Chunk "zip-optimize": zip download, extract and the optimize action. Loaded on first use
// (core/zip.js, which keeps the gates the toolbar and menus read, and the stubs that capture
// disk and paths at click time). Built by scripts/build-ui.sh into assets/ui/zip-optimize.min.js.
window.FluxFilesUI.__define('zip-optimize', {
    methods: {
        async _optimizeFiles(gen, disk, paths, settled) {
            if (!await settled) { if (gen === this._accountGen) this.optimizeBusy = false; return; }
            if (gen !== this._accountGen) return;
            try {
                const body = paths.length === 1
                    ? { disk, path: paths[0] }
                    : { disk, paths };
                // The optimize module recompresses to WebP. (AVIF is delivered free
                // on-the-fly by /api/fm/img, so there's no at-rest format choice.)
                let data = await this.api('POST', '/api/fm/optimize', body);
                if (gen !== this._accountGen) return;   // another account by now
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
                    if (gen !== this._accountGen) return;
                    saved += data.total_saved_bytes != null ? data.total_saved_bytes : (data.saved_bytes || 0);
                }
                if (saved > 0) {
                    this.showToast(this.t('optimize.saved', { size: this.formatSize(saved), pct: data.saved_pct != null ? data.saved_pct : '' }) || ('Saved ' + this.formatSize(saved)));
                } else {
                    this.showToast(this.t('optimize.no_gain') || 'Already optimized');
                }
                this.loadFiles();
            } catch (e) {
                if (gen !== this._accountGen) return;
                this.showToast(e.message || (this.t('optimize.failed') || 'Optimize failed'), 'error');
            } finally {
                if (gen === this._accountGen) this.optimizeBusy = false;
            }
        },

        // Download a selection (files/folders) as a zip. POSTs to /api/fm/zip and
        // saves the streamed blob (an <a download> can't send the Bearer header).
        async _downloadZip(gen, disk, paths, name) {
            try {
                const res = await this.apiRaw('POST', '/api/fm/zip', { disk, paths, name: name || null });
                const blob = await res.blob();
                if (gen !== this._accountGen) return;
                const url = URL.createObjectURL(blob);
                const a = document.createElement('a');
                a.href = url;
                a.download = ((name || 'files').replace(/\.zip$/i, '')) + '.zip';
                document.body.appendChild(a);
                a.click();
                a.remove();
                setTimeout(() => URL.revokeObjectURL(url), 2000);
            } catch (e) {
                if (gen !== this._accountGen) return;
                this.showToast(e.message || (this.t('zip.failed') || 'Zip failed'), 'error');
            } finally {
                if (gen === this._accountGen) this.zipBusy = false;
            }
        },

        // Extract a .zip in place; reloads the listing so the new folder appears.
        async _extractZip(gen, disk, path) {
            try {
                const data = await this.api('POST', '/api/fm/extract', { disk, path });
                if (gen !== this._accountGen) return;
                this.showToast(this.t('zip.extracted', { n: data.extracted }) || ('Extracted ' + data.extracted + ' files'));
                this.loadFiles();
            } catch (e) {
                if (gen !== this._accountGen) return;
                this.showToast(e.message || (this.t('zip.extract_failed') || 'Extract failed'), 'error');
            } finally {
                if (gen === this._accountGen) this.zipBusy = false;
            }
        },
    },
});
