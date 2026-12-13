// Paid-module dialogs: versions, AI vision, OCR, virus scan, backup, legal hold.
// Part of the fluxFilesApp() component; composed in ../main.js (see lib/compose.js).

export function moduleDialogs() {
    return {
        // ── Version history (paid `versioning` module) ────────────────────────
        // The panel (list, restore) is the lazy chunk assets/src/features/versions.
        showVersions: false,
        _versionsOpening: false,    // a chunk load is in flight: a second click must not open twice

        // The file and the disk are read at click time, not after the chunk loaded.
        async openVersionHistory(item) {
            if (!item || item.type === 'dir' || this._versionsOpening) return;
            const disk = this.currentDisk;
            this._versionsOpening = true;
            let ok;
            try { ok = await this.ensureFeature('versions', ['_openVersionHistory', 'restoreVersion']); } finally { this._versionsOpening = false; }
            if (ok) this._openVersionHistory(item, disk);
        },

        // ── AI Vision (paid `ai` module: bg-remove / upscale / smart-crop) ────
        // Paid `ai` module; gated the same way as every other paid module.
        showAiVision: false,
        aiVisionTarget: null,       // the file the panel was opened for
        aiVisionBusyOp: '',         // '' | 'bg_remove' | 'upscale' | 'smart_crop'
        aiVisionError: '',
        aiVisionErrorCode: '',
        aiVisionResultPath: '',     // path of the last successfully produced file

        // Raster-only, matches ImageOptimizer::isImage() server-side exactly
        // (no svg — /api/fm/ai-vision would 415 not_image on it).
        canAiVisionFile(file) {
            return this.aiVisionGate === 'on' && this._hasPerm('write') && !!file && file.type !== 'dir'
                && ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp'].includes(this._fileExt(file));
        },

        openAiVision(item) {
            if (!this.canAiVisionFile(item)) return;
            this.aiVisionTarget = item;
            this.showAiVision = true;
            this.aiVisionError = '';
            this.aiVisionErrorCode = '';
            this.aiVisionResultPath = '';
        },

        closeAiVision() {
            this.showAiVision = false;
        },

        async runAiVision(op) {
            if (!this.aiVisionTarget || this.aiVisionBusyOp) return;
            this.aiVisionBusyOp = op;
            this.aiVisionError = '';
            this.aiVisionErrorCode = '';
            this.aiVisionResultPath = '';
            const target = this.aiVisionTarget;   // the dialog may be reopened for another file meanwhile
            try {
                const data = await this.api('POST', '/api/fm/ai-vision', {
                    disk: this.currentDisk, path: target.key, op,
                });
                const result = data.path || '';
                if (this.aiVisionTarget === target) this.aiVisionResultPath = result;
                this.showToast(this.t('aivision.done'), 'success');
                this.postMessage('FM_EVENT', { event: 'aivision:done', key: target.key, op, result });
                this.loadFiles();
            } catch (e) {
                const message = e.message || this.t('error.generic');
                if (this.aiVisionTarget !== target) { this.showToast(message, 'error', 4000); return; }
                this.aiVisionError = message;
                this.aiVisionErrorCode = e.code || '';
            } finally {
                this.aiVisionBusyOp = '';
            }
        },

        get aiVisionErrorIsInstall() { return this._isInstallError(this.aiVisionErrorCode); },

        // ── OCR (paid `ocr` module: extract text from an image) ────────────────
        // Same three-state proGate + per-file surfacing as AI Vision. The server
        // runs tesseract on raster images only, so the UI offers it for those.
        showOcr: false,
        ocrTarget: null,
        ocrLang: 'eng',
        ocrBusy: false,
        ocrSaving: false,
        ocrText: null,              // null = not run yet; '' = ran, found no text
        ocrError: '',
        ocrErrorCode: '',
        // Tesseract language packs most installs ship (`eng` always). The server
        // sanitizes the value, so an uninstalled pack fails cleanly, not unsafely.
        ocrLanguages: ['eng', 'vie', 'fra', 'deu', 'spa', 'por', 'ita', 'nld', 'tur', 'rus', 'ara', 'hin', 'tha', 'jpn', 'kor', 'chi_sim'],

        canOcrFile(file) {
            return this.ocrGate === 'on' && this._hasPerm('write') && !!file && file.type !== 'dir'
                && ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'tif', 'tiff'].includes(this._fileExt(file));
        },

        openOcr(item) {
            if (!this.canOcrFile(item)) return;
            this.ocrTarget = item;
            this.ocrText = null;
            this.ocrError = '';
            this.ocrErrorCode = '';
            this.showOcr = true;
        },

        closeOcr() { this.showOcr = false; },

        async runOcr() {
            if (!this.ocrTarget || this.ocrBusy) return;
            this.ocrBusy = true;
            this.ocrError = '';
            this.ocrErrorCode = '';
            const target = this.ocrTarget;   // the dialog may be reopened for another file meanwhile
            try {
                const data = await this.api('POST', '/api/fm/ocr', {
                    disk: this.currentDisk, path: target.key, lang: this.ocrLang,
                });
                const text = (data && typeof data.text === 'string') ? data.text.trim() : '';
                // "Save as caption" writes ocrText to ocrTarget: never put another file's text there.
                if (this.ocrTarget === target) this.ocrText = text;
                this.postMessage('FM_EVENT', { event: 'ocr:done', key: target.key, chars: text.length });
            } catch (e) {
                const message = e.message || this.t('error.generic');
                if (this.ocrTarget !== target) { this.showToast(message, 'error', 4000); return; }
                this.ocrError = message;
                this.ocrErrorCode = e.code || '';
            } finally {
                this.ocrBusy = false;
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
            const m = target.meta || {};
            const caption = this.ocrText.slice(0, 4000);
            try {
                await this.api('PUT', '/api/fm/metadata', {
                    disk: this.currentDisk, key: target.key,
                    title: m.title ?? null, alt_text: m.alt_text ?? null, tags: m.tags ?? null, caption,
                });
                target.meta = { ...m, caption };
                this.metaRev++;
                if (this.detailFile && this.detailFile.key === target.key) {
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

        get ocrErrorIsInstall() { return this._isInstallError(this.ocrErrorCode); },

        // ── Virus scan (paid `virus` module) ──────────────────────────────────
        // Uploads are scanned server-side automatically when the token carries
        // allow_virus_scan (fail-closed — see FileManager::assertNoVirus()); this
        // adds an on-demand "scan now" for files already stored (uploaded before
        // scanning was on, or via a direct-to-bucket path no scan covers).
        showVirusScan: false,
        virusTarget: null,
        virusBusy: false,
        virusResult: null,          // { clean, threat, scanned_at }
        virusError: '',
        virusErrorCode: '',
        _virusSeq: 0,               // only the scan of the newest opening may paint

        // Effective per-file upload cap shown in the drop zone: the boot/URL maxUploadMb,
        // else the token's max_upload claim (what the server enforces), else the 10 MB default.
        get uploadMaxLabel() {
            const c = this.config && this.config.maxUploadMb;
            const t = parseInt(this._tokenPayload().max_upload, 10);
            return ((c > 0 ? c : (t > 0 ? t : 10))) + 'MB';
        },

        get uploadsAreScanned() { return this.tokenAllows('allow_virus_scan', false); },

        canVirusScanFile(file) {
            return this.virusGate === 'on' && this._hasPerm('read') && !!file && file.type !== 'dir';
        },

        openVirusScan(item) {
            if (!this.canVirusScanFile(item)) return;
            this.virusTarget = item;
            this.virusResult = null;
            this.virusError = '';
            this.virusErrorCode = '';
            this.showVirusScan = true;
            this._virusSeq++;
            this.virusBusy = false;   // a scan of the previous file may still be out
            this.runVirusScan();
        },

        closeVirusScan() { this.showVirusScan = false; },

        async runVirusScan() {
            if (!this.virusTarget || this.virusBusy) return;
            this.virusBusy = true;
            this.virusResult = null;
            this.virusError = '';
            this.virusErrorCode = '';
            const seq = this._virusSeq;
            const target = this.virusTarget;
            try {
                const result = await this.api('POST', '/api/fm/virus/scan', {
                    disk: this.currentDisk, path: target.key,
                });
                // Another file's "clean" must never show under this one. A threat found after the
                // dialog moved on or closed is still said.
                if (seq === this._virusSeq) this.virusResult = result;
                if ((seq !== this._virusSeq || !this.showVirusScan) && result && !result.clean) {
                    this.showToast(target.name + ': ' + this.t('virus.infected', { threat: result.threat || '' }), 'error', 10000);
                }
                this.postMessage('FM_EVENT', {
                    event: 'virus:scanned', key: target.key, clean: !!(result && result.clean),
                });
            } catch (e) {
                const message = e.message || this.t('error.generic');
                if (seq !== this._virusSeq || !this.showVirusScan) this.showToast(message, 'error', 4000);
                if (seq !== this._virusSeq) return;
                this.virusError = message;
                this.virusErrorCode = e.code || '';
            } finally {
                if (seq === this._virusSeq) this.virusBusy = false;
            }
        },

        get virusErrorIsInstall() { return this._isInstallError(this.virusErrorCode); },

        // ── Backup (paid `backup` module: sync a folder to another disk) ──────
        showBackup: false,
        backupTarget: null,         // the folder item ({ key: '' } = disk root)
        backupTo: '',
        backupOverwrite: false,
        backupBusy: false,
        backupResult: null,         // { copied, skipped, errors, bytes, truncated, … }
        backupError: '',
        backupErrorCode: '',

        // Destination choices = the token's OWN disks (the server re-checks), minus
        // the current one. Falls back to the configured list when the token is opaque.
        get backupDisks() {
            const own = this._tokenPayload().disks;
            const list = Array.isArray(own) && own.length ? own : ((this.config && this.config.disks) || []);
            return list.filter(d => d !== this.currentDisk);
        },

        canBackupFolder(item) {
            return this.backupGate === 'on' && this._hasPerm('read') && this._hasPerm('write')
                && !!item && item.type === 'dir' && this.backupDisks.length > 0;
        },

        openBackup(item) {
            if (!this.canBackupFolder(item)) return;
            this.backupTarget = item;
            this.backupTo = this.backupDisks[0] || '';
            this.backupOverwrite = false;
            this.backupResult = null;
            this.backupError = '';
            this.backupErrorCode = '';
            this.showBackup = true;
        },

        closeBackup() { this.showBackup = false; },

        async runBackup() {
            if (!this.backupTarget || !this.backupTo || this.backupBusy) return;
            this.backupBusy = true;
            this.backupResult = null;
            this.backupError = '';
            this.backupErrorCode = '';
            const target = this.backupTarget;   // the dialog may be reopened for another folder meanwhile
            const to = this.backupTo;
            try {
                const result = await this.api('POST', '/api/fm/backup', {
                    from_disk: this.currentDisk, to_disk: to,
                    path: target.key || '', overwrite: this.backupOverwrite,
                });
                if (this.backupTarget === target) this.backupResult = result;
                if (this.backupTarget !== target || !this.showBackup) {
                    this.showToast(this.t('backup.title') + ': ' + (target.key || '/') + ' \u2192 ' + to + '. ' + this.t('backup.result', {
                        copied: result.copied, skipped: result.skipped, errors: result.errors, size: this.formatSize(result.bytes || 0),
                    }), result.errors > 0 ? 'error' : 'success', 8000);
                }
                this.postMessage('FM_EVENT', { event: 'backup:done', key: target.key, to, result });
            } catch (e) {
                const message = e.message || this.t('error.generic');
                if (this.backupTarget !== target || !this.showBackup) this.showToast(message, 'error', 4000);
                if (this.backupTarget !== target) return;
                this.backupError = message;
                this.backupErrorCode = e.code || '';
            } finally {
                this.backupBusy = false;
            }
        },

        get backupErrorIsInstall() { return this._isInstallError(this.backupErrorCode); },

        // ── Legal hold (paid `legal-hold` module: place/release) ───────────────
        // Enforcement (blocking delete/trash/rename/move on a held path) is
        // free/core and already runs server-side without any of this UI; see
        // FileManager::assertNoActiveHold(). This is only the admin-facing
        // place/release surface, gated by canLegalHoldFile() (`audit` perm).
        showLegalHold: false,
        legalHoldTarget: null,   // the file/folder the panel was opened for
        legalHoldMode: 'view',   // 'view' | 'place' | 'release'
        legalHoldReason: '',
        legalHoldBusy: false,
        legalHoldError: '',
        legalHoldErrorCode: '',

        openLegalHold(item) {
            if (!this.canLegalHoldFile(item)) return;
            this.legalHoldTarget = item;
            this.legalHoldMode = 'view';
            this.legalHoldReason = '';
            this.legalHoldError = '';
            this.legalHoldErrorCode = '';
            this.showLegalHold = true;
        },

        closeLegalHold() {
            this.showLegalHold = false;
        },

        startPlaceLegalHold() {
            this.legalHoldMode = 'place';
            this.legalHoldReason = '';
            this.legalHoldError = '';
            this.legalHoldErrorCode = '';
        },

        startReleaseLegalHold() {
            this.legalHoldMode = 'release';
            this.legalHoldReason = '';
            this.legalHoldError = '';
            this.legalHoldErrorCode = '';
        },

        cancelLegalHoldForm() {
            this.legalHoldMode = 'view';
            this.legalHoldError = '';
            this.legalHoldErrorCode = '';
        },

        async placeLegalHold() {
            if (!this.legalHoldTarget || this.legalHoldBusy || !this.legalHoldReason.trim()) return;
            this.legalHoldBusy = true;
            this.legalHoldError = '';
            this.legalHoldErrorCode = '';
            const target = this.legalHoldTarget;   // the dialog may be reopened for another item meanwhile
            try {
                const data = await this.api('POST', '/api/fm/hold', {
                    disk: this.currentDisk, path: target.key, reason: this.legalHoldReason.trim(),
                });
                Object.assign(target, {
                    on_hold: true, hold_id: data.hold_id, hold_reason: data.reason,
                    hold_placed_by: data.placed_by, hold_placed_at: data.placed_at,
                });
                if (this.legalHoldTarget === target) this.legalHoldMode = 'view';
                this.showToast(this.t('legal_hold.placed'), 'success');
                this.postMessage('FM_EVENT', { event: 'legal_hold:placed', key: target.key, hold_id: data.hold_id });
                this.loadFiles();
            } catch (e) {
                const message = e.message || this.t('error.generic');
                if (this.legalHoldTarget !== target || !this.showLegalHold) this.showToast(message, 'error', 4000);
                if (this.legalHoldTarget !== target) return;
                this.legalHoldError = message;
                this.legalHoldErrorCode = e.code || '';
            } finally {
                this.legalHoldBusy = false;
            }
        },

        async releaseLegalHold() {
            if (!this.legalHoldTarget || !this.legalHoldTarget.hold_id || this.legalHoldBusy || !this.legalHoldReason.trim()) return;
            this.legalHoldBusy = true;
            this.legalHoldError = '';
            this.legalHoldErrorCode = '';
            const target = this.legalHoldTarget;
            try {
                await this.api('POST', '/api/fm/hold/release', {
                    disk: this.currentDisk, hold_id: target.hold_id, reason: this.legalHoldReason.trim(),
                });
                Object.assign(target, {
                    on_hold: false, hold_id: null, hold_reason: null, hold_placed_by: null, hold_placed_at: null,
                });
                if (this.legalHoldTarget === target) this.legalHoldMode = 'view';
                this.showToast(this.t('legal_hold.released'), 'success');
                this.postMessage('FM_EVENT', { event: 'legal_hold:released', key: target.key });
                this.loadFiles();
            } catch (e) {
                const message = e.message || this.t('error.generic');
                if (this.legalHoldTarget !== target || !this.showLegalHold) this.showToast(message, 'error', 4000);
                if (this.legalHoldTarget !== target) return;
                this.legalHoldError = message;
                this.legalHoldErrorCode = e.code || '';
            } finally {
                this.legalHoldBusy = false;
            }
        },

        get legalHoldErrorIsInstall() { return this._isInstallError(this.legalHoldErrorCode); },
    };
}
