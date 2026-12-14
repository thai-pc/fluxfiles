// AI tagging, the headless crop command, and the opener of the Crop and Watermark tabs (their
// editors are the lazy chunks features/crop and features/watermark).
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

        // The tab switches at once; the editor is set up when its chunk is in.
        async openImageTab(tab) {
            const key = this.detailFile?.key;
            const disk = this.currentDisk;
            const setUp = tab === 'crop' ? 'initCrop' : 'initWatermark';
            this.activeTab = tab;
            const ok = await this.ensureFeature(tab, [setUp]);
            // Left the tab or the file meanwhile: nothing to set up.
            if (this.activeTab !== tab || this.detailFile?.key !== key || this.currentDisk !== disk) return;
            if (ok) this[setUp](); else this.activeTab = 'info';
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

            const gen = this._accountGen;
            try {
                const body = { disk: this.currentDisk, path: this.detailFile.key, x, y, width, height };
                if (payload.save_path) {
                    body.save_path = payload.save_path;
                }
                const result = await this.api('POST', '/api/fm/crop', body);
                if (gen !== this._accountGen) return;   // another account by now

                this.postMessage('FM_EVENT', {
                    event: 'crop:done',
                    key: result.key,
                    width: result.width,
                    height: result.height
                });

                this.loadFiles();
            } catch (err) {
                if (gen !== this._accountGen) return;
                console.error('FluxFiles: Remote crop failed', err);
                this.showToast(this.t('crop.failed', { message: err.message }) || ('Crop failed: ' + err.message), 'error', 4000);
            }
        },
    };
}
