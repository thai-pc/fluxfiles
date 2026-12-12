<?php

declare(strict_types=1);

namespace FluxFiles\Files;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- JSON API exceptions: the message travels in the JSON error envelope and is never rendered as HTML
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.unlink_unlink -- core is a WordPress-independent library (it also runs standalone): streamed file handles on staged temp files cannot go through WP_Filesystem/wp_delete_file

use FluxFiles\ApiException;
use FluxFiles\Log;
use FluxFiles\TempDir;

/**
 * The checks every write goes through, in ONE fixed order (PLAN-3.6-FILEMANAGER s4):
 * disk, perm, feature claim, scope, root, system, hidden, name rules, target, owner,
 * hold, quota, scan, version snapshot, write, bookkeeping. check() runs the
 * pre-write steps for a WriteIntent with no side effects; the quota, scan and
 * version helpers below were moved here from FileManager unchanged.
 *
 * check() is adopted by the module write primitives (writeScopedFile/Stream);
 * upload, putContent, presign and the chunk preflight use the narrower steps below
 * (uploadTarget, checkUploadTarget, checkEdit, assertNoUnsnapshottableOverwrite) because
 * their key can change mid-flight (collision rename, optimize rename). The relocations
 * (move/copy/cross*) share relocationTarget(); crop and watermark write through
 * writeScopedFile(). rename, mkdir, restore, extract, removeWatermark, aiTag and setMode
 * keep their own, already conforming, order.
 *
 * @internal Not part of the public API: reach it through FileManager.
 */
final class WriteGuard
{
    private FileContext $ctx;

    private AccessPolicy $access;

    private NamePolicy $names;

    public function __construct(FileContext $ctx, AccessPolicy $access, NamePolicy $names)
    {
        $this->ctx = $ctx;
        $this->access = $access;
        $this->names = $names;
    }

    /**
     * Steps 1-12 for $intent, side-effect free. Returns the normalised scoped key
     * the caller must write to (never the raw one it passed in).
     *
     * Step 12 (quota) runs only when the intent knows its size ($intent->bytes); a
     * caller that must stage the bytes first (a stream) calls checkQuota() afterwards.
     * Steps 3 (feature claim), 5 (root) and 9 (target) are not part of a module write.
     */
    public function check(WriteIntent $intent): string
    {
        $this->access->assertDisk($intent->disk);                                  // 1 D
        $this->access->assertPerm('write');                                        // 2 P
        $key = $this->access->validateScopedPath($intent->key, $intent->disk);     // 4 S + 6 Y
        $this->access->assertNotHidden($key);                                      // 7 H
        $this->names->assertFileLeaf($key);                                        // 8 FL, E, SF, HN
        if ($intent->strictName) {
            $this->names->assertValidName(NamePolicy::leafOf($key));               // 8 V
        }
        $this->access->assertOwner($intent->disk, $key);                           // 10 O
        $this->access->assertNoHoldIfExists($intent->disk, $key);                  // 11 L
        if ($intent->bytes !== null) {
            $intent->existingBytes = $this->existingSize($this->ctx->disks->disk($intent->disk), $key);
            $this->assertWriteFits($intent->disk, $intent->bytes, $intent->existingBytes); // 12 Q
        }
        return $key;
    }

    /**
     * Steps 6-8 for the destination of a relocation (move, copy, cross-disk copy and
     * move): system path, show_hidden, reserved/hidden name and the name rules (V, which
     * move/copy/cross* never applied to the destination: P6). Judged on the scoped
     * destination key, so every relocation answers alike.
     *
     * $checkChars = false (the destination keeps the source's leaf) skips only the
     * character rule, so a file written out-of-band under a legacy name (`a:b.txt`)
     * can still be moved to another folder; the 240-byte length rule always applies,
     * as it does for a restore. Callers pass leaf(from) !== leaf(to).
     */
    public function relocationTarget(string $disk, string $scopedTo, bool $checkChars = true): void
    {
        $leaf = NamePolicy::leafOf($scopedTo);
        $this->access->assertNotSystem($scopedTo, $disk);                          // 6 Y
        $this->access->assertNotHidden($scopedTo);                                 // 7 H
        $this->names->assertNameNotHidden($leaf);                                  // 8 HN
        $this->names->assertValidName($leaf, $checkChars);                         // 8 V
    }

