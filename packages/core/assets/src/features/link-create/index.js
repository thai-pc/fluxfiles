// Chunk "link-create": the create dialog (template.html) of a share link (paid `share` module) or an
// upload portal / document request (paid `intake` module): one shell, two configurations. Opened by
// openLinkModal() (core/sharing.js). Built by scripts/build-ui.sh into assets/ui/link-create.min.js.
// The dialog is bound to the item and the disk it was opened on (linkTarget, linkDisk). The link is
// returned once and never stored: it lives only in linkResult while the dialog shows it.
import template from './template.html';

window.FluxFilesUI.__define('link-create', {
    state: {
        linkModal: null,            // null | 'share' | 'intake'
        linkDisk: '',               // the disk of linkTarget
        linkStage: 'form',          // 'form' | 'done' | 'error'
        linkBusy: false,
        linkError: '',
        linkErrorCode: '',
        linkResult: null,           // { jti, expires, url, has_password }
        linkCopied: false,
        linkTarget: null,           // the file/folder the modal was opened for
        linkForm: { label: '', ttl: 0, password: '', max_downloads: '', max_files: '', max_mb: '', allowed_ext: '' },
        linkFormError: '',          // retryable, in-form validation message (client or 400/403 from the server)
        linkSentTo: '',             // masked client address when the request mail went out (done screen)
        linkSendFailed: false,      // send_now was asked for but the server reported sent:false
        _linkSeq: 0,                // bumped on close and reopen: a late answer must not show under another file
        _linkScope: '',             // server, user and tenant the modal was opened by
    },
    getters: {
        get notifyDomains() {
            const v = this._tokenPayload().notify_recipient_domains;
            return Array.isArray(v) ? v.map((x) => String(x).trim().toLowerCase()).filter(Boolean) : [];
        },
        get notifyAvailable() { return this.notifyAddrs.length > 0 || this.notifyDomains.length > 0; },
        // TTL choices differ per feature; values are seconds and the module clamps anyway.
        get linkTtlChoices() {
            return this.linkModal === 'intake'
                ? [{ k: '24h', v: 86400 }, { k: '7d', v: 604800 }, { k: '30d', v: 2592000 }, { k: '90d', v: 7776000 }]
                : [{ k: '1h', v: 3600 }, { k: '24h', v: 86400 }, { k: '7d', v: 604800 }, { k: '30d', v: 2592000 }];
        },

        get linkErrorIsInstall() { return this._isInstallError(this.linkErrorCode); },
    },
    methods: {
        _isEmail(v) { return /^[^\s@<>,;]+@[^\s@<>,;]+\.[^\s@<>,;]+$/.test(v) && v.length <= 254; },
        _maskEmail(v) {
            const i = String(v).indexOf('@');
            return i < 1 ? '' : String(v).charAt(0) + '***' + String(v).slice(i);
        },
        _blankLinkForm() {
            return {
                label: '', password: '', max_downloads: '', max_files: '', max_mb: '', allowed_ext: '',
                ttl: 604800,   // 7d — offered by both choice lists, so the <select> always matches
                ...this._notifyFormDefaults(),
            };
        },
        _notifyFormDefaults() {
            return {
                notifyOn: this.notifyAddrs.length > 0,
                notifyTo: this.notifyAddrs.slice(),
                notifyExtra: '',
                reqOpen: false,
                reqItems: [{ label: '', required: true }],
                reqDue: '',
                reqEmail: '',
                reqSendNow: true,
                reqMessage: '',
            };
        },
        addReqItem() {
            if (this.linkForm.reqItems.length < 20) this.linkForm.reqItems.push({ label: '', required: true });
        },
        removeReqItem(i) {
            this.linkForm.reqItems.splice(i, 1);
            if (!this.linkForm.reqItems.length) this.linkForm.reqItems.push({ label: '', required: true });
        },
        // Returns { body } fragments or { error } — the server stays authoritative.
        _buildNotify() {
            const f = this.linkForm;
            const addrs = this.notifyAddrs;
            if (!this.notifyAvailable) return {};
            if (!f.notifyOn) return addrs.length ? { notify: { enabled: false } } : {};
            const extra = String(f.notifyExtra || '').split(/[,\s;]+/).map((x) => x.trim().toLowerCase()).filter(Boolean);
            if (extra.some((x) => !this._isEmail(x))) return { error: this.t('notify.ui.err_address') };
            const to = f.notifyTo.filter((x) => addrs.includes(x)).concat(extra.filter((x) => !addrs.includes(x)));
            if (!to.length) return { error: this.t('notify.ui.err_none') };
            const all = to.length === addrs.length && addrs.every((x) => to.includes(x));
            if (all) return {};      // the server default
            return { notify: addrs.length ? { to } : { enabled: true, to } };
        },
        _buildRequest(ttl) {
            const f = this.linkForm;
            if (!f.reqOpen) return {};
            const R = (k, p) => this.t('intake.request.' + k, p || {});
            const seen = new Set();
            const items = [];
            for (const it of f.reqItems) {
                const label = String(it.label || '').replace(/[\u0000-\u001f\u007f]/g, '').trim();
                if (!label) continue;
                if (label.length > 80) return { error: R('err_label') };
                const k = label.toLowerCase();
                if (seen.has(k)) return { error: R('err_unique') };
                seen.add(k);
                items.push({ label, required: !!it.required });
            }
            if (!items.length) return { error: R('err_items') };
            if (items.length > 20) return { error: R('err_items') };
            const req = { items };
            if (f.reqDue) {
                const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(f.reqDue);
                if (!m) return { error: R('err_due') };
                const due = Math.floor(new Date(+m[1], +m[2] - 1, +m[3], 23, 59, 59).getTime() / 1000);
                const now = Math.floor(Date.now() / 1000);
                if (due <= now + 3600 || (ttl && due > now + ttl)) return { error: R('err_due') };
                req.due_at = due;
            }
            const email = String(f.reqEmail || '').trim().toLowerCase();
            if (email) {
                if (!this._isEmail(email)) return { error: R('err_email') };
                req.requestee = email;
                if (f.reqSendNow) req.send_now = true;
            }
            const msg = String(f.reqMessage || '').trim();
            if (msg.length > 1000) return { error: R('err_message') };
            if (msg) req.message = msg;
            return { request: req };
        },

        closeLinkModal() {
            // The token is shown once and never stored, so closing the reveal without a
            // copy loses the link for good — confirm rather than silently discard it.
            if (this.linkStage === 'done' && !this.linkCopied && this.linkResult && this.linkResult.url) {
                if (!window.confirm(this.t('links.close_confirm'))) return;
            }
            this._dropLinkModal();
        },
        // Close without asking.
        _dropLinkModal() {
            this._linkSeq++;
            this.linkModal = null;
            this.linkResult = null;      // drop the one-shot token/url from memory
            this.linkTarget = null;
            this.linkForm = this._blankLinkForm();   // nothing typed stays behind, the password least of all
            this.linkSentTo = '';
        },

        async submitLink() {
            if (this.linkBusy) return;   // a double click must never mint two live links
            this.linkBusy = true;
            this.linkError = '';
            this.linkErrorCode = '';
            const kind = this.linkModal;
            const num = (v) => {
                const n = parseInt(v, 10);
                return Number.isFinite(n) && n > 0 ? n : undefined;
            };
            // The key goes out exactly as list() returned it (prefix-relative); the
            // modules re-scope it. The UI never builds an absolute path.
            const body = { disk: this.linkDisk, path: this.linkTarget ? this.linkTarget.key : '' };
            if (this.linkForm.label) body.label = this.linkForm.label;
            if (this.linkForm.ttl) body.ttl = this.linkForm.ttl;
            if (this.linkForm.password) body.password = this.linkForm.password;   // POST body only, never a query string
            if (kind === 'share') {
                const md = num(this.linkForm.max_downloads); if (md) body.max_downloads = md;
            } else {
                const mf = num(this.linkForm.max_files); if (mf) body.max_files = mf;
                const mm = num(this.linkForm.max_mb); if (mm) body.max_mb = mm;
                const ext = String(this.linkForm.allowed_ext || '')
                    .split(/[,\s]+/).map((s) => s.trim().toLowerCase()).filter(Boolean);
                if (ext.length) body.allowed_ext = ext;
            }
            this.linkFormError = '';
            const nt = this._buildNotify();
            const rq = kind === 'intake' ? this._buildRequest(parseInt(this.linkForm.ttl, 10) || 0) : {};
            if (nt.error || rq.error) {
                this.linkFormError = nt.error || rq.error;
                this.linkBusy = false;
                return;
            }
            if (nt.notify) body.notify = nt.notify;
            if (rq.request) body.request = rq.request;
            const seq = this._linkSeq;
            try {
                const res = await this.api('POST', kind === 'share' ? '/api/fm/share' : '/api/fm/intake', body);
                // Closed meanwhile: the link exists (it is in the Links list), but its URL must
                // not appear in a modal opened for something else.
                if (seq === this._linkSeq) {
                    this.linkForm.password = '';   // sent; the done screen reads the server's has_password
                    this.linkResult = res || {};
                    this.linkSentTo = (rq.request && rq.request.send_now && res && res.request && res.request.sent)
                        ? this._maskEmail(rq.request.requestee) : '';
                    this.linkSendFailed = !!(rq.request && rq.request.send_now && !this.linkSentTo);
                    this.linkStage = 'done';
                }
                if (seq === this._linkSeq) this.showToast(this.t(kind === 'share' ? 'share.created' : 'intake.created'), 'success');
                else this.showToast(this.t('links.created_closed'), 'success', 8000);
                // Never emit the token or the url — a host that wants the link asks the API.
                this.postMessage('FM_EVENT', {
                    event: kind === 'share' ? 'share:created' : 'intake:created',
                    jti: res && res.jti, expires: res && res.expires, has_password: !!(res && res.has_password),
                });
            } catch (e) {
                if (seq !== this._linkSeq) {
                    this.showToast(e.message || this.t('error.generic'), 'error', 4000);
                    return;
                }
                // A bad recipient / request is the operator's to fix: keep the form open.
                if (['notify_recipient_denied', 'notify_invalid_address', 'intake_request_invalid',
                    'intake_request_no_url'].includes(e.code)) {
                    this.linkFormError = e.message || this.t('error.generic');
                    return;
                }
                // 501/402/403 are terminal, not retryable — render them in the modal body
                // and hide submit, rather than as a transient toast.
                this.linkStage = 'error';
                this.linkError = e.message || this.t('error.generic');
                this.linkErrorCode = e.code || '';
            } finally {
                if (seq === this._linkSeq) this.linkBusy = false;
            }
        },

        async copyLinkUrl() {
            const url = this.linkResult && this.linkResult.url;
            if (!url) return;
            if (await this.copyText(url)) {
                this.linkCopied = true;
                this.showToast(this.t('copy.copied'), 'success');
            }
        },
    },
    // Called by _openPanel() with what was read at click time.
    open(item, disk, kind) {
        this._linkSeq++;
        this._linkScope = this._sessionScope();
        this.linkDisk = disk;
        this.linkModal = kind;
        this.linkTarget = item;
        this.linkStage = 'form';
        this.linkBusy = false;
        this.linkError = '';
        this.linkErrorCode = '';
        this.linkResult = null;
        this.linkCopied = false;
        this.linkForm = this._blankLinkForm();
        this.linkFormError = '';
        this.linkSentTo = '';
        this.linkSendFailed = false;
    },
    // Leaving the disk. A link that was just created stays on screen (closing it would lose it for
    // good), but never into another server's, user's or tenant's session.
    close() {
        if (this.linkModal && (this.linkStage !== 'done' || this._sessionScope() !== this._linkScope)) this._dropLinkModal();
    },
    template,
});
