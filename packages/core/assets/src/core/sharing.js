// Paid-module UI gates, Share links and Upload portals (create modal, notices, links panel).
// Part of the fluxFilesApp() component; composed in ../main.js (see lib/compose.js).

export function sharing() {
    return {
        // ══ Share links & Upload portals (paid modules: share / intake) ══════
        //
        // Paid-module UI gate — three states, discriminated by LICENSE, not only by claim.
        //
        //   'on'     claim on               → the full panel (the server still enforces).
        //   'hidden' claim off, but this server IS licensed for the module → render nothing.
        //            The operator has deliberately withheld the feature from this tenant;
        //            advertising it inside their product would sell against them.
        //   'locked' claim off AND the server is unlicensed AND we are NOT framed
        //            (top-level /public/, i.e. the Docker evaluation) AND the token opts in with pro_hints
        //            → a small "Pro" affordance with a docs link.
        //
        // This is NOT the optimize/terminal precedent (claim-gated, invisible when off) and
        // that is on purpose: those are capability toggles whose absence is meant to be
        // invisible; Share/Intake IS the SKU, and an unlicensed server has no paying
        // operator to embarrass. The departure is bounded to the unlicensed, unframed case.
        // Do not "simplify" this to tokenAllows() alone. See fluxfiles-private-docs: design/OPERATOR-SHARE-INTAKE-UI.md §5.1.
        proGate(claim, moduleId) {
            // Order matters: it short-circuits so the common paths cost ZERO extra requests.
            // Claim on: show it, unless the server said it cannot serve this module (then a
            // click would only surface a licence/install error to the end user).
            if (this.tokenAllows(claim, false)) return this.modulesUnavailable.includes(moduleId) ? 'hidden' : 'on';
            if (window.parent !== window) return 'hidden';          // every embedded/adapter path exits here
            if (this.tokenAllows('pro_hints', false) !== true) return 'hidden';  // opt-in (default off since core 1.8.2)
            if (this.licenseInfo === null) {
                // Not known yet: kick the (memoized) fetch and stay hidden for this tick.
                // Alpine re-renders when it resolves, so this settles without a watcher.
                this.loadLicense();
                return 'hidden';
            }
            if (this.licenseInfo.unknown) return 'hidden';           // the licence call failed: advertise nothing
            const mods = Array.isArray(this.licenseInfo.modules) ? this.licenseInfo.modules : [];
            return mods.includes(moduleId) ? 'hidden' : 'locked';
        },
        get shareGate() { return this.proGate('allow_share', 'share'); },
        get intakeGate() { return this.proGate('allow_intake', 'intake'); },
        get versionGate() { return this.proGate('allow_versioning', 'versioning'); },
        // AI Vision (paid module: ai) — no toolbar entry of its own, surfaced
        // per-file (detail panel / context menu / action sheet) like Versioning.
        get aiVisionGate() { return this.proGate('allow_ai_vision', 'ai'); },
        // OCR / Virus / Backup (paid modules) — per-file / per-folder surfacing,
        // same three-state gate as AI Vision.
        get ocrGate() { return this.proGate('allow_ocr', 'ocr'); },
        get virusGate() { return this.proGate('allow_virus_scan', 'virus'); },
        get backupGate() { return this.proGate('allow_backup', 'backup'); },
        // Audit export (paid module: audit-export) — surfaced only inside the
        // Activity Log panel, which is itself gated by canAudit (the `audit` perm).
        // Unlike Share/Intake this has no toolbar entry point of its own, so
        // 'locked' just renders the same Pro-teaser inline instead of a separate button.
        get auditExportGate() { return this.proGate('allow_audit_export', 'audit-export'); },
        // Legal hold (paid module: legal-hold) — enforcement (blocking delete/
        // trash/rename/move on a held path) is free/core and runs regardless of
        // this gate; this only guards the PLACE/RELEASE UI. Visibility of the
        // affordance itself is further limited to the `audit` perm below
        // (canLegalHoldFile), same posture as Audit Export. See
        // fluxfiles-private-docs: design/RETENTION-LEGAL-HOLD-DESIGN.md §8.
        get legalHoldGate() { return this.proGate('allow_legal_hold', 'legal-hold'); },
        // GET /api/fm/audit/export streams a raw NDJSON/CSV file, not the JSON
        // envelope — fetch + blob + a synthetic <a download>, same pattern as
        // downloadZip() (an <a href> navigation can't send the Bearer header, and
        // the JWT must never appear in the URL as a query param either).
        async downloadAuditExport(format) {
            if (this.auditExportBusy) return;
            this.auditExportBusy = true;
            try {
                const q = new URLSearchParams({ format });
                const f = this.activityFilter;
                if (f.action) q.set('action', f.action);
                if (f.path) q.set('path', f.path);
                if (f.from) { const t = Date.parse(f.from); if (!isNaN(t)) q.set('from', String(Math.floor(t / 1000))); }
                if (f.to) { const t = Date.parse(f.to); if (!isNaN(t)) q.set('to', String(Math.floor(t / 1000))); }
                const res = await this.apiRaw('GET', '/api/fm/audit/export?' + q.toString());
                const blob = await res.blob();
                const url = URL.createObjectURL(blob);
                const a = document.createElement('a');
                a.href = url;
                a.download = 'audit-export.' + (format === 'csv' ? 'csv' : 'ndjson');
                document.body.appendChild(a);
                a.click();
                a.remove();
                setTimeout(() => URL.revokeObjectURL(url), 2000);
            } catch (e) {
                this.showToast(e.message || (this.t('audit.export_failed') || 'Audit export failed'), 'error');
            } finally {
                this.auditExportBusy = false;
            }
        },
        // The toolbar entry point exists if EITHER feature is usable or advertisable.
        // Versioning has no toolbar 'on' behavior of its own (it's opened per-file from
        // the detail panel / context menu), but its 'locked' teaser rides the same pill
        // rather than adding a second affordance — see fluxfiles-private-docs: design/OPERATOR-SHARE-INTAKE-UI.md
        // "one affordance per app, not one per file".
        get linksToolbarState() {
            if (this.shareGate === 'on' || this.intakeGate === 'on') return 'on';
            if (this.shareGate === 'locked' || this.intakeGate === 'locked' || this.versionGate === 'locked') return 'locked';
            return 'hidden';
        },
        // Capability preconditions, ANDed with the gate (not part of it):
        // Share needs `read` and a FILE; Intake needs `write` and a FOLDER.
        _hasPerm(p) {
            const perms = this._tokenPayload().perms;
            return Array.isArray(perms) && perms.includes(p);
        },
        get canShareFile() {
            return this.shareGate === 'on' && this._hasPerm('read')
                && !!this.detailFile && this.detailFile.type !== 'dir';
        },
        get canPortalFolder() {
            return this.intakeGate === 'on' && this._hasPerm('write')
                && !!this.detailFile && this.detailFile.type === 'dir';
        },
        get canVersionFile() {
            return this.versionGate === 'on'
                && !!this.detailFile && this.detailFile.type !== 'dir';
        },
        // Legal hold: `audit` perm only (an admin/compliance action, not a
        // general file operation) — files AND folders both, unlike AI Vision.
        // Not gated by legalHoldGate itself: an admin can always SEE an
        // existing hold's detail (free/core visibility, §2); only placing/
        // releasing needs the paid gate, checked separately inside the modal.
        canLegalHoldFile(file) {
            return this._hasPerm('audit') && !!file;
        },
        // Non-sensitive tooltip for everyone; admins (audit perm) get the full
        // reason/placed-by/placed-at detail already present on the item from
        // the free/unconditional /list enrichment (on_hold/hold_id/hold_reason/
        // hold_placed_by/hold_placed_at — fluxfiles-private-docs: design/RETENTION-LEGAL-HOLD-DESIGN.md §4.2).
        holdTooltip(file) {
            if (!file || !file.on_hold) return '';
            if (this._hasPerm('audit') && file.hold_placed_at) {
                return this.t('legal_hold.badge_tooltip_admin', {
                    date: this.formatDate(file.hold_placed_at),
                    name: file.hold_placed_by || '',
                });
            }
            return this.t('legal_hold.badge_tooltip_user');
        },
        // Delete/move-to-trash is blocked server-side on any held item regardless
        // of this — this only disables the button up front so a plain collaborator
        // gets the "why can't I" signal at the point of the attempted action
        // instead of after a failed request (design §8). Bulk selection disables
        // the whole action if ANY selected item is held, rather than silently
        // dropping the held ones and deleting the rest.
        get selectionHasHold() {
            return this.selected.some(f => f && f.on_hold);
        },

        showLocked: false,          // the "Pro" teaser modal (issues no API calls)
        openLocked() { this.showLocked = true; },
        closeLocked() { this.showLocked = false; },

        // ── Create modal (one shell, two configurations) ─────────────────────
        linkModal: null,            // null | 'share' | 'intake'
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

        // ── E-mail notices + document requests (create modal) ───────────────
        // Recipients the operator vouched for in the token (`notify_to`, array or comma string).
        get notifyAddrs() {
            const v = this._tokenPayload().notify_to;
            const a = Array.isArray(v) ? v : String(v || '').split(',');
            return a.map((x) => String(x).trim().toLowerCase()).filter(Boolean);
        },
        get notifyDomains() {
            const v = this._tokenPayload().notify_recipient_domains;
            return Array.isArray(v) ? v.map((x) => String(x).trim().toLowerCase()).filter(Boolean) : [];
        },
        get notifyAvailable() { return this.notifyAddrs.length > 0 || this.notifyDomains.length > 0; },
        _isEmail(v) { return /^[^\s@<>,;]+@[^\s@<>,;]+\.[^\s@<>,;]+$/.test(v) && v.length <= 254; },
        _maskEmail(v) {
            const i = String(v).indexOf('@');
            return i < 1 ? '' : String(v).charAt(0) + '***' + String(v).slice(i);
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

        // TTL choices differ per feature; values are seconds and the module clamps anyway.
        get linkTtlChoices() {
            return this.linkModal === 'intake'
                ? [{ k: '24h', v: 86400 }, { k: '7d', v: 604800 }, { k: '30d', v: 2592000 }, { k: '90d', v: 7776000 }]
                : [{ k: '1h', v: 3600 }, { k: '24h', v: 86400 }, { k: '7d', v: 604800 }, { k: '30d', v: 2592000 }];
        },

        openLinkModal(kind) {
            const f = this.detailFile;
            if (!f) return;
            this.linkModal = kind;
            this.linkTarget = f;
            this.linkStage = 'form';
            this.linkBusy = false;
            this.linkError = '';
            this.linkErrorCode = '';
            this.linkResult = null;
            this.linkCopied = false;
            this.linkForm = {
                label: '', password: '', max_downloads: '', max_files: '', max_mb: '', allowed_ext: '',
                ttl: 604800,   // 7d — offered by both choice lists, so the <select> always matches
                ...this._notifyFormDefaults(),
            };
            this.linkFormError = '';
            this.linkSentTo = '';
            this.linkSendFailed = false;
        },

        closeLinkModal() {
            // The token is shown once and never stored, so closing the reveal without a
            // copy loses the link for good — confirm rather than silently discard it.
            if (this.linkStage === 'done' && !this.linkCopied && this.linkResult && this.linkResult.url) {
                if (!window.confirm(this.t('links.close_confirm'))) return;
            }
            this.linkModal = null;
            this.linkResult = null;      // drop the one-shot token/url from memory
            this.linkTarget = null;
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
            const body = { disk: this.currentDisk, path: this.linkTarget ? this.linkTarget.key : '' };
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
            try {
                const res = await this.api('POST', kind === 'share' ? '/api/fm/share' : '/api/fm/intake', body);
                this.linkResult = res || {};
                this.linkSentTo = (rq.request && rq.request.send_now && res && res.request && res.request.sent)
                    ? this._maskEmail(rq.request.requestee) : '';
                this.linkSendFailed = !!(rq.request && rq.request.send_now && !this.linkSentTo);
                this.linkStage = 'done';
                this.showToast(this.t(kind === 'share' ? 'share.created' : 'intake.created'), 'success');
                // Never emit the token or the url — a host that wants the link asks the API.
                this.postMessage('FM_EVENT', {
                    event: kind === 'share' ? 'share:created' : 'intake:created',
                    jti: res && res.jti, expires: res && res.expires, has_password: !!(res && res.has_password),
                });
            } catch (e) {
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
                this.linkBusy = false;
            }
        },

        // "Your install/licence is wrong" — earns the docs link. Deliberately does NOT
        // fall back to the locked affordance: the claim IS on, so the operator's install
        // is broken and saying so is the useful message.
        _isInstallError(code) {
            return ['module_not_installed', 'license_required', 'license_expired', 'module_not_in_plan'].includes(code);
        },
        get linkErrorIsInstall() { return this._isInstallError(this.linkErrorCode); },
        get linksErrorIsInstall() { return this._isInstallError(this.linksErrorCode); },

        async copyLinkUrl() {
            const url = this.linkResult && this.linkResult.url;
            if (!url) return;
            if (await this.copyText(url)) {
                this.linkCopied = true;
                this.showToast(this.t('copy.copied'), 'success');
            }
        },

        // ── Links panel (list + revoke) ──────────────────────────────────────
        showLinks: false,
        linksTab: 'share',
        linksLoading: false,
        linksError: '',
        linksErrorCode: '',     // kept apart from the create modal's own error state
        shareList: [],
        intakeList: [],

        async openLinks() {
            this.showLinks = true;
            // With exactly one feature enabled the tab bar is hidden, so open on it.
            this.linksTab = this.shareGate === 'on' ? 'share' : 'intake';
            await this.loadLinks();
        },
        closeLinks() { this.showLinks = false; },

        async setLinksTab(tab) {
            this.linksTab = tab;
            await this.loadLinks();
        },

        async loadLinks() {
            this.linksLoading = true;
            this.linksError = '';
            this.linksErrorCode = '';
            const isShare = this.linksTab === 'share';
            if (isShare ? this.shareGate !== 'on' : this.intakeGate !== 'on') {
                this.linksLoading = false;
                return;
            }
            const path = (isShare ? '/api/fm/share/list?disk=' : '/api/fm/intake/list?disk=')
                + encodeURIComponent(this.currentDisk);
            try {
                const data = await this.api('GET', path);
                const rows = Array.isArray(data) ? data : [];
                if (isShare) { this.shareList = rows; } else { this.intakeList = rows; }
            } catch (e) {
                this.linksError = e.message || this.t('links.load_error');
                this.linksErrorCode = e.code || '';
                if (isShare) { this.shareList = []; } else { this.intakeList = []; }
            } finally {
                this.linksLoading = false;
            }
        },

        async revokeLink(jti) {
            const isShare = this.linksTab === 'share';
            if (!window.confirm(this.t(isShare ? 'share.revoke_confirm' : 'intake.revoke_confirm'))) return;
            try {
                await this.api('POST', isShare ? '/api/fm/share/revoke' : '/api/fm/intake/revoke',
                    { disk: this.currentDisk, jti });
                this.showToast(this.t('links.revoked'), 'success');
                await this.loadLinks();
            } catch (e) {
                this.showToast(e.message || this.t('error.generic'), 'error', 4000);
            }
        },

        // Bell badge: stop / resume e-mails about one record. The server writes the flag
        // outside the sealed block; the row is updated from its answer.
        // Bell tooltip: owner recipients, the client of a document request, or both.
        notifyTip(row) {
            if (row.notify_muted) return this.t('notify.ui.muted_tip');
            const n = row.notify_recipients ?? 0;
            if (!row.notify_client) return this.t('notify.ui.on_tip', { n });
            return n > 0 ? this.t('notify.ui.both_tip', { n }) : this.t('notify.ui.client_tip');
        },
        async toggleNotifyMute(row) {
            if (!row || row._muteBusy) return;
            const want = !row.notify_muted;
            // Muting a request portal also stops the client's reminders: say so first.
            if (want && row.notify_client && !window.confirm(this.t('notify.ui.mute_client_confirm'))) return;
            row._muteBusy = true;
            try {
                const res = await this.api('POST', '/api/fm/notify/mute',
                    { module: this.linksTab, disk: this.currentDisk, jti: row.jti, muted: want });
                row.notify_muted = res && typeof res.muted === 'boolean' ? res.muted : want;
                this.showToast(this.t(row.notify_muted ? (row.notify_client ? 'notify.ui.muted_client' : 'notify.ui.muted') : 'notify.ui.unmuted'), 'success');
            } catch (e) {
                this.showToast(e.message || this.t('error.generic'), 'error', 4000);
            } finally {
                row._muteBusy = false;
            }
        },

        get canNotifyTest() { return this.notifyAddrs.length > 0; },
        notifyTestBusy: false,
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

        async loadUsage(refresh) {
            this.usageLoading = true;
            this.usageError = '';
            try {
                let path = '/api/fm/usage?disk=' + encodeURIComponent(this.currentDisk);
                if (refresh) { path += '&refresh=true'; }
                this.usageInfo = await this.api('GET', path);
            } catch (e) {
                this.usageError = e.message || 'Failed to load usage';
            } finally {
                this.usageLoading = false;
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
    };
}
