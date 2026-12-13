// Core side of the paid-module dialogs whose panels are lazy chunks and which are not registered
// UI modules (core/modules.js): version history, legal hold and retention.
// Part of the fluxFilesApp() component; composed in ../main.js (see lib/compose.js).

export function moduleDialogs() {
    return {
        // ── Version history (paid `versioning` module) ────────────────────────
        // The panel (list, restore) is the lazy chunk assets/src/features/versions.
        showVersions: false,
        _versionsOpening: false,    // a chunk load is in flight: a second click must not open twice

        // The file and the disk are read at click time, not after the chunk loaded.
        async openVersionHistory(item) {
            if (!item || item.type === 'dir' || this._versionsOpening) return;
            const disk = this.currentDisk;
            const session = this._sessionScope();   // the item is this account's
            this._versionsOpening = true;
            let ok;
            try { ok = await this.ensureFeature('versions', ['_openVersionHistory', 'restoreVersion']); } finally { this._versionsOpening = false; }
            if (ok && session === this._sessionScope()) this._openVersionHistory(item, disk);
        },

        // ── Legal hold / retention (paid `legal-hold` module) ─────────────────
        // Panels: assets/src/features/legal-hold and retention. Not registered modules: an
        // `audit` holder can see a hold whatever the gate says, and retention is not a
        // per-file action (its button is in the Activity panel).
        openLegalHold(item) {
            return this._openPanel('legal-hold', () => this.canLegalHoldFile(item), item);
        },

        // Not opened once the Activity panel it was asked from has been closed.
        openRetention() {
            const fromActivity = this.showActivity;
            return this._openPanel('retention', () => this.canRetention && (!fromActivity || this.showActivity));
        },
    };
}
