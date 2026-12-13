// Storage quota meter.
// Part of the fluxFilesApp() component; composed in ../main.js (see lib/compose.js).

export function quota() {
    return {
        async loadQuota() {
            const seq = ++this._quotaSeq;   // a slower answer for another disk or account is dropped
            try {
                const data = await this.api('GET',
                    '/api/fm/quota?disk=' + encodeURIComponent(this.currentDisk));
                if (data && seq === this._quotaSeq) {
                    this.quotaInfo = data;
                    // SFTP (and other remote disks with no cheap usage): the server
                    // reports supported:false instead of running a slow recursive
                    // walk. Hide the storage meter rather than show a misleading 0.
                    this.quotaSupported = data.supported !== false;
                    if (!this.quotaSupported) {
                        this.quotaPercent = 0;
                        this.quotaLabel = '';
                        return;
                    }
                    // used_mb is rounded server-side, so anything under 1 MB reads as 0:
                    // prefer the exact used_bytes when the server sends it.
                    const usedBytes = typeof data.used_bytes === 'number'
                        ? data.used_bytes : (data.used_mb || 0) * 1024 * 1024;
                    const usedMb = usedBytes / (1024 * 1024);
                    const maxMb = data.max_mb || 0;
                    if (maxMb > 0) {
                        this.quotaPercent = Math.min(100, Math.round((usedMb / maxMb) * 100));
                        // Exact usage (formatSize) over the limit: "214 KB / 20 MB", never a rounded "0 / 20 MB".
                        this.quotaLabel = this.formatSize(usedBytes) + ' / '
                            + (maxMb >= 1024 ? (maxMb / 1024).toFixed(0) + ' GB' : Math.round(maxMb) + ' MB');
                    } else {
                        this.quotaPercent = 0;
                        this.quotaLabel = this.t('quota.used', { size: this.formatSize(usedBytes) });
                    }
                }
            } catch (_) {
                // Quota not available, that's ok
            }
        }
    };
}
