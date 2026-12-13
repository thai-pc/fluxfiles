// Chunk "mod-ai-vision": the panel (template.html) of the paid `ai` module: background removal,
// upscale and smart crop of an image. Registered in core/modules.js and loaded the first time it
// opens for a file. Built by scripts/build-ui.sh into assets/ui/mod-ai-vision.min.js.
// The panel is bound to the file and the disk it was opened on (aiVisionTarget, aiVisionDisk).
import template from './template.html';

window.FluxFilesUI.__define('mod-ai-vision', {
    state: {
        showAiVision: false,
        aiVisionDisk: '',
        aiVisionTarget: null,       // the file the panel was opened for
        aiVisionBusyOp: '',         // '' | 'bg_remove' | 'upscale' | 'smart_crop'
        aiVisionError: '',
        aiVisionErrorCode: '',
        aiVisionResultPath: '',     // path of the last successfully produced file
    },
    getters: {
        get aiVisionErrorIsInstall() { return this._isInstallError(this.aiVisionErrorCode); },
    },
    methods: {
        closeAiVision() { this.showAiVision = false; },

        async runAiVision(op) {
            if (!this.aiVisionTarget || this.aiVisionBusyOp) return;
            this.aiVisionBusyOp = op;
            this.aiVisionError = '';
            this.aiVisionErrorCode = '';
            this.aiVisionResultPath = '';
            const target = this.aiVisionTarget;   // the dialog may be reopened for another file meanwhile
            try {
                const data = await this.api('POST', '/api/fm/ai-vision', {
                    disk: this.aiVisionDisk, path: target.key, op,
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
    },
    // Called by openModule() with what was read at click time.
    open(item, disk) {
        this.aiVisionDisk = disk;
        this.aiVisionTarget = item;
        this.aiVisionError = '';
        this.aiVisionErrorCode = '';
        this.aiVisionResultPath = '';
        this.showAiVision = true;
    },
    close() { this.closeAiVision(); },
    template,
});
