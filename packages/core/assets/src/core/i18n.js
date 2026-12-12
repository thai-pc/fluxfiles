// Translation helpers.
// Part of the fluxFilesApp() component; composed in ../main.js (see lib/compose.js).

export function i18n(env) {
    return {
        // i18n helpers
        t(key, vars) {
            const parts = key.split('.');
            let val = this._messages;
            for (const p of parts) {
                val = val?.[p];
                if (val === undefined) return key;
            }
            if (typeof val !== 'string') return key;
            if (!vars) return val;
            return val.replace(/\{(\w+)\}/g, (_, k) => vars[k] !== undefined ? vars[k] : '{' + k + '}');
        },

        tp(singularKey, pluralKey, n, vars) {
            const key = n === 1 ? singularKey : pluralKey;
            return this.t(key, { ...vars, count: n });
        },

        // True once translation messages are available, so the UI can stay
        // behind a boot spinner until then instead of painting raw i18n keys
        // (happens when index.html is served without the server-side
        // __FM_LOCALE__ injection). Server-injected pages are ready on frame 1.
        get i18nReady() {
            return this._i18nForceReady || Object.keys(this._messages || {}).length > 0;
        },

        async switchLocale(newLocale) {
            if (newLocale === this.locale && Object.keys(this._messages).length > 1) return;
            try {
                const res = await fetch(this.joinUrl('/api/fm/lang/' + encodeURIComponent(newLocale)));
                if (!res.ok) return;
                const json = await res.json();
                const data = json.data;
                if (data && data.messages) {
                    this._messages = data.messages;
                    this.locale = data.locale;
                    this.direction = data.dir;
                    document.documentElement.dir = data.dir;
                    document.documentElement.lang = data.locale;
                }
            } catch (err) {
                console.error('FluxFiles: switchLocale failed', err);
            }
        },

        // Trusted parent origin (set on first FM_CONFIG message)
        _parentOrigin: null,
    };
}
