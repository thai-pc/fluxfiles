// Chunk "audit": the Activity log (with the audit-export tools: export, integrity check, log
// verification) and the Compliance Readiness Scorecard (template.html). Loaded the first time
// either opens (core/diagnostics.js openActivity() / openComplianceScorecard()). Built by
// scripts/build-ui.sh into assets/ui/audit.min.js; core keeps showActivity,
// showComplianceScorecard, the canAudit / auditExportGate gates the toolbar and menu read, and
// the two stubs.
// The Activity panel is bound to the disk it was opened on (auditDisk): the integrity check and
// the log verification go back to it, whatever disk the manager shows by then.
import template from './template.html';

window.FluxFilesUI.__define('audit', {
    state: {
        // Activity log (audit) panel
        auditDisk: '',
        activityEntries: [],
        activityLoading: false,
        activityError: '',
        _activitySeq: 0,    // only the newest list read may paint (a slow one for older filters must not)
        activityFilter: { action: '', path: '', from: '', to: '' },
        auditExportBusy: false,

        // Integrity tools (audit-export module)
        fixityBusy: false,
        fixityResult: null,
        fixityError: '',
        chainBusy: false,
        chainResult: null,
        chainError: '',

        // Compliance Readiness Scorecard (docs/design/COMPLIANCE-SCORECARD-DESIGN.md) —
        // free/core, read-only, gated by the same `audit` perm as the Activity log.
        complianceData: null,
        complianceLoading: false,
        complianceError: '',
    },
    getters: {
        // /audit/verify is per-DISK, so the server only serves an unscoped token.
        get canVerifyChain() {
            return this.auditExportGate === 'on' && String(this._tokenPayload().prefix || '').replace(/\//g, '') === '';
        },
    },
    methods: {
        // disk was read at click time (the stub), not after the chunk loaded.
        async _openActivity(disk) {
            if (disk !== this.auditDisk) {      // integrity results belong to the disk they were run on
                this.fixityResult = this.chainResult = null;
                this.fixityError = this.chainError = '';
            }
            this.auditDisk = disk;
            this.showActivity = true;
            this.activityError = '';
            await this.loadActivity();
        },

        async loadActivity() {
            const seq = ++this._activitySeq;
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
                if (seq !== this._activitySeq) return;
                this.activityEntries = Array.isArray(data) ? data : [];
            } catch (e) {
                if (seq !== this._activitySeq) return;
                this.activityError = e.message || this.t('error.generic');
                this.activityEntries = [];
            } finally {
                if (seq === this._activitySeq) this.activityLoading = false;
            }
        },

        closeActivity() {
            this.showActivity = false;
        },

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

        async runFixity() {
            if (this.fixityBusy) return;
            this.fixityBusy = true;
            this.fixityError = '';
            const disk = this.auditDisk;
            try {
                const result = await this.api('POST', '/api/fm/fixity/check', { disk });
                if (disk === this.auditDisk) this.fixityResult = result;     // else: reopened on another disk
                this.loadActivity();
            } catch (e) {
                if (disk !== this.auditDisk) return;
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
            const disk = this.auditDisk;
            try {
                const result = await this.api('GET', '/api/fm/audit/verify?disk=' + encodeURIComponent(disk));
                if (disk === this.auditDisk) this.chainResult = result;
            } catch (e) {
                if (disk !== this.auditDisk) return;
                this.chainResult = null;
                this.chainError = e.message || this.t('error.generic');
            } finally {
                this.chainBusy = false;
            }
        },

        async _openComplianceScorecard() {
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

        // Localised label for an audit action code (upload/rename/chmod/…). Falls
        // back to the raw code so a new server action never shows blank.
        auditActionLabel(action) {
            if (!action) return '—';
            const k = 'audit.action.' + action;
            const v = this.t(k);
            return v === k ? action : v;
        },
    },
    template,
});
