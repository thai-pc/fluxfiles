<?php

declare(strict_types=1);

namespace FluxFiles\Module;

/**
 * The paid `virus` module's on-demand scan route. Needs no host: it scans a local path,
 * so level 1 and level 2 share the signature.
 *
 * Module API level 2 (docs/design/MODULE-CONTRACT-DESIGN.md §3).
 * FROZEN once released: a class implementing an interface that later gains a method
 * is a compile-time fatal, so new methods go in a new small interface, never here.
 */
interface VirusScanner
{
    /** @return array<string,mixed> the verdict, as FileManager::scanForViruses expects */
    public function scanPath(string $path): array;
}
