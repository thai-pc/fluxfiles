// Lazy feature chunks: ensureFeature() and the toast when one cannot be fetched.
// Part of the fluxFilesApp() component; composed in ../main.js (see lib/compose.js).
// A feature's open*() stub lives in core and calls ensureFeature() first.

export function features(loader) {
    return {
        // Resolves true once the chunk is loaded and mixed in, false (after a toast) when it
        // could not be fetched. A failure is not cached, so the next attempt retries.
        // `need` names the members the caller is about to use: a chunk that lacks one (an old
        // cached chunk next to a newer fm.js, or the reverse) fails the same way a 404 does.
        async ensureFeature(name, need = []) {
            // Read before the load: the element that called (a context-menu, sheet or detail-panel
            // button) can be gone by the time the chunk arrives, and $root is resolved through it.
            const scope = { $root: this.$root };
            try {
                loader.apply(scope, name, await loader.load(name));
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
