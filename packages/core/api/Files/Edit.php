<?php

declare(strict_types=1);

namespace FluxFiles\Files;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- JSON API exceptions: the message travels in the JSON error envelope and is never rendered as HTML
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fread, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.WP.AlternativeFunctions.unlink_unlink -- core is a WordPress-independent library (it also runs standalone): streamed file handles on storage-resident state cannot go through WP_Filesystem/wp_delete_file

use FluxFiles\ApiException;
use FluxFiles\StorageMetadataHandler;
use FluxFiles\TempDir;

/**
 * Edits to a file that already exists: crop, burn-in watermark (+ remove), AI
 * tagging, the editor's getContent, SFTP get/set mode, and the on-demand virus
 * scan of a stored file. Split out of FileManager unchanged.
 *
 * @internal Not part of the public API: reach it through FileManager.
 */
final class Edit
{
    private FileContext $ctx;

    private AccessPolicy $access;

    private NamePolicy $names;

    private MetaSync $metaSync;

    private MediaUrl $media;

    private Uploads $uploads;

    /** Max bytes the code editor will read/write (config files are small); its single home is Uploads. */
    private const MAX_EDIT_BYTES = Uploads::MAX_EDIT_BYTES;

    /** Largest stored file scanForViruses() stages to a temp file for the scanner. */
    private const SCAN_MAX_BYTES = 512 * 1024 * 1024;

    public function __construct(FileContext $ctx, AccessPolicy $access, NamePolicy $names, MetaSync $metaSync, MediaUrl $media, Uploads $uploads)
    {
        $this->ctx = $ctx;
        $this->access = $access;
        $this->names = $names;
        $this->metaSync = $metaSync;
        $this->media = $media;
        $this->uploads = $uploads;
    }

    private function assertDisk(string $disk): void
    {
        $this->access->assertDisk($disk);
    }

    private function assertNoActiveHold(string $disk, string $scopedPath): void
    {
        $this->access->assertNoActiveHold($disk, $scopedPath);
    }

    private function assertNotHidden(string $scopedPath): void
    {
        $this->access->assertNotHidden($scopedPath);
    }

    private function assertNotSystem(string $scopedPath, string $disk = ''): void
    {
        $this->access->assertNotSystem($scopedPath, $disk);
    }

    private function assertOwner(string $disk, string $scopedPath): void
    {
        $this->access->assertOwner($disk, $scopedPath);
    }

    private function assertOwnsTree(string $disk, string $scopedDir, bool $failClosed = false): void
    {
        $this->access->assertOwnsTree($disk, $scopedDir, $failClosed);
    }

    private function assertPerm(string $perm): void
    {
        $this->access->assertPerm($perm);
    }

    private function assertTargetAvailable($fs, string $target): void
    {
        $this->names->assertTargetAvailable($fs, $target);
    }

    private function validateUploadName(string $name, int $sizeBytes = 0): void
    {
        $this->names->validateUploadName($name, $sizeBytes);
    }

    private function scopedPath(string $path): string
    {
        return $this->access->scopedPath($path);
    }

    private function outKey(string $key): string
    {
        return $this->access->outKey($key);
    }

    private function unscopeItems(array $items): array
    {
        return $this->access->unscopeItems($items);
    }

    private function downloadUrl(string $disk, string $key, ?string $version = null): ?string
    {
        return $this->media->downloadUrl($disk, $key, $version);
    }

    private function variantUrls(string $disk, array $processed): ?array
    {
        return $this->media->variantUrls($disk, $processed);
    }

    private function copyMetadata(string $srcDisk, string $srcKey, string $dstDisk, string $dstKey, bool $sameBytes = true, ?array $srcMeta = null, bool $fresh = false, bool $moved = false): void
    {
        $this->metaSync->copyMetadata($srcDisk, $srcKey, $dstDisk, $dstKey, $sameBytes, $srcMeta, $fresh, $moved);
    }

    private function s3WriteConfigFor(string $disk, string $key, bool $exists): array
    {
        return $this->metaSync->s3WriteConfigFor($disk, $key, $exists);
    }

    private function watermarkBackupKey(string $scopedKey): string
    {
        return $this->metaSync->watermarkBackupKey($scopedKey);
    }

    private function watermarkSumKey(string $scopedKey): string
    {
        return $this->metaSync->watermarkSumKey($scopedKey);
    }

