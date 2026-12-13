// Chunk "doctor": the Bucket Doctor panel (template.html): the disk's connection checks, the
// remediation snippets and the manual AI connection test. Loaded the first time the panel opens
// (core/diagnostics.js openDoctor()). Built by scripts/build-ui.sh into assets/ui/doctor.min.js;
// core keeps showDoctor, the canDiagnose gate the toolbar reads and the stub.
// The panel is bound to the disk it was opened on (doctorDisk): "Re-run" and the AI test go back
// to it, whatever disk the manager shows by then.
import template from './template.html';

window.FluxFilesUI.__define('doctor', {
    state: {
        doctorDisk: '',
        doctorReport: null,
        doctorLoading: false,
        doctorError: '',
        aiTestResult: null,
        aiTesting: false,
        _doctorSeq: 0,      // only the newest report may paint (a slow one for another disk must not)
    },
    methods: {
        // disk was read at click time (the stub), not after the chunk loaded.
        async _openDoctor(disk) {
            this.doctorDisk = disk;
            this.showDoctor = true;
            this.doctorReport = null;
            this.doctorError = '';
            this.aiTestResult = null; // never auto-runs: every AI test is a paid provider call
            await this.loadDoctor();
        },
        closeDoctor() {
            this.showDoctor = false;
        },

        // Localised label for a doctor check id (reachability/write/…); the raw id
        // is the fallback when a translation is missing. The check `message`/`fix`
        // stay in English (they carry the provider's own technical/AWS detail).
        doctorLabel(id) {
            const k = 'doctor.check.' + id;
            const v = this.t(k);
            return v === k ? id : v;
        },

        async loadDoctor() {
            const seq = ++this._doctorSeq;
            this.doctorLoading = true;
            this.doctorError = '';
            try {
                const data = await this.api('GET', '/api/fm/disk/doctor?disk=' + encodeURIComponent(this.doctorDisk));
                if (seq !== this._doctorSeq) return;
                this.doctorReport = data || null;
            } catch (e) {
                if (seq !== this._doctorSeq) return;
                this.doctorError = e.message || this.t('error.generic');
                this.doctorReport = null;
            } finally {
                if (seq === this._doctorSeq) this.doctorLoading = false;
            }
        },

        // Manual AI connection test (one tiny real vision call, 2/min server-side).
        // A failed test is HTTP 200 with ok:false; only the gate itself throws.
        async runAiTest() {
            if (this.aiTesting) return;
            this.aiTesting = true;
            this.aiTestResult = null;
            const disk = this.doctorDisk;
            try {
                const result = await this.api('POST', '/api/fm/ai/test', { disk });
                if (disk === this.doctorDisk) this.aiTestResult = result;   // else: reopened on another disk
            } catch (e) {
                if (disk === this.doctorDisk) this.aiTestResult = { ok: false, code: null, message: e.message || this.t('error.generic') };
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
    },
    template,
});