    /**
     * Steps 4-8 for an upload-shaped target ($dirUser/$name): scope, system path, the
     * final key's leaf is the very name that was validated, final-leaf rules, show_hidden.
     * Also re-runs the name character/length rule (V), so a name that changed after the
     * first check (collision rename, auto-optimize rename) is never judged by less than
     * the original was. Returns the scoped key.
     */
    public function uploadTarget(string $disk, string $dirUser, string $name): string
    {
        $this->names->assertValidName($name);                                       // 8 V
        $scoped = $this->access->scopedPath(rtrim($dirUser, '/') . '/' . $name);    // 4 S
        $this->access->assertNotSystem($scoped, $disk);                             // 6 Y
        // Every name check ran on $name, but the write goes to $scoped:
        // scopedPath() drops `.`/`..`/empty segments, so a name of `..` (or '')
        // collapses and the LAST segment of `path` becomes the file name
        // unchecked (`path=shell.php` + `name=..` → shell.php). The final key's
        // leaf must be the very name that was validated, and is re-checked.
        if (NamePolicy::leafOf($scoped) !== $name) {
            throw new ApiException('Name contains invalid characters', 400, 'name_invalid');
        }
        $this->names->assertFileLeaf($scoped);                                      // 8 FL, E, SF, HN
        $this->access->assertNotHidden($scoped);                                    // 7 H
        return $scoped;
    }

    /**
     * Steps 9-12 for an upload, before any scan or transform: a 'reject' policy refuses
     * an existing name; an overwrite of an existing file honours owner_only and legal
     * hold; then quota (this file counted as new). A 'rename' policy picks its free name
     * later, so there is nothing to refuse here and no extra existence probe.
     */
    public function checkUploadTarget($fs, string $disk, string $scopedKey, string $name, int $bytes): void
    {
        $collision = $this->ctx->claims->uploadCollision;
        if (($collision === 'reject' || $collision === 'overwrite') && $fs->fileExists($scopedKey)) {
            if ($collision === 'reject') {
                throw new ApiException('A file with this name already exists', 409, 'name_conflict', ['name' => $name]);
            }
            $this->access->assertOwner($disk, $scopedKey);                          // 10 O
            $this->access->assertNoActiveHold($disk, $scopedKey);                   // 11 L
        }
        $this->quotaCheck($disk, $bytes, 1);                                        // 12 Q
    }

    /**
     * Step 3 for the content editor: `allow_code_edit` (default off). This claim is
     * also the one explicit opt-in to editing an EXISTING file whose extension is on
     * the dangerous list (see checkEdit()); there is no other way to reach that edit.
     */
    public function assertCodeEditAllowed(): void
    {
        if (!$this->ctx->claims->allowCodeEdit) {
            throw new ApiException('Editing file content is not allowed', 403, 'edit_forbidden');
        }
    }

