// Stubs for the Activity log + Compliance scorecard (lazy chunk features/audit) and the doctor
// panel (lazy chunk features/doctor).
// Part of the fluxFilesApp() component; composed in ../main.js (see lib/compose.js).

// What the stubs are about to call: a chunk that lacks one (stale cache) fails like a 404.
const AUDIT_MEMBERS = ['_openActivity', '_openComplianceScorecard', 'runFixity', 'verifyChain', 'downloadAuditExport'];

export function diagnostics() {
    return {
        // The Activity log and the Compliance scorecard are the lazy chunk assets/src/features/audit;
        // these stubs load it on first use. The disk is read at click time, not after the load.
        async openActivity() {
            if (this._auditOpening) return;
            const disk = this.currentDisk;
            this._auditOpening = true;
            let ok;
            try { ok = await this.ensureFeature('audit', AUDIT_MEMBERS); } finally { this._auditOpening = false; }
            if (ok) await this._openActivity(disk);
        },

        async openComplianceScorecard() {
            if (this._complianceOpening) return;
            this._complianceOpening = true;
            let ok;
            try { ok = await this.ensureFeature('audit', AUDIT_MEMBERS); } finally { this._complianceOpening = false; }
            if (ok) await this._openComplianceScorecard();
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
