<?php

declare(strict_types=1);

namespace FluxFiles\Files;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- JSON API exceptions: the message travels in the JSON error envelope and is never rendered as HTML
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fread, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.WP.AlternativeFunctions.unlink_unlink -- core is a WordPress-independent library (it also runs standalone): streamed file handles on storage-resident state cannot go through WP_Filesystem/wp_delete_file
// phpcs:disable WordPress.WP.AlternativeFunctions.parse_url_parse_url -- core is a WordPress-independent library; wp_parse_url() does not exist outside WordPress
// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- operator configuration read from the environment/server (not user input); core is a WordPress-independent library

use FluxFiles\AiException;
use FluxFiles\ApiException;
use FluxFiles\ExifStripper;
use FluxFiles\MediaPoster;
use FluxFiles\Metadata;
use FluxFiles\OptimizeStats;
use FluxFiles\ReservedPaths;
use FluxFiles\TempDir;

/**
 * Every write that brings bytes in: upload (scan, EXIF strip, auto-optimize,
 * dedupe, collision policy, versioning snapshot, variants, AI tags), the editor's
 * putContent, presigned PUT/POST, the chunk pre-flight, and the module write
 * primitives (writeScopedFile/Stream + attachDerivedFile/attachCopiedFile).
 * Split out of FileManager unchanged.
 *
 * @internal Not part of the public API: reach it through FileManager.
 */
final class Uploads
{
    private FileContext $ctx;

    private AccessPolicy $access;

    private NamePolicy $names;

    private WriteGuard $guard;

    private MetaSync $metaSync;

    private MediaUrl $media;

    /** Max bytes the code editor will read/write (config files are small); FileManager::getContent() shares it. */
    public const MAX_EDIT_BYTES = 5 * 1024 * 1024;

    /**
     * Largest upload `strip_exif` reads into memory to rewrite. Photos are far
     * below this; a bigger file is stored as-is rather than risk the memory limit.
     */
    private const STRIP_EXIF_MAX = 64 * 1024 * 1024;

    /** Tighter ceiling for PUT presigns specifically — see presign()'s use of it. */
    private const MAX_PUT_PRESIGN_TTL = 900; // 15 minutes

    private const MAX_PRESIGN_TTL = MediaUrl::MAX_PRESIGN_TTL; // its single home is MediaUrl

    /** Skip on-upload auto-optimize above this size (huge images: too slow inline). */
    private const AUTO_OPTIMIZE_MAX = 40 * 1024 * 1024;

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

    private function assertExt(string $ext): void
    {
        $this->names->assertExt($ext);
    }

    private function assertNoActiveHold(string $disk, string $scopedPath): void
    {
        $this->access->assertNoActiveHold($disk, $scopedPath);
    }

    private function assertNoPii(string $localPath, string $name): void
    {
        $this->guard->assertNoPii($localPath, $name);
    }

