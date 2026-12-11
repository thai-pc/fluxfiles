<?php

declare(strict_types=1);

namespace FluxFiles\Http\Handlers;

/** Storage usage: the quota meter, the usage dashboard (cached, ?refresh recomputes) and the duplicate finder. */
final class UsageHandlers
{
    /**
     * Quota / usage. QuotaManager talks to DiskManager::disk() directly and has no
     * hasDisk/assertDisk of its own, and DiskManager builds any CONFIGURED disk
     * regardless of claims — so the ACL has to be enforced here, like every other
     * disk-taking route does (FileManager::assertDisk → 'disk_denied'). Without it a
     * token scoped to `local` could read total_size/file_count/by_type and the top
     * folder PATHS of a disk it has no access to, and ?refresh would then WRITE
     * _fluxfiles/usage.json onto that foreign disk.
     */
    // GET /api/fm/quota
    public static function quota(RouteContext $c): mixed
    {
        $claims = $c->claims;
        $quotaManager = $c->quotaManager;
        $disk = (string) ($_GET['disk'] ?? 'local');
        $claims->requireDisk($disk);
        $claims->requirePerm('read');
        return $quotaManager->getQuotaInfo($disk, $claims->pathPrefix, $claims->maxStorageMb);
    }

    // GET /api/fm/usage
    public static function usage(RouteContext $c): mixed
    {
        $metaRepo = $c->metaRepo;
        $diskManager = $c->diskManager;
        $claims = $c->claims;
        $quotaManager = $c->quotaManager;
        $disk = (string) ($_GET['disk'] ?? 'local');
        $claims->requireDisk($disk);
        $claims->requirePerm('read');
        return handleUsage($quotaManager, $diskManager, $claims, $metaRepo);
    }

    /**
     * Duplicate finder (usage dashboard). Lists + hashes the prefix, so it shares
     * the forced-usage-recompute bucket below (2/min) rather than the read budget.
     */
    // GET /api/fm/duplicates
    public static function duplicates(RouteContext $c): mixed
    {
        $fm = $c->fm;
        return $fm->findDuplicates(
            (string) ($_GET['disk'] ?? 'local'),
            \FluxFiles\QueryLimit::clamp($_GET['limit'] ?? null)
        );
    }
}