    private function watermarkBackupValid($fs, string $scopedKey): bool
    {
        return $this->metaSync->watermarkBackupValid($fs, $scopedKey);
    }

    private function deleteWatermarkBackup(string $disk, string $scopedKey, $fs = null): void
    {
        $this->metaSync->deleteWatermarkBackup($disk, $scopedKey, $fs);
    }

    private function writeScopedFile(string $disk, string $scopedPath, string $content): void
    {
        $this->uploads->writeScopedFile($disk, $scopedPath, $content);
    }

    private function writeScopedContent(string $disk, string $scopedPath, string $content, ?callable $beforeWrite): void
    {
        $this->uploads->writeScopedContent($disk, $scopedPath, $content, $beforeWrite);
    }

    /**
     * @param string  $disk
     * @param string  $path
     * @param int     $x
     * @param int     $y
     * @param int     $width
     * @param int     $height
     * @param ?string $savePath If set, save cropped version as a new file; otherwise overwrite
     * @return array
     */
    public function cropImage(
        string $disk,
        string $path,
        int $x,
        int $y,
        int $width,
        int $height,
        ?string $savePath = null
    ): array {
        $this->assertDisk($disk);
        $this->assertPerm('write');

        $scopedSrc = $this->scopedPath($path);
        $this->assertNotSystem($scopedSrc, $disk);
        $this->assertNotHidden($scopedSrc);
        $this->assertOwner($disk, $scopedSrc);
        $fs = $this->ctx->disks->disk($disk);

        // Every destination rule runs BEFORE the (expensive) read + decode, so a
        // refused crop costs nothing.
        $ext = strtolower(pathinfo($scopedSrc, PATHINFO_EXTENSION));
        $format = in_array($ext, ['jpg', 'jpeg']) ? 'jpg' : ($ext === 'webp' ? 'webp' : 'png');

        $scopedDst = $savePath ? $this->scopedPath($savePath) : $scopedSrc;
        $this->assertNotSystem($scopedDst, $disk);
        $this->assertNotHidden($scopedDst);
        if ($savePath !== null) {
            // Extension is immutable — a "save as" crop keeps the source format,
            // same rule applyWatermark() enforces.
            if (strtolower(pathinfo($scopedDst, PATHINFO_EXTENSION)) !== $ext) {
                throw new ApiException('Cannot change the file extension', 422, 'ext_changed');
            }
            $this->validateUploadName(basename($scopedDst), 0);
            // "Save as" to a different path must not silently clobber an existing file
            // (in-place crop, where dst == src, is still allowed to overwrite).
            if ($scopedDst !== $scopedSrc) {
                $this->assertTargetAvailable($fs, $scopedDst);
            }
        }
        if ($scopedDst === $scopedSrc) {
            // An in-place crop rewrites the held record's bytes — refuse before decoding.
            $this->assertNoActiveHold($disk, $scopedSrc);
        }

        $imageData = $fs->read($scopedSrc);
        $result = $this->ctx->imageOptimizer->crop($imageData, $x, $y, $width, $height, $format);
        $this->writeScopedFile($disk, $scopedDst, $result['data']);
        if ($scopedDst !== $scopedSrc) {
            // "Save as copy" creates a new file — carry over metadata (title/tags/
            // uploaded_by) and register it in the search + folder index, same as copy().
            $this->copyMetadata($disk, $scopedSrc, $disk, $scopedDst, false);
            $this->ctx->meta->trackParents($disk, $scopedDst);
        }

        $tmpFile = TempDir::file('ffcrop_');
        file_put_contents($tmpFile, $result['data']);

        $variants = null;
        try {
            $variants = $this->variantUrls($disk, $this->ctx->imageOptimizer->process($fs, $scopedDst, $tmpFile));
        } catch (\Throwable $e) {
            \FluxFiles\Log::warn('FluxFiles: Variant regeneration after crop failed — ' . $e->getMessage());
        } finally {
            @unlink($tmpFile);
        }

        return $this->unscopeItems([[
            'key'      => $this->outKey($scopedDst),
            'url'      => $this->downloadUrl($disk, $scopedDst),
            'width'    => $result['width'],
            'height'   => $result['height'],
            'variants' => $variants,
        ]])[0];
    }

