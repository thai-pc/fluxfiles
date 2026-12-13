<?php

declare(strict_types=1);

namespace FluxFiles\Files;

// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- core is a WordPress-independent library (it also runs standalone): streamed file handles on storage-resident state cannot go through WP_Filesystem/wp_delete_file

use FluxFiles\FileManager;
use FluxFiles\Metadata;

/**
 * The bookkeeping that follows a write: the metadata/index sidecars, the index
 * batch and bulk windows, the version history (Versioning hooks), the cached
 * variants and the kept pre-watermark originals. Split out of FileManager unchanged.
 *
 * The S3 metadata quirks (the pending-uuid reservation in s3WriteConfig, the
 * same-disk move that only carries the index entry) live here verbatim.
 *
 * @internal Not part of the public API: reach it through FileManager.
 */
final class MetaSync
{
    private FileContext $ctx;

    public function __construct(FileContext $ctx)
    {
        $this->ctx = $ctx;
    }

    /** Erase version history of $scopedKey on permanent delete (no-op if no purger). */
    public function purgeVersions(string $disk, string $scopedKey, $fs): void
    {
        if ($this->ctx->versionPurger === null) {
            return;
        }
        try {
            ($this->ctx->versionPurger)($disk, $scopedKey, $fs);
        } catch (\Throwable $e) {
            \FluxFiles\Log::warn('FluxFiles: version purge failed — ' . $e->getMessage());
        }
    }

    /** Relocate version history from $fromKey to $toKey on rename/move (no-op if no mover). */
    public function moveVersions(string $disk, string $fromKey, string $toKey, $fs): void
    {
        if ($this->ctx->versionMover === null || $fromKey === $toKey) {
            return;
        }
        try {
            ($this->ctx->versionMover)($disk, $fromKey, $toKey, $fs);
        } catch (\Throwable $e) {
            \FluxFiles\Log::warn('FluxFiles: version move failed — ' . $e->getMessage());
        }
    }

    /**
     * Relocate the version history of every file inside a directory that has
     * ALREADY been moved from $fromDir to $toDir. Walks the destination (the
     * subtree now lives there) and maps each file back to its old key, so the
     * walk costs nothing unless a mover is wired. Variant files have no history.
     */
    public function moveVersionsDir(string $disk, string $fromDir, string $toDir, $fs): void
    {
        if ($this->ctx->versionMover === null) {
            return;
        }
        $fromDir = rtrim($fromDir, '/');
        $toDir   = rtrim($toDir, '/');
        try {
            foreach ($fs->listContents($toDir, true) as $item) {
                if (!$item->isFile()) {
                    continue;
                }
                $rel = substr($item->path(), strlen($toDir) + 1);
                if ($rel === '' || $rel === false || strpos($rel, '_variants/') !== false) {
                    continue;
                }
                $this->moveVersions($disk, $fromDir . '/' . $rel, $toDir . '/' . $rel, $fs);
            }
        } catch (\Throwable $e) {
            \FluxFiles\Log::warn('FluxFiles: version move (directory) failed — ' . $e->getMessage());
        }
    }

    /**
     * Purge the version history of every file inside a directory that is ABOUT
     * to be permanently deleted (walks it while it still exists). No-op unless a
     * purger is wired, so the free core pays for no extra listing.
     */
    public function purgeVersionsDir(string $disk, string $dir, $fs): void
    {
        if ($this->ctx->versionPurger === null) {
            return;
        }
        try {
            foreach ($fs->listContents(rtrim($dir, '/'), true) as $item) {
                if ($item->isFile() && strpos($item->path(), '_variants/') === false) {
                    $this->purgeVersions($disk, $item->path(), $fs);
                }
            }
        } catch (\Throwable $e) {
            \FluxFiles\Log::warn('FluxFiles: version purge (directory) failed — ' . $e->getMessage());
        }
    }

