// Registered UI modules (FluxFilesUI.register, lib/modules.js): FluxFiles' own definitions, the
// gate their menu entries read, and the opener that loads a panel's chunk on first use (also used
// by the panels that are not registered: legal hold and retention, core/moddialogs.js).
// Part of the fluxFilesApp() component; composed in ../main.js (see lib/compose.js).

// Alpine shows an x-show + x-transition element one frame after its flag is set (a timeout in a
// hidden page), so a dialog asked for just now is not on screen yet. Wait the same way it does.
const painted = () => new Promise((done) => (document.visibilityState === 'visible'
    ? requestAnimationFrame(() => done()) : setTimeout(done)));

// The dialogs on screen (all of them carry aria-modal, built-in and chunk ones alike).
const openDialogs = () => [...document.querySelectorAll('[aria-modal="true"]')].filter((el) => el.getClientRects().length > 0);

// The module UIs FluxFiles ships, registered through the public API at boot.
export function registerBuiltinModules() {
    const images = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp'];
    // Raster only, as ImageOptimizer::isImage() server-side (/api/fm/ai-vision answers 415 for svg).
    window.FluxFilesUI.register({ id: 'ai-vision', module: 'ai', claim: 'allow_ai_vision', chunk: 'mod-ai-vision',
        actions: [{ id: 'ai-vision', label: 'aivision.title', icon: 'aivision', perm: 'write', extensions: images }] });
    // tesseract reads raster images only.
    window.FluxFilesUI.register({ id: 'ocr', module: 'ocr', claim: 'allow_ocr', chunk: 'mod-ocr',
        actions: [{ id: 'ocr', label: 'ocr.title', icon: 'ocr', perm: 'write', extensions: [...images, 'tif', 'tiff'] }] });
    window.FluxFilesUI.register({ id: 'virus', module: 'virus', claim: 'allow_virus_scan', chunk: 'mod-virus',
        actions: [{ id: 'virus-scan', label: 'virus.scan_now', icon: 'virus', perm: 'read' }] });
    // A folder is synced to another disk: reads here, writes there.
    window.FluxFilesUI.register({ id: 'backup', module: 'backup', claim: 'allow_backup', chunk: 'mod-backup',
        actions: [{ id: 'backup', label: 'backup.title', icon: 'backup', perm: ['read', 'write'],
            target: 'dir', needsOtherDisk: true }] });
}

export function moduleUi(env, loader, modules) {
    return {
        // Is a registered action offered on this item? Of proGate's three states only 'on' offers
        // it: 'hidden' and 'locked' never load the chunk, and a locked module adds no teaser of its
        // own (one Pro affordance per app, see proGate).
        moduleCan(action, item) {
            return this.proGate(action.claim, action.module) === 'on' && action.perms.every((p) => this._hasPerm(p))
                && !!item && (item.type === 'dir') === (action.target === 'dir')
                && (!action.extensions || action.extensions.includes(this._fileExt(item)))
                && (!action.needsOtherDisk || this._otherDisks(this.currentDisk).length > 0);
        },

        // The token's OWN disks (the server re-checks) other than `disk`. Falls back to the
        // configured list when the token is opaque.
        _otherDisks(disk) {
            const own = this._tokenPayload().disks;
            const list = Array.isArray(own) && own.length ? own : ((this.config && this.config.disks) || []);
            return list.filter((d) => d !== disk);
        },

        // Open the panel of a chunk. The disk is read at click time, not after the chunk loaded, and
        // handed to chunk.open(), which binds the panel to it. A later click or a disk switch in the
        // meantime cancels this one, and so does a dialog opened meanwhile or `allowed` no longer
        // holding (the token changed).
        async _openPanel(name, allowed, item, actionId) {
            if (!allowed()) return;
            const disk = this.currentDisk;
            const seq = ++env._moduleSeq;
            const before = new Set(openDialogs());
            if (!await this.ensureFeature(name)) return;
            const chunk = await loader.load(name);              // already loaded: its definition
            await painted();                                    // another dialog must be visible to count
            if (seq !== env._moduleSeq || typeof chunk.open !== 'function') return;
            // The panel's own dialog is not "another" one: closed and asked for again within a frame,
            // it can be painted only now.
            const other = (el) => !before.has(el) && !el.closest(`[data-ff-host="${name}"]`);
            if (!allowed() || openDialogs().some(other)) return;
            env._moduleChunks.add(chunk);
            chunk.open.call(this, item, disk, actionId);
        },

        // A registered action's panel.
        async openModule(id, item) {
            const action = modules.get(id);
            if (action) await this._openPanel(action.chunk, () => this.moduleCan(action, item), item, id);
        },

        // Leaving the disk: cancel a pending open and close the panels that were opened.
        _closeModules() {
            env._moduleSeq++;
            for (const chunk of env._moduleChunks) if (chunk.close) chunk.close.call(this);
        },
    };
}