    /**
     * Steps 6, 7, 10, 11 and the extension policy for an in-place edit of an EXISTING
     * file (putContent). The always-dangerous-extension rule (SF) is deliberately not
     * applied: editing an existing .php/.sh/.env on a server you manage is the whole
     * point of the editor, so it is allowed, but only behind `allow_code_edit`
     * (assertCodeEditAllowed(), checked first; P16 in PLAN-3.6-FILEMANAGER). The edit
     * never creates a file and `allowed_ext` still applies. Returns the scoped key.
     */
    public function checkEdit(string $disk, string $path): string
    {
        $scoped = $this->access->scopedPath($path);                                 // 4 S
        $this->access->assertNotSystem($scoped, $disk);                             // 6 Y
        $this->access->assertNotHidden($scoped);                                    // 7 H
        // Overwriting a file's content is a destructive modify — honour owner_only,
        // like delete/rename/move/crop/watermark do (it was missing here).
        $this->access->assertOwner($disk, $scoped);                                 // 10 O
        $this->access->assertNoActiveHold($disk, $scoped);                          // 11 L
        $this->names->assertExt(strtolower(pathinfo($scoped, PATHINFO_EXTENSION))); // 8 E
        return $scoped;
    }

    /**
     * Step 14 for a write whose bytes never pass through this server (presigned PUT/POST,
     * S3 multipart): the pre-overwrite snapshot cannot be taken at the moment of
     * replacement, and taking it at mint time would miss any edit made during the URL's
     * lifetime, so an overwrite is refused while Versioning is wired. $code is the error
     * code of the calling route.
     */
    public function assertNoUnsnapshottableOverwrite(string $code): void
    {
        if ($this->ctx->versionKeeper !== null) {
            throw new ApiException('This file has version history and cannot be replaced by a direct upload', 409, $code);
        }
    }

    /** Step 12 for a write of $bytes to $scopedKey (byte delta over an existing file; files+1 when new). */
    public function checkQuota(string $disk, string $scopedKey, int $bytes): void
    {
        $fs = $this->ctx->disks->disk($disk);
        $this->assertWriteFits($disk, $bytes, $this->existingSize($fs, $scopedKey));
    }

    /**
     * Step 13 for bytes held in memory: stage them to a temp file the scanners can
     * read, run the virus then the DLP scan, always unlink. No scanner wired: no-op.
     */
    public function scanContent(string $content, string $name): void
    {
        if ($this->ctx->virusScanner === null && $this->ctx->dlpScanner === null) {
            return;
        }
        $tmp = TempDir::file('ffwsf');
        if ($tmp === false || @file_put_contents($tmp, $content) === false) {
            if (is_string($tmp)) { @unlink($tmp); }
            $code = $this->ctx->virusScanner !== null ? 'virus_failed' : 'dlp_failed';
            throw new ApiException('Could not stage content for scanning', 500, $code);
        }
        try {
            $this->assertNoVirus($tmp, $name);
            // PII scan (paid DLP module) — module-generated bytes (AI Vision output,
            // C2PA-signed output, ...) go through this same shared write path, so DLP
            // coverage is free for any future module that writes through it too.
            $this->assertNoPii($tmp, $name);
        } finally {
            @unlink($tmp);
        }
    }

    /**
     * Quota + max_files check for a write of $bytes / $files: ONE live storage walk
     * at most, never a cached figure (see QuotaManager::check() for the guarantee).
     */
    public function quotaCheck(string $disk, int $bytes, int $files): void
    {
        $this->ctx->quotaManager?->check(
            $disk, $this->ctx->claims->pathPrefix, $bytes, $files,
            $this->ctx->claims->maxStorageMb, $this->ctx->claims->maxFiles
        );
    }