    /**
     * Purge the version history behind a trash entry being permanently deleted.
     * Versions are keyed by the ORIGINAL key (trash() never relocates them — the
     * payload moves to `_fluxfiles/trash/<id>/…` but the history stays under
     * dir(original_key), which is exactly why restore() to the original key keeps
     * the association intact). A trashed directory's manifest lists every file as
     * `files[].rel` under original_key, so the per-file keys are derivable here.
     */
    public function purgeTrashedVersions(string $disk, array $entry, $fs): void
    {
        if ($this->ctx->versionPurger === null) {
            return;
        }
        $origin = (string) ($entry['original_key'] ?? '');
        if ($origin === '') {
            return;
        }
        // History moved into the trash with the payload: purge exactly that.
        $id = (string) ($entry['_id'] ?? '');
        if ($id !== '' && preg_match('/^[A-Za-z0-9_-]+$/', $id)) {
            $trashDir = '_fluxfiles/trash/' . $id;
            if (empty($entry['is_dir'])) {
                $this->purgeVersions($disk, $trashDir . '/' . basename((string) ($entry['basename'] ?? '')), $fs);
            } else {
                foreach (($entry['files'] ?? []) as $f) {
                    $rel = $this->safeRel((string) ($f['rel'] ?? ''));
                    if ($rel !== '' && strpos($rel, '_variants/') === false) {
                        $this->purgeVersions($disk, $trashDir . '/payload/' . $rel, $fs);
                    }
                }
            }
        }
        // An entry trashed before history moved with it still has it under the
        // original key(s) — purge those too, unless a live file now owns that path.
        $keys = [];
        if (empty($entry['is_dir'])) {
            $keys[] = $origin;
        } else {
            foreach (($entry['files'] ?? []) as $f) {
                $rel = $this->safeRel((string) ($f['rel'] ?? '')); // strip any traversal
                if ($rel !== '' && strpos($rel, '_variants/') === false) {
                    $keys[] = rtrim($origin, '/') . '/' . $rel;
                }
            }
        }
        foreach ($keys as $key) {
            // History is keyed by path. If a NEW file has since been saved at the
            // trashed file's original path, the history there is that file's now —
            // purging this trash entry must not erase it (the versioning module
            // already hides the old owner's versions from the new file).
            try {
                if ($fs->fileExists($key)) {
                    continue;
                }
            } catch (\Throwable $e) {
                continue; // can't tell → keep history rather than destroy someone else's
            }
            $this->purgeVersions($disk, $key, $fs);
        }
    }

    /** Strip any path-traversal from a relative path read back from a manifest. */
    public function safeRel(string $rel): string
    {
        $rel = str_replace('\\', '/', $rel);
        $parts = [];
        foreach (explode('/', $rel) as $p) {
            if ($p === '' || $p === '.' || $p === '..') {
                continue;
            }
            $parts[] = $p;
        }
        return implode('/', $parts);
    }

    /**
     * @param bool $sameBytes true when the destination holds the source's exact
     *        bytes (copy/move/rename/backup), so the index entry — hash, mime, size,
     *        dimensions, dates — is carried over whole. False for "save as copy" of
     *        an EDITED image, where those describe the old bytes and must not leak.
     * @param bool $fresh true for a user-facing copy: the new file's created/modified
     *        are "now" (a move/rename keeps the original dates).
     * @param bool $moved true for move/rename: the source's owner is the owner
     *        (a leftover destination entry never decides).
     */
    public function copyMetadata(string $srcDisk, string $srcKey, string $dstDisk, string $dstKey, bool $sameBytes = true, ?array $srcMeta = null, bool $fresh = false, bool $moved = false): void
    {
        $existing = $srcMeta ?? $this->ctx->meta->get($srcDisk, $srcKey);
        if ($existing) {
            $this->ctx->meta->save($dstDisk, $dstKey, $existing);
        }
        // save() only carries the sidecar fields; without this a rename left the
        // index entry without file_hash/mime/size/dims and turned null text into "".
        if ($sameBytes) {
            $this->ctx->meta->copyIndexEntry($srcDisk, $srcKey, $dstDisk, $dstKey, $moved, $fresh);
        }
    }

    /**
     * `Metadata` for the write that creates an S3 object, from the metadata backend
     * (header fields, or the DB backend's breadcrumb) — so the object is born with
     * its headers rather than being rewritten by a self-copy right after. [] when
     * the disk or backend has nothing to add.
     */
    public function s3WriteConfig(string $disk, string $key, array $data): array
    {
        if (($this->ctx->disks->config($disk)['driver'] ?? '') !== 's3') {
            return [];
        }
        // The stored Content-Type comes from the extension, never sniffed from the
        // bytes (Flysystem's default): a `.png` whose bytes look like HTML must not be
        // served from a public bucket as text/html. Anything not safe inline (.svg,
        // .html, …) is stored with `Content-Disposition: attachment` too.
        $out = FileManager::s3TypeHeaders($key);
        $m = $this->ctx->meta->s3WriteMetadata($disk, $key, $data);
        if ($m) {
            $out['Metadata'] = $m;
        }
        return $out;
    }

