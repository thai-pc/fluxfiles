<?php

declare(strict_types=1);

namespace FluxFiles;

/**
 * A paid module that declares which core module API level it was built for
 * (docs/design/MODULE-CONTRACT-DESIGN.md §1). ModuleRegistry refuses a module whose
 * level differs from ModuleHost::API with 501 module_update_required (older) or
 * core_update_required (newer). A module without this interface is level 1.
 *
 * Kept separate from ModuleInterface on purpose: adding an abstract method there
 * would fatal on load for every module already installed.
 */
interface VersionedModuleInterface extends ModuleInterface
{
    /** The ModuleHost::API level this module build targets. */
    public static function coreApi(): int;
}
