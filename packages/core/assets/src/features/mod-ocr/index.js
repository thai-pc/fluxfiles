// Chunk "mod-ocr": the OCR panel (template.html) of the paid `ocr` module: extract text from an
// image, copy it, save it as the file's caption. Registered in core/modules.js and loaded the first
// time it opens for a file; core holds only that registration. Built by scripts/build-ui.sh into
// assets/ui/mod-ocr.min.js.
// The panel is bound to the file and the disk it was opened on (ocrTarget, ocrDisk).
import template from './template.html';

window.FluxFilesUI.__define('mod-ocr', {
    state: {
        showOcr: false,
        ocrDisk: '',
        ocrTarget: null,            // the file the panel was opened for
        ocrLang: 'eng',
        ocrBusy: false,
        ocrSaving: false,
        ocrText: null,              // null = not run yet; '' = ran, found no text
        ocrError: '',
        ocrErrorCode: '',
        // Tesseract language packs most installs ship (`eng` always). The server
        // sanitizes the value, so an uninstalled pack fails cleanly, not unsafely.
        ocrLanguages: ['eng', 'vie', 'fra', 'deu', 'spa', 'por', 'ita', 'nld', 'tur', 'rus', 'ara', 'hin', 'tha', 'jpn', 'kor', 'chi_sim'],
        _ocrSeq: 0,                 // only the run of the newest opening may paint
    },
    getters: {
        get ocrErrorIsInstall() { return this._isInstallError(this.ocrErrorCode); },
    },
    methods: {
        closeOcr() { this.showOcr = false; },

        async runOcr() {
            if (!this.ocrTarget || this.ocrBusy) return;
            this.ocrBusy = true;
            this.ocrError = '';
            this.ocrErrorCode = '';
            const seq = this._ocrSeq;   // the dialog may be reopened meanwhile
            const target = this.ocrTarget;
            try {
                const data = await this.api('POST', '/api/fm/ocr', {
                    disk: this.ocrDisk, path: target.key, lang: this.ocrLang,
                });
                const text = (data && typeof data.text === 'string') ? data.text.trim() : '';
                // "Save as caption" writes ocrText to ocrTarget: never put another file's text there.
                if (seq === this._ocrSeq) this.ocrText = text;
                this.postMessage('FM_EVENT', { event: 'ocr:done', key: target.key, chars: text.length });
            } catch (e) {
                const message = e.message || this.t('error.generic');
                if (seq !== this._ocrSeq) { this.showToast(message, 'error', 4000); return; }
                this.ocrError = message;
                this.ocrErrorCode = e.code || '';
            } finally {
                if (seq === this._ocrSeq) this.ocrBusy = false;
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
            const target = this.ocrTarget;
            const disk = this.ocrDisk;
            const m = target.meta || {};
            const caption = this.ocrText.slice(0, 4000);
            try {
                await this.api('PUT', '/api/fm/metadata', {
                    disk, key: target.key,
                    title: m.title ?? null, alt_text: m.alt_text ?? null, tags: m.tags ?? null, caption,
                });
                target.meta = { ...m, caption };
                this.metaRev++;
                if (this.currentDisk === disk && this.detailFile && this.detailFile.key === target.key) {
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
    },
    // Called by openModule() with what was read at click time.
    open(item, disk) {
        // The same file again while its text is still being extracted: show that run, keep it.
        if (this.ocrBusy && this.ocrDisk === disk && this.ocrTarget && this.ocrTarget.key === item.key) {
            this.ocrTarget = item;
            this.showOcr = true;
            return;
        }
        this._ocrSeq++;
        this.ocrDisk = disk;
        this.ocrTarget = item;
        this.ocrBusy = false;
        this.ocrText = null;
        this.ocrError = '';
        this.ocrErrorCode = '';
        this.showOcr = true;
    },
    close() { this.closeOcr(); },
    template,
});
