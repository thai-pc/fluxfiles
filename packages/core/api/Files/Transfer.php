<?php

declare(strict_types=1);

namespace FluxFiles\Files;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- JSON API exceptions: the message travels in the JSON error envelope and is never rendered as HTML

use FluxFiles\ApiException;

/**
 * Rename, move, copy (same-disk and cross-disk), the directory-tree relocation
 * Trash shares, and mkdir. Split out of FileManager unchanged.
 *
 * @internal Not part of the public API: reach it through FileManager.
 */
final class Transfer
{
    private FileContext $ctx;

    private AccessPolicy $access;

    private NamePolicy $names;

    private WriteGuard $guard;

    private MetaSync $metaSync;

    private MediaUrl $media;

    public function __construct(FileContext $ctx, AccessPolicy $access, NamePolicy $names, WriteGuard $guard, MetaSync $metaSync, MediaUrl $media)
    {
        $this->ctx = $ctx;
        $this->access = $access;
        $this->names = $names;
        $this->guard = $guard;
        $this->metaSync = $metaSync;
        $this->media = $media;
    }

    private function assertDisk(string $disk): void
    {
        $this->access->assertDisk($disk);
    }

    private function assertPerm(string $perm): void
    {
        $this->access->assertPerm($perm);
    }

    private function scopedPath(string $path): string
    {
        return $this->access->scopedPath($path);
    }

    private function outKey(string $key): string
    {
        return $this->access->outKey($key);
    }

    private function assertNotSystem(string $scopedPath, string $disk = ''): void
    {
        $this->access->assertNotSystem($scopedPath, $disk);
    }

    private function assertNotHidden(string $scopedPath): void
    {
        $this->access->assertNotHidden($scopedPath);
    }

    private function assertOwner(string $disk, string $scopedPath): void
    {
        $this->access->assertOwner($disk, $scopedPath);
    }

    private function assertOwnsTree(string $disk, string $scopedDir, bool $failClosed = false): void
    {
        $this->access->assertOwnsTree($disk, $scopedDir, $failClosed);
    }

    private function assertNotDiskRoot(string $scopedKey): void
    {
        $this->access->assertNotDiskRoot($scopedKey);
    }

    private function assertNotTenantRoot(string $scopedKey): void
    {
        $this->access->assertNotTenantRoot($scopedKey);
    }

    private function assertNoActiveHold(string $disk, string $scopedPath): void
    {
        $this->access->assertNoActiveHold($disk, $scopedPath);
    }

    private function assertScopedKeyInScope(string $scopedKey): void
    {
        $this->access->assertScopedKeyInScope($scopedKey);
    }

    private function assertRelocationExt(string $scopedFrom, string $scopedTo): void
    {
        $this->names->assertRelocationExt($scopedFrom, $scopedTo);
    }

    private function assertSafeFilename(string $name): void
    {
        $this->names->assertSafeFilename($name);
    }

    private function assertTargetAvailable($fs, string $target): void
    {
        $this->names->assertTargetAvailable($fs, $target);
    }

    private function assertValidName(string $name, bool $checkChars = true): void
    {
        $this->names->assertValidName($name, $checkChars);
    }

    private function quotaCheck(string $disk, int $bytes, int $files): void
    {
        $this->guard->quotaCheck($disk, $bytes, $files);
    }

    private function copyScanNeeds($fs, string $scopedPath): array
    {
        return $this->guard->copyScanNeeds($fs, $scopedPath);
    }

    private function stageScannedCopy($fs, string $scopedPath): ?string
    {
        return $this->guard->stageScannedCopy($fs, $scopedPath);
    }

    private function writeCopyStream($srcFs, string $srcKey, $dstFs, string $dstKey, ?string $scannedTmp, array $config): void
    {
        $this->guard->writeCopyStream($srcFs, $srcKey, $dstFs, $dstKey, $scannedTmp, $config);
    }

