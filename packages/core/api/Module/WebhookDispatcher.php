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
 * A level-2 route method is named `<level-1 name>WithHost` so a module can keep its
 * level-1 method as a thin wrapper until core 2.0 (PHP cannot overload one name).
 */
interface WebhookDispatcher
{
    /** @return array<string,mixed> */
    public function testWithHost(ModuleHost $host): array;
}