    /**
     * Reject $localPath if it looks like it contains PII per the tenant's configured
     * entity types/threshold. No scanner wired → no-op.
     *
     * The v1 scan-eligibility filter (§2.1/§9.3 of the design doc) runs FIRST, in
     * core, before the (possibly-down) engine is ever called: a file whose extension
     * isn't on `dlp_scan_extensions`, or whose size exceeds `dlp_max_scan_kb`, is
     * SKIPPED — not blocked, and not logged as scanned. This is the one structural
     * difference from assertNoVirus (which scans every file, format-agnostic).
     *
     * **Fail-closed on purpose** for anything that *is* eligible: anything the
     * scanner throws (no engine configured, licence expired, Presidio down)
     * propagates and the write is refused. A malformed verdict counts as detected,
     * same as assertNoVirus's "malformed verdict counts as infected."
     */
    public function assertNoPii(string $localPath, string $name): void
    {
        if ($this->ctx->dlpScanner === null) {
            return;
        }
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (!in_array($ext, $this->ctx->claims->dlpScanExtensions, true)) {
            return; // not a text-bearing extension — skip, not block (§2.1)
        }
        $maxBytes = $this->ctx->claims->dlpMaxScanKb * 1024;
        $size = @filesize($localPath);
        if ($size === false) {
            // Couldn't stat the file at all — this is not a confirmed-oversized skip,
            // it's an unknown state, so fail closed rather than silently letting an
            // unscannable write through.
            throw new ApiException('Could not determine file size for DLP scanning', 500, 'dlp_failed', ['name' => $name]);
        }
        if ($size > $maxBytes) {
            return; // confirmed oversized — skip, not block (§9.3)
        }
        $verdict = ($this->ctx->dlpScanner)($localPath, $name);
        if (!is_array($verdict) || ($verdict['clean'] ?? false) !== true) {
            $entities = (is_array($verdict) && is_array($verdict['entities'] ?? null))
                ? array_values(array_map('strval', $verdict['entities']))
                : [];
            throw new ApiException(
                'This file appears to contain personal data (PII) the token is not allowed to store',
                422,
                'pii_detected',
                ['name' => $name, 'entities' => $entities]
            );
        }
    }

    /**
     * Reject $localPath if the scanner calls it infected. No scanner wired → no-op.
     *
     * **Fail-closed on purpose:** anything the scanner throws (no engine configured,
     * licence expired, ClamAV down, VirusTotal unreachable) propagates and the write
     * is refused. Swallowing it would store an unscanned file while the operator
     * believes scanning is on — the one failure mode a scanner must not have.
     */
    public function assertNoVirus(string $localPath, string $name): void
    {
        if ($this->ctx->virusScanner === null) {
            return;
        }
        $verdict = ($this->ctx->virusScanner)($localPath);
        if (!is_array($verdict) || ($verdict['clean'] ?? false) !== true) {
            $threat = is_array($verdict) ? (string) ($verdict['threat'] ?? '') : '';
            throw new ApiException(
                'This file was rejected by the virus scanner' . ($threat !== '' ? ": {$threat}" : ''),
                422,
                'virus_detected',
                ['name' => $name] + ($threat !== '' ? ['threat' => $threat] : [])
            );
        }
    }

    /** @return array{0:bool,1:bool} [needVirus, needPii] for staging a copy of $scopedPath. */
    public function copyScanNeeds($fs, string $scopedPath): array
    {
        $needVirus = $this->ctx->virusScanner !== null;
        $needPii = false;
        if ($this->ctx->dlpScanner !== null) {
            $ext = strtolower(pathinfo($scopedPath, PATHINFO_EXTENSION));
            if (in_array($ext, $this->ctx->claims->dlpScanExtensions, true)) {
                $size = (int) $fs->fileSize($scopedPath);
                $needPii = $size <= $this->ctx->claims->dlpMaxScanKb * 1024;
            }
        }
        return [$needVirus, $needPii];
    }

