// Lazy feature chunks: ensureFeature() and the toast when one cannot be fetched.
// Part of the fluxFilesApp() component; composed in ../main.js (see lib/compose.js).
// A feature's open*() stub lives in core and calls ensureFeature() first.

export function features(loader) {
    return {
        // Resolves true once the chunk is loaded and mixed in, false (after a toast) when it
        // could not be fetched. A failure is not cached, so the next attempt retries.
        async ensureFeature(name) {
            try {
                loader.apply(this, name, await loader.load(name));
                return true;
            } catch (e) {
                console.warn('[FluxFiles]', e);
                this.showToast(this.t('error.feature_load_failed'), 'error', 5000);
                return false;
            }
        },
    };
}
