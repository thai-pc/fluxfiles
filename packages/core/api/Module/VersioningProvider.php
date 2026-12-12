<?php

declare(strict_types=1);

namespace FluxFiles\Module;

use FluxFiles\ModuleHost;

/**
 * The paid `versioning` module's routes: list prior versions of a file, restore one.
 * The passive hooks (keep, purge, move) join this interface with FileManagerFactory.
 *
 * Module API level 2 (docs/design/MODULE-CONTRACT-DESIGN.md §3). The request-scoped
 * `ModuleHost` replaces FileManager, DiskManager, Claims and the metadata repository.
 * A level-2 route method is named `<level-1 name>WithHost` so a module can keep its
 * level-1 method as a thin wrapper until core 2.0 (PHP cannot overload one name).
 * FROZEN once released: a class implementing an interface that later gains a method
 * is a compile-time fatal, so new methods go in a new small interface, never here.
 */
interface VersioningProvider
{
    /** @return array<string,mixed> */
    public function listVersionsWithHost(ModuleHost $host, string $disk, string $path): array;

    /** @return array<string,mixed> */
    public function restoreWithHost(ModuleHost $host, string $disk, string $path, string $versionId): array;
}
