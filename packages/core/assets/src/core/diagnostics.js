// Activity log, compliance scorecard and the doctor panel's stub (the panel is the lazy chunk
// features/doctor).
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

        // The panel itself (checks, snippets, AI test) is the lazy chunk assets/src/features/doctor;
        // this stub loads it on first use. The disk is read at click time, not after the load.
        async openDoctor() {
            if (this._doctorOpening) return;
            const disk = this.currentDisk;
            this._doctorOpening = true;
            let ok;
            try { ok = await this.ensureFeature('doctor', ['_openDoctor', 'runAiTest']); } finally { this._doctorOpening = false; }
            if (ok) await this._openDoctor(disk);
        },

        // Localised label for an audit action code (upload/rename/chmod/…). Falls
        // back to the raw code so a new server action never shows blank.
        auditActionLabel(action) {
            if (!action) return '—';
            const k = 'audit.action.' + action;
            const v = this.t(k);
            return v === k ? action : v;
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
