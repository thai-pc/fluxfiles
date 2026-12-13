// File permissions (chmod), terminal, About/white-label dialog, and the PDF / office / e-sign embeds.
// Part of the fluxFilesApp() component; composed in ../main.js (see lib/compose.js).

export function tools() {
    return {
        // ── File permissions (chmod) — SFTP disks only ──────────────────────
        diskDriver: '',
        showChmod: false,
        _chmodOpening: false,  // a chunk load is in flight: a second click must not open twice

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
        _embedOpening: {},     // per dialog: a chunk load is in flight, a second click must not open twice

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
        // The dialog itself (template, closeAbout, trapAboutFocus, the notices/docs links) is
        // the lazy chunk assets/src/features/about; this stub loads it on first use.
        async openAbout(ev) {
            if (!this.aboutEnabled) return;
            this._aboutOpener = (ev && ev.currentTarget) || document.activeElement;
            if (await this.ensureFeature('about', ['_openAbout'])) this._openAbout();
        },

        // Optional self-hosted PDF-tools URL (Stirling-PDF) from the token. When set, a
        // "PDF tools" button embeds it — merge/split/OCR/convert on the operator's own
        // server. Free BYO-embed, http(s) only. Empty → no button.
        showPdfTools: false,
        get pdfToolsUrl() {
            const u = String((this._tokenPayload() || {}).pdf_tools_url || '');
            return /^https?:\/\//i.test(u) ? u : '';
        },
        // The four embed dialogs (terminal, PDF tools, office, e-sign: template, iframes) are the
        // lazy chunk assets/src/features/embeds; these stubs load it on first use. The flags, the
        // URL getters and the close*() stay here: the toolbar, the registry and the key handlers
        // read them while the chunk is unloaded. Click-time state (the office/e-sign document URL,
        // which the token's URL claim and the selection may change while the chunk loads) is
        // captured here and handed to the chunk.
        async _openEmbed(method, ...args) {
            if (this._embedOpening[method]) return;
            this._embedOpening[method] = true;
            const session = this._sessionScope();   // the URL and the document are this account's
            let ok;
            try { ok = await this.ensureFeature('embeds', [method]); } finally { this._embedOpening[method] = false; }
            if (ok && session === this._sessionScope()) this[method](...args);
        },
        openPdfTools() { if (this.pdfToolsUrl) return this._openEmbed('_openPdfTools'); },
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
            const src = base.indexOf('{url}') !== -1
                ? base.replace('{url}', encodeURIComponent(this._absUrl(file.url) || ''))
                : base;
            return this._openEmbed('_openOffice', src, file.name || '');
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
            const src = base.indexOf('{url}') !== -1
                ? base.replace('{url}', encodeURIComponent(this._absUrl(file.url) || ''))
                : base;
            return this._openEmbed('_openEsign', src, file.name || '');
        },
        closeEsign() { this.showEsign = false; this.esignSrc = ''; },

        openTerminal() {
            if (this.canTerminal) return this._openEmbed('_openTerminal');
        },
        closeTerminal() {
            this.showTerminal = false;
        },

        // The dialog itself (template, grid, presets, apply) is the lazy chunk
        // assets/src/features/chmod; this stub loads it on first use.
        async openChmod(file) {
            if (!file || this._chmodOpening) return;
            const disk = this.currentDisk;   // click-time disk (the chunk may take a moment to load)
            this._chmodOpening = true;
            let ok;
            try { ok = await this.ensureFeature('chmod', ['_openChmod']); } finally { this._chmodOpening = false; }
            if (ok) await this._openChmod(file, disk);
        },
    };
}
