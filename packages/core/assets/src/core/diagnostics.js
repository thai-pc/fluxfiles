// Activity log, compliance scorecard and the doctor (diagnostics) panel.
// Part of the fluxFilesApp() component; composed in ../main.js (see lib/compose.js).

export function diagnostics() {
    return {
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
    };
}