    /**
     * S3 `Metadata` for an in-place write: the object's current headers carry over
     * (a PutObject replaces ALL of them, which used to drop `fm-uploaded-by` and with
     * it owner_only on S3); a NEW object is born owned by the writer. [] off S3.
     */
    public function s3WriteConfigFor(string $disk, string $key, bool $exists): array
    {
        if (($this->ctx->disks->config($disk)['driver'] ?? '') !== 's3') {
            return [];
        }
        $data = $exists ? $this->headersToCarry($disk, $key) : ['uploaded_by' => $this->ctx->claims->userId];
        return $this->s3WriteConfig($disk, $key, $data);
    }

    /**
     * The metadata a rewritten or copied S3 object takes over from $key. A failed
     * read throws, before any byte changes: writing on would blank the owner and
     * every text field.
     */
    public function headersToCarry(string $disk, string $key): array
    {
        $meta = $this->ctx->meta instanceof \FluxFiles\Metadata\StrictRead
            ? $this->ctx->meta->getStrict($disk, $key)
            : $this->ctx->meta->get($disk, $key);
        return $meta ?: [];
    }

    public function moveMetadata(string $srcDisk, string $srcKey, string $dstDisk, string $dstKey, ?array $srcMeta = null): void
    {
        // Same-disk S3: the adapter's move is a server-side copy with
        // MetadataDirective=COPY, so the headers (owner, breadcrumb, …) already
        // travelled with the bytes. Rewriting them would copy the object a second
        // time — only the index entry follows.
        if ($srcDisk === $dstDisk
            && ($this->ctx->disks->config($srcDisk)['driver'] ?? '') === 's3') {
            $this->ctx->meta->copyIndexEntry($srcDisk, $srcKey, $dstDisk, $dstKey, true);
            $this->ctx->meta->delete($srcDisk, $srcKey);
            return;
        }
        // Same disk: the save + delete become one index write.
        $batch = $srcDisk === $dstDisk;
        if ($batch) {
            $this->beginIndexBatch($srcDisk);
        }
        try {
            $this->copyMetadata($srcDisk, $srcKey, $dstDisk, $dstKey, true, $srcMeta, false, true);
            $this->ctx->meta->delete($srcDisk, $srcKey);
        } finally {
            if ($batch) {
                $this->endIndexBatch($srcDisk);
            }
        }
    }

    /**
     * Group metadata writes into one index update where the backend supports it
     * (the JSON backend rewrites its disk-wide index per write; the DB backends
     * write per row and have nothing to batch).
     */
    public function beginIndexBatch(string $disk): void
    {
        if ($this->ctx->meta instanceof Metadata\IndexBatching) {
            $this->ctx->meta->beginIndexBatch($disk);
        }
    }

    public function endIndexBatch(string $disk): void
    {
        if ($this->ctx->meta instanceof Metadata\IndexBatching) {
            $this->ctx->meta->endIndexBatch($disk);
        }
    }

    // A bulk loop (extract, folder restore, empty-trash, retention) runs inside ONE
    // index batch so the disk-wide index / dirs.json / trash.json are written once,
    // not once per entry. A batch holds the index lock, so it is renewed every
    // BULK_BATCH_ENTRIES entries or BULK_BATCH_SECONDS: the held changes are written
    // and the lock is handed back for a moment, so other requests aren't starved
    // for the minutes a large bulk run can take.
    private const BULK_BATCH_ENTRIES = 500;

    private const BULK_BATCH_SECONDS = 5.0;

    /** @return array{open:bool,n:int,t:float} */
    public function bulkOpen(string $disk): array
    {
        $this->beginIndexBatch($disk);
        return ['open' => true, 'n' => 0, 't' => microtime(true)];
    }

    /** Count one finished entry; renew the batch when the window is used up. */
    public function bulkTick(string $disk, array &$b): void
    {
        if (!$b['open'] || ++$b['n'] < self::BULK_BATCH_ENTRIES && microtime(true) - $b['t'] < self::BULK_BATCH_SECONDS) {
            return;
        }
        if ($this->ctx->meta instanceof Metadata\IndexBatching) {
            $this->ctx->meta->checkpointIndexBatch($disk); // also when an outer batch holds the lock
        }
        $b['open'] = false;
        $this->endIndexBatch($disk);
        $b = $this->bulkOpen($disk);
    }

