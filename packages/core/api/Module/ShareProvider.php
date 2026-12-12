<?php

declare(strict_types=1);

namespace FluxFiles\Module;

use FluxFiles\ModuleHost;

/**
 * Operator side of the paid `share` module: create, list, revoke, analytics.
 * The recipient side is PublicModuleInterface; e-mail notices NotifyProviderInterface.
 *
 * Module API level 2 (docs/design/MODULE-CONTRACT-DESIGN.md §3). The request-scoped
 * `ModuleHost` replaces FileManager, DiskManager, Claims and the metadata repository.
 * A level-2 route method is named `<level-1 name>WithHost` so a module can keep its
 * level-1 method as a thin wrapper until core 2.0 (PHP cannot overload one name).
 * FROZEN once released: a class implementing an interface that later gains a method
 * is a compile-time fatal, so new methods go in a new small interface, never here.
 */
interface ShareProvider
{
    /** Create a share link; returns the record plus the one-time token. @param array<string,mixed> $body @return array<string,mixed> */
    public function createShareWithHost(ModuleHost $host, array $body): array;

    /** Active share links on a disk. @return array<string,mixed> */
    public function listSharesWithHost(ModuleHost $host, string $disk): array;

    /** Revoke a share link (owner_only enforced inside). @return array<string,mixed> */
    public function revokeShareWithHost(ModuleHost $host, string $disk, string $jti): array;

    /** Per-event log of a share link (opt-in analytics). @return array<string,mixed> */
    public function analyticsWithHost(ModuleHost $host, string $disk, string $jti, int $limit, int $offset, ?string $event): array;
}
