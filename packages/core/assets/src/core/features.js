// Lazy feature chunks: ensureFeature() and the toast when one cannot be fetched.
// Part of the fluxFilesApp() component; composed in ../main.js (see lib/compose.js).
// A feature's open*() stub lives in core and calls ensureFeature() first.

import { CHUNK_NS } from '../lib/namespaces.js';

export function features(loader) {
    return {
        // Resolves true once the chunk and its translations (lib/namespaces.js) are loaded
        // and mixed in, false (after a toast) when either could not be fetched. A failure is not cached, so the next attempt retries.
        // `need` names the members the caller is about to use: a chunk that lacks one (an old
        // cached chunk next to a newer fm.js, or the reverse) fails the same way a 404 does.
        async ensureFeature(name, need = []) {
            // Read before the load: a desktop context-menu button (x-if) is removed by its own click,
            // and $root is resolved through the calling element.
            const scope = { $root: this.$root };
            try {
                const [def] = await Promise.all([loader.load(name), this.ensureNamespaces(CHUNK_NS[name] || [])]);
                loader.apply(scope, name, def);
                for (const m of need) if (this[m] === undefined) throw new Error('UI chunk ' + name + ' lacks ' + m);
                return true;
            } catch (e) {
                console.warn('[FluxFiles]', e);
                this.showToast(this.t('error.feature_load_failed'), 'error', 5000);
                return false;
            }
        },
    };
}
