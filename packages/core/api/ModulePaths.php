<?php

declare(strict_types=1);

namespace FluxFiles;

/**
 * Where a paid module is INSTALLED (`fluxfiles update <module>`), in one place so the
 * installer and the autoloader ({@see ModuleAutoloader}, `modules-autoload.php`) cannot
 * disagree. Destination, first match wins:
 *
 *   1. `FLUXFILES_MODULES_PATH`: an absolute directory chosen by the operator. The module
 *      goes to `<path>/<module>`.
 *   2. `<data dir>/modules/<module>` ({@see DataDir}): outside `vendor/`, so a redeploy
 *      (`composer install`, a new Docker image) does not remove it.
 *   3. the host project's Composer vendor: `<vendor>/fluxfiles/<module>`, when core is
 *      itself installed as a dependency and there is no data dir (no `storage/`).
 *   4. core's own `<core>/vendor/fluxfiles/<module>`.
 * 3 and 4 are also where modules installed before the data dir existed live; they are
 * still searched, after 1 and 2, so an older install keeps working and the next update
 * (written to 2) takes precedence.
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

    /**
     * Why a set FLUXFILES_MODULES_PATH is not used (or will not work yet), else null. Shown by
     * the CLI and `fluxfiles about`, so a typo does not silently put modules somewhere else.
     *
     * @param array<string,mixed>|null $env
     */
    public static function envProblem(?array $env = null): ?string
    {
        $raw = trim((string) (($env ?? $_ENV)['FLUXFILES_MODULES_PATH'] ?? ''));
        if ($raw === '') {
            return null;
        }
        if (defined('ABSPATH')) {
            return 'FLUXFILES_MODULES_PATH is ignored inside WordPress (the plugin has its own module folders).';
        }
        if (ModuleAutoloader::normalizeEnv($raw) === null) {
            return 'FLUXFILES_MODULES_PATH is ignored: it must be an absolute local directory (not relative, a UNC path or a filesystem root).';
        }
        if (!is_dir($raw)) {
            return 'FLUXFILES_MODULES_PATH points at a directory that does not exist yet; create it (writable by the user running `fluxfiles update`, readable by PHP-FPM).';
        }
        return null;
    }

    /** Is `<module>` present as a directory under any base an install can land in? @param array<string,mixed>|null $env */
    public static function isInstalled(string $module, string $coreRoot, ?array $env = null): bool
    {
        foreach (self::bases($coreRoot, $env) as $base) {
            if (is_dir($base . '/' . $module)) {
                return true;
            }
        }
        return false;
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
        $data = DataDir::modulesDir($env, $coreRoot);
        if ($data !== null && !in_array($data, $bases, true)) {
            $bases[] = $data;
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
