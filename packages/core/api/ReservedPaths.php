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
     * True when any path segment names a FluxFiles-internal directory
     * (`_fluxfiles/` bookkeeping, `_variants/` derivatives), at any depth, with or
     * without a trailing slash.
     *
     * The comparison is deliberately CASE-INSENSITIVE. The storage key is not the
     * whole story: on a case-insensitive filesystem (APFS by default, Windows, most
     * SMB/NFS mounts) a write to `_FLUXFILES/trash.json` passes a case-sensitive
     * guard and then lands on the real `_fluxfiles/trash.json`. That is enough to:
     * - poison the search index and the hash dedup;
     * - forge audit lines;
     * - hijack a sidecar's `uploaded_by`, which assertOwner trusts;
     * - plant a `trash.json` whose `original_key` becomes an attacker-chosen
     *   `move()` source.
     */
    public static function isReservedKey(string $key): bool
    {
        foreach (explode('/', trim($key, '/')) as $seg) {
            // Windows resolves aliases of a name: trailing dots/spaces are dropped
            // (`_fluxfiles.`), `name::$INDEX_ALLOCATION` / `name:stream` reach the same
            // directory, and 8.3 short names (`_FLUXF~1`) do too. Compare the name the
            // filesystem would actually open, so none of them reaches _fluxfiles/.
            $name = rtrim(explode(':', $seg, 2)[0], '. ');
            foreach (self::SYSTEM_DIRS as $reserved) {
                if (strcasecmp($name, $reserved) === 0) {
                    return true;
                }
                if (preg_match('/^([^~.]{1,6})~\d+$/', $name, $m) === 1
                    && strncasecmp($reserved, $m[1], strlen($m[1])) === 0) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * isReservedKey() plus the reserved legacy-sidecar filename shape
     * `{name}.meta.json` (case-folded). That shape is a normal path in the user's
     * namespace, but StorageMetadataHandler treats a legacy sidecar found there as
     * authoritative, `uploaded_by` included, so a forged one would hijack
     * ownership of the real file. FileManager::assertNotSystem() refuses writes
     * to it, and tree walkers (Backup) skip it.
     */
    public static function isReserved(string $key): bool
    {
        return self::isReservedKey($key) || strcasecmp(substr($key, -10), '.meta.json') === 0;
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