    /**
     * Hand the batch (and its index lock) back before slow per-entry work — scans,
     * inflating a big entry, variant generation — so one heavy entry can't block
     * every other writer on the disk for its whole duration. The held changes are
     * written; bulkResume() re-opens a window for the next metadata writes.
     */
    public function bulkPause(string $disk, array &$b): void
    {
        if ($b['open']) {
            $b['open'] = false;
            $this->endIndexBatch($disk);
        }
    }

    public function bulkResume(string $disk, array &$b): void
    {
        if (!$b['open']) {
            $b = $this->bulkOpen($disk);
        }
    }

    /** Entries above this are treated as slow (inflate/scan/variants) and run outside the index lock. */
    public const BULK_SLOW_BYTES = 2097152;

    /** Ends the batch (flushing what landed) — call from a `finally`. */
    public function bulkClose(string $disk, array &$b): void
    {
        if ($b['open']) {
            $b['open'] = false;
            $this->endIndexBatch($disk);
        }
    }

    /**
     * Public, exception-safe form of the index batch for modules that issue
     * several FileManager writes on one disk (Backup's per-file
     * writeScopedStream() + attachCopiedFile()): everything inside $fn is one
     * index read + one index write. Re-entrant (nests with FileManager's own
     * batches), always ends the batch in `finally` (so the index is flushed and
     * the lock released even when $fn throws), and a plain passthrough on
     * backends with nothing to batch (the DB backends write per row).
     *
     * @template T
     * @param callable():T $fn
     * @return T
     */
    public function withIndexBatch(string $disk, callable $fn)
    {
        $this->beginIndexBatch($disk);
        try {
            return $fn();
        } finally {
            $this->endIndexBatch($disk);
        }
    }

    public function copyVariants(string $srcDisk, string $srcKey, string $dstDisk, string $dstKey): void
    {
        $this->transferVariants($srcDisk, $srcKey, $dstDisk, $dstKey, false);
    }

    public function moveVariants(string $srcDisk, string $srcKey, string $dstDisk, string $dstKey): void
    {
        $this->transferVariants($srcDisk, $srcKey, $dstDisk, $dstKey, true);
        // Not moved: they are a cache keyed by name + mtime, rebuilt on demand at the new path.
        $this->deleteTransformCache($srcDisk, $srcKey);
    }

    /**
     * Drop the on-demand /img transforms cached for ONE file: the `<name>_w…` entries of
     * its folder's `_variants/` (ImageOptimizer::transformCacheKey()). They are keyed by
     * the file name, so without this a delete, trash, rename or move left resized copies
     * of the file behind at its old location (a trashed image stayed viewable that way).
     * The pattern is anchored on the exact key shape, so another file whose name merely
     * starts with this one's (`a.png_w4`) keeps its cache. Best effort.
     */
    public function deleteTransformCache(string $disk, string $key): void
    {
        $dir = dirname($key);
        $variantsDir = ($dir !== '.' && $dir !== '') ? $dir . '/_variants' : '_variants';
        $pattern = '/^' . preg_quote(pathinfo($key, PATHINFO_BASENAME), '/')
            . '_w\d+(?:_h\d+)?_q\d+(?:_cover)?_[A-Za-z0-9]{0,12}(?:_[A-Za-z0-9]{1,12})?\.(?:webp|avif)$/';
        try {
            $fs = $this->ctx->disks->disk($disk);
            if (!$fs->directoryExists($variantsDir)) {
                return;
            }
            foreach ($fs->listContents($variantsDir, false) as $item) {
                if ($item->isFile() && preg_match($pattern, basename($item->path())) === 1) {
                    try {
                        $fs->delete($item->path());
                    } catch (\Throwable $e) {
                        // Best effort cleanup
                    }
                }
            }
        } catch (\Throwable $e) {
            // Best effort cleanup
        }
    }

    public function transferVariants(
        string $srcDisk,
        string $srcKey,
        string $dstDisk,
        string $dstKey,
        bool $deleteSource
    ): void {
        $srcFs = $this->ctx->disks->disk($srcDisk);
        $dstFs = $this->ctx->disks->disk($dstDisk);
        $sizes = ['thumb', 'medium', 'large'];

        // Cross-disk with a scanner wired: don't stream raw `_variants/` bytes from a
        // possibly-unscanned source disk into a scanned one. Variants are a
        // regenerable cache, so skipping is safe (same-disk transfers are unaffected).
        if ($srcDisk !== $dstDisk && ($this->ctx->virusScanner !== null || $this->ctx->dlpScanner !== null)) {
            return;
        }

        foreach ($sizes as $size) {
            $srcVariant = $this->variantKey($srcKey, $size);
            $dstVariant = $this->variantKey($dstKey, $size);

            try {
                if (!$srcFs->fileExists($srcVariant)) {
                    continue;
                }

                $stream = $srcFs->readStream($srcVariant);
                try {
                    $dstFs->writeStream($dstVariant, $stream);
                } finally {
                    if (is_resource($stream)) {
                        fclose($stream);
                    }
                }

                if ($deleteSource) {
                    $srcFs->delete($srcVariant);
                }
            } catch (\Throwable $e) {
                \FluxFiles\Log::warn("FluxFiles: Variant transfer failed ({$size}) — " . $e->getMessage());
            }
        }
    }

