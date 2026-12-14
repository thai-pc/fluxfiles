// One collator for every name sort. `a.localeCompare(b, undefined, {numeric:true})`
// builds a fresh collator per call, which made a 2,000-row sort ~15x slower.
// Locale `undefined` = the browser default, exactly what localeCompare used.
export const FM_COLLATOR = new Intl.Collator(undefined, { numeric: true });

// Per-instance closure state shared by the component parts. Each fluxFilesApp() call
// gets its own env, so two components on one page never share memo slots.
export function createEnv() {
    return {
        // Memo slots for the sorted list getters (kept out of the reactive state on
        // purpose: writing them from a getter would re-trigger the effects reading it).
        _sortMemo: { files: { src: null, sig: '', out: null }, folders: { src: null, sig: '', out: null } },
        // Output of the filter pass behind filteredFiles / filteredFolders, keyed on every input
        // it reads (see listview.js). Plain slots for the same reason as _sortMemo.
        _filterMemo: { files: { key: null, out: null }, folders: { key: null, out: null } },
        // Keys currently set in the reactive `selectedMap`, so _setSelected() can apply just the
        // difference (a key that did not change must not wake the card that renders it).
        _selKeys: new Set(),
        // Lazy panels (core/modules.js, _openPanel): only the newest opening may show its panel,
        // and the chunks that have one open are closed when the disk is left.
        _moduleSeq: 0,
        _moduleChunks: new Set(),
        // Deferred namespaces fetched whole, and the newest language switch (core/i18n.js).
        _fullNs: new Set(),
        _localeSeq: 0,
        LOCALE: window.__FM_LOCALE__ || { locale: 'en', dir: 'ltr', messages: {} },
    };
}
