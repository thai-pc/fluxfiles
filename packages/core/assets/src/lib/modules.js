// UI module registration: window.FluxFilesUI.register(def). Experimental: the definition may
// change while the remaining module UIs move onto it. What is accepted is described in
// docs/reference/INTEGRATION-CONTRACT.md, "UI modules".
//
// A definition is data only: ids, a translation key, a claim, file extensions and the NAME
// of a chunk this build ships (FM_CHUNK_VER, the loader's allow-list). No URL, markup or
// callback is read from it, so registering can neither load a script from anywhere else nor
// put HTML on the page. The chunk brings the panel (loader.js); core/modules.js opens it.
import { known } from './loader.js';

const NAME = /^[a-z][a-z0-9-]*$/;
const PERMS = ['read', 'write', 'delete'];
const DEF_KEYS = ['id', 'module', 'claim', 'chunk', 'actions'];
const ACTION_KEYS = ['id', 'label', 'icon', 'perm', 'extensions', 'target', 'needsOtherDisk'];
const is = (re, v) => typeof v === 'string' && re.test(v);
// An unknown field is refused, not ignored: a `types: ['dir']` this version does not know would
// otherwise offer the action on files.
const only = (o, keys) => !!o && typeof o === 'object' && Object.keys(o).every((k) => keys.includes(k));

// `chunkVers` is FM_CHUNK_VER, `reserved` the action ids of the built-in tables.
export function createModules(chunkVers, reserved) {
    const modules = new Set();
    const actions = [];          // accepted, in registration order; frozen copies

    // The checked copy of a definition, or null. Each field is read once, so what was checked is
    // what gets stored. Array.from() turns holes into entries, which every() would skip.
    function accept(def) {
        if (!only(def, DEF_KEYS)) return null;
        const { id, module, claim, chunk, actions: list } = def;
        if (!is(NAME, id) || modules.has(id) || !is(NAME, module) || !is(/^allow_[a-z0-9_]+$/, claim)
            || typeof chunk !== 'string' || !known(chunkVers, chunk)             // never a URL
            || !Array.isArray(list) || list.length === 0) return null;

        const taken = new Set(actions.map((a) => a.id));
        const copies = [];
        for (const a of Array.from(list)) {
            if (!only(a, ACTION_KEYS)) return null;
            const { id: actionId, label, icon = '', perm, extensions, target = 'file', needsOtherDisk = false } = a;
            const perms = Array.isArray(perm) ? Array.from(perm) : [perm];
            const exts = Array.isArray(extensions) ? Array.from(extensions) : extensions;
            if (!is(NAME, actionId) || reserved.has(actionId) || taken.has(actionId)
                || typeof label !== 'string' || label === '' || typeof icon !== 'string'
                || perms.length === 0 || !perms.every((p) => PERMS.includes(p))
                || (target !== 'file' && target !== 'dir') || typeof needsOtherDisk !== 'boolean'
                || (target === 'dir' && exts !== undefined)
                || (exts !== undefined && !(Array.isArray(exts) && exts.length > 0 && exts.every((e) => is(/^[a-z0-9]+$/, e))))) return null;
            taken.add(actionId);
            copies.push(Object.freeze({
                id: actionId, label, icon, perms: Object.freeze(perms), extensions: exts && Object.freeze(exts),
                target, needsOtherDisk, module, claim, chunk,
            }));
        }
        return { id, actions: copies };
    }

    // A label is painted before the chunk loads. When the page carries a partial pack
    // (I18n::LAZY_NAMESPACES) a key that is not in it shows raw until then.
    function warnDeferredLabels(list) {
        const messages = window.__FM_LOCALE__?.messages;
        if (!messages?._meta?.partial) return;
        for (const { id, label } of list) {
            if (typeof label.split('.').reduce((o, k) => o?.[k], messages) !== 'string') {
                console.warn('[FluxFiles] register(): the page does not carry the label "' + label + '" of action "' + id + '"');
            }
        }
    }

    // All of a definition is accepted or none of it. Never throws: a bad one must not stop the boot.
    function register(def) {
        let accepted = null;
        try { accepted = accept(def); } catch (_) { /* a throwing getter or proxy: refused */ }
        if (!accepted) { console.warn('[FluxFiles] register(): refused', def); return false; }
        warnDeferredLabels(accepted.actions);
        modules.add(accepted.id);
        actions.push(...accepted.actions);
        return true;
    }

    const ui = window.FluxFilesUI || (window.FluxFilesUI = {});
    Object.defineProperty(ui, 'register', { value: register, enumerable: true });

    return {
        list: () => actions,
        get: (id) => actions.find((a) => a.id === id),
    };
}
