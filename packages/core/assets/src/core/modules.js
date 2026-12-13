// Registered UI modules (FluxFilesUI.register, lib/modules.js): FluxFiles' own definitions, the
// gate their menu entries read and the opener that loads the chunk on first use.
// Part of the fluxFilesApp() component; composed in ../main.js (see lib/compose.js).

// The dialogs on screen (all of them carry aria-modal, built-in and chunk ones alike).
const openDialogs = () => [...document.querySelectorAll('[aria-modal="true"]')].filter((el) => el.getClientRects().length > 0);

// The module UIs FluxFiles ships, registered through the public API at boot.
export function registerBuiltinModules() {
    // Paid `ocr` module: extract text from an image. tesseract reads raster images only.
    window.FluxFilesUI.register({
        id: 'ocr',
        module: 'ocr',
        claim: 'allow_ocr',
        chunk: 'mod-ocr',
        actions: [{ id: 'ocr', label: 'ocr.title', icon: 'ocr', perm: 'write',
            extensions: ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'tif', 'tiff'] }],
    });
}

export function moduleUi(env, loader, modules) {
    return {
        // Is a registered action offered on this file? Of proGate's three states only 'on' offers
        // it: 'hidden' and 'locked' never load the chunk, and a locked module adds no teaser of its
        // own (one Pro affordance per app, see proGate).
        moduleCan(action, item) {
            return this.proGate(action.claim, action.module) === 'on' && this._hasPerm(action.perm)
                && !!item && item.type !== 'dir'
                && (!action.extensions || action.extensions.includes(this._fileExt(item)));
        },

        // The file and the disk are read at click time, not after the chunk loaded, and the panel
        // is bound to them. A later click or a disk switch in the meantime cancels this one, and so
        // does a dialog opened meanwhile or a token that no longer offers the action.
        async openModule(id, item) {
            const action = modules.get(id);
            if (!action || !this.moduleCan(action, item)) return;
            const disk = this.currentDisk;
            const seq = ++env._moduleSeq;
            const before = new Set(openDialogs());
            if (!await this.ensureFeature(action.chunk)) return;
            const chunk = await loader.load(action.chunk);      // already loaded: its definition
            if (seq !== env._moduleSeq || typeof chunk.open !== 'function') return;
            if (!this.moduleCan(action, item) || openDialogs().some((el) => !before.has(el))) return;
            env._moduleChunks.add(chunk);
            chunk.open.call(this, item, disk, id);
        },

        // Leaving the disk: cancel a pending open and close the panels that were opened.
        _closeModules() {
            env._moduleSeq++;
            for (const chunk of env._moduleChunks) if (chunk.close) chunk.close.call(this);
        },
    };
}
