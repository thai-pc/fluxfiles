<?php

declare(strict_types=1);

namespace FluxFiles\Module;

use FluxFiles\ModuleHost;

/**
 * The paid `c2pa` module: verify and sign Content Credentials.
 *
 * Module API level 2 (docs/design/MODULE-CONTRACT-DESIGN.md §3). The request-scoped
 * `ModuleHost` replaces FileManager, DiskManager, Claims and the metadata repository.
 * Route methods are named `<route name>WithHost` (core 2.0 removed the level-1 by-name methods).
 * FROZEN once released: a class implementing an interface that later gains a method
 * is a compile-time fatal, so new methods go in a new small interface, never here.
 */
interface C2paProvider
{
    /** @param array<string,mixed> $body @return array<string,mixed> */
    public function verifyWithHost(ModuleHost $host, array $body): array;

    /** @param array<string,mixed> $body @return array<string,mixed> */
    public function signWithHost(ModuleHost $host, array $body): array;
}
