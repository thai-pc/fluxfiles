<?php

declare(strict_types=1);

namespace FluxFiles\Module;

use FluxFiles\ModuleHost;

/**
 * The paid `webhooks` module's route: send a test ping to the endpoint the token configures.
 * `dispatch` joins this interface with FileManagerFactory.
 *
 * Module API level 2 (docs/design/MODULE-CONTRACT-DESIGN.md §3). The request-scoped
 * `ModuleHost` replaces FileManager, DiskManager, Claims and the metadata repository.
 * Route methods are named `<route name>WithHost` (core 2.0 removed the level-1 by-name methods).
 * FROZEN once released: a class implementing an interface that later gains a method
 * is a compile-time fatal, so new methods go in a new small interface, never here.
 */
interface WebhookDispatcher
{
    /** @return array<string,mixed> */
    public function testWithHost(ModuleHost $host): array;
}
