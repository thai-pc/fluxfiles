<?php

declare(strict_types=1);

namespace FluxFiles\Module;

use FluxFiles\ModuleHost;

/**
 * The paid `audit-export` module's two routes: the full audit download and the purge.
 * The integrity sweep is FixityProvider; the chain check stays AuditVerifierInterface
 * (it needs no host, so both levels share its signature).
 *
 * Module API level 2 (docs/design/MODULE-CONTRACT-DESIGN.md §3). The request-scoped
 * `ModuleHost` replaces FileManager, DiskManager, Claims and the metadata repository.
 * Route methods are named `<route name>WithHost` (core 2.0 removed the level-1 by-name methods).
 * FROZEN once released: a class implementing an interface that later gains a method
 * is a compile-time fatal, so new methods go in a new small interface, never here.
 */
interface AuditExportProvider
{
    /**
     * Stream the audit history as the response (headers + body), then return; core exits.
     * Read the rows with $host->auditEntries($filters).
     *
     * @param array{action?:?string,from?:?string,to?:?string,path?:?string,actor?:?string} $filters
     */
    public function exportWithHost(ModuleHost $host, array $filters, string $format): void;

    /** Purge entries older than $beforeTs on one disk (core checked the admin token). @return array{archives_deleted:int, live_lines_removed:int} */
    public function purgeWithHost(ModuleHost $host, string $disk, int $beforeTs): array;
}