    public function deleteVariants(string $disk, string $key): void
    {
        $this->deleteTransformCache($disk, $key);
        $fs = $this->ctx->disks->disk($disk);
        $sizes = ['thumb', 'medium', 'large'];
        foreach ($sizes as $size) {
            // Delete both the current (extension-aware) and legacy (extension-less)
            // variant keys so old caches don't linger after the naming change.
            foreach ([$this->variantKey($key, $size), $this->legacyVariantKey($key, $size)] as $variant) {
                try {
                    if ($fs->fileExists($variant)) {
                        $fs->delete($variant);
                    }
                } catch (\Throwable $e) {
                    // Best effort cleanup
                }
            }
        }
    }

    public function deleteVariantsDir(string $disk, string $dirPath): void
    {
        $fs = $this->ctx->disks->disk($disk);
        $variantsDir = ($dirPath !== '.' && $dirPath !== '') ? $dirPath . '/_variants' : '_variants';
        try {
            if ($fs->directoryExists($variantsDir)) {
                $fs->deleteDirectory($variantsDir);
            }
        } catch (\Throwable $e) {
            // Best effort cleanup
        }
    }

    public function variantKey(string $key, string $size): string
    {
        $dir = dirname($key);
        // Full filename incl. extension so `a.jpg` and `a.png` don't share variants.
        // Must match ImageOptimizer::process(). (Legacy extension-less variants from
        // before this change are orphaned — harmless cache, cleaned by deleteVariants.)
        $basename = pathinfo($key, PATHINFO_BASENAME);
        $variantsDir = ($dir !== '.' && $dir !== '') ? $dir . '/_variants' : '_variants';
        return $variantsDir . '/' . $basename . '_' . $size . '.webp';
    }

    /** Legacy (pre-extension) variant key — extension-less basename. Used only to
     *  clean up old variants on delete so they don't linger after the naming change. */
    public function legacyVariantKey(string $key, string $size): string
    {
        $dir = dirname($key);
        $basename = pathinfo($key, PATHINFO_FILENAME);
        $variantsDir = ($dir !== '.' && $dir !== '') ? $dir . '/_variants' : '_variants';
        return $variantsDir . '/' . $basename . '_' . $size . '.webp';
    }

    /** Storage key of the kept pre-watermark original for an (already-scoped) image. */
    public function watermarkBackupKey(string $scopedKey): string
    {
        return '_fluxfiles/originals/' . ltrim($scopedKey, '/');
    }

    /** Sidecar holding sha256 of the burned file the backup belongs to. */
    public function watermarkSumKey(string $scopedKey): string
    {
        return '_fluxfiles/originals.sum/' . ltrim($scopedKey, '/');
    }

