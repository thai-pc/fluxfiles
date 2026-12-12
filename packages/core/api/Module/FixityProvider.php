<?php

declare(strict_types=1);

namespace FluxFiles\Module;

use FluxFiles\ModuleHost;

/**
 * The `audit-export` module's integrity sweep behind POST /api/fm/fixity/check. Replaces
 * \FluxFiles\FixityProviderInterface for level-2 modules and carries the `$rebaseline`
 * argument that interface never had (core used reflection to find out). The report shape
 * is the one documented on FixityProviderInterface.
 *
 * Module API level 2 (docs/design/MODULE-CONTRACT-DESIGN.md §3). The request-scoped
 * `ModuleHost` replaces FileManager, DiskManager, Claims and the metadata repository.
 * A level-2 route method is named `<level-1 name>WithHost` so a module can keep its
 * level-1 method as a thin wrapper until core 2.0 (PHP cannot overload one name).
 * FROZEN once released: a class implementing an interface that later gains a method
 * is a compile-time fatal, so new methods go in a new small interface, never here.
 */
interface FixityProvider
{
    /**
     * @param array<int,array<string,mixed>>|callable(?int):array<int,array<string,mixed>> $auditEntries the disk's audit rows, or a loader taking a `since` timestamp
     * @return array<string,mixed>
     */
    public function runFixityCheckWithHost(ModuleHost $host, string $disk, array|callable $auditEntries, int $budgetBytes, bool $rebaseline): array;
}