    /**
     * Burn a watermark into an image and save it (in place or "save as"). The free
     * drag-and-drop editor counterpart to the on-the-fly /img overlay. $wm carries
     * {type, logo_data|text, x, y, scale|font_size, opacity, color}. Mirrors
     * cropImage: write perm + owner + extension-immutable + variant regen.
     *
     * @param array<string,mixed> $wm
     * @return array<string,mixed>
     */
    public function applyWatermark(string $disk, string $path, array $wm, ?string $savePath = null): array
    {
        $this->assertDisk($disk);
        $this->assertPerm('write');

        // Burn-in and the serve-time OVERLAY are mutually exclusive. An overlay
        // token is preview-only (the clean file is withheld), so burning a second
        // mark INTO a file you can't even retrieve would just double-watermark it.
        // Burn in with a normal, downloadable token instead.
        if ($this->ctx->claims->watermark !== null) {
            throw new ApiException('Burn-in is not available on a preview/overlay-watermark token', 409, 'watermark_overlay_active');
        }

        $scopedSrc = $this->scopedPath($path);
        $this->assertNotSystem($scopedSrc, $disk);
        $this->assertNotHidden($scopedSrc);
        $this->assertOwner($disk, $scopedSrc);
        $fs = $this->ctx->disks->disk($disk);
        if (!$fs->fileExists($scopedSrc)) {
            throw new ApiException('File not found', 404, 'not_found');
        }
        if (!$this->ctx->imageOptimizer->isImage($scopedSrc)) {
            throw new ApiException('Not an image', 415, 'not_image');
        }

        $ext = strtolower(pathinfo($scopedSrc, PATHINFO_EXTENSION));
        $format = in_array($ext, ['jpg', 'jpeg'], true) ? 'jpg' : ($ext === 'webp' ? 'webp' : 'png');

        $scopedDst = $savePath ? $this->scopedPath($savePath) : $scopedSrc;
        $this->assertNotSystem($scopedDst, $disk);
        $this->assertNotHidden($scopedDst);
        $inPlace = ($scopedDst === $scopedSrc);
        if ($inPlace) {
            // A burn-in rewrites the held record's bytes — refuse before the
            // original is snapshotted, not after.
            $this->assertNoActiveHold($disk, $scopedSrc);
        } else {
            // Every destination rule runs before the burn, so a refused "save as"
            // costs nothing.
            // Extension is immutable — a watermarked copy keeps the source format.
            if (strtolower(pathinfo($scopedDst, PATHINFO_EXTENSION)) !== $ext) {
                throw new ApiException('Cannot change the file extension', 422, 'ext_changed');
            }
            $this->validateUploadName(basename($scopedDst), 0);
            $this->assertTargetAvailable($fs, $scopedDst);
        }

        // Non-destructive burn-in: keep the true original so re-editing never STACKS
        // a second mark and "Remove watermark" can restore it (the model every
        // serious tool uses — Image Watermark / Easy Watermark / Envira). The
        // backup is made once, before the first in-place burn; re-edits then read
        // FROM the clean original, not the already-watermarked file.
        $backupKey = $this->watermarkBackupKey($scopedSrc);
        // A backup only counts while it still belongs to THIS file's current bytes
        // (see watermarkBackupValid); a stale leftover is overwritten on the first burn.
        $hasBackup = $this->watermarkBackupValid($fs, $scopedSrc);
        // Always burn from the clean original when we have one (re-edit = re-burn
        // from scratch at the new position), else from the source itself.
        $sourceBytes = $hasBackup ? (string) $fs->read($backupKey) : (string) $fs->read($scopedSrc);
        $result = $this->ctx->imageOptimizer->burnWatermark($sourceBytes, $wm, $format);

        // The first in-place burn snapshots the original — but only once the write has
        // passed quota and the scanners (a refused burn must not leave an orphan backup
        // that no quota counts), so it runs as the write's before-write step.
        $makeBackup = ($inPlace && !$hasBackup)
            // INTERNAL_WRITE: on a public native-AWS disk every write defaults to public-read,
            // which would publish the un-watermarked original next to the watermarked file.
            ? fn() => $fs->write($backupKey, $sourceBytes, StorageMetadataHandler::INTERNAL_WRITE)
            : null;
        try {
            $this->writeScopedContent($disk, $scopedDst, $result['data'], $makeBackup);
        } catch (\Throwable $e) {
            if ($makeBackup !== null) {
                $this->deleteWatermarkBackup($disk, $scopedSrc, $fs); // a failed write must not strand the snapshot it just took
            }
            throw $e;
        }
        if ($inPlace) {
            // Flag so the UI can offer "Remove watermark" (restore from backup).
            $this->ctx->meta->save($disk, $scopedDst, ['watermarked' => true]);
            // Bind the backup to the bytes just burned, so it can never be restored
            // onto a different file that later reuses this key.
            // A backup without its sidecar is never trusted, so if the sidecar can't be
            // written, drop the backup too (the burn stays, "remove watermark" is lost).
            try {
                $fs->write($this->watermarkSumKey($scopedDst), hash('sha256', (string) $result['data']), StorageMetadataHandler::INTERNAL_WRITE);
            } catch (\Throwable $e) {
                $this->deleteWatermarkBackup($disk, $scopedDst);
            }
        } else {
            // "Save as copy" creates a new file — carry over metadata (title/tags/
            // uploaded_by) and register it in the search + folder index, same as copy().
            $this->copyMetadata($disk, $scopedSrc, $disk, $scopedDst, false);
            $this->ctx->meta->trackParents($disk, $scopedDst);
        }

        // Regenerate variants for the new bytes (best-effort), like cropImage.
        $tmpFile = TempDir::file('ffwm_');
        $variants = null;
        try {
            file_put_contents($tmpFile, $result['data']);
            $variants = $this->variantUrls($disk, $this->ctx->imageOptimizer->process($fs, $scopedDst, $tmpFile));
        } catch (\Throwable $e) {
            \FluxFiles\Log::warn('FluxFiles: Variant regen after watermark failed — ' . $e->getMessage());
        } finally {
            @unlink($tmpFile);
        }

        return $this->unscopeItems([[
            'key'      => $this->outKey($scopedDst),
            'url'      => $this->downloadUrl($disk, $scopedDst),
            'width'    => $result['width'],
            'height'   => $result['height'],
            'variants' => $variants,
            'watermarked' => $inPlace ? true : null,
        ]])[0];
    }

