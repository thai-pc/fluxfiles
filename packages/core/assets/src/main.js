// SOURCE of assets/fm.js and assets/fm.min.js. The page serves the generated,
// committed IIFE bundles, NOT this file. After editing run
// `bash scripts/build-ui.sh` and commit the result (CI's "UI assets are fresh" job
// fails otherwise). FLUXFILES_DEBUG=1 serves the readable (unminified) fm.js.

import { compose } from './lib/compose.js';
import { createEnv } from './core/env.js';
import { state } from './core/state.js';
import { i18n } from './core/i18n.js';
import { boot } from './core/boot.js';
import { api } from './core/api.js';
import { list } from './core/list.js';
import { tree } from './core/tree.js';
import { dnd } from './core/dnd.js';
import { nav } from './core/nav.js';
import { urls } from './core/urls.js';
import { picker } from './core/picker.js';
import { selection } from './core/selection.js';
import { menu } from './core/menu.js';
import { upload } from './core/upload.js';
import { fileops } from './core/fileops.js';
import { imageedit } from './core/imageedit.js';
import { hostCommands } from './core/host.js';

// Base URL of the assets/ directory this very file was served from. The lazy
// loader below (CodeMirror) fetch vendored copies relative to it rather
// than hardcoding '../assets/vendor': under the Laravel and WordPress proxies
// fm.js is served from an absolute route, where a '../' relative to the *page*
// resolves somewhere else entirely. `document.currentScript` is evaluated while
// this file is being parsed, so it is still the <script> tag that loaded us.
const FM_ASSETS_BASE = (function () {
    try {
        const src = document.currentScript && document.currentScript.src;
        if (src) {
            // Strip the filename and any ?v= cache-buster.
            return new URL('.', src.split('?')[0]).href.replace(/\/$/, '');
        }
    } catch (e) { /* fall through */ }
    return '../assets';
})();

// CodeMirror instances, keyed by the raw Alpine component (see _cmGet()).
const _cmStore = new WeakMap();

// Content hashes of the lazily loaded vendor trees (assets/vendor/<name>/). They are
// the ?v= of those files, so a vendor-only update changes the URL even when this
// file is unchanged (the long-lived `immutable` cache can't pin an old
// CodeMirror). Rewritten by scripts/build-ui.sh; tests/unit/test-vendor-ver.php
// fails when they no longer match the files.
const FM_VENDOR_VER = { codemirror: 'c85a77bda6' }; // vendor-ver

// One collator for every name sort. `a.localeCompare(b, undefined, {numeric:true})`
// builds a fresh collator per call, which made a 2,000-row sort ~15x slower.
// Locale `undefined` = the browser default, exactly what localeCompare used.
const FM_COLLATOR = new Intl.Collator(undefined, { numeric: true });

// Decoded JWT payload, memoised per token string. Read by tokenAllows() and every
// *Gate getter during renders (26 call sites); kept outside the Alpine component so
// filling it never writes reactive state while a template is evaluating.
const _tokenPayloadCache = { token: null, payload: {} };

