(function(root) {
    'use strict';

    var VERSION = 1;
    var SOURCE = 'fluxfiles';
    // Permissions-Policy granted to the embedded UI iframe (fullscreen + clipboard).
    // Keep identical across SDK/React/Vue/WordPress — scripts/check-iframe-allow.sh guards it.
    var IFRAME_ALLOW = 'clipboard-write; fullscreen';
    var iframe = null;
    var listeners = {};
    var config = {};
    var ready = false;
    var iframeOrigin = '';
    var _tokenRefreshing = false;

    function uuid() {
        return 'ff-' + Math.random().toString(36).substr(2, 9) + Date.now().toString(36);
    }

    function postToIframe(type, payload) {
        // FM_CONFIG carries the token: never post without a known target origin
        // (no '*' fallback). open() always sets it before the iframe loads.
        if (!iframe || !iframe.contentWindow || !iframeOrigin) return;
        iframe.contentWindow.postMessage({
            source: SOURCE,
            type: type,
            v: VERSION,
            id: uuid(),
            payload: payload || {}
        }, iframeOrigin);
    }

    function handleMessage(e) {
        if (!iframe || !iframe.contentWindow || e.source !== iframe.contentWindow) return;
        if (iframeOrigin && e.origin !== iframeOrigin) return;
        var msg = e.data;
        if (!msg || msg.source !== SOURCE) return;

        switch (msg.type) {
            case 'FM_READY':
                ready = true;
                postToIframe('FM_CONFIG', {
                    disk: config.disk || 'local',
                    disks: config.disks || [config.disk || 'local'],  // same default as React/Vue
                    token: config.token || '',
                    path: config.path || '',
                    mode: config.mode || 'picker',
                    multiple: !!config.multiple,
                    allowedTypes: config.allowedTypes || null,
                    // Canonical upload-size limit is megabytes. `maxSize` (bytes)
                    // is the deprecated alias — used only when maxUploadMb is absent.
                    maxUploadMb: (typeof config.maxUploadMb === 'number')
                        ? config.maxUploadMb
                        : (typeof config.maxSize === 'number' ? Math.round(config.maxSize / (1024 * 1024)) : null),
                    maxFiles: (typeof config.maxFiles === 'number') ? config.maxFiles : null,
                    endpoint: config.endpoint || '',
                    locale: config.locale || null,
                    theme: config.theme || null
                });
                emit('FM_READY', msg.payload);
                break;

            case 'FM_SELECT':
                if (typeof config.onSelect === 'function') {
                    config.onSelect(msg.payload);
                }
                emit('FM_SELECT', msg.payload);
                // Only the modal overlay closes on select; an embedded (container)
                // manager stays on the page and keeps listening (issue #309).
                if (!config.container) FluxFiles.close();
                break;

            case 'FM_TOKEN_REFRESH':
                // Iframe is requesting a new token (401 received)
                if (_tokenRefreshing) break; // prevent concurrent refreshes
                _tokenRefreshing = true;
                emit('FM_TOKEN_REFRESH', msg.payload);

                if (typeof config.onTokenRefresh === 'function') {
                    // onTokenRefresh must return a Promise<string> (new JWT) or Promise<null> (failed)
                    Promise.resolve()
                        .then(function() { return config.onTokenRefresh(msg.payload); })
                        .then(function(newToken) {
                            _tokenRefreshing = false;
                            if (newToken) {
                                config.token = newToken;
                                postToIframe('FM_TOKEN_UPDATED', { token: newToken });
                            } else {
                                postToIframe('FM_TOKEN_FAILED', { reason: 'refresh_returned_null' });
                            }
                        })
                        .catch(function(err) {
                            _tokenRefreshing = false;
                            console.error('FluxFiles: onTokenRefresh failed', err);
                            postToIframe('FM_TOKEN_FAILED', { reason: err.message || 'refresh_error' });
                        });
                } else {
                    // No handler — notify iframe that refresh is not supported
                    _tokenRefreshing = false;
                    postToIframe('FM_TOKEN_FAILED', { reason: 'no_handler' });
                }
                break;

            case 'FM_EVENT':
                emit('FM_EVENT', msg.payload);
                break;

            case 'FM_THEME':
                // Runtime theme sync: the embedded UI toggled/resolved its theme.
                // Recolor the SDK-owned modal chrome to match (it can't read the
                // cross-origin iframe's class), then notify subscribers.
                applyChromeTheme(!!(msg.payload && msg.payload.theme === 'dark'));
                emit('FM_THEME', msg.payload);
                break;

            case 'FM_CLOSE':
                if (typeof config.onClose === 'function') {
                    config.onClose();
                }
                emit('FM_CLOSE', msg.payload);
                break;
        }
    }

    function emit(type, data) {
        var cbs = listeners[type] || [];
        for (var i = 0; i < cbs.length; i++) {
            try { cbs[i](data); } catch(ex) { console.error('FluxFiles listener error:', ex); }
        }
    }

    // Recolor the SDK-owned modal chrome (window + header) at runtime to match the
    // embedded UI's resolved theme. No-op when embedded in a host `container` (no chrome)
    // or when closed. Colors mirror the boot values above.
    function applyChromeTheme(dark) {
        var modal = document.getElementById('fluxfiles-modal');
        if (!modal) return;
        var bg = dark ? '#2b2b2e' : '#f5f5f7';
        var border = dark ? 'rgba(255,255,255,0.08)' : 'rgba(0,0,0,0.06)';
        modal.style.background = bg;
        var header = modal.firstElementChild; // header is appended before the body
        if (header) {
            header.style.background = bg;
            header.style.borderBottom = '1px solid ' + border;
        }
    }

    var FluxFiles = {
        open: function(options) {
            config = options || {};
            var endpoint = (config.endpoint || '').replace(/\/+$/, '');
            var container = config.container
                ? document.querySelector(config.container)
                : document.body;

            // Derive origin from endpoint for postMessage validation
            try {
                var u = new URL(endpoint + '/public/index.html');
                iframeOrigin = u.origin;
            } catch (_) {
                iframeOrigin = window.location.origin;
            }

            // Clean up existing
            this.close();

            // Create iframe
            iframe = document.createElement('iframe');
            iframe.id = 'fluxfiles-iframe';
            iframe.src = endpoint + '/public/index.html';
            iframe.style.cssText = 'width:100%;height:100%;border:none;';
            // `fullscreen` lets the embedded app's "fullscreen" button work; the
            // legacy attribute covers older browsers.
            iframe.setAttribute('allow', IFRAME_ALLOW);
            iframe.setAttribute('allowfullscreen', 'true');

            if (!config.container) {
                // Theme the modal chrome to match the embedded UI's theme, so dark
                // mode darkens the window/header too (not just the iframe content).
                // When the theme is auto/unset, mirror the embedded UI's anti-flash
                // boot: prefer the last persisted theme (same localStorage key), then
                // the OS preference — so the header doesn't flash light before a dark
                // theme settles. Persist an explicit theme for the next open.
                var THEME_KEY = 'fluxfiles_theme';
                var storedTheme = null;
                try { storedTheme = window.localStorage && localStorage.getItem(THEME_KEY); } catch (e) {}
                try {
                    if (config.theme === 'dark' || config.theme === 'light') localStorage.setItem(THEME_KEY, config.theme);
                } catch (e) {}
                var chromeDark = config.theme === 'dark' ||
                    (config.theme !== 'light' && (
                        storedTheme === 'dark' ||
                        (storedTheme !== 'light' && window.matchMedia &&
                            window.matchMedia('(prefers-color-scheme: dark)').matches)
                    ));
                var chromeBg = chromeDark ? '#2b2b2e' : '#f5f5f7';
                var chromeBorder = chromeDark ? 'rgba(255,255,255,0.08)' : 'rgba(0,0,0,0.06)';

                // Modal overlay — UI scaled down 5% (icons, text, spacing)
                var overlay = document.createElement('div');
                overlay.id = 'fluxfiles-overlay';
                overlay.style.cssText = 'position:fixed;top:0;left:0;right:0;bottom:0;background:rgba(0,0,0,0.5);z-index:99999;display:flex;align-items:center;justify-content:center;';

                var modal = document.createElement('div');
                modal.id = 'fluxfiles-modal';
                modal.style.cssText = 'width:90vw;height:85vh;max-width:1200px;background:' + chromeBg + ';border-radius:10px;overflow:hidden;box-shadow:0 25px 50px rgba(0,0,0,0.22);display:flex;flex-direction:column;';

                // Header — macOS-style red close button (left) with × icon
                var header = document.createElement('div');
                header.style.cssText = 'flex-shrink:0;display:flex;align-items:center;justify-content:flex-start;padding:10px 12px;border-bottom:1px solid ' + chromeBorder + ';background:' + chromeBg + ';';
                var closeBtn = document.createElement('button');
                closeBtn.type = 'button';
                closeBtn.setAttribute('aria-label', 'Close');
                // macOS traffic-light: a red dot that reveals a faint \u00D7 on hover.
                closeBtn.style.cssText = 'width:13px;height:13px;padding:0;border:none;border-radius:50%;background:#ff5f57;box-shadow:inset 0 0 0 0.5px rgba(0,0,0,0.14);color:rgba(0,0,0,0);cursor:pointer;display:flex;align-items:center;justify-content:center;font-size:11px;line-height:1;font-weight:700;transition:filter .15s,color .15s;flex-shrink:0;';
                closeBtn.textContent = '\u00D7';
                var closeReveal = function() { closeBtn.style.color = 'rgba(0,0,0,0.55)'; closeBtn.style.filter = 'brightness(0.93)'; };
                var closeHide = function() { closeBtn.style.color = 'rgba(0,0,0,0)'; closeBtn.style.filter = 'none'; };
                closeBtn.addEventListener('mouseenter', closeReveal);
                closeBtn.addEventListener('mouseleave', closeHide);
                closeBtn.addEventListener('focus', closeReveal);
                closeBtn.addEventListener('blur', closeHide);
                closeBtn.addEventListener('click', function() { FluxFiles.close(); });
                header.appendChild(closeBtn);
                modal.appendChild(header);

                var body = document.createElement('div');
                body.style.cssText = 'flex:1;min-height:0;display:flex;flex-direction:column;';
                body.appendChild(iframe);
                modal.appendChild(body);
                overlay.appendChild(modal);
                document.body.appendChild(overlay);

                overlay.addEventListener('click', function(e) {
                    if (e.target === overlay) FluxFiles.close();
                });
            } else {
                container.appendChild(iframe);
            }

            window.addEventListener('message', handleMessage);
        },

        close: function() {
            ready = false;
            window.removeEventListener('message', handleMessage);

            var overlay = document.getElementById('fluxfiles-overlay');
            if (overlay) overlay.remove();

            var existing = document.getElementById('fluxfiles-iframe');
            if (existing) existing.remove();

            iframe = null;
        },

        command: function(action, data) {
            postToIframe('FM_COMMAND', Object.assign({ action: action }, data || {}));
        },

        navigate: function(path) { this.command('navigate', { path: path }); },
        setDisk: function(disk) { this.command('setDisk', { disk: disk }); },
        refresh: function() { this.command('refresh'); },
        search: function(q) { this.command('search', { q: q }); },
        crossCopy: function(dstDisk, dstPath) { this.command('crossCopy', { dst_disk: dstDisk, dst_path: dstPath || '' }); },
        crossMove: function(dstDisk, dstPath) { this.command('crossMove', { dst_disk: dstDisk, dst_path: dstPath || '' }); },
        aiTag: function() { this.command('aiTag'); },
        setLocale: function(locale) { this.command('setLocale', { locale: locale }); },
        // Crops the currently open detail file. savePath omitted/'' = overwrite in place,
        // otherwise saves as a new file (must keep the same extension).
        crop: function(x, y, width, height, savePath) {
            this.command('crop', { x: x, y: y, width: width, height: height, save_path: savePath || '' });
        },

        // Build an on-demand WebP URL for a selected image file, from its
        // `img_base` (present on image entries when the webp feature is enabled).
        // e.g. FluxFiles.imgUrl(file, { width: 800, quality: 80 }). Returns '' when
        // the file has no img_base (non-image, or the feature is disabled).
        imgUrl: function(file, opts) {
            if (!file || !file.img_base) return '';
            opts = opts || {};
            var q = [];
            if (opts.width) q.push('width=' + encodeURIComponent(opts.width));
            if (opts.quality) q.push('quality=' + encodeURIComponent(opts.quality));
            if (opts.format) q.push('format=' + encodeURIComponent(opts.format));
            return file.img_base + (q.length ? '&' + q.join('&') : '');
        },

        updateToken: function(newToken) {
            config.token = newToken;
            if (ready && iframe) {
                postToIframe('FM_TOKEN_UPDATED', { token: newToken });
            }
        },

        on: function(type, cb) {
            if (!listeners[type]) listeners[type] = [];
            listeners[type].push(cb);
            return function() { FluxFiles.off(type, cb); };
        },

        off: function(type, cb) {
            if (!listeners[type]) return;
            listeners[type] = listeners[type].filter(function(fn) { return fn !== cb; });
        }
    };

    // UMD export
    if (typeof module !== 'undefined' && module.exports) {
        module.exports = FluxFiles;
    } else if (typeof define === 'function' && define.amd) {
        define(function() { return FluxFiles; });
    } else {
        root.FluxFiles = FluxFiles;
    }
})(typeof globalThis !== 'undefined' ? globalThis : typeof window !== 'undefined' ? window : this);