    /**
     * Remove an in-place burned-in watermark by restoring the kept original
     * (the non-destructive counterpart to applyWatermark). 404 when the image was
     * never watermarked in place (no backup to restore). Write perm + owner +
     * variant regen, mirroring applyWatermark.
     *
     * @return array<string,mixed>
     */
    public function removeWatermark(string $disk, string $path): array
    {
        $this->assertDisk($disk);
        $this->assertPerm('write');

        $scoped = $this->scopedPath($path);
        $this->assertNotSystem($scoped, $disk);
        $this->assertNotHidden($scoped);   // as watermark() does
        $fs = $this->ctx->disks->disk($disk);
        // Must target an existing file: otherwise a stale backup would RECREATE a
        // deleted file (bypassing owner_only, quota and scanning).
        if (!$fs->fileExists($scoped)) {
            throw new ApiException('File not found', 404, 'not_found');
        }
        $this->assertOwner($disk, $scoped);
        $this->assertNoActiveHold($disk, $scoped);

        $backupKey = $this->watermarkBackupKey($scoped);
        if (!$this->watermarkBackupValid($fs, $scoped)) {
            throw new ApiException('No watermark to remove', 404, 'no_watermark_backup');
        }
        // Not scanned on purpose: this puts back the system-written backup of this very
        // file in place (no new object), like move()/trash restore.
        $original = (string) $fs->read($backupKey);
        $fs->write($scoped, $original, $this->s3WriteConfigFor($disk, $scoped, true));
        $fs->delete($backupKey);
        $this->deleteWatermarkBackup($disk, $scoped); // sidecar
        $this->ctx->meta->save($disk, $scoped, ['watermarked' => false]);

        // Regenerate variants from the restored original (best-effort).
        $tmpFile = TempDir::file('ffwm_');
        $variants = null;
        try {
            file_put_contents($tmpFile, $original);
            $variants = $this->variantUrls($disk, $this->ctx->imageOptimizer->process($fs, $scoped, $tmpFile));
        } catch (\Throwable $e) {
            \FluxFiles\Log::warn('FluxFiles: Variant regen after watermark removal failed — ' . $e->getMessage());
        } finally {
            @unlink($tmpFile);
        }

        return $this->unscopeItems([[
            'key'      => $this->outKey($scoped),
            'url'      => $this->downloadUrl($disk, $scoped),
            'variants' => $variants,
            'watermarked' => false,
        ]])[0];
    }

