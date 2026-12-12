// Chunk "pdf-viewer": the full-window PDF overlay (template.html) and its full-screen toggle.
// Loaded the first time the viewer opens (core/lightbox.js openPdfViewer()). Built by
// scripts/build-ui.sh into assets/ui/pdf-viewer.min.js; core keeps the pdfViewer flag,
// closePdfViewer(), openPdfInTab() and the stub (the detail panel's thumbnail is core markup).
import template from './template.html';

window.FluxFilesUI.__define('pdf-viewer', {
    methods: {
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
    },
    template,
});
