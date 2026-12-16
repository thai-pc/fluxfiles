// Chunk "watermark": the drag-and-drop watermark editor, the Watermark tab of the detail panel
// (template.html). Loaded the first time the tab opens (core/imageedit.js openImageTab()). Built by
// scripts/build-ui.sh into assets/ui/watermark.min.js.
// The logo, the text and their settings are kept across openings, until the account changes.
import template from './template.html';

const blank = () => ({
    wmLoaded: 0,
    wm: { type: 'logo', logo: '', text: '', x: 0.7, y: 0.85, scale: 0.25, opacity: 0.6, font_size: 24, color: '#ffffff' },
    wmSaving: false,
    _wmDrag: null,              // { resize, rect, ox, oy, startScale, startPx }
});

window.FluxFilesUI.__define('watermark', {
    state: {
        ...blank(),
        _wmSeq: 0,              // a logo read or a save finishing after an account switch is dropped
    },
    getters: {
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
    },
    methods: {
        initWatermark() {
            // Keep the chosen logo/text across re-opens; just reset position sanely
            // (a touch off the bottom-right so the mark stays fully on the preview).
            this.wm.x = 0.65; this.wm.y = 0.7;
        },
        wmLoadLogo(e) {
            const f = e.target.files && e.target.files[0];
            if (!f) return;
            const r = new FileReader();
            const seq = this._wmSeq;
            r.onload = () => { if (seq === this._wmSeq) this.wm.logo = r.result; };
            r.readAsDataURL(f);
        },
        // Pointer Events: mouse, finger and pen. A finger or pen drag is captured so it keeps
        // tracking outside the stage; a mouse drag still ends when it leaves, as before.
        wmDragStart(e, resize) {
            if (!e.isPrimary) return;
            if (e.pointerType !== 'mouse') e.currentTarget.setPointerCapture(e.pointerId);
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
            if (!d || !e.isPrimary) return;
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
        wmDragEnd(e) { if (!e || e.isPrimary) this._wmDrag = null; },

        async saveWatermark(mode) {
            if (!this.wmReady || this.wmSaving) return;
            this.wmSaving = true;
            const seq = this._wmSeq;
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
                if (seq !== this._wmSeq) return;
                this.postMessage('FM_EVENT', { event: 'watermark:done', key: result.key });
                this.showToast(this.t('watermark.done') || 'Watermark applied', 'success');
                this.activeTab = 'info';
                this.loadFiles();
            } catch (err) {
                if (seq !== this._wmSeq) return;
                console.error('FluxFiles: Watermark failed', err);
                this.showToast(err.message || (this.t('watermark.failed') || 'Watermark failed'), 'error', 4000);
            } finally {
                if (seq === this._wmSeq) this.wmSaving = false;
            }
        },

        // Non-destructive: restore the kept original (removes an in-place burned mark).
        async removeWatermark() {
            if (this.wmSaving || !this.detailFile) return;
            this.wmSaving = true;
            const seq = this._wmSeq;
            try {
                const result = await this.api('POST', '/api/fm/watermark/remove', {
                    disk: this.currentDisk, path: this.detailFile.key,
                });
                if (seq !== this._wmSeq) return;
                this.postMessage('FM_EVENT', { event: 'watermark:removed', key: result.key });
                this.showToast(this.t('watermark.removed') || 'Watermark removed', 'success');
                this.activeTab = 'info';
                this.loadFiles();
            } catch (err) {
                if (seq !== this._wmSeq) return;
                console.error('FluxFiles: Watermark removal failed', err);
                this.showToast(err.message || 'Failed to remove watermark', 'error', 4000);
            } finally {
                if (seq === this._wmSeq) this.wmSaving = false;
            }
        },

        // Another user, tenant or server (core/nav.js _leaveSession): nothing of the old one stays.
        _dropWatermark() {
            this._wmSeq++;
            Object.assign(this, blank());
        },
    },
    template,
});
