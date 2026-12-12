// Chunk "embeds": the four BYO-embed dialogs (template.html): terminal, PDF tools, office and
// e-sign, each an iframe of the operator's own self-hosted tool. Loaded the first time one
// opens (core/tools.js _openEmbed()). Built by scripts/build-ui.sh into assets/ui/embeds.min.js;
// core keeps the show* flags, the URL getters (the http(s)-validated token claims), close*()
// and the open*() stubs. The iframe sandbox / referrerpolicy attributes live in the template.
import template from './template.html';

window.FluxFilesUI.__define('embeds', {
    methods: {
        _openTerminal() { if (this.canTerminal) this.showTerminal = true; },
        _openPdfTools() { if (this.pdfToolsUrl) this.showPdfTools = true; },
        // src / name were worked out at click time (the {url} placeholder is already substituted).
        // The stub validated the URL claim already; refuse anything that is not http(s) again here.
        _openOffice(src, name) {
            if (!/^https?:\/\//i.test(src)) return;
            this.officeSrc = src;
            this.officeFileName = name;
            this.showOffice = true;
        },
        _openEsign(src, name) {
            if (!/^https?:\/\//i.test(src)) return;
            this.esignSrc = src;
            this.esignFileName = name;
            this.showEsign = true;
        },
    },
    template,
});