    private function purgeVersions(string $disk, string $scopedKey, $fs): void
    {
        $this->metaSync->purgeVersions($disk, $scopedKey, $fs);
    }

    private function moveVersions(string $disk, string $fromKey, string $toKey, $fs): void
    {
        $this->metaSync->moveVersions($disk, $fromKey, $toKey, $fs);
    }

    private function moveVersionsDir(string $disk, string $fromDir, string $toDir, $fs): void
    {
        $this->metaSync->moveVersionsDir($disk, $fromDir, $toDir, $fs);
    }

    private function copyMetadata(string $srcDisk, string $srcKey, string $dstDisk, string $dstKey, bool $sameBytes = true, ?array $srcMeta = null, bool $fresh = false, bool $moved = false): void
    {
        $this->metaSync->copyMetadata($srcDisk, $srcKey, $dstDisk, $dstKey, $sameBytes, $srcMeta, $fresh, $moved);
    }

    private function s3WriteConfig(string $disk, string $key, array $data): array
    {
        return $this->metaSync->s3WriteConfig($disk, $key, $data);
    }

    private function moveMetadata(string $srcDisk, string $srcKey, string $dstDisk, string $dstKey, ?array $srcMeta = null): void
    {
        $this->metaSync->moveMetadata($srcDisk, $srcKey, $dstDisk, $dstKey, $srcMeta);
    }

    private function copyVariants(string $srcDisk, string $srcKey, string $dstDisk, string $dstKey): void
    {
        $this->metaSync->copyVariants($srcDisk, $srcKey, $dstDisk, $dstKey);
    }

    private function moveVariants(string $srcDisk, string $srcKey, string $dstDisk, string $dstKey): void
    {
        $this->metaSync->moveVariants($srcDisk, $srcKey, $dstDisk, $dstKey);
    }

    private function deleteVariants(string $disk, string $key): void
    {
        $this->metaSync->deleteVariants($disk, $key);
    }

    private function deleteWatermarkBackup(string $disk, string $scopedKey, $fs = null): void
    {
        $this->metaSync->deleteWatermarkBackup($disk, $scopedKey, $fs);
    }

    private function moveWatermarkBackup(string $disk, string $from, string $to): void
    {
        $this->metaSync->moveWatermarkBackup($disk, $from, $to);
    }

    private function downloadUrl(string $disk, string $key, ?string $version = null): ?string
    {
        return $this->media->downloadUrl($disk, $key, $version);
    }

    private function moveWatermarkBackupsDir(string $disk, string $fromDir, string $toDir): void
    {
        $this->metaSync->moveWatermarkBackupsDir($disk, $fromDir, $toDir, fn (string $d, $fs, string $f, string $t) => $this->moveDirectoryTree($d, $fs, $f, $t));
    }

