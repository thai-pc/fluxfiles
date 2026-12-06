<?php

declare(strict_types=1);

namespace FluxFiles;

/**
 * The WordPress build's replacement for core's TempDir (scripts/build-wordpress.sh copies
 * it over api/TempDir.php). Same public API; directories are created and checked with
 * WordPress's own wp_mkdir_p() / wp_is_writable(). The plugin registers its hosts at boot:
 * get_temp_dir() for scratch files and <storage>/locks under wp_upload_dir() for locks.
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

    /** Register (or, with null, clear) the host's lock directory factory (null: no locks). */
    public static function useLockHost(?callable $dirFactory): void
    {
        self::$lockFactory = $dirFactory;
    }

    /** True once a host has registered its lock directory. */
    public static function hasLockHost(): bool
    {
        return self::$lockFactory !== null;
    }

    /**
     * Directory for the lock files of $purpose under the host's lock directory, or null
     * when there is none or it can't be created or written. $fallback is used only before
     * the plugin has registered its host (it always does at load).
     */
    public static function lockDir(string $purpose, ?string $fallback = null): ?string
    {
        if (self::$lockFactory !== null) {
            $root = (self::$lockFactory)();
            if (!is_string($root) || untrailingslashit($root) === '') {
                return null;
            }
            $dir = untrailingslashit($root) . '/' . $purpose;
        } else {
            $dir = $fallback ?? self::path() . '/fluxfiles-' . $purpose;
        }
        return (wp_mkdir_p($dir) && wp_is_writable($dir)) ? $dir : null;
    }

    public static function path(): string
    {
        if (self::$factory !== null) {
            $dir = (self::$factory)();
            if (is_string($dir) && untrailingslashit($dir) !== '') {
                return untrailingslashit($dir);
            }
        }
        return untrailingslashit(get_temp_dir());
    }

    /** A fresh, empty temp file in path(), or false. Same contract as tempnam(). */
    public static function file(string $prefix): string|false
    {
        return tempnam(self::path(), $prefix);
    }
}
