<?php

declare(strict_types=1);

namespace FluxFiles\Module;

/**
 * The paid `virus` module's on-demand scan route. Needs no host: it scans a local path,
 * so level 1 and level 2 share the signature.
 *
 * Module API level 2 (docs/design/MODULE-CONTRACT-DESIGN.md §3). The request-scoped
 * `ModuleHost` replaces FileManager, DiskManager, Claims and the metadata repository.
 * A level-2 route method is named `<level-1 name>WithHost` so a module can keep its
 * level-1 method as a thin wrapper until core 2.0 (PHP cannot overload one name).
 */
interface VirusScanner
{
    public static function available(): bool;

    /** @return array<string,mixed> the verdict, as FileManager::scanForViruses expects */
    public function scanPath(string $path): array;
}
