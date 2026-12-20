<?php

declare(strict_types=1);

namespace FluxFiles\Module;

use FluxFiles\ModuleHost;

/**
 * The paid `legal-hold` module's management half: place, release, list. Hold status and
 * enforcement are free/core. The retention sweep is RetentionProvider.
 *
 * Module API level 2 (docs/design/MODULE-CONTRACT-DESIGN.md §3). The request-scoped
 * `ModuleHost` replaces FileManager, DiskManager, Claims and the metadata repository.
 * Route methods are named `<route name>WithHost` (core 2.0 removed the level-1 by-name methods).
 * FROZEN once released: a class implementing an interface that later gains a method
 * is a compile-time fatal, so new methods go in a new small interface, never here.
 */
interface LegalHoldProvider
{
    /** @return array<string,mixed> */
    public function placeWithHost(ModuleHost $host, string $disk, string $path, string $reason): array;

    /** @return array<string,mixed> */
    public function releaseWithHost(ModuleHost $host, string $disk, string $holdId, string $reason): array;

    /** @return array<string,mixed> */
    public function listWithHost(ModuleHost $host, string $disk, bool $includeReleased): array;
}
