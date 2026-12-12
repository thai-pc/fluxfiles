// Host (parent window) commands, theme and close.
// Part of the fluxFilesApp() component; composed in ../main.js (see lib/compose.js).

export function hostCommands() {
    return {
        // Commands from parent
        handleCommand(payload) {
            switch (payload.action) {
                case 'navigate':
                    this.navigate(payload.path || '');
                    break;
                case 'setDisk':
                    this.switchDisk(payload.disk || 'local');
                    break;
                case 'refresh':
                    this.loadFiles();
                    break;
                case 'search':
                    this.searchQuery = payload.q || '';
                    this._scheduleSearch();
                    break;
                case 'crossCopy':
                    this.crossDiskTarget = payload.dst_disk || '';
                    this.crossDiskPath = payload.dst_path || this.currentPath;
                    this.crossDiskMode = 'copy';
                    if (this.selected.length > 0 && this.crossDiskTarget) {
                        this.executeCrossDisk();
                    }
                    break;
                case 'crossMove':
                    this.crossDiskTarget = payload.dst_disk || '';
                    this.crossDiskPath = payload.dst_path || this.currentPath;
                    this.crossDiskMode = 'move';
                    if (this.selected.length > 0 && this.crossDiskTarget) {
                        this.executeCrossDisk();
                    }
                    break;
                case 'setLocale':
                    if (payload.locale) {
                        this.switchLocale(payload.locale);
                    }
                    break;
                case 'aiTag':
                    if (this.detailFile) {
                        this.aiTag();
                    }
                    break;
                case 'crop':
                    this.remoteCrop(payload);
                    break;
                case 'close':
                    this.closeManager();
                    break;
            }
        },

        // Theme
        applyTheme(theme) {
            this.theme = theme || 'auto';
            this._updateThemeClass();
            if (typeof localStorage !== 'undefined') {
                localStorage.setItem('fluxfiles_theme', this.theme);
            }
        },

        toggleTheme() {
            const root = document.documentElement;
            const isDark = root.classList.contains('dark');
            this.applyTheme(isDark ? 'light' : 'dark');
        },

        // ── Fullscreen the whole app (like a video's fullscreen button) ──────
        isFullscreen: false,
        _fsElement() { return document.fullscreenElement || document.webkitFullscreenElement || null; },
        toggleFullscreen() {
            if (!this._fsElement()) {
                const el = document.documentElement;
                const req = el.requestFullscreen || el.webkitRequestFullscreen;
                if (!req) { this.showToast(this.t('toolbar.fullscreen_blocked') || 'Fullscreen is not available here', 'error'); return; }
                const p = req.call(el);
                // In an embedded iframe this rejects unless the host allows fullscreen.
                if (p && p.catch) p.catch(() => this.showToast(this.t('toolbar.fullscreen_blocked') || 'Fullscreen is not available here', 'error'));
            } else {
                const exit = document.exitFullscreen || document.webkitExitFullscreen;
                if (exit) exit.call(document);
            }
        },
        syncFullscreen() { this.isFullscreen = !!this._fsElement(); },

        _updateThemeClass() {
            const root = document.documentElement;
            let isDark = false;
            if (this.theme === 'dark') {
                isDark = true;
            } else if (this.theme === 'light') {
                isDark = false;
            } else {
                // auto — system preference
                isDark = window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches;
            }
            this.isDark = isDark;
            if (isDark) {
                root.classList.add('dark');
            } else {
                root.classList.remove('dark');
            }
            // Tell the host the RESOLVED theme (dark/light, never 'auto') so a modal
            // wrapper's chrome — which lives in the host origin and can't read this
            // cross-origin iframe's class — can match it at RUNTIME, not just at boot.
            // Fires on toggle, host config change, and system change while in 'auto'.
            // postMessage() is a no-op outside an iframe, so this is safe standalone.
            this.postMessage('FM_THEME', { theme: isDark ? 'dark' : 'light' });
        },

        _initTheme() {
            const stored = typeof localStorage !== 'undefined' ? localStorage.getItem('fluxfiles_theme') : null;
            // An explicit 'dark'/'light' from the host (URL ?theme= or FM_CONFIG) is a
            // deliberate override and wins so the embed matches the host app. A null or
            // 'auto' config means "no opinion" — fall back to the user's saved choice,
            // then to system preference. (Override is not persisted to localStorage;
            // only toggleTheme/user action writes it, so the host can stop forcing later.)
            const configTheme = this.config.theme;
            const override = (configTheme === 'dark' || configTheme === 'light') ? configTheme : null;
            this.theme = override || stored || 'auto';
            this._updateThemeClass();

            // Listen to system preference when theme is 'auto'
            if (this._themeMediaQuery) {
                this._themeMediaQuery.removeEventListener('change', this._themeMediaHandler);
                this._themeMediaQuery = null;
            }
            if (this.theme === 'auto' && window.matchMedia) {
                const mq = window.matchMedia('(prefers-color-scheme: dark)');
                this._themeMediaHandler = () => { this._updateThemeClass(); };
                mq.addEventListener('change', this._themeMediaHandler);
                this._themeMediaQuery = mq;
            }
        },

        // Close
        closeManager() {
            this.postMessage('FM_CLOSE', {});
        },
    };
}
