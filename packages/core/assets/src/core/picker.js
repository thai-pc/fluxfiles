// Picker output (FM_SELECT payload), previews and thumbnails.
// Part of the fluxFilesApp() component; composed in ../main.js (see lib/compose.js).

export function picker() {
    return {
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
    };
}
