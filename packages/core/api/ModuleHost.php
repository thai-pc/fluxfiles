<?php

declare(strict_types=1);

namespace FluxFiles;

/**
 * The module-facing side of core (docs/design/MODULE-CONTRACT-DESIGN.md §2).
 *
 * API is the major level of everything a paid module may use. It changes only when
 * something modules use breaks; additions keep it and are expressed through a
 * module's `requires_core` floor instead.
 *
 *  - 1: the unversioned convention (modules without VersionedModuleInterface).
 *       Accepted until core 2.0.
 *  - 2: ModuleHost plus one capability interface per module.
 */
final class ModuleHost
{
    public const API = 2;

    /** Lowest level this core still runs. Raised to API in core 2.0. */
    public const API_MIN = 1;

    private function __construct()
    {
    }

    /**
     * The level a module class declares: coreApi() for a VersionedModuleInterface,
     * 1 for anything older.
     *
     * @param class-string $class
     */
    public static function levelOf(string $class): int
    {
        return is_subclass_of($class, VersionedModuleInterface::class) ? (int) $class::coreApi() : 1;
    }
}