function fluxFilesApp() {
    const env = createEnv();
    // Still local to this file: the members below (sorting) use it.
    const { _sortMemo } = env;

    // Parts keep the order the members had in the old single object literal. compose()
    // copies descriptors, so getters stay getters (see lib/compose.js).
    return compose({}, state(env), i18n(env), boot(env), api(env), list(env), tree(), dnd(), nav(), urls(), picker(), selection(env), menu(), upload(), fileops(), imageedit(), hostCommands(), {

        // Utility
        // Activity log (audit) — decode the JWT payload client-side (cosmetic only;
        // the server enforces the 'audit' permission) to know whether to show it.
        // Pick the disk(s) to open from what the host asked for AND what the token allows.
        // Hosts and adapters (SDK, React, Vue) send disk 'local' / disks ['local'] when the
        // integrator passes nothing, and `?token=` alone implied 'local' too, so a token
        // scoped to e.g. ['r2'] opened on 'local' and got "Access denied to this storage
        // disk". A requested disk the token does not grant would be refused by the server
        // anyway, so fall back to the token's first disk. An opaque/claim-less token keeps
        // the request as is (the server's default is ['local']).
        _resolveDisks(requestedDisk, requestedList) {
            const own = this._tokenPayload().disks;
            const asked = Array.isArray(requestedList) ? requestedList.filter(Boolean) : [];
            if (!Array.isArray(own) || !own.length) {
                const list = asked.length ? asked : ['local'];
                return { disk: requestedDisk || list[0], disks: list };
            }
            let list = asked.filter(d => own.includes(d));
            if (!list.length) list = own.slice();
            const disk = (requestedDisk && own.includes(requestedDisk)) ? requestedDisk : list[0];
            if (!list.includes(disk)) list.unshift(disk);
            return { disk, disks: list };
        },
        _tokenPayload() {
            if (_tokenPayloadCache.token === this.token) return _tokenPayloadCache.payload;
            const payload = Object.freeze(this._decodeTokenPayload());
            _tokenPayloadCache.token = this.token;
            _tokenPayloadCache.payload = payload;
            return payload;
        },

        _decodeTokenPayload() {
            try {
                const seg = (this.token || '').split('.')[1] || '';
                const b64 = seg.replace(/-/g, '+').replace(/_/g, '/');
                const pad = b64.length % 4 ? '='.repeat(4 - (b64.length % 4)) : '';
                // atob() yields one char per byte; decode as UTF-8 (Node/jose emit raw UTF-8).
                const bin = atob(b64 + pad);
                const bytes = Uint8Array.from(bin, (c) => c.charCodeAt(0));
                return JSON.parse(new TextDecoder().decode(bytes)) || {};
            } catch (_) {
                return {};
            }
        },

        get canAudit() {
            const perms = this._tokenPayload().perms;
            return Array.isArray(perms) && perms.includes('audit');
        },

        // Inline video/audio preview is on unless the token disables it.
        get mediaPreviewEnabled() {
            const v = this._tokenPayload().media_preview;
            return v === undefined ? true : !!v;
        },

        // TTL (seconds) used when re-presigning an expiring media URL. Falls back
        // to 2h when the token doesn't set preview_url_ttl.
        get previewUrlTtl() {
            const t = parseInt(this._tokenPayload().preview_url_ttl, 10);
            return (t && t > 0) ? t : 7200;
        },

        // Max file size (MB) eligible for inline media preview; larger files show
        // a download placeholder instead. Falls back to 500MB.
        get maxPreviewMb() {
            const m = parseInt(this._tokenPayload().max_preview_mb, 10);
            return (m && m > 0) ? m : 500;
        },

        // True when a media file is too big to preview inline (size known + over cap).
        mediaTooLarge(file) {
            if (!file || !file.size) return false;
            return file.size > this.maxPreviewMb * 1024 * 1024;
        },

        async openActivity() {
            this.showActivity = true;
            this.activityError = '';
            await this.loadActivity();
        },

        async loadActivity() {
            this.activityLoading = true;
            this.activityError = '';
            try {
                const q = new URLSearchParams({ limit: '200' });
                const f = this.activityFilter;
                if (f.action) q.set('action', f.action);
                if (f.path) q.set('path', f.path);
                if (f.from) { const t = Date.parse(f.from); if (!isNaN(t)) q.set('from', String(Math.floor(t / 1000))); }
                if (f.to) { const t = Date.parse(f.to); if (!isNaN(t)) q.set('to', String(Math.floor(t / 1000))); }
                const data = await this.api('GET', '/api/fm/audit?' + q.toString());
                this.activityEntries = Array.isArray(data) ? data : [];
            } catch (e) {
                this.activityError = e.message || this.t('error.generic');
                this.activityEntries = [];
            } finally {
                this.activityLoading = false;
            }
        },

        closeActivity() {
            this.showActivity = false;
        },

        async openComplianceScorecard() {
            this.showComplianceScorecard = true;
            this.complianceError = '';
            await this.loadComplianceScorecard();
        },

        async loadComplianceScorecard() {
            this.complianceLoading = true;
            this.complianceError = '';
            try {
                const data = await this.api('GET', '/api/fm/compliance/scorecard');
                this.complianceData = data || null;
            } catch (e) {
                this.complianceError = e.message || this.t('error.generic');
                this.complianceData = null;
            } finally {
                this.complianceLoading = false;
            }
        },

        closeComplianceScorecard() {
            this.showComplianceScorecard = false;
        },

        // Localised label for a compliance item id (virus_scan/c2pa/…). Falls
        // back to the raw id so a new server-side row never shows blank.
        complianceItemLabel(id) {
            const k = 'compliance.item.' + id;
            const v = this.t(k);
            return v === k ? id : v;
        },

        // Localised reason string for an `off`/`locked` row's `why_not` code.
        complianceReasonLabel(whyNot) {
            if (!whyNot) return '';
            const k = 'compliance.reason_' + whyNot;
            const v = this.t(k);
            return v === k ? whyNot : v;
        },

        async copyComplianceSnippet(snippet) {
            if (!snippet) return;
            await this._copyText(snippet);
        },

        // Bucket Doctor — diagnose the current disk's backend (write perm gated
        // server-side; the button is shown when the token can write).
        get canDiagnose() {
            const perms = this._tokenPayload().perms;
            return Array.isArray(perms) && perms.includes('write');
        },

        async openDoctor() {
            this.showDoctor = true;
            this.doctorReport = null;
            this.doctorError = '';
            this.aiTestResult = null; // never auto-runs: every AI test is a paid provider call
            await this.loadDoctor();
        },

        // Localised label for a doctor check id (reachability/write/…); the raw id
        // is the fallback when a translation is missing. The check `message`/`fix`
        // stay in English (they carry the provider's own technical/AWS detail).
        doctorLabel(id) {
            const k = 'doctor.check.' + id;
            const v = this.t(k);
            return v === k ? id : v;
        },
        // Localised label for an audit action code (upload/rename/chmod/…). Falls
        // back to the raw code so a new server action never shows blank.
        auditActionLabel(action) {
            if (!action) return '—';
            const k = 'audit.action.' + action;
            const v = this.t(k);
            return v === k ? action : v;
        },

        async loadDoctor() {
            this.doctorLoading = true;
            this.doctorError = '';
            try {
                const data = await this.api('GET', '/api/fm/disk/doctor?disk=' + encodeURIComponent(this.currentDisk));
                this.doctorReport = data || null;
            } catch (e) {
                this.doctorError = e.message || this.t('error.generic');
                this.doctorReport = null;
            } finally {
                this.doctorLoading = false;
            }
        },

        // Manual AI connection test (one tiny real vision call, 2/min server-side).
        // A failed test is HTTP 200 with ok:false; only the gate itself throws.
        async runAiTest() {
            if (this.aiTesting) return;
            this.aiTesting = true;
            this.aiTestResult = null;
            try {
                this.aiTestResult = await this.api('POST', '/api/fm/ai/test', { disk: this.currentDisk });
            } catch (e) {
                this.aiTestResult = { ok: false, code: null, message: e.message || this.t('error.generic') };
            } finally {
                this.aiTesting = false;
            }
        },

        // Localised line for an AI test failure: the error.<code> headline.
        aiTestMessage(r) {
            if (!r || r.ok) return '';
            const k = 'error.' + r.code;
            const v = r.code ? this.t(k, r.params || {}) : '';
            return v && v !== k ? v : (r.message || this.t('error.generic'));
        },

        // Localised fix hint by code. The "model not found" hint that depends on the
        // default model (none, or the failing one) is server-written English: keep it.
        aiTestHint(r) {
            if (!r || r.ok || !r.code) return '';
            const p = r.params || {};
            const generic = r.code === 'ai_model_not_found'
                && (p.reason === 'api_version' || !p.default_model || p.model === p.default_model);
            const k = 'ai_test.hint.' + r.code;
            const v = generic ? k : this.t(k, p);
            return v !== k ? v : (r.hint || '');
        },

        closeDoctor() {
            this.showDoctor = false;
        },

        async _copyText(text) {
            try {
                await navigator.clipboard.writeText(text);
            } catch (_) {
                const ta = document.createElement('textarea');
                ta.value = text;
                document.body.appendChild(ta);
                ta.select();
                document.execCommand('copy');
                document.body.removeChild(ta);
            }
            this.showToast(this.t('copy.copied'), 'success');
        },

        // Trash (soft-delete) — gated by the 'delete' permission.
        get canManageTrash() {
            const perms = this._tokenPayload().perms;
            return Array.isArray(perms) && perms.includes('delete');
        },

        // ── Import from URL ─────────────────────────────────────────────────
        get canImport() {
            return !!this._tokenPayload().allow_url_import;
        },

        openUrlImport() {
            this.urlImportUrl = '';
            this.urlImportError = '';
            this.urlImportResult = null;
            this.urlImportState = 'input';
            this.showUrlImport = true;
            this.$nextTick(() => { try { this.$refs.urlImportInput?.focus(); } catch (e) {} });
        },
        closeUrlImport() { this.showUrlImport = false; },

        async importUrl() {
            const url = (this.urlImportUrl || '').trim();
            if (!url || this.urlImportState === 'importing') return;
            // allowedTypes in picker mode: judge by the URL's file extension when it has one.
            let importName = '';
            try { importName = decodeURIComponent(new URL(url).pathname.split('/').pop() || ''); } catch (e) { /* server validates the URL */ }
            if (this._typeExt(importName) && !this._typeAllowed({ name: importName, type: 'file' })) {
                this.urlImportState = 'error';
                this.urlImportError = this.t('error.type_not_allowed', { name: importName });
                return;
            }
            this.urlImportState = 'importing';
            this.urlImportError = '';
            try {
                const res = await this.api('POST', '/api/fm/import-url', {
                    disk: this.currentDisk,
                    path: this.currentPath,
                    url: url
                });
                this.urlImportResult = res;
                this.urlImportState = 'success';
                this.showToast(this.t('import.success'), 'success');
                this.postMessage('FM_EVENT', { event: 'import:done', key: res && res.key });
                this.loadFiles();
                this.loadQuota();
            } catch (err) {
                this.urlImportState = 'error';
                this.urlImportError = err.message || this.t('error.import_failed');
            }
        },

        async openTrash() {
            this.showTrash = true;
            this.trashError = '';
            await this.loadTrash();
        },

        async loadTrash() {
            this.trashLoading = true;
            this.trashError = '';
            try {
                const data = await this.api('GET', '/api/fm/trash/list?disk=' + encodeURIComponent(this.currentDisk));
                this.trashEntries = Array.isArray(data) ? data : [];
            } catch (e) {
                this.trashError = e.message || this.t('error.generic');
                this.trashEntries = [];
            } finally {
                this.trashLoading = false;
            }
        },

        closeTrash() {
            this.showTrash = false;
        },

        async restoreItem(id) {
            try {
                const r = await this.api('POST', '/api/fm/trash/restore', { disk: this.currentDisk, trash_id: id });
                this.showToast(this.t('trash.restored'), 'success');
                this.postMessage('FM_EVENT', { event: 'restore:done', key: r && r.key });
                await this.loadTrash();
                this.loadFiles();
                this.loadQuota();
            } catch (e) {
                this.showToast(e.message || this.t('error.generic'), 'error', 4000);
            }
        },

        async purgeItem(id) {
            try {
                await this.api('POST', '/api/fm/trash/purge', { disk: this.currentDisk, trash_id: id });
                this.showToast(this.t('trash.purged'), 'success');
                await this.loadTrash();
                this.loadQuota();
            } catch (e) {
                this.showToast(e.message || this.t('error.generic'), 'error', 4000);
            }
        },

        async emptyTrashAll() {
            try {
                await this.api('POST', '/api/fm/trash/empty', { disk: this.currentDisk });
                this.showToast(this.t('trash.emptied'), 'success');
                await this.loadTrash();
                this.loadQuota();
            } catch (e) {
                this.showToast(e.message || this.t('error.generic'), 'error', 4000);
            }
        },

        // ── Version history (paid `versioning` module) ────────────────────────
        showVersions: false,
        versionTarget: null,        // the file the panel was opened for
        versionEntries: [],
        versionsLoading: false,
        versionsError: '',
        versionsErrorCode: '',

        openVersionHistory(item) {
            if (!item || item.type === 'dir') return;
            this.versionTarget = item;
            this.showVersions = true;
            this.versionsError = '';
            this.versionsErrorCode = '';
            this.loadVersions();
        },

        closeVersions() {
            this.showVersions = false;
        },

        async loadVersions() {
            if (!this.versionTarget) return;
            this.versionsLoading = true;
            this.versionsError = '';
            this.versionsErrorCode = '';
            try {
                const data = await this.api('GET', '/api/fm/versions?disk=' + encodeURIComponent(this.currentDisk)
                    + '&path=' + encodeURIComponent(this.versionTarget.key));
                this.versionEntries = Array.isArray(data.versions) ? data.versions : [];
            } catch (e) {
                this.versionEntries = [];
                this.versionsError = e.message || this.t('error.generic');
                this.versionsErrorCode = e.code || '';
            } finally {
                this.versionsLoading = false;
            }
        },

        async restoreVersion(id) {
            if (!this.versionTarget) return;
            if (!window.confirm(this.t('versions.restore_confirm'))) return;
            try {
                await this.api('POST', '/api/fm/versions/restore', {
                    disk: this.currentDisk, path: this.versionTarget.key, version_id: id,
                });
                this.showToast(this.t('versions.restored'), 'success');
                this.postMessage('FM_EVENT', { event: 'version:restored', key: this.versionTarget.key, version_id: id });
                await this.loadVersions();
                this.loadFiles();
            } catch (e) {
                this.showToast(e.message || this.t('error.generic'), 'error', 4000);
            }
        },

        get versionsErrorIsInstall() { return this._isInstallError(this.versionsErrorCode); },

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
            try {
                const data = await this.api('POST', '/api/fm/ai-vision', {
                    disk: this.currentDisk, path: this.aiVisionTarget.key, op,
                });
                this.aiVisionResultPath = data.path || '';
                this.showToast(this.t('aivision.done'), 'success');
                this.postMessage('FM_EVENT', { event: 'aivision:done', key: this.aiVisionTarget.key, op, result: this.aiVisionResultPath });
                this.loadFiles();
            } catch (e) {
                this.aiVisionError = e.message || this.t('error.generic');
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
            try {
                const data = await this.api('POST', '/api/fm/ocr', {
                    disk: this.currentDisk, path: this.ocrTarget.key, lang: this.ocrLang,
                });
                this.ocrText = (data && typeof data.text === 'string') ? data.text.trim() : '';
                this.postMessage('FM_EVENT', { event: 'ocr:done', key: this.ocrTarget.key, chars: this.ocrText.length });
            } catch (e) {
                this.ocrError = e.message || this.t('error.generic');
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
            const m = this.ocrTarget.meta || {};
            const caption = this.ocrText.slice(0, 4000);
            try {
                await this.api('PUT', '/api/fm/metadata', {
                    disk: this.currentDisk, key: this.ocrTarget.key,
                    title: m.title ?? null, alt_text: m.alt_text ?? null, tags: m.tags ?? null, caption,
                });
                this.ocrTarget.meta = { ...m, caption };
                if (this.detailFile && this.detailFile.key === this.ocrTarget.key) {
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
            this.runVirusScan();
        },

        closeVirusScan() { this.showVirusScan = false; },

        async runVirusScan() {
            if (!this.virusTarget || this.virusBusy) return;
            this.virusBusy = true;
            this.virusResult = null;
            this.virusError = '';
            this.virusErrorCode = '';
            try {
                this.virusResult = await this.api('POST', '/api/fm/virus/scan', {
                    disk: this.currentDisk, path: this.virusTarget.key,
                });
                this.postMessage('FM_EVENT', {
                    event: 'virus:scanned', key: this.virusTarget.key,
                    clean: !!(this.virusResult && this.virusResult.clean),
                });
            } catch (e) {
                this.virusError = e.message || this.t('error.generic');
                this.virusErrorCode = e.code || '';
            } finally {
                this.virusBusy = false;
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
            try {
                this.backupResult = await this.api('POST', '/api/fm/backup', {
                    from_disk: this.currentDisk, to_disk: this.backupTo,
                    path: this.backupTarget.key || '', overwrite: this.backupOverwrite,
                });
                this.postMessage('FM_EVENT', { event: 'backup:done', key: this.backupTarget.key, to: this.backupTo, result: this.backupResult });
            } catch (e) {
                this.backupError = e.message || this.t('error.generic');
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
            try {
                const data = await this.api('POST', '/api/fm/hold', {
                    disk: this.currentDisk, path: this.legalHoldTarget.key, reason: this.legalHoldReason.trim(),
                });
                Object.assign(this.legalHoldTarget, {
                    on_hold: true, hold_id: data.hold_id, hold_reason: data.reason,
                    hold_placed_by: data.placed_by, hold_placed_at: data.placed_at,
                });
                this.legalHoldMode = 'view';
                this.showToast(this.t('legal_hold.placed'), 'success');
                this.postMessage('FM_EVENT', { event: 'legal_hold:placed', key: this.legalHoldTarget.key, hold_id: data.hold_id });
                this.loadFiles();
            } catch (e) {
                this.legalHoldError = e.message || this.t('error.generic');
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
            try {
                await this.api('POST', '/api/fm/hold/release', {
                    disk: this.currentDisk, hold_id: this.legalHoldTarget.hold_id, reason: this.legalHoldReason.trim(),
                });
                Object.assign(this.legalHoldTarget, {
                    on_hold: false, hold_id: null, hold_reason: null, hold_placed_by: null, hold_placed_at: null,
                });
                this.legalHoldMode = 'view';
                this.showToast(this.t('legal_hold.released'), 'success');
                this.postMessage('FM_EVENT', { event: 'legal_hold:released', key: this.legalHoldTarget.key });
                this.loadFiles();
            } catch (e) {
                this.legalHoldError = e.message || this.t('error.generic');
                this.legalHoldErrorCode = e.code || '';
            } finally {
                this.legalHoldBusy = false;
            }
        },

        get legalHoldErrorIsInstall() { return this._isInstallError(this.legalHoldErrorCode); },

        formatSize(bytes) {
            if (!bytes) return '0 B';
            const units = ['B', 'KB', 'MB', 'GB'];
            let i = 0;
            let size = bytes;
            while (size >= 1024 && i < units.length - 1) {
                size /= 1024;
                i++;
            }
            return size.toFixed(i === 0 ? 0 : 1) + ' ' + units[i];
        },

        formatDate(ts) {
            if (!ts) return '';
            const d = new Date(ts * 1000);
            return d.toLocaleDateString() + ' ' + d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
        },

        fileIcon(file) {
            if (file.type === 'dir') return 'folder';
            const ext = (file.name || '').split('.').pop()?.toLowerCase();
            const imageExts = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg', 'bmp'];
            const videoExts = ['mp4', 'webm', 'mov', 'avi'];
            const audioExts = ['mp3', 'wav', 'ogg', 'flac'];
            const docExts = ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx'];

            if (imageExts.includes(ext)) return 'image';
            if (videoExts.includes(ext)) return 'video';
            if (audioExts.includes(ext)) return 'audio';
            if (docExts.includes(ext)) return 'document';
            return 'file';
        },

        /** @param {unknown} v */
        _searchableMetaField(v) {
            if (v == null || v === '') return '';
            return typeof v === 'string' ? v : String(v);
        },

        // Does a file match the current type filter?
        _matchTypeFilter(file) {
            if (!this.typeFilter || this.typeFilter === 'all') return true;
            const kind = this.fileIcon(file); // 'image' | 'video' | 'audio' | 'document' | 'file'
            if (this.typeFilter === 'other') return kind === 'file';
            return kind === this.typeFilter;
        },

        // Sort files by sortBy / sortDir. Sort keys are computed once per item (not per
        // comparison) and names go through the shared collator. Ordering is identical to
        // the old per-pair comparator: name -> natural order; others -> key, then name asc.
        _sortFiles(arr) {
            const by = this.sortBy;
            const dir = this.sortDir === 'desc' ? -1 : 1;
            const keyed = arr.map(f => {
                const n = String(f.name || '').toLowerCase();
                let k = n;
                if (by === 'date') {
                    // Modified time, like the server's sort — the two must agree or
                    // pages the server cut would interleave as they load.
                    k = Number(f.modified || f.created || 0);
                } else if (by === 'size') {
                    k = Number(f.size || 0);
                } else if (by === 'type') {
                    k = this.fileIcon(f) || '';
                }
                return { f, n, k };
            });
            if (by === 'date' || by === 'size' || by === 'type') {
                keyed.sort((x, y) => {
                    if (x.k < y.k) return -1 * dir;
                    if (x.k > y.k) return 1 * dir;
                    // Stable tie-break by name
                    return FM_COLLATOR.compare(x.n, y.n);
                });
            } else {
                keyed.sort((x, y) => FM_COLLATOR.compare(x.n, y.n) * dir);
            }
            return keyed.map(o => o.f);
        },

        // Re-sort only when the filtered rows or the sort params changed. The filter
        // pass is cheap and always runs (so search/meta edits are seen); the expensive
        // sort is skipped when the same rows come back in the same order.
        _memoSorted(slot, arr, sorter) {
            // _listRev: an in-place edit of a sort key on a row that stays in `files`
            // (the editor's save changes `size`) bumps it, so the memo can't serve a stale order.
            const sig = this.sortBy + '|' + this.sortDir + '|' + this._listRev;
            const src = slot.src;
            if (slot.out && slot.sig === sig && src.length === arr.length) {
                let same = true;
                for (let i = 0; i < arr.length; i++) {
                    if (src[i] !== arr[i]) { same = false; break; }
                }
                if (same) return slot.out;
            }
            slot.src = arr;
            slot.sig = sig;
            slot.out = sorter(arr);
            return slot.out;
        },

        get filteredFiles() {
            const q = (this.searchQuery || '').toLowerCase();
            const arr = this.files.filter(f => {
                if (!this._matchTypeFilter(f)) return false;
                // Picker with allowedTypes: hide what could not be selected anyway.
                if (!this._typeAllowed(f)) return false;
                if (!q) return true;
                const name = (f.name != null && f.name !== '') ? String(f.name) : '';
                if (name.toLowerCase().includes(q)) return true;
                if (f.key && String(f.key).toLowerCase().includes(q)) return true;
                if (f.meta) {
                    const m = f.meta;
                    const fields = [
                        this._searchableMetaField(m.title),
                        this._searchableMetaField(m.alt_text),
                        this._searchableMetaField(m.caption),
                        this._searchableMetaField(m.tags),
                    ];
                    for (const s of fields) {
                        if (s && s.toLowerCase().includes(q)) return true;
                    }
                }
                return false;
            });
            // Server-ordered pages are already in order; re-sorting them here would
            // move every new page's rows into the middle as it arrives.
            return this._listOrderLocal ? this._memoSorted(_sortMemo.files, arr, a => this._sortFiles(a)) : arr;
        },

        isPreviewable(file, type) {
            if (!file || !file.name || file.type === 'dir') return false;
            // Tenant can disable inline media preview via the media_preview claim.
            if ((type === 'video' || type === 'audio') && !this.mediaPreviewEnabled) return false;
            const ext = file.name.split('.').pop()?.toLowerCase();
            const map = {
                image: ['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg', 'bmp'],
                video: ['mp4', 'webm', 'mov'],
                audio: ['mp3', 'wav', 'ogg', 'flac', 'aac'],
                pdf: ['pdf']
            };
            return (map[type] || []).includes(ext);
        },

        /**
         * Silently re-presign an expiring media URL when a <video>/<audio>
         * element errors mid-playback. S3/R2 GET URLs are presigned and expire
         * (default ~1h), so a long video — or one paused past expiry — would 403
         * and stop. We re-fetch a fresh URL via /presign, swap it in, and restore
         * the playhead + play state so the swap is seamless. Local/static URLs
         * never expire, so we no-op on them; a small retry cap stops looping on a
         * genuinely unplayable file.
         */
        async refreshMediaSrc(file, el) {
            if (!file || !el) return;
            const src = el.currentSrc || el.src || '';
            // Only expiring URLs are worth refreshing: S3-style presigned query
            // params, or a gated-local/SFTP /api/fm/stream?token= link (also
            // short-lived — see StreamToken).
            if (!/[?&](X-Amz-|Signature=)/.test(src) && !/\/api\/fm\/stream\?.*\btoken=/.test(src)) return;
            if (el._ffRefreshing) return;
            el._ffRefreshTries = (el._ffRefreshTries || 0) + 1;
            if (el._ffRefreshTries > 2) return;   // likely unplayable — stop retrying
            el._ffRefreshing = true;

            const at = el.currentTime || 0;
            const wasPlaying = !el.paused && !el.ended;
            try {
                const data = await this.api('POST', '/api/fm/presign', {
                    disk: this.currentDisk,
                    path: file.key,
                    method: 'GET',
                    ttl: this.previewUrlTtl,
                });
                if (!data || !data.url) return;

                // Restore the playhead once the fresh source has loaded.
                const restore = () => {
                    el.removeEventListener('loadedmetadata', restore);
                    try { if (at > 0) el.currentTime = at; } catch (e) { /* seek may be denied */ }
                    if (wasPlaying) { el.play().catch(() => {}); }
                };
                el.addEventListener('loadedmetadata', restore);

                // Update the model; Alpine re-binds :src on the same element in place.
                const fresh = this._absUrl(data.url);
                if (!fresh) return;
                if (file === this.detailFile) { this.detailFile.url = fresh; }
                else { file.url = fresh; }
            } catch (e) {
                // Silent: leave the native error UI; the user can re-open the file.
            } finally {
                el._ffRefreshing = false;
            }
        },

        get filteredFolders() {
            // Folders are always listed regardless of type filter; we only apply search filter + sort.
            const q = (this.searchQuery || '').toLowerCase();
            const arr = q ? this.folders.filter(f => {
                const name = (f.name != null && f.name !== '') ? String(f.name) : '';
                if (name.toLowerCase().includes(q)) return true;
                if (f.key && String(f.key).toLowerCase().includes(q)) return true;
                return false;
            }) : this.folders.slice();
            if (!this._listOrderLocal) return arr;   // server order (see filteredFiles)
            // For folders, 'size'/'type' sort falls back to name (folders have no size/type).
            return this._memoSorted(_sortMemo.folders, arr, a => this._sortFolders(a));
        },

        _sortFolders(arr) {
            const byDate = this.sortBy === 'date';
            const dir = this.sortDir === 'desc' ? -1 : 1;
            const keyed = arr.map(f => ({
                f,
                n: String(f.name || '').toLowerCase(),
                t: byDate ? Number(f.modified || f.created || 0) : 0,
            }));
            keyed.sort((x, y) => {
                if (byDate && x.t !== y.t) return (x.t < y.t ? -1 : 1) * dir;
                return FM_COLLATOR.compare(x.n, y.n) * dir;
            });
            return keyed.map(o => o.f);
        },

        // Basename of a search row (file or folder) for name sorting.
        _searchName(row) {
            const raw = row.name || row.file_key || row.dir_key || row.key || '';
            return String(raw).split('/').pop().toLowerCase();
        },

        // Search results respect the active sort. File rows carry size/modified from
        // the index (core >= 0.2.9); rows from an older index without them fall back
        // to name. Folder search rows have no size/date, so they sort by name.
        get sortedSearchResults() {
            const rows = Array.isArray(this.searchResults) ? this.searchResults.slice() : [];
            const dir = this.sortDir === 'desc' ? -1 : 1;
            const by = this.sortBy;
            return rows.sort((a, b) => {
                if (by === 'date' || by === 'size') {
                    const val = (r) => by === 'date' ? Number(r.created || r.modified || 0) : Number(r.size || 0);
                    const av = val(a), bv = val(b);
                    if (av < bv) return -1 * dir;
                    if (av > bv) return 1 * dir;
                    return FM_COLLATOR.compare(this._searchName(a), this._searchName(b));
                }
                return FM_COLLATOR.compare(this._searchName(a), this._searchName(b)) * dir;
            });
        },

        get sortedSearchFolders() {
            const rows = Array.isArray(this.searchFolderResults) ? this.searchFolderResults.slice() : [];
            const dir = this.sortDir === 'desc' ? -1 : 1;
            return rows.sort((a, b) =>
                FM_COLLATOR.compare(this._searchName(a), this._searchName(b)) * dir);
        },

        // Toggle sort: if choosing same key, flip direction; otherwise set new key with asc.
        setSort(by) {
            const allowed = ['name','date','size','type'];
            if (!allowed.includes(by)) return;
            if (this.sortBy === by) {
                this.sortDir = this.sortDir === 'asc' ? 'desc' : 'asc';
            } else {
                this.sortBy = by;
                // Default to desc for date (newest first), asc for others
                this.sortDir = (by === 'date' || by === 'size') ? 'desc' : 'asc';
            }
            this.sortMenuOpen = false;
            this._applyListView();
        },

        toggleSortDir() {
            this.sortDir = this.sortDir === 'asc' ? 'desc' : 'asc';
            this.sortMenuOpen = false;
            this._applyListView();
        },

        setTypeFilter(v) {
            const allowed = ['all','image','video','audio','document','other'];
            if (!allowed.includes(v)) return;
            if (this.typeFilter === v) {
                this.filterMenuOpen = false;
                return;
            }
            this.typeFilter = v;
            this.filterMenuOpen = false;
            this._applyListView();
        },

        // Human-readable label for the currently active sort (for the button)
        get sortLabel() {
            const map = {
                name: this.t('sort.name') || 'Name',
                date: this.t('sort.date') || 'Date',
                size: this.t('sort.size') || 'Size',
                type: this.t('sort.type') || 'Type'
            };
            return map[this.sortBy] || map.name;
        },

        get typeFilterLabel() {
            const map = {
                all: this.t('filter.all') || 'All',
                image: this.t('filter.image') || 'Images',
                video: this.t('filter.video') || 'Videos',
                audio: this.t('filter.audio') || 'Audio',
                document: this.t('filter.document') || 'Documents',
                other: this.t('filter.other') || 'Other'
            };
            return map[this.typeFilter] || map.all;
        },

        // Thumbnail CSS class (color-coded by file type)
        thumbClass(file) {
            const kind = this.fileIcon(file);
            const map = {
                image: 'thumb-img',
                video: 'thumb-vid',
                audio: 'thumb-audio',
                document: 'thumb-doc',
                folder: 'thumb-folder',
                file: 'thumb-file'
            };
            return map[kind] || 'thumb-file';
        },

        // Status bar text
        get statusText() {
            const fc = this.filteredFolders.length;
            const fi = this.filteredFiles.length;
            const total = fc + fi;
            const parts = [this.tp('statusbar.items_one', 'statusbar.items_other', total)];
            if (fc > 0) parts.push(this.tp('statusbar.folders_one', 'statusbar.folders_other', fc));
            if (fi > 0) parts.push(this.tp('statusbar.files_one', 'statusbar.files_other', fi));
            return parts.join(' · ');
        },

        // Quota
        quotaInfo: null,
        quotaPercent: 0,
        quotaLabel: '',
        quotaSupported: true, // false on SFTP (no cheap recursive usage scan)

        // Usage dashboard
        showUsage: false,
        usageInfo: null,
        usageLoading: false,
        usageError: '',
        _usageRefreshAt: 0,

        // Commercial edition / license status (server-wide; free core → edition:free)
        licenseInfo: null,

        // ── Integrity tools (audit-export module) ──────────────────────────────
        fixityBusy: false,
        fixityResult: null,
        fixityError: '',
        chainBusy: false,
        chainResult: null,
        chainError: '',

        // /audit/verify is per-DISK, so the server only serves an unscoped token.
        get canVerifyChain() {
            return this.auditExportGate === 'on' && String(this._tokenPayload().prefix || '').replace(/\//g, '') === '';
        },

        async runFixity() {
            if (this.fixityBusy) return;
            this.fixityBusy = true;
            this.fixityError = '';
            try {
                this.fixityResult = await this.api('POST', '/api/fm/fixity/check', { disk: this.currentDisk });
                this.loadActivity();
            } catch (e) {
                this.fixityResult = null;
                this.fixityError = e.message || this.t('error.generic');
            } finally {
                this.fixityBusy = false;
            }
        },

        async verifyChain() {
            if (this.chainBusy) return;
            this.chainBusy = true;
            this.chainError = '';
            try {
                this.chainResult = await this.api('GET', '/api/fm/audit/verify?disk=' + encodeURIComponent(this.currentDisk));
            } catch (e) {
                this.chainResult = null;
                this.chainError = e.message || this.t('error.generic');
            } finally {
                this.chainBusy = false;
            }
        },

        // ── Retention rules (legal-hold module) ────────────────────────────────
        showRetention: false,
        retentionBusy: false,
        retentionMode: '',          // 'preview' | 'apply'
        retentionResult: null,
        retentionError: '',
        retentionErrorCode: '',

        get retentionRules() {
            const r = this._tokenPayload().retention_rules;
            return Array.isArray(r) ? r : [];
        },
        get canRetention() {
            return this.legalHoldGate === 'on' && this._hasPerm('delete') && this.retentionRules.length > 0;
        },
        openRetention() {
            this.retentionResult = null;
            this.retentionError = '';
            this.retentionErrorCode = '';
            this.showRetention = true;
        },
        closeRetention() { this.showRetention = false; },
        // Items the sweep would act on: held files are listed but never touched.
        get retentionActionable() {
            const items = this.retentionResult && this.retentionResult.items;
            return items ? items.filter(it => it.result !== 'held').length : 0;
        },

        // Apply only after a preview, and confirm — it trashes/deletes in bulk.
        async runRetention(dryRun) {
            if (this.retentionBusy) return;
            if (!dryRun && !window.confirm(this.t('retention.confirm', { count: this.retentionActionable }))) return;
            this.retentionBusy = true;
            this.retentionMode = dryRun ? 'preview' : 'apply';
            this.retentionError = '';
            this.retentionErrorCode = '';
            try {
                this.retentionResult = await this.api('POST', '/api/fm/retention/run', { disk: this.currentDisk, dry_run: dryRun });
                if (!dryRun) {
                    this.loadFiles();
                    this.postMessage('FM_EVENT', { event: 'retention:applied', acted: this.retentionResult.acted });
                }
            } catch (e) {
                this.retentionError = e.message || this.t('error.generic');
                this.retentionErrorCode = e.code || '';
            } finally {
                this.retentionBusy = false;
            }
        },
        get retentionErrorIsInstall() { return this._isInstallError(this.retentionErrorCode); },

        // ── Duplicate finder (usage dashboard) ─────────────────────────────────
        dupes: null,            // { groups, total_wasted, scanned_files, truncated }
        dupesBusy: false,
        dupesError: '',

        async findDuplicates() {
            if (this.dupesBusy) return;
            this.dupesBusy = true;
            this.dupesError = '';
            try {
                this.dupes = await this.api('GET', '/api/fm/duplicates?disk=' + encodeURIComponent(this.currentDisk));
            } catch (e) {
                this.dupesError = e.message || this.t('error.generic');
            } finally {
                this.dupesBusy = false;
            }
        },

        // Soft-delete one copy (restorable from Trash). The last copy of a group is
        // never offered — the button hides once a group is down to one file.
        async trashDuplicate(group, file) {
            if (!group || group.files.length < 2) return;
            try {
                await this.api('POST', '/api/fm/trash', { disk: this.currentDisk, path: file.key });
                group.files = group.files.filter(f => f.key !== file.key);
                group.count = group.files.length;
                this.dupes.total_wasted = Math.max(0, this.dupes.total_wasted - group.size);
                if (group.files.length < 2) {
                    this.dupes.groups = this.dupes.groups.filter(g => g !== group);
                }
                this.showToast(this.t('usage.dupes_trashed'), 'success');
                this.postMessage('FM_EVENT', { event: 'trash:done', key: file.key });
                this.loadFiles();
            } catch (e) {
                this.showToast(e.message || this.t('error.generic'), 'error', 4000);
            }
        },

        async openUsage() {
            this.showUsage = true;
            this.dupes = null;          // per-disk result; recomputed on demand
            this.dupesError = '';
            // License status is standalone-admin-only (see licenseBadgeVisible below) —
            // an embedded end-customer must never trigger the license fetch just by
            // opening the usage dashboard, or the badge would leak into their session.
            const tasks = [this.loadUsage()];
            if (window.parent === window) tasks.push(this.loadLicense());
            if (this.canSeeLicensePanel) tasks.push(this.loadLicenseStatus());
            await Promise.all(tasks);
        },

        // Operator licence panel (GET /license/status): per paid module, the step still
        // missing. The server only answers the `audit` permission with an unscoped token,
        // and the UI asks only then, so a tenant or embedded end user never sees it.
        licenseStatus: null,
        get canSeeLicensePanel() {
            return this.canAudit && String(this._tokenPayload().prefix || '').replace(/\//g, '') === '';
        },
        async loadLicenseStatus() {
            if (!this.canSeeLicensePanel) return;
            try {
                const data = await this.api('GET', '/api/fm/license/status');
                this.licenseStatus = data && Array.isArray(data.modules) ? data : null;
            } catch (_) {
                this.licenseStatus = null;   // WordPress has no such route; an older proxy neither
            }
        },
        licenseHint(m) {
            if (m.next === 'key') return 'fluxfiles activate';
            if (m.next === 'install') return this.t('license.panel.hint.install', { module: m.id });
            if (m.next === 'token') return this.t('license.panel.hint.token', { claim: m.claim || '' });
            if (m.next === 'update') return this.t('license.panel.hint.update', { module: m.id });
            if (m.next === 'core') return this.t('license.panel.hint.core');
            return '';
        },

        _licenseFetched: false,   // a DEFINITIVE answer arrived (not the error fallback)
        _licenseInFlight: null,
        // Paid modules this token turns on but the server cannot serve (not installed /
        // not licensed): their buttons are hidden instead of failing with a licence error
        // in front of an end user. [] until answered, and on any failure (an older proxy
        // without the route keeps today's behaviour). Never carries edition or expiry.
        modulesUnavailable: [],

        /**
         * Fetch the non-sensitive license summary once, for the dashboard banner and
         * the paid-module UI gate.
         *
         * Two things this must not do. It must not pin the error fallback as if it
         * were an answer — a transient failure would otherwise make a genuinely
         * licensed server read as Free for the rest of the session — so only a real
         * response sets `_licenseFetched` and a failure stays retryable. And it must
         * not fan out: proGate() can call this from a render, so concurrent callers
         * share one in-flight promise.
         */
        async loadLicense() {
            if (this._licenseFetched) return;
            if (this._licenseInFlight) return this._licenseInFlight;
            this._licenseInFlight = (async () => {
                try {
                    this.licenseInfo = await this.api('GET', '/api/fm/license');
                    this._licenseFetched = true;
                } catch (_) {
                    // Unknown, not "free": a licensed server whose licence call failed once
                    // must not show locked "Pro" teasers for the rest of the session.
                    this.licenseInfo = { edition: 'free', status: 'free', unknown: true };
                } finally {
                    this._licenseInFlight = null;
                }
            })();
            return this._licenseInFlight;
        },
        /** Once per session, and only when the token enables at least one paid-module UI. */
        async loadModulesUnavailable() {
            const claims = ['allow_share', 'allow_intake', 'allow_versioning', 'allow_ai_vision', 'allow_ocr',
                'allow_virus_scan', 'allow_backup', 'allow_audit_export', 'allow_legal_hold'];
            if (!claims.some(c => this.tokenAllows(c, false))) return;
            try {
                const res = await this.api('GET', '/api/fm/modules/unavailable');
                this.modulesUnavailable = Array.isArray(res && res.unavailable) ? res.unavailable : [];
            } catch (_) {
                this.modulesUnavailable = [];
            }
        },
        // Show a renew/grace nudge only when it actually matters.
        get licenseNeedsAttention() {
            const s = this.licenseInfo && this.licenseInfo.status;
            return s === 'grace' || s === 'expired' || s === 'perpetual';
        },
        // Same conditions as the usage modal's banner (licenseNeedsAttention + the
        // inline active/renew-soon check), surfaced as a toolbar dot. Standalone-only:
        // explicitly re-checked here (not just relied on via callers never populating
        // licenseInfo while framed) so the operator's license/subscription status can
        // never leak to an embedded end-customer, regardless of how licenseInfo got set.
        get licenseBadgeVisible() {
            if (window.parent !== window) return false;
            return this.licenseNeedsAttention
                || (this.licenseInfo && this.licenseInfo.status === 'active'
                    && this.licenseInfo.days_left != null && this.licenseInfo.days_left <= 30);
        },
        closeUsage() { this.showUsage = false; },

        // ══ Share links & Upload portals (paid modules: share / intake) ══════
        //
        // Paid-module UI gate — three states, discriminated by LICENSE, not only by claim.
        //
        //   'on'     claim on               → the full panel (the server still enforces).
        //   'hidden' claim off, but this server IS licensed for the module → render nothing.
        //            The operator has deliberately withheld the feature from this tenant;
        //            advertising it inside their product would sell against them.
        //   'locked' claim off AND the server is unlicensed AND we are NOT framed
        //            (top-level /public/, i.e. the Docker evaluation) AND the token opts in with pro_hints
        //            → a small "Pro" affordance with a docs link.
        //
        // This is NOT the optimize/terminal precedent (claim-gated, invisible when off) and
        // that is on purpose: those are capability toggles whose absence is meant to be
        // invisible; Share/Intake IS the SKU, and an unlicensed server has no paying
        // operator to embarrass. The departure is bounded to the unlicensed, unframed case.
        // Do not "simplify" this to tokenAllows() alone. See fluxfiles-private-docs: design/OPERATOR-SHARE-INTAKE-UI.md §5.1.
        proGate(claim, moduleId) {
            // Order matters: it short-circuits so the common paths cost ZERO extra requests.
            // Claim on: show it, unless the server said it cannot serve this module (then a
            // click would only surface a licence/install error to the end user).
            if (this.tokenAllows(claim, false)) return this.modulesUnavailable.includes(moduleId) ? 'hidden' : 'on';
            if (window.parent !== window) return 'hidden';          // every embedded/adapter path exits here
            if (this.tokenAllows('pro_hints', false) !== true) return 'hidden';  // opt-in (default off since core 1.8.2)
            if (this.licenseInfo === null) {
                // Not known yet: kick the (memoized) fetch and stay hidden for this tick.
                // Alpine re-renders when it resolves, so this settles without a watcher.
                this.loadLicense();
                return 'hidden';
            }
            if (this.licenseInfo.unknown) return 'hidden';           // the licence call failed: advertise nothing
            const mods = Array.isArray(this.licenseInfo.modules) ? this.licenseInfo.modules : [];
            return mods.includes(moduleId) ? 'hidden' : 'locked';
        },
        get shareGate() { return this.proGate('allow_share', 'share'); },
        get intakeGate() { return this.proGate('allow_intake', 'intake'); },
        get versionGate() { return this.proGate('allow_versioning', 'versioning'); },
        // AI Vision (paid module: ai) — no toolbar entry of its own, surfaced
        // per-file (detail panel / context menu / action sheet) like Versioning.
        get aiVisionGate() { return this.proGate('allow_ai_vision', 'ai'); },
        // OCR / Virus / Backup (paid modules) — per-file / per-folder surfacing,
        // same three-state gate as AI Vision.
        get ocrGate() { return this.proGate('allow_ocr', 'ocr'); },
        get virusGate() { return this.proGate('allow_virus_scan', 'virus'); },
        get backupGate() { return this.proGate('allow_backup', 'backup'); },
        // Audit export (paid module: audit-export) — surfaced only inside the
        // Activity Log panel, which is itself gated by canAudit (the `audit` perm).
        // Unlike Share/Intake this has no toolbar entry point of its own, so
        // 'locked' just renders the same Pro-teaser inline instead of a separate button.
        get auditExportGate() { return this.proGate('allow_audit_export', 'audit-export'); },
        // Legal hold (paid module: legal-hold) — enforcement (blocking delete/
        // trash/rename/move on a held path) is free/core and runs regardless of
        // this gate; this only guards the PLACE/RELEASE UI. Visibility of the
        // affordance itself is further limited to the `audit` perm below
        // (canLegalHoldFile), same posture as Audit Export. See
        // fluxfiles-private-docs: design/RETENTION-LEGAL-HOLD-DESIGN.md §8.
        get legalHoldGate() { return this.proGate('allow_legal_hold', 'legal-hold'); },
        // GET /api/fm/audit/export streams a raw NDJSON/CSV file, not the JSON
        // envelope — fetch + blob + a synthetic <a download>, same pattern as
        // downloadZip() (an <a href> navigation can't send the Bearer header, and
        // the JWT must never appear in the URL as a query param either).
        async downloadAuditExport(format) {
            if (this.auditExportBusy) return;
            this.auditExportBusy = true;
            try {
                const q = new URLSearchParams({ format });
                const f = this.activityFilter;
                if (f.action) q.set('action', f.action);
                if (f.path) q.set('path', f.path);
                if (f.from) { const t = Date.parse(f.from); if (!isNaN(t)) q.set('from', String(Math.floor(t / 1000))); }
                if (f.to) { const t = Date.parse(f.to); if (!isNaN(t)) q.set('to', String(Math.floor(t / 1000))); }
                const res = await this.apiRaw('GET', '/api/fm/audit/export?' + q.toString());
                const blob = await res.blob();
                const url = URL.createObjectURL(blob);
                const a = document.createElement('a');
                a.href = url;
                a.download = 'audit-export.' + (format === 'csv' ? 'csv' : 'ndjson');
                document.body.appendChild(a);
                a.click();
                a.remove();
                setTimeout(() => URL.revokeObjectURL(url), 2000);
            } catch (e) {
                this.showToast(e.message || (this.t('audit.export_failed') || 'Audit export failed'), 'error');
            } finally {
                this.auditExportBusy = false;
            }
        },
        // The toolbar entry point exists if EITHER feature is usable or advertisable.
        // Versioning has no toolbar 'on' behavior of its own (it's opened per-file from
        // the detail panel / context menu), but its 'locked' teaser rides the same pill
        // rather than adding a second affordance — see fluxfiles-private-docs: design/OPERATOR-SHARE-INTAKE-UI.md
        // "one affordance per app, not one per file".
        get linksToolbarState() {
            if (this.shareGate === 'on' || this.intakeGate === 'on') return 'on';
            if (this.shareGate === 'locked' || this.intakeGate === 'locked' || this.versionGate === 'locked') return 'locked';
            return 'hidden';
        },
        // Capability preconditions, ANDed with the gate (not part of it):
        // Share needs `read` and a FILE; Intake needs `write` and a FOLDER.
        _hasPerm(p) {
            const perms = this._tokenPayload().perms;
            return Array.isArray(perms) && perms.includes(p);
        },
        get canShareFile() {
            return this.shareGate === 'on' && this._hasPerm('read')
                && !!this.detailFile && this.detailFile.type !== 'dir';
        },
        get canPortalFolder() {
            return this.intakeGate === 'on' && this._hasPerm('write')
                && !!this.detailFile && this.detailFile.type === 'dir';
        },
        get canVersionFile() {
            return this.versionGate === 'on'
                && !!this.detailFile && this.detailFile.type !== 'dir';
        },
        // Legal hold: `audit` perm only (an admin/compliance action, not a
        // general file operation) — files AND folders both, unlike AI Vision.
        // Not gated by legalHoldGate itself: an admin can always SEE an
        // existing hold's detail (free/core visibility, §2); only placing/
        // releasing needs the paid gate, checked separately inside the modal.
        canLegalHoldFile(file) {
            return this._hasPerm('audit') && !!file;
        },
        // Non-sensitive tooltip for everyone; admins (audit perm) get the full
        // reason/placed-by/placed-at detail already present on the item from
        // the free/unconditional /list enrichment (on_hold/hold_id/hold_reason/
        // hold_placed_by/hold_placed_at — fluxfiles-private-docs: design/RETENTION-LEGAL-HOLD-DESIGN.md §4.2).
        holdTooltip(file) {
            if (!file || !file.on_hold) return '';
            if (this._hasPerm('audit') && file.hold_placed_at) {
                return this.t('legal_hold.badge_tooltip_admin', {
                    date: this.formatDate(file.hold_placed_at),
                    name: file.hold_placed_by || '',
                });
            }
            return this.t('legal_hold.badge_tooltip_user');
        },
        // Delete/move-to-trash is blocked server-side on any held item regardless
        // of this — this only disables the button up front so a plain collaborator
        // gets the "why can't I" signal at the point of the attempted action
        // instead of after a failed request (design §8). Bulk selection disables
        // the whole action if ANY selected item is held, rather than silently
        // dropping the held ones and deleting the rest.
        get selectionHasHold() {
            return this.selected.some(f => f && f.on_hold);
        },

        showLocked: false,          // the "Pro" teaser modal (issues no API calls)
        openLocked() { this.showLocked = true; },
        closeLocked() { this.showLocked = false; },

        // ── Create modal (one shell, two configurations) ─────────────────────
        linkModal: null,            // null | 'share' | 'intake'
        linkStage: 'form',          // 'form' | 'done' | 'error'
        linkBusy: false,
        linkError: '',
        linkErrorCode: '',
        linkResult: null,           // { jti, expires, url, has_password }
        linkCopied: false,
        linkTarget: null,           // the file/folder the modal was opened for
        linkForm: { label: '', ttl: 0, password: '', max_downloads: '', max_files: '', max_mb: '', allowed_ext: '' },
        linkFormError: '',          // retryable, in-form validation message (client or 400/403 from the server)
        linkSentTo: '',             // masked client address when the request mail went out (done screen)
        linkSendFailed: false,      // send_now was asked for but the server reported sent:false

        // ── E-mail notices + document requests (create modal) ───────────────
        // Recipients the operator vouched for in the token (`notify_to`, array or comma string).
        get notifyAddrs() {
            const v = this._tokenPayload().notify_to;
            const a = Array.isArray(v) ? v : String(v || '').split(',');
            return a.map((x) => String(x).trim().toLowerCase()).filter(Boolean);
        },
        get notifyDomains() {
            const v = this._tokenPayload().notify_recipient_domains;
            return Array.isArray(v) ? v.map((x) => String(x).trim().toLowerCase()).filter(Boolean) : [];
        },
        get notifyAvailable() { return this.notifyAddrs.length > 0 || this.notifyDomains.length > 0; },
        _isEmail(v) { return /^[^\s@<>,;]+@[^\s@<>,;]+\.[^\s@<>,;]+$/.test(v) && v.length <= 254; },
        _maskEmail(v) {
            const i = String(v).indexOf('@');
            return i < 1 ? '' : String(v).charAt(0) + '***' + String(v).slice(i);
        },
        _notifyFormDefaults() {
            return {
                notifyOn: this.notifyAddrs.length > 0,
                notifyTo: this.notifyAddrs.slice(),
                notifyExtra: '',
                reqOpen: false,
                reqItems: [{ label: '', required: true }],
                reqDue: '',
                reqEmail: '',
                reqSendNow: true,
                reqMessage: '',
            };
        },
        addReqItem() {
            if (this.linkForm.reqItems.length < 20) this.linkForm.reqItems.push({ label: '', required: true });
        },
        removeReqItem(i) {
            this.linkForm.reqItems.splice(i, 1);
            if (!this.linkForm.reqItems.length) this.linkForm.reqItems.push({ label: '', required: true });
        },
        // Returns { body } fragments or { error } — the server stays authoritative.
        _buildNotify() {
            const f = this.linkForm;
            const addrs = this.notifyAddrs;
            if (!this.notifyAvailable) return {};
            if (!f.notifyOn) return addrs.length ? { notify: { enabled: false } } : {};
            const extra = String(f.notifyExtra || '').split(/[,\s;]+/).map((x) => x.trim().toLowerCase()).filter(Boolean);
            if (extra.some((x) => !this._isEmail(x))) return { error: this.t('notify.ui.err_address') };
            const to = f.notifyTo.filter((x) => addrs.includes(x)).concat(extra.filter((x) => !addrs.includes(x)));
            if (!to.length) return { error: this.t('notify.ui.err_none') };
            const all = to.length === addrs.length && addrs.every((x) => to.includes(x));
            if (all) return {};      // the server default
            return { notify: addrs.length ? { to } : { enabled: true, to } };
        },
        _buildRequest(ttl) {
            const f = this.linkForm;
            if (!f.reqOpen) return {};
            const R = (k, p) => this.t('intake.request.' + k, p || {});
            const seen = new Set();
            const items = [];
            for (const it of f.reqItems) {
                const label = String(it.label || '').replace(/[\u0000-\u001f\u007f]/g, '').trim();
                if (!label) continue;
                if (label.length > 80) return { error: R('err_label') };
                const k = label.toLowerCase();
                if (seen.has(k)) return { error: R('err_unique') };
                seen.add(k);
                items.push({ label, required: !!it.required });
            }
            if (!items.length) return { error: R('err_items') };
            if (items.length > 20) return { error: R('err_items') };
            const req = { items };
            if (f.reqDue) {
                const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(f.reqDue);
                if (!m) return { error: R('err_due') };
                const due = Math.floor(new Date(+m[1], +m[2] - 1, +m[3], 23, 59, 59).getTime() / 1000);
                const now = Math.floor(Date.now() / 1000);
                if (due <= now + 3600 || (ttl && due > now + ttl)) return { error: R('err_due') };
                req.due_at = due;
            }
            const email = String(f.reqEmail || '').trim().toLowerCase();
            if (email) {
                if (!this._isEmail(email)) return { error: R('err_email') };
                req.requestee = email;
                if (f.reqSendNow) req.send_now = true;
            }
            const msg = String(f.reqMessage || '').trim();
            if (msg.length > 1000) return { error: R('err_message') };
            if (msg) req.message = msg;
            return { request: req };
        },

        // TTL choices differ per feature; values are seconds and the module clamps anyway.
        get linkTtlChoices() {
            return this.linkModal === 'intake'
                ? [{ k: '24h', v: 86400 }, { k: '7d', v: 604800 }, { k: '30d', v: 2592000 }, { k: '90d', v: 7776000 }]
                : [{ k: '1h', v: 3600 }, { k: '24h', v: 86400 }, { k: '7d', v: 604800 }, { k: '30d', v: 2592000 }];
        },

        openLinkModal(kind) {
            const f = this.detailFile;
            if (!f) return;
            this.linkModal = kind;
            this.linkTarget = f;
            this.linkStage = 'form';
            this.linkBusy = false;
            this.linkError = '';
            this.linkErrorCode = '';
            this.linkResult = null;
            this.linkCopied = false;
            this.linkForm = {
                label: '', password: '', max_downloads: '', max_files: '', max_mb: '', allowed_ext: '',
                ttl: 604800,   // 7d — offered by both choice lists, so the <select> always matches
                ...this._notifyFormDefaults(),
            };
            this.linkFormError = '';
            this.linkSentTo = '';
            this.linkSendFailed = false;
        },

        closeLinkModal() {
            // The token is shown once and never stored, so closing the reveal without a
            // copy loses the link for good — confirm rather than silently discard it.
            if (this.linkStage === 'done' && !this.linkCopied && this.linkResult && this.linkResult.url) {
                if (!window.confirm(this.t('links.close_confirm'))) return;
            }
            this.linkModal = null;
            this.linkResult = null;      // drop the one-shot token/url from memory
            this.linkTarget = null;
        },

        async submitLink() {
            if (this.linkBusy) return;   // a double click must never mint two live links
            this.linkBusy = true;
            this.linkError = '';
            this.linkErrorCode = '';
            const kind = this.linkModal;
            const num = (v) => {
                const n = parseInt(v, 10);
                return Number.isFinite(n) && n > 0 ? n : undefined;
            };
            // The key goes out exactly as list() returned it (prefix-relative); the
            // modules re-scope it. The UI never builds an absolute path.
            const body = { disk: this.currentDisk, path: this.linkTarget ? this.linkTarget.key : '' };
            if (this.linkForm.label) body.label = this.linkForm.label;
            if (this.linkForm.ttl) body.ttl = this.linkForm.ttl;
            if (this.linkForm.password) body.password = this.linkForm.password;   // POST body only, never a query string
            if (kind === 'share') {
                const md = num(this.linkForm.max_downloads); if (md) body.max_downloads = md;
            } else {
                const mf = num(this.linkForm.max_files); if (mf) body.max_files = mf;
                const mm = num(this.linkForm.max_mb); if (mm) body.max_mb = mm;
                const ext = String(this.linkForm.allowed_ext || '')
                    .split(/[,\s]+/).map((s) => s.trim().toLowerCase()).filter(Boolean);
                if (ext.length) body.allowed_ext = ext;
            }
            this.linkFormError = '';
            const nt = this._buildNotify();
            const rq = kind === 'intake' ? this._buildRequest(parseInt(this.linkForm.ttl, 10) || 0) : {};
            if (nt.error || rq.error) {
                this.linkFormError = nt.error || rq.error;
                this.linkBusy = false;
                return;
            }
            if (nt.notify) body.notify = nt.notify;
            if (rq.request) body.request = rq.request;
            try {
                const res = await this.api('POST', kind === 'share' ? '/api/fm/share' : '/api/fm/intake', body);
                this.linkResult = res || {};
                this.linkSentTo = (rq.request && rq.request.send_now && res && res.request && res.request.sent)
                    ? this._maskEmail(rq.request.requestee) : '';
                this.linkSendFailed = !!(rq.request && rq.request.send_now && !this.linkSentTo);
                this.linkStage = 'done';
                this.showToast(this.t(kind === 'share' ? 'share.created' : 'intake.created'), 'success');
                // Never emit the token or the url — a host that wants the link asks the API.
                this.postMessage('FM_EVENT', {
                    event: kind === 'share' ? 'share:created' : 'intake:created',
                    jti: res && res.jti, expires: res && res.expires, has_password: !!(res && res.has_password),
                });
            } catch (e) {
                // A bad recipient / request is the operator's to fix: keep the form open.
                if (['notify_recipient_denied', 'notify_invalid_address', 'intake_request_invalid',
                    'intake_request_no_url'].includes(e.code)) {
                    this.linkFormError = e.message || this.t('error.generic');
                    return;
                }
                // 501/402/403 are terminal, not retryable — render them in the modal body
                // and hide submit, rather than as a transient toast.
                this.linkStage = 'error';
                this.linkError = e.message || this.t('error.generic');
                this.linkErrorCode = e.code || '';
            } finally {
                this.linkBusy = false;
            }
        },

        // "Your install/licence is wrong" — earns the docs link. Deliberately does NOT
        // fall back to the locked affordance: the claim IS on, so the operator's install
        // is broken and saying so is the useful message.
        _isInstallError(code) {
            return ['module_not_installed', 'license_required', 'license_expired', 'module_not_in_plan'].includes(code);
        },
        get linkErrorIsInstall() { return this._isInstallError(this.linkErrorCode); },
        get linksErrorIsInstall() { return this._isInstallError(this.linksErrorCode); },

        async copyLinkUrl() {
            const url = this.linkResult && this.linkResult.url;
            if (!url) return;
            if (await this.copyText(url)) {
                this.linkCopied = true;
                this.showToast(this.t('copy.copied'), 'success');
            }
        },

        // ── Links panel (list + revoke) ──────────────────────────────────────
        showLinks: false,
        linksTab: 'share',
        linksLoading: false,
        linksError: '',
        linksErrorCode: '',     // kept apart from the create modal's own error state
        shareList: [],
        intakeList: [],

        async openLinks() {
            this.showLinks = true;
            // With exactly one feature enabled the tab bar is hidden, so open on it.
            this.linksTab = this.shareGate === 'on' ? 'share' : 'intake';
            await this.loadLinks();
        },
        closeLinks() { this.showLinks = false; },

        async setLinksTab(tab) {
            this.linksTab = tab;
            await this.loadLinks();
        },

        async loadLinks() {
            this.linksLoading = true;
            this.linksError = '';
            this.linksErrorCode = '';
            const isShare = this.linksTab === 'share';
            if (isShare ? this.shareGate !== 'on' : this.intakeGate !== 'on') {
                this.linksLoading = false;
                return;
            }
            const path = (isShare ? '/api/fm/share/list?disk=' : '/api/fm/intake/list?disk=')
                + encodeURIComponent(this.currentDisk);
            try {
                const data = await this.api('GET', path);
                const rows = Array.isArray(data) ? data : [];
                if (isShare) { this.shareList = rows; } else { this.intakeList = rows; }
            } catch (e) {
                this.linksError = e.message || this.t('links.load_error');
                this.linksErrorCode = e.code || '';
                if (isShare) { this.shareList = []; } else { this.intakeList = []; }
            } finally {
                this.linksLoading = false;
            }
        },

        async revokeLink(jti) {
            const isShare = this.linksTab === 'share';
            if (!window.confirm(this.t(isShare ? 'share.revoke_confirm' : 'intake.revoke_confirm'))) return;
            try {
                await this.api('POST', isShare ? '/api/fm/share/revoke' : '/api/fm/intake/revoke',
                    { disk: this.currentDisk, jti });
                this.showToast(this.t('links.revoked'), 'success');
                await this.loadLinks();
            } catch (e) {
                this.showToast(e.message || this.t('error.generic'), 'error', 4000);
            }
        },

        // Bell badge: stop / resume e-mails about one record. The server writes the flag
        // outside the sealed block; the row is updated from its answer.
        // Bell tooltip: owner recipients, the client of a document request, or both.
        notifyTip(row) {
            if (row.notify_muted) return this.t('notify.ui.muted_tip');
            const n = row.notify_recipients ?? 0;
            if (!row.notify_client) return this.t('notify.ui.on_tip', { n });
            return n > 0 ? this.t('notify.ui.both_tip', { n }) : this.t('notify.ui.client_tip');
        },
        async toggleNotifyMute(row) {
            if (!row || row._muteBusy) return;
            const want = !row.notify_muted;
            // Muting a request portal also stops the client's reminders: say so first.
            if (want && row.notify_client && !window.confirm(this.t('notify.ui.mute_client_confirm'))) return;
            row._muteBusy = true;
            try {
                const res = await this.api('POST', '/api/fm/notify/mute',
                    { module: this.linksTab, disk: this.currentDisk, jti: row.jti, muted: want });
                row.notify_muted = res && typeof res.muted === 'boolean' ? res.muted : want;
                this.showToast(this.t(row.notify_muted ? (row.notify_client ? 'notify.ui.muted_client' : 'notify.ui.muted') : 'notify.ui.unmuted'), 'success');
            } catch (e) {
                this.showToast(e.message || this.t('error.generic'), 'error', 4000);
            } finally {
                row._muteBusy = false;
            }
        },

        get canNotifyTest() { return this.notifyAddrs.length > 0; },
        notifyTestBusy: false,
        async sendNotifyTest() {
            if (this.notifyTestBusy) return;
            this.notifyTestBusy = true;
            try {
                const res = await this.api('POST', '/api/fm/notify/test', {}) || {};
                if (res.sent) {
                    this.showToast(this.t('notify.ui.test_sent', { transport: res.transport || '' }), 'success', 4000);
                } else {
                    this.showToast(this.t('notify.ui.test_failed', { transport: res.transport || '', error: res.error || '' }), 'error', 6000);
                }
            } catch (e) {
                this.showToast(e.message || this.t('error.generic'), 'error', 5000);
            } finally {
                this.notifyTestBusy = false;
            }
        },

        // Intake request column: "2/3 documents" + due date + overdue / complete badges.
        requestProgress(r) {
            const q = r && r.request;
            if (!q) return '';
            const total = q.items_required > 0 ? q.items_required : q.items_total;
            const done = q.items_required > 0 ? q.items_done_required : 0;
            return this.t('intake.request.progress', { done, total });
        },

        // An entry past its expiry still lists (revoking it is harmless and clears it).
        isLinkExpired(row) {
            return !!(row && row.expires && (row.expires * 1000) < Date.now());
        },

        async loadUsage(refresh) {
            this.usageLoading = true;
            this.usageError = '';
            try {
                let path = '/api/fm/usage?disk=' + encodeURIComponent(this.currentDisk);
                if (refresh) { path += '&refresh=true'; }
                this.usageInfo = await this.api('GET', path);
            } catch (e) {
                this.usageError = e.message || 'Failed to load usage';
            } finally {
                this.usageLoading = false;
            }
        },

        // Refresh button: force a recompute, debounced to 60s (the server also
        // rate-limits ?refresh=true to 2/min as a backstop).
        async refreshUsage() {
            const now = Date.now();
            if (now - this._usageRefreshAt < 60000) { return; }
            this._usageRefreshAt = now;
            await this.loadUsage(true);
        },
        get usageRefreshReady() { return Date.now() - this._usageRefreshAt >= 60000; },

        // Quota status → meter colour class.
        get usageStatusClass() {
            const s = this.usageInfo && this.usageInfo.quota && this.usageInfo.quota.status;
            return s === 'critical' ? 'is-critical' : (s === 'warning' ? 'is-warning' : 'is-ok');
        },

        // Localised label for a type-group key (image/video/.../other).
        usageTypeLabel(type) {
            const k = this.t('usage.' + type);
            return k === 'usage.' + type ? type : k;
        },

        // Jump from a top-folder row into that folder in the manager.
        usageGoFolder(path) {
            this.closeUsage();
            this.navigate(path === '/' ? '' : path.replace(/^\//, ''));
        },

        // ── File permissions (chmod) — SFTP disks only ──────────────────────
        diskDriver: '',
        showChmod: false,
        chmodFile: null,
        chmodBits: 0,          // 0-511 (octal 000-777)
        chmodLoading: false,
        chmodError: '',
        chmodText: '644',      // the editable octal field (typed value, may be mid-edit)
        // Common modes for one-click setting (file 6xx, dir/exec 7xx).
        chmodPresets: ['600', '640', '644', '700', '750', '755'],

        // chmod is offered only on an SFTP disk and the token allows it.
        get canChmod() {
            return this.diskDriver === 'sftp' && this.tokenAllows('allow_chmod', !this.tokenAllows('owner_only', false));
        },
        // Read a tri-state boolean claim from the token (default when unset).
        tokenAllows(claim, dflt) {
            const v = this._tokenPayload()[claim];
            return v === undefined ? dflt : !!v;
        },

        // ── Terminal (BYO PTY embed) ─────────────────────────────────────────
        // FluxFiles ships no terminal of its own: the entry shows only when the token
        // carries `terminal_pty_url` (the operator's own ttyd/gotty/wetty).
        showTerminal: false,

        // Self-hosted PTY server URL from the token. Only http(s) is honored (no
        // javascript:/data:). Empty → no terminal entry.
        get termPtyUrl() {
            const u = String((this._tokenPayload() || {}).terminal_pty_url || '');
            return /^https?:\/\//i.test(u) ? u : '';
        },
        get canTerminal() {
            return this.termPtyUrl !== '';
        },

        // ── About dialog + light white-label (free, pure UI) ─────────────────
        // Claims `about`, `brand_name`, `brand_logo_url`, `accent_color` come from the
        // token (same pattern as terminal_pty_url). The rules below mirror
        // Claims::sanitize{BrandName,LogoUrl,AccentColor} — keep them in sync. The name
        // is only ever rendered via x-text (textContent), never as HTML; the accent is
        // applied as a CSS custom property value, never concatenated into CSS text.
        showAbout: false,
        _aboutOpener: null,
        // Third-party notices: a copy of THIRD-PARTY-NOTICES.md ships as a plain-text asset
        // next to fm.js (tests/unit/test-notices-asset.php keeps it identical), so the link
        // matches the installed version without the UI ever knowing that version.
        get aboutNoticesUrl() {
            return FM_ASSETS_BASE + '/THIRD-PARTY-NOTICES.txt';
        },
        // Product docs on the landing site, in the UI language (the landing's 16 languages
        // equal lang/*.json; English lives at the root). Unknown language -> English.
        get aboutDocsUrl() {
            const base = 'https://fluxfiles.thai-pc.com/';
            const l = String(this.locale || '').toLowerCase().split(/[-_]/)[0];
            const langs = ['ar', 'de', 'es', 'fr', 'hi', 'it', 'ja', 'ko', 'nl', 'pt', 'ru', 'th', 'tr', 'vi', 'zh'];
            return base + (langs.includes(l) ? l + '/' : '') + 'docs/';
        },

        get aboutEnabled() {
            const v = (this._tokenPayload() || {}).about;
            return v === undefined || v === null ? true : !!v;
        },
        get brandName() {
            let v = (this._tokenPayload() || {}).brand_name;
            if (typeof v !== 'string') return '';
            v = v.replace(/<[^>]*>/g, '').replace(/[<>]/g, '').replace(/[\u0000-\u001F\u007F\s]+/g, ' ').trim();
            return Array.from(v).slice(0, 60).join('');
        },
        get brandTitle() { return this.brandName || 'FluxFiles'; },
        get brandLogoUrl() {
            const v = (this._tokenPayload() || {}).brand_logo_url;
            if (typeof v !== 'string') return '';
            const u = v.trim();
            return new TextEncoder().encode(u).length <= 2048 && /^https:\/\/[^\s\u0000-\u001F\u007F"'<>\\]+$/i.test(u) ? u : '';
        },
        get brandAccent() {
            const v = (this._tokenPayload() || {}).accent_color;
            return typeof v === 'string' && /^#(?:[0-9a-f]{3}|[0-9a-f]{6})$/i.test(v.trim()) ? v.trim() : '';
        },
        // Re-run whenever the token changes (refresh / FM_CONFIG): title + accent.
        applyBranding() {
            document.title = this.brandTitle;
            const root = document.documentElement;
            const accent = this.brandAccent;
            if (accent) {
                root.style.setProperty('--ff-primary', accent);
                root.classList.add('ff-branded');
            } else {
                root.style.removeProperty('--ff-primary');
                root.classList.remove('ff-branded');
            }
        },
        openAbout(ev) {
            if (!this.aboutEnabled) return;
            this._aboutOpener = (ev && ev.currentTarget) || document.activeElement;
            this.showAbout = true;
            this.$nextTick(() => { const b = this.$refs.aboutClose; if (b) b.focus(); });
        },
        closeAbout() {
            this.showAbout = false;
            const o = this._aboutOpener;
            this._aboutOpener = null;
            if (o && typeof o.focus === 'function') o.focus();
        },
        // Keep Tab/Shift+Tab inside the dialog while it is open.
        trapAboutFocus(ev) {
            const box = this.$refs.aboutDialog;
            if (!box) return;
            const f = Array.from(box.querySelectorAll('a[href], button:not([disabled])')).filter((el) => el.offsetParent !== null);
            if (!f.length) return;
            const first = f[0], last = f[f.length - 1];
            if (ev.shiftKey && document.activeElement === first) { ev.preventDefault(); last.focus(); }
            else if (!ev.shiftKey && document.activeElement === last) { ev.preventDefault(); first.focus(); }
            else if (!box.contains(document.activeElement)) { ev.preventDefault(); first.focus(); }
        },

        // Optional self-hosted PDF-tools URL (Stirling-PDF) from the token. When set, a
        // "PDF tools" button embeds it — merge/split/OCR/convert on the operator's own
        // server. Free BYO-embed, http(s) only. Empty → no button.
        showPdfTools: false,
        get pdfToolsUrl() {
            const u = String((this._tokenPayload() || {}).pdf_tools_url || '');
            return /^https?:\/\//i.test(u) ? u : '';
        },
        openPdfTools() { if (this.pdfToolsUrl) this.showPdfTools = true; },
        closePdfTools() { this.showPdfTools = false; },

        // Optional self-hosted office suite URL (Collabora/OnlyOffice) from the token.
        // Unlike PDF (a tools UI at the root), an office suite opens a SPECIFIC document,
        // so office_url may carry a `{url}` placeholder that we substitute with the
        // selected file's URL — the operator's page (which they build) does the WOPI/
        // editor wiring. Free BYO-embed, http(s) only. Empty → no button.
        showOffice: false,
        officeSrc: '',
        officeFileName: '',
        get officeUrl() {
            const u = String((this._tokenPayload() || {}).office_url || '');
            return /^https?:\/\//i.test(u) ? u : '';
        },
        // Office document types the "Open in Office" action offers.
        _officeExts: ['doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'odt', 'ods', 'odp', 'rtf'],
        canOpenOffice(file) {
            if (!this.officeUrl || !file || file.type === 'dir' || !file.url) return false;
            const ext = (file.name || '').split('.').pop().toLowerCase();
            return this._officeExts.indexOf(ext) !== -1;
        },
        openOffice(file) {
            if (!this.canOpenOffice(file)) return;
            // Substitute {url} with the file's (presigned) URL; if no placeholder, the
            // operator's server is embedded as-is.
            const base = this.officeUrl;
            this.officeSrc = base.indexOf('{url}') !== -1
                ? base.replace('{url}', encodeURIComponent(this._absUrl(file.url) || ''))
                : base;
            this.officeFileName = file.name || '';
            this.showOffice = true;
        },
        closeOffice() { this.showOffice = false; this.officeSrc = ''; },

        // Optional self-hosted e-signature URL (DocuSeal) from the token. Signs a
        // specific document, so esign_url may carry a `{url}` placeholder substituted
        // with the selected file's URL — the operator's page builds the signing request.
        // Free BYO-embed, http(s) only. Empty → no button.
        showEsign: false,
        esignSrc: '',
        esignFileName: '',
        get esignUrl() {
            const u = String((this._tokenPayload() || {}).esign_url || '');
            return /^https?:\/\//i.test(u) ? u : '';
        },
        _esignExts: ['pdf', 'doc', 'docx', 'odt'],
        canEsign(file) {
            if (!this.esignUrl || !file || file.type === 'dir' || !file.url) return false;
            const ext = (file.name || '').split('.').pop().toLowerCase();
            return this._esignExts.indexOf(ext) !== -1;
        },
        openEsign(file) {
            if (!this.canEsign(file)) return;
            const base = this.esignUrl;
            this.esignSrc = base.indexOf('{url}') !== -1
                ? base.replace('{url}', encodeURIComponent(this._absUrl(file.url) || ''))
                : base;
            this.esignFileName = file.name || '';
            this.showEsign = true;
        },
        closeEsign() { this.showEsign = false; this.esignSrc = ''; },

        openTerminal() {
            if (this.canTerminal) this.showTerminal = true;
        },
        closeTerminal() {
            this.showTerminal = false;
        },

        async openChmod(file) {
            if (!file) return;
            this.chmodFile = file;
            this.showChmod = true;
            this.chmodError = '';
            this.chmodLoading = true;
            try {
                const data = await this.api('GET',
                    '/api/fm/chmod?disk=' + encodeURIComponent(this.currentDisk) +
                    '&path=' + encodeURIComponent(file.key));
                this.chmodBits = parseInt(data.mode, 8) || 0;
                this.chmodText = this.chmodOctal;
            } catch (e) {
                this.chmodError = e.message || 'Failed to read permissions';
            } finally {
                this.chmodLoading = false;
            }
        },
        closeChmod() { this.showChmod = false; this.chmodFile = null; },

        // Toggle one rwx bit. who: 0=owner,1=group,2=world; perm: 4=r,2=w,1=x.
        chmodToggle(who, perm) {
            const mask = perm << ((2 - who) * 3);
            this.chmodBits ^= mask;
            this.chmodText = this.chmodOctal; // keep the typed field in sync
        },
        chmodHas(who, perm) {
            const mask = perm << ((2 - who) * 3);
            return (this.chmodBits & mask) !== 0;
        },
        get chmodOctal() {
            return ((this.chmodBits >> 6) & 7).toString() + ((this.chmodBits >> 3) & 7).toString() + (this.chmodBits & 7).toString();
        },
        // Symbolic rwx string (e.g. "rwxr-xr-x") — universal, needs no translation.
        get chmodSymbolic() {
            let s = '';
            for (let who = 0; who < 3; who++) {
                const b = (this.chmodBits >> ((2 - who) * 3)) & 7;
                s += (b & 4 ? 'r' : '-') + (b & 2 ? 'w' : '-') + (b & 1 ? 'x' : '-');
            }
            return s;
        },
        // Set bits from an octal string ("755", "0644"); ignores junk so the
        // editable field can be typed into freely without throwing or jumping.
        chmodSetOctal(oct) {
            const m = String(oct).trim().match(/^0?([0-7]{1,3})$/);
            if (!m) return;
            this.chmodBits = parseInt(m[1].padStart(3, '0'), 8) & 0o777;
        },
        // A preset click sets both the bits and the visible field.
        chmodPreset(oct) { this.chmodSetOctal(oct); this.chmodText = this.chmodOctal; },
        chmodIsPreset(oct) { return this.chmodOctal === oct; },

        async applyChmod() {
            if (!this.chmodFile) return;
            this.chmodLoading = true;
            this.chmodError = '';
            try {
                await this.api('POST', '/api/fm/chmod', {
                    disk: this.currentDisk, path: this.chmodFile.key, mode: this.chmodOctal,
                });
                this.showToast(this.t('chmod.applied') || 'Permissions updated');
                this.closeChmod();
            } catch (e) {
                this.chmodError = e.message || 'Failed to set permissions';
            } finally {
                this.chmodLoading = false;
            }
        },

        // ── Config / code editor — read/edit a file's text content ──────────
        showEditor: false,
        editorFile: null,
        editorContent: '',
        editorOriginal: '',
        editorLoading: false,
        editorSaving: false,
        editorError: '',
        // The CodeMirror instance is NOT kept on `this`: Alpine would wrap it in a
        // reactive Proxy and setValue/undo through the proxy corrupt the document.
        // It lives in _cmStore (keyed by the raw component); read it via _cmGet().
        _cmLoading: null,   // promise that resolves once CodeMirror is on the page

        // ── Image preview zoom (lightbox) ───────────────────────────────────
        zoom: { scale: 1, x: 0, y: 0, dragging: false, _sx: 0, _sy: 0, _ox: 0, _oy: 0 },

        resetZoom() { this.zoom.scale = 1; this.zoom.x = 0; this.zoom.y = 0; this.zoom.dragging = false; },

        // Viewport-center of the lightbox (fixed regardless of the image transform).
        _lbCenter() {
            const lb = document.querySelector('.ff-preview-lightbox');
            const r = lb ? lb.getBoundingClientRect() : { left: 0, top: 0, width: window.innerWidth, height: window.innerHeight };
            return { cx: r.left + r.width / 2, cy: r.top + r.height / 2 };
        },
        // Zoom to `s1`, keeping the point under (clientX, clientY) fixed on screen.
        zoomTo(s1, clientX, clientY) {
            s1 = Math.min(5, Math.max(1, Math.round(s1 * 100) / 100));
            const { cx, cy } = this._lbCenter();
            const dx = clientX - cx, dy = clientY - cy;
            const s0 = this.zoom.scale;
            const vx = (dx - this.zoom.x) / s0, vy = (dy - this.zoom.y) / s0;
            this.zoom.scale = s1;
            if (s1 === 1) { this.zoom.x = 0; this.zoom.y = 0; }
            else { this.zoom.x = dx - s1 * vx; this.zoom.y = dy - s1 * vy; }
        },
        zoomWheel(e) { this.zoomTo(this.zoom.scale + (e.deltaY < 0 ? 0.25 : -0.25), e.clientX, e.clientY); },
        // Click an unzoomed image → zoom to 2× toward the cursor; the +/−/reset
        // buttons zoom toward the centre.
        zoomClick(e) { if (this.zoom.scale === 1) this.zoomTo(2, e.clientX, e.clientY); },
        zoomToggle(e) { this.zoom.scale > 1 ? this.resetZoom() : this.zoomTo(2, e.clientX, e.clientY); },
        zoomStep(delta) { const c = this._lbCenter(); this.zoomTo(this.zoom.scale + delta, c.cx, c.cy); },

        startPan(e) {
            if (this.zoom.scale <= 1) return;
            this.zoom.dragging = true;
            this.zoom._sx = e.clientX; this.zoom._sy = e.clientY;
            this.zoom._ox = this.zoom.x; this.zoom._oy = this.zoom.y;
        },
        panMove(e) {
            if (!this.zoom.dragging) return;
            this.zoom.x = this.zoom._ox + (e.clientX - this.zoom._sx);
            this.zoom.y = this.zoom._oy + (e.clientY - this.zoom._sy);
        },
        endPan() { this.zoom.dragging = false; },
        // Close the lightbox (and reset zoom for next time).
        closePreview() { this.previewFullscreen = false; this.resetZoom(); },

        // ── Full-window PDF viewer ───────────────────────────────────────────
        // The detail panel's <embed> is thumbnail-sized; this opens the same PDF
        // in an overlay that fills the window, with the browser's own viewer
        // (pages, zoom, search, print). Touch devices open a new tab instead:
        // mobile browsers barely render a PDF inside <embed>.
        async openPdfViewer() {
            const f = this.detailFile;
            if (!f || !f.url) return;
            await this._freshPreviewUrl(f);
            if (window.matchMedia && window.matchMedia('(pointer: coarse)').matches) {
                this.openPdfInTab();
                return;
            }
            this.pdfViewer = true;
        },
        closePdfViewer() {
            if (!this.pdfViewer) return;
            if (this._fsElement() === this.$refs.pdfViewer) {
                const exit = document.exitFullscreen || document.webkitExitFullscreen;
                if (exit) exit.call(document);
            }
            this.pdfViewer = false;
        },
        togglePdfFullscreen() {
            const el = this.$refs.pdfViewer;
            if (!el) return;
            if (this._fsElement()) {
                const exit = document.exitFullscreen || document.webkitExitFullscreen;
                if (exit) exit.call(document);
                return;
            }
            const req = el.requestFullscreen || el.webkitRequestFullscreen;
            if (!req) { this.showToast(this.t('toolbar.fullscreen_blocked') || 'Fullscreen is not available here', 'error'); return; }
            const p = req.call(el);
            // In an embedded iframe this rejects unless the host allows fullscreen.
            if (p && p.catch) p.catch(() => this.showToast(this.t('toolbar.fullscreen_blocked') || 'Fullscreen is not available here', 'error'));
        },
        openPdfInTab() {
            const f = this.detailFile;
            if (f && this._absUrl(f.url)) window.open(this._absUrl(f.url), '_blank', 'noopener');
        },
        // An S3/R2 presigned URL or a gated /stream?token= link may have expired
        // since the listing loaded; re-presign it before opening it full-window.
        async _freshPreviewUrl(file) {
            const src = file.url || '';
            if (!/[?&](X-Amz-|Signature=)/.test(src) && !/\/api\/fm\/stream\?.*\btoken=/.test(src)) return;
            try {
                const data = await this.api('POST', '/api/fm/presign', {
                    disk: this.currentDisk, path: file.key, method: 'GET', ttl: this.previewUrlTtl,
                });
                if (data && data.url) { const u = this._absUrl(data.url); if (u) file.url = u; }
            } catch (e) { /* keep the old URL; the viewer shows its own error */ }
        },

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
            try {
                const body = paths.length === 1
                    ? { disk: this.currentDisk, path: paths[0] }
                    : { disk: this.currentDisk, paths };
                // The optimize module recompresses to WebP. (AVIF is delivered free
                // on-the-fly by /api/fm/img, so there's no at-rest format choice.)
                let data = await this.api('POST', '/api/fm/optimize', body);
                let saved = data.total_saved_bytes != null ? data.total_saved_bytes : (data.saved_bytes || 0);
                // A long batch stops at the server's time budget and lists the rest.
                for (let guard = 0; data.truncated && Array.isArray(data.remaining) && data.remaining.length && guard < 50; guard++) {
                    const rest = data.remaining;
                    try {
                        data = await this.api('POST', '/api/fm/optimize', rest.length === 1
                            ? { disk: this.currentDisk, path: rest[0] }
                            : { disk: this.currentDisk, paths: rest });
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

        // The Edit button shows for a text file when the token allows code editing.
        // allow_code_edit defaults FALSE (editing config/executables is opt-in).
        get canEditContent() {
            return this.tokenAllows('allow_code_edit', false);
        },
        _fileExt(file) {
            const name = (file?.name || file?.key || '').toLowerCase();
            const i = name.lastIndexOf('.');
            // Dotfiles like ".env" / ".htaccess": treat the whole name as the ext.
            return i > 0 ? name.slice(i + 1) : (name.startsWith('.') ? name.slice(1) : '');
        },
        // Extensions we treat as text-editable (config + common code/markup).
        editorExtensions: [
            'txt','text','md','markdown','json','json5','yaml','yml','xml','svg',
            'html','htm','vue','css','scss','sass','less','js','mjs','cjs','jsx','ts','tsx',
            'php','phtml','phps','py','rb','pl','pm','lua','sh','bash','zsh','fish',
            'env','ini','conf','cfg','config','toml','properties','sql','log','csv','tsv',
            'htaccess','htpasswd','gitignore','gitattributes','dockerignore','dockerfile',
            'c','h','cpp','cc','hpp','cs','java','go','rs','swift','kt','kts','r','jl','tf','tfvars',
            'graphql','gql','editorconfig','babelrc','eslintrc','prettierrc','npmrc',
        ],
        isTextFile(file) {
            if (!file || file.type === 'dir') return false;
            const name = (file.name || file.key || '').toLowerCase();
            if (name === 'dockerfile' || name === 'makefile' || name === 'procfile') return true;
            return this.editorExtensions.includes(this._fileExt(file));
        },
        canEditFile(file) {
            return this.canEditContent && this.isTextFile(file);
        },

        // CodeMirror 5 mode-module name for an extension (null → plain text).
        _cmMode(ext) {
            const m = {
                js:'javascript', mjs:'javascript', cjs:'javascript', json:'application/json',
                json5:'javascript', ts:'text/typescript', tsx:'jsx', jsx:'jsx',
                php:'application/x-httpd-php', phtml:'application/x-httpd-php', phps:'application/x-httpd-php',
                py:'python', rb:'ruby', pl:'perl', pm:'perl', lua:'lua', go:'go', rs:'rust',
                java:'text/x-java', c:'text/x-csrc', h:'text/x-csrc', cpp:'text/x-c++src',
                cc:'text/x-c++src', hpp:'text/x-c++src', cs:'text/x-csharp', swift:'swift',
                kt:'text/x-kotlin', kts:'text/x-kotlin', r:'r',
                sh:'shell', bash:'shell', zsh:'shell', fish:'shell', env:'shell',
                conf:'shell', cfg:'shell', config:'shell', ini:'properties', properties:'properties',
                toml:'toml', css:'css', scss:'text/x-scss', sass:'text/x-sass', less:'text/x-less',
                html:'htmlmixed', htm:'htmlmixed', vue:'htmlmixed', xml:'xml', svg:'xml',
                md:'markdown', markdown:'markdown', yaml:'yaml', yml:'yaml', sql:'sql',
                dockerfile:'dockerfile', graphql:'application/graphql', gql:'application/graphql',
            };
            return m[ext] || null;
        },

        // Lazy-load CodeMirror 5 (core CSS/JS + the common modes) on first edit, so
        // it never weighs on initial page load. Failure is non-fatal: the bound
        // <textarea> is the fallback editor.
        //
        // Served from FluxFiles' OWN vendored copy (assets/vendor/codemirror/,
        // 5.65.16) — served locally rather than from a CDN because
        // these ~25 scripts execute in the origin that holds the main JWT in
        // memory, and the CDN tags carried no `integrity`, so a compromised or
        // MITM'd cdnjs response was arbitrary code next to the token.
        //
        // A host that already ships CodeMirror (WordPress bundles it under
        // wp-includes/js/codemirror/) can point the page at that copy instead with
        // <meta name="fluxfiles-codemirror" content='{"css":[...],"js":[...]}'>.
        // Modes that copy lacks simply fall back to plain text.
        _hostCodeMirror() {
            try {
                const el = document.head.querySelector('meta[name="fluxfiles-codemirror"]');
                const cfg = el ? JSON.parse(el.getAttribute('content') || '') : null;
                const ok = (a) => Array.isArray(a) && a.every((u) => typeof u === 'string' && /^(https?:\/\/|\/(?!\/))/.test(u));
                if (cfg && ok(cfg.js || []) && ok(cfg.css || []) && (cfg.js || []).length) return cfg;
            } catch (e) { /* ignore: use the vendored copy */ }
            return null;
        },
        _ensureCodeMirror() {
            if (window.CodeMirror && window.CodeMirror.fromTextArea) return Promise.resolve();
            if (this._cmLoading) return this._cmLoading;
            const host = this._hostCodeMirror();
            if (host) {
                this._cmLoading = (async () => {
                    for (const href of (host.css || [])) {
                        await new Promise((res) => {
                            const l = document.createElement('link');
                            l.rel = 'stylesheet'; l.href = href; l.onload = res; l.onerror = res;
                            document.head.appendChild(l);
                        });
                    }
                    for (const src of host.js) {
                        // A script that fails to load is not fatal: the caller falls back to the textarea.
                        await new Promise((res) => {
                            const s = document.createElement('script');
                            s.src = src; s.onload = res; s.onerror = res;
                            document.head.appendChild(s);
                        });
                    }
                    // WordPress exposes its copy as wp.CodeMirror.
                    // (WordPress also defines a window.CodeMirror stub without fromTextArea, so test for that.)
                    if (!(window.CodeMirror && window.CodeMirror.fromTextArea) && window.wp && window.wp.CodeMirror) window.CodeMirror = window.wp.CodeMirror;
                    return true;
                })();
                return this._cmLoading;
            }
            const base = FM_ASSETS_BASE + '/vendor/codemirror';
            const css = (href) => new Promise((res) => {
                const l = document.createElement('link');
                l.rel = 'stylesheet'; l.href = href + ('?v=' + FM_VENDOR_VER.codemirror); l.onload = res; l.onerror = res;
                document.head.appendChild(l);
            });
            const js = (src) => new Promise((res, rej) => {
                const s = document.createElement('script');
                s.src = src + ('?v=' + FM_VENDOR_VER.codemirror); s.onload = res; s.onerror = rej;
                document.head.appendChild(s);
            });
            this._cmLoading = (async () => {
                await Promise.all([
                    css(base + '/codemirror.min.css'),
                    css(base + '/theme/material-darker.min.css'),
                ]);
                await js(base + '/codemirror.min.js');
                // The 'simple mode' addon must load before modes built on it
                // (rust, dockerfile) — otherwise they throw `defineSimpleMode is
                // not a function` at load. Non-fatal but noisy; load it first.
                try { await js(base + '/addon/mode/simple.min.js'); } catch (e) { /* skip */ }
                // Order matters: htmlmixed needs xml/javascript/css; php needs clike+htmlmixed.
                const modes = [
                    'xml','javascript','css','clike','htmlmixed','php','jsx','python','ruby',
                    'perl','shell','go','rust','lua','swift','sql','yaml','markdown','toml',
                    'properties','dockerfile','r',
                ];
                for (const mode of modes) {
                    try { await js(base + '/mode/' + mode + '/' + mode + '.min.js'); } catch (e) { /* skip */ }
                }
                return true;
            })();
            return this._cmLoading;
        },

        _cmGet() { return _cmStore.get(window.Alpine.raw(this)) || null; },

        _mountCM() {
            const ta = document.getElementById('ff-editor-ta');
            if (!ta || !window.CodeMirror || !window.CodeMirror.fromTextArea) return;   // textarea fallback already works
            const mode = this._cmMode(this._fileExt(this.editorFile));
            const dark = document.documentElement.classList.contains('dark');
            let cm = this._cmGet();
            if (cm) {
                cm.setOption('mode', mode);
                cm.setOption('theme', dark ? 'material-darker' : 'default');
                cm.setValue(this.editorContent);
                cm.clearHistory();
                setTimeout(() => cm.refresh(), 0);
                return;
            }
            cm = window.CodeMirror.fromTextArea(ta, {
                mode, lineNumbers: true, lineWrapping: false, indentUnit: 2, tabSize: 2,
                theme: dark ? 'material-darker' : 'default',
            });
            _cmStore.set(window.Alpine.raw(this), cm);
            cm.setValue(this.editorContent);
            cm.on('change', (c) => { this.editorContent = c.getValue(); });
            setTimeout(() => cm.refresh(), 0);
        },

        async openEditor(file) {
            if (!file || !this.canEditFile(file)) return;
            this.editorFile = file;
            this.showEditor = true;
            this.editorError = '';
            this.editorContent = '';
            this.editorOriginal = '';
            this.editorLoading = true;
            try {
                const data = await this.api('GET',
                    '/api/fm/content?disk=' + encodeURIComponent(this.currentDisk) +
                    '&path=' + encodeURIComponent(file.key));
                this.editorContent = data.content || '';
                this.editorOriginal = this.editorContent;
                this.editorLoading = false;
                await this._ensureCodeMirror();
                this.$nextTick(() => this._mountCM());
            } catch (e) {
                this.editorLoading = false;
                this.editorError = e.message || this.t('editor.load_failed') || 'Failed to open file';
            }
        },

        get editorDirty() { return this.editorContent !== this.editorOriginal; },

        closeEditor() {
            if (this.editorDirty &&
                !confirm(this.t('editor.discard_confirm') || 'Discard unsaved changes?')) return;
            this.showEditor = false;
            this.editorFile = null;
            this.editorError = '';
            const cm = this._cmGet();
            if (cm) cm.setValue('');
        },

        async saveEditor() {
            if (!this.editorFile || this.editorSaving || !this.editorDirty) return;
            this.editorSaving = true;
            this.editorError = '';
            try {
                const data = await this.api('PUT', '/api/fm/content', {
                    disk: this.currentDisk, path: this.editorFile.key, content: this.editorContent,
                });
                this.editorOriginal = this.editorContent;
                if (this.detailFile && data && typeof data.size === 'number') {
                    this.detailFile.size = data.size;
                    this._listRev++;
                }
                this.showToast(this.t('editor.saved') || 'Saved');
            } catch (e) {
                this.editorError = e.message || this.t('editor.save_failed') || 'Save failed';
            } finally {
                this.editorSaving = false;
            }
        },

        async loadQuota() {
            try {
                const data = await this.api('GET',
                    '/api/fm/quota?disk=' + encodeURIComponent(this.currentDisk));
                if (data) {
                    this.quotaInfo = data;
                    // SFTP (and other remote disks with no cheap usage): the server
                    // reports supported:false instead of running a slow recursive
                    // walk. Hide the storage meter rather than show a misleading 0.
                    this.quotaSupported = data.supported !== false;
                    if (!this.quotaSupported) {
                        this.quotaPercent = 0;
                        this.quotaLabel = '';
                        return;
                    }
                    // used_mb is rounded server-side, so anything under 1 MB reads as 0:
                    // prefer the exact used_bytes when the server sends it.
                    const usedBytes = typeof data.used_bytes === 'number'
                        ? data.used_bytes : (data.used_mb || 0) * 1024 * 1024;
                    const usedMb = usedBytes / (1024 * 1024);
                    const maxMb = data.max_mb || 0;
                    if (maxMb > 0) {
                        this.quotaPercent = Math.min(100, Math.round((usedMb / maxMb) * 100));
                        // Exact usage (formatSize) over the limit: "214 KB / 20 MB", never a rounded "0 / 20 MB".
                        this.quotaLabel = this.formatSize(usedBytes) + ' / '
                            + (maxMb >= 1024 ? (maxMb / 1024).toFixed(0) + ' GB' : Math.round(maxMb) + ' MB');
                    } else {
                        this.quotaPercent = 0;
                        this.quotaLabel = this.t('quota.used', { size: this.formatSize(usedBytes) });
                    }
                }
            } catch (_) {
                // Quota not available, that's ok
            }
        }
    });
}

// The bundle is an IIFE, so expose the component factory that index.html
// references from x-data="fluxFilesApp()".
window.fluxFilesApp = fluxFilesApp;
