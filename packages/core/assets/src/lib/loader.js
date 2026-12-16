// Lazy UI chunks (assets/ui/<name>.min.js). A chunk is a classic-script IIFE that calls
// FluxFilesUI.__define('<name>', { state, methods, getters, template }); this loader
// fetches it once, then mixes it into the component and renders its template into
// the host element <div data-ff-host="<name>"> that index.html reserves for it.
//
// Same loading model as the CodeMirror vendor files (a plain <script> + a Promise): no
// ES modules at runtime, so nothing depends on how the URL is routed, no eval, no inline
// script. Recipe for a new chunk: .claude/architecture.md ("Lazy UI chunks").

// URL of assets/ui/<name>[.min].js, derived from the URL fm.js itself was served from.
//  * Pretty URLs: <dir>/fm.min.js?ver=x  ->  <dir>/ui/<name>.min.js?v=<chunk hash>.
//  * WordPress query form: ?rest_route=/fluxfiles/v1/assets/fm.min.js&ver=x, where a
//    relative URL would resolve against the page, so the route itself is rewritten:
//    ?rest_route=/fluxfiles/v1/assets/ui/<name>.min.js&ver=<chunk hash>.
// The readable chunk is loaded when fm.js (not fm.min.js) is the running script, i.e.
// under FLUXFILES_DEBUG. The ?v= is the md5 prefix of the minified file, which the
// servers already accept for immutable caching (a debug load just gets the short cache).
export function chunkUrl(name, scriptSrc, ver) {
    const u = new URL(scriptSrc || '../assets/fm.min.js', document.baseURI);
    const route = u.searchParams.get('rest_route');
    const here = route !== null ? route : u.pathname;
    const file = 'ui/' + name + (/\/fm\.js$/.test(here) ? '.js' : '.min.js');
    const dir = here.replace(/[^/]*$/, '');
    u.hash = '';
    if (route !== null) {
        u.searchParams.set('rest_route', dir + file);
        u.searchParams.delete('v');
        u.searchParams.set('ver', ver);
    } else {
        u.search = '';
        u.pathname = dir + file;
        u.searchParams.set('v', ver);
    }
    return u.href;
}

// Base URL of assets/ (no trailing slash), from the URL fm.js was served from, so that
// `<base>/<file>` is the file's URL.
//  * Pretty URLs: <dir>/fm.min.js?ver=x  ->  <dir>.
//  * WordPress query form (plain permalinks, or a server without rewrites):
//    <site>/?rest_route=/fluxfiles/v1/assets/fm.min.js&ver=x  ->
//    <site>/?rest_route=/fluxfiles/v1/assets. Dropping the query, as the pretty form does,
//    would point at the site root. Such a base has no room for a ?v=: see withVer().
export function assetsBaseOf(scriptSrc) {
    const u = new URL(scriptSrc, document.baseURI);
    const route = u.searchParams.get('rest_route');
    if (route !== null) {
        return u.origin + u.pathname + '?rest_route=' + route.replace(/\/[^/]*$/, '');
    }
    return new URL('.', u.origin + u.pathname).href.replace(/\/$/, '');
}

// `url` with a cache-busting version: `?v=` on a plain URL, `&v=` when it already has a query.
export const withVer = (url, v) => url + (url.indexOf('?') === -1 ? '?' : '&') + 'v=' + v;

// One loader per fm.js instance. `ver` is FM_CHUNK_VER: it is also the allow-list, so
// only a chunk the build stamped can be requested or defined (a hash is a string, which
// keeps inherited names such as "constructor" out).
export const known = (ver, name) => typeof ver[name] === 'string';

export function createLoader({ scriptSrc, assetsBase, ver, vendorVer }) {
    const defs = Object.create(null);     // name -> definition handed to __define
    const pending = Object.create(null);  // name -> in-flight load (de-dup)
    const applied = new WeakMap();        // root element -> Set of chunk names mixed in

    const ui = window.FluxFilesUI || (window.FluxFilesUI = {});
    Object.defineProperty(ui, '__define', {
        value(name, def) {
            // First definition wins; unknown names are ignored (not in the build's list).
            if (known(ver, name) && !defs[name] && def && typeof def === 'object') defs[name] = def;
        },
    });
    // Base URL of assets/, for chunk getters that link to a sibling asset.
    Object.defineProperty(ui, 'assetsBase', { get: () => assetsBase });
    Object.defineProperty(ui, 'withVer', { value: withVer });
    // Content hashes of the vendored trees (?v= of their files), for a chunk that loads one (editor: CodeMirror).
    Object.defineProperty(ui, 'vendorVer', { get: () => vendorVer });

    function load(name) {
        if (!known(ver, name)) return Promise.reject(new Error('unknown UI chunk ' + name));
        if (defs[name]) return Promise.resolve(defs[name]);
        if (pending[name]) return pending[name];
        const p = new Promise((resolve, reject) => {
            const s = document.createElement('script');
            s.src = chunkUrl(name, scriptSrc, ver[name]);
            s.async = true;
            s.onload = () => {
                s.remove();
                if (defs[name]) resolve(defs[name]);
                else reject(new Error('UI chunk ' + name + ' defined nothing'));
            };
            s.onerror = () => { s.remove(); reject(new Error('UI chunk ' + name + ' failed to load')); };
            document.head.appendChild(s);
        }).finally(() => { delete pending[name]; });   // a failure is not cached: the next call retries
        pending[name] = p;
        return p;
    }

    // Mix a loaded chunk into the component `vm` (the Alpine scope of a method), once.
    //  1. state goes through the reactive proxy, so the new keys are reactive;
    //  2. methods and getters are defined on the raw object, so a getter runs with the
    //     proxy as `this` and is tracked like every core getter;
    //  3. the template is rendered into the host element with Alpine's own initTree.
    function apply(vm, name, def) {
        // `vm` can be a nested x-data scope (the mobile "More" menu opens Usage and the Doctor):
        // the component is the outermost x-data, and its host elements live under that one.
        let root = vm.$root;
        for (let up = root.parentElement && root.parentElement.closest('[x-data]'); up; up = root.parentElement && root.parentElement.closest('[x-data]')) root = up;
        let done = applied.get(root);
        if (!done) applied.set(root, (done = new Set()));
        if (done.has(name)) return;
        const A = window.Alpine;
        // The root's own (reactive) data object, not the scope proxy $data() returns.
        const data = A.closestDataStack(root)[0];
        const raw = A.raw(data);
        for (const k of Object.keys(def.state || {})) {
            if (!(k in raw)) data[k] = def.state[k];
        }
        Object.defineProperties(raw, Object.getOwnPropertyDescriptors(def.methods || {}));
        Object.defineProperties(raw, Object.getOwnPropertyDescriptors(def.getters || {}));
        if (def.template) {
            const host = root.querySelector('[data-ff-host="' + name + '"]');
            if (!host) throw new Error('no host for UI chunk ' + name);
            A.mutateDom(() => { host.innerHTML = def.template; });
            A.initTree(host);
        }
        done.add(name);
    }

    return { load, apply };
}
