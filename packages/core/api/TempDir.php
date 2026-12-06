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

    /** @var (callable(): ?string)|null */
    private static $lockFactory = null;

    /** Register (or, with null, clear) the host's temp-dir factory: returns an absolute directory. */
    public static function useHost(?callable $dirFactory): void
    {
        self::$factory = $dirFactory;
    }

    /**
     * Register (or, with null, clear) where the host keeps lock files that outlive one
     * request (per-disk metadata write locks, image-transform locks, URL-import slots).
     * The factory returns an absolute directory, or null when the host has none (locks
     * are then skipped, not put somewhere else). The WordPress plugin points this at its
     * protected folder under wp_upload_dir().
     */
    public static function useLockHost(?callable $dirFactory): void
    {
        self::$lockFactory = $dirFactory;
    }

    /** True once a host has registered its lock directory (see useLockHost()). */
    public static function hasLockHost(): bool
    {
        return self::$lockFactory !== null;
    }

    /**
     * Directory for the lock files of $purpose ("locks", "img-locks", "import-slots"):
     * the host's lock directory when one is registered (null if it has none), else
     * $fallback, else path()/fluxfiles-$purpose. Created 0700 on first use; null when it
     * can't be created or written.
     */
    public static function lockDir(string $purpose, ?string $fallback = null): ?string
    {
        if (self::$lockFactory !== null) {
            $root = (self::$lockFactory)();
            if (!is_string($root) || rtrim($root, '/\\') === '') {
                return null;
            }
            $dir = rtrim($root, '/\\') . DIRECTORY_SEPARATOR . $purpose;
        } else {
            $dir = $fallback ?? self::path() . DIRECTORY_SEPARATOR . 'fluxfiles-' . $purpose;
        }
        // Re-check after a failed mkdir(): concurrent workers race to create it.
        return ((is_dir($dir) || @mkdir($dir, 0700, true) || is_dir($dir)) && is_writable($dir)) ? $dir : null;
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
