// Per-instance closure state shared by the component parts. Each fluxFilesApp() call
// gets its own env, so two components on one page never share memo slots.
export function createEnv() {
    return {
        // Memo slots for the sorted list getters (kept out of the reactive state on
        // purpose: writing them from a getter would re-trigger the effects reading it).
        _sortMemo: { files: { src: null, sig: '', out: null }, folders: { src: null, sig: '', out: null } },
        // Set of selected keys behind isSelected(), rebuilt when `selected` changes
        // identity or length (every mutation site replaces it or push/splices it).
        _selMemo: { arr: null, len: -1, keys: null },
        LOCALE: window.__FM_LOCALE__ || { locale: 'en', dir: 'ltr', messages: {} },
    };
}
