// Toast, parent postMessage, authed fetch wrapper, token refresh.
// Part of the fluxFilesApp() component; composed in ../main.js (see lib/compose.js).

export function api(env) {
    return {
        // Toast helper
        showToast(message, type = 'success', duration = 2500) {
            if (this._toastTimer) clearTimeout(this._toastTimer);
            this.toastMessage = message;
            this.toastType = type;
            this.toastVisible = true;
            this._toastTimer = setTimeout(() => { this.toastVisible = false; }, duration);
        },

        // PostMessage helper — serialize payload to avoid "Proxy object could not be cloned"
        //
        // targetOrigin is '*' for exactly one message: FM_READY, the handshake that
        // has to reach a parent whose origin we do not know yet (it is what invites
        // the FM_CONFIG reply that locks _parentOrigin). Its payload is deliberately
        // non-sensitive — version, locale, capability names.
        //
        // Every other message can carry file keys, names, presigned URLs and event
        // detail, so it is dropped rather than broadcast when the origin is still
        // unknown. That case is reachable: the server-injected __FM_BOOT__ branch
        // returns without ever setting _parentOrigin, so a page that framed us
        // without handshaking used to receive every FM_SELECT/FM_EVENT. A boot
        // payload can name its host explicitly via __FM_BOOT__.parentOrigin.
        postMessage(type, payload) {
            if (window.parent && window.parent !== window) {
                const target = this._parentOrigin || (type === 'FM_READY' ? '*' : '');
                if (!target) return;
                let safePayload;
                try {
                    safePayload = JSON.parse(JSON.stringify(payload ?? {}));
                } catch (_) {
                    safePayload = {};
                }
                window.parent.postMessage({
                    source: 'fluxfiles',
                    type: type,
                    v: 1,
                    id: 'ff-' + Math.random().toString(36).substr(2, 9),
                    payload: safePayload
                }, target);
            }
        },

        // Join the configured endpoint with a path that may already carry a `?`-
        // prefixed query string. Plain endpoints like `https://files.example.com`
        // concatenate cleanly, but proxy endpoints such as WordPress's
        // `…/index.php?rest_route=/fluxfiles/v1` already contain a `?`, so we
        // promote any subsequent `?` in `path` to `&` to avoid double-`?` URLs
        // that PHP would parse as one giant rest_route value.
        joinUrl(path) {
            const base = this.endpoint || '';
            if (base.indexOf('?') !== -1) {
                const qIdx = path.indexOf('?');
                if (qIdx !== -1) {
                    return base + path.slice(0, qIdx) + '&' + path.slice(qIdx + 1);
                }
            }
            return base + path;
        },

        // Bearer header(s). Through the WordPress proxy a twin header rides along: plain
        // permalinks on Apache/CGI/FastCGI strip `Authorization` before PHP, the plugin
        // reads the twin only when Authorization is absent.
        _authHdr(h = {}) {
            h['Authorization'] = 'Bearer ' + this.token;
            if ((this.endpoint || '').indexOf('/fluxfiles/v1') !== -1) h['X-FluxFiles-Authorization'] = h['Authorization'];
            return h;
        },

        // Authenticated fetch shared by api() and apiRaw(): the bearer header, then on a
        // 401 one token refresh (the shared queue) and a single retry. The retry is only for
        // the account the request was made as, whenever the switch happened.
        async _fetchAuthed(method, path, body, signal = undefined, _isRetry = false) {
            const opts = {
                method: method,
                signal: signal,
                headers: this._authHdr()
            };

            if (body instanceof FormData) {
                opts.body = body;
            } else if (body) {
                opts.headers['Content-Type'] = 'application/json';
                opts.body = JSON.stringify(body);
            }

            const session = this.token ? this._sessionScope() : null;   // no token: no account yet
            const res = await fetch(this.joinUrl(path), opts);

            // 401 — token expired or invalid. Only run the shared
            // refresh/expiry machinery when a token was actually attached:
            // an anonymous pre-login probe (e.g. the license-info fetch on
            // the method-cards screen) legitimately gets a 401 with no
            // session having ever existed, and must not be misread as an
            // existing session expiring (that would wrongly flip authState
            // away from 'missing' into 'refreshing'/'expired').
            if (res.status === 401 && !_isRetry) {
                if (!this.token) {
                    throw new Error('Unauthorized');
                }
                // Switched while the request was out: no refresh and no retry on its behalf. A switch
                // during the refresh is refused by _handleTokenExpired() itself.
                const refreshed = (session === null || this._sessionScope() === session) && await this._handleTokenExpired();
                if (refreshed) {
                    // Retry the original request with new token
                    return this._fetchAuthed(method, path, body, signal, true);
                }
                // Refresh failed — throw so caller's catch handles it
                throw new Error('Session expired');
            }
            return res;
        },

        // The Error for an API error envelope: the localized message for its code when
        // there is one, with code/params/Retry-After for callers that branch on them.
        _apiError(json, res) {
            // Try i18n error code first, fall back to raw message
            var msg = null;
            if (json.error_code) {
                msg = this.t('error.' + json.error_code, json.error_params || {});
                if (msg === 'error.' + json.error_code) {
                    msg = null; // key not found, fall back
                }
                // ModuleRegistry builds the paid-module refusal code at runtime
                // (`$claim . '_forbidden'`), so there is no literal for the i18n
                // guard to find and a per-module key would have to be re-added for
                // every new module. One generic key + {module} covers all of them.
                if (msg === null && /^allow_[a-z0-9_]+_forbidden$/.test(json.error_code)) {
                    var generic = this.t('error.module_forbidden', json.error_params || {});
                    if (generic !== 'error.module_forbidden') {
                        msg = generic;
                    }
                }
            }
            const err = new Error(msg || json.error);
            err.code = json.error_code || null;       // let callers branch on the code
            err.params = json.error_params || null;
            err.retryAfter = parseInt(res.headers.get('Retry-After') || '0', 10);
            return err;
        },

        // A response that is not our JSON envelope (a proxy's HTML 413/502/504 page):
        // a readable message with the HTTP status, never the parser's "Unexpected token".
        _badResponseError(res) {
            const msg = this.t('error.bad_response', { status: res.status });
            const err = new Error(msg === 'error.bad_response' ? ('Unexpected server response (HTTP ' + res.status + ')') : msg);
            err.code = 'bad_response';
            err.status = res.status;
            return err;
        },

        // API helper — with 401 detection, token refresh queue, and retry
        async api(method, path, body, _isRetry = false, signal = undefined) {
            const res = await this._fetchAuthed(method, path, body, signal, _isRetry);

            let json;
            try {
                json = await res.json();
            } catch (_) {
                throw this._badResponseError(res);
            }

            if (json && json.error) {
                throw this._apiError(json, res);
            }

            // Reset refresh attempts on any successful request
            this._refreshAttempts = 0;
            // Any successful write may change usage: refresh the storage meter once the
            // burst settles (bulk actions fire many writes; one /quota call covers them).
            if (method !== 'GET' && path.indexOf('/api/fm/') === 0) this.scheduleQuotaRefresh();
            return json ? json.data : null;
        },

        // Like api() for routes that answer with a body to download (zip, audit
        // export): the same token refresh and error messages, but the Response is
        // returned as is on success.
        async apiRaw(method, path, body) {
            const res = await this._fetchAuthed(method, path, body);
            if (!res.ok) {
                let json = null;
                try { json = await res.json(); } catch (_) { /* not our envelope */ }
                throw json && json.error ? this._apiError(json, res) : this._badResponseError(res);
            }
            this._refreshAttempts = 0;
            return res;
        },

        scheduleQuotaRefresh() {
            if (!this.quotaInfo) return;    // meter never loaded (or unsupported): nothing to update
            clearTimeout(this._quotaRefreshTimer);
            this._quotaRefreshTimer = setTimeout(() => this.loadQuota(), 400);
        },

        /**
         * Handle token expiration:
         * 1. Notify host app via FM_TOKEN_REFRESH
         * 2. Wait for FM_TOKEN_UPDATED with new token (or timeout)
         * 3. If host doesn't respond, show auth expired screen
         *
         * Multiple concurrent 401s coalesce into ONE refresh request.
         * Returns true if token was refreshed, false if not.
         */
        async _handleTokenExpired() {
            // Coalesce FIRST: concurrent 401s (list + quota + variants…) share ONE
            // refresh cycle. They must wait on the in-flight refresh rather than
            // each spending the attempt budget — otherwise a few parallel requests
            // exhaust it instantly and the manual Retry can never refresh.
            if (this._refreshPromise) {
                return this._refreshPromise;
            }

            // Prevent infinite AUTO-refresh loops (counted per cycle, not per request).
            this._refreshAttempts++;
            if (this._refreshAttempts > 2) {
                this._showAuthExpired();
                return false;
            }

            this.authState = 'refreshing';
            const session = this._sessionScope();

            this._refreshPromise = new Promise((resolve) => {
                // Ask host app for a new token
                this.postMessage('FM_TOKEN_REFRESH', {
                    reason: 'expired',
                    disk: this.currentDisk,
                    path: this.currentPath
                });

                // Listen for response (with timeout)
                const timeout = setTimeout(() => {
                    cleanup();
                    this._showAuthExpired();
                    resolve(false);
                }, 10000); // 10s timeout

                const handler = (e) => {
                    // Same identity gate as the main listener: only the real parent
                    // window may deliver FM_TOKEN_UPDATED/FM_TOKEN_FAILED here.
                    if (e.source !== window.parent) return;
                    if (this._parentOrigin && e.origin !== this._parentOrigin) return;
                    const msg = e.data;
                    if (!msg || msg.source !== 'fluxfiles') return;

                    if (msg.type === 'FM_TOKEN_UPDATED' && msg.payload?.token) {
                        cleanup();
                        this.token = msg.payload.token;
                        this.authRequired = false;
                        this.authState = 'ok';
                        this.postMessage('FM_EVENT', { event: 'auth:refreshed' });
                        // A token for another user or tenant: the waiting requests were the
                        // previous one's and are not sent again.
                        resolve(this._sessionScope() === session);
                    }

                    if (msg.type === 'FM_TOKEN_FAILED') {
                        cleanup();
                        this._showAuthExpired();
                        resolve(false);
                    }
                };

                const cleanup = () => {
                    clearTimeout(timeout);
                    window.removeEventListener('message', handler);
                    this._refreshPromise = null;
                };

                window.addEventListener('message', handler);
            });

            return this._refreshPromise;
        },

        _showAuthExpired() {
            this.authState = 'expired';
            this.authRequired = true;
            this._refreshPromise = null;
            this.postMessage('FM_EVENT', { event: 'auth:expired' });
        },
    };
}