    public function rename(string $disk, string $path, string $newName): array
    {
        $this->assertDisk($disk);
        $this->assertPerm('write');

        $scoped = $this->scopedPath($path);
        $this->assertNotSystem($scoped, $disk);
        $this->assertNotHidden($scoped);
        $this->assertOwner($disk, $scoped);
        // Renaming a held path would let it evade holdBlocking()'s path-string
        // match (§6 of the design doc) — blocked as a security requirement, not
        // just a nicety.
        $this->assertNotDiskRoot($scoped);
        // A tenant's own root has no name it may change: renaming it rebuilds the
        // key from dirname(prefix), i.e. OUTSIDE the prefix, which would move the
        // whole tree into a sibling (another tenant's) folder.
        $this->assertNotTenantRoot($scoped);
        $this->assertNoActiveHold($disk, $scoped);

        $newName = trim($newName);
        if ($newName === '') {
            throw new ApiException('New name cannot be empty', 400, 'name_empty');
        }
        // A dot-only name is a path segment, not a name: `..` would resolve the
        // target to the parent directory.
        $this->assertValidName($newName);

        $this->assertSafeFilename($newName);

        $fs = $this->ctx->disks->disk($disk);

        $dir = dirname($scoped);
        $newPath = ($dir !== '.' && $dir !== '') ? $dir . '/' . $newName : $newName;
        // Belt and braces: the target must stay inside the token's scope.
        $this->assertScopedKeyInScope($newPath);
        $this->assertNotSystem($newPath, $disk);
        // show_hidden=false: renaming `.env` → `env.txt` would expose it, and the
        // reverse would hide a file from the token that owns it.
        $this->assertNotHidden($newPath);

        if ($scoped === $newPath) {
            throw new ApiException('New name is the same as current name', 400, 'name_same');
        }

        // Check target doesn't already exist. A case-only rename (Photo.txt ->
        // photo.txt) on a case-insensitive filesystem "finds" the source itself.
        $caseOnly = $this->isCaseOnlyRename($disk, $fs, $scoped, $newPath);
        if (!$caseOnly) {
            $this->assertTargetAvailable($fs, $newPath);
        }

        $isDir = false;
        try {
            $isDir = $fs->directoryExists($scoped);
        } catch (\Throwable $e) {
            // Not a directory
        }

        // For files, the extension is fixed at upload time (it ties the stored
        // MIME, variants and the JWT allowedExt policy to the file). Renaming
        // may only change the base name — never the extension — so a token that
        // can only upload e.g. images cannot rename a.png → a.svg to bypass it.
        // Clean 404 for a missing source (else the adapter's move throws a raw 500).
        if (!$isDir && !$fs->fileExists($scoped)) {
            throw new ApiException('File not found', 404, 'not_found');
        }

        if (!$isDir) {
            $oldExt = strtolower(pathinfo($scoped, PATHINFO_EXTENSION));
            $newExt = strtolower(pathinfo($newName, PATHINFO_EXTENSION));
            if ($oldExt !== $newExt) {
                throw new ApiException(
                    'Changing the file extension is not allowed',
                    400,
                    'ext_changed',
                    ['from' => $oldExt, 'to' => $newExt]
                );
            }
        }

        if ($isDir) {
            $this->assertOwnsTree($disk, $scoped);
            // Relocate the whole subtree — files, `_variants/` (it lives inside
            // the folder) and subdirectories that hold no files at all. This runs
            // before any index bookkeeping so a failure can never leave the folder
            // index describing a directory that is no longer there.
            if ($caseOnly) {
                $tmpPath = $scoped . '.fxcase-' . bin2hex(random_bytes(4));
                $this->moveDirectoryTree($disk, $fs, $scoped, $tmpPath);
                $this->moveDirectoryTree($disk, $fs, $tmpPath, $newPath);
            } else {
                $this->moveDirectoryTree($disk, $fs, $scoped, $newPath);
            }
            // Move metadata for children
            $this->ctx->meta->renameChildren($disk, $scoped, $newPath);
            $this->ctx->meta->renameDirPrefix($disk, $scoped, $newPath);
            // Version history is keyed by scoped path — re-key every child's.
            $this->moveVersionsDir($disk, $scoped, $newPath, $fs);
            $this->moveWatermarkBackupsDir($disk, $scoped, $newPath);
        } else {
            if ($caseOnly) {
                // Via a temp name (a direct rename is refused on some mounts). The
                // sidecar of both spellings is ONE file there, so drop the old
                // record before writing the new one instead of the reverse.
                $tmpPath = $scoped . '.fxcase-' . bin2hex(random_bytes(4));
                $fs->move($scoped, $tmpPath);
                $fs->move($tmpPath, $newPath);
                $caseMeta = $this->ctx->meta->get($disk, $scoped) ?: [];
                $this->ctx->meta->delete($disk, $scoped);
                $this->copyMetadata($disk, $scoped, $disk, $newPath, true, $caseMeta, false, true);
            } else {
                $fs->move($scoped, $newPath);
                // Move metadata
                $this->moveMetadata($disk, $scoped, $disk, $newPath);
            }
            // Move image variants
            $this->moveVariants($disk, $scoped, $disk, $newPath);
            $this->moveWatermarkBackup($disk, $scoped, $newPath);
            // Move version history (Versioning module) with the file
            $this->moveVersions($disk, $scoped, $newPath, $fs);

            $this->ctx->meta->trackParents($disk, $newPath);
        }

        return [
            'key'  => $this->outKey($newPath),
            'name' => $newName,
            'url'  => $isDir ? null : $this->downloadUrl($disk, $newPath),
        ];
    }