    private function assertNoVirus(string $localPath, string $name): void
    {
        $this->guard->assertNoVirus($localPath, $name);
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

    private function assertPerm(string $perm): void
    {
        $this->access->assertPerm($perm);
    }

    private function assertSafeFilename(string $name): void
    {
        $this->names->assertSafeFilename($name);
    }

    private function assertUploadSize(float $sizeMb): void
    {
        $this->names->assertUploadSize($sizeMb);
    }

    private function assertValidName(string $name, bool $checkChars = true): void
    {
        $this->names->assertValidName($name, $checkChars);
    }

    private function beginIndexBatch(string $disk): void
    {
        $this->metaSync->beginIndexBatch($disk);
    }

    private function copyMetadata(string $srcDisk, string $srcKey, string $dstDisk, string $dstKey, bool $sameBytes = true, ?array $srcMeta = null, bool $fresh = false, bool $moved = false): void
    {
        $this->metaSync->copyMetadata($srcDisk, $srcKey, $dstDisk, $dstKey, $sameBytes, $srcMeta, $fresh, $moved);
    }

    private function downloadUrl(string $disk, string $key, ?string $version = null): ?string
    {
        return $this->media->downloadUrl($disk, $key, $version);
    }

    private function downloadVariants(string $disk, string $key, array $known = []): ?array
    {
        return $this->media->downloadVariants($disk, $key, $known);
    }

    private function endIndexBatch(string $disk): void
    {
        $this->metaSync->endIndexBatch($disk);
    }

    private function fileUrl(string $disk, string $path, ?string $version = null): string
    {
        return $this->media->fileUrl($disk, $path, $version);
    }

    private function gatedLocalUrl(string $disk, string $path): string
    {
        return $this->media->gatedLocalUrl($disk, $path);
    }

    private function isGatedLocal(array $config): bool
    {
        return $this->media->isGatedLocal($config);
    }

    private function keepVersion(string $disk, string $scopedKey, $fs): void
    {
        $this->guard->keepVersion($disk, $scopedKey, $fs);
    }

    private function outKey(string $key): string
    {
        return $this->access->outKey($key);
    }

    private function presignDisposition(string $path): string
    {
        return $this->media->presignDisposition($path);
    }

    private function quotaCheck(string $disk, int $bytes, int $files): void
    {
        $this->guard->quotaCheck($disk, $bytes, $files);
    }

    private function recordModuleWrite(string $disk, string $key, bool $isNew, int $size, ?string $hash, ?string $mime, ?array $dims): void
    {
        $this->metaSync->recordModuleWrite($disk, $key, $isNew, $size, $hash, $mime, $dims);
    }

    private function s3WriteConfig(string $disk, string $key, array $data): array
    {
        return $this->metaSync->s3WriteConfig($disk, $key, $data);
    }

    private function s3WriteConfigFor(string $disk, string $key, bool $exists): array
    {
        return $this->metaSync->s3WriteConfigFor($disk, $key, $exists);
    }

    private function scopedPath(string $path): string
    {
        return $this->access->scopedPath($path);
    }

    private function uniqueName($fs, string $dirUser, string $name, array $planned = []): string
    {
        return $this->names->uniqueName($fs, $dirUser, $name, $planned);
    }

    private function unscopeItems(array $items): array
    {
        return $this->access->unscopeItems($items);
    }

    private function validateScopedPath(string $scopedPath, string $disk = ''): string
    {
        return $this->access->validateScopedPath($scopedPath, $disk);
    }

    private function validateUploadName(string $name, int $sizeBytes = 0): void
    {
        $this->names->validateUploadName($name, $sizeBytes);
    }

    private function variantUrls(string $disk, array $processed): ?array
    {
        return $this->media->variantUrls($disk, $processed);
    }

    private static function presignContentType(string $path): string
    {
        return MediaUrl::presignContentType($path);
    }

    public function upload(string $disk, string $path, array $file, bool $forceUpload = false): array
    {
        $this->assertDisk($disk);
        $this->assertPerm('write');

        $name = $file['name'] ?? '';
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $this->assertExt($ext);
        $this->assertSafeFilename($name);
        // Same name rule as rename()/mkdir() — assertSafeFilename() only blocks
        // dangerous EXTENSIONS, so without this an uploaded name could still carry
        // <>:"|?* or control chars (or be too long for its sidecar) into storage.
        $this->assertValidName($name);

        $sizeMb = ($file['size'] ?? 0) / (1024 * 1024);
        $this->assertUploadSize($sizeMb);

        // Where the bytes will land, judged BEFORE anything reads or scans them: scope,
        // system path, final leaf, hidden names (WriteGuard::uploadTarget).
        $scoped = $this->guard->uploadTarget($disk, $path, $name);
        $fs = $this->ctx->disks->disk($disk);
        // Collision policy, owner_only + legal hold on an overwrite, then quota + the
        // file-count limit (total files under the prefix: one live walk). A refused
        // upload must not cost a virus/DLP pass.
        $this->guard->checkUploadTarget($fs, $disk, $scoped, $name, (int) ($file['size'] ?? 0));

        // Virus scan (paid Virus module) — BEFORE anything reads or rewrites the
        // bytes, so an infected upload costs only the cheap guards above and no
        // infected byte ever reaches storage. Scans the ORIGINAL upload: optimize
        // below derives from it, so scanning the original covers both.
        $this->assertNoVirus($file['tmp_name'], $name);

        // PII scan (paid DLP module), same "before anything reads or rewrites the
        // bytes" placement as the virus scan above. Scans the ORIGINAL upload.
        $this->assertNoPii($file['tmp_name'], $name);

        // Privacy: drop EXIF/GPS/XMP before the bytes are hashed, measured, given
        // variants or written — so nothing downstream ever sees the location.
        // Lossless (container-level) and keeps Orientation; see ExifStripper.
        $exifStripped = false;
        if ($this->ctx->claims->stripExif && (int) ($file['size'] ?? 0) <= self::STRIP_EXIF_MAX) {
            $raw = @file_get_contents($file['tmp_name']);
            $res = is_string($raw) ? ExifStripper::strip($raw) : null;
            if ($res !== null && $res['removed'] && @file_put_contents($file['tmp_name'], $res['data']) !== false) {
                $file['size'] = strlen($res['data']);
                $exifStripped = true;
            }
            unset($raw, $res);
        }

        // Auto-optimize on upload (paid Optimize module). Recompress the image in
        // the temp file BEFORE anything downstream (hash, dims, write, variants) so
        // they all operate on the optimized bytes + the new .webp name. The hook is
        // only set when the module is installed + licensed; the `auto_optimize` claim
        // gates per tenant. Quota was checked on the (larger) original — still safe.
        $autoSaved = 0;
        if ($this->ctx->claims->autoOptimize
            && $this->ctx->uploadOptimizer !== null
            && $this->ctx->imageOptimizer->isImage($name)
            && (int) ($file['size'] ?? 0) <= self::AUTO_OPTIMIZE_MAX
        ) {
            $bytes = @file_get_contents($file['tmp_name']);
            if ($bytes !== false && $bytes !== '') {
                $quality = $this->ctx->claims->optimizeQuality > 0 ? $this->ctx->claims->optimizeQuality : 82;
                $opt = ($this->ctx->uploadOptimizer)($bytes, $quality);
                if (is_array($opt) && isset($opt['data']) && strlen($opt['data']) < strlen($bytes)) {
                    $newName = preg_replace('/\.[^.\/]+$/', '', $name) . '.' . ($opt['ext'] ?? 'webp');
                    // Re-apply the same upload guards to the new name (allowed_ext / dangerous-ext).
                    $newExt = strtolower(pathinfo($newName, PATHINFO_EXTENSION));
                    $this->assertExt($newExt);
                    $this->assertSafeFilename($newName);
                    // ...and the rest of the name rules (characters, length, leaf, hidden, system path).
                    $newScoped = $this->guard->uploadTarget($disk, $path, $newName);
                    if (@file_put_contents($file['tmp_name'], $opt['data']) !== false) {
                        $autoSaved = strlen($bytes) - strlen($opt['data']);
                        $name = $newName;
                        $scoped = $newScoped;
                        $ext = $newExt;
                        $file['size'] = strlen($opt['data']);
                    }
                }
            }
        }

        // Content dedup (SHA-256) — OPT-IN via the `dedupe_uploads` claim. Off by
        // default so an identical re-upload is kept as a copy (handled by the
        // name-collision policy below), matching Finder / Google Drive / Dropbox.
        // When enabled it refuses byte-for-byte duplicates to save storage. Only
        // reports a duplicate that actually exists on disk and isn't internal.
        $hash = hash_file('sha256', $file['tmp_name']);
        if ($hash !== false && !$forceUpload && $this->ctx->claims->dedupeUploads) {
            $ownerFilter = $this->ctx->claims->ownerOnly ? $this->ctx->claims->userId : null;
            $existing = $this->ctx->meta->findByHash($disk, $hash, $this->ctx->claims->pathPrefix, $ownerFilter);
            if ($existing) {
                $existingKey = $existing['file_key'];
                $isSystem = ReservedPaths::isReservedKey($existingKey);
                if (!$isSystem && $fs->fileExists($existingKey)) {
                    return $this->unscopeItems([[
                        'key'       => $existingKey,
                        'url'       => $this->downloadUrl($disk, $existingKey),
                        'name'      => basename($existingKey),
                        'duplicate' => true,
                        'message'   => 'File already exists. Use force_upload to override.',
                        'variants'  => $this->downloadVariants($disk, $existingKey),
                    ]])[0];
                }
                // Stale / invalid hash entry — purge so it doesn't keep blocking uploads.
                $this->ctx->meta->delete($disk, $existingKey);
            }
        }

        // Name-collision policy. By this point the content is NOT a hash-duplicate
        // (that returned above), so a name clash means a DIFFERENT file sharing the
        // name. Default 'rename' keeps both (like Drive/Dropbox/WordPress); 'reject'
        // 409s for the host to prompt; 'overwrite' falls through to replace in place.
        // $forceUpload (force_upload / import-url `overwrite`) only skips the dedup
        // check above — it must not override the operator's collision policy, or a
        // `reject`/`rename` token could still clobber files in place.
        if ($this->ctx->claims->uploadCollision !== 'overwrite' && $fs->fileExists($scoped)) {
            if ($this->ctx->claims->uploadCollision === 'reject') {
                throw new ApiException('A file with this name already exists', 409, 'name_conflict', ['name' => $name]);
            }
            // 'rename' → append -1, -2, … to the base name (extension preserved).
            $name   = $this->uniqueName($fs, rtrim($path, '/'), $name);
            // uniqueName() can push a long name past the length limit: judge the new key by every name rule.
            $scoped = $this->guard->uploadTarget($disk, $path, $name);
        }

        // Overwriting an existing file (collision=overwrite or force_upload) →
        // honour owner_only like delete/rename/move/crop/watermark/putContent do
        // (it was missing here, letting a different tenant overwrite another
        // user's file in place), then snapshot the current bytes (Versioning
        // module) before replacing it.
        $existedBefore = $fs->fileExists($scoped);
        if ($existedBefore) {
            $this->assertOwner($disk, $scoped);
            $this->assertNoActiveHold($disk, $scoped);
            $this->keepVersion($disk, $scoped, $fs);
        }

        $stream = fopen($file['tmp_name'], 'r');
        if ($stream === false) {
            throw new ApiException('Failed to read uploaded file', 500, 'upload_failed');
        }

        try {
            $fs->writeStream($scoped, $stream, $this->s3WriteConfig($disk, $scoped, ['uploaded_by' => $this->ctx->claims->userId]));
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        // Hash (duplicate detection) + metadata below land in one index write. If that
        // bookkeeping fails the bytes are already on disk: remove a NEW object rather
        // than leave an ownerless orphan (assertOwner allows ownerless files).
        try {
            $this->beginIndexBatch($disk);
            try {
                // Track parent directories for global folder search — only now that the
                // write happened, so a refused upload leaves no folder-index entry.
                $this->ctx->meta->trackParents($disk, $scoped);
                if ($hash !== false) {
                    $this->ctx->meta->saveHash($disk, $scoped, $hash);
                }

                // Store ownership + MIME, and image dimensions (so listings and the
                // select payload can carry them without re-opening the object).
                // size + modified are indexed too, so search results can sort by date/size.
                $attrs = [
                    'uploaded_by' => $this->ctx->claims->userId,
                    'size'        => (int) ($file['size'] ?? 0),
                    'modified'    => time(),
                    'created'     => time(), // first-upload time; kept immutable by the index merge
                ];
                $mime = @mime_content_type($file['tmp_name']);
                if ($mime === false || $mime === null || $mime === '') {
                    $mime = $file['type'] ?? null;
                }
                if ($mime) {
                    $attrs['mime'] = $mime;
                }
                if ($this->ctx->imageOptimizer->isImage($name)) {
                    $dims = @getimagesize($file['tmp_name']);
                    if (is_array($dims) && isset($dims[0], $dims[1])) {
                        $attrs['width']  = (int) $dims[0];
                        $attrs['height'] = (int) $dims[1];
                    }
                }
                $this->ctx->meta->save($disk, $scoped, $attrs);
            } finally {
                $this->endIndexBatch($disk);
            }
        } catch (\Throwable $e) {
            if (!$existedBefore) {
                try { $fs->delete($scoped); } catch (\Throwable $e2) { /* keep the original error */ }
                try { $this->ctx->meta->delete($disk, $scoped); } catch (\Throwable $e2) { /* ditto */ }
            }
            throw $e;
        }

        // Record the on-upload optimization savings into the tenant's counter, and
        // surface them on the upload result so the UI can toast "saved N".
        $result = [
            'key'      => $scoped,
            'url'      => $this->downloadUrl($disk, $scoped),
            'size'     => $file['size'],
            'name'     => $name,
            'variants' => null,
        ];
        if ($exifStripped) {
            $result['exif_stripped'] = true;
        }
        // assertNoVirus() above is fail-closed, so reaching here with a scanner
        // wired means these exact bytes were scanned and came back clean.
        if ($this->ctx->virusScanner !== null) {
            $result['virus_scanned'] = true;
        }
        if ($autoSaved > 0) {
            OptimizeStats::record($fs, $this->ctx->claims->pathPrefix, $autoSaved, 1);
            $result['optimized'] = true;
            $result['saved_bytes'] = $autoSaved;
        }

        // Generate image variants (thumb, medium, large as WebP)
        if ($this->ctx->imageOptimizer->isImage($name)) {
            try {
                $variants = $this->ctx->imageOptimizer->process($fs, $scoped, $file['tmp_name']);
                $result['variants'] = $this->variantUrls($disk, $variants);
            } catch (\Throwable $e) {
                \FluxFiles\Log::warn('FluxFiles: Image optimization failed — ' . $e->getMessage());
            }
        } elseif ($this->ctx->claims->mediaPosters && MediaPoster::kindFor($name) !== null) {
            // PDF page 1 / video frame → the same `_thumb.webp` variant an image gets.
            // Optional tools, best-effort: a missing gs/ffmpeg or a failed render just
            // leaves the generic icon.
            $raster = MediaPoster::render($file['tmp_name'], $name);
            $poster = $raster !== null ? $this->ctx->imageOptimizer->writePosterThumb($fs, $scoped, $raster) : null;
            if ($poster !== null && $this->ctx->claims->allowDownload) {
                $result['poster'] = $this->fileUrl($disk, $poster['key']);
            }
        }

        // Auto-tag with AI if enabled. The token's `ai_auto_tag` claim overrides the
        // server default per tenant (true/false); when unset, inherit the env flag.
        $autoTag = $this->ctx->claims->aiAutoTag ?? (($_ENV['FLUXFILES_AI_AUTO_TAG'] ?? '') === 'true');
        if ($this->ctx->aiTagger !== null
            && $this->ctx->imageOptimizer->isImage($name)
            && $autoTag
        ) {
            try {
                $imageData = file_get_contents($file['tmp_name']);
                $mime = mime_content_type($file['tmp_name']) ?: 'image/jpeg';
                $aiResult = $this->ctx->aiTagger->analyze($imageData, $mime);

                if ($aiResult) {
                    $this->ctx->meta->save($disk, $scoped, [
                        'title'    => $aiResult['title'] ?? null,
                        'alt_text' => $aiResult['alt_text'] ?? null,
                        'caption'  => $aiResult['caption'] ?? null,
                        'tags'     => implode(', ', $aiResult['tags'] ?? []),
                    ]);
                    $result['ai_tags'] = $aiResult;
                }
            } catch (AiException $e) {
                // The upload itself succeeded; surface WHY it was not tagged so the UI can say so.
                $result['ai_error'] = $e->getErrorCode();
                \FluxFiles\Log::warn('FluxFiles: AI auto-tag failed — ' . $e->getErrorCode());
            } catch (\Throwable $e) {
                \FluxFiles\Log::warn('FluxFiles: AI auto-tag failed — ' . $e->getMessage());
            }
        }

        $this->ctx->quotaManager?->commitMeter(); // the write succeeded: refresh the meter cache from this check
        return $this->unscopeItems([$result])[0];
    }

    /**
     * Validate multipart writes before S3 completes them; init may choose a free name.
     * $snapshotOnFinish: the caller's finish step writes through upload() (tus), which
     * snapshots a versioned file itself, so an overwrite of one is not refused here.
     */
    public function validateChunkUpload(string $disk, string $key, int $size, bool $resolveCollision = false, bool $snapshotOnFinish = false): string
    {
        $this->assertDisk($disk);
        $this->assertPerm('write');
        $key = $this->validateScopedPath($key, $disk);
        $this->validateUploadName(basename($key), $size);
        $fs = $this->ctx->disks->disk($disk);
        if ($fs->fileExists($key) && $this->ctx->claims->uploadCollision !== 'overwrite') {
            if (!$resolveCollision || $this->ctx->claims->uploadCollision === 'reject') {
                throw new ApiException('A file with this name already exists', 409, 'name_conflict');
            }
            $dir = dirname($key);
            $dir = $dir === '.' ? '' : $dir;
            $key = ($dir === '' ? '' : $dir . '/') . $this->uniqueName($fs, $dir, basename($key));
        }
        $exists = $fs->fileExists($key);
        if ($exists) {
            $this->assertOwner($disk, $key);
            $this->assertNoActiveHold($disk, $key);
            // S3 multipart bytes never pass through this server, so the pre-overwrite
            // snapshot can't be taken (the tus finish goes through upload(), which can).
            if (!$snapshotOnFinish) {
                $this->guard->assertNoUnsnapshottableOverwrite('chunk_overwrite_versioned');
            }
        }
        if ($fs->directoryExists($key)) {
            throw new ApiException('A folder with this name already exists', 409, 'name_conflict');
        }
        if ($this->ctx->quotaManager !== null) {
            $delta = $size - ($exists ? (int) $fs->fileSize($key) : 0);
            $this->quotaCheck($disk, $delta, $exists ? 0 : 1);
        }
        return $key;
    }

    /**
     * Owner header for a multipart upload's initiate (S3, JSON backend: the DB
     * backend keeps the owner in its row). The completion's save() then finds the
     * header already right and skips the self-copy — which a >5 GiB object couldn't
     * take anyway.
     *
     * @return array<string,string>
     */
    public function chunkInitMetadata(string $disk, string $key): array
    {
        if (!($this->ctx->meta instanceof Metadata\OwnerInObjectHeaders)) {
            return [];
        }
        return $this->s3WriteConfig($disk, $key, ['uploaded_by' => $this->ctx->claims->userId])['Metadata'] ?? [];
    }

    /**
     * Overwrite a file's text content from the editor. Gated by the allow_code_edit
     * claim (off by default — editing config/executable files is powerful) + write
     * perm. The file must already EXIST (the editor never creates a new executable),
     * the extension policy (allowed_ext) still applies, and content is size-capped.
     * Unlike upload, the always-dangerous-extension block is NOT applied — editing
     * an existing .php/.sh/.env on a server you manage is the whole point.
     *
     * @return array{path:string,size:int}
     */
    public function putContent(string $disk, string $path, string $content): array
    {
        $this->assertDisk($disk);
        $this->guard->assertCodeEditAllowed();
        $this->assertPerm('write');
        $scoped = $this->guard->checkEdit($disk, $path);

        if (strlen($content) > self::MAX_EDIT_BYTES) {
            throw new ApiException('Content is too large', 413, 'edit_too_large',
                ['max_mb' => round(self::MAX_EDIT_BYTES / 1048576)]);
        }
        $fs = $this->ctx->disks->disk($disk);
        if (!$fs->fileExists($scoped)) {
            throw new ApiException('File not found (the editor edits existing files only)', 404, 'not_found');
        }
        $this->guard->assertWriteFits($disk, strlen($content), (int) $fs->fileSize($scoped));
        // Virus scan (paid Virus module). The editor writes attacker-influenced bytes
        // to an existing path — a webshell pasted into a .php is exactly what ClamAV
        // catches — so this path is scanned like an upload, then DLP (a customer export
        // pasted into a .csv/.txt config file). The content is already capped at
        // MAX_EDIT_BYTES, so staging it to a temp is bounded.
        $this->guard->scanContent($content, basename($scoped));

        // Snapshot the current content before overwriting it (Versioning module) —
        // the editor's repeated saves are the prime "give me the old one back" case.
        $this->keepVersion($disk, $scoped, $fs);
        $fs->write($scoped, $content, $this->s3WriteConfigFor($disk, $scoped, true));
        $this->ctx->meta->save($disk, $scoped, ['size' => strlen($content), 'modified' => time()]);
        $this->ctx->meta->saveHash($disk, $scoped, hash('sha256', $content));
        $this->ctx->quotaManager?->commitMeter(); // the write succeeded: refresh the meter cache from this check
        return ['path' => $path, 'size' => strlen($content)];
    }

    public function presign(string $disk, string $path, string $method, int $ttl, int $sizeBytes = 0): array
    {
        $this->assertDisk($disk);

        if (!in_array($method, ['GET', 'PUT', 'POST'], true)) {
            throw new ApiException('Invalid presign method: must be GET, PUT or POST', 400);
        }
        // An operator who wants upload size enforced by the bucket itself turns the
        // advisory-only PUT off and leaves clients the POST policy below.
        if ($method === 'PUT' && !$this->ctx->claims->allowPresignPut) {
            throw new ApiException('Presigned PUT is disabled for this token — use method POST', 403, 'presign_put_disabled');
        }

        // A preview-only token must not be able to mint a clean download URL.
        if ($method === 'GET' && !$this->ctx->claims->allowDownload) {
            throw new ApiException('Downloading the original is not allowed', 403, 'download_forbidden');
        }

        $this->assertPerm($method === 'GET' ? 'read' : 'write');

        if ($ttl < 1) {
            $ttl = 3600;
        }
        if ($ttl > self::MAX_PRESIGN_TTL) {
            $ttl = self::MAX_PRESIGN_TTL;
        }
        // PUT presigns get a much shorter ceiling than GET: `size` is only
        // checked HERE, at mint time (see the ContentLength note below for why
        // it can't be signed into the URL itself), so the window during which a
        // client could reuse the URL with a larger-than-declared body is exactly
        // this TTL. Capping it tightly bounds that advisory check's blast radius
        // without needing a different upload mechanism.
        if ($method !== 'GET' && $ttl > self::MAX_PUT_PRESIGN_TTL) {
            $ttl = self::MAX_PUT_PRESIGN_TTL;
        }

        $scoped = $this->scopedPath($path);
        $this->assertNotSystem($scoped);
        $this->assertNotHidden($scoped);
        $config = $this->ctx->disks->config($disk);

        if (($config['driver'] ?? '') !== 's3') {
            // Gated local / SFTP media has no S3-style presigned URL — mint a fresh
            // tokened /api/fm/stream URL instead so a <video>/<audio> element on
            // these disks can also recover from an expired stream token (the same
            // /api/fm/presign call the S3 branch below serves).
            if ($method === 'GET' && ($this->isGatedLocal($config) || (($config['driver'] ?? '') === 'sftp' && $this->ctx->streamSecret !== ''))) {
                $streamTtl = $this->ctx->claims->streamTokenTtl > 0 ? $this->ctx->claims->streamTokenTtl : 3600;
                return [
                    'url'        => $this->gatedLocalUrl($disk, $scoped),
                    'expires_at' => time() + $streamTtl,
                ];
            }
            throw new ApiException('Presigned URLs are only available for S3/R2 disks', 400);
        }

        $metadata = [];
        if ($method === 'PUT' || $method === 'POST') {
            if ($sizeBytes <= 0) {
                throw new ApiException('Missing required field: size', 400, 'missing_param');
            }
            $this->validateUploadName(basename($scoped), $sizeBytes);

            $fs = $this->ctx->disks->disk($disk);
            $exists = false;
            try {
                $exists = $fs->fileExists($scoped);
            } catch (\Throwable $e) {
                // Some adapters can throw on existence checks; presign should still work for new objects.
            }
            // Same name-collision policy as a normal upload: the bucket would otherwise
            // replace an existing object silently.
            if ($exists && $this->ctx->claims->uploadCollision !== 'overwrite') {
                if ($this->ctx->claims->uploadCollision === 'reject') {
                    throw new ApiException('A file with this name already exists', 409, 'name_conflict', ['name' => basename($scoped)]);
                }
                $dirUser = dirname($path) === '.' ? '' : trim(str_replace('\\', '/', dirname($path)), '/');
                $name    = $this->uniqueName($fs, $dirUser, basename($scoped));
                // uniqueName() can push a long name past the length limit: judge the new key by every name rule.
                $scoped  = $this->guard->uploadTarget($disk, $dirUser, $name);
                $exists = false;
            }
            if ($exists) {
                $this->assertOwner($disk, $scoped);
                $this->assertNoActiveHold($disk, $scoped);
                // The bytes never pass through this server, so the pre-overwrite snapshot
                // (Versioning) cannot be taken at the moment of replacement. Taking it at
                // mint time would miss any edit made during the URL's lifetime, so refuse.
                $this->guard->assertNoUnsnapshottableOverwrite('presign_overwrite_versioned');
            }
            // Quota + max_files for this write: byte delta over an existing object, and
            // the file itself counts as new otherwise. Runs after the target is final
            // (collision rename resolved, owner/hold checked) and whether or not a
            // storage limit is set, so a tenant limited only by max_files is bound too.
            $this->guard->assertWriteFits($disk, $sizeBytes, $exists ? $this->guard->existingSize($fs, $scoped) : null);
            $metadata = $this->presignMetadata($disk, $scoped, $exists);
        }

        $client = $this->ctx->disks->s3Client($disk);
        $bucket = $config['bucket'] ?? '';

        if ($method === 'POST') {
            return $this->presignPost($client, $config, $bucket, $scoped, $ttl, $sizeBytes, $metadata) + ['path' => $this->outKey($scoped)];
        }

        $params = [
            'Bucket' => $bucket,
            'Key'    => $scoped,
        ];
        if ($method === 'PUT' && $metadata !== []) {
            // Signed in: the client must send these as `x-amz-meta-*` request headers
            // (returned below), so the object is born with its owner like a normal upload.
            $params['Metadata'] = $metadata;
        }
        $typeHeaders = [];
        if ($method === 'PUT') {
            // SigV4 never signs Content-Type (the SDK blacklists it, like
            // content-length), so the client picks the stored type. What CAN be signed
            // is the disposition: every PUT-uploaded object is stored as an attachment,
            // so a `.png` sent as text/html still never renders as a page from a public
            // bucket. (<img>/<video> ignore the disposition; POST pins the type itself.)
            $typeHeaders = ['ContentType' => self::presignContentType($scoped), 'ContentDisposition' => 'attachment'];
            $params['ContentDisposition'] = 'attachment';
        }
        // Same reasoning as fileUrl()'s presign path: an inline .svg/.html executes in
        // the bucket's origin, so sign the disposition in rather than letting R2/S3
        // serve it with whatever Content-Type it stored.
        if ($method === 'GET') {
            $params['ResponseContentDisposition'] = $this->presignDisposition($scoped);
            $params['ResponseContentType'] = self::presignContentType($scoped);
        }
        // NOT signing the declared size into the URL — `ContentLength` cannot be:
        // the AWS SDK's SignatureV4::getHeaderBlacklist() drops `content-length`
        // from the signature unconditionally (confirmed empirically: a presigned
        // PutObject URL generated with and without a ContentLength param is
        // byte-identical, `X-Amz-SignedHeaders=host`), and moveHeadersToQuery()
        // only promotes `x-amz-*` headers to the query string, so there is no
        // way to get the declared size into anything S3/R2 actually checks.
        // So the max_upload_mb / max_storage_mb / max_files checks above are
        // ADVISORY ONLY for a PUT presign: they run against the client-declared
        // `size`, while the signed URL constrains only Bucket+Key — `size: 1`
        // plus a 10 GB PUT body sails past every limit at once, and the quota
        // accounting above will be wrong for that upload until a reconciling
        // pass (e.g. a later `list()`/usage refresh that re-stats the object)
        // corrects it. The blast radius is bounded by MAX_PUT_PRESIGN_TTL
        // (15 min) above, not by anything signed here. A hard server-side cap
        // needs createPresignedPost() + a `content-length-range` policy
        // condition instead — a different client contract (POST form upload,
        // not PUT) that would also have to change the UI, both proxy adapters,
        // and the docs consistently, so it is a separate, larger change.

        $cmd = $client->getCommand($method === 'GET' ? 'GetObject' : 'PutObject', $params);

        $request = $client->createPresignedRequest($cmd, "+{$ttl} seconds");
        $url = (string) $request->getUri();

        $out = [
            'url'        => $url,
            'expires_at' => time() + $ttl,
        ];
        if ($method === 'PUT') {
            $out['path']    = $this->outKey($scoped);
            $out['headers'] = ['Content-Type' => $typeHeaders['ContentType'], 'Content-Disposition' => 'attachment'];
            foreach ($metadata as $k => $v) {
                $out['headers']['x-amz-meta-' . $k] = $v;
            }
        }
        return $out;
    }

    /**
     * `fm-*` object metadata a presigned upload must carry: the uploader as owner
     * (new object) or the object's current headers (overwrite, so owner/title/alt/tags
     * survive). Empty and non-header-safe values are skipped: the client has to send
     * each one verbatim as a request header / form field.
     *
     * @return array<string,string>
     */
    private function presignMetadata(string $disk, string $scoped, bool $exists): array
    {
        $m = $this->s3WriteConfigFor($disk, $scoped, $exists)['Metadata'] ?? [];
        return array_filter(
            array_map('strval', $m),
            static fn ($v) => $v !== '' && preg_match('/^[\x21-\x7E]([\x20-\x7E]*[\x21-\x7E])?$/', $v) === 1
        );
    }

    /**
     * Browser-form upload (S3 POST Object, SigV4 policy) — the size-ENFORCING
     * counterpart of a presigned PUT. A PUT URL can't carry its size (S3 drops
     * Content-Length from the signature), so `size` there is advisory. The POST
     * policy is checked by the BUCKET: `content-length-range` caps the body at the
     * size declared (and quota-checked) here, the key is pinned exactly, and the
     * Content-Type is pinned to the extension's type — so neither an oversized body
     * nor a spoofed `text/html` type can get past it.
     *
     * The client submits `multipart/form-data` to `url` with every entry of
     * `fields` first and the file LAST (field name `file`).
     *
     * Cloudflare R2 does not implement POST Object → 400 presign_post_unsupported.
     *
     * @return array{url:string,fields:array<string,string>,expires_at:int,max_bytes:int}
     */
    private function presignPost($client, array $config, string $bucket, string $scoped, int $ttl, int $sizeBytes, array $metadata = []): array
    {
        $endpointHost = strtolower((string) (parse_url((string) ($config['endpoint'] ?? ''), PHP_URL_HOST) ?? ''));
        if ($endpointHost !== '' && str_ends_with($endpointHost, '.r2.cloudflarestorage.com')) {
            throw new ApiException(
                'This storage (Cloudflare R2) does not support form (POST) uploads — use chunked upload',
                400,
                'presign_post_unsupported'
            );
        }
        $contentType = self::presignContentType($scoped);
        $fields = ['key' => $scoped, 'Content-Type' => $contentType];
        $conditions = [
            ['bucket' => $bucket],
            ['eq', '$key', $scoped],
            ['eq', '$Content-Type', $contentType],
            ['content-length-range', 0, $sizeBytes],
        ];
        // Owner (and carried-over headers) pinned by the policy: the client cannot drop
        // or change them, so the object is never born ownerless.
        foreach ($metadata as $k => $v) {
            $fields['x-amz-meta-' . $k] = $v;
            $conditions[] = ['eq', '$x-amz-meta-' . $k, $v];
        }
        $post = new \Aws\S3\PostObjectV4(
            $client,
            $bucket,
            $fields,
            $conditions,
            "+{$ttl} seconds"
        );
        return [
            'url'        => (string) ($post->getFormAttributes()['action'] ?? ''),
            'fields'     => array_map('strval', $post->getFormInputs()),
            'expires_at' => time() + $ttl,
            'max_bytes'  => $sizeBytes,
        ];
    }

    /**
     * Write module-generated bytes (AI Vision, C2PA, …) to a path already validated
     * with validateUserPath()/assertCanModifyScopedPath(). Modules must go through
     * this rather than touching the disk directly: it's the only way their write
     * gets the same checks every other write path already gets (disk, write
     * permission, scope, reserved and hidden paths, name characters/length,
     * allowed_ext, dangerous extension, owner_only, legal hold, quota, virus/DLP
     * scan) — a raw $fs->write() from a module would silently skip all of them.
     * writeScopedStream() runs the same guard minus the name character/length rule.
     * It also bounds
     * the write by max_storage (byte delta) + max_files (new files only) and
     * snapshots an existing target via the Versioning hook before overwriting
     * it — so a caller must NOT keepVersion()/snapshot it again itself.
     */
    public function writeScopedFile(string $disk, string $scopedPath, string $content): void
    {
        $this->writeScopedContent($disk, $scopedPath, $content, null);
    }

    /** writeScopedFile() plus a step that runs after the checks and scans, right before the version snapshot and the write. */
    public function writeScopedContent(string $disk, string $scopedPath, string $content, ?callable $beforeWrite): void
    {
        // Module callers validate with validateUserPath(), historically without a
        // disk, and with assertCanModifyScopedPath() for owner_only "by contract".
        // A write primitive shouldn't rely on every future caller remembering that,
        // so the whole pre-write order (disk, perm, scope, system, hidden, name,
        // owner, hold, quota) runs here, where the disk is known.
        $intent = new WriteIntent($disk, $scopedPath, 'module_write', WriteIntent::CREATE, strlen($content));
        $scopedPath = $this->guard->check($intent);

        $fs = $this->ctx->disks->disk($disk);
        $existing = $intent->existingBytes;
        $this->guard->scanContent($content, basename($scopedPath));
        if ($beforeWrite !== null) {
            $beforeWrite();
        }
        // In-place overwrite (AI/C2PA output onto its source, version restore,
        // in-place crop/watermark) → snapshot first, like upload()/putContent().
        if ($existing !== null) {
            $this->keepVersion($disk, $scopedPath, $fs);
        }
        $fs->write($scopedPath, $content, $this->s3WriteConfigFor($disk, $scopedPath, $existing !== null));

        $mime = null;
        if (class_exists(\finfo::class)) {
            $m = @(new \finfo(FILEINFO_MIME_TYPE))->buffer($content);
            $mime = is_string($m) && $m !== '' ? $m : null;
        }
        $dims = $this->ctx->imageOptimizer->isImage($scopedPath) ? @getimagesizefromstring($content) : false;
        $this->recordModuleWrite($disk, $scopedPath, $existing === null, strlen($content),
            hash('sha256', $content), $mime, is_array($dims) ? $dims : null);
    }

    /**
     * Attach a module-generated "derived" file's ownership metadata (copied from
     * its source) and register it in the search/folder index — the same
     * bookkeeping cropImage()/applyWatermark() do internally for their own "save
     * as" output via copyMetadata()+trackParents(), exposed here so a module
     * writing through writeScopedFile()/writeScopedStream() can do the same.
     * Without this, the new file has no `uploaded_by` and assertOwner() treats a
     * missing owner as "legacy; allow" — an ownerless orphan any co-tenant can
     * modify/delete even under owner_only. No-op when src === dst (in-place write,
     * nothing "derived"). $srcScopedPath/$dstScopedPath must already be scoped
     * (validateUserPath()/assertCanModifyScopedPath() output).
     */
    public function attachDerivedFile(string $disk, string $srcScopedPath, string $dstScopedPath): void
    {
        if ($srcScopedPath === $dstScopedPath) {
            return;
        }
        // Only the user-facing fields: size/mime/dimensions/dates describe the NEW
        // bytes (recorded by the write), and the source's would clobber them.
        $src = $this->ctx->meta->get($disk, $srcScopedPath);
        if ($src) {
            $this->ctx->meta->save($disk, $dstScopedPath, array_diff_key(
                $src,
                array_flip(['size', 'modified', 'created', 'mime', 'width', 'height'])
            ));
        }
        $this->ctx->meta->trackParents($disk, $dstScopedPath);
    }

    /**
     * Cross-disk counterpart to attachDerivedFile() for a module that streamed a
     * file from $srcDisk to $dstDisk through writeScopedStream() (Backup's sync):
     * copies the source's metadata (uploaded_by/title/alt/tags…) onto the
     * destination key and registers it in the DESTINATION disk's search/folder
     * index — the same tail crossCopy() runs after its own write. Without it the
     * synced copy has no owner on $dstDisk (assertOwner() → "legacy; allow" →
     * owner_only bypassed there) and is invisible to search. Variants are NOT
     * transferred (a backup is bytes + bookkeeping, not a full cross-copy). Both
     * paths must already be scoped. No-op when src and dst are the same disk+key.
     */
    public function attachCopiedFile(string $srcDisk, string $srcScopedPath, string $dstDisk, string $dstScopedPath): void
    {
        if ($srcDisk === $dstDisk && $srcScopedPath === $dstScopedPath) {
            return;
        }
        $this->copyMetadata($srcDisk, $srcScopedPath, $dstDisk, $dstScopedPath);
        $this->ctx->meta->trackParents($dstDisk, $dstScopedPath);
    }

    /**
     * Stream-based counterpart to writeScopedFile() for module writes too large to
     * buffer as a string (Backup's cross-disk sync). Same ext/filename/virus-scan
     * checks; stages $stream to a local temp file so the scanner (which needs a
     * local path) can see it regardless of either disk's driver, then streams that
     * temp file to the destination — never holds the whole file in PHP memory.
     *
     * Also enforces the destination's quota (same as crossCopy()/crossMove()) and
     * snapshots an existing target via the Versioning hook before overwriting it
     * (same as upload()) — Backup's sync writes through here specifically to share
     * these checks with every other write path, so they can't be skipped by going
     * around FileManager.
     */
    public function writeScopedStream(string $disk, string $scopedPath, $stream): void
    {
        $scopedPath = $this->guard->check(new WriteIntent($disk, $scopedPath, 'module_write', WriteIntent::CREATE, null, false)); // see writeScopedFile(); no name-char rule: it copies existing objects

        $fs = $this->ctx->disks->disk($disk);
        $tmp = TempDir::file('ffwss');
        if ($tmp === false) {
            throw new ApiException('Could not stage content for scanning', 500, 'virus_failed');
        }
        try {
            $out = fopen($tmp, 'wb');
            if ($out === false) {
                throw new ApiException('Could not stage content for scanning', 500, 'virus_failed');
            }
            stream_copy_to_stream($stream, $out);
            fclose($out);

            // Quota (delta over an existing target) + max_files for a new one —
            // crossCopy()/crossMove() bound the same way; checked before the
            // scanners below so a rejection short-circuits without spending time
            // scanning bytes that won't be written anyway.
            $this->guard->checkQuota($disk, $scopedPath, (int) filesize($tmp));

            if ($this->ctx->virusScanner !== null) {
                $this->assertNoVirus($tmp, basename($scopedPath));
            }
            if ($this->ctx->dlpScanner !== null) {
                $this->assertNoPii($tmp, basename($scopedPath));
            }
            $in = fopen($tmp, 'rb');
            if ($in === false) {
                throw new ApiException('Could not stage content for write', 500, 'virus_failed');
            }
            // Snapshot the pre-existing target before it's overwritten (Versioning
            // module) — same as upload()'s overwrite path. owner_only was already
            // enforced by WriteGuard::check() above.
            if ($fs->fileExists($scopedPath)) {
                $this->keepVersion($disk, $scopedPath, $fs);
            }
            $isNew = !$fs->fileExists($scopedPath);
            $fs->writeStream($scopedPath, $in, $this->s3WriteConfigFor($disk, $scopedPath, !$isNew));
            if (is_resource($in)) { fclose($in); }

            $mime = @mime_content_type($tmp);
            $dims = $this->ctx->imageOptimizer->isImage($scopedPath) ? @getimagesize($tmp) : false;
            $hash = hash_file('sha256', $tmp);
            $this->recordModuleWrite($disk, $scopedPath, $isNew, (int) filesize($tmp),
                $hash === false ? null : $hash, is_string($mime) && $mime !== '' ? $mime : null,
                is_array($dims) ? $dims : null);
        } finally {
            @unlink($tmp);
        }
    }
}
