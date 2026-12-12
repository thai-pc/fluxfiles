<?php

declare(strict_types=1);

namespace FluxFiles\Http\Handlers;

use FluxFiles\ApiException;
use FluxFiles\BucketDoctor;

/** Audit log (read, export, verify, purge), compliance scorecard, retention sweep, fixity check, legal holds, and the disk doctor. */
final class ComplianceHandlers
{
    /**
     * Audit log — users can only view their own logs
     */
    // GET /api/fm/audit
    public static function audit(RouteContext $c): mixed
    {
        $claims = $c->claims;
        $auditLog = $c->auditLog;
        // Reading the activity log is gated behind an explicit 'audit' permission
        // (off by default) so an ordinary read token cannot see who did what.
        if (!$claims->hasPerm('audit')) {
            throw new ApiException('Permission denied', 403, 'forbidden');
        }
        return $auditLog->list(
            (int) ($_GET['limit'] ?? 100),
            (int) ($_GET['offset'] ?? 0),
            ($_GET['actor'] ?? null) ?: null,
            $claims,
            [
                'action' => $_GET['action'] ?? null,
                'from'   => $_GET['from'] ?? null,
                'to'     => $_GET['to'] ?? null,
                'path'   => $_GET['path'] ?? null,
            ]
        );
    }

    /**
     * Compliance Readiness Scorecard (free/core, docs/design/COMPLIANCE-SCORECARD-DESIGN.md) —
     * a read-only capability checklist (virus scan / C2PA / audit export / SSO / DLP /
     * legal hold), gated by the same 'audit' perm as the activity log (introspection
     * over the tenant's own configuration, not a new capability). No module/license
     * gate on the VIEW itself — every paid row simply reads `available: false` on an
     * unlicensed server so free-core operators still see the full checklist.
     */
    // GET /api/fm/compliance/scorecard
    public static function scorecard(RouteContext $c): mixed
    {
        $claims = $c->claims;
        if (!$claims->hasPerm('audit')) {
            throw new ApiException('Permission denied', 403, 'forbidden');
        }
        return \FluxFiles\ComplianceScorecard::build($claims, $c->license->get());
    }

    /**
     * Audit export (paid module) — a full, unpaginated download of the tenant's
     * audit history (live + archived), as NDJSON or CSV. Bypasses the JSON encoder
     * like /api/fm/zip: the module streams its own headers + body, then we exit.
     */
    // GET /api/fm/audit/export
    public static function auditExport(RouteContext $c): mixed
    {
        self::auditExportRun($c);
        exit;
    }

    /** The export without the final exit (the response is the module's stream); a test seam. */
    public static function auditExportRun(RouteContext $c): void
    {
        $claims = $c->claims;
        if (!$claims->hasPerm('audit')) {
            throw new ApiException('Permission denied', 403, 'forbidden');
        }
        $filters = [
            'action' => $_GET['action'] ?? null,
            'from'   => $_GET['from'] ?? null,
            'to'     => $_GET['to'] ?? null,
            'path'   => $_GET['path'] ?? null,
            'actor'  => $_GET['actor'] ?? null,
        ];
        $format = (string) ($_GET['format'] ?? 'ndjson');
        ModuleDispatch::call($c, 'audit-export', \FluxFiles\Module\AuditExportProvider::class, 'export',
            static fn ($m, $host) => $m->exportWithHost($host, $filters, $format),
            static fn ($m) => $m->export($c->auditLog, $claims, $filters, $format));
    }

    /**
     * Retention rules (legal-hold module — the same compliance bundle; a hold always
     * wins). `dry_run` (default true) only reports. Every file actually trashed/
     * deleted gets its own audit line, since this one request can remove many.
     */
    // POST /api/fm/retention/run
    public static function retentionRun(RouteContext $c): mixed
    {
        $fm = $c->fm;
        $claims = $c->claims;
        $auditLog = $c->auditLog;
        if (!$claims->hasPerm('audit')) {
            throw new ApiException('Permission denied', 403, 'forbidden');
        }
        $body = json_decode(file_get_contents('php://input') ?: '{}', true) ?: [];
        $disk = (string) ($body['disk'] ?? 'local');
        if (!$claims->hasDisk($disk)) {
            throw new ApiException('Disk not allowed', 403, 'disk_not_allowed');
        }
        // Fail safe: only an explicit false (false, int 0, or the string 0/false/no/off) runs live; anything else is a dry run.
        $dryRun = !(($raw = $body['dry_run'] ?? true) === false || $raw === 0 || (is_string($raw) && in_array(strtolower(trim($raw, " \t\n\r")), ['0', 'false', 'no', 'off'], true)));
        // The module owns the sweep; core carries no fallback (an old module gets 501 module_update_required).
        $report = ModuleDispatch::call($c, 'legal-hold', \FluxFiles\Module\RetentionProvider::class, 'runRetention',
            static fn ($m, $host) => $m->runRetentionWithHost($host, $disk, $dryRun),
            static fn ($m) => $m->runRetention($fm, $disk, $dryRun),
            legacyInterface: \FluxFiles\RetentionProviderInterface::class);
        if (!$dryRun) {
            foreach ($report['items'] as $it) {
                if (in_array($it['result'], ['trashed', 'deleted'], true)) {
                    try {
                        $auditLog->log($claims->userId, 'retention_' . $it['action'], $disk, $claims->scopePath($it['path']),
                            null, null, 'age_days=' . $it['age_days']);
                    } catch (\Throwable $ignored) {
                    }
                }
            }
        }
        return $report;
    }

