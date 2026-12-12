<?php

declare(strict_types=1);

namespace FluxFiles\Files;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- JSON API exceptions: the message travels in the JSON error envelope and is never rendered as HTML
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fread, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.WP.AlternativeFunctions.unlink_unlink -- core is a WordPress-independent library (it also runs standalone): streamed file handles on storage-resident state cannot go through WP_Filesystem/wp_delete_file

use FluxFiles\ApiException;
use FluxFiles\ExifStripper;
use FluxFiles\HiddenNames;
use FluxFiles\ReservedPaths;
use FluxFiles\TempDir;

/**
 * Zip download (manifest + stream) and zip extraction, with the zip-slip,
 * zip-bomb, owner/hold/quota and scan guards. Split out of FileManager unchanged.
 *
 * @internal Not part of the public API: reach it through FileManager.
 */
final class Zip
{
    private FileContext $ctx;

    private AccessPolicy $access;

    private NamePolicy $names;

    private WriteGuard $guard;

    private MetaSync $metaSync;

    /** Entries above this are treated as slow (inflate/scan/variants) and run outside the index lock; its single home is MetaSync. */
    private const BULK_SLOW_BYTES = MetaSync::BULK_SLOW_BYTES;

    /**
     * Largest entry `strip_exif` reads into memory to rewrite (the same limit
     * FileManager::upload() applies); a bigger file is stored as-is.
     */
    private const STRIP_EXIF_MAX = 64 * 1024 * 1024;