    public function aiTag(string $disk, string $path): array
    {
        $this->assertDisk($disk);
        $this->assertPerm('write');

        if ($this->ctx->aiTagger === null) {
            throw new ApiException('AI tagging is not configured', 400, 'ai_not_configured');
        }

        $scoped = $this->scopedPath($path);
        $this->assertNotSystem($scoped);
        $this->assertNotHidden($scoped);
        $this->assertOwner($disk, $scoped);
        // It rewrites title/alt/caption/tags — the same metadata edit the
        // metadata endpoints refuse on a held file.
        $this->assertNoActiveHold($disk, $scoped);
        $fs = $this->ctx->disks->disk($disk);

        $name = basename($scoped);
        if (!$this->ctx->imageOptimizer->isImage($name)) {
            throw new ApiException('AI tagging is only available for images', 400, 'ai_images_only');
        }

        $imageData = $fs->read($scoped);
        $mime = $fs->mimeType($scoped);

        $aiResult = $this->ctx->aiTagger->analyze($imageData, $mime);
        $existing = $this->ctx->meta->get($disk, $scoped);

        // Merge instead of clobber: a re-tag (or a second AI provider) must not wipe
        // tags the user added by hand. Dedup case-insensitively, keep first-seen casing.
        $mergedTags = array_values(array_filter(array_map('trim', explode(',', (string) ($existing['tags'] ?? '')))));
        $seen = array_map('strtolower', $mergedTags);
        foreach (($aiResult['tags'] ?? []) as $tag) {
            $tag = trim((string) $tag);
            if ($tag === '' || in_array(strtolower($tag), $seen, true)) {
                continue;
            }
            $mergedTags[] = $tag;
            $seen[] = strtolower($tag);
        }

        $data = [
            'title'    => (!empty($existing['title'])) ? $existing['title'] : ($aiResult['title'] ?? null),
            'alt_text' => (!empty($existing['alt_text'])) ? $existing['alt_text'] : ($aiResult['alt_text'] ?? null),
            'caption'  => (!empty($existing['caption'])) ? $existing['caption'] : ($aiResult['caption'] ?? null),
            'tags'     => implode(', ', $mergedTags),
        ];

        $this->ctx->meta->save($disk, $scoped, $data);

        return [
            'tags'     => $mergedTags,
            'title'    => $data['title'],
            'alt_text' => $data['alt_text'],
            'caption'  => $data['caption'],
        ];
    }

    /**
     * Read a file's text content for the in-browser editor. Read perm; size-capped
     * (MAX_EDIT_BYTES → 413) and binary-guarded (a NUL byte → 415). Works on any
     * disk via Flysystem.
     *
     * @return array{path:string,content:string,size:int}
     */
    public function getContent(string $disk, string $path): array
    {
        $this->assertDisk($disk);
        $this->assertPerm('read');
        if (!$this->ctx->claims->allowDownload) {
            throw new ApiException('Downloading the original is not allowed', 403, 'download_forbidden');
        }
        $scoped = $this->scopedPath($path);
        $this->assertNotSystem($scoped);
        $this->assertNotHidden($scoped);

        $fs = $this->ctx->disks->disk($disk);
        if (!$fs->fileExists($scoped)) {
            throw new ApiException('File not found', 404, 'not_found');
        }
        $size = (int) ($fs->fileSize($scoped) ?? 0);
        if ($size > self::MAX_EDIT_BYTES) {
            throw new ApiException('File is too large to edit', 413, 'edit_too_large',
                ['max_mb' => round(self::MAX_EDIT_BYTES / 1048576)]);
        }
        $content = (string) $fs->read($scoped);
        if (strpos($content, "\0") !== false) {
            throw new ApiException('This is not a text file', 415, 'not_text');
        }
        return ['path' => $path, 'content' => $content, 'size' => strlen($content)];
    }

    /**
     * Read the Unix permission mode of a file/dir on an SFTP disk (cPanel-style
     * file permissions). Returns the 3-digit octal string (e.g. "644"). SFTP only
     * — S3 has no Unix modes, local serves web uploads.
     *
     * @return array{path:string,mode:string}
     */
    public function getMode(string $disk, string $path): array
    {
        $this->assertDisk($disk);
        $this->assertPerm('read');
        $scoped = $this->scopedPath($path);
        $this->assertNotSystem($scoped);
        $this->assertNotHidden($scoped);

        [$conn, $root] = $this->ctx->disks->sftpConnection($disk);
        $location = ($root !== '' ? $root . '/' : '') . $scoped;
        $stat = $conn->stat($location);
        if (!is_array($stat) || !isset($stat['mode'])) {
            throw new ApiException('File not found', 404, 'not_found');
        }
        return ['path' => $path, 'mode' => sprintf('%03o', $stat['mode'] & 0777)];
    }

