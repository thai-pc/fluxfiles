// Paid-module UI gates, Share links and Upload portals (links panel; the create modal is the lazy
// chunk features/link-create).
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
        _canLink(kind, item) {
            const share = kind === 'share';
            return (share ? this.shareGate : this.intakeGate) === 'on' && this._hasPerm(share ? 'read' : 'write')
                && !!item && (item.type === 'dir') !== share;
        },
        get canShareFile() { return this._canLink('share', this.detailFile); },
        get canPortalFolder() { return this._canLink('intake', this.detailFile); },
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

        // ── Create modal (share link / upload portal) ────────────────────────
        // The dialog is the lazy chunk assets/src/features/link-create. The item and the disk are
        // read at click time, not after the chunk loaded.
        openLinkModal(kind) {
            const item = this.detailFile;
            return this._openPanel('link-create', () => this._canLink(kind, item), item, kind);
        },

        // Recipients the operator vouched for in the token (`notify_to`, array or comma string).
        get notifyAddrs() {
            const v = this._tokenPayload().notify_to;
            const a = Array.isArray(v) ? v : String(v || '').split(',');
            return a.map((x) => String(x).trim().toLowerCase()).filter(Boolean);
        },

        // "Your install/licence is wrong" — earns the docs link. Deliberately does NOT
        // fall back to the locked affordance: the claim IS on, so the operator's install
        // is broken and saying so is the useful message.
        _isInstallError(code) {
            return ['module_not_installed', 'license_required', 'license_expired', 'module_not_in_plan'].includes(code);
        },
        get linksErrorIsInstall() { return this._isInstallError(this.linksErrorCode); },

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
    };
}
