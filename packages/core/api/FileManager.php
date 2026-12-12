<?php

declare(strict_types=1);

namespace FluxFiles;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- JSON API exceptions: the message travels in the JSON error envelope and is never rendered as HTML
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fread, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.WP.AlternativeFunctions.unlink_unlink -- core is a WordPress-independent library (it also runs standalone): streamed file handles, flock and atomic rename on storage-resident state cannot go through WP_Filesystem/wp_delete_file
// phpcs:disable WordPress.WP.AlternativeFunctions.parse_url_parse_url -- core is a WordPress-independent library; wp_parse_url() does not exist outside WordPress
// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- operator configuration read from the environment/server (not user input); core is a WordPress-independent library

use Aws\S3\S3Client;

class FileManager
{
    /** Shared dependencies and wired hooks (the setters below write into it). */
    private Files\FileContext $ctx;

    /** @var Claims Kept on the facade too: a paid module reads this property by reflection. */
    private $claims;

    /** @internal See markFactoryWired(). */
    private bool $factoryWired = false;

    private ?Files\AccessPolicy $access = null;

    private ?Files\NamePolicy $names = null;

    private ?Files\WriteGuard $guard = null;

    private ?Files\MetaSync $metaSync = null;

    private ?Files\MediaUrl $media = null;

    private ?Files\Listing $listing = null;

    private ?Files\Trash $trash = null;

    private ?Files\Transfer $transfer = null;

    private ?Files\Zip $zip = null;

    private ?Files\Uploads $uploads = null;

    private ?Files\Edit $edit = null;

    /** Extensions that are always blocked regardless of allowedExt; its single home is NamePolicy. */
    public const DANGEROUS_EXTENSIONS = Files\NamePolicy::DANGEROUS_EXTENSIONS;

    public function __construct(
        DiskManager $disks,
        Claims $claims,
        MetadataRepositoryInterface $meta
    ) {
        $this->ctx = new Files\FileContext($disks, $claims, $meta);
        $this->claims = $claims;
    }

    /**
     * @internal The wired hooks and settings by name (quotaManager, aiTagger,
     * uploadOptimizer, streamSecret, apiBasePath, versionKeeper, versionPurger,
     * versionMover, virusScanner, dlpScanner). Adapter smokes use it instead of
     * reflecting on private properties.
     *
     * @return array<string,mixed>
     */
    public function wiring(): array
    {
        return $this->ctx->wiring();
    }

    private function access(): Files\AccessPolicy
    {
        return $this->access ??= new Files\AccessPolicy($this->ctx);
    }

    private function names(): Files\NamePolicy
    {
        return $this->names ??= new Files\NamePolicy($this->ctx, $this->access());
    }

    private function guard(): Files\WriteGuard
    {
        return $this->guard ??= new Files\WriteGuard($this->ctx, $this->access(), $this->names());
    }

    private function metaSync(): Files\MetaSync
    {
        return $this->metaSync ??= new Files\MetaSync($this->ctx);
    }

    private function media(): Files\MediaUrl
    {
        return $this->media ??= new Files\MediaUrl($this->ctx, $this->metaSync());
    }

    private function listing(): Files\Listing
    {
        return $this->listing ??= new Files\Listing($this->ctx, $this->access(), $this->metaSync(), $this->media());
    }

    private function transfer(): Files\Transfer
    {
        return $this->transfer ??= new Files\Transfer($this->ctx, $this->access(), $this->names(), $this->guard(), $this->metaSync(), $this->media());
    }

    private function zip(): Files\Zip
    {
        return $this->zip ??= new Files\Zip($this->ctx, $this->access(), $this->names(), $this->guard(), $this->metaSync());
    }

    private function uploads(): Files\Uploads
    {
        return $this->uploads ??= new Files\Uploads($this->ctx, $this->access(), $this->names(), $this->guard(), $this->metaSync(), $this->media());
    }

    private function edit(): Files\Edit
    {
        return $this->edit ??= new Files\Edit($this->ctx, $this->access(), $this->names(), $this->metaSync(), $this->media(), $this->uploads());
    }

