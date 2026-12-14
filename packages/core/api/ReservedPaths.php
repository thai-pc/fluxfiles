<?php

declare(strict_types=1);

namespace FluxFiles;

/**
 * The reserved-path rule: which storage keys are FluxFiles-internal and must never
 * be listed, indexed, searched or written by a user. This is its single home
 * (docs/design/METADATA-CAPABILITIES-DESIGN.md §3). FileManager, both metadata
 * backends, QuotaManager and ExistingFileIndexer all call it. Writing the rule out
 * more than once is how earlier copies ended up case-sensitive.
 */
final class ReservedPaths
{
    /** Internal directories that must never be exposed or modified by users. */
    public const SYSTEM_DIRS = ['_fluxfiles', '_variants'];

    private function __construct()
    {
    }

    /**
     * Code points a filesystem may leave out when it looks a name up: the Unicode
     * Default_Ignorable set (ext4/f2fs casefold), which contains HFS+'s list.
     */
    private const IGNORABLE = '/[\x{00AD}\x{034F}\x{061C}\x{115F}\x{1160}\x{17B4}\x{17B5}\x{180B}-\x{180F}'
        . '\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{206F}\x{3164}\x{FE00}-\x{FE0F}\x{F000}\x{FEFF}\x{FFA0}'
        . '\x{FFF0}-\x{FFF8}\x{1BCA0}-\x{1BCA3}\x{1D173}-\x{1D17A}\x{E0000}-\x{E0FFF}]/u';

    /**
     * $name as a case-insensitive filesystem compares it: ignorable code points
     * dropped, then Unicode FULL case folding (APFS and friends fold more than
     * ASCII, and a letter can fold to more than one). U+0131 is added because
     * NTFS upcases it to "I". For comparisons only, never to build a storage key.
     *
     * Normalisation (NFC/NFD) needs no step: the only other code points that are
     * canonically equivalent to an ASCII letter are folded to it anyway, and no
     * supported filesystem applies the compatibility (NFKC) mappings.
     */
    public static function fold(string $name): string
    {
        if (preg_match('/[\x80-\xFF]/', $name) !== 1) {
            return strtolower($name);
        }
        // Dot-piece by dot-piece, so a byte that is not UTF-8 cannot keep the rest of
        // the name from folding, or take the "." after it along.
        return implode('.', array_map(static function (string $piece): string {
            if (!mb_check_encoding($piece, 'UTF-8')) {
                return strtolower($piece);
            }
            $piece = mb_convert_case((string) preg_replace(self::IGNORABLE, '', $piece), MB_CASE_FOLD, 'UTF-8');
            return str_replace("\u{0131}", 'i', $piece);
        }, explode('.', $name)));
    }

    /**
     * The folded name the filesystem would actually open for one path segment:
     * Windows drops trailing dots/spaces, and `name::$INDEX_ALLOCATION` /
     * `name:stream` reach the same entry.
     */
    public static function canonicalName(string $segment): string
    {
        return rtrim(explode(':', self::fold($segment), 2)[0], '. ');
    }

    /**
     * True when any path segment names a FluxFiles-internal directory
     * (`_fluxfiles/` bookkeeping, `_variants/` derivatives), at any depth, with or
     * without a trailing slash.
     *
     * The comparison is deliberately lenient (see canonicalName()). The storage key
     * is not the whole story: on a case-insensitive filesystem (APFS by default,
     * Windows, most SMB/NFS mounts) a write to `_FLUXFILES/trash.json` passes a
     * case-sensitive guard and then lands on the real `_fluxfiles/trash.json`.
     * That is enough to:
     * - poison the search index and the hash dedup;
     * - forge audit lines;
     * - hijack a sidecar's `uploaded_by`, which assertOwner trusts;
     * - plant a `trash.json` whose `original_key` becomes an attacker-chosen
     *   `move()` source.
     */
    public static function isReservedKey(string $key): bool
    {
        // "\" too: Flysystem turns it into "/" before it touches the storage.
        foreach (explode('/', trim(str_replace('\\', '/', $key), '/')) as $seg) {
            $name = self::canonicalName($seg);
            if (in_array($name, self::SYSTEM_DIRS, true)) {
                return true;
            }
            foreach (self::SYSTEM_DIRS as $reserved) {
                // NTFS 8.3 short names: `_FLUXF~1`, and the hashed `_F1A2B~1` form
                // Windows uses after several collisions.
                if (preg_match('/^([^~.]{1,6})~\d+$/', $name, $m) === 1 && str_starts_with($reserved, $m[1])) {
                    return true;
                }
                if (preg_match('/^(_[a-z])[0-9a-f]{4}~\d+$/', $name, $m) === 1 && str_starts_with($reserved, $m[1])) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * isReservedKey() plus the reserved legacy-sidecar filename shape
     * `{name}.meta.json` (folded the same way). That shape is a normal path in the
     * user's namespace, but StorageMetadataHandler treats a legacy sidecar found
     * there as authoritative, `uploaded_by` included, so a forged one would hijack
     * ownership of the real file. FileManager::assertNotSystem() refuses writes
     * to it, and tree walkers (Backup) skip it.
     */
    public static function isReserved(string $key): bool
    {
        if (self::isReservedKey($key)) {
            return true;
        }
        $slash = strrpos($key, '/');
        $leaf = $slash === false ? $key : substr($key, $slash + 1);
        return str_ends_with(self::fold($leaf), '.meta.json')
            || str_ends_with(self::canonicalName($leaf), '.meta.json');
    }

    /**
     * True when $key is one of the files a host adapter wrote into the disk root
     * to protect it: disk config `hidden_files` (e.g. the WordPress plugin's
     * `.htaccess` / `index.php`) or UploadRootGuard's own files. Exact,
     * case-sensitive match on the DISK-relative key, so a same-named file in any
     * subfolder (or under a tenant prefix) is a normal user file and stays visible.
     *
     * @param array<string,mixed> $diskConfig
     */
    public static function isGuardKey(array $diskConfig, string $key): bool
    {
        if (UploadRootGuard::isRootGuardKey($diskConfig, $key)) {
            return true;
        }
        $names = $diskConfig['hidden_files'] ?? null;
        return is_array($names) && $names !== [] && in_array(trim($key, '/'), $names, true);
    }
}
