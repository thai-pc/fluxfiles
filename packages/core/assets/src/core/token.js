// Token-derived flags: audit, inline media preview limits.
// Part of the fluxFilesApp() component; composed in ../main.js (see lib/compose.js).

export function tokenGetters() {
    return {
        // Activity log (audit) — decode the JWT payload client-side (cosmetic only;
        // the server enforces the 'audit' permission) to know whether to show it.
        get canAudit() {
            const perms = this._tokenPayload().perms;
            return Array.isArray(perms) && perms.includes('audit');
        },

        // Inline video/audio preview is on unless the token disables it.
        get mediaPreviewEnabled() {
            const v = this._tokenPayload().media_preview;
            return v === undefined ? true : !!v;
        },

        // TTL (seconds) used when re-presigning an expiring media URL. Falls back
        // to 2h when the token doesn't set preview_url_ttl.
        get previewUrlTtl() {
            const t = parseInt(this._tokenPayload().preview_url_ttl, 10);
            return (t && t > 0) ? t : 7200;
        },

        // Max file size (MB) eligible for inline media preview; larger files show
        // a download placeholder instead. Falls back to 500MB.
        get maxPreviewMb() {
            const m = parseInt(this._tokenPayload().max_preview_mb, 10);
            return (m && m > 0) ? m : 500;
        },

        // True when a media file is too big to preview inline (size known + over cap).
        mediaTooLarge(file) {
            if (!file || !file.size) return false;
            return file.size > this.maxPreviewMb * 1024 * 1024;
        },
    };
}