    /**
     * True when $newKey differs from $oldKey only by letter case AND both spell the
     * same file (a case-insensitive local filesystem). On a case-sensitive one (or an
     * object store) the "new" name is a different, existing entry and stays a conflict.
     */
    private function isCaseOnlyRename(string $disk, $fs, string $oldKey, string $newKey): bool
    {
        if ($oldKey === $newKey || mb_strtolower($oldKey) !== mb_strtolower($newKey)) {
            return false;
        }
        $cfg = $this->ctx->disks->config($disk);
        if (($cfg['driver'] ?? '') !== 'local' || empty($cfg['root'])) {
            return false;
        }
        $root = rtrim((string) $cfg['root'], '/\\');
        $a = @stat($root . '/' . $oldKey);
        $b = @stat($root . '/' . $newKey);
        return $a !== false && $b !== false && $a['ino'] === $b['ino'] && $a['dev'] === $b['dev'];
    }

    public function move(string $disk, string $from, string $to): array
    {
        $this->assertDisk($disk);
        $this->assertPerm('write');

        $scopedFrom = $this->scopedPath($from);
        $this->assertNotSystem($scopedFrom, $disk);
        $this->assertNotHidden($scopedFrom);
        $this->assertOwner($disk, $scopedFrom);
        // Source-side only — moving a file INTO an existing hold's subtree is
        // fine (§6 of the design doc); only relocating a held path is blocked.
        $this->assertNotDiskRoot($scopedFrom);
        // Same rule as rename(): a tenant's own root is not a relocation source
        // (it used to be refused only incidentally, as move_into_self).
        $this->assertNotTenantRoot($scopedFrom);
        $this->assertNoActiveHold($disk, $scopedFrom);
        $scopedTo   = $this->scopedPath($to);
        $this->guard->relocationTarget($disk, $scopedTo, NamePolicy::leafOf($scopedFrom) !== NamePolicy::leafOf($scopedTo));
        $fs = $this->ctx->disks->disk($disk);
        $this->assertTargetAvailable($fs, $scopedTo);
        $isDir = false;
        try {
            $isDir = $fs->directoryExists($scopedFrom);
        } catch (\Throwable $e) {
            // ignore
        }

        if ($isDir) {
            $this->assertOwnsTree($disk, $scopedFrom);
            $this->moveDirectoryTree($disk, $fs, $scopedFrom, $scopedTo);
        } else {
            $this->assertRelocationExt($scopedFrom, $scopedTo);
            if (!$fs->fileExists($scopedFrom)) {
                throw new ApiException('File not found', 404, 'not_found');
            }
            $fs->move($scopedFrom, $scopedTo);
        }

        // Keep metadata + folder index best-effort in sync
        if ($isDir) {
            $this->ctx->meta->renameChildren($disk, $scopedFrom, $scopedTo);
            $this->ctx->meta->renameDirPrefix($disk, $scopedFrom, $scopedTo);
            $this->moveVersionsDir($disk, $scopedFrom, $scopedTo, $fs);
            $this->moveWatermarkBackupsDir($disk, $scopedFrom, $scopedTo);
        } else {
            $this->moveMetadata($disk, $scopedFrom, $disk, $scopedTo);
            $this->moveVariants($disk, $scopedFrom, $disk, $scopedTo);
            $this->moveWatermarkBackup($disk, $scopedFrom, $scopedTo);
            $this->moveVersions($disk, $scopedFrom, $scopedTo, $fs);
            $this->ctx->meta->trackParents($disk, $scopedTo);
        }

        return ['key' => $this->outKey($scopedTo)];
    }

