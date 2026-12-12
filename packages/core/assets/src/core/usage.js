// Quota, usage dashboard, licence status, integrity tools, retention rules and duplicate finder.
// Part of the fluxFilesApp() component; composed in ../main.js (see lib/compose.js).

export function usageAdmin() {
    return {
        // Quota
        quotaInfo: null,
        quotaPercent: 0,
        quotaLabel: '',
        quotaSupported: true, // false on SFTP (no cheap recursive usage scan)

        // Usage dashboard
        showUsage: false,
        usageInfo: null,
        usageLoading: false,
        usageError: '',
        _usageRefreshAt: 0,

        // Commercial edition / license status (server-wide; free core → edition:free)
        licenseInfo: null,

        // ── Integrity tools (audit-export module) ──────────────────────────────
        fixityBusy: false,
        fixityResult: null,
        fixityError: '',
        chainBusy: false,
        chainResult: null,
        chainError: '',

        // /audit/verify is per-DISK, so the server only serves an unscoped token.
        get canVerifyChain() {
            return this.auditExportGate === 'on' && String(this._tokenPayload().prefix || '').replace(/\//g, '') === '';
        },

        async runFixity() {
            if (this.fixityBusy) return;
            this.fixityBusy = true;
            this.fixityError = '';
            try {
                this.fixityResult = await this.api('POST', '/api/fm/fixity/check', { disk: this.currentDisk });
                this.loadActivity();
            } catch (e) {
                this.fixityResult = null;
                this.fixityError = e.message || this.t('error.generic');
            } finally {
                this.fixityBusy = false;
            }
        },

        async verifyChain() {
            if (this.chainBusy) return;
            this.chainBusy = true;
            this.chainError = '';
            try {
                this.chainResult = await this.api('GET', '/api/fm/audit/verify?disk=' + encodeURIComponent(this.currentDisk));
            } catch (e) {
                this.chainResult = null;
                this.chainError = e.message || this.t('error.generic');
            } finally {
                this.chainBusy = false;
            }
        },

        // ── Retention rules (legal-hold module) ────────────────────────────────
        showRetention: false,
        retentionBusy: false,
        retentionMode: '',          // 'preview' | 'apply'
        retentionResult: null,
        retentionError: '',
        retentionErrorCode: '',

        get retentionRules() {
            const r = this._tokenPayload().retention_rules;
            return Array.isArray(r) ? r : [];
        },
        get canRetention() {
            return this.legalHoldGate === 'on' && this._hasPerm('delete') && this.retentionRules.length > 0;
        },
        openRetention() {
            this.retentionResult = null;
            this.retentionError = '';
            this.retentionErrorCode = '';
            this.showRetention = true;
        },
        closeRetention() { this.showRetention = false; },
        // Items the sweep would act on: held files are listed but never touched.
        get retentionActionable() {
            const items = this.retentionResult && this.retentionResult.items;
            return items ? items.filter(it => it.result !== 'held').length : 0;
        },

        // Apply only after a preview, and confirm — it trashes/deletes in bulk.
        async runRetention(dryRun) {
            if (this.retentionBusy) return;
            if (!dryRun && !window.confirm(this.t('retention.confirm', { count: this.retentionActionable }))) return;
            this.retentionBusy = true;
            this.retentionMode = dryRun ? 'preview' : 'apply';
            this.retentionError = '';
            this.retentionErrorCode = '';
            try {
                this.retentionResult = await this.api('POST', '/api/fm/retention/run', { disk: this.currentDisk, dry_run: dryRun });
                if (!dryRun) {
                    this.loadFiles();
                    this.postMessage('FM_EVENT', { event: 'retention:applied', acted: this.retentionResult.acted });
                }
            } catch (e) {
                this.retentionError = e.message || this.t('error.generic');
                this.retentionErrorCode = e.code || '';
            } finally {
                this.retentionBusy = false;
            }
        },
        get retentionErrorIsInstall() { return this._isInstallError(this.retentionErrorCode); },

        // ── Duplicate finder (usage dashboard) ─────────────────────────────────
        dupes: null,            // { groups, total_wasted, scanned_files, truncated }
        dupesBusy: false,
        dupesError: '',

        async findDuplicates() {
            if (this.dupesBusy) return;
            this.dupesBusy = true;
            this.dupesError = '';
            try {
                this.dupes = await this.api('GET', '/api/fm/duplicates?disk=' + encodeURIComponent(this.currentDisk));
            } catch (e) {
                this.dupesError = e.message || this.t('error.generic');
            } finally {
                this.dupesBusy = false;
            }
        },

        // Soft-delete one copy (restorable from Trash). The last copy of a group is
        // never offered — the button hides once a group is down to one file.
        async trashDuplicate(group, file) {
            if (!group || group.files.length < 2) return;
            try {
                await this.api('POST', '/api/fm/trash', { disk: this.currentDisk, path: file.key });
                group.files = group.files.filter(f => f.key !== file.key);
                group.count = group.files.length;
                this.dupes.total_wasted = Math.max(0, this.dupes.total_wasted - group.size);
                if (group.files.length < 2) {
                    this.dupes.groups = this.dupes.groups.filter(g => g !== group);
                }
                this.showToast(this.t('usage.dupes_trashed'), 'success');
                this.postMessage('FM_EVENT', { event: 'trash:done', key: file.key });
                this.loadFiles();
            } catch (e) {
                this.showToast(e.message || this.t('error.generic'), 'error', 4000);
            }
        },

        async openUsage() {
            this.showUsage = true;
            this.dupes = null;          // per-disk result; recomputed on demand
            this.dupesError = '';
            // License status is standalone-admin-only (see licenseBadgeVisible below) —
            // an embedded end-customer must never trigger the license fetch just by
            // opening the usage dashboard, or the badge would leak into their session.
            const tasks = [this.loadUsage()];
            if (window.parent === window) tasks.push(this.loadLicense());
            if (this.canSeeLicensePanel) tasks.push(this.loadLicenseStatus());
            await Promise.all(tasks);
        },

        // Operator licence panel (GET /license/status): per paid module, the step still
        // missing. The server only answers the `audit` permission with an unscoped token,
        // and the UI asks only then, so a tenant or embedded end user never sees it.
        licenseStatus: null,
        get canSeeLicensePanel() {
            return this.canAudit && String(this._tokenPayload().prefix || '').replace(/\//g, '') === '';
        },
        async loadLicenseStatus() {
            if (!this.canSeeLicensePanel) return;
            try {
                const data = await this.api('GET', '/api/fm/license/status');
                this.licenseStatus = data && Array.isArray(data.modules) ? data : null;
            } catch (_) {
                this.licenseStatus = null;   // WordPress has no such route; an older proxy neither
            }
        },
        licenseHint(m) {
            if (m.next === 'key') return 'fluxfiles activate';
            if (m.next === 'install') return this.t('license.panel.hint.install', { module: m.id });
            if (m.next === 'token') return this.t('license.panel.hint.token', { claim: m.claim || '' });
            if (m.next === 'update') return this.t('license.panel.hint.update', { module: m.id });
            if (m.next === 'core') return this.t('license.panel.hint.core');
            return '';
        },

        _licenseFetched: false,   // a DEFINITIVE answer arrived (not the error fallback)
        _licenseInFlight: null,
        // Paid modules this token turns on but the server cannot serve (not installed /
        // not licensed): their buttons are hidden instead of failing with a licence error
        // in front of an end user. [] until answered, and on any failure (an older proxy
        // without the route keeps today's behaviour). Never carries edition or expiry.
        modulesUnavailable: [],

        /**
         * Fetch the non-sensitive license summary once, for the dashboard banner and
         * the paid-module UI gate.
         *
         * Two things this must not do. It must not pin the error fallback as if it
         * were an answer — a transient failure would otherwise make a genuinely
         * licensed server read as Free for the rest of the session — so only a real
         * response sets `_licenseFetched` and a failure stays retryable. And it must
         * not fan out: proGate() can call this from a render, so concurrent callers
         * share one in-flight promise.
         */
        async loadLicense() {
            if (this._licenseFetched) return;
            if (this._licenseInFlight) return this._licenseInFlight;
            this._licenseInFlight = (async () => {
                try {
                    this.licenseInfo = await this.api('GET', '/api/fm/license');
                    this._licenseFetched = true;
                } catch (_) {
                    // Unknown, not "free": a licensed server whose licence call failed once
                    // must not show locked "Pro" teasers for the rest of the session.
                    this.licenseInfo = { edition: 'free', status: 'free', unknown: true };
                } finally {
                    this._licenseInFlight = null;
                }
            })();
            return this._licenseInFlight;
        },
        /** Once per session, and only when the token enables at least one paid-module UI. */
        async loadModulesUnavailable() {
            const claims = ['allow_share', 'allow_intake', 'allow_versioning', 'allow_ai_vision', 'allow_ocr',
                'allow_virus_scan', 'allow_backup', 'allow_audit_export', 'allow_legal_hold'];
            if (!claims.some(c => this.tokenAllows(c, false))) return;
            try {
                const res = await this.api('GET', '/api/fm/modules/unavailable');
                this.modulesUnavailable = Array.isArray(res && res.unavailable) ? res.unavailable : [];
            } catch (_) {
                this.modulesUnavailable = [];
            }
        },
        // Show a renew/grace nudge only when it actually matters.
        get licenseNeedsAttention() {
            const s = this.licenseInfo && this.licenseInfo.status;
            return s === 'grace' || s === 'expired' || s === 'perpetual';
        },
        // Same conditions as the usage modal's banner (licenseNeedsAttention + the
        // inline active/renew-soon check), surfaced as a toolbar dot. Standalone-only:
        // explicitly re-checked here (not just relied on via callers never populating
        // licenseInfo while framed) so the operator's license/subscription status can
        // never leak to an embedded end-customer, regardless of how licenseInfo got set.
        get licenseBadgeVisible() {
            if (window.parent !== window) return false;
            return this.licenseNeedsAttention
                || (this.licenseInfo && this.licenseInfo.status === 'active'
                    && this.licenseInfo.days_left != null && this.licenseInfo.days_left <= 30);
        },
        closeUsage() { this.showUsage = false; },
    };
}
