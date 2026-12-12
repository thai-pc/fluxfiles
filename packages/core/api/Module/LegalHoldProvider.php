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
 * A level-2 route method is named `<level-1 name>WithHost` so a module can keep its
 * level-1 method as a thin wrapper until core 2.0 (PHP cannot overload one name).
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
