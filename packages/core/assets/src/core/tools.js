// File permissions (chmod), terminal, About/white-label dialog, and the PDF / office / e-sign embeds.
// Part of the fluxFilesApp() component; composed in ../main.js (see lib/compose.js).

export function tools(FM_ASSETS_BASE) {
    return {
        // ── File permissions (chmod) — SFTP disks only ──────────────────────
        diskDriver: '',
        showChmod: false,
        chmodFile: null,
        chmodBits: 0,          // 0-511 (octal 000-777)
        chmodLoading: false,
        chmodError: '',
        chmodText: '644',      // the editable octal field (typed value, may be mid-edit)
        // Common modes for one-click setting (file 6xx, dir/exec 7xx).
        chmodPresets: ['600', '640', '644', '700', '750', '755'],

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
        // Third-party notices: a copy of THIRD-PARTY-NOTICES.md ships as a plain-text asset
        // next to fm.js (tests/unit/test-notices-asset.php keeps it identical), so the link
        // matches the installed version without the UI ever knowing that version.
        get aboutNoticesUrl() {
            return FM_ASSETS_BASE + '/THIRD-PARTY-NOTICES.txt';
        },
        // Product docs on the landing site, in the UI language (the landing's 16 languages
        // equal lang/*.json; English lives at the root). Unknown language -> English.
        get aboutDocsUrl() {
            const base = 'https://fluxfiles.thai-pc.com/';
            const l = String(this.locale || '').toLowerCase().split(/[-_]/)[0];
            const langs = ['ar', 'de', 'es', 'fr', 'hi', 'it', 'ja', 'ko', 'nl', 'pt', 'ru', 'th', 'tr', 'vi', 'zh'];
            return base + (langs.includes(l) ? l + '/' : '') + 'docs/';
        },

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
        openAbout(ev) {
            if (!this.aboutEnabled) return;
            this._aboutOpener = (ev && ev.currentTarget) || document.activeElement;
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

        // Optional self-hosted PDF-tools URL (Stirling-PDF) from the token. When set, a
        // "PDF tools" button embeds it — merge/split/OCR/convert on the operator's own
        // server. Free BYO-embed, http(s) only. Empty → no button.
        showPdfTools: false,
        get pdfToolsUrl() {
            const u = String((this._tokenPayload() || {}).pdf_tools_url || '');
            return /^https?:\/\//i.test(u) ? u : '';
        },
        openPdfTools() { if (this.pdfToolsUrl) this.showPdfTools = true; },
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
            this.officeSrc = base.indexOf('{url}') !== -1
                ? base.replace('{url}', encodeURIComponent(this._absUrl(file.url) || ''))
                : base;
            this.officeFileName = file.name || '';
            this.showOffice = true;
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
            this.esignSrc = base.indexOf('{url}') !== -1
                ? base.replace('{url}', encodeURIComponent(this._absUrl(file.url) || ''))
                : base;
            this.esignFileName = file.name || '';
            this.showEsign = true;
        },
        closeEsign() { this.showEsign = false; this.esignSrc = ''; },

        openTerminal() {
            if (this.canTerminal) this.showTerminal = true;
        },
        closeTerminal() {
            this.showTerminal = false;
        },

        async openChmod(file) {
            if (!file) return;
            this.chmodFile = file;
            this.showChmod = true;
            this.chmodError = '';
            this.chmodLoading = true;
            try {
                const data = await this.api('GET',
                    '/api/fm/chmod?disk=' + encodeURIComponent(this.currentDisk) +
                    '&path=' + encodeURIComponent(file.key));
                this.chmodBits = parseInt(data.mode, 8) || 0;
                this.chmodText = this.chmodOctal;
            } catch (e) {
                this.chmodError = e.message || 'Failed to read permissions';
            } finally {
                this.chmodLoading = false;
            }
        },
        closeChmod() { this.showChmod = false; this.chmodFile = null; },

        // Toggle one rwx bit. who: 0=owner,1=group,2=world; perm: 4=r,2=w,1=x.
        chmodToggle(who, perm) {
            const mask = perm << ((2 - who) * 3);
            this.chmodBits ^= mask;
            this.chmodText = this.chmodOctal; // keep the typed field in sync
        },
        chmodHas(who, perm) {
            const mask = perm << ((2 - who) * 3);
            return (this.chmodBits & mask) !== 0;
        },
        get chmodOctal() {
            return ((this.chmodBits >> 6) & 7).toString() + ((this.chmodBits >> 3) & 7).toString() + (this.chmodBits & 7).toString();
        },
        // Symbolic rwx string (e.g. "rwxr-xr-x") — universal, needs no translation.
        get chmodSymbolic() {
            let s = '';
            for (let who = 0; who < 3; who++) {
                const b = (this.chmodBits >> ((2 - who) * 3)) & 7;
                s += (b & 4 ? 'r' : '-') + (b & 2 ? 'w' : '-') + (b & 1 ? 'x' : '-');
            }
            return s;
        },
        // Set bits from an octal string ("755", "0644"); ignores junk so the
        // editable field can be typed into freely without throwing or jumping.
        chmodSetOctal(oct) {
            const m = String(oct).trim().match(/^0?([0-7]{1,3})$/);
            if (!m) return;
            this.chmodBits = parseInt(m[1].padStart(3, '0'), 8) & 0o777;
        },
        // A preset click sets both the bits and the visible field.
        chmodPreset(oct) { this.chmodSetOctal(oct); this.chmodText = this.chmodOctal; },
        chmodIsPreset(oct) { return this.chmodOctal === oct; },

        async applyChmod() {
            if (!this.chmodFile) return;
            this.chmodLoading = true;
            this.chmodError = '';
            try {
                await this.api('POST', '/api/fm/chmod', {
                    disk: this.currentDisk, path: this.chmodFile.key, mode: this.chmodOctal,
                });
                this.showToast(this.t('chmod.applied') || 'Permissions updated');
                this.closeChmod();
            } catch (e) {
                this.chmodError = e.message || 'Failed to set permissions';
            } finally {
                this.chmodLoading = false;
            }
        },
    };
}
