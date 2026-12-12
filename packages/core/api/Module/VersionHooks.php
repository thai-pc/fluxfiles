<?php

declare(strict_types=1);

namespace FluxFiles\Module;

use FluxFiles\ModuleHost;
use League\Flysystem\FilesystemOperator;

/**
 * The paid `versioning` module's passive hooks, called by FileManagerFactory on every write
 * request: snapshot before an overwrite, erase history on a permanent delete, re-key it on a
 * rename/move. A separate interface from VersioningProvider (the routes) because a released
 * interface cannot gain methods; `move` is required here (level 1 probed for it).
 *
 * $host is the request's host (the FileManager and Claims core is enforcing, the request's
 * DiskManager and metadata repository). $fs is the disk's filesystem as FileManager already
 * resolved it for this write, after its permission gates. A hook that throws is logged and
 * never fails the write.
 *
 * Module API level 2 (docs/design/MODULE-CONTRACT-DESIGN.md §3, §4).
 * FROZEN once released: a class implementing an interface that later gains a method
 * is a compile-time fatal, so new methods go in a new small interface, never here.
 */
interface VersionHooks
{
    /** Snapshot the current bytes of $key before they are overwritten. */
    public function keepWithHost(ModuleHost $host, string $disk, string $key, FilesystemOperator $fs): void;

    /** Erase the version history of $key (permanent delete). */
    public function purgeWithHost(ModuleHost $host, string $disk, string $key, FilesystemOperator $fs): void;

    /** Re-key the version history of $from to $to (rename/move). */
    public function moveWithHost(ModuleHost $host, string $disk, string $from, string $to, FilesystemOperator $fs): void;
}
