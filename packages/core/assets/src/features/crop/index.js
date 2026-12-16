// Chunk "crop": the inline crop editor, the Crop tab of the detail panel (template.html).
// Loaded the first time the tab opens (core/imageedit.js openImageTab()). Built by
// scripts/build-ui.sh into assets/ui/crop.min.js. The headless FM_COMMAND crop stays in core.
import template from './template.html';

const blank = () => ({
    cropActive: false,
    cropSaving: false,
    cropData: { x: 0, y: 0, w: 0, h: 0 },
    cropAspect: null,           // null = free, '1:1', '16:9', '4:3'
    _cropDragging: false,
    _cropStart: { x: 0, y: 0 },
    _cropImgRect: null,
    _cropNatW: 0,
    _cropNatH: 0,
});

window.FluxFilesUI.__define('crop', {
    state: {
        ...blank(),
        _cropSeq: 0,            // a save answered after an account switch is dropped
    },
    getters: {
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

        get cropInfo() {
            const d = this.cropData;
            if (d.w <= 0 || d.h <= 0) return '';
            return d.w + ' x ' + d.h + 'px';
        },
    },
    methods: {
        initCrop() {
            this.cropActive = true;
            this.cropData = { x: 0, y: 0, w: 0, h: 0 };
            this.cropAspect = null;
            // Unknown until this file's image has loaded; the previous one's size must not be used.
            this._cropNatW = 0;
            this._cropNatH = 0;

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

                if (img.complete && img.naturalWidth) load();
                else img.onload = load;
            });
        },

        cancelCrop() {
            this.cropActive = false;
        },

        // Pointer Events: mouse, finger and pen share one path. A finger or pen drag is captured
        // so it keeps tracking outside the box; a mouse drag still ends when it leaves, as before.
        cropMouseDown(e) {
            const container = this.$refs.cropContainer;
            if (!container || !e.isPrimary) return;
            if (e.pointerType !== 'mouse') container.setPointerCapture(e.pointerId);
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
            if (!this._cropDragging || !this._cropImgRect || !e.isPrimary) return;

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

        cropMouseUp(e) {
            if (e && !e.isPrimary) return;   // a second finger lifting does not end the drag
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

        async saveCrop(mode) {
            const d = this.cropData;
            if (!this._cropNatW || !this._cropNatH || d.w <= 0 || d.h <= 0) return;

            this.cropSaving = true;
            const seq = this._cropSeq;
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
                if (seq !== this._cropSeq) return;   // another account by now

                this.postMessage('FM_EVENT', {
                    event: 'crop:done',
                    key: result.key,
                    width: result.width,
                    height: result.height
                });

                this.cropActive = false;
                this.loadFiles();
            } catch (err) {
                if (seq !== this._cropSeq) return;
                console.error('FluxFiles: Crop failed', err);
                this.showToast(this.t('crop.failed', { message: err.message }) || ('Crop failed: ' + err.message), 'error', 4000);
            } finally {
                if (seq === this._cropSeq) this.cropSaving = false;
            }
        },

        // Another user, tenant or server (core/nav.js _leaveSession): nothing of the old one stays.
        _dropCrop() {
            this._cropSeq++;
            Object.assign(this, blank());
        },
    },
    template,
});