    private function trashService(): Files\Trash
    {
        return $this->trash ??= new Files\Trash(
            $this->ctx,
            $this->access(),
            $this->names(),
            $this->guard(),
            $this->metaSync(),
            $this->transfer()
        );
    }

    public function setQuotaManager(QuotaManager $qm): void
    {
        $this->ctx->quotaManager = $qm;
    }


    public function setAiTagger(AiTagger $ai): void
    {
        $this->ctx->aiTagger = $ai;
    }

    /**
     * Wire the on-upload image optimizer (paid Optimize module). The callback is
     * `fn(string $bytes, int $quality): ?array{data:string, ext:string}` — null to
     * leave the image untouched. The wiring layer (index.php / adapters) sets this
     * only when the module is installed + licensed, so the free core never optimizes.
     */
    public function setUploadOptimizer(callable $fn): void
    {
        $this->ctx->uploadOptimizer = $fn;
    }

    /**
     * Wire the version keeper (paid Versioning module). The callback snapshots the
     * CURRENT bytes of a file that's about to be overwritten, so a prior version can
     * be restored: `fn(string $disk, string $scopedKey, $fs): void`. Set only when the
     * module is installed + licensed, so the free core keeps no versions.
     */
    public function setVersionKeeper(callable $fn): void
    {
        $this->ctx->versionKeeper = $fn;
    }

    /**
     * Wire the version purger (paid Versioning module). The callback erases the full
     * version history of a file that's being permanently deleted:
     * `fn(string $disk, string $scopedKey, $fs): void`. Set only when the module is
     * installed + licensed, so the free core has nothing to purge.
     */
    public function setVersionPurger(callable $fn): void
    {
        $this->ctx->versionPurger = $fn;
    }

    /**
     * Wire the version mover (paid Versioning module). The callback relocates the
     * version history of a file whose scoped key changes (rename / move / restore
     * to a new path): `fn(string $disk, string $fromScopedKey, string $toScopedKey, $fs): void`.
     * Set only when the module is installed + licensed, so the free core has nothing
     * to relocate.
     */
    public function setVersionMover(callable $fn): void
    {
        $this->ctx->versionMover = $fn;
    }

    /**
     * Wire the virus scanner (paid Virus module). The callback scans a file staged on
     * local disk: `fn(string $localPath): array{clean:bool, threat:?string}`. Set only
     * when the token carries `allow_virus_scan`; the module/licence gate is resolved
     * inside the callback so its 501/402/403 surfaces on the write that needed it.
     */
    public function setVirusScanner(callable $fn): void
    {
        $this->ctx->virusScanner = $fn;
    }

    /**
     * Wire the PII scanner (paid DLP module). The callback scans a file staged on
     * local disk: `fn(string $localPath, string $name): array{clean:bool, entities:string[]}`.
     * Set only when the token carries `allow_dlp_scan`; the module/licence gate is
     * resolved inside the callback so its 501/402/403 surfaces on the write that
     * needed it. See fluxfiles-private-docs: design/DLP-PII-REDACTION-DESIGN.md.
     */
    public function setDlpScanner(callable $fn): void
    {
        $this->ctx->dlpScanner = $fn;
    }







    private function purgeVersionsDir(string $disk, string $dir, $fs): void
    {
        $this->metaSync()->purgeVersionsDir($disk, $dir, $fs);
    }

    private function purgeTrashedVersions(string $disk, array $entry, $fs): void
    {
        $this->metaSync()->purgeTrashedVersions($disk, $entry, $fs);
    }

    private function copyMetadata(string $srcDisk, string $srcKey, string $dstDisk, string $dstKey, bool $sameBytes = true, ?array $srcMeta = null, bool $fresh = false, bool $moved = false): void
    {
        $this->metaSync()->copyMetadata($srcDisk, $srcKey, $dstDisk, $dstKey, $sameBytes, $srcMeta, $fresh, $moved);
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
        return $this->metaSync()->withIndexBatch($disk, $fn);
    }

    private function deleteTransformCache(string $disk, string $key): void
    {
        $this->metaSync()->deleteTransformCache($disk, $key);
    }

    private function deleteVariantsDir(string $disk, string $dirPath): void
    {
        $this->metaSync()->deleteVariantsDir($disk, $dirPath);
    }