    /**
     * Scan a file that is ALREADY stored (copy / cross-disk copy / cross-disk move)
     * before its bytes are written to a new location. Streams the source to a temp
     * file and runs the same fail-closed assertNoVirus()/assertNoPii() pair upload()
     * uses.
     *
     * Returns the path of the SCANNED temp file, which the caller MUST write the
     * destination from (and unlink in a finally) — re-reading the source would let a
     * concurrent writer swap bytes between the scan and the write (TOCTOU). Returns
     * null when nothing needs scanning (no scanner wired, or DLP-only and the file
     * is ineligible); the caller then copies straight from the source as before.
     * On any failure the temp file is already removed.
     *
     * Why scan even when the source is "ours": stored bytes may predate the claim,
     * or sit on a disk/token that never scanned (cross-disk), so the source's
     * provenance proves nothing. Deliberately NOT scanned, because no new object is
     * created: same-disk move()/rename/folder move and trash restore (scopedPath()
     * confines both ends to the token's prefix and ownership is unchanged), and
     * removeWatermark() (puts back the system-written backup of the same file).
     * Don't "fix" one of these without the others.
     * Cost: with a scanner on, a same-disk S3 copy downloads the object instead of
     * a server-side CopyObject. The temp file can outlive a fatal/timeout (shared
     * with writeScopedStream).
     */
    public function stageScannedCopy($fs, string $scopedPath): ?string
    {
        [$needVirus, $needPii] = $this->copyScanNeeds($fs, $scopedPath);
        if (!$needVirus && !$needPii) {
            return null;
        }
        $code = $needVirus ? 'virus_failed' : 'dlp_failed';
        $tmp = TempDir::file('ffcpy');
        if ($tmp === false) {
            throw new ApiException('Could not stage content for scanning', 500, $code);
        }
        try {
            try {
                $in = $fs->readStream($scopedPath);
            } catch (\Throwable $e) {
                $in = null;
            }
            $out = @fopen($tmp, 'wb');
            if (!is_resource($in) || $out === false || stream_copy_to_stream($in, $out) === false) {
                if (is_resource($in)) { fclose($in); }
                if (is_resource($out)) { fclose($out); }
                throw new ApiException('Could not stage content for scanning', 500, $code);
            }
            fclose($in);
            fclose($out);
            $name = basename($scopedPath);
            $this->assertNoVirus($tmp, $name);
            $this->assertNoPii($tmp, $name);
        } catch (\Throwable $e) {
            @unlink($tmp);
            throw $e;
        }
        return $tmp;
    }

    /**
     * Write $dstKey on $dstFs from the source (or, when $scannedTmp is set, from the
     * already-scanned temp file — never re-reading the source) and always unlink the temp.
     */
    public function writeCopyStream($srcFs, string $srcKey, $dstFs, string $dstKey, ?string $scannedTmp, array $config): void
    {
        try {
            $stream = $scannedTmp !== null ? @fopen($scannedTmp, 'rb') : $srcFs->readStream($srcKey);
            if (!is_resource($stream)) {
                throw new ApiException('Could not stage content for scanning', 500, $this->ctx->virusScanner !== null ? 'virus_failed' : 'dlp_failed');
            }
            try {
                $dstFs->writeStream($dstKey, $stream, $config);
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }
        } finally {
            if ($scannedTmp !== null) {
                @unlink($scannedTmp);
            }
        }
    }

    /** Snapshot the current bytes of $scopedKey before an overwrite (no-op if no keeper). */
    public function keepVersion(string $disk, string $scopedKey, $fs): void
    {
        if ($this->ctx->versionKeeper === null) {
            return;
        }
        try {
            ($this->ctx->versionKeeper)($disk, $scopedKey, $fs);
        } catch (\Throwable $e) {
            Log::warn('FluxFiles: version snapshot failed — ' . $e->getMessage());
        }
    }

    /** Size of an existing file at $key, or null when nothing is there. */
    public function existingSize($fs, string $key): ?int
    {
        try {
            return $fs->fileExists($key) ? (int) ($fs->fileSize($key) ?? 0) : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Quota (byte delta) + max_files (only for a NEW file) for a write of
     * $newBytes over a file of $existingBytes (null = doesn't exist yet). The
     * shared bound for the module write helpers and crop/watermark "save as",
     * which create files exactly like upload()/copy() do.
     */
    public function assertWriteFits(string $disk, int $newBytes, ?int $existingBytes): void
    {
        $this->quotaCheck($disk, $newBytes - (int) $existingBytes, $existingBytes === null ? 1 : 0);
    }
}
