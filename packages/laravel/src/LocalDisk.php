<?php

declare(strict_types=1);

namespace FluxFiles\Laravel;

use FluxFiles\FileManager;

/**
 * Where the `local` disk lives when the config doesn't say (`root`/`url` null),
 * and which of its files the app may hand out publicly. Pure functions.
 *
 * The root used to default to storage/app/public/fluxfiles/uploads, which
 * `storage:link` makes web-served: `_fluxfiles/` (audit log, index, trash) was
 * then downloadable on every server that ignores .htaccess. A new install now
 * keeps the root outside the web root and serves files through
 * {@see Http\Controllers\PublicMediaController}; an install that already has the
 * old directory keeps it, so nothing moves and no file URL changes.
 */
final class LocalDisk
{
    /** URL (and route) of the files of a disk on the default private root. */
    public const MEDIA_URL = '/fluxfiles-media';

    /** URL of the old web-served root; also the default beside FLUXFILES_LOCAL_ROOT. */
    public const LINKED_URL = '/storage/fluxfiles/uploads';

    /** @return array<string,mixed> `config('fluxfiles.disks')` with the defaults filled in. */
    public static function disks(): array
    {
        return self::resolve((array) config('fluxfiles.disks', []), storage_path());
    }

    /**
     * Resolved when read, never written back into the config: `config:cache` would
     * freeze the answer of the machine that built the cache.
     *
     * @param array<string,mixed> $disks
     * @return array<string,mixed>
     */
    public static function resolve(array $disks, string $storagePath): array
    {
        $cfg = $disks['local'] ?? null;
        if (!is_array($cfg) || ($cfg['driver'] ?? 'local') !== 'local') {
            return $disks;
        }
        $url = (string) ($cfg['url'] ?? '');
        if ((string) ($cfg['root'] ?? '') === '') {
            $private = $storagePath . '/app/fluxfiles/uploads';
            $linked  = $storagePath . '/app/public/fluxfiles/uploads';
            $keep    = !is_dir($private) && is_dir($linked);
            $cfg['root'] = $keep ? $linked : $private;
            $url = $url !== '' ? $url : ($keep ? self::LINKED_URL : self::MEDIA_URL);
        }
        $cfg['url']     = $url !== '' ? $url : self::LINKED_URL;
        $disks['local'] = $cfg;
        return $disks;
    }

    /**
     * The absolute path of $path when the public media route may serve it, else
     * null: never `_fluxfiles/`, a dotfile, or anything resolving outside the root,
     * and nothing at all unless the disk publishes its files under MEDIA_URL.
     *
     * @param array<string,mixed> $cfg a resolved disk config
     */
    public static function publicFile(array $cfg, string $path): ?string
    {
        if (($cfg['driver'] ?? 'local') !== 'local' || !empty($cfg['private'])
            || rtrim((string) ($cfg['url'] ?? ''), '/') !== self::MEDIA_URL
            || str_contains($path, "\0") || str_contains($path, '\\') || !self::isPublicKey($path)) {
            return null;
        }
        $root = realpath((string) ($cfg['root'] ?? ''));
        if ($root === false) {
            return null;
        }
        $file = realpath($root . '/' . $path);
        if ($file === false || !is_file($file) || !str_starts_with($file, $root . DIRECTORY_SEPARATOR)) {
            return null;
        }
        // Again on the resolved name: a symlink inside the root may point at bookkeeping.
        $rel = str_replace(DIRECTORY_SEPARATOR, '/', substr($file, strlen($root) + 1));
        return self::isPublicKey($rel) ? $file : null;
    }

    private static function isPublicKey(string $key): bool
    {
        $segments = explode('/', $key);
        foreach ($segments as $seg) {
            if ($seg === '' || $seg[0] === '.') {
                return false;
            }
        }
        // `_variants/` (thumbnails) is public like the files it was made from.
        return !FileManager::isReservedKey(implode('/', array_diff($segments, ['_variants'])));
    }
}
