// Chunk "links": the Links panel (template.html): the share links (paid `share` module) and upload
// portals (paid `intake` module) of a disk, with revoke, the e-mail bell and the test e-mail.
// Loaded the first time it opens (core/sharing.js openLinks()). Built by scripts/build-ui.sh into
// assets/ui/links.min.js; core keeps the toolbar and menu entries (linksToolbarState), the locked
// "Pro" teaser and the openLinks() stub.
// The panel is bound to the disk it was opened on (linksDisk): the list, a revoke and a mute go there.
import template from './template.html';

window.FluxFilesUI.__define('links', {
    state: {
        showLinks: false,
        linksDisk: '',
        linksTab: 'share',
        linksLoading: false,
        linksError: '',
        linksErrorCode: '',     // kept apart from the create dialog's own error state
        shareList: [],
        intakeList: [],
        notifyTestBusy: false,
        _linksSeq: 0,           // only the newest list read may paint (not one for another tab, or a closed panel)
    },
    getters: {
        get linksErrorIsInstall() { return this._isInstallError(this.linksErrorCode); },
        get canNotifyTest() { return this.notifyAddrs.length > 0; },
    },
    methods: {
        closeLinks() {
            this._linksSeq++;
            this.linksLoading = false;
            this.showLinks = false;
        },

        async setLinksTab(tab) {
            this.linksTab = tab;
            await this.loadLinks();
        },

        async loadLinks() {
            const seq = ++this._linksSeq;
            this.linksLoading = true;
            this.linksError = '';
            this.linksErrorCode = '';
            const isShare = this.linksTab === 'share';
            if (isShare ? this.shareGate !== 'on' : this.intakeGate !== 'on') {
                this.linksLoading = false;
                return;
            }
            const path = (isShare ? '/api/fm/share/list?disk=' : '/api/fm/intake/list?disk=')
                + encodeURIComponent(this.linksDisk);
            try {
                const data = await this.api('GET', path);
                if (seq !== this._linksSeq) return;
                const rows = Array.isArray(data) ? data : [];
                if (isShare) { this.shareList = rows; } else { this.intakeList = rows; }
            } catch (e) {
                if (seq !== this._linksSeq) return;
                this.linksError = e.message || this.t('links.load_error');
                this.linksErrorCode = e.code || '';
                if (isShare) { this.shareList = []; } else { this.intakeList = []; }
            } finally {
                if (seq === this._linksSeq) this.linksLoading = false;
            }
        },

        async revokeLink(jti) {
            const isShare = this.linksTab === 'share';
            const disk = this.linksDisk;
            if (!window.confirm(this.t(isShare ? 'share.revoke_confirm' : 'intake.revoke_confirm'))) return;
            try {
                await this.api('POST', isShare ? '/api/fm/share/revoke' : '/api/fm/intake/revoke', { disk, jti });
                this.showToast(this.t('links.revoked'), 'success');
                if (this.showLinks) await this.loadLinks();
            } catch (e) {
                this.showToast(e.message || this.t('error.generic'), 'error', 4000);
            }
        },

        // Bell tooltip: owner recipients, the client of a document request, or both.
        notifyTip(row) {
            if (row.notify_muted) return this.t('notify.ui.muted_tip');
            const n = row.notify_recipients ?? 0;
            if (!row.notify_client) return this.t('notify.ui.on_tip', { n });
            return n > 0 ? this.t('notify.ui.both_tip', { n }) : this.t('notify.ui.client_tip');
        },
        // Bell badge: stop / resume e-mails about one record. The server writes the flag
        // outside the sealed block; the row is updated from its answer.
        async toggleNotifyMute(row) {
            if (!row || row._muteBusy) return;
            const want = !row.notify_muted;
            const module = this.linksTab;
            const disk = this.linksDisk;
            // Muting a request portal also stops the client's reminders: say so first.
            if (want && row.notify_client && !window.confirm(this.t('notify.ui.mute_client_confirm'))) return;
            row._muteBusy = true;
            try {
                const res = await this.api('POST', '/api/fm/notify/mute', { module, disk, jti: row.jti, muted: want });
                row.notify_muted = res && typeof res.muted === 'boolean' ? res.muted : want;
                this.showToast(this.t(row.notify_muted ? (row.notify_client ? 'notify.ui.muted_client' : 'notify.ui.muted') : 'notify.ui.unmuted'), 'success');
            } catch (e) {
                this.showToast(e.message || this.t('error.generic'), 'error', 4000);
            } finally {
                row._muteBusy = false;
            }
        },

        async sendNotifyTest() {
            if (this.notifyTestBusy) return;
            this.notifyTestBusy = true;
            try {
                const res = await this.api('POST', '/api/fm/notify/test', {}) || {};
                if (res.sent) {
                    this.showToast(this.t('notify.ui.test_sent', { transport: res.transport || '' }), 'success', 4000);
                } else {
                    this.showToast(this.t('notify.ui.test_failed', { transport: res.transport || '', error: res.error || '' }), 'error', 6000);
                }
            } catch (e) {
                this.showToast(e.message || this.t('error.generic'), 'error', 5000);
            } finally {
                this.notifyTestBusy = false;
            }
        },

        // Intake request column: "2/3 documents" + due date + overdue / complete badges.
        requestProgress(r) {
            const q = r && r.request;
            if (!q) return '';
            const total = q.items_required > 0 ? q.items_required : q.items_total;
            const done = q.items_required > 0 ? q.items_done_required : 0;
            return this.t('intake.request.progress', { done, total });
        },

        // An entry past its expiry still lists (revoking it is harmless and clears it).
        isLinkExpired(row) {
            return !!(row && row.expires && (row.expires * 1000) < Date.now());
        },
    },
    // Called by _openPanel() with what was read at click time.
    open(item, disk) {
        this.linksDisk = disk;
        this.showLinks = true;
        // With exactly one feature enabled the tab bar is hidden, so open on it.
        this.linksTab = this.shareGate === 'on' ? 'share' : 'intake';
        this.loadLinks();
    },
    // Leaving the disk, server, user or tenant: the panel and its rows belong to what is left.
    close() {
        this.closeLinks();
        this.shareList = [];
        this.intakeList = [];
        this.linksError = '';
        this.linksErrorCode = '';
    },
    template,
});