    /**
     * A kept original may be restored/re-burned only while it belongs to the file
     * currently at the key: backup present AND (sidecar absent = legacy backup, or
     * sidecar == sha256 of the current bytes). Stops a stale backup left by a deleted
     * file from resurrecting onto, or overwriting, an unrelated file at the same key.
     */
    public function watermarkBackupValid($fs, string $scopedKey): bool
    {
        try {
            if (!$fs->fileExists($this->watermarkBackupKey($scopedKey))) {
                return false;
            }
            $sumKey = $this->watermarkSumKey($scopedKey);
            if (!$fs->fileExists($sumKey)) {
                // Legacy backup (older cores never deleted it with the file and wrote no
                // sidecar): nothing durable ties it to the file now at this key (the
                // `watermarked` meta flag is not persisted by get()), so it may belong to
                // a deleted file of another user. Never trust it: drop it on first touch.
                $this->deleteWatermarkBackup('', $scopedKey, $fs);
                return false;
            }
            $stream = $fs->readStream($scopedKey);
            if (!is_resource($stream)) {
                return false;
            }
            $ctx = hash_init('sha256');
            hash_update_stream($ctx, $stream);
            fclose($stream);
            return hash_equals(trim((string) $fs->read($sumKey)), hash_final($ctx));
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Best-effort: drop the pre-watermark original kept for $scopedKey. */
    public function deleteWatermarkBackup(string $disk, string $scopedKey, $fs = null): void
    {
        try {
            $fs = $fs ?? $this->ctx->disks->disk($disk);
            foreach ([$this->watermarkBackupKey($scopedKey), $this->watermarkSumKey($scopedKey)] as $k) {
                if ($fs->fileExists($k)) {
                    $fs->delete($k);
                }
            }
        } catch (\Throwable $e) {
            // best effort
        }
    }

    /** Best-effort: drop every kept original under a folder. */
    public function deleteWatermarkBackupsDir(string $disk, string $scopedDir): void
    {
        try {
            $fs = $this->ctx->disks->disk($disk);
            foreach ([$this->watermarkBackupKey(rtrim($scopedDir, '/')), $this->watermarkSumKey(rtrim($scopedDir, '/'))] as $d) {
                if ($fs->directoryExists($d)) {
                    $fs->deleteDirectory($d);
                }
            }
        } catch (\Throwable $e) {
            // best effort
        }
    }

    /** Best-effort: re-key the kept original when its file is renamed/moved. */
    public function moveWatermarkBackup(string $disk, string $from, string $to): void
    {
        try {
            $fs = $this->ctx->disks->disk($disk);
            foreach ([[$this->watermarkBackupKey($from), $this->watermarkBackupKey($to)],
                      [$this->watermarkSumKey($from), $this->watermarkSumKey($to)]] as [$k, $t]) {
                if ($fs->fileExists($k)) {
                    $fs->move($k, $t);
                }
            }
        } catch (\Throwable $e) {
            \FluxFiles\Log::warn('FluxFiles: watermark backup move failed — ' . $e->getMessage());
        }
    }

    /**
     * Best-effort: re-key every kept original under a folder that was renamed/moved.
     * $moveDirectoryTree is Transfer::moveDirectoryTree (passed in so MetaSync does not depend on Transfer).
     */
    public function moveWatermarkBackupsDir(string $disk, string $fromDir, string $toDir, callable $moveDirectoryTree): void
    {
        try {
            $fs = $this->ctx->disks->disk($disk);
            foreach ([[$this->watermarkBackupKey(rtrim($fromDir, '/')), $this->watermarkBackupKey(rtrim($toDir, '/'))],
                      [$this->watermarkSumKey(rtrim($fromDir, '/')), $this->watermarkSumKey(rtrim($toDir, '/'))]] as [$f, $t]) {
                if ($fs->directoryExists($f)) {
                    $moveDirectoryTree($disk, $fs, $f, $t);
                }
            }
        } catch (\Throwable $e) {
            \FluxFiles\Log::warn('FluxFiles: watermark backup move (directory) failed — ' . $e->getMessage());
        }
    }

    /**
     * Descriptive metadata + content hash for a file a module wrote through
     * writeScopedFile()/writeScopedStream(), in ONE index write — what upload()
     * records, so list() carries mime/width/height (→ img_srcset, select payload)
     * and duplicate detection sees the file. Ownership: a NEW file is owned by the
     * acting user like an upload (owner_only stays consistent); an overwrite sends
     * neither `uploaded_by` nor `created`, and the save() merge keeps the existing
     * owner and any user-entered title/alt/caption/tags.
     *
     * @param array<int,mixed>|null $dims getimagesize() result
     */
    public function recordModuleWrite(string $disk, string $key, bool $isNew, int $size, ?string $hash, ?string $mime, ?array $dims): void
    {
        $attrs = ['size' => $size, 'modified' => time()];
        if ($isNew) {
            $attrs['uploaded_by'] = $this->ctx->claims->userId;
            $attrs['created'] = time();
        }
        if ($mime !== null) {
            $attrs['mime'] = $mime;
        }
        if ($dims !== null && isset($dims[0], $dims[1])) {
            $attrs['width']  = (int) $dims[0];
            $attrs['height'] = (int) $dims[1];
        }
        $this->beginIndexBatch($disk);
        try {
            if ($hash !== null) {
                $this->ctx->meta->saveHash($disk, $key, $hash);
            }
            $this->ctx->meta->save($disk, $key, $attrs);
        } finally {
            $this->endIndexBatch($disk);
        }
    }
}