    /**
     * Fixity / integrity check (Audit Export module — the compliance bundle). Per
     * tenant root: the baseline lives in the tenant's own _fluxfiles/. Each
     * UNEXPLAINED change (no FluxFiles write/delete since the last check) is
     * written to the audit log as its own `fixity_mismatch` entry.
     */
    // POST /api/fm/fixity/check
    public static function fixityCheck(RouteContext $c): mixed
    {
        $fm = $c->fm;
        $metaRepo = $c->metaRepo;
        $claims = $c->claims;
        $auditLog = $c->auditLog;
        if (!$claims->hasPerm('audit')) {
            throw new ApiException('Permission denied', 403, 'forbidden');
        }
        $body = json_decode(file_get_contents('php://input') ?: '{}', true) ?: [];
        $disk = (string) ($body['disk'] ?? 'local');
        if (!$claims->hasDisk($disk)) {
            throw new ApiException('Disk not allowed', 403, 'disk_not_allowed');
        }
        $auditRows = static fn (?int $since): array =>
            $since !== null
                ? $metaRepo->readAuditWindow($disk, $since)
                : $metaRepo->readAudit($disk);
        // `rebaseline` is a 5th, optional argument (FixityProviderInterface keeps its 4-arg shape so an
        // older module keeps loading; FixityProvider, level 2, carries it); a level-1 module that
        // predates it must say so, not ignore it.
        $rebaseline = ($body['rebaseline'] ?? false) === true;
        $budget = 1024 * 1024 * 1024;
        $report = ModuleDispatch::call($c, 'audit-export', \FluxFiles\Module\FixityProvider::class, 'runFixityCheck',
            static fn ($m, $host) => $m->runFixityCheckWithHost($host, $disk, $auditRows, $budget, $rebaseline),
            static function ($m) use ($fm, $disk, $auditRows, $budget, $rebaseline) {
                if ($rebaseline && (new \ReflectionMethod($m, 'runFixityCheck'))->getNumberOfParameters() < 5) {
                    throw new ApiException("The 'audit-export' module must be updated", 501, 'module_update_required', ['module' => 'audit-export']);
                }
                return $m->runFixityCheck($fm, $disk, $auditRows, $budget, $rebaseline);
            },
            legacyInterface: \FluxFiles\FixityProviderInterface::class);
        if (!empty($report['rebaselined'])) {
            // Wiping an invalid baseline discards evidence: always leave a trace.
            try {
                $auditLog->log($claims->userId, 'fixity_rebaseline', $disk, $claims->scopePath(''), null, null, (string) ($report['baseline_invalid_reason'] ?? ''));
            } catch (\Throwable $ignored) {
            }
        }
        foreach (['changed_unexplained' => 'changed', 'missing_unexplained' => 'missing'] as $list => $what) {
            foreach ($report[$list] as $key) {
                try {
                    $auditLog->log($claims->userId, 'fixity_mismatch', $disk, $claims->scopePath((string) $key), null, null, $what);
                } catch (\Throwable $ignored) {
                }
            }
        }
        return $report;
    }

