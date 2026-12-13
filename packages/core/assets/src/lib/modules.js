// Public UI module registration: window.FluxFilesUI.register(def). The contract (what is
// accepted, what is stable) is docs/reference/INTEGRATION-CONTRACT.md, "UI modules".
//
// A definition is data only: ids, a translation key, a claim, file extensions and the NAME
// of a chunk this build ships (FM_CHUNK_VER, the loader's allow-list). No URL, markup or
// callback is read from it, so registering can neither load a script from anywhere else nor
// put HTML on the page. The chunk brings the panel (loader.js); core/modules.js opens it.
import { known } from './loader.js';

const NAME = /^[a-z][a-z0-9-]*$/;
const PERMS = ['read', 'write', 'delete'];
const is = (re, v) => typeof v === 'string' && re.test(v);

// `chunkVers` is FM_CHUNK_VER, `reserved` the action ids of the built-in tables.
export function createModules(chunkVers, reserved) {
    const modules = new Set();
    const actions = [];          // accepted, in registration order; frozen copies

    // All of a definition is accepted or none of it. Never throws: a bad one must not stop the boot.
    function register(def) {
        const taken = new Set(actions.map((a) => a.id));
        const ok = def && is(NAME, def.id) && !modules.has(def.id) && is(NAME, def.module)
            && is(/^allow_[a-z0-9_]+$/, def.claim)
            && typeof def.chunk === 'string' && known(chunkVers, def.chunk)      // never a URL
            && Array.isArray(def.actions) && def.actions.length > 0
            && def.actions.every((a) => {
                const ext = a && a.extensions;
                const fine = a && is(NAME, a.id) && !reserved.has(a.id) && !taken.has(a.id)
                    && typeof a.label === 'string' && a.label !== '' && PERMS.includes(a.perm)
                    && (ext === undefined || (Array.isArray(ext) && ext.length > 0 && ext.every((e) => is(/^[a-z0-9]+$/, e))));
                if (fine) taken.add(a.id);
                return fine;
            });
        if (!ok) { console.warn('[FluxFiles] register(): refused', def); return false; }
        modules.add(def.id);
        for (const a of def.actions) {
            actions.push(Object.freeze({
                id: a.id, label: a.label, icon: String(a.icon || ''), perm: a.perm,
                extensions: a.extensions && Object.freeze(a.extensions.slice()),
                module: def.module, claim: def.claim, chunk: def.chunk,
            }));
        }
        return true;
    }

    const ui = window.FluxFilesUI || (window.FluxFilesUI = {});
    Object.defineProperty(ui, 'register', { value: register, enumerable: true });

    return {
        list: () => actions,
        get: (id) => actions.find((a) => a.id === id),
    };
}