    private function variantKey(string $key, string $size): string
    {
        return $this->metaSync()->variantKey($key, $size);
    }

    private function deleteWatermarkBackupsDir(string $disk, string $scopedDir): void
    {
        $this->metaSync()->deleteWatermarkBackupsDir($disk, $scopedDir);
    }

    /**
     * Enable gated local media: when set, files on a local disk marked
     * `'private' => true` are served through a per-file /api/fm/stream token
     * instead of a static URL. Without a secret the feature stays off.
     */
    public function setStreamSecret(#[\SensitiveParameter] string $secret): void
    {
        $this->ctx->streamSecret = $secret;
    }

    /**
     * @internal Set by FileManagerFactory::wire()/wireForPublic() once the quota and the
     * fail-closed scanners are wired. ModuleHost::for() refuses a FileManager without it,
     * so a module never writes through an unwired (unscanned, unbounded) instance.
     */
    public function markFactoryWired(): void
    {
        $this->factoryWired = true;
    }

    /** @internal See markFactoryWired(). */
    public function isFactoryWired(): bool
    {
        return $this->factoryWired;
    }

    /** @internal Is $claims the instance this FileManager enforces? (ModuleHost::for()) */
    public function enforces(Claims $claims): bool
    {
        return $this->claims === $claims;
    }

    /**
     * Override the base path minted stream/img URLs are prefixed with. Only WordPress
     * needs this — its REST API only ever resolves under `/wp-json/{namespace}/…`,
     * never at a bare root path, unlike standalone/Laravel where `/api/fm/*` really
     * is the API's mount point at the iframe's own origin. Pass an absolute URL
     * (e.g. `rest_url('fluxfiles/v1') . '/api/fm'`), no trailing slash.
     */
    public function setApiBasePath(string $base): void
    {
        $this->ctx->apiBasePath = rtrim($base, '/');
    }

    /** Sort keys list() accepts ('' = key order, the original API behaviour); its single home is Listing. */
    public const LIST_SORTS = Files\Listing::LIST_SORTS;
    /** File kinds list() can filter on — the same buckets as the UI's fileIcon(). */
    public const LIST_TYPES = Files\Listing::LIST_TYPES;

    /**
     * @param string $sort  '' (folders first, then files, by key — what S3 lists in)
     *                      or name|date|size|type, applied to the WHOLE folder before
     *                      it is cut into pages, so "newest first" means the newest
     *                      in the folder, not on the page. Folders always come first.
     *                      `date` is the storage modified time.
     * @param string $order asc|desc
     * @param string $type  all|image|video|audio|document|other — files only;
     *                      folders are always listed. `total` counts what matched.
     */
    public function list(string $disk, string $path, int $limit = 0, string $cursor = '',
        string $sort = '', string $order = 'asc', string $type = 'all', bool $dirsOnly = false, bool $compactSrcset = false): array
    {
        return $this->listing()->list($disk, $path, $limit, $cursor, $sort, $order, $type, $dirsOnly, $compactSrcset);
    }

    public function upload(string $disk, string $path, array $file, bool $forceUpload = false): array
    {
        return $this->uploads()->upload($disk, $path, $file, $forceUpload);
    }

    public function delete(string $disk, string $path): array
    {
        return $this->trashService()->delete($disk, $path);
    }

    /**
     * Soft-delete a file or directory: move it (and image variants) into the
     * reserved trash namespace, snapshot metadata, and record a restorable
     * entry. Directories move the whole subtree (variants included).
     */
    public function trash(string $disk, string $path): array
    {
        return $this->trashService()->trash($disk, $path);
    }

    /** Restore a trashed file or directory to its original key (or $newPath). */
    public function restore(string $disk, string $id, ?string $newPath = null): array
    {
        return $this->trashService()->restore($disk, $id, $newPath);
    }

    /** List trash entries the caller may see (scoped to prefix + owner). */
    public function listTrash(string $disk): array
    {
        return $this->trashService()->listTrash($disk);
    }

    /** Permanently delete one trash item. */
    public function purgeTrash(string $disk, string $id): array
    {
        return $this->trashService()->purgeTrash($disk, $id);
    }

    /**
     * Permanently delete every trash item the caller may see. Held entries are
     * SKIPPED, not aborted wholesale — a deliberate, visible trade-off (the
     * caller sees `held` in the response) rather than a silent partial success
     * or an all-or-nothing failure on one held item blocking the rest.
     */
    public function emptyTrash(string $disk): array
    {
        return $this->trashService()->emptyTrash($disk);
    }

    public function rename(string $disk, string $path, string $newName): array
    {
        return $this->transfer()->rename($disk, $path, $newName);
    }

    public function move(string $disk, string $from, string $to): array
    {
        return $this->transfer()->move($disk, $from, $to);
    }

    public function copy(string $disk, string $from, string $to): array
    {
        return $this->transfer()->copy($disk, $from, $to);
    }

    public function crossCopy(string $srcDisk, string $srcPath, string $dstDisk, string $dstPath): array
    {
        return $this->transfer()->crossCopy($srcDisk, $srcPath, $dstDisk, $dstPath);
    }

    public function crossMove(string $srcDisk, string $srcPath, string $dstDisk, string $dstPath): array
    {
        return $this->transfer()->crossMove($srcDisk, $srcPath, $dstDisk, $dstPath);
    }

    /**
     * Content-Type (by extension) and, for a type not safe to render inline, an
     * attachment Content-Disposition — for any write that creates an S3 object.
     *
     * @return array{ContentType:string,ContentDisposition?:string}
     */
    public static function s3TypeHeaders(string $key): array
    {
        $type = self::presignContentType($key);
        $out = ['ContentType' => $type];
        if (!preg_match('#^(video/|audio/|image/(?!svg))|^application/pdf$#', $type)) {
            $out['ContentDisposition'] = 'attachment';
        }
        return $out;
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
        return $this->uploads()->chunkInitMetadata($disk, $key);
    }




















    public function mkdir(string $disk, string $path): array
    {
        return $this->transfer()->mkdir($disk, $path);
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
        return $this->edit()->cropImage($disk, $path, $x, $y, $width, $height, $savePath);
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
        return $this->edit()->applyWatermark($disk, $path, $wm, $savePath);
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
        return $this->edit()->removeWatermark($disk, $path);
    }

    public function aiTag(string $disk, string $path): array
    {
        return $this->edit()->aiTag($disk, $path);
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
        return $this->edit()->getContent($disk, $path);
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
        return $this->uploads()->putContent($disk, $path, $content);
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
        return $this->edit()->getMode($disk, $path);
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
        return $this->edit()->setMode($disk, $path, $mode);
    }

    public function presign(string $disk, string $path, string $method, int $ttl, int $sizeBytes = 0): array
    {
        return $this->uploads()->presign($disk, $path, $method, $ttl, $sizeBytes);
    }

    /**
     * Duplicate finder for the usage dashboard: groups byte-identical files under
     * the tenant's prefix and reports how much space the extra copies waste.
     *
     * Backend-agnostic and cheap by construction: one recursive listing, a size
     * pre-filter (files of a unique size can't have a twin), then a streamed
     * SHA-256 of only the size-colliding candidates, capped at $hashBudgetBytes
     * read per call — over budget it returns what it has with `truncated: true`.
     * Hidden/reserved paths follow the same rules as list().
     *
     * @return array{groups:array<int,array{hash:string,size:int,count:int,wasted:int,files:array<int,array{key:string,modified:?int}>}>,total_wasted:int,scanned_files:int,truncated:bool}
     */
    public function findDuplicates(string $disk, int $maxGroups = 50, int $hashBudgetBytes = 512 * 1024 * 1024): array
    {
        return $this->listing()->findDuplicates($disk, $maxGroups, $hashBudgetBytes);
    }

    /**
     * The token's sanitised `retention_rules` ({path,days,action}), for a module
     * that drives the sweep through the removeKeys()/listing seams.
     *
     * @return array<int,array{path:string,days:int,action:string}>
     */
    public function retentionRules(): array
    {
        return $this->claims->retentionRules;
    }

    // ── Sweep seams for modules ─────────────────────────────────────────────
    // Thin, public wrappers over the private helpers the sweeps need, so a module
    // (legal-hold, audit-export) can run its retention / fixity sweep without core
    // exposing its internals. Core carries no sweep of its own. None of the seams
    // relaxes a check: the disk/perm gates, reserved + hidden filtering, owner_only and
    // legal holds are the ones every core operation applies.

    /** The disk's filesystem, after the disk and permission gates for `$perm`. */
    public function filesystemFor(string $disk, string $perm = 'read'): \League\Flysystem\FilesystemOperator
    {
        $this->assertDisk($disk);
        $this->assertPerm($perm);
        return $this->ctx->disks->disk($disk);
    }

    /** A tenant-relative path as its real storage key (prefix applied, dot segments removed). */
    public function scopedKey(string $rel): string
    {
        return $this->scopedPath($rel);
    }

    /** A real storage key as the tenant-relative path the client sees (prefix stripped). */
    public function relativeKey(string $key): string
    {
        return $this->outKey($key);
    }

    /** Is this storage key one the token may see: not reserved/internal and not hidden for it? */
    public function isVisibleKey(string $key): bool
    {
        return $this->isPathVisibleToToken($key);
    }

    /** Is a legal hold blocking this storage key? (Enforcement is license-independent.) */
    public function isHeld(string $disk, string $key): bool
    {
        $this->assertDisk($disk);
        return $this->ctx->meta->holdBlocking($disk, $key) !== null;
    }

    /**
     * Every visible file under a tenant-relative root, recursively. The disk and
     * permission gates run when this is called, not on first iteration. Reserved and
     * hidden keys are skipped; a listing failure ends the sequence quietly (a sweep
     * is best-effort per root). It does NOT filter by
     * `owner_only`: a listing never did. Ownership is enforced when a key is acted on
     * ({@see removeKeys()} refuses another user's file). Collect before acting:
     * trashing while a lazy listing is still being iterated skips entries.
     *
     * @return iterable<int,array{key:string,rel:string,mtime:int,size:int}> `key` is the storage key
     */
    public function visibleFiles(string $disk, string $relRoot = '', string $perm = 'read'): iterable
    {
        return $this->listing()->visibleFiles($disk, $relRoot, $perm);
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
        $this->trashService()->removeKeys($disk, $keys, $mode, $each);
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
        return $this->edit()->scanForViruses($disk, $path, $scanner);
    }

    public function fileMeta(string $disk, string $path): array
    {
        $this->assertDisk($disk);
        $this->assertPerm('read');

        $scoped = $this->scopedPath($path);
        $this->assertNotSystem($scoped);
        $this->assertNotHidden($scoped);
        $fs = $this->ctx->disks->disk($disk);

        // A path with no object at all is a 404, not a 200 full of nulls: callers (the
        // MCP write tool, any "does it exist?" probe) read a 200 as "it is there". A
        // folder is a valid target too, reported as type 'dir' (its size/modified are
        // null on S3/SFTP). The token's scope root always exists (the tenant's empty
        // folder, same as /list answering 200 with no items). If the existence probe
        // itself fails, don't turn a transient backend error into a false 404, and
        // don't guess either: type stays null (unknown) unless a check succeeded.
        $type = null;
        if ($scoped === trim($this->claims->pathPrefix, '/')) {
            $type = 'dir';
        } else {
            try {
                if ($fs->fileExists($scoped)) {
                    $type = 'file';
                } elseif ($fs->directoryExists($scoped)) {
                    $type = 'dir';
                } else {
                    throw new ApiException('File or directory not found', 404, 'not_found');
                }
            } catch (ApiException $e) {
                throw $e;
            } catch (\Throwable $e) {
            }
        }

        // Each lookup is best-effort: some S3-compatible backends (notably Cloudflare R2)
        // don't return a ContentType on HeadObject, which makes Flysystem's mimeType()
        // throw. Fall back to an extension-based guess instead of failing the whole call.
        $size = null;
        try { $size = $fs->fileSize($scoped); } catch (\Throwable $e) {}

        $mime = null;
        try { $mime = $fs->mimeType($scoped); } catch (\Throwable $e) {}
        if ($mime === null || $mime === '') {
            $mime = (new \League\MimeTypeDetection\ExtensionMimeTypeDetector())
                ->detectMimeTypeFromPath($scoped) ?? 'application/octet-stream';
        }

        $modified = null;
        try { $modified = $fs->lastModified($scoped); } catch (\Throwable $e) {}

        return [
            'size'     => $size,
            'mime'     => $mime,
            'modified' => $modified,
            'type'     => $type,
        ];
    }

    private function scopedPath(string $path): string
    {
        return $this->access()->scopedPath($path);
    }

    private function outKey(string $key): string
    {
        return $this->access()->outKey($key);
    }

    private function isGatedLocal(array $config): bool
    {
        return $this->media()->isGatedLocal($config);
    }

    private function mediaRouteUrl(string $route, string $token): string
    {
        return $this->media()->mediaRouteUrl($route, $token);
    }

    /**
     * Expand a selection of files/folders into a flat zip manifest, applying every
     * guard (disk/read-perm/allow_zip/allow_download, path scope, owner_only, the
     * system-path skip) plus a pre-flight size/count check — so an oversized
     * selection is rejected with 413 before a single byte is streamed.
     *
     * @param  string[] $paths
     * @return array{entries: list<array{key:string,name:string,size:int}>, total:int, count:int}
     */
    public function zipManifest(string $disk, array $paths): array
    {
        return $this->zip()->zipManifest($disk, $paths);
    }

    /**
     * Stream the selection as a zip to php://output. Constant-memory — each entry
     * is piped through Flysystem readStream. ZipStream sends the HTTP headers
     * ($sendHeaders=false in tests). zipManifest() runs first, so a guard/size
     * violation throws (→ JSON error) before any byte is written.
     *
     * @param string[] $paths
     */
    public function streamZip(string $disk, array $paths, ?string $name = null, bool $sendHeaders = true, ?callable $beforeStream = null): void
    {
        $this->zip()->streamZip($disk, $paths, $name, $sendHeaders, $beforeStream);
    }

    /**
     * Extract a `.zip` in place into a destination folder (default: a folder named
     * after the archive, beside it). Two passes: pass 1 validates **every** entry
     * (zip-slip, dangerous-ext, allowed_ext, system-path, the bomb caps, quota) so
     * a structural violation aborts before any write. Pass 2 scans and writes each
     * entry; a scan/storage failure leaves earlier successful entries in place.
     *
     * @return array{extracted:int, dest:string, bytes:int, failed?:int, failed_entries?:string[]}
     */
    public function extractZip(string $disk, string $path, ?string $dest = null): array
    {
        return $this->zip()->extractZip($disk, $path, $dest);
    }

    private function permanentUrl(string $disk, string $path): ?string
    {
        return $this->media()->permanentUrl($disk, $path);
    }

    private function fileUrl(string $disk, string $path, ?string $version = null): string
    {
        return $this->media()->fileUrl($disk, $path, $version);
    }

    /** @see Files\MediaUrl::presignContentType() */
    public static function presignContentType(string $path): string
    {
        return Files\MediaUrl::presignContentType($path);
    }

    private function assertOwner(string $disk, string $scopedPath): void
    {
        $this->access()->assertOwner($disk, $scopedPath);
    }

    private function assertExactLocalSpelling(string $disk, string $scopedPath): void
    {
        $this->access()->assertExactLocalSpelling($disk, $scopedPath);
    }

    private function assertNotSystem(string $scopedPath, string $disk = ''): void
    {
        $this->access()->assertNotSystem($scopedPath, $disk);
    }

    private function assertNotHidden(string $scopedPath): void
    {
        $this->access()->assertNotHidden($scopedPath);
    }

    /** Delegates to Files\AccessPolicy::isPathVisibleToToken(); the contract is documented there. */
    public function isPathVisibleToToken(string $scopedPath): bool
    {
        return $this->access()->isPathVisibleToToken($scopedPath);
    }

    private static function isGitInternalSegment(string $key): bool
    {
        return Files\AccessPolicy::isGitInternalSegment($key);
    }

    /**
     * Non-throwing counterpart to assertNotSystem(), for callers (e.g. Backup) that
     * SKIP reserved paths while walking a tree.
     *
     * @deprecated Use ReservedPaths::isReserved(). Kept for paid modules built
     *             against an older core (backup calls it).
     */
    public function isReservedSystemPath(string $scopedPath): bool
    {
        return ReservedPaths::isReserved($scopedPath);
    }

    /** @deprecated Use ReservedPaths::isReservedKey(). */
    public static function isReservedKey(string $key): bool
    {
        return ReservedPaths::isReservedKey($key);
    }

    /**
     * @deprecated Use ReservedPaths::isGuardKey().
     * @param array<string,mixed> $diskConfig
     */
    public static function isGuardKey(array $diskConfig, string $key): bool
    {
        return ReservedPaths::isGuardKey($diskConfig, $key);
    }

    private function assertDisk(string $disk): void
    {
        $this->access()->assertDisk($disk);
    }

    private function assertPerm(string $perm): void
    {
        $this->access()->assertPerm($perm);
    }

    private function assertFileLeaf(string $scopedKey): void
    {
        $this->names()->assertFileLeaf($scopedKey);
    }

    private function assertNameNotHidden(string $name): void
    {
        $this->names()->assertNameNotHidden($name);
    }

    /** Delegates to Files\NamePolicy::validateUploadName(); the contract is documented there. */
    public function validateUploadName(string $name, int $sizeBytes = 0): void
    {
        $this->names()->validateUploadName($name, $sizeBytes);
    }

    /** Delegates to Files\AccessPolicy::validateUserPath(); the contract is documented there. */
    public function validateUserPath(string $path, string $disk = ''): string
    {
        return $this->access()->validateUserPath($path, $disk);
    }

    /** Delegates to Files\AccessPolicy::validateScopedPath(); the contract is documented there. */
    public function validateScopedPath(string $scopedPath, string $disk = ''): string
    {
        return $this->access()->validateScopedPath($scopedPath, $disk);
    }

    /** Delegates to Files\AccessPolicy::assertCanReadScopedPath(); the contract is documented there. */
    public function assertCanReadScopedPath(string $scopedPath, string $disk = ''): string
    {
        return $this->access()->assertCanReadScopedPath($scopedPath, $disk);
    }

    /** Delegates to Files\AccessPolicy::assertCanModifyScopedPath(); the contract is documented there. */
    public function assertCanModifyScopedPath(string $disk, string $scopedPath): string
    {
        return $this->access()->assertCanModifyScopedPath($disk, $scopedPath);
    }

    /** Delegates to Files\AccessPolicy::assertCanUseScopedPath(); the contract is documented there. */
    public function assertCanUseScopedPath(string $disk, string $scopedPath): string
    {
        return $this->access()->assertCanUseScopedPath($disk, $scopedPath);
    }

    private function assertNoHoldIfExists(string $disk, string $scopedPath): void
    {
        $this->access()->assertNoHoldIfExists($disk, $scopedPath);
    }

    /**
     * Validate multipart writes before S3 completes them; init may choose a free name.
     * $snapshotOnFinish: the caller's finish step writes through upload() (tus), which
     * snapshots a versioned file itself, so an overwrite of one is not refused here.
     */
    public function validateChunkUpload(string $disk, string $key, int $size, bool $resolveCollision = false, bool $snapshotOnFinish = false): string
    {
        return $this->uploads()->validateChunkUpload($disk, $key, $size, $resolveCollision, $snapshotOnFinish);
    }

    /** Delegates to Files\AccessPolicy::assertCanReadTree(); the contract is documented there. */
    public function assertCanReadTree(string $disk, string $scopedDir): void
    {
        $this->access()->assertCanReadTree($disk, $scopedDir);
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
        $this->uploads()->writeScopedFile($disk, $scopedPath, $content);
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
        $this->uploads()->attachDerivedFile($disk, $srcScopedPath, $dstScopedPath);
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
        $this->uploads()->attachCopiedFile($srcDisk, $srcScopedPath, $dstDisk, $dstScopedPath);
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
        $this->uploads()->writeScopedStream($disk, $scopedPath, $stream);
    }
}
