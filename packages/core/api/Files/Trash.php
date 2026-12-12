<?php

declare(strict_types=1);

namespace FluxFiles\Files;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- JSON API exceptions: the message travels in the JSON error envelope and is never rendered as HTML

use FluxFiles\ApiException;
use FluxFiles\Metadata;
use FluxFiles\ReservedPaths;

/**
 * Delete, soft-delete (trash), restore, trash listing, purge and empty, plus the
 * key-list removal the module sweeps use (removeKeys). Split out of FileManager
 * unchanged.
 *
 * @internal Not part of the public API: reach it through FileManager.
 */
final class Trash
{
    private FileContext $ctx;

    private AccessPolicy $access;

    private NamePolicy $names;

    private WriteGuard $guard;

    private MetaSync $metaSync;

    /** @var \Closure(string,mixed,string,string):void FileManager::moveDirectoryTree() until Transfer owns it */
    private \Closure $moveTree;

    public function __construct(FileContext $ctx, AccessPolicy $access, NamePolicy $names, WriteGuard $guard, MetaSync $metaSync, \Closure $moveTree)
    {
        $this->ctx = $ctx;
        $this->access = $access;
        $this->names = $names;
        $this->guard = $guard;
        $this->metaSync = $metaSync;
        $this->moveTree = $moveTree;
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

    private function isHiddenForToken(string $scopedPath): bool
    {
        return $this->access->isHiddenForToken($scopedPath);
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

    private function existingSize($fs, string $key): ?int
    {
        return $this->guard->existingSize($fs, $key);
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

    private function purgeVersionsDir(string $disk, string $dir, $fs): void
    {
        $this->metaSync->purgeVersionsDir($disk, $dir, $fs);
    }

    private function purgeTrashedVersions(string $disk, array $entry, $fs): void
    {
        $this->metaSync->purgeTrashedVersions($disk, $entry, $fs);
    }

    private function safeRel(string $rel): string
    {
        return $this->metaSync->safeRel($rel);
    }

    private function bulkOpen(string $disk): array
    {
        return $this->metaSync->bulkOpen($disk);
    }

    private function bulkTick(string $disk, array &$b): void
    {
        $this->metaSync->bulkTick($disk, $b);
    }

    private function bulkClose(string $disk, array &$b): void
    {
        $this->metaSync->bulkClose($disk, $b);
    }

    private function deleteTransformCache(string $disk, string $key): void
    {
        $this->metaSync->deleteTransformCache($disk, $key);
    }

    private function deleteVariants(string $disk, string $key): void
    {
        $this->metaSync->deleteVariants($disk, $key);
    }

    private function deleteVariantsDir(string $disk, string $dirPath): void
    {
        $this->metaSync->deleteVariantsDir($disk, $dirPath);
    }

    private function variantKey(string $key, string $size): string
    {
        return $this->metaSync->variantKey($key, $size);
    }

    private function deleteWatermarkBackup(string $disk, string $scopedKey, $fs = null): void
    {
        $this->metaSync->deleteWatermarkBackup($disk, $scopedKey, $fs);
    }

    private function deleteWatermarkBackupsDir(string $disk, string $scopedDir): void
    {
        $this->metaSync->deleteWatermarkBackupsDir($disk, $scopedDir);
    }

    private function moveDirectoryTree(string $disk, $fs, string $from, string $to): void
    {
        ($this->moveTree)($disk, $fs, $from, $to);
    }

    public function delete(string $disk, string $path): array
    {
        $this->assertDisk($disk);
        $this->assertPerm('delete');
        $scoped = $this->scopedPath($path);
        // A token that can't see a dotfile can't delete it by name either (module
        // sweeps call deleteScoped() directly and are not affected).
        $this->assertNotHidden($scoped);

        return $this->deleteScoped($disk, $scoped);
    }

    /**
     * delete() for an already-scoped key, with every check delete() applies.
     * For internal callers holding a real storage key (the module sweeps): sending
     * it back through outKey()→scopedPath() is not an identity when a subfolder
     * repeats the prefix's last segment, and would act on a different file.
     */
    private function deleteScoped(string $disk, string $scoped): array
    {
        $this->assertDisk($disk);
        $this->assertPerm('delete');
        $this->assertScopedKeyInScope($scoped);
        $this->assertNotSystem($scoped, $disk);
        $this->assertOwner($disk, $scoped);
        $this->assertNotDiskRoot($scoped);
        $this->assertNoActiveHold($disk, $scoped);
        $fs = $this->ctx->disks->disk($disk);

        $isDir = false;
        $isFile = false;
        try {
            $isDir = $fs->directoryExists($scoped);
            if (!$isDir) {
                $isFile = $fs->fileExists($scoped);
            }
        } catch (\Throwable $e) {
            // Existence check failure is treated as not-found below.
        }

        if (!$isDir && !$isFile) {
            throw new ApiException('File or directory not found', 404, 'not_found');
        }

        if ($isDir) {
            $this->assertOwnsTree($disk, $scoped);
        }

        try {
            if ($isDir) {
                $this->deleteVariantsDir($disk, $scoped);
                $this->deleteWatermarkBackupsDir($disk, $scoped);
                $this->purgeVersionsDir($disk, $scoped, $fs); // walk BEFORE the tree is gone
                $fs->deleteDirectory($scoped);
                $this->ctx->meta->deleteChildren($disk, $scoped);
                $this->ctx->meta->deleteDirPrefix($disk, $scoped);
            } else {
                $this->deleteVariants($disk, $scoped);
                $this->deleteWatermarkBackup($disk, $scoped);
                $this->purgeVersions($disk, $scoped, $fs);
                $fs->delete($scoped);
                $this->ctx->meta->delete($disk, $scoped);
            }
        } catch (\Throwable $e) {
            \FluxFiles\Log::warn('FluxFiles: delete failed (delete_failed) — ' . $e->getMessage());
            throw new ApiException('Delete failed', 500, 'delete_failed');
        }

        return ['deleted' => true];
    }

    /**
     * Soft-delete a file or directory: move it (and image variants) into the
     * reserved trash namespace, snapshot metadata, and record a restorable
     * entry. Directories move the whole subtree (variants included).
     */
    public function trash(string $disk, string $path): array
    {
        $this->assertDisk($disk);
        $this->assertPerm('delete');
        $scoped = $this->scopedPath($path);
        $this->assertNotHidden($scoped);   // same rule as delete()

        return $this->trashScoped($disk, $scoped);
    }

    /**
     * On a public native-AWS disk every object is written public-read, and a move
     * into the trash keeps that ACL — so trashed bytes stayed fetchable by URL
     * under `_fluxfiles/trash/<id>/…`. Flip them private while trashed and back to
     * the disk default on restore. Best-effort; a no-op on every other disk.
     */
    private function setTrashVisibility(string $disk, $fs, string $path, bool $isDir, string $visibility): void
    {
        $cfg = $this->ctx->disks->config($disk);
        if (($cfg['driver'] ?? '') !== 's3' || !empty($cfg['endpoint']) || ($cfg['visibility'] ?? 'private') !== 'public') {
            return;
        }
        try {
            if (!$isDir) {
                $fs->setVisibility($path, $visibility);
                return;
            }
            foreach ($fs->listContents($path, true) as $item) {
                if ($item->isFile()) {
                    $fs->setVisibility($item->path(), $visibility);
                }
            }
        } catch (\Throwable $e) {
            \FluxFiles\Log::warn('FluxFiles: trash visibility change failed — ' . $e->getMessage());
        }
    }

    /** trash() for an already-scoped key — see deleteScoped() for why. */
    private function trashScoped(string $disk, string $scoped): array
    {
        $this->assertDisk($disk);
        $this->assertPerm('delete');
        $this->assertScopedKeyInScope($scoped);
        $this->assertNotSystem($scoped, $disk);
        $this->assertOwner($disk, $scoped);
        // Covers both the file and directory branches below (trashDirectory() is a
        // private helper only ever reached through here).
        $this->assertNotDiskRoot($scoped);
        $this->assertNoActiveHold($disk, $scoped);

        // A corrupt trash manifest cannot take the new entry: refuse BEFORE anything moves.
        if ($this->ctx->meta instanceof Metadata\TrashPreflight) {
            $this->ctx->meta->assertTrashWritable($disk);
        }

        $fs = $this->ctx->disks->disk($disk);
        $isDir = false;
        try { $isDir = $fs->directoryExists($scoped); } catch (\Throwable $e) { /* not a dir */ }

        $id       = bin2hex(random_bytes(8));
        $trashDir = '_fluxfiles/trash/' . $id;

        if ($isDir) {
            return $this->trashDirectory($disk, $scoped, $id, $trashDir, $fs);
        }
        if (!$fs->fileExists($scoped)) {
            throw new ApiException('File not found', 404, 'not_found');
        }

        $basename = basename($scoped);
        $size     = 0;
        try { $size = (int) $fs->fileSize($scoped); } catch (\Throwable $e) { /* best effort */ }

        // Snapshot metadata before it is removed from the active index.
        $metaSnapshot = $this->ctx->meta->get($disk, $scoped) ?: [];

        try {
            $fs->move($scoped, $trashDir . '/' . $basename);
        } catch (\Throwable $e) {
            \FluxFiles\Log::warn('FluxFiles: trash failed (trash_failed) — ' . $e->getMessage());
            throw new ApiException('Trash failed', 500, 'trash_failed');
        }
        $this->setTrashVisibility($disk, $fs, $trashDir . '/' . $basename, false, 'private');

        $movedVariants = [];
        // Resized copies served by /img would stay at the old path while the file sits in
        // the trash; drop them (rebuilt on demand after a restore).
        $this->deleteTransformCache($disk, $scoped);
        foreach (['thumb', 'medium', 'large'] as $vsize) {
            $vk = $this->variantKey($scoped, $vsize);
            try {
                if ($fs->fileExists($vk)) {
                    $fs->move($vk, $trashDir . '/v/' . $vsize . '.webp');
                    $movedVariants[] = $vsize;
                }
            } catch (\Throwable $e) { /* best effort */ }
        }

        // Version history travels with the file into the trash, so a new file saved
        // at the original path starts its own history and purging this entry can't
        // touch it. (No flag on the entry — the DB backends only persist fixed
        // columns — so restore/purge simply try the trash key AND the legacy
        // original key; the versioning module ignores a key with no history and
        // never takes history from under a live file.)
        $this->moveVersions($disk, $scoped, $trashDir . '/' . $basename, $fs);
        // The pre-watermark original is dropped on trash (documented: a restored file
        // keeps its burned-in mark and cannot "remove watermark").
        $this->deleteWatermarkBackup($disk, $scoped);

        // Drop the active metadata; the trash entry (written last) is the commit point.
        $this->ctx->meta->delete($disk, $scoped);
        try {
            $this->ctx->meta->addTrash($disk, $id, [
                'original_key' => $scoped,
                'disk'         => $disk,
                'basename'     => $basename,
                'size'         => $size,
                'deleted_at'   => time(),
                'deleted_by'   => $this->ctx->claims->userId,
                'variants'     => $movedVariants,
                'meta'         => $metaSnapshot,
            ]);
        } catch (\Throwable $e) {
            // The file is already in the trash dir but no entry says so: put it back
            // (and its metadata) instead of leaving an unlisted, unrestorable orphan.
            try {
                $fs->move($trashDir . '/' . $basename, $scoped);
                if ($metaSnapshot !== []) {
                    $this->ctx->meta->save($disk, $scoped, $metaSnapshot);
                }
            } catch (\Throwable $e2) {
                \FluxFiles\Log::warn("FluxFiles: trash entry {$id} could not be recorded or undone for '{$scoped}' (payload under _fluxfiles/trash/{$id}; run `fluxfiles trash:reconcile`) — " . $e2->getMessage());
            }
            throw $e;
        }

        return ['trashed' => true, 'trash_id' => $id];
    }

    /**
     * Soft-delete a whole directory subtree (variants included) into trash.
     *
     * The manifest records directories as well as files: a subdirectory holding
     * no files has nothing in `files[]` to imply it, so without `dirs[]` restore
     * could not bring it back — and on an object store a folder whose entire
     * content is subfolders would trash to an empty manifest.
     */
    private function trashDirectory(string $disk, string $scoped, string $id, string $trashDir, $fs): array
    {
        $this->assertOwnsTree($disk, $scoped);

        // Walk first: the relocation below would disturb a recursive listing, and
        // per-file metadata has to be snapshotted while it is still in the index.
        $prefix = rtrim($scoped, '/') . '/';
        $files  = [];
        $dirs   = [];
        $total  = 0;
        try {
            foreach ($fs->listContents($scoped, true) as $item) {
                $rel = substr($item->path(), strlen($prefix));
                if ($rel === '' || $rel === false) {
                    continue;
                }
                if (!$item->isFile()) {
                    $dirs[] = $rel;
                    continue;
                }
                // Snapshot metadata for real files (variant files have none).
                $meta = (strpos($rel, '_variants/') === false) ? ($this->ctx->meta->get($disk, $item->path()) ?: []) : [];
                $total += (int) ($item->fileSize() ?? 0); // listContents already carries it
                $files[] = ['rel' => $rel, 'meta' => $meta];
            }
        } catch (\Throwable $e) {
            \FluxFiles\Log::warn('FluxFiles: trash failed (trash_failed) — ' . $e->getMessage());
            throw new ApiException('Trash failed', 500, 'trash_failed');
        }

        // Same driver-aware relocation the rename path uses — one native move on
        // local/SFTP, a marker-creating walk on object stores — so empty
        // subdirectories travel into the payload and the source is only dropped
        // once the payload is in place.
        try {
            $this->moveDirectoryTree($disk, $fs, $scoped, $trashDir . '/payload');
        } catch (\Throwable $e) {
            \FluxFiles\Log::warn('FluxFiles: trash failed (trash_failed) — ' . $e->getMessage());
            throw new ApiException('Trash failed', 500, 'trash_failed');
        }
        $this->setTrashVisibility($disk, $fs, $trashDir . '/payload', true, 'private');

        $this->moveVersionsDir($disk, $scoped, $trashDir . '/payload', $fs); // see the file case
        $this->deleteWatermarkBackupsDir($disk, $scoped);

        $this->ctx->meta->deleteChildren($disk, $scoped);
        $this->ctx->meta->deleteDirPrefix($disk, $scoped);

        try {
            $this->ctx->meta->addTrash($disk, $id, [
                'original_key' => $scoped,
                'disk'         => $disk,
                'basename'     => basename($scoped),
                'is_dir'       => true,
                'size'         => $total,
                'deleted_at'   => time(),
                'deleted_by'   => $this->ctx->claims->userId,
                'files'        => $files,
                'dirs'         => $dirs,
            ]);
        } catch (\Throwable $e) {
            // Same as the file case: relocate the tree back so nothing is orphaned.
            try {
                $this->moveDirectoryTree($disk, $fs, $trashDir . '/payload', $scoped);
                foreach ($files as $f) {
                    if (!empty($f['meta'])) {
                        $this->ctx->meta->save($disk, $scoped . '/' . $f['rel'], $f['meta']);
                    }
                }
                $this->ctx->meta->trackDir($disk, $scoped);
                $this->ctx->meta->trackParents($disk, $scoped);
            } catch (\Throwable $e2) {
                \FluxFiles\Log::warn("FluxFiles: trash entry {$id} could not be recorded or undone for '{$scoped}' (payload under _fluxfiles/trash/{$id}; run `fluxfiles trash:reconcile`) — " . $e2->getMessage());
            }
            throw $e;
        }

        return ['trashed' => true, 'trash_id' => $id];
    }

    /** Restore a trashed file or directory to its original key (or $newPath). */
    public function restore(string $disk, string $id, ?string $newPath = null): array
    {
        $this->assertDisk($disk);
        $this->assertPerm('delete');
        // A restore puts bytes back on the disk, so it is a write as much as it
        // is an undo — without this a delete-only token could land a file.
        $this->assertPerm('write');
        $this->assertSafeTrashId($id);

        $entry = $this->ctx->meta->getTrash($disk, $id);
        if ($entry === null) {
            throw new ApiException('Trash item not found', 404, 'not_found');
        }
        $this->assertTrashScope($entry);

        $origin = (string) ($entry['original_key'] ?? '');
        $target = ($newPath !== null && $newPath !== '')
            ? $this->scopedPath($newPath)
            : $origin;
        $this->assertNotSystem($target, $disk);
        // A caller-chosen name follows the full name rule; a manifest name only the
        // length rule (it may predate the character rule, and must stay restorable).
        $this->assertValidName(basename($target), $newPath !== null && $newPath !== '');
        // show_hidden=false: a trashed dotfile must not come back under a
        // visible name (nor anything be restored as a dotfile).
        $this->assertNotHidden($origin);
        $this->assertNotHidden($target);
        // A hold binds to the tenant-visible path and outlives a soft-delete
        // (purgeTrash() checks the same key) — restoring is a relocation of the
        // held record, refused like move()'s source. Source-side only, as in
        // move(): the target can't exist yet (assertTargetAvailable below).
        $this->assertNoActiveHold($disk, $origin);

        // Restore is a relocation out of the trash, so it gets the same
        // extension rules as rename/move/copy. Without them a caller could
        // trash a.jpg and restore it as a.php: `path` is caller-supplied, and
        // the manifest's original_key is attacker-writable on a BYOB disk.
        // Directories have no extension (mirroring rename), but their name is
        // still checked for a dangerous double extension.
        if (!empty($entry['is_dir'])) {
            $this->assertSafeFilename(basename($target));
        } else {
            $this->assertRelocationExt((string) ($entry['original_key'] ?? $target), $target);
        }

        $fs = $this->ctx->disks->disk($disk);
        $this->assertTargetAvailable($fs, $target);

        $trashDir = '_fluxfiles/trash/' . $id;
        $this->assertRestoreFits($disk, $entry, $trashDir, $fs);

        if (!empty($entry['is_dir'])) {
            return $this->restoreDirectory($disk, $id, $entry, $target, $trashDir, $fs);
        }

        // basename() defends against a tampered manifest (BYOB) carrying a path.
        $payloadName = basename((string) ($entry['basename'] ?? ''));
        try {
            $fs->move($trashDir . '/' . $payloadName, $target);
        } catch (\Throwable $e) {
            \FluxFiles\Log::warn('FluxFiles: restore failed (restore_failed) — ' . $e->getMessage());
            throw new ApiException('Restore failed', 500, 'restore_failed');
        }
        $this->setTrashVisibility($disk, $fs, $target, false, 'public');

        foreach (($entry['variants'] ?? []) as $vsize) {
            $src = $trashDir . '/v/' . $vsize . '.webp';
            try {
                if ($fs->fileExists($src)) {
                    $fs->move($src, $this->variantKey($target, (string) $vsize));
                }
            } catch (\Throwable $e) { /* best effort */ }
        }

        if (!empty($entry['meta'])) {
            $this->ctx->meta->save($disk, $target, $entry['meta']);
        }
        // History travelled into the trash next to the payload — bring it back. An
        // entry trashed before that still has it under the original key: re-key it
        // too when restoring somewhere new (a no-op when there is none, and the
        // module refuses to take it from under a live file).
        $this->moveVersions($disk, $trashDir . '/' . $payloadName, $target, $fs);
        $this->moveVersions($disk, (string) ($entry['original_key'] ?? $target), $target, $fs);
        $this->ctx->meta->trackParents($disk, $target);

        try { $fs->deleteDirectory($trashDir); } catch (\Throwable $e) { /* best effort */ }
        $this->ctx->meta->removeTrash($disk, $id);

        return ['restored' => true, 'key' => $this->outKey($target)];
    }

    /**
     * Restore a trashed directory subtree to $target.
     *
     * The payload moves back whole (driver-aware, like rename), then `dirs[]` is
     * re-created so a subdirectory that holds no files comes back even where a
     * marker didn't survive, and `files[]` replays metadata + the folder index.
     * Entries written before `dirs[]` existed simply carry none: their payload
     * only ever held files, so they restore exactly as they used to — the folders
     * implied by the file paths.
     */
    private function restoreDirectory(string $disk, string $id, array $entry, string $target, string $trashDir, $fs): array
    {
        $target  = rtrim($target, '/');
        $payload = $trashDir . '/payload';

        $hasPayload = false;
        try { $hasPayload = $fs->directoryExists($payload); } catch (\Throwable $e) { /* treat as empty */ }

        if ($hasPayload) {
            try {
                $this->moveDirectoryTree($disk, $fs, $payload, $target);
            } catch (\Throwable $e) {
                \FluxFiles\Log::warn('FluxFiles: restore failed (restore_failed) — ' . $e->getMessage());
                throw new ApiException('Restore failed', 500, 'restore_failed');
            }
            $this->setTrashVisibility($disk, $fs, $target, true, 'public');
        } else {
            try {
                $fs->createDirectory($target); // an entirely empty folder has no payload
            } catch (\Throwable $e) { /* best effort */ }
        }

        // One index/dirs write for the whole folder, not one per entry (see bulkOpen()).
        $bulk = $this->bulkOpen($disk);
        try {
            foreach (($entry['dirs'] ?? []) as $d) {
                $rel = $this->safeRel((string) $d); // strip any traversal
                if ($rel === '') {
                    continue;
                }
                try { $fs->createDirectory($target . '/' . $rel); } catch (\Throwable $e) { /* best effort */ }
                // trackDir ignores reserved segments, so `_variants/` stays out of the index.
                $this->ctx->meta->trackDir($disk, $target . '/' . $rel);
                $this->bulkTick($disk, $bulk);
            }

            foreach (($entry['files'] ?? []) as $f) {
                $rel = $this->safeRel((string) ($f['rel'] ?? '')); // strip any traversal
                if ($rel === '') {
                    continue;
                }
                $dst = $target . '/' . $rel;
                if (!empty($f['meta'])) {
                    $this->ctx->meta->save($disk, $dst, $f['meta']);
                }
                // Rebuild the folder tree in the dirs index for real files.
                if (strpos($rel, '_variants/') === false) {
                    $this->ctx->meta->trackParents($disk, $dst);
                }
                $this->bulkTick($disk, $bulk);
            }
            $this->ctx->meta->trackDir($disk, $target);
        } finally {
            $this->bulkClose($disk, $bulk);
        }
        // Same as the file case: history comes back from the trash payload, and an
        // older entry's history is re-keyed from the original path when restoring
        // somewhere new.
        $this->moveVersionsDir($disk, $payload, $target, $fs);
        $origin = rtrim((string) ($entry['original_key'] ?? $target), '/');
        if ($origin !== $target) {
            $this->moveVersionsDir($disk, $origin, $target, $fs);
        }

        try { $fs->deleteDirectory($trashDir); } catch (\Throwable $e) { /* best effort */ }
        $this->ctx->meta->removeTrash($disk, $id);

        return ['restored' => true, 'key' => $this->outKey($target)];
    }

    /**
     * Quota + max_files for a restore. The trash lives at the disk root
     * (`_fluxfiles/trash/`), OUTSIDE a tenant prefix, so trashed bytes stop
     * counting against max_storage/max_files — without this, trash-then-restore
     * lands files past both limits. Measured from the payload actually on disk,
     * not the manifest's `size`. With no prefix the trash sits inside the
     * counted root already, so only the file count can change.
     */
    private function assertRestoreFits(string $disk, array $entry, string $trashDir, $fs): void
    {
        if ($this->ctx->quotaManager === null || ($this->ctx->claims->maxStorageMb <= 0 && $this->ctx->claims->maxFiles <= 0)) {
            return;
        }
        $bytes = 0;
        $files = 0;
        if (!empty($entry['is_dir'])) {
            $payload = $trashDir . '/payload';
            try {
                foreach ($fs->listContents($payload, true) as $item) {
                    if (!$item->isFile()) {
                        continue;
                    }
                    $bytes += (int) ($item->fileSize() ?? 0);
                    if (!ReservedPaths::isReservedKey(substr($item->path(), strlen($payload) + 1))) {
                        $files++;
                    }
                }
            } catch (\Throwable $e) {
                $bytes = (int) ($entry['size'] ?? 0); // fall back to the manifest
                $files = count($entry['files'] ?? []);
            }
        } else {
            $payload = $trashDir . '/' . basename((string) ($entry['basename'] ?? ''));
            $bytes = $this->existingSize($fs, $payload) ?? (int) ($entry['size'] ?? 0);
            $files = 1;
        }
        if (trim($this->ctx->claims->pathPrefix, '/') === '') {
            $bytes = 0;
        }
        $this->ctx->quotaManager->check(
            $disk, $this->ctx->claims->pathPrefix, $bytes, $files,
            $bytes > 0 ? $this->ctx->claims->maxStorageMb : 0,
            $files > 0 ? $this->ctx->claims->maxFiles : 0
        );
    }

    /** List trash entries the caller may see (scoped to prefix + owner). */
    public function listTrash(string $disk): array
    {
        $this->assertDisk($disk);
        $this->assertPerm('delete');
        $out = [];
        foreach ($this->ctx->meta->allTrash($disk) as $id => $e) {
            // An all-digit trash id comes back as an int array key; removeTrash() and
            // the client both expect the string id.
            $id = (string) $id;
            if (!$this->trashVisible($e)) {
                continue;
            }
            $out[] = [
                'trash_id'     => $id,
                'name'         => $e['basename'] ?? basename((string) ($e['original_key'] ?? '')),
                'original_key' => $this->outKey((string) ($e['original_key'] ?? '')),
                'is_dir'       => !empty($e['is_dir']),
                'size'         => $e['size'] ?? 0,
                'deleted_at'   => $e['deleted_at'] ?? 0,
                'deleted_by'   => $e['deleted_by'] ?? '',
            ];
        }
        usort($out, fn($a, $b) => ($b['deleted_at'] ?? 0) <=> ($a['deleted_at'] ?? 0));
        return $out;
    }

    /** Permanently delete one trash item. */
    public function purgeTrash(string $disk, string $id): array
    {
        $this->assertDisk($disk);
        $this->assertPerm('delete');
        $this->assertSafeTrashId($id);
        $entry = $this->ctx->meta->getTrash($disk, $id);
        if ($entry === null) {
            throw new ApiException('Trash item not found', 404, 'not_found');
        }
        $this->assertTrashScope($entry);
        // A hold binds to the tenant-visible path, so it must still apply after
        // the file has been soft-deleted — check the trash entry's ORIGINAL key,
        // not the internal _fluxfiles/trash/<id>/… path it currently lives at.
        $this->assertNoActiveHold($disk, (string) ($entry['original_key'] ?? ''));

        $fs = $this->ctx->disks->disk($disk);
        // Permanent delete → the version history (Versioning module) goes too,
        // same as `/delete`; otherwise "trash then purge" leaves the old bytes
        // restorable under `_fluxfiles/versions/` (erasure + storage leak).
        $this->purgeTrashedVersions($disk, ['_id' => $id] + $entry, $fs);
        // Drop the manifest entry only once the bytes are really gone; a failed delete
        // keeps the entry so the purge can be retried (it used to orphan the payload).
        try {
            $fs->deleteDirectory('_fluxfiles/trash/' . $id);
        } catch (\Throwable $e) {
            \FluxFiles\Log::warn("FluxFiles: purging trash item {$id} failed — " . $e->getMessage());
            throw new ApiException('Could not delete the trashed item', 500, 'purge_failed');
        }
        $this->ctx->meta->removeTrash($disk, $id);

        return ['purged' => true];
    }

    /**
     * Permanently delete every trash item the caller may see. Held entries are
     * SKIPPED, not aborted wholesale — a deliberate, visible trade-off (the
     * caller sees `held` in the response) rather than a silent partial success
     * or an all-or-nothing failure on one held item blocking the rest.
     */
    public function emptyTrash(string $disk): array
    {
        $this->assertDisk($disk);
        $this->assertPerm('delete');
        $fs = $this->ctx->disks->disk($disk);
        $n = 0;
        $held = 0;
        $failed = 0;
        // trash.json is rewritten once per batch window, not once per purged item.
        $bulk = $this->bulkOpen($disk);
        try {
            foreach ($this->ctx->meta->allTrash($disk) as $id => $e) {
                $id = (string) $id; // see listTrash(): all-digit ids arrive as int keys
                if (!$this->trashVisible($e)) {
                    continue;
                }
                if ($this->ctx->meta->holdBlocking($disk, (string) ($e['original_key'] ?? '')) !== null) {
                    $held++;
                    continue;
                }
                $this->purgeTrashedVersions($disk, ['_id' => (string) $id] + $e, $fs); // permanent → history goes too
                try {
                    $fs->deleteDirectory('_fluxfiles/trash/' . $id);
                } catch (\Throwable $ex) {
                    // Keep the entry (the payload is still there) and go on with the rest.
                    \FluxFiles\Log::warn("FluxFiles: emptying trash item {$id} failed — " . $ex->getMessage());
                    $failed++;
                    continue;
                }
                $this->ctx->meta->removeTrash($disk, $id);
                $n++;
                $this->bulkTick($disk, $bulk);
            }
        } finally {
            $this->bulkClose($disk, $bulk);
        }
        $out = ['purged' => $n, 'held' => $held];
        if ($failed > 0) {
            $out['failed'] = $failed;
        }
        return $out;
    }

    /**
     * Reject a trash id that could escape the `_fluxfiles/trash/` namespace when
     * used in a path. Ids are hex tokens; a tampered index (BYOB) can't turn an
     * id into a traversal payload.
     */
    private function assertSafeTrashId(string $id): void
    {
        if ($id === '' || !preg_match('/^[A-Za-z0-9_-]+$/', $id)) {
            throw new ApiException('Invalid trash id', 400, 'invalid_trash_id');
        }
    }


    /** A trash entry is visible when its origin is in scope and (owner-only) ours. */
    private function trashVisible(array $entry): bool
    {
        if (!$this->ctx->claims->isPathInScope((string) ($entry['original_key'] ?? ''))) {
            return false;
        }
        if ($this->ctx->claims->ownerOnly && ($entry['deleted_by'] ?? null) !== $this->ctx->claims->userId) {
            return false;
        }
        // A trashed dotfile stays out of a token's trash list, as it was out of its listing.
        if ($this->isHiddenForToken((string) ($entry['original_key'] ?? ''))) {
            return false;
        }
        return true;
    }

    private function assertTrashScope(array $entry): void
    {
        if (!$this->trashVisible($entry)) {
            throw new ApiException('Trash item not in scope', 403, 'forbidden');
        }
    }

    /**
     * Trash or permanently delete a list of storage keys inside one index batch.
     * Each key goes through the same scoped core as delete()/trash() — the `delete`
     * perm, scope, system-path, owner_only and legal-hold checks all apply — so a held
     * or foreign-owned key is refused, never touched.
     *
     * `$each` is called once per key, after its attempt, with the storage key, its
     * tenant-relative path and the ApiException that refused or failed it (null on
     * success). Anything other than an ApiException still propagates.
     *
     * @param string[] $keys storage keys (as returned by visibleFiles())
     * @param 'trash'|'delete' $mode
     * @param callable(string,string,?ApiException):void $each
     */
    public function removeKeys(string $disk, array $keys, string $mode, callable $each): void
    {
        if ($mode !== 'trash' && $mode !== 'delete') {
            throw new \InvalidArgumentException("removeKeys mode must be 'trash' or 'delete'");
        }
        $this->assertDisk($disk);
        $this->assertPerm('delete');
        $bulk = $this->bulkOpen($disk);
        try {
            foreach ($keys as $key) {
                $key = (string) $key;
                $error = null;
                try {
                    $mode === 'delete' ? $this->deleteScoped($disk, $key) : $this->trashScoped($disk, $key);
                } catch (ApiException $e) {
                    $error = $e;
                }
                $each($key, $this->outKey($key), $error);
                $this->bulkTick($disk, $bulk);
            }
        } finally {
            $this->bulkClose($disk, $bulk);
        }
    }
}
