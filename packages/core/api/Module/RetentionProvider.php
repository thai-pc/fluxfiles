<?php

declare(strict_types=1);

namespace FluxFiles\Module;

use FluxFiles\ModuleHost;

/**
 * The `legal-hold` module's retention sweep behind POST /api/fm/retention/run. Replaces
 * \FluxFiles\RetentionProviderInterface for level-2 modules: that one is left as it is
 * because changing a released signature is a compile-time fatal for every installed module.
 * The report shape is the one documented on RetentionProviderInterface.
 *
 * Module API level 2 (docs/design/MODULE-CONTRACT-DESIGN.md §3). The request-scoped
 * `ModuleHost` replaces FileManager, DiskManager, Claims and the metadata repository.
 * A level-2 route method is named `<level-1 name>WithHost` so a module can keep its
 * level-1 method as a thin wrapper until core 2.0 (PHP cannot overload one name).
 * FROZEN once released: a class implementing an interface that later gains a method
 * is a compile-time fatal, so new methods go in a new small interface, never here.
 */
interface RetentionProvider
{
    /** @return array<string,mixed> */
    public function runRetentionWithHost(ModuleHost $host, string $disk, bool $dryRun, int $maxActions = 500): array;
}