    public function __construct(FileContext $ctx, AccessPolicy $access, NamePolicy $names, WriteGuard $guard, MetaSync $metaSync)
    {
        $this->ctx = $ctx;
        $this->access = $access;
        $this->names = $names;
        $this->guard = $guard;
        $this->metaSync = $metaSync;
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

    private function assertNoActiveHold(string $disk, string $scopedPath): void
    {
        $this->access->assertNoActiveHold($disk, $scopedPath);
    }

    private function assertExt(string $ext): void
    {
        $this->names->assertExt($ext);
    }

    private function assertSafeFilename(string $name): void
    {
        $this->names->assertSafeFilename($name);
    }

    private function assertValidName(string $name, bool $checkChars = true): void
    {
        $this->names->assertValidName($name, $checkChars);
    }

    private function uniqueName($fs, string $dirUser, string $name, array $planned = []): string
    {
        return $this->names->uniqueName($fs, $dirUser, $name, $planned);
    }

    private function quotaCheck(string $disk, int $bytes, int $files): void
    {
        $this->guard->quotaCheck($disk, $bytes, $files);
    }

    private function assertNoVirus(string $localPath, string $name): void
    {
        $this->guard->assertNoVirus($localPath, $name);
    }

    private function assertNoPii(string $localPath, string $name): void
    {
        $this->guard->assertNoPii($localPath, $name);
    }

    private function keepVersion(string $disk, string $scopedKey, $fs): void
    {
        $this->guard->keepVersion($disk, $scopedKey, $fs);
    }

    private function safeRel(string $rel): string
    {
        return $this->metaSync->safeRel($rel);
    }

    private function s3WriteConfigFor(string $disk, string $key, bool $exists): array
    {
        return $this->metaSync->s3WriteConfigFor($disk, $key, $exists);
    }

    private function bulkTick(string $disk, array &$b): void
    {
        $this->metaSync->bulkTick($disk, $b);
    }

    private function bulkPause(string $disk, array &$b): void
    {
        $this->metaSync->bulkPause($disk, $b);
    }

    private function bulkResume(string $disk, array &$b): void
    {
        $this->metaSync->bulkResume($disk, $b);
    }

    private function bulkClose(string $disk, array &$b): void
    {
        $this->metaSync->bulkClose($disk, $b);
    }

    /** Default zip/extract limits (overridable per token via zip_max_mb / zip_max_files). */
    private const ZIP_DEFAULT_MAX_MB = 1024;
    private const ZIP_DEFAULT_MAX_FILES = 10000;


    /** True for FluxFiles-internal keys that must never be zipped/exposed. */
    private function isSystemKey(string $key): bool
    {
        return ReservedPaths::isReserved($key);
    }

    /**
     * Copy $in → $out, refusing to write more than $limit bytes. Returns the byte
     * count, or null when the source held more than $limit (output then partial).
     *
     * @param resource $in
     * @param resource $out
     */
    private static function copyCapped($in, $out, int $limit): ?int
    {
        $n = 0;
        while (!feof($in)) {
            $chunk = fread($in, 65536);
            if ($chunk === false || $chunk === '') {
                break;
            }
            $n += strlen($chunk);
            if ($n > $limit) {
                return null;
            }
            fwrite($out, $chunk);
        }
        return $n;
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
        $this->assertDisk($disk);
        $this->assertPerm('read');
        if (!$this->ctx->claims->allowZip) {
            throw new ApiException('Zip download is not allowed', 403, 'zip_forbidden');
        }
        if (!$this->ctx->claims->allowDownload) {
            throw new ApiException('Download is not allowed for this token', 403, 'download_forbidden');
        }
        $paths = array_values(array_filter(array_map('strval', $paths), static fn ($p) => $p !== ''));
        if ($paths === []) {
            throw new ApiException('No paths to zip', 400, 'zip_empty');
        }

        $maxFiles = $this->ctx->claims->zipMaxFiles > 0 ? $this->ctx->claims->zipMaxFiles : self::ZIP_DEFAULT_MAX_FILES;
        $maxBytes = ($this->ctx->claims->zipMaxMb > 0 ? $this->ctx->claims->zipMaxMb : self::ZIP_DEFAULT_MAX_MB) * 1024 * 1024;

        $fs = $this->ctx->disks->disk($disk);
        $entries = [];
        $seen = [];
        $total = 0;

        $add = function (string $key, string $name, int $size) use (&$entries, &$seen, &$total, $maxFiles, $maxBytes): void {
            // De-dupe archive names so two same-named picks don't collide.
            $candidate = $name;
            $i = 1;
            while (isset($seen[$candidate])) {
                $dot = strrpos($name, '.');
                $candidate = ($dot !== false && $dot > 0)
                    ? substr($name, 0, $dot) . " ({$i})" . substr($name, $dot)
                    : $name . " ({$i})";
                $i++;
            }
            $seen[$candidate] = true;
            $entries[] = ['key' => $key, 'name' => $candidate, 'size' => $size];
            $total += $size;
            if (count($entries) > $maxFiles) {
                throw new ApiException('Too many files to zip', 413, 'zip_too_many', ['max' => $maxFiles]);
            }
            if ($total > $maxBytes) {
                throw new ApiException('Selection is too large to zip', 413, 'zip_too_large', ['max_mb' => (int) ($maxBytes / 1048576)]);
            }
        };

        foreach ($paths as $p) {
            $scoped = $this->scopedPath($p);
            $this->assertNotSystem($scoped);
            $this->assertNotHidden($scoped);

            if ($fs->directoryExists($scoped)) {
                $this->assertOwnsTree($disk, $scoped);
                // Keep the selected folder itself as the top entry in the archive.
                $parent = strpos($scoped, '/') !== false ? substr($scoped, 0, strrpos($scoped, '/') + 1) : '';
                foreach ($fs->listContents($scoped, true) as $item) {
                    if (!$item->isFile()) {
                        continue;
                    }
                    $key = $item->path();
                    if ($this->isSystemKey($key) || $this->isHiddenForToken($key)) {
                        continue;
                    }
                    $rel = ($parent !== '' && str_starts_with($key, $parent)) ? substr($key, strlen($parent)) : $key;
                    $add($key, $rel, (int) ($item->fileSize() ?? 0));
                }
            } elseif ($fs->fileExists($scoped)) {
                if ($this->isSystemKey($scoped)) {
                    continue;
                }
                $this->assertOwner($disk, $scoped);
                $add($scoped, basename($scoped), (int) $fs->fileSize($scoped));
            } else {
                throw new ApiException('Path not found: ' . $p, 404, 'not_found');
            }
        }

        if ($entries === []) {
            throw new ApiException('Nothing to zip', 400, 'zip_empty');
        }
        return ['entries' => $entries, 'total' => $total, 'count' => count($entries)];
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
        $manifest = $this->zipManifest($disk, $paths);
        // Every guard has passed and nothing is on the wire yet — the one point a
        // caller can still record the download (audit) before ZipStream takes over
        // the response and the request ends in an exit.
        if ($beforeStream !== null) {
            $beforeStream($manifest);
        }
        $fs = $this->ctx->disks->disk($disk);

        $zip = new \ZipStream\ZipStream(
            outputName: $this->zipFilename($name, $paths),
            contentType: 'application/zip',
            sendHttpHeaders: $sendHeaders,
            defaultEnableZeroHeader: true,
        );
        foreach ($manifest['entries'] as $e) {
            $stream = $fs->readStream($e['key']);
            $zip->addFileFromStream($e['name'], $stream);
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
        $zip->finish();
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
        $this->assertDisk($disk);
        $this->assertPerm('write');
        if (!$this->ctx->claims->allowExtract) {
            throw new ApiException('Extracting archives is not allowed', 403, 'extract_forbidden');
        }
        if (!class_exists(\ZipArchive::class)) {
            throw new ApiException('Zip extraction is unavailable on this server', 501, 'zip_unavailable');
        }

        $scoped = $this->scopedPath($path);
        $this->assertNotSystem($scoped);
        $this->assertNotHidden($scoped);
        $this->assertPerm('read');
        $this->assertOwner($disk, $scoped);
        $fs = $this->ctx->disks->disk($disk);
        if (!$fs->fileExists($scoped)) {
            throw new ApiException('Archive not found', 404, 'not_found');
        }
        if (strtolower(pathinfo($scoped, PATHINFO_EXTENSION)) !== 'zip') {
            throw new ApiException('Not a .zip archive', 400, 'not_a_zip');
        }

        // Destination in user space (so the return value is prefix-relative), then scoped.
        if ($dest === null || trim($dest) === '') {
            $dir = strpos($path, '/') !== false ? substr($path, 0, strrpos($path, '/')) : '';
            $folder = (string) preg_replace('/\.zip$/i', '', basename($path));
            $destUser = ($dir !== '' ? rtrim($dir, '/') . '/' : '') . $folder;
        } else {
            $destUser = trim($dest);
        }
        $destScoped = $this->scopedPath($destUser);
        $this->assertNotSystem($destScoped, $disk);
        $this->assertNotHidden($destScoped);
        // A file at the destination can't hold the extracted entries (the writes
        // would fail one by one with a raw 500).
        if ($destScoped !== '' && $fs->fileExists($destScoped)) {
            throw new ApiException('The extract destination is a file, not a folder', 400, 'dest_not_folder');
        }

        $maxFiles = $this->ctx->claims->zipMaxFiles > 0 ? $this->ctx->claims->zipMaxFiles : self::ZIP_DEFAULT_MAX_FILES;
        $maxBytes = ($this->ctx->claims->zipMaxMb > 0 ? $this->ctx->claims->zipMaxMb : self::ZIP_DEFAULT_MAX_MB) * 1024 * 1024;

        // ZipArchive needs a local path — copy the archive down (uniform across disks).
        $tmp = TempDir::file('ffzip');
        $src = $fs->readStream($scoped);
        $dstH = fopen($tmp, 'wb');
        stream_copy_to_stream($src, $dstH);
        fclose($dstH);
        if (is_resource($src)) {
            fclose($src);
        }

        $bulk = ['open' => false, 'n' => 0, 't' => 0.0];
        try {
            $za = new \ZipArchive();
            if ($za->open($tmp) !== true) {
                throw new ApiException('The archive is corrupt or unreadable', 400, 'bad_zip');
            }

            // ── Pass 1: validate every entry + resolve its final target, write nothing ──
            $prefix = $destScoped !== '' ? rtrim($destScoped, '/') . '/' : '';
            $collision = $this->ctx->claims->uploadCollision; // rename (default) | overwrite | reject
            $plan = [];   // list of ['orig' => entryName, 'target' => scopedDstKey]
            // Targets the plan has already claimed (case-folded: Readme.md and README.md
            // are one file on a case-insensitive disk). Without it an entry could be
            // planned onto a name an earlier entry was just given (a.txt renamed to
            // `a (1).txt`, then the archive's own `a (1).txt` overwrote it).
            $planned = [];
            $total = 0;
            for ($i = 0; $i < $za->numFiles; $i++) {
                $stat = $za->statIndex($i);
                if ($stat === false) {
                    continue;
                }
                $name = (string) $stat['name'];
                if ($name === '' || substr($name, -1) === '/') {
                    continue; // directory entry — created implicitly on write
                }
                // Zip-slip: reject absolute / drive-letter / any ".." segment.
                $norm = str_replace('\\', '/', $name);
                if ($norm[0] === '/' || preg_match('#(^|/)\.\.(/|$)#', $norm) || preg_match('#^[A-Za-z]:#', $norm)) {
                    throw new ApiException('Archive contains an unsafe path', 403, 'zip_slip', ['entry' => $name]);
                }
                $rel = $this->safeRel($norm);
                if ($rel === '') {
                    continue;
                }
                // show_hidden=false: dot-entries (`.ssh/authorized_keys`, macOS
                // `__MACOSX/._x`) are skipped, mirroring zipManifest()'s skip on
                // the way out — a token that can't see dotfiles can't plant them.
                if ($this->isHiddenForToken($prefix . $rel) || HiddenNames::matches($rel)) {
                    continue;
                }
                if ($this->isSystemKey($rel)) {
                    throw new ApiException('Archive targets a system path', 403, 'system_path', ['entry' => $name]);
                }
                // Same policy as upload: block dangerous extensions + honour allowed_ext.
                $this->assertSafeFilename(basename($rel));
                $this->assertExt(strtolower(pathinfo($rel, PATHINFO_EXTENSION)));
                foreach (explode('/', $rel) as $segment) {
                    try {
                        $this->assertValidName($segment);
                    } catch (ApiException $ex) {
                        throw new ApiException($ex->getMessage(), $ex->getHttpCode(), $ex->getErrorCode(), $ex->getErrorParams() + ['entry' => $name]);
                    }
                }

                // Collision with an existing destination file → honour owner_only +
                // the upload_collision policy (extract no longer clobbers silently).
                $target = $prefix . $rel;
                // Per-entry, disk-aware: isSystemKey() above has no `.git` arm, so
                // without this an archive carrying `.git/config` (or a whole planted
                // repo) is the one write path that skips the SFTP git-internal block.
                $this->assertNotSystem($target, $disk);
                $overwrite = false;
                $onDisk = $fs->fileExists($target);
                if ($onDisk || isset($planned[mb_strtolower($target)])) {
                    if ($onDisk) {
                        $this->assertOwner($disk, $target); // don't overwrite another user's file
                    }
                    if ($collision === 'overwrite' && !$onDisk) {
                        // Two entries of ONE archive spelling the same name: the later wins, as in unzip.
                    } elseif ($collision === 'overwrite') {
                        $this->assertNoActiveHold($disk, $target);
                        $overwrite = true;
                    }
                    if ($collision === 'reject') {
                        throw new ApiException('A file already exists at the destination', 409, 'name_conflict', ['name' => $rel]);
                    }
                    if ($collision !== 'overwrite') { // 'rename' → keep both
                        $dir = strpos($target, '/') !== false ? substr($target, 0, strrpos($target, '/')) : '';
                        $target = ($dir !== '' ? $dir . '/' : '') . $this->uniqueName($fs, $dir, basename($target), $planned);
                    }
                }
                $planned[mb_strtolower($target)] = true;

                $total += (int) $stat['size'];
                $plan[] = ['orig' => $name, 'target' => $target, 'size' => (int) $stat['size'], 'overwrite' => $overwrite];
                if (count($plan) > $maxFiles) {
                    throw new ApiException('Archive has too many files', 413, 'zip_too_many', ['max' => $maxFiles]);
                }
                if ($total > $maxBytes) {
                    throw new ApiException('Archive is too large to extract', 413, 'zip_too_large', ['max_mb' => (int) ($maxBytes / 1048576)]);
                }
            }
            if ($plan === []) {
                throw new ApiException('The archive has no extractable files', 400, 'zip_empty');
            }
            // Quota on the total uncompressed size.
            if ($this->ctx->quotaManager !== null) {
                $newTargets = [];
                if ($this->ctx->claims->maxFiles > 0) {
                    foreach ($plan as $entry) {
                        if (!$fs->fileExists($entry['target'])) {
                            $newTargets[$entry['target']] = true;
                        }
                    }
                }
                $this->quotaCheck($disk, $total, count($newTargets));
            }

            // ── Pass 2: write each entry + register it in the same pipeline as an
            // upload (metadata + folder index + hash + image variants), so extracted
            // files get thumbnails and show up in search — not just on disk. ──
            $written = 0;
            $failed = []; // entries whose data could not be read from the archive
            // One index + dirs.json write per batch window instead of ~3 per entry.
            // Slow entries (scanner configured, or large) run their inflate/scan/
            // variant work with the window paused, i.e. without the index lock.
            $anyScanner = $this->ctx->virusScanner !== null || $this->ctx->dlpScanner !== null;
            foreach ($plan as $e) {
                $slow = $anyScanner || $this->ctx->claims->stripExif || $e['size'] > self::BULK_SLOW_BYTES;
                if ($slow) {
                    $this->bulkPause($disk, $bulk);
                }
                $stream = $za->getStream($e['orig']);
                if (!is_resource($stream)) {
                    // Don't drop it silently: the caller sees which entries are missing.
                    $failed[] = $e['orig'];
                    $this->bulkResume($disk, $bulk);
                    continue;
                }
                // Spool to a local temp so we can both write to $fs and feed the
                // metadata/variant pipeline a local path (uniform across disks).
                $entryTmp = TempDir::file('ffex');
                $eh = fopen($entryTmp, 'wb');
                // The bomb caps in pass 1 trust the size the archive DECLARES in its
                // central directory. Enforce it on the bytes actually inflated, so a
                // lying header can't fill the temp dir (or storage) past the cap.
                $copied = self::copyCapped($stream, $eh, $e['size']);
                fclose($eh);
                fclose($stream);
                if ($copied === null) {
                    @unlink($entryTmp);
                    throw new ApiException('Archive is too large to extract', 413, 'zip_too_large',
                        ['max_mb' => (int) ($maxBytes / 1048576), 'entry' => $e['orig'], 'extracted' => $written]);
                }
                try {
                    // Virus scan (paid Virus module) per entry, BEFORE it is written.
                    // A threat aborts the whole extract: entries already written were
                    // each scanned clean, so the guarantee holds — no infected byte is
                    // ever written — while the rest of a malicious archive is refused.
                    // Deliberately no rollback: with collision=overwrite an extracted
                    // entry may have replaced a pre-existing file, and deleting those
                    // would destroy the user's own data over someone else's archive.
                    if ($this->ctx->virusScanner !== null) {
                        try {
                            $this->assertNoVirus($entryTmp, basename($e['target']));
                        } catch (ApiException $ex) {
                            throw new ApiException(
                                $ex->getMessage(),
                                $ex->getHttpCode(),
                                $ex->getErrorCode(),
                                $ex->getErrorParams() + ['entry' => $e['orig'], 'extracted' => $written]
                            );
                        }
                    }
                    // PII scan (paid DLP module) per entry, BEFORE it is written — same
                    // per-entry, no-rollback contract as the virus scan above (one
                    // PII-bearing entry aborts the rest of the archive; entries already
                    // written stay written).
                    if ($this->ctx->dlpScanner !== null) {
                        try {
                            $this->assertNoPii($entryTmp, basename($e['target']));
                        } catch (ApiException $ex) {
                            throw new ApiException(
                                $ex->getMessage(),
                                $ex->getHttpCode(),
                                $ex->getErrorCode(),
                                $ex->getErrorParams() + ['entry' => $e['orig'], 'extracted' => $written]
                            );
                        }
                    }
                    // Same privacy rule as upload(): an archive of phone photos must not
                    // be a way around `strip_exif`. Magic-byte detection, lossless.
                    if ($this->ctx->claims->stripExif && (int) @filesize($entryTmp) <= self::STRIP_EXIF_MAX) {
                        $raw = @file_get_contents($entryTmp);
                        $res = is_string($raw) ? ExifStripper::strip($raw) : null;
                        if ($res !== null && $res['removed']) {
                            @file_put_contents($entryTmp, $res['data']);
                        }
                        unset($raw, $res);
                    }
                    // Overwriting an existing file (collision=overwrite) → snapshot the
                    // current bytes (Versioning module) first, like upload()/putContent()
                    // do — an overwrite by unzip must be as reversible as any other.
                    if ($e['overwrite']) {
                        $this->keepVersion($disk, $e['target'], $fs);
                    }
                    $in = fopen($entryTmp, 'rb');
                    $fs->writeStream($e['target'], $in, $this->s3WriteConfigFor($disk, $e['target'], (bool) $e['overwrite']));
                    if (is_resource($in)) {
                        fclose($in);
                    }
                    $this->bulkResume($disk, $bulk);
                    $this->registerExtractedFile($disk, $fs, $e['target'], $entryTmp, $bulk, $e['size'] > self::BULK_SLOW_BYTES);
                } finally {
                    @unlink($entryTmp);
                }
                $written++;
                $this->bulkTick($disk, $bulk);
            }
            $za->close();
        } finally {
            @unlink($tmp);
            $this->bulkClose($disk, $bulk);
        }

        $out = ['extracted' => $written, 'dest' => $this->outKey($destScoped), 'bytes' => $total];
        if ($failed !== []) {
            $out['failed'] = count($failed);
            $out['failed_entries'] = array_slice($failed, 0, 20);
        }
        $this->ctx->quotaManager?->commitMeter(); // the write succeeded: refresh the meter cache from this check
        return $out;
    }


    /**
     * Register a freshly-extracted file in the same pipeline as an upload so it
     * isn't a second-class citizen: folder index (search), metadata (owner / size /
     * mime / image dims), content hash (dedup), and image variants (thumbnails).
     * Best-effort per step — a failure on one file never aborts the extract. AI
     * auto-tag is intentionally skipped (would be costly per file on a bulk extract).
     *
     * @param string $key       scoped destination key (already written to $fs)
     * @param string $localPath local copy of the file's bytes (for dims/mime/variants)
     */
    private function registerExtractedFile(string $disk, $fs, string $key, string $localPath, array &$bulk, bool $slow = false): void
    {
        $this->ctx->meta->trackParents($disk, $key); // folder search index
        $name = basename($key);
        $attrs = [
            'uploaded_by' => $this->ctx->claims->userId,
            'size'        => (int) (@filesize($localPath) ?: 0),
            'modified'    => time(),
            'created'     => time(),
        ];
        $mime = @mime_content_type($localPath);
        if ($mime !== false && $mime !== '' && $mime !== null) {
            $attrs['mime'] = $mime;
        }
        $isImage = $this->ctx->imageOptimizer->isImage($name);
        if ($isImage) {
            $dims = @getimagesize($localPath);
            if (is_array($dims) && isset($dims[0], $dims[1])) {
                $attrs['width']  = (int) $dims[0];
                $attrs['height'] = (int) $dims[1];
            }
        }
        $this->ctx->meta->save($disk, $key, $attrs); // also adds the file to the search index

        $hash = @hash_file('sha256', $localPath);
        if ($hash !== false) {
            $this->ctx->meta->saveHash($disk, $key, $hash);
        }
        if ($isImage) {
            if ($slow) {
                $this->bulkPause($disk, $bulk); // variant generation of a big image: not under the index lock
            }
            try {
                $this->ctx->imageOptimizer->process($fs, $key, $localPath); // thumb/medium/large WebP
            } catch (\Throwable $e) {
                \FluxFiles\Log::warn('FluxFiles: variant gen for extracted file failed — ' . $e->getMessage());
            }
        }
    }

    /** A safe download filename: the caller's name, else a single selection's name, else 'files'. */
    private function zipFilename(?string $name, array $paths): string
    {
        $base = ($name !== null && trim($name) !== '') ? trim($name) : '';
        if ($base === '' && count($paths) === 1) {
            $base = basename(rtrim((string) $paths[0], '/'));
        }
        $base = (string) preg_replace('/\.zip$/i', '', $base);
        $base = (string) preg_replace('/[^A-Za-z0-9._ -]+/', '_', $base);
        $base = trim($base);
        return ($base === '' ? 'files' : $base) . '.zip';
    }
}