    public function copy(string $disk, string $from, string $to): array
    {
        $this->assertDisk($disk);
        $this->assertPerm('read');
        $this->assertPerm('write');

        $scopedFrom = $this->scopedPath($from);
        $this->assertNotSystem($scopedFrom, $disk);
        $this->assertNotHidden($scopedFrom);
        $this->assertOwner($disk, $scopedFrom);
        $scopedTo   = $this->scopedPath($to);
        $this->guard->relocationTarget($disk, $scopedTo, NamePolicy::leafOf($scopedFrom) !== NamePolicy::leafOf($scopedTo));
        $fs = $this->ctx->disks->disk($disk);

        // Recursive folder copy isn't supported; without this guard the adapter
        // throws a raw UnableToCopyFile ("the first argument to copy() cannot be
        // a directory") instead of the API envelope.
        try {
            $isDir = $fs->directoryExists($scopedFrom);
        } catch (\Throwable $e) {
            $isDir = false;
        }
        if ($isDir) {
            throw new ApiException('Folders cannot be copied', 400, 'copy_dir_unsupported');
        }

        $this->assertRelocationExt($scopedFrom, $scopedTo);

        if (!$fs->fileExists($scopedFrom)) {
            throw new ApiException('File not found', 404, 'not_found');
        }
        // After the extension rule and the source check, in the same order as
        // crossCopy()/crossMove() (a double violation answers the same code).
        $this->assertTargetAvailable($fs, $scopedTo);

        // Quota/file-count check — same-disk copy() creates a new object just
        // like upload() does, so it must be bounded the same way (crossCopy()
        // already checked this on the destination disk; this closed the gap
        // where repeatedly copying one file in-place bypassed both limits).
        $fileSize = (int) ($fs->fileSize($scopedFrom) ?: 0);
        $this->quotaCheck($disk, $fileSize, 1);

        // Virus/PII scan (paid modules): a copy is a new object — scan before writing.
        // Everything that can throw is built BEFORE the temp file exists, so nothing
        // between staging and writeCopyStream() can leak it.
        // Only build the S3 write config when a scan will run: on the DB backend
        // s3WriteMetadata() reserves a pending object uuid for the target, and an
        // unused reservation makes the copy's row uuid disagree with the header
        // that the plain $fs->copy() path ends up with.
        [$needVirus, $needPii] = $this->copyScanNeeds($fs, $scopedFrom);
        $scanned = null;
        if ($needVirus || $needPii) {
            $srcMeta = $this->ctx->meta->get($disk, $scopedFrom) ?: [];
            $writeConfig = $this->s3WriteConfig($disk, $scopedTo, $srcMeta);
            $scanned = $this->stageScannedCopy($fs, $scopedFrom);
        }
        if ($scanned === null) {
            $fs->copy($scopedFrom, $scopedTo);
        } else {
            // Write from the scanned bytes, not a second read of the source (TOCTOU).
            $this->writeCopyStream($fs, $scopedFrom, $fs, $scopedTo, $scanned, $writeConfig);
        }

        $this->copyMetadata($disk, $scopedFrom, $disk, $scopedTo, true, null, true);
        $this->copyVariants($disk, $scopedFrom, $disk, $scopedTo);
        $this->ctx->meta->trackParents($disk, $scopedTo);

        $this->ctx->quotaManager?->commitMeter(); // the write succeeded: refresh the meter cache from this check
        return ['key' => $this->outKey($scopedTo)];
    }

