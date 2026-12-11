<?php

declare(strict_types=1);

namespace FluxFiles;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- JSON API exception: the message travels in the JSON error envelope and is never rendered as HTML
// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- operator configuration read from the environment (not user input); core is a WordPress-independent library

/**
 * Refuses to run the standalone app when its data would live inside Composer's `vendor/`.
 *
 * Installed with `composer require fluxfiles/fluxfiles`, core sits at
 * `<project>/vendor/fluxfiles/fluxfiles`, and its defaults (the `local` disk root
 * `storage/uploads` and the runtime-state dir `storage/`) resolve inside that package.
 * Composer replaces the package directory on every version change, so the next
 * `composer update` deleted every file, the `_fluxfiles/` bookkeeping (index, trash,
 * metadata sidecars) and the audit log, without a warning.
 *
 * Refusing (rather than silently picking a new default outside vendor/) is deliberate: an
 * install that already keeps files in vendor/ would otherwise start on an empty library
 * while its old files wait to be deleted by the next update. The operator moves them and
 * sets FLUXFILES_STORAGE_PATH / FLUXFILES_LOCAL_ROOT, once.
 *
 * Only a Composer dependency is checked. A git clone, release zip, Docker image or the
 * monorepo own their `storage/`, and the Laravel/WordPress adapters never run the
 * standalone entry points (WordPress is skipped explicitly).
 */
final class VendorStorageGuard
{
    /**
     * Composer's vendor directory when core runs as a dependency
     * (`<vendor>/<vendor-name>/<package>`, the vendor dir holding `autoload.php` and
     * `composer/`, the same layout autoload.php looks for), else null.
     */
    public static function vendorDir(?string $coreRoot = null): ?string
    {
        if (defined('ABSPATH')) {
            return null;
        }
        $coreRoot = rtrim($coreRoot ?? dirname(__DIR__), '/\\');
        $vendor = realpath($coreRoot . '/../..');
        if ($vendor === false || !is_file($vendor . '/autoload.php') || !is_dir($vendor . '/composer')) {
            return null;
        }
        return $vendor;
    }

    /**
     * Every data location that resolves inside the vendor dir, as `label => path`: the
     * runtime-state dir and the root of each `local` disk. Empty when core is not a
     * Composer dependency or everything already lives outside vendor/.
     *
     * @param array<string,array<string,mixed>> $diskConfigs DiskConfig::load()
     * @param array<string,mixed>|null $env defaults to $_ENV
     * @return array<string,string>
     */
    public static function problems(array $diskConfigs, ?array $env = null, ?string $coreRoot = null): array
    {
        $coreRoot = rtrim($coreRoot ?? dirname(__DIR__), '/\\');
        $vendor = self::vendorDir($coreRoot);
        if ($vendor === null) {
            return [];
        }
        $env = $env ?? $_ENV;
        $found = [];
        $storage = trim((string) ($env['FLUXFILES_STORAGE_PATH'] ?? ''));
        $storage = $storage !== '' ? $storage : $coreRoot . '/storage';
        if (self::isInside($storage, $vendor)) {
            $found['FLUXFILES_STORAGE_PATH'] = $storage;
        }
        foreach ($diskConfigs as $name => $cfg) {
            if (!is_array($cfg) || ($cfg['driver'] ?? '') !== 'local') {
                continue;
            }
            $root = (string) ($cfg['root'] ?? '');
            $root = $root !== '' ? $root : $coreRoot . '/storage/uploads';
            if (self::isInside($root, $vendor)) {
                $found[$name === 'local' ? 'FLUXFILES_LOCAL_ROOT' : "disk '{$name}' root"] = $root;
            }
        }
        return $found;
    }

    /**
     * Operator-facing explanation (names the paths, so CLI and server log only).
     *
     * @param array<string,string> $problems problems()
     */
    public static function message(array $problems): string
    {
        $lines = ['FluxFiles refuses to start: its data would be stored inside Composer\'s vendor/ directory,'
            . ' which `composer require`/`composer update` replaces (every file, the trash, metadata and the audit log would be deleted).'];
        foreach ($problems as $label => $path) {
            $lines[] = "  {$label} resolves to {$path}";
        }
        $lines[] = 'Fix: set FLUXFILES_STORAGE_PATH and FLUXFILES_LOCAL_ROOT to absolute directories outside vendor/'
            . ' (e.g. <project>/storage/fluxfiles and <project>/storage/fluxfiles/uploads).'
            . ' If files were already uploaded, move the old storage/uploads contents (including _fluxfiles/) there first.';
        return implode("\n", $lines);
    }

    /**
     * Throw a 500 `storage_inside_vendor` when problems() is not empty. The HTTP message
     * names no path; the detail goes to the server log.
     *
     * @param array<string,array<string,mixed>> $diskConfigs
     * @param array<string,mixed>|null $env
     */
    public static function assertSafe(array $diskConfigs, ?array $env = null, ?string $coreRoot = null): void
    {
        $problems = self::problems($diskConfigs, $env, $coreRoot);
        if ($problems === []) {
            return;
        }
        Log::warn('[fluxfiles] ' . str_replace("\n", ' ', self::message($problems)));
        throw new ApiException(
            'FluxFiles storage is inside vendor/ and would be deleted by composer update; set FLUXFILES_STORAGE_PATH and FLUXFILES_LOCAL_ROOT outside vendor/',
            500,
            'storage_inside_vendor'
        );
    }

    /**
     * Does $path (which need not exist yet) resolve to $dir or below it? The deepest existing
     * ancestor is realpath()ed so symlinks and `..` count; the rest is normalised lexically.
     * Compared case-insensitively: on APFS/NTFS `Vendor/` is the same directory.
     */
    public static function isInside(string $path, string $dir): bool
    {
        $resolvedDir = realpath($dir);
        $resolved = self::resolve($path);
        if ($resolvedDir === false || $resolved === null) {
            return false;
        }
        $resolvedDir = rtrim($resolvedDir, '/\\');
        return strcasecmp($resolved, $resolvedDir) === 0
            || strncasecmp($resolved, $resolvedDir . DIRECTORY_SEPARATOR, strlen($resolvedDir) + 1) === 0;
    }

    private static function resolve(string $path): ?string
    {
        $path = str_replace('\\', '/', $path);
        if ($path === '') {
            return null;
        }
        $isAbsolute = $path[0] === '/' || preg_match('~^[A-Za-z]:/~', $path) === 1;
        if (!$isAbsolute) {
            $cwd = getcwd();
            if ($cwd === false) {
                return null;
            }
            $path = str_replace('\\', '/', $cwd) . '/' . $path;
        }
        $tail = [];
        $current = rtrim($path, '/');
        while (($real = realpath($current === '' ? '/' : $current)) === false) {
            $parent = dirname($current);
            if ($parent === $current) {
                return null;
            }
            array_unshift($tail, basename($current));
            $current = $parent;
        }
        $parts = explode('/', trim(str_replace('\\', '/', $real), '/'));
        foreach ($tail as $seg) {
            if ($seg === '' || $seg === '.') {
                continue;
            }
            if ($seg === '..') {
                array_pop($parts);
                continue;
            }
            $parts[] = $seg;
        }
        $prefix = preg_match('~^[A-Za-z]:~', $real) === 1 ? '' : '/';
        return str_replace('/', DIRECTORY_SEPARATOR, $prefix . implode('/', $parts));
    }
}
