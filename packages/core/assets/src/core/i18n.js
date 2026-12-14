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

        // The page carries a partial pack (_meta.partial): the boot strings. The others are
        // fetched with the chunk that shows them (lib/namespaces.js). A pack without the
        // flag holds everything, which is also what a server without `?ns=` answers.
        async switchLocale(newLocale) {
            const seq = ++env._localeSeq;               // the newest request wins
            if (newLocale === this.locale && Object.keys(this._messages).length > 1) return;
            try {
                let data, want;
                do {
                    // In the new language: the boot strings and everything fetched so far.
                    want = this._messages?._meta?.partial ? [...env._fullNs] : null;
                    data = await this._fetchMessages(newLocale, want && ['boot', ...want]);
                    if (seq !== env._localeSeq) return;
                    // A chunk opened during the request added to it: ask again.
                } while (want && data.messages._meta?.partial && env._fullNs.size > want.length);
                this._messages = data.messages;
                this.locale = data.locale;
                this.direction = data.dir;
                document.documentElement.dir = data.dir;
                document.documentElement.lang = data.locale;
            } catch (err) {
                console.error('FluxFiles: switchLocale failed', err);
            }
        },

        // Resolves once these namespaces are whole in the current language; throws when
        // they cannot be fetched, so a panel is never rendered with raw keys.
        async ensureNamespaces(names) {
            for (;;) {
                const want = names.filter((n) => !env._fullNs.has(n));
                if (!want.length || !this._messages?._meta?.partial) return;
                const locale = this.locale;
                const data = await this._fetchMessages(locale, want);
                if (this.locale !== locale) continue;   // switched meanwhile: ask in the new one
                if (!data.messages._meta?.partial) { this._messages = data.messages; return; }
                for (const n of want) {
                    this._messages[n] = data.messages[n];
                    env._fullNs.add(n);
                }
            }
        },

        // `names` null = the whole locale file.
        async _fetchMessages(locale, names) {
            const res = await fetch(this.joinUrl('/api/fm/lang/' + encodeURIComponent(locale)
                + (names ? '?ns=' + names.join(',') : '')));
            const data = res.ok ? (await res.json()).data : null;
            // Each namespace asked for must be in the answer (`boot` is not one).
            if (!data?.messages || (names || []).some((n) => n !== 'boot' && !data.messages[n])) {
                throw new Error('messages for ' + locale + ' failed to load');
            }
            return data;
        },

        // Trusted parent origin (set on first FM_CONFIG message)
        _parentOrigin: null,
    };
}
