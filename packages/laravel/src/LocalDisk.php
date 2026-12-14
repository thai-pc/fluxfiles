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

    /** Code points a filesystem may leave out when it looks a name up (Unicode Default_Ignorable). */
    private const IGNORABLE = '/[\x{00AD}\x{034F}\x{061C}\x{115F}\x{1160}\x{17B4}\x{17B5}\x{180B}-\x{180F}'
        . '\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{206F}\x{3164}\x{FE00}-\x{FE0F}\x{F000}\x{FEFF}\x{FFA0}'
        . '\x{FFF0}-\x{FFF8}\x{1BCA0}-\x{1BCA3}\x{1D173}-\x{1D17A}\x{E0000}-\x{E0FFF}]/u';

    /** @return array<string,mixed> `config('fluxfiles.disks')` with the defaults filled in. */
    public static function disks(): array
    {
        return self::resolve((array) config('fluxfiles.disks', []), storage_path());
    }

    /**
     * Resolved when read, never written back into the config: `config:cache` would
     * freeze the answer of the machine that built the cache.
     *
     * The old directory stays in use while the new one holds no file: an empty new
     * directory (created by a request while storage was not restored or mounted yet,
     * or by a deploy recipe) must not hide an existing install's files.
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
            [$private, $linked] = self::defaultRoots($storagePath);
            $keep = is_dir($linked) && !self::hasUserFiles($private)
                && (!is_dir($private) || self::hasUserFiles($linked));
            $cfg['root'] = $keep ? $linked : $private;
            $url = $url !== '' ? $url : ($keep ? self::LINKED_URL : self::MEDIA_URL);
        }
        $cfg['url']     = $url !== '' ? $url : self::LINKED_URL;
        $disks['local'] = $cfg;
        return $disks;
    }

    /** @return array{0:string,1:string} the default root outside the web root, and the old one */
    public static function defaultRoots(string $storagePath): array
    {
        return [$storagePath . '/app/fluxfiles/uploads', $storagePath . '/app/public/fluxfiles/uploads'];
    }

    /**
     * Whether $dir holds a file of the user's: `_fluxfiles/` and dotfiles (`.htaccess`,
     * `.gitignore`) don't count. Stops at the first one found.
     */
    public static function hasUserFiles(string $dir): bool
    {
        $handle = is_dir($dir) ? @opendir($dir) : false;
        if ($handle === false) {
            return false;
        }
        $found = false;
        while (!$found && ($name = readdir($handle)) !== false) {
            if ($name[0] === '.' || $name === '_fluxfiles') {
                continue;
            }
            $path  = $dir . '/' . $name;
            $found = is_link($path) || is_file($path) || self::hasUserFiles($path);
        }
        closedir($handle);
        return $found;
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
        $names = [];
        foreach (explode('/', $key) as $seg) {
            $name = self::canonicalName($seg);
            if ($seg === '' || $seg[0] === '.' || ($name !== '' && $name[0] === '.')) {
                return false;
            }
            // `_variants/` (thumbnails) is public like the files it was made from.
            if ($name === '_variants') {
                continue;
            }
            // The hashed NTFS short name of a reserved folder (`_F1A2B~1`).
            if (preg_match('/^_[a-z][0-9a-f]{4}~\d+$/', $name) === 1) {
                return false;
            }
            $names[] = $name;
        }
        return !FileManager::isReservedKey(implode('/', $names));
    }

    /**
     * $segment as a case-insensitive filesystem would open it: ignorable code points
     * dropped, Unicode full case folding, no `:stream` suffix, no trailing dot or space.
     * Done here and not left to core: the declared core floor matches less strictly.
     * For comparisons only.
     */
    private static function canonicalName(string $segment): string
    {
        $pieces = array_map(static function (string $piece): string {
            if (!mb_check_encoding($piece, 'UTF-8')) {
                return strtolower($piece);
            }
            $piece = mb_convert_case((string) preg_replace(self::IGNORABLE, '', $piece), MB_CASE_FOLD, 'UTF-8');
            return str_replace("\u{0131}", 'i', $piece); // NTFS upcases dotless i to "I"
        }, explode('.', $segment));
        return rtrim(explode(':', implode('.', $pieces), 2)[0], '. ');
    }
}