    /** Folders cannot cross disks; without this a folder answered 404 "File not found". */
    private function assertNotCrossDiskFolder($srcFs, string $scopedSrc): void
    {
        $isDir = false;
        try { $isDir = $srcFs->directoryExists($scopedSrc); } catch (\Throwable $e) { /* not a dir */ }
        if ($isDir) {
            throw new ApiException('Folders cannot be moved or copied to another disk', 400, 'cross_disk_dir_unsupported');
        }
    }

    public function crossCopy(string $srcDisk, string $srcPath, string $dstDisk, string $dstPath): array
    {
        $this->assertDisk($srcDisk);
        $this->assertDisk($dstDisk);
        $this->assertPerm('read');
        $this->assertPerm('write');

        if ($srcDisk === $dstDisk) {
            return $this->copy($srcDisk, $srcPath, $dstPath);
        }

        $scopedSrc = $this->scopedPath($srcPath);
        $this->assertNotSystem($scopedSrc, $srcDisk);
        $this->assertNotHidden($scopedSrc);
        $this->assertOwner($srcDisk, $scopedSrc);
        $scopedDst = $this->scopedPath($dstPath);
        $this->guard->relocationTarget($dstDisk, $scopedDst, NamePolicy::leafOf($scopedSrc) !== NamePolicy::leafOf($scopedDst));
        $this->assertRelocationExt($scopedSrc, $scopedDst);

        $srcFs = $this->ctx->disks->disk($srcDisk);
        $dstFs = $this->ctx->disks->disk($dstDisk);

        $this->assertNotCrossDiskFolder($srcFs, $scopedSrc);
        // Clean 404 for a missing source (else readStream throws a raw 500).
        if (!$srcFs->fileExists($scopedSrc)) {
            throw new ApiException('File not found', 404, 'not_found');
        }
        // Don't silently clobber an existing destination — match same-disk copy()
        // (409 name_exists), so cross-disk can't overwrite another user's file either.
        $this->assertTargetAvailable($dstFs, $scopedDst);

        // Quota check on destination
        $fileSize = (int) $srcFs->fileSize($scopedSrc);
        $this->quotaCheck($dstDisk, $fileSize, 1);

        // Virus/PII scan (paid modules) BEFORE the bytes reach the destination: the
        // source disk may be unscanned, so this is the only gate.
        // Stream the file across disks; an S3 destination gets the source's headers in the PUT.
        // With a scanner wired the bytes come from the scanned temp file (TOCTOU).
        // Meta/config are built before staging so a throw can't leak the temp file.
        $srcMeta = $this->ctx->meta->get($srcDisk, $scopedSrc) ?: [];
        $writeConfig = $this->s3WriteConfig($dstDisk, $scopedDst, $srcMeta);
        $scanned = $this->stageScannedCopy($srcFs, $scopedSrc);
        $this->writeCopyStream($srcFs, $scopedSrc, $dstFs, $scopedDst, $scanned, $writeConfig);

        $this->copyMetadata($srcDisk, $scopedSrc, $dstDisk, $scopedDst, true, $srcMeta, true);
        $this->copyVariants($srcDisk, $scopedSrc, $dstDisk, $scopedDst);
        $this->ctx->meta->trackParents($dstDisk, $scopedDst);

        $this->ctx->quotaManager?->commitMeter(); // the write succeeded: refresh the meter cache from this check
        return [
            'key'      => $this->outKey($scopedDst),
            'url'      => $this->downloadUrl($dstDisk, $scopedDst),
            'src_disk' => $srcDisk,
            'dst_disk' => $dstDisk,
        ];
    }