    /**
     * Audit chain verification (Audit Export module, Enterprise) — recompute every
     * entry's HMAC and walk the prev links (live log + archives) to detect edits,
     * inserted/reordered lines and entries deleted from the middle. Admin-only like
     * purge: the log is per-DISK, so a scoped tenant would learn about other
     * tenants' entries (counts, breaks) from the report.
     */
    // GET /api/fm/audit/verify
    public static function auditVerify(RouteContext $c): mixed
    {
        $metaRepo = $c->metaRepo;
        $claims = $c->claims;
        if (!$claims->hasPerm('audit')) {
            throw new ApiException('Permission denied', 403, 'forbidden');
        }
        if (trim($claims->pathPrefix, '/') !== '') {
            throw new ApiException('Audit verification requires an unscoped (admin) token', 403, 'forbidden');
        }
        $disk = (string) ($_GET['disk'] ?? 'local');
        if (!$claims->hasDisk($disk)) {
            throw new ApiException('Disk not allowed', 403, 'disk_not_allowed');
        }
        $module = \FluxFiles\ModuleRegistry::requireCapability('audit-export', \FluxFiles\AuditVerifierInterface::class, $c->license->get(), $claims);
        $entries = array_merge($metaRepo->readAuditArchive($disk), $metaRepo->readAudit($disk));
        return $module->verifyChain($entries);
    }

    /**
     * Audit purge (paid module) — destructive, so admin-only: the audit log is
     * stored per-DISK, not per-tenant, so a path-scoped token could otherwise purge
     * lines belonging to other tenants sharing the same disk.
     */
    // POST /api/fm/audit/purge
    public static function auditPurge(RouteContext $c): mixed
    {
        $metaRepo = $c->metaRepo;
        $claims = $c->claims;
        if (!$claims->hasPerm('audit')) {
            throw new ApiException('Permission denied', 403, 'forbidden');
        }
        if (trim($claims->pathPrefix, '/') !== '') {
            throw new ApiException('Audit purge requires an unscoped (admin) token', 403, 'forbidden');
        }
        $body = json_decode(file_get_contents('php://input') ?: '{}', true) ?: [];
        $disk = (string) ($body['disk'] ?? 'local');
        // pathPrefix and allowedDisks are independent claims — an unscoped token can
        // still be limited to specific disks, so the tenant-prefix check above does
        // NOT imply disk access. Same check every other disk-taking route makes.
        if (!$claims->hasDisk($disk)) {
            throw new ApiException('Disk not allowed', 403, 'disk_not_allowed');
        }
        $before = isset($body['before']) && $body['before'] !== ''
            ? (int) $body['before']
            : ($claims->auditRetentionDays > 0 ? time() - ($claims->auditRetentionDays * 86400) : 0);
        if ($before <= 0) {
            throw new ApiException('An explicit `before` cutoff (or a token audit_retention_days) is required', 400, 'audit_purge_no_cutoff');
        }
        return ModuleDispatch::call($c, 'audit-export', \FluxFiles\Module\AuditExportProvider::class, 'purge',
            static fn ($m, $host) => $m->purgeWithHost($host, $disk, $before),
            static fn ($m) => $m->purge($metaRepo, $claims, $disk, $before));
    }

    /**
     * Legal hold — STATUS is free/core (visibility, no license/claim check):
     * reads the same 'audit' bucket used elsewhere in this file only to decide
     * whether to include the (potentially sensitive) reason/placed_by/placed_at
     * detail, not to gate access to the endpoint itself.
     */
    // GET /api/fm/hold/status
    public static function holdStatus(RouteContext $c): mixed
    {
        $fm = $c->fm;
        $metaRepo = $c->metaRepo;
        $claims = $c->claims;
        if (!$claims->hasPerm('read')) {
            throw new ApiException('Permission denied', 403, 'forbidden');
        }
        $disk = (string) ($_GET['disk'] ?? 'local');
        if (!$claims->hasDisk($disk)) {
            throw new ApiException('Disk not allowed', 403, 'disk_not_allowed');
        }
        $path = (string) ($_GET['path'] ?? '');
        // Same path checks as a metadata read: no system paths, no dotfiles without show_hidden.
        $hold = $metaRepo->holdCovering($disk, $fm->assertCanReadScopedPath($claims->scopePath($path), $disk));
        if ($hold === null) {
            return ['on_hold' => false];
        }
        $out = ['on_hold' => true, 'hold_id' => $hold['hold_id'] ?? null];
        if ($claims->hasPerm('audit')) {
            $out['reason'] = $hold['reason'] ?? null;
            $out['placed_by'] = $hold['placed_by'] ?? null;
            $out['placed_at'] = $hold['placed_at'] ?? null;
        }
        return $out;
    }