    /**
     * Set the Unix permission mode of one file/dir on an SFTP disk. $mode is an
     * octal string ("644", "0755", "700"); only the low 0777 bits are applied.
     * Not recursive (one entry at a time — avoids broad accidents). Write perm
     * required.
     *
     * @return array{path:string,mode:string}
     */
    public function setMode(string $disk, string $path, string $mode): array
    {
        $this->assertDisk($disk);
        $this->assertPerm('write');
        if (!preg_match('/^0?[0-7]{3}$/', $mode)) {
            throw new ApiException('Invalid mode: use a 3-digit octal like 644 or 755', 422, 'invalid_mode');
        }
        $scoped = $this->scopedPath($path);
        $this->assertNotSystem($scoped, $disk);
        $this->assertNotHidden($scoped);
        // assertOwner() skips directories and an empty path resolves to the tenant
        // root, so under owner_only a directory chmod would otherwise reach a folder
        // of other people's files. The root itself is never a chmod target.
        if (trim($this->outKey($scoped), '/') === '') {
            throw new ApiException('The root folder permissions cannot be changed', 403, 'chmod_root_forbidden');
        }
        $this->assertOwner($disk, $scoped);
        $this->assertNoActiveHold($disk, $scoped);

        [$conn, $root] = $this->ctx->disks->sftpConnection($disk);
        $location = ($root !== '' ? $root . '/' : '') . $scoped;
        $stat = $conn->stat($location);
        if ($stat === false) {
            throw new ApiException('File not found', 404, 'not_found');
        }
        // Directory (SSH_FILEXFER type 2 / S_IFDIR): assertOwner() above skips it, so
        // confirm the caller owns everything inside before changing its mode.
        if (is_array($stat) && (($stat['type'] ?? 0) === 2 || ((int) ($stat['mode'] ?? 0) & 0170000) === 0040000)) {
            // Fail closed: an unlistable tree must not read as "all yours".
            $this->assertOwnsTree($disk, $scoped, true);
        }
        if (!$conn->chmod(octdec($mode), $location, false)) {
            throw new ApiException('Failed to set permissions', 500, 'chmod_failed');
        }
        return ['path' => $path, 'mode' => sprintf('%03o', octdec($mode) & 0777)];
    }

    /**
     * On-demand virus scan of a file that is ALREADY stored — e.g. one uploaded
     * before scanning was switched on, or arriving by a path no scan covers
     * (chunked/presigned direct-to-bucket uploads). Read-only: reports, never
     * deletes. $scanner is the Virus module's scanPath() (gated by the caller).
     *
     * @param callable(string):array $scanner
     * @return array{path:string,clean:bool,threat:?string,scanned_at:int}
     */
    public function scanForViruses(string $disk, string $path, callable $scanner): array
    {
        $this->assertDisk($disk);
        $this->assertPerm('read');
        $scoped = $this->scopedPath($path);
        $this->assertNotSystem($scoped);
        $this->assertNotHidden($scoped);
        $fs = $this->ctx->disks->disk($disk);
        if (!$fs->fileExists($scoped)) {
            throw new ApiException('File not found', 404, 'not_found');
        }
        if ((int) ($fs->fileSize($scoped) ?? 0) > self::SCAN_MAX_BYTES) {
            throw new ApiException('File is too large to scan', 413, 'upload_too_large',
                ['max' => (self::SCAN_MAX_BYTES / 1048576) . 'MB']);
        }
        $tmp = TempDir::file('ffscan');
        if ($tmp === false) {
            throw new ApiException('Could not stage file for scanning', 500, 'virus_failed');
        }
        try {
            $in = $fs->readStream($scoped);
            $out = fopen($tmp, 'wb');
            stream_copy_to_stream($in, $out);
            fclose($out);
            if (is_resource($in)) {
                fclose($in);
            }
            $verdict = $scanner($tmp);
        } finally {
            @unlink($tmp);
        }
        $clean = is_array($verdict) && ($verdict['clean'] ?? false) === true;
        $threat = is_array($verdict) && isset($verdict['threat']) && $verdict['threat'] !== '' ? (string) $verdict['threat'] : null;
        return ['path' => $path, 'clean' => $clean, 'threat' => $clean ? null : ($threat ?? 'unknown'), 'scanned_at' => time()];
    }
}