    public function crossMove(string $srcDisk, string $srcPath, string $dstDisk, string $dstPath): array
    {
        $this->assertDisk($srcDisk);
        $this->assertDisk($dstDisk);
        $this->assertPerm('write');
        $this->assertPerm('delete');

        if ($srcDisk === $dstDisk) {
            return $this->move($srcDisk, $srcPath, $dstPath);
        }

        $scopedSrc = $this->scopedPath($srcPath);
        $this->assertNotSystem($scopedSrc, $srcDisk);
        $this->assertNotHidden($scopedSrc);
        $this->assertOwner($srcDisk, $scopedSrc);
        // Source-side only, same as move() above.
        $this->assertNotDiskRoot($scopedSrc);
        $this->assertNoActiveHold($srcDisk, $scopedSrc);
        $scopedDst = $this->scopedPath($dstPath);
        $this->guard->relocationTarget($dstDisk, $scopedDst, NamePolicy::leafOf($scopedSrc) !== NamePolicy::leafOf($scopedDst));
        $this->assertRelocationExt($scopedSrc, $scopedDst);

        $srcFs = $this->ctx->disks->disk($srcDisk);
        $dstFs = $this->ctx->disks->disk($dstDisk);

        $this->assertNotCrossDiskFolder($srcFs, $scopedSrc);
        // Clean 404 for a missing source; don't silently clobber the destination.
        if (!$srcFs->fileExists($scopedSrc)) {
            throw new ApiException('File not found', 404, 'not_found');
        }
        $this->assertTargetAvailable($dstFs, $scopedDst);

        // Quota check on destination — crossCopy() already does this; crossMove()
        // writes the same way (writeStream to $dstFs) and must be bounded the
        // same way, since QuotaManager enforces maxStorageMb per-disk, not
        // globally, so moving in from an unconstrained disk must still respect
        // the destination's cap.
        $fileSize = (int) $srcFs->fileSize($scopedSrc);
        $this->quotaCheck($dstDisk, $fileSize, 1);

        // Virus/PII scan (paid modules) before the bytes enter the destination disk.
        // Written from the scanned temp file (TOCTOU); the source is deleted below
        // only after this write succeeded. Meta/config first so a throw can't leak the temp.
        $srcMeta = $this->ctx->meta->get($srcDisk, $scopedSrc) ?: [];
        $writeConfig = $this->s3WriteConfig($dstDisk, $scopedDst, $srcMeta);
        $scanned = $this->stageScannedCopy($srcFs, $scopedSrc);
        $this->writeCopyStream($srcFs, $scopedSrc, $dstFs, $scopedDst, $scanned, $writeConfig);

        $this->moveMetadata($srcDisk, $scopedSrc, $dstDisk, $scopedDst, $srcMeta);
        $this->moveVariants($srcDisk, $scopedSrc, $dstDisk, $scopedDst);
        $srcFs->delete($scopedSrc);
        // moveVariants() skips cross-disk when a scanner is wired — drop the source's
        // variants + watermark backup so they don't outlive the file.
        $this->deleteVariants($srcDisk, $scopedSrc);
        $this->deleteWatermarkBackup($srcDisk, $scopedSrc);
        // Version history is per-disk (it lives under the SOURCE disk's
        // `_fluxfiles/versions/`), so it can't follow the file across disks —
        // and left behind it would be orphaned there, or silently re-attach to
        // an unrelated file later created at the same source key.
        $this->purgeVersions($srcDisk, $scopedSrc, $srcFs);

        $this->ctx->meta->trackParents($dstDisk, $scopedDst);

        $this->ctx->quotaManager?->commitMeter(); // the write succeeded: refresh the meter cache from this check
        return [
            'key'      => $this->outKey($scopedDst),
            'url'      => $this->downloadUrl($dstDisk, $scopedDst),
            'src_disk' => $srcDisk,
            'dst_disk' => $dstDisk,
        ];
    }

