// Chunk "usage": the storage usage dashboard, its licence banner / operator licence panel and
// the duplicate finder (template.html). Loaded the first time the dashboard opens (core/usage.js
// openUsage()). Built by scripts/build-ui.sh into assets/ui/usage.min.js; core keeps showUsage,
// the licence status the toolbar dot reads (licenseInfo, loadLicense, licenseBadgeVisible) and the stub.
// The dashboard is bound to the disk it was opened on (usageDisk): a disk switch while the chunk
// loads, or while it is open, never changes what it fetches, scans or moves to the trash.
import template from './template.html';

window.FluxFilesUI.__define('usage', {
    state: {
        usageDisk: '',
        usageInfo: null,
        usageLoading: false,
        usageError: '',
        _usageRefreshAt: 0,
        _usageSeq: 0,               // only the newest usage read may paint (a slow one for another disk must not)

        // Operator licence panel (GET /license/status)
        licenseStatus: null,
        licenseKeyInput: '',        // never stored: cleared as soon as the request is sent
        licenseActivating: false,
        licenseActivateMsg: '',
        licenseActivateErr: '',

        // Duplicate finder: { groups, total_wasted, scanned_files, truncated }
        dupes: null,
        dupesBusy: false,
        dupesError: '',
        _dupeTrashing: {},      // file key -> a trash request is in flight (a double click sends one)
    },
    methods: {
        // disk / licensePanel were read at click time (the stub), not after the chunk loaded.
        async _openUsage(disk, licensePanel) {
            this.usageDisk = disk;
            this.showUsage = true;
            this.usageInfo = null;      // the previous disk's figures must not show if this read fails
            this.dupes = null;          // per-disk result; recomputed on demand
            this.dupesError = '';
            // License status is standalone-admin-only (see licenseBadgeVisible) —
            // an embedded end-customer must never trigger the license fetch just by
            // opening the usage dashboard, or the badge would leak into their session.
            const tasks = [this.loadUsage()];
            if (window.parent === window) tasks.push(this.loadLicense());
            if (licensePanel) tasks.push(this.loadLicenseStatus());
            await Promise.all(tasks);
        },
        closeUsage() { this.showUsage = false; },

        async loadUsage(refresh) {
            const seq = ++this._usageSeq;
            this.usageLoading = true;
            this.usageError = '';
            try {
                let path = '/api/fm/usage?disk=' + encodeURIComponent(this.usageDisk);
                if (refresh) { path += '&refresh=true'; }
                const data = await this.api('GET', path);
                if (seq === this._usageSeq) this.usageInfo = data;
            } catch (e) {
                if (seq === this._usageSeq) this.usageError = e.message || 'Failed to load usage';
            } finally {
                if (seq === this._usageSeq) this.usageLoading = false;
            }
        },

        // Refresh button: force a recompute, debounced to 60s (the server also
        // rate-limits ?refresh=true to 2/min as a backstop).
        async refreshUsage() {
            const now = Date.now();
            if (now - this._usageRefreshAt < 60000) { return; }
            this._usageRefreshAt = now;
            await this.loadUsage(true);
        },

        // Localised label for a type-group key (image/video/.../other).
        usageTypeLabel(type) {
            const k = this.t('usage.' + type);
            return k === 'usage.' + type ? type : k;
        },

        // Jump from a top-folder row into that folder (of the disk the dashboard shows).
        usageGoFolder(path) {
            this.closeUsage();
            if (this.usageDisk && this.usageDisk !== this.currentDisk) this.switchDisk(this.usageDisk);
            this.navigate(path === '/' ? '' : path.replace(/^\//, ''));
        },

        async loadLicenseStatus() {
            if (!this.canSeeLicensePanel) return;   // defence in depth: the stub already gated the call
            try {
                const data = await this.api('GET', '/api/fm/license/status');
                this.licenseStatus = data && Array.isArray(data.modules) ? data : null;
            } catch (_) {
                this.licenseStatus = null;   // WordPress has no such route; an older proxy neither
            }
        },
        // Paste a licence key (POST /license/activate). The server verifies it offline and stores it;
        // the answer is the edition and warnings, never the key; the panel is read again. Modules are still installed by the CLI.
        async activateLicense() {
            const key = (this.licenseKeyInput || '').trim();
            if (key === '' || this.licenseActivating) return;
            this.licenseActivating = true;
            this.licenseActivateMsg = '';
            this.licenseActivateErr = '';
            this.licenseKeyInput = '';
            try {
                const res = await this.api('POST', '/api/fm/license/activate', { license_key: key });
                this.licenseActivateMsg = this.t('license.panel.activate.done');
                if (res && Array.isArray(res.warnings) && res.warnings.length) this.licenseActivateMsg += ' ' + res.warnings.join(' ');
                await this.loadLicenseStatus();   // a new request: this one's licence was resolved before the key existed
            } catch (e) {
                this.licenseActivateErr = e && e.code === 'license_ui_disabled'
                    ? this.t('license.panel.activate.disabled')
                    : ((e && e.message) || this.t('error.generic'));
            } finally {
                this.licenseActivating = false;
            }
        },
        // A monthly key lapses when nobody renews it: with neither the `license refresh` cron nor the
        // opt-in auto refresh, say so in the last two weeks (and after expiry, while it can still be saved).
        licenseRefreshHint() {
            const s = this.licenseStatus;
            const r = s && s.refresh;
            return !!(r && r.subscription && !r.auto && !r.off && s.days_left != null && s.days_left <= 14);
        },
        tokenHint(m) {
            const claim = this.t('license.panel.hint.token', { claim: m.claim || '' });
            const ed = this.licenseStatus && this.licenseStatus.edition;
            // A paid edition makes the site-wide switch (FLUXFILES_DEFAULT_EDITION) worth showing.
            if (!ed || ed === 'free') return claim;
            return claim + ' · ' + this.t('license.panel.hint.token_edition', { edition: ed });
        },
        licenseHint(m) {
            if (m.next === 'key') {
                // With the key field shown above, point at it; otherwise the CLI step is the only way.
                return this.licenseStatus && this.licenseStatus.ui_activate ? this.t('license.panel.hint.key') : 'fluxfiles activate';
            }
            if (m.next === 'install') return this.t('license.panel.hint.install', { module: m.id });
            if (m.next === 'token') return this.tokenHint(m);
            if (m.next === 'update') return this.t('license.panel.hint.update', { module: m.id });
            if (m.next === 'core') return this.t('license.panel.hint.core');
            return '';
        },

        async findDuplicates() {
            if (this.dupesBusy) return;
            this.dupesBusy = true;
            this.dupesError = '';
            const disk = this.usageDisk;
            try {
                const data = await this.api('GET', '/api/fm/duplicates?disk=' + encodeURIComponent(disk));
                // Reopened on another disk meanwhile: "Move to trash" would send these keys to that disk.
                if (disk === this.usageDisk) this.dupes = data;
            } catch (e) {
                if (disk === this.usageDisk) this.dupesError = e.message || this.t('error.generic');
            } finally {
                this.dupesBusy = false;
            }
        },

        // Soft-delete one copy (restorable from Trash). The last copy of a group is
        // never offered — the button hides once a group is down to one file.
        async trashDuplicate(group, file) {
            if (!group || group.files.length < 2) return;
            if (this._dupeTrashing[file.key]) return;
            this._dupeTrashing[file.key] = true;
            const disk = this.usageDisk;    // the dashboard can be reopened on another disk during the wait
            try {
                if (!await this._metaSettled()) return;
                await this.api('POST', '/api/fm/trash', { disk, path: file.key });
                group.files = group.files.filter(f => f.key !== file.key);
                group.count = group.files.length;
                // The panel may have been reopened (the result dropped) while the request was out.
                if (this.dupes && this.dupes.groups.includes(group)) {
                    this.dupes.total_wasted = Math.max(0, this.dupes.total_wasted - group.size);
                    if (group.files.length < 2) {
                        this.dupes.groups = this.dupes.groups.filter(g => g !== group);
                    }
                }
                this.showToast(this.t('usage.dupes_trashed'), 'success');
                this.postMessage('FM_EVENT', { event: 'trash:done', key: file.key });
                this.loadFiles();
            } catch (e) {
                this.showToast(e.message || this.t('error.generic'), 'error', 4000);
            } finally {
                delete this._dupeTrashing[file.key];
            }
        },
    },
    getters: {
        get usageRefreshReady() { return Date.now() - this._usageRefreshAt >= 60000; },

        // Quota status → meter colour class.
        get usageStatusClass() {
            const s = this.usageInfo && this.usageInfo.quota && this.usageInfo.quota.status;
            return s === 'critical' ? 'is-critical' : (s === 'warning' ? 'is-warning' : 'is-ok');
        },
    },
    template,
});
