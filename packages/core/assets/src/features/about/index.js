// Chunk "about": the About dialog (template.html) and its behaviour. Loaded the first
// time the dialog opens (core/tools.js openAbout()). Built by scripts/build-ui.sh into
// assets/ui/about.min.js; core keeps showAbout / _aboutOpener and the footer entry.
import template from './template.html';

window.FluxFilesUI.__define('about', {
    methods: {
        _openAbout() {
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
    },
    getters: {
        // Third-party notices: a copy of THIRD-PARTY-NOTICES.md ships as a plain-text asset
        // next to fm.js (tests/unit/test-notices-asset.php keeps it identical), so the link
        // matches the installed version without the UI ever knowing that version.
        get aboutNoticesUrl() {
            return window.FluxFilesUI.assetsBase + '/THIRD-PARTY-NOTICES.txt';
        },
        // Product docs on the landing site, in the UI language (the landing's 16 languages
        // equal lang/*.json; English lives at the root). Unknown language -> English.
        get aboutDocsUrl() {
            const base = 'https://fluxfiles.thai-pc.com/';
            const l = String(this.locale || '').toLowerCase().split(/[-_]/)[0];
            const langs = ['ar', 'de', 'es', 'fr', 'hi', 'it', 'ja', 'ko', 'nl', 'pt', 'ru', 'th', 'tr', 'vi', 'zh'];
            return base + (langs.includes(l) ? l + '/' : '') + 'docs/';
        },
    },
    template,
});
