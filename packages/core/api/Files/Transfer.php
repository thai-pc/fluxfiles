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

    private function moveWatermarkBackupsDir(string $disk, string $fromDir, string $toDir): void
    {
        $this->metaSync->moveWatermarkBackupsDir($disk, $fromDir, $toDir, fn (string $d, $fs, string $f, string $t) => $this->moveDirectoryTree($d, $fs, $f, $t));
    }

    public function rename(string $disk, string $path, string $newName): array
    {
        $this->access->assertDisk($disk);
        $this->access->assertPerm('write');

        $scoped = $this->access->scopedPath($path);
        $this->access->assertNotSystem($scoped, $disk);
        $this->access->assertNotHidden($scoped);
        $this->access->assertOwner($disk, $scoped);
        // Renaming a held path would let it evade holdBlocking()'s path-string
        // match (§6 of the design doc) — blocked as a security requirement, not
        // just a nicety.
        $this->access->assertNotDiskRoot($scoped);
        // A tenant's own root has no name it may change: renaming it rebuilds the
        // key from dirname(prefix), i.e. OUTSIDE the prefix, which would move the
        // whole tree into a sibling (another tenant's) folder.
        $this->access->assertNotTenantRoot($scoped);
        $this->access->assertNoActiveHold($disk, $scoped);

        $newName = trim($newName);
        if ($newName === '') {
            throw new ApiException('New name cannot be empty', 400, 'name_empty');
        }
        // A dot-only name is a path segment, not a name: `..` would resolve the
        // target to the parent directory.
        $this->names->assertValidName($newName);

        $this->names->assertSafeFilename($newName);

        $fs = $this->ctx->disks->disk($disk);

        $dir = dirname($scoped);
        $newPath = ($dir !== '.' && $dir !== '') ? $dir . '/' . $newName : $newName;
        // Belt and braces: the target must stay inside the token's scope.
        $this->access->assertScopedKeyInScope($newPath);
        $this->access->assertNotSystem($newPath, $disk);
        // show_hidden=false: renaming `.env` → `env.txt` would expose it, and the
        // reverse would hide a file from the token that owns it.
        $this->access->assertNotHidden($newPath);

        if ($scoped === $newPath) {
            throw new ApiException('New name is the same as current name', 400, 'name_same');
        }

        // Check target doesn't already exist. A case-only rename (Photo.txt ->
        // photo.txt) on a case-insensitive filesystem "finds" the source itself.
        $caseOnly = $this->isCaseOnlyRename($disk, $fs, $scoped, $newPath);
        if (!$caseOnly && !$this->canResume($disk, $fs, $scoped, $newPath)) {
            $this->names->assertTargetAvailable($fs, $newPath);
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
            $this->access->assertOwnsTree($disk, $scoped);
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
            $this->metaSync->moveVersionsDir($disk, $scoped, $newPath, $fs);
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
                $this->metaSync->copyMetadata($disk, $scoped, $disk, $newPath, true, $caseMeta, false, true);
            } else {
                $fs->move($scoped, $newPath);
                // Move metadata
                $this->metaSync->moveMetadata($disk, $scoped, $disk, $newPath);
            }
            // Move image variants
            $this->metaSync->moveVariants($disk, $scoped, $disk, $newPath);
            $this->metaSync->moveWatermarkBackup($disk, $scoped, $newPath);
            // Move version history (Versioning module) with the file
            $this->metaSync->moveVersions($disk, $scoped, $newPath, $fs);

            $this->ctx->meta->trackParents($disk, $newPath);
        }

        return [
            'key'  => $this->access->outKey($newPath),
            'name' => $newName,
            'url'  => $isDir ? null : $this->media->downloadUrl($disk, $newPath),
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
        $this->access->assertDisk($disk);
        $this->access->assertPerm('write');

        $scopedFrom = $this->access->scopedPath($from);
        $this->access->assertNotSystem($scopedFrom, $disk);
        $this->access->assertNotHidden($scopedFrom);
        $this->access->assertOwner($disk, $scopedFrom);
        // Source-side only — moving a file INTO an existing hold's subtree is
        // fine (§6 of the design doc); only relocating a held path is blocked.
        $this->access->assertNotDiskRoot($scopedFrom);
        // Same rule as rename(): a tenant's own root is not a relocation source
        // (it used to be refused only incidentally, as move_into_self).
        $this->access->assertNotTenantRoot($scopedFrom);
        $this->access->assertNoActiveHold($disk, $scopedFrom);
        $scopedTo   = $this->access->scopedPath($to);
        $this->guard->relocationTarget($disk, $scopedTo, NamePolicy::leafOf($scopedFrom) !== NamePolicy::leafOf($scopedTo));
        $fs = $this->ctx->disks->disk($disk);
        if (!$this->canResume($disk, $fs, $scopedFrom, $scopedTo)) {
            $this->names->assertTargetAvailable($fs, $scopedTo);
        }
        $isDir = false;
        try {
            $isDir = $fs->directoryExists($scopedFrom);
        } catch (\Throwable $e) {
            // ignore
        }

        if ($isDir) {
            $this->access->assertOwnsTree($disk, $scopedFrom);
            $this->moveDirectoryTree($disk, $fs, $scopedFrom, $scopedTo);
        } else {
            $this->names->assertRelocationExt($scopedFrom, $scopedTo);
            if (!$fs->fileExists($scopedFrom)) {
                throw new ApiException('File not found', 404, 'not_found');
            }
            $fs->move($scopedFrom, $scopedTo);
        }

        // Keep metadata + folder index best-effort in sync
        if ($isDir) {
            $this->ctx->meta->renameChildren($disk, $scopedFrom, $scopedTo);
            $this->ctx->meta->renameDirPrefix($disk, $scopedFrom, $scopedTo);
            $this->metaSync->moveVersionsDir($disk, $scopedFrom, $scopedTo, $fs);
            $this->moveWatermarkBackupsDir($disk, $scopedFrom, $scopedTo);
        } else {
            $this->metaSync->moveMetadata($disk, $scopedFrom, $disk, $scopedTo);
            $this->metaSync->moveVariants($disk, $scopedFrom, $disk, $scopedTo);
            $this->metaSync->moveWatermarkBackup($disk, $scopedFrom, $scopedTo);
            $this->metaSync->moveVersions($disk, $scopedFrom, $scopedTo, $fs);
            $this->ctx->meta->trackParents($disk, $scopedTo);
        }

        return ['key' => $this->access->outKey($scopedTo)];
    }

    public function copy(string $disk, string $from, string $to): array
    {
        $this->access->assertDisk($disk);
        $this->access->assertPerm('read');
        $this->access->assertPerm('write');

        $scopedFrom = $this->access->scopedPath($from);
        $this->access->assertNotSystem($scopedFrom, $disk);
        $this->access->assertNotHidden($scopedFrom);
        $this->access->assertOwner($disk, $scopedFrom);
        $scopedTo   = $this->access->scopedPath($to);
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

        $this->names->assertRelocationExt($scopedFrom, $scopedTo);

        if (!$fs->fileExists($scopedFrom)) {
            throw new ApiException('File not found', 404, 'not_found');
        }
        // After the extension rule and the source check, in the same order as
        // crossCopy()/crossMove() (a double violation answers the same code).
        $this->names->assertTargetAvailable($fs, $scopedTo);

        // Quota/file-count check — same-disk copy() creates a new object just
        // like upload() does, so it must be bounded the same way (crossCopy()
        // already checked this on the destination disk; this closed the gap
        // where repeatedly copying one file in-place bypassed both limits).
        $fileSize = (int) ($fs->fileSize($scopedFrom) ?: 0);
        $this->guard->quotaCheck($disk, $fileSize, 1);

        // Virus/PII scan (paid modules): a copy is a new object — scan before writing.
        // Everything that can throw is built BEFORE the temp file exists, so nothing
        // between staging and writeCopyStream() can leak it.
        // Only build the S3 write config when a scan will run: on the DB backend
        // s3WriteMetadata() reserves a pending object uuid for the target, and an
        // unused reservation makes the copy's row uuid disagree with the header
        // that the plain $fs->copy() path ends up with.
        [$needVirus, $needPii] = $this->guard->copyScanNeeds($fs, $scopedFrom);
        $scanned = null;
        if ($needVirus || $needPii) {
            $srcMeta = $this->metaSync->headersToCarry($disk, $scopedFrom);
            $writeConfig = $this->metaSync->s3WriteConfig($disk, $scopedTo, $srcMeta);
            $scanned = $this->guard->stageScannedCopy($fs, $scopedFrom);
        }
        if ($scanned === null) {
            $fs->copy($scopedFrom, $scopedTo);
        } else {
            // Write from the scanned bytes, not a second read of the source (TOCTOU).
            $this->guard->writeCopyStream($fs, $scopedFrom, $fs, $scopedTo, $scanned, $writeConfig);
        }

        $this->metaSync->copyMetadata($disk, $scopedFrom, $disk, $scopedTo, true, null, true);
        $this->metaSync->copyVariants($disk, $scopedFrom, $disk, $scopedTo);
        $this->ctx->meta->trackParents($disk, $scopedTo);

        $this->ctx->quotaManager?->commitMeter(); // the write succeeded: refresh the meter cache from this check
        return ['key' => $this->access->outKey($scopedTo)];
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
        $this->access->assertDisk($srcDisk);
        $this->access->assertDisk($dstDisk);
        $this->access->assertPerm('read');
        $this->access->assertPerm('write');

        if ($srcDisk === $dstDisk) {
            return $this->copy($srcDisk, $srcPath, $dstPath);
        }

        $scopedSrc = $this->access->scopedPath($srcPath);
        $this->access->assertNotSystem($scopedSrc, $srcDisk);
        $this->access->assertNotHidden($scopedSrc);
        $this->access->assertOwner($srcDisk, $scopedSrc);
        $scopedDst = $this->access->scopedPath($dstPath);
        $this->guard->relocationTarget($dstDisk, $scopedDst, NamePolicy::leafOf($scopedSrc) !== NamePolicy::leafOf($scopedDst));
        $this->names->assertRelocationExt($scopedSrc, $scopedDst);

        $srcFs = $this->ctx->disks->disk($srcDisk);
        $dstFs = $this->ctx->disks->disk($dstDisk);

        $this->assertNotCrossDiskFolder($srcFs, $scopedSrc);
        // Clean 404 for a missing source (else readStream throws a raw 500).
        if (!$srcFs->fileExists($scopedSrc)) {
            throw new ApiException('File not found', 404, 'not_found');
        }
        // Don't silently clobber an existing destination — match same-disk copy()
        // (409 name_exists), so cross-disk can't overwrite another user's file either.
        $this->names->assertTargetAvailable($dstFs, $scopedDst);

        // Quota check on destination
        $fileSize = (int) $srcFs->fileSize($scopedSrc);
        $this->guard->quotaCheck($dstDisk, $fileSize, 1);

        // Virus/PII scan (paid modules) BEFORE the bytes reach the destination: the
        // source disk may be unscanned, so this is the only gate.
        // Stream the file across disks; an S3 destination gets the source's headers in the PUT.
        // With a scanner wired the bytes come from the scanned temp file (TOCTOU).
        // Meta/config are built before staging so a throw can't leak the temp file.
        $srcMeta = $this->metaSync->headersToCarry($srcDisk, $scopedSrc);
        $writeConfig = $this->metaSync->s3WriteConfig($dstDisk, $scopedDst, $srcMeta);
        $scanned = $this->guard->stageScannedCopy($srcFs, $scopedSrc);
        $this->guard->writeCopyStream($srcFs, $scopedSrc, $dstFs, $scopedDst, $scanned, $writeConfig);

        $this->metaSync->copyMetadata($srcDisk, $scopedSrc, $dstDisk, $scopedDst, true, $srcMeta, true);
        $this->metaSync->copyVariants($srcDisk, $scopedSrc, $dstDisk, $scopedDst);
        $this->ctx->meta->trackParents($dstDisk, $scopedDst);

        $this->ctx->quotaManager?->commitMeter(); // the write succeeded: refresh the meter cache from this check
        return [
            'key'      => $this->access->outKey($scopedDst),
            'url'      => $this->media->downloadUrl($dstDisk, $scopedDst),
            'src_disk' => $srcDisk,
            'dst_disk' => $dstDisk,
        ];
    }

    public function crossMove(string $srcDisk, string $srcPath, string $dstDisk, string $dstPath): array
    {
        $this->access->assertDisk($srcDisk);
        $this->access->assertDisk($dstDisk);
        $this->access->assertPerm('write');
        $this->access->assertPerm('delete');

        if ($srcDisk === $dstDisk) {
            return $this->move($srcDisk, $srcPath, $dstPath);
        }

        $scopedSrc = $this->access->scopedPath($srcPath);
        $this->access->assertNotSystem($scopedSrc, $srcDisk);
        $this->access->assertNotHidden($scopedSrc);
        $this->access->assertOwner($srcDisk, $scopedSrc);
        // Source-side only, same as move() above.
        $this->access->assertNotDiskRoot($scopedSrc);
        $this->access->assertNoActiveHold($srcDisk, $scopedSrc);
        $scopedDst = $this->access->scopedPath($dstPath);
        $this->guard->relocationTarget($dstDisk, $scopedDst, NamePolicy::leafOf($scopedSrc) !== NamePolicy::leafOf($scopedDst));
        $this->names->assertRelocationExt($scopedSrc, $scopedDst);

        $srcFs = $this->ctx->disks->disk($srcDisk);
        $dstFs = $this->ctx->disks->disk($dstDisk);

        $this->assertNotCrossDiskFolder($srcFs, $scopedSrc);
        // Clean 404 for a missing source; don't silently clobber the destination.
        if (!$srcFs->fileExists($scopedSrc)) {
            throw new ApiException('File not found', 404, 'not_found');
        }
        $this->names->assertTargetAvailable($dstFs, $scopedDst);

        // Quota check on destination — crossCopy() already does this; crossMove()
        // writes the same way (writeStream to $dstFs) and must be bounded the
        // same way, since QuotaManager enforces maxStorageMb per-disk, not
        // globally, so moving in from an unconstrained disk must still respect
        // the destination's cap.
        $fileSize = (int) $srcFs->fileSize($scopedSrc);
        $this->guard->quotaCheck($dstDisk, $fileSize, 1);

        // Virus/PII scan (paid modules) before the bytes enter the destination disk.
        // Written from the scanned temp file (TOCTOU); the source is deleted below
        // only after this write succeeded. Meta/config first so a throw can't leak the temp.
        $srcMeta = $this->metaSync->headersToCarry($srcDisk, $scopedSrc);
        $writeConfig = $this->metaSync->s3WriteConfig($dstDisk, $scopedDst, $srcMeta);
        $scanned = $this->guard->stageScannedCopy($srcFs, $scopedSrc);
        $this->guard->writeCopyStream($srcFs, $scopedSrc, $dstFs, $scopedDst, $scanned, $writeConfig);

        $this->metaSync->moveMetadata($srcDisk, $scopedSrc, $dstDisk, $scopedDst, $srcMeta);
        $this->metaSync->moveVariants($srcDisk, $scopedSrc, $dstDisk, $scopedDst);
        $srcFs->delete($scopedSrc);
        // moveVariants() skips cross-disk when a scanner is wired — drop the source's
        // variants + watermark backup so they don't outlive the file.
        $this->metaSync->deleteVariants($srcDisk, $scopedSrc);
        $this->metaSync->deleteWatermarkBackup($srcDisk, $scopedSrc);
        // Version history is per-disk (it lives under the SOURCE disk's
        // `_fluxfiles/versions/`), so it can't follow the file across disks —
        // and left behind it would be orphaned there, or silently re-attach to
        // an unrelated file later created at the same source key.
        $this->metaSync->purgeVersions($srcDisk, $scopedSrc, $srcFs);

        $this->ctx->meta->trackParents($dstDisk, $scopedDst);

        $this->ctx->quotaManager?->commitMeter(); // the write succeeded: refresh the meter cache from this check
        return [
            'key'      => $this->access->outKey($scopedDst),
            'url'      => $this->media->downloadUrl($dstDisk, $scopedDst),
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
        $copied = [];   // rel => stamp of the bytes that were copied
        foreach ($fs->listContents($from, true) as $item) {
            $rel = substr($item->path(), strlen($prefix));
            if ($rel === '' || $rel === false) {
                continue;
            }
            if ($item instanceof \League\Flysystem\FileAttributes) {
                $files[] = $rel;
                $copied[$rel] = $this->fileStamp($item);
            } else {
                $dirs[] = $rel;
            }
        }

        // Recorded so the same call can finish a move that was cut off (see canResume()).
        $this->writeMoveMarker($fs, $from, $to);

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
        // Two phases, so an interruption never splits the folder: copy EVERYTHING first, drop the sources
        // only after every copy succeeded. A request that dies in between (a proxy timeout on a big tree)
        // leaves the source whole plus part of the destination, and the same call again finishes the job.
        try {
            $this->copyTreeFiles($disk, $fs, $prefix, $to . '/', $files);
        } catch (\Throwable $e) {
            // Hand the destination back as it was: a half-populated target would read as "already exists"
            // on the retry (and a failed restore must leave the item in the trash, not half restored).
            // The source is untouched, so nothing is lost either way.
            $this->deleteTreeFiles($disk, $fs, $to . '/', $files);
            throw $e;
        }
        $sourceEmpty = $this->dropCopiedSources($disk, $fs, $prefix, $to . '/', $copied);

        if (!$fs->directoryExists($to)) {
            throw new ApiException('Folder could not be relocated', 500, 'move_failed');
        }
        // deleteDirectory() on an object store deletes every key under the prefix, so only once no
        // file is left there; otherwise the old folder stays, holding what could not be moved.
        if ($sourceEmpty === true) {
            try {
                $fs->deleteDirectory($from);
            } catch (\Throwable $e) {
                // Destination is in place; a leftover source marker is harmless.
            }
        }
        // Cut short by a storage error: keep the marker, so the same call can finish the move.
        if ($sourceEmpty !== null) {
            try {
                $fs->delete($this->moveMarkerKey($from, $to));
            } catch (\Throwable $e) {
                // An unused marker expires on its own.
            }
        }
    }

    /**
     * Phase 2: drop each source file whose copy is still current. A file that was uploaded or
     * overwritten after it was listed is copied (again) first and checked on the next pass, so the
     * newer bytes are not deleted with the old folder. A write that lands between the last listing
     * and the delete can still be lost: object stores offer no portable conditional delete.
     *
     * @param array<string,string> $copied stamp of what was copied, by path relative to $srcPrefix
     * @return bool|null true when no file is left under $srcPrefix, false when some stayed (still
     *                   changing), null when a storage error cut this short
     */
    private function dropCopiedSources(string $disk, $fs, string $srcPrefix, string $dstPrefix, array $copied): ?bool
    {
        try {
            for ($pass = 0; $pass < 4; $pass++) {
                $now = $this->treeStamps($fs, $srcPrefix);
                if ($now === []) {
                    return true;
                }
                $current = [];
                $stale = [];
                foreach ($now as $rel => $stamp) {
                    $rel = (string) $rel;   // a file named "2024" is an int array key
                    if (($copied[$rel] ?? null) === $stamp) {
                        $current[] = $rel;
                    } else {
                        $stale[] = $rel;
                        $copied[$rel] = $stamp;
                    }
                }
                $this->deleteTreeFiles($disk, $fs, $srcPrefix, $current);
                $this->copyTreeFiles($disk, $fs, $srcPrefix, $dstPrefix, $stale);
            }
            return $this->treeStamps($fs, $srcPrefix) === [];
        } catch (\Throwable $e) {
            \FluxFiles\Log::warn('FluxFiles: some files stayed in the old folder after a move — ' . $e->getMessage());
            return null;
        }
    }

    /** Changes when the object is rewritten: ETag on S3/R2, plus size and modification time. */
    private function fileStamp(\League\Flysystem\FileAttributes $file): string
    {
        return $file->fileSize() . '|' . ($file->extraMetadata()['ETag'] ?? '') . '|' . $file->lastModified();
    }

    /** @return array<string,string> stamp by path relative to $prefix */
    private function treeStamps($fs, string $prefix): array
    {
        $files = [];
        foreach ($fs->listContents(rtrim($prefix, '/'), true) as $item) {
            if ($item instanceof \League\Flysystem\FileAttributes) {
                $files[substr($item->path(), strlen($prefix))] = $this->fileStamp($item);
            }
        }
        return $files;
    }

    /** @return array<string,int|null> size by path relative to $prefix */
    private function treeFiles($fs, string $prefix): array
    {
        $files = [];
        foreach ($fs->listContents(rtrim($prefix, '/'), true) as $item) {
            if ($item instanceof \League\Flysystem\FileAttributes) {
                $files[substr($item->path(), strlen($prefix))] = $item->fileSize();
            }
        }
        return $files;
    }

    /** How long a cut-off folder move can be finished by repeating it. */
    private const MOVE_RESUME_TTL = 86400;

    private function moveMarkerKey(string $from, string $to): string
    {
        return '_fluxfiles/moves/' . hash('sha256', rtrim($from, '/') . "\0" . rtrim($to, '/')) . '.json';
    }

    private function writeMoveMarker($fs, string $from, string $to): void
    {
        try {
            $fs->write($this->moveMarkerKey($from, $to), (string) json_encode(['from' => $from, 'to' => $to, 'at' => time()]));
        } catch (\Throwable $e) {
            // Without it a cut-off move cannot be resumed; the move itself is unaffected.
        }
    }

    /**
     * True when $to is what an earlier, unfinished move of $from left behind, so the caller may
     * skip the "name already exists" check and move again. Needs that move's marker, and one side
     * holding nothing the other does not (same names and sizes): nothing different is overwritten.
     */
    public function canResume(string $disk, $fs, string $from, string $to): bool
    {
        if ($this->hasRealDirectories($disk)) {
            return false;
        }
        $from = rtrim($from, '/');
        $to   = rtrim($to, '/');
        try {
            $key = $this->moveMarkerKey($from, $to);
            if (!$fs->fileExists($key) || $fs->fileExists($to) || !$fs->directoryExists($from)) {
                return false;
            }
            $marker = json_decode($fs->read($key), true);
            if (!is_array($marker) || (int) ($marker['at'] ?? 0) < time() - self::MOVE_RESUME_TTL) {
                return false;
            }
            $src = $this->treeFiles($fs, $from . '/');
            $dst = $this->treeFiles($fs, $to . '/');
        } catch (\Throwable $e) {
            return false;
        }
        $within = static function (array $a, array $b): bool {
            foreach ($a as $rel => $size) {
                if (!array_key_exists($rel, $b) || $b[$rel] !== $size) {
                    return false;
                }
            }
            return true;
        };
        return $within($dst, $src) || $within($src, $dst);
    }

    /** CopyObject / DeleteObjects calls in flight at once on an object store (one round trip each on R2). */
    private const S3_TREE_CONCURRENCY = 16;

    /**
     * The S3 client of $disk when $fs is that disk's own filesystem (so the same keys apply), else null:
     * a test double, or any other driver, takes the one-at-a-time Flysystem path.
     */
    private function treeClient(string $disk, $fs): ?\Aws\S3\S3Client
    {
        try {
            if ($fs !== $this->ctx->disks->disk($disk)) {
                return null;
            }
            return $this->ctx->disks->s3Client($disk);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Phase 1: copy every file of a relocated tree. On S3/R2 the copies run concurrently; one that fails
     * is retried alone through Flysystem (which raises the real error), so a failure aborts with the source
     * untouched. Overwrites an existing destination key, which is what makes a retry safe.
     *
     * @param string[] $files paths relative to $srcPrefix
     */
    private function copyTreeFiles(string $disk, $fs, string $srcPrefix, string $dstPrefix, array $files): void
    {
        $client = $files === [] ? null : $this->treeClient($disk, $fs);
        if ($client === null) {
            foreach ($files as $rel) {
                $fs->copy($srcPrefix . $rel, $dstPrefix . $rel);
            }
            return;
        }
        $bucket = (string) ($this->ctx->disks->config($disk)['bucket'] ?? '');
        $commands = [];
        foreach ($files as $rel) {
            $commands[] = $client->getCommand('CopyObject', [
                'Bucket'     => $bucket,
                'Key'        => $dstPrefix . $rel,
                'CopySource' => $bucket . '/' . str_replace('%2F', '/', rawurlencode($srcPrefix . $rel)),
            ]);
        }
        $failed = [];
        (new \Aws\CommandPool($client, $commands, [
            'concurrency' => self::S3_TREE_CONCURRENCY,
            'rejected'    => static function ($reason, $i) use (&$failed): void {
                $failed[] = $i;
            },
        ]))->promise()->wait();
        foreach ($failed as $i) {
            $fs->copy($srcPrefix . $files[$i], $dstPrefix . $files[$i]);   // throws when it really fails
        }
    }

    /**
     * Phase 2: drop the sources of a relocated tree (S3/R2: DeleteObjects, 1000 keys a call).
     * A failure here leaves a complete destination, so it is not fatal: the leftovers are reported
     * nowhere but a repeat of the call removes them.
     *
     * @param string[] $files paths relative to $srcPrefix
     */
    private function deleteTreeFiles(string $disk, $fs, string $srcPrefix, array $files): void
    {
        $client = $files === [] ? null : $this->treeClient($disk, $fs);
        if ($client !== null) {
            $bucket = (string) ($this->ctx->disks->config($disk)['bucket'] ?? '');
            $left = [];
            foreach (array_chunk($files, 1000) as $chunk) {
                try {
                    $res = $client->deleteObjects([
                        'Bucket' => $bucket,
                        'Delete' => ['Objects' => array_map(static fn (string $rel): array => ['Key' => $srcPrefix . $rel], $chunk), 'Quiet' => true],
                    ]);
                    foreach (($res['Errors'] ?? []) as $err) {
                        $left[] = substr((string) $err['Key'], strlen($srcPrefix));
                    }
                } catch (\Throwable $e) {
                    array_push($left, ...$chunk);
                }
            }
            $files = $left;
        }
        foreach ($files as $rel) {
            try {
                $fs->delete($srcPrefix . $rel);
            } catch (\Throwable $e) {
                // The destination is complete; a stray source file is harmless and goes on the next call.
            }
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
        $this->access->assertDisk($disk);
        $this->access->assertPerm('write');

        // Every segment the caller typed follows the shared name rule (a newline in a
        // name used to reach Flysystem and surface as a 500).
        foreach (explode('/', str_replace('\\', '/', $path)) as $segment) {
            if ($segment !== '' && $segment !== '.' && $segment !== '..') {
                $this->names->assertValidName($segment);
            }
        }
        $scoped = $this->access->scopedPath($path);
        $this->access->assertNotSystem($scoped, $disk);
        $this->access->assertNotHidden($scoped);   // as upload's validateUserPath() does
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
