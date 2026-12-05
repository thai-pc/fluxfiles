<?php

declare(strict_types=1);

namespace FluxFiles;

/**
 * The one place core asks "where may I put scratch files?". Standalone that is the
 * system temp dir; a host (the WordPress plugin) may register its own directory
 * (get_temp_dir()) with useHost(), so core never reaches for the PHP-level default
 * itself.
 */
final class TempDir
{
    /** @var (callable(): string)|null */
    private static $factory = null;

    /** Register (or, with null, clear) the host's temp-dir factory: returns an absolute directory. */
    public static function useHost(?callable $dirFactory): void
    {
        self::$factory = $dirFactory;
    }

    public static function path(): string
    {
        if (self::$factory !== null) {
            $dir = (self::$factory)();
            if (is_string($dir) && rtrim($dir, '/\\') !== '') {
                return rtrim($dir, '/\\');
            }
        }
        $sys = sys_get_temp_dir();
        return rtrim($sys, '/\\') !== '' ? rtrim($sys, '/\\') : $sys;
    }

    /** A fresh, empty, 0600 temp file in path(), or false. Same contract as tempnam(). */
    public static function file(string $prefix): string|false
    {
        return tempnam(self::path(), $prefix);
    }
}
