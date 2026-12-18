// Component init(): token/config handshake, locale boot, event wiring.
// Part of the fluxFilesApp() component; composed in ../main.js (see lib/compose.js).

export function boot(env) {
    return {
        // Init
        init() {
            // Safety net: never trap the UI behind the boot spinner. If messages
            // can't be fetched (offline, route error), reveal anyway after 3s —
            // raw keys are a last resort, an infinite spinner is worse.
            if (!this.i18nReady) {
                setTimeout(() => { this._i18nForceReady = true; }, 3000);
            }

            // Restore detail panel width from localStorage
            try {
                const w = parseInt(localStorage.getItem('fluxfiles_detail_width'), 10);
                if (w >= 280 && w <= 600) this.detailPanelWidth = w;
            } catch (_) {}

            // Restore sort + filter preferences
            try {
                const sb = localStorage.getItem('fluxfiles_sort_by');
                if (sb && ['name','date','size','type'].includes(sb)) this.sortBy = sb;
                const sd = localStorage.getItem('fluxfiles_sort_dir');
                if (sd === 'asc' || sd === 'desc') this.sortDir = sd;
                const tf = localStorage.getItem('fluxfiles_type_filter');
                if (tf && ['all','image','video','audio','document','other'].includes(tf)) this.typeFilter = tf;
            } catch (_) {}

            // Persist whenever they change
            this.$watch('sortBy', (v) => { try { localStorage.setItem('fluxfiles_sort_by', v); } catch (_) {} });
            this.$watch('sortDir', (v) => { try { localStorage.setItem('fluxfiles_sort_dir', v); } catch (_) {} });
            this.$watch('typeFilter', (v) => { try { localStorage.setItem('fluxfiles_type_filter', v); } catch (_) {} });

            // A new search, filter or sort starts again at the first chunk of cards
            // (the cap only ever grows while scrolling, so a long scroll would leave it high).
            for (const k of ['searchQuery', 'typeFilter', 'sortBy', 'sortDir']) {
                this.$watch(k, () => this._resetRenderCaps());
            }

            // White-label: title + accent follow the token (also on refresh).
            this.applyBranding();
            this.$watch('token', () => this.applyBranding());

            // Close preview lightbox when detail file is cleared
            this.$watch('detailFile', (v) => { if (!v) { this.previewFullscreen = false; this.closePdfViewer(); } });

            // Detail panel resize (desktop)
            this._resizeDetailMove = (e) => {
                if (!this._resizeDetail) return;
                const delta = this._resizeDetail.startX - e.clientX; // drag left = positive = wider
                let w = this._resizeDetail.startW + delta;
                w = Math.max(280, Math.min(600, w));
                this.detailPanelWidth = w;
            };
            this._resizeDetailUp = () => {
                if (!this._resizeDetail) return;
                this._resizeDetail = null;
                document.removeEventListener('mousemove', this._resizeDetailMove);
                document.removeEventListener('mouseup', this._resizeDetailUp);
                document.body.style.cursor = '';
                document.body.style.userSelect = '';
                try { localStorage.setItem('fluxfiles_detail_width', String(this.detailPanelWidth)); } catch (_) {}
            };

            // Global drag-and-drop guard. The dropzone is a small target; without
            // this, a file dropped anywhere else (e.g. a .zip onto the file grid)
            // triggers the browser's default "open the file" behaviour, which
            // navigates away and replaces the whole app with the raw file. Block
            // that everywhere, and treat a drop anywhere in the manager as an
            // upload (the dropzone keeps handling its own drops).
            window.addEventListener('dragover', (e) => { e.preventDefault(); });
            window.addEventListener('drop', (e) => {
                if (e.target && e.target.closest && e.target.closest('.ff-dropzone')) return;
                e.preventDefault();
                const dropped = e.dataTransfer && e.dataTransfer.files;
                if (dropped && dropped.length && this.token) this.uploadFiles(dropped);
            });

            window.addEventListener('message', (e) => {
                // Validate sender identity FIRST: only the real parent window can ever
                // reach this handler, from the very first message (including the initial
                // FM_CONFIG handshake). Without this, any same-page sibling frame/script
                // that merely knows the iframe's DOM id could win the FM_CONFIG race and
                // get _parentOrigin locked to an attacker origin (origin strings alone
                // don't prove the message came from the window we think it did).
                if (e.source !== window.parent) return;
                // Validate origin: trust first FM_CONFIG sender, then lock to that origin
                if (this._parentOrigin && e.origin !== this._parentOrigin) return;

                const msg = e.data;
                if (!msg || msg.source !== 'fluxfiles') return;

                if (msg.type === 'FM_CONFIG') {
                    if (!this._parentOrigin) this._parentOrigin = e.origin;
                    const p = msg.payload;

                    // Idempotency guard: chatty hosts (React/Vue re-renders, double
                    // sends) can post the same FM_CONFIG repeatedly. Only (re)load when
                    // something that affects the listing actually changed — otherwise a
                    // duplicate config would re-fire list + quota + lang every time.
                    const sig = [p.token || '', p.disk || 'local', p.path || '', p.locale || '', p.endpoint || ''].join('|');
                    const changed = sig !== this._lastConfigSig;
                    this._lastConfigSig = sig;

                    const was = [this.currentDisk, this._sessionScope()].join('|');
                    const session = this._sessionScope();
                    const listed = ((this.config && this.config.disks) || []).join();
                    // Only a config that differs says where to be. A re-send (theme, mode,
                    // multiple) must not undo a disk or folder the user switched to since.
                    if (changed) this.token = p.token || '';
                    this._askedDisks = Array.isArray(p.disks) ? p.disks : null;
                    const pick = this._resolveDisks(p.disk || 'local', this._askedDisks);
                    if (changed) {
                        this.currentDisk = pick.disk;
                        this.endpoint = p.endpoint || '';
                        if (p.path !== undefined) this.currentPath = p.path || '';
                        // Disk, server, user and tenant: when one changes, what is selected is no longer theirs.
                        if (this._sessionScope() !== session) this._leaveSession();
                        if ([this.currentDisk, this._sessionScope()].join('|') !== was) this._leaveDisk();
                    }
                    this.config = Object.assign({}, p, { disks: pick.disks });
                    this.authRequired = false;
                    this._initTheme();
                    // The host took the current disk off the list: move to one it still offers.
                    if (!changed && listed !== pick.disks.join() && !pick.disks.includes(this.currentDisk)) {
                        this.switchDisk(pick.disk);
                    }

                    if (!changed) return; // same config already applied — no reload

                    // Handle locale from host app
                    // Priority: explicit SDK locale > server-injected locale > default 'en'
                    if (p.locale && p.locale !== 'auto') {
                        // Host app explicitly requested a locale
                        this.switchLocale(p.locale);
                    }
                    // else: keep server-injected locale (FLUXFILES_LOCALE) or default 'en'

                    this.loadFiles();
                    this.loadQuota();
                    this.loadModulesUnavailable();
                }

                // Host proactively pushed a new token (e.g. background refresh,
                // or in response to the expired screen's Retry).
                if (msg.type === 'FM_TOKEN_UPDATED' && msg.payload?.token) {
                    // Without a token before, nothing on screen belongs to anyone yet.
                    const was = this.token ? this._sessionScope() : null;
                    this.token = msg.payload.token;
                    this.authRequired = false;
                    this.authState = 'ok';
                    this._refreshAttempts = 0;
                    // Another user or tenant: what is on screen is no longer theirs. A refresh
                    // for the same one changes nothing.
                    const moved = was !== null && this._sessionScope() !== was;
                    if (moved) {
                        // The folder is the previous account's (FM_CONFIG brings its own path).
                        this.currentPath = '';
                        this._updateUrlPath();
                        // And the new token may not grant the disk that is open.
                        const pick = this._resolveDisks(this.currentDisk, this._askedDisks);
                        this.currentDisk = pick.disk;
                        if (this.config) this.config = Object.assign({}, this.config, { disks: pick.disks });
                        this._leaveSession();
                        this._leaveDisk();
                        this.loadModulesUnavailable();
                    }
                    // Load the new view, or recover one that a failed load left broken.
                    if (moved || this.loadError) {
                        this.loadError = null;
                        this.loadFiles();
                        this.loadQuota();
                    }
                }

                // FM_COMMAND acts with the current token (crossMove, aiTag…), so it
                // needs an established parent origin — the FM_CONFIG lock above or a
                // __FM_BOOT__ parentOrigin. A server-injected boot without one never
                // locks, so otherwise any page framing the UI could drive it.
                if (msg.type === 'FM_COMMAND' && this._parentOrigin) {
                    this.handleCommand(msg.payload);
                }
            });

            // Theme: localStorage > config > auto
            this._initTheme();

            // Notify parent we're ready
            // Set document direction
            document.documentElement.dir = this.direction;
            document.documentElement.lang = this.locale;

            // caps: the host messages this UI understands, so an SDK knows whether e.g. updateToken() will be
            // heard before it sends one. (The envelope's own `v` is the message-contract version.)
            this.postMessage('FM_READY', {
                caps: ['config', 'command', 'theme', 'token'],
                locale: this.locale,
                capabilities: ['list', 'upload', 'delete', 'move', 'copy', 'mkdir', 'presign', 'metadata', 'cross-copy', 'cross-move', 'bulk-ops', 'ai-tag', 'i18n']
            });

            // Server-injected boot (self-hosted single-tenant / public demo): a page may
            // set window.__FM_BOOT__ = { token, endpoint?, disk?, disks?, path?, theme?,
            // locale?, maxUploadMb?, maxFiles? } so the UI boots WITHOUT a ?token= URL
            // (no address-bar leak) and WITHOUT waiting for a postMessage parent. The
            // hardened demo (demo.php) injects a heavily-scoped, short-TTL demo token here.
            if (window.__FM_BOOT__ && window.__FM_BOOT__.token) {
                const boot = window.__FM_BOOT__;
                // A server-injected boot can name the host page it is framed by, so
                // FM_SELECT/FM_EVENT reach it without the FM_CONFIG handshake. Only
                // a real origin is accepted — never '*'.
                if (!this._parentOrigin && typeof boot.parentOrigin === 'string'
                    && /^https?:\/\/[^/]+$/.test(boot.parentOrigin)) {
                    this._parentOrigin = boot.parentOrigin;
                }
                this.endpoint = boot.endpoint || window.location.origin;
                this.token = boot.token;
                if (boot.path) this.currentPath = boot.path;
                this._askedDisks = boot.disks ? boot.disks.split(',') : (boot.disk ? [boot.disk] : null);
                const bootPick = this._resolveDisks(boot.disk || '', this._askedDisks);
                this.currentDisk = bootPick.disk;
                this.config = {
                    disks: bootPick.disks,
                    theme: boot.theme || null,
                    multiple: boot.multiple !== false,
                    maxUploadMb: boot.maxUploadMb || null,
                    maxFiles: boot.maxFiles || null
                };
                this._initTheme();
                (async () => {
                    if (boot.locale) {
                        await this.switchLocale(boot.locale);
                    } else if (!this.i18nReady) {
                        try {
                            const res = await fetch(this.joinUrl('/api/fm/lang'));
                            const sl = res.headers.get('Content-Language') || 'en';
                            if (sl !== 'en' || !this.i18nReady) await this.switchLocale(sl);
                        } catch (_) { /* keep default */ }
                    }
                    this.loadFiles();
                    this.loadQuota();
                    this.loadModulesUnavailable();
                })();
                return;
            }

            // Standalone mode: not in iframe, load locale + files directly
            if (window.parent === window) {
                this.endpoint = window.location.origin;

                // SSO bridge, step 4: /api/fm/sso/callback redirects back here with
                // #boot=<one-time token> in the URL FRAGMENT — fragments are never
                // sent to the server or written to access/Referer logs, unlike a
                // query string. Strip it immediately (same defensive move as the
                // ?token= handling below) so a reload/back-nav/copied link can't
                // replay it, then exchange it for the real JWT over a POST body in
                // initLocale() below. The real JWT itself never touches a URL.
                let ssoBootToken = null;
                if (window.location.hash.indexOf('#boot=') === 0) {
                    ssoBootToken = decodeURIComponent(window.location.hash.slice('#boot='.length));
                    try {
                        const u = new URL(window.location.href);
                        u.hash = '';
                        window.history.replaceState({}, '', u.toString());
                    } catch (e) { /* non-fatal */ }
                }

                const params = new URLSearchParams(window.location.search);
                // Dev-only: the server injects window.__FM_DEV__ when FLUXFILES_DEV_TOKEN_URL (or FLUXFILES_DEBUG) is on.
                // Otherwise a `?token=` is ignored (a full JWT in the query string lands in
                // access/proxy logs) but still stripped, so the normal auth screen shows.
                if (params.get('token')) {
                    if (window.__FM_DEV__ === true) this.token = params.get('token');
                    // Security: don't leave a full-privilege JWT in the address bar /
                    // browser history / copy buffer. It's in memory now; strip it from
                    // the URL immediately so a back-nav or copied link can't leak it.
                    try {
                        const u = new URL(window.location.href);
                        u.searchParams.delete('token');
                        window.history.replaceState({}, '', u.toString());
                    } catch (e) { /* non-fatal */ }
                }
                this._askedDisks = params.get('disks') ? params.get('disks').split(',') : null;
                const urlPick = this._resolveDisks(params.get('disk') || '', this._askedDisks);
                this.currentDisk = urlPick.disk;
                const urlPath = params.get('path');
                if (urlPath !== null && urlPath !== '') this.currentPath = urlPath;
                this.config = {
                    disks: urlPick.disks,
                    theme: params.get('theme') || null,
                    multiple: params.get('multiple') === '1' || params.get('multiple') === 'true',
                    maxUploadMb: params.get('maxUploadMb') ? parseInt(params.get('maxUploadMb'), 10) : null,
                    maxFiles: params.get('maxFiles') ? parseInt(params.get('maxFiles'), 10) : null
                };
                this._initTheme();

                // Locale priority: ?locale= > FLUXFILES_LOCALE on server > default 'en'
                const urlLocale = params.get('locale') || params.get('lang');
                const initLocale = async () => {
                    if (urlLocale) {
                        await this.switchLocale(urlLocale);
                    } else if (!this.i18nReady) {
                        // Only when the page was NOT server-injected: an injected page
                        // already carries the resolved locale + messages, so asking
                        // /api/fm/lang for Content-Language would be a wasted
                        // round-trip serialised in front of loadFiles().
                        try {
                            const res = await fetch(this.joinUrl('/api/fm/lang'));
                            const serverLocale = res.headers.get('Content-Language') || 'en';
                            // Load messages when the server resolved a non-default
                            // locale, OR when this page was served without the
                            // __FM_LOCALE__ injection (messages still empty) —
                            // otherwise English would render raw keys forever.
                            if (serverLocale !== 'en' || !this.i18nReady) {
                                await this.switchLocale(serverLocale);
                            }
                        } catch (_) {
                            // keep default 'en'
                        }
                    }
                    if (ssoBootToken && !this.token) {
                        try {
                            const res = await fetch(this.joinUrl('/api/fm/sso/exchange'), {
                                method: 'POST',
                                headers: { 'Content-Type': 'application/json' },
                                body: JSON.stringify({ token: ssoBootToken }),
                            });
                            const json = await res.json();
                            if (json.error || !json.data || !json.data.token) {
                                const msg = json.error_code ? this.t('error.' + json.error_code) : null;
                                throw new Error((msg && msg !== 'error.' + json.error_code) ? msg : (json.error || 'SSO exchange failed'));
                            }
                            // Held in memory only (this.token), never persisted — same
                            // rule as every other token path in this file.
                            this.token = json.data.token;
                        } catch (e) {
                            this.showToast(e.message || (this.t('error.sso_boot_token_invalid') || 'Your sign-in link has expired. Please sign in again.'), 'error', 4000);
                        }
                    }

                    if (this.token) {
                        this.loadFiles();
                        this.loadQuota();
                        this.loadModulesUnavailable();
                        // Standalone-only (the toolbar badge never renders framed, see
                        // licenseBadgeVisible). This feeds the operator's own licence badge
                        // (grace / expiry warnings), so it runs unless pro_hints is EXPLICITLY
                        // false — unlike proGate()'s upsell, which needs pro_hints: true. An
                        // embedded end-customer's browser never fetches the operator's status.
                        if (window.parent === window && this.tokenAllows('pro_hints', true) !== false) {
                            this.loadLicense();
                        }
                    } else {
                        this.authState = 'missing';
                        this.authRequired = true;
                    }
                };
                initLocale();
            }
        },
    };
}
