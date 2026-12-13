// AI tagging, crop and watermark editors.
// Part of the fluxFilesApp() component; composed in ../main.js (see lib/compose.js).

export function imageedit() {
    return {
        // AI Tag
        async aiTag() {
            if (!this.detailFile) return;
            const key = this.detailFile.key;
            const disk = this.currentDisk;
            this.aiTagging = true;
            try {
                const result = await this.api('POST', '/api/fm/ai-tag', { disk, path: key });
                // Another file (or disk) may be open by now: its form must not take these.
                const shown = this.detailFile && this.detailFile.key === key && this.currentDisk === disk;
                if (result && result.tags && !shown && this.currentDisk === disk) {
                    const file = this.files.find(f => f.key === key);
                    if (file) {
                        file.meta = {
                            ...file.meta,
                            title: file.meta?.title || result.title,
                            alt_text: file.meta?.alt_text || result.alt_text,
                            caption: file.meta?.caption || result.caption,
                            tags: result.tags.join(', ')
                        };
                        this.metaRev++;
                    }
                }
                if (result && result.tags && shown) {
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
                        this.metaRev++;
                    }
                }
                this.postMessage('FM_EVENT', {
                    event: 'ai_tag:done',
                    key,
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
                this.metaRev++;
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
    };
}
