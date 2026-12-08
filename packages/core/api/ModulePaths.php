<?php

declare(strict_types=1);

namespace FluxFiles;

/**
 * Where a paid module is INSTALLED (`fluxfiles update <module>`), in one place so the
 * installer and the autoloader ({@see ModuleAutoloader}, `modules-autoload.php`) cannot
 * disagree. Destination, first match wins:
 *
 *   1. `FLUXFILES_MODULES_PATH`: an absolute directory chosen by the operator (e.g. a
 *      persistent volume in Docker). The module goes to `<path>/<module>`.
 *   2. the host project's Composer vendor: `<vendor>/fluxfiles/<module>`, when core is
 *      itself installed as a dependency (`<vendor>/fluxfiles/fluxfiles`).
 *   3. core's own `<core>/vendor/fluxfiles/<module>` (standalone, git clone, Docker image).
 *
 * Never the monorepo sibling `packages/<module>`: the autoloader deliberately does not
 * search it, so a module installed there would report success and answer
 * `501 module_not_installed` forever.
 */
final class ModulePaths
{
    /** The operator's FLUXFILES_MODULES_PATH (no trailing slash), or null. @param array<string,mixed>|null $env */
    public static function envDir(?array $env = null): ?string
    {
        $base = ModuleAutoloader::envBase($env);
        return $base === null ? null : rtrim($base, '/\\');
    }

    /** `<host vendor>/fluxfiles` when core is a Composer dependency, else null. */
    public static function hostBase(string $coreRoot): ?string
    {
        $vendor = realpath($coreRoot . '/../..');
        return is_string($vendor) && is_dir($vendor . '/fluxfiles') ? $vendor . '/fluxfiles' : null;
    }

    /** Core's own module dir (may not exist yet). */
    public static function coreBase(string $coreRoot): string
    {
        return rtrim($coreRoot, '/\\') . '/vendor/fluxfiles';
    }

    /**
     * Every base an install can land in, in the order the autoloader searches them.
     *
     * @param array<string,mixed>|null $env
     * @return list<string> no trailing slashes
     */
    public static function bases(string $coreRoot, ?array $env = null): array
    {
        $bases = [];
        $envDir = self::envDir($env);
        if ($envDir !== null) {
            $bases[] = $envDir;
        }
        $host = self::hostBase($coreRoot);
        if ($host !== null) {
            $bases[] = $host;
        }
        $bases[] = self::coreBase($coreRoot);
        return $bases;
    }

    /** The directory `fluxfiles update <module>` writes. @param array<string,mixed>|null $env */
    public static function installDir(string $module, string $coreRoot, ?array $env = null): string
    {
        return self::bases($coreRoot, $env)[0] . '/' . $module;
    }
}