    /**
     * Legal hold — PLACE/RELEASE/LIST are the paid-gated management half (see
     * fluxfiles-private-docs: design/RETENTION-LEGAL-HOLD-DESIGN.md §2). Enforcement itself — actually
     * blocking delete/trash/rename/move on a held path — is free/core and
     * license-independent, wired unconditionally into FileManager::assertNoActiveHold();
     * it keeps working even if this module is uninstalled or the license lapses.
     */
    // POST /api/fm/hold
    public static function hold(RouteContext $c): mixed
    {
        $metaRepo = $c->metaRepo;
        $diskManager = $c->diskManager;
        $claims = $c->claims;
        if (!$claims->hasPerm('audit')) {
            throw new ApiException('Permission denied', 403, 'forbidden');
        }
        $b = Input::json();
        $disk = (string) ($b['disk'] ?? 'local');
        if (!$claims->hasDisk($disk)) {
            throw new ApiException('Disk not allowed', 403, 'disk_not_allowed');
        }
        if (!isset($b['path'])) {
            throw new ApiException('Missing required field: path', 400, 'missing_param');
        }
        $path = (string) $b['path'];
        $reason = (string) ($b['reason'] ?? '');
        return ModuleDispatch::call($c, 'legal-hold', \FluxFiles\Module\LegalHoldProvider::class, 'place',
            static fn ($m, $host) => $m->placeWithHost($host, $disk, $path, $reason),
            static fn ($m) => $m->place($metaRepo, $diskManager, $claims, $disk, $path, $reason));
    }

    // POST /api/fm/hold/release
    public static function holdRelease(RouteContext $c): mixed
    {
        $metaRepo = $c->metaRepo;
        $claims = $c->claims;
        if (!$claims->hasPerm('audit')) {
            throw new ApiException('Permission denied', 403, 'forbidden');
        }
        $b = Input::json();
        $disk = (string) ($b['disk'] ?? 'local');
        if (!$claims->hasDisk($disk)) {
            throw new ApiException('Disk not allowed', 403, 'disk_not_allowed');
        }
        if (!isset($b['hold_id'])) {
            throw new ApiException('Missing required field: hold_id', 400, 'missing_param');
        }
        $holdId = (string) $b['hold_id'];
        $reason = (string) ($b['reason'] ?? '');
        return ModuleDispatch::call($c, 'legal-hold', \FluxFiles\Module\LegalHoldProvider::class, 'release',
            static fn ($m, $host) => $m->releaseWithHost($host, $disk, $holdId, $reason),
            static fn ($m) => $m->release($metaRepo, $claims, $disk, $holdId, $reason));
    }

    // GET /api/fm/hold/list
    public static function holdList(RouteContext $c): mixed
    {
        $metaRepo = $c->metaRepo;
        $claims = $c->claims;
        if (!$claims->hasPerm('audit')) {
            throw new ApiException('Permission denied', 403, 'forbidden');
        }
        $disk = (string) ($_GET['disk'] ?? 'local');
        if (!$claims->hasDisk($disk)) {
            throw new ApiException('Disk not allowed', 403, 'disk_not_allowed');
        }
        $includeReleased = filter_var($_GET['include_released'] ?? false, FILTER_VALIDATE_BOOLEAN);
        return ModuleDispatch::call($c, 'legal-hold', \FluxFiles\Module\LegalHoldProvider::class, 'list',
            static fn ($m, $host) => $m->listWithHost($host, $disk, $includeReleased),
            static fn ($m) => $m->list($metaRepo, $claims, $disk, $includeReleased));
    }

    /**
     * Bucket Doctor — diagnose a disk's storage backend (creds, permissions,
     * CORS, presign). Requires write (it writes/deletes a probe object) on a
     * disk the token may access; the host can run it on an ephemeral BYOB token
     * to validate credentials before issuing a long-lived one.
     */
    // GET /api/fm/disk/doctor
    public static function diskDoctor(RouteContext $c): mixed
    {
        $diskManager = $c->diskManager;
        $claims = $c->claims;
        $auditLog = $c->auditLog;
        $aiTagger = $c->aiTagger;
        $disk = $_GET['disk'] ?? 'local';
        if (!$claims->hasDisk($disk)) {
            throw new ApiException('Disk not allowed', 403, 'disk_not_allowed');
        }
        if (!$claims->hasPerm('write')) {
            throw new ApiException('Permission denied', 403, 'forbidden');
        }
        $origin = $_SERVER['HTTP_ORIGIN'] ?? ($_GET['origin'] ?? null);
        $report = (new BucketDoctor($diskManager))->diagnose($disk, $origin ?: null);
        // A GET, but it writes and deletes a probe object on the bucket — record it
        // like any other write so the activity log shows who touched the storage.
        try {
            $auditLog->log($claims->userId, 'disk_doctor', $disk, '', null, null, null);
        } catch (\Throwable $ignored) {
        }
        // Additive, no network call: lets the UI offer a manual AI "Test connection".
        $ai = \FluxFiles\AiTestEndpoint::doctorBlock($claims, $aiTagger);
        if ($ai !== null) {
            $report['ai'] = $ai;
        }
        return $report;
    }
}