    /**
     * Relocate a whole directory subtree, empty subdirectories included.
     *
     * Local and SFTP expose real directories, so one adapter move() is a rename
     * syscall: atomic, and it carries every child along — files, `_variants/`,
     * and folders that hold no files at all. Object stores (S3/R2) have no
     * directories: there move() is CopyObject+delete on a single key and throws
     * for a prefix, so the tree is walked instead — directory markers are
     * recreated at the destination *before* the files move, which is what keeps
     * a file-less folder from disappearing.
     *
     * The source is only dropped once the destination genuinely exists, so a
     * failed relocation can never leave the caller with neither.
     */
    public function moveDirectoryTree(string $disk, $fs, string $from, string $to): void
    {
        $from = rtrim($from, '/');
        $to   = rtrim($to, '/');

        // Moving a folder inside its own subtree would have the walk below drop
        // the source *and* the destination it just wrote into. Local/SFTP fail
        // this at the rename syscall, but only with a raw 500 — guard both.
        if ($to === $from || str_starts_with($to . '/', $from . '/')) {
            throw new ApiException('Cannot move a folder into itself', 400, 'move_into_self');
        }

        if ($this->hasRealDirectories($disk)) {
            $fs->move($from, $to);
            return;
        }

        // Collect first so moving objects doesn't disturb the recursive listing.
        $prefix = $from . '/';
        $dirs   = [];
        $files  = [];
        foreach ($fs->listContents($from, true) as $item) {
            $rel = substr($item->path(), strlen($prefix));
            if ($rel === '' || $rel === false) {
                continue;
            }
            if ($item->isFile()) {
                $files[] = $rel;
            } else {
                $dirs[] = $rel;
            }
        }

        // The destination must exist even when nothing is moved into it.
        $fs->createDirectory($to);
        foreach ($dirs as $rel) {
            try {
                $fs->createDirectory($to . '/' . $rel);
            } catch (\Throwable $e) {
                // Markers are best effort — a prefix holding files is recreated
                // implicitly by the moves below.
            }
        }
        foreach ($files as $rel) {
            $fs->move($prefix . $rel, $to . '/' . $rel);
        }

        if (!$fs->directoryExists($to)) {
            throw new ApiException('Folder could not be relocated', 500, 'move_failed');
        }
        try {
            $fs->deleteDirectory($from);
        } catch (\Throwable $e) {
            // Destination is in place; a leftover source marker is harmless.
        }
    }

    /**
     * True when the disk's driver has real directories, so a single move()
     * renames the whole subtree. Object stores (s3/r2) don't — anything not
     * known to have them takes the safe per-object walk.
     */
    private function hasRealDirectories(string $disk): bool
    {
        $driver = $this->ctx->disks->config($disk)['driver'] ?? 'local';
        return $driver === 'local' || $driver === 'sftp';
    }

    public function mkdir(string $disk, string $path): array
    {
        $this->assertDisk($disk);
        $this->assertPerm('write');

        // Every segment the caller typed follows the shared name rule (a newline in a
        // name used to reach Flysystem and surface as a 500).
        foreach (explode('/', str_replace('\\', '/', $path)) as $segment) {
            if ($segment !== '' && $segment !== '.' && $segment !== '..') {
                $this->assertValidName($segment);
            }
        }
        $scoped = $this->scopedPath($path);
        $this->assertNotSystem($scoped, $disk);
        $this->assertNotHidden($scoped);   // as upload's validateUserPath() does
        $fs = $this->ctx->disks->disk($disk);

        // Refuse to "create" a folder that already exists (as a folder OR a file
        // with that name). Flysystem's createDirectory is idempotent and would
        // silently 200, so without this an existing folder looks freshly created —
        // the OS (Finder/Explorer) reports a conflict here, and so should we.
        if ($fs->directoryExists($scoped) || $fs->fileExists($scoped)) {
            throw new ApiException('A folder with this name already exists', 409, 'folder_exists', ['name' => basename($scoped)]);
        }

        $fs->createDirectory($scoped);

        $this->ctx->meta->trackDir($disk, $scoped);
        $this->ctx->meta->trackParents($disk, $scoped);

        return ['created' => true];
    }
}
