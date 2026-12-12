<?php

declare(strict_types=1);

namespace FluxFiles\Module;

use FluxFiles\ModuleHost;

/**
 * The paid `webhooks` module's event delivery, called by the callable FileManagerFactory::
 * webhookDispatcher() returns, after the response is flushed. At-most-once and best-effort by
 * design: no retries, no queue. A separate interface from WebhookDispatcher (the test route)
 * because a released interface cannot gain methods.
 *
 * $host carries the acting claims (`claims()`, which hold the webhook URL) and the raw server
 * secret (`streamSecret()`, the same value a level-1 module receives as `$secret`; the module
 * derives its own HKDF signing key from it, so never sign with it directly).
 *
 * Module API level 2 (docs/design/MODULE-CONTRACT-DESIGN.md §3, §4).
 * FROZEN once released: a class implementing an interface that later gains a method
 * is a compile-time fatal, so new methods go in a new small interface, never here.
 */
interface WebhookEvents
{
    /** @param array<string,mixed> $context */
    public function dispatchWithHost(ModuleHost $host, string $event, array $context): void;
}
