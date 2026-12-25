<?php

declare(strict_types=1);

namespace FluxFiles;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- JSON API exceptions: the message travels in the JSON error envelope and is never rendered as HTML
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_mkdir, WordPress.WP.AlternativeFunctions.file_system_operations_touch, WordPress.WP.AlternativeFunctions.file_system_operations_chmod, WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- core is a WordPress-independent library (it also runs standalone): streamed file handles, flock and atomic rename on storage-resident state cannot go through WP_Filesystem/wp_delete_file
// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- operator configuration read from the environment/server (not user input); core is a WordPress-independent library

/**
 * Metadata stored directly in the user's own storage (S3/R2/Local) — no SQLite.
 *
 * - S3/R2: Object Metadata (x-amz-meta-*) + index file _fluxfiles/index.json
 * - Local: Sidecar at _fluxfiles/meta/{key}.json + index file _fluxfiles/index.json
 * - Audit: _fluxfiles/audit.jsonl
 */
class StorageMetadataHandler implements
    MetadataRepositoryInterface,
    Metadata\IndexBatching,
    Metadata\TrashPreflight,
    Metadata\IndexOwnerLookup,
    Metadata\IndexSizeReport,
    Metadata\OwnerInObjectHeaders,
    Metadata\StrictRead,
    Metadata\StrictOwner,
    Metadata\IndexSnapshot,
    PinnedHolds
{
    use PinsHolds;

    private const INDEX_KEY = '_fluxfiles/index.json';
    private const DIRS_KEY  = '_fluxfiles/dirs.json';
    private const TRASH_KEY = '_fluxfiles/trash.json';
    private const HOLDS_KEY = '_fluxfiles/holds.json';
    private const AUDIT_KEY = '_fluxfiles/audit.jsonl';
    private const AUDIT_ARCHIVE_DIR = '_fluxfiles/audit/archive/';
    /** Longest ASCII owner kept in an S3 object header, in bytes. */
    private const OWNER_BYTES = 1024;
    /** Every field an older version could save back as its raw header. */
    private const ECHO_FIELDS = ['title', 'alt_text', 'caption', 'tags', 'uploaded_by'];
    private const MAX_AUDIT_BYTES = 5 * 1024 * 1024; // 5MB rotation threshold
    private const AUDIT_KEEP_LINES = 5000; // Keep last N entries after rotation

    /**
     * Flysystem write config for FluxFiles' own bookkeeping under `_fluxfiles/`
     * (sidecars, index, audit, trash/hold manifests, fixity…). A native-AWS disk
     * marked `visibility=public` defaults every write to a public-read ACL
     * (DiskManager), which would publish the audit log and manifests at a
     * predictable key. The S3 adapter takes an explicit `ACL` option over the
     * filesystem default; the local and SFTP adapters ignore the key, so their
     * file modes are untouched (a `visibility` option would chmod them 0600, and
     * SFTP reports a refused chmod as a failed write). Disks that send no ACL at
     * all (private AWS, R2/MinIO) strip it in DiskManager's middleware.
     */
    public const INTERNAL_WRITE = ['ACL' => 'private'];

    private DiskManager $diskManager;

    /** @var array<string, resource> Active file locks keyed by disk name */
    private array $indexLocks = [];
    /** @var array<string,array{0:array,1:array}> [headers, full data] written with an object, until its save() */
    private array $s3Known = [];
    /** @var array<string,?array> disks reading inside withIndexSnapshot(); null until the index is needed */
    private array $indexSnapshot = [];
    private array $auditLocks = [];

    /**
     * Index lock nesting per disk. While it is held, the index is read once and
     * kept here, and saveIndex() only updates this copy — the file is written
     * once, when the outermost holder releases. Nothing else can write the index
     * meanwhile (we hold its lock), so the copy is authoritative.
     *
     * @var array<string,int>
     */
    private array $indexDepth = [];
    /** @var array<string,array> */
    private array $heldIndex = [];
    /** @var array<string,bool> */
    private array $heldIndexDirty = [];
    /**
     * Same held-copy treatment for dirs.json and trash.json: a bulk operation
     * (extract, restore of a folder, empty-trash, retention) otherwise rewrote
     * them once per file. Same lock, a dirty flag, flushed on the outermost end.
     *
     * @var array<string,array>
     */
    private array $heldDirs = [];
    /** @var array<string,bool> */
    private array $heldDirsDirty = [];
    /** @var array<string,array> */
    private array $heldTrash = [];
    /** Disks whose dirs.json was last read in the legacy list shape (re-written as a map on the next track). */
    private array $dirsLegacyShape = [];
    /** @var array<string,bool> */
    private array $heldTrashDirty = [];

    public function __construct(DiskManager $diskManager)
    {
        $this->diskManager = $diskManager;
    }

    public function get(string $disk, string $key): ?array
    {
        $meta = $this->isS3Compatible($disk) ? $this->getFromS3($disk, $key) : $this->getFromLocal($disk, $key);
        // A sidecar written before PUT /metadata checked types may hold a tags array.
        return $meta === null ? null : MetadataFields::coerce($meta);
    }

    public function getStrict(string $disk, string $key): ?array
    {
        if (!$this->readsHeadersStrictly($disk, $key)) {
            return $this->get($disk, $key);
        }
        $head = $this->headS3Strict($disk, $key);
        return $head === null ? null : MetadataFields::coerce($this->metaFromS3Headers(
            $head['Metadata'] ?? [],
            fn (): array => $this->indexEntry($disk, $key)
        ));
    }

    public function getOwnerStrict(string $disk, string $key): ?string
    {
        if (!$this->readsHeadersStrictly($disk, $key)) {
            return $this->getStrict($disk, $key)['uploaded_by'] ?? null;
        }
        $head = $this->headS3Strict($disk, $key);
        return $head === null ? null : self::ownerFromHeaders($head['Metadata'] ?? []);
    }

    public function withIndexSnapshot(string $disk, callable $reads)
    {
        if (array_key_exists($disk, $this->indexSnapshot)) {
            return $reads();
        }
        $this->indexSnapshot[$disk] = null;
        try {
            return $reads();
        } finally {
            unset($this->indexSnapshot[$disk]);
        }
    }

    private function readsHeadersStrictly(string $disk, string $key): bool
    {
        // "" is the disk or tenant root: not an object, and HeadObject rejects it.
        return $key !== '' && $this->isS3Compatible($disk) && $this->s3ClientOrNull($disk) !== null;
    }

    /** headS3ForSave(), also reading a 403 for a key a listing shows is absent as absent. */
    private function headS3Strict(string $disk, string $key): ?\Aws\Result
    {
        try {
            return $this->headS3ForSave($disk, $key);
        } catch (\Aws\Exception\AwsException $e) {
            if ($e->getStatusCode() !== 403 || !$this->isAbsentByListing($disk, $key)) {
                throw $e;
            }
            return null;
        }
    }

    /**
     * Under a policy whose `s3:ListBucket` is conditioned on a prefix, HeadObject
     * answers 403 instead of 404 for a key that does not exist (a folder path, a
     * new "save as" target), while listing that prefix is allowed. True only when
     * a listing shows there is no such object; a listing that fails proves nothing.
     */
    private function isAbsentByListing(string $disk, string $key): bool
    {
        try {
            $result = $this->diskManager->s3Client($disk)->listObjectsV2([
                'Bucket' => $this->diskManager->config($disk)['bucket'] ?? '',
                'Prefix' => $key,
                'MaxKeys' => 1,
            ]);
        } catch (\Aws\Exception\AwsException $e) {
            return false;
        }
        $first = $result['Contents'][0]['Key'] ?? null;
        if ($first === null) {
            return empty($result['IsTruncated']); // an empty page with more to come proves nothing
        }
        // The key itself sorts before everything else that starts with it. A first key
        // that does not start with it was altered by the XML (a CR comes back as LF).
        return (string) $first !== $key && str_starts_with((string) $first, $key);
    }

    public function save(string $disk, string $key, array $data): void
    {
        $data = MetadataFields::coerce($data);
        // Locked so a read-merge-write against the same key from two concurrent
        // requests can't interleave and lose one side's fields (acquireIndexLock is
        // re-entrant-safe, so the nested updateIndex() call below sharing the lock
        // is fine — see its own docblock).
        $this->acquireIndexLock($disk);
        try {
            // Merge with existing so partial updates (e.g. {uploaded_by} right after upload,
            // or {title, alt_text} from the metadata edit form) don't wipe unrelated fields.
            if ($this->isS3Compatible($disk)) {
                // Headers just written WITH the object (s3WriteMetadata) are known —
                // no HEAD needed. Otherwise one HEAD serves both the merge and the
                // content-header carry-over that a REPLACE self-copy needs.
                $written = $this->s3Known[$disk . "\0" . $key] ?? null;
                $known = $written[0] ?? null;
                unset($this->s3Known[$disk . "\0" . $key]);
                $head = null;
                try {
                    $head = $known === null ? $this->headS3ForSave($disk, $key) : null;
                } catch (\Aws\Exception\AwsException $e) {
                    // A text field has to reach the headers, so the save fails. Without
                    // one (a multipart upload's completion, size/mime bookkeeping) the
                    // headers were born with the object: the index is all that is left.
                    foreach (MetadataFields::TEXT as $field) {
                        if (isset($data[$field])) {
                            throw $e;
                        }
                    }
                    Log::warn("FluxFiles: HeadObject failed for '{$key}', only the index was updated — " . $e->getMessage());
                    $this->updateIndex($disk, $key, array_filter($data, static fn ($v) => $v !== null));
                    return;
                }
                $headers = $known ?? ($head !== null ? $head['Metadata'] ?? [] : null);
                // A cut header is completed by the text just written with the object,
                // then the index; then the data, where a trash restore has removed
                // the entry.
                $existing = $headers === null ? [] : $this->metaFromS3Headers(
                    $headers,
                    fn (): array => array_filter($written[1] ?? [], 'is_string')
                        + $this->indexEntry($disk, $key) + array_filter($data, 'is_string')
                );
                // What a header says on its own: a caller that could not read the
                // index, or an older core, hands a cut value back as if it were all.
                $headerOnly = $headers === null ? [] : S3MetadataCodec::decode($headers, static fn (): array => []);
                foreach (self::ECHO_FIELDS as $field) {
                    $value = $data[$field] ?? null;
                    $full = $existing[$field] ?? null;
                    if (S3MetadataCodec::isEchoOf($value, $full)
                        || ($full !== null && $value !== null && $value === ($headerOnly[$field] ?? null))) {
                        $data[$field] = $full;
                    }
                }
                $merged = self::mergeFields($existing, $data);
                // The headers ARE the metadata, and changing them costs a server-side
                // copy of the whole object — only pay it when one actually changed.
                // Compare the text too: an edit past the cut encodes to the same
                // headers, while an object written before still holds the old value whole.
                if ($known === null && $head === null || self::textDiffers($existing, $merged)
                    || $this->s3Headers($existing) !== $this->s3Headers($merged)
                    || S3MetadataCodec::mustRewrite($headers ?? [], $existing)) {
                    $this->saveToS3($disk, $key, $merged, $head);
                }
                $indexData = $merged;
            } else {
                $existing = $this->get($disk, $key) ?? [];
                $merged = self::mergeFields($existing, $data);
                $this->saveToLocal($disk, $key, $merged);
                $indexData = $merged;
            }
            $this->updateIndex($disk, $key, $indexData);
        } finally {
            $this->releaseIndexLock($disk);
        }
    }

    private static function textDiffers(array $a, array $b): bool
    {
        foreach (self::ECHO_FIELDS as $field) {
            if ((string) ($a[$field] ?? '') !== (string) ($b[$field] ?? '')) {
                return true;
            }
        }
        return false;
    }

    /**
     * $data over $existing, where null means "not provided: keep what is stored"
     * (what DbMetadataHandler's `??` does) and '' clears. A plain array_merge let a
     * partial PUT /metadata blank every text field it did not send.
     */
    private static function mergeFields(array $existing, array $data): array
    {
        return array_merge($existing, array_filter($data, static fn ($v) => $v !== null));
    }

    /**
     * Add or update only the searchable FluxFiles index without changing the
     * source object or creating local sidecar metadata.
     */
    public function indexFile(string $disk, string $key, array $data, bool $overwrite = false): bool
    {
        $data = MetadataFields::coerce($data);
        $this->acquireIndexLock($disk);
        try {
            $index = $this->loadIndex($disk);
            if (!$overwrite && isset($index[$key])) {
                return false;
            }

            $existing = $index[$key] ?? [];
            $index[$key] = array_merge($existing, [
                'title' => $data['title'] ?? $existing['title'] ?? null,
                'alt_text' => $data['alt_text'] ?? $existing['alt_text'] ?? null,
                'caption' => $data['caption'] ?? $existing['caption'] ?? null,
                'tags' => $data['tags'] ?? $existing['tags'] ?? null,
                'uploaded_by' => $data['uploaded_by'] ?? $existing['uploaded_by'] ?? null,
                'mime' => $data['mime'] ?? $existing['mime'] ?? null,
                'width' => $data['width'] ?? $existing['width'] ?? null,
                'height' => $data['height'] ?? $existing['height'] ?? null,
                // size + modified let search results sort by size/date, not just name.
                'size' => $data['size'] ?? $existing['size'] ?? null,
                'modified' => $data['modified'] ?? $existing['modified'] ?? null,
                // created is the immutable first-seen time (existing wins on re-save).
                'created' => $existing['created'] ?? $data['created'] ?? null,
            ]);

            if (isset($data['file_hash'])) {
                $index[$key]['file_hash'] = $data['file_hash'];
            }

            $this->saveIndex($disk, $index);
            return true;
        } finally {
            $this->releaseIndexLock($disk);
        }
    }

    /**
     * Carry the complete index entry of $srcKey to $dstKey (hash, mime, size,
     * dimensions, created/modified, and the exact null-vs-"" of the text
     * fields). A rename/move/copy keeps the bytes, so every one of those still
     * holds; save() alone only carries the sidecar fields and used to leave the
     * destination with blanks. No-op when the source has no index entry.
     *
     * A COPY keeps the destination's `uploaded_by` (whatever the save() that just
     * ran decided); a MOVE ($objectMoved) carries the source's, so a leftover
     * destination entry (an object deleted out-of-band, a lost update) can never
     * decide who owns the moved file. $fresh (a copy, not a move/rename) stamps
     * created/modified with now so the copy doesn't sort as old.
     */
    public function copyIndexEntry(string $srcDisk, string $srcKey, string $dstDisk, string $dstKey, bool $objectMoved = false, bool $fresh = false): void
    {
        $entry = $this->loadIndex($srcDisk)[$srcKey] ?? null;
        if (!is_array($entry)) {
            return;
        }
        if ($fresh) {
            $now = time();
            $entry['created'] = $now;
            $entry['modified'] = $now;
        }
        $this->acquireIndexLock($dstDisk);
        try {
            $index = $this->loadIndex($dstDisk);
            $dst = $index[$dstKey] ?? null;
            if (!$objectMoved && is_array($dst) && array_key_exists('uploaded_by', $dst)) {
                $entry['uploaded_by'] = $dst['uploaded_by'];
            }
            // Text an older version saved as the raw header must not overwrite
            // what the save() of this copy has just decoded.
            foreach (self::ECHO_FIELDS as $field) {
                if (is_array($dst) && S3MetadataCodec::isEchoOf($entry[$field] ?? null, $dst[$field] ?? null)) {
                    $entry[$field] = $dst[$field];
                }
            }
            $index[$dstKey] = $entry;
            $this->saveIndex($dstDisk, $index);
        } finally {
            $this->releaseIndexLock($dstDisk);
        }
    }

    public function delete(string $disk, string $key): void
    {
        if ($this->isS3Compatible($disk)) {
            // Object metadata disappears with the object; just drop the index entry.
        } else {
            $fs = $this->diskManager->disk($disk);
            foreach ([$this->sidecarPath($key), $this->legacySidecarPath($key)] as $p) {
                try {
                    if ($fs->fileExists($p)) {
                        $fs->delete($p);
                    }
                } catch (\Throwable $e) {
                    // best-effort
                }
            }
        }
        $this->removeFromIndex($disk, $key);
    }

    public function deleteChildren(string $disk, string $prefix): int
    {
        // One index write for the whole folder, not one per child.
        return $this->withIndexBatch($disk, function () use ($disk, $prefix): int {
            $index = $this->loadIndex($disk);
            $count = 0;
            foreach (array_keys($index) as $k) {
                // loadIndex() can hand back an int key for a decimal-integer-looking
                // file name (PHP array-key coercion, see loadIndex()'s docblock).
                $k = (string) $k;
                if ($k === $prefix || strpos($k, $prefix . '/') === 0) {
                    $this->delete($disk, $k);
                    $count++;
                }
            }
            return $count;
        });
    }

    public function renameChildren(string $disk, string $oldPrefix, string $newPrefix): int
    {
        $this->acquireIndexLock($disk);
        try {
            $index = $this->loadIndex($disk);
            $count = 0;
            $updated = [];
            foreach ($index as $k => $meta) {
                // loadIndex() can hand back an int key for a decimal-integer-looking
                // file name (PHP array-key coercion, see loadIndex()'s docblock).
                $k = (string) $k;
                if ($k === $oldPrefix || strpos($k, $oldPrefix . '/') === 0) {
                    $newKey = $newPrefix . substr($k, strlen($oldPrefix));
                    $updated[$newKey] = $meta;
                    unset($index[$k]);
                    // Move the sidecar (new location, and legacy if present) for local disks.
                    if (!$this->isS3Compatible($disk)) {
                        $fs = $this->diskManager->disk($disk);
                        $moves = [
                            [$this->sidecarPath($k), $this->sidecarPath($newKey)],
                            [$this->legacySidecarPath($k), $this->sidecarPath($newKey)],
                        ];
                        foreach ($moves as [$from, $to]) {
                            try {
                                if ($fs->fileExists($from) && !$fs->fileExists($to)) {
                                    $dir = dirname($to);
                                    if ($dir !== '.' && !$fs->directoryExists($dir)) {
                                        $fs->createDirectory($dir);
                                    }
                                    $fs->move($from, $to);
                                }
                            } catch (\Throwable $e) {
                                // Silent
                            }
                        }
                    }
                    $count++;
                }
            }
            if ($count > 0) {
                $index = array_merge($index, $updated);
                $this->saveIndex($disk, $index);
            }
            return $count;
        } finally {
            $this->releaseIndexLock($disk);
        }
    }

    public function getBulk(string $disk, array $keys): array
    {
        $result = [];
        $missing = [];
        $index = $this->loadIndex($disk);
        $s3 = $this->isS3Compatible($disk);
        $suspects = [];
        foreach ($keys as $key) {
            $meta = $index[$key] ?? null;
            if (is_array($meta)) {
                unset($meta['file_hash']);
                $meta = MetadataFields::coerce($meta);
                if ($s3 && self::hasEncodedText($meta)) {
                    $suspects[$key] = $meta;
                }
            } elseif ($meta === null) {
                $missing[] = $key;
            }
            $result[$key] = $meta;
        }
        $result = array_replace($result, $this->repairFromHeaders($disk, $suspects));
        // Fallback for files not in the index (an existing bucket, uploads from outside).
        if ($missing !== [] && $this->isS3Compatible($disk)) {
            return array_replace($result, $this->getManyFromS3($disk, $missing));
        }
        foreach ($missing as $key) {
            $result[$key] = $this->get($disk, $key);
        }
        return $result;
    }

    /** Null when the disk is declared `s3` but served by an injected filesystem (no SDK client). */
    private function s3ClientOrNull(string $disk): ?\Aws\S3\S3Client
    {
        try {
            return $this->diskManager->s3Client($disk);
        } catch (ApiException $e) {
            return null;
        }
    }

    /** Parallel HeadObject requests for one page of files. */
    private const S3_HEAD_CONCURRENCY = 16;

    /**
     * getFromS3() for many keys: a HEAD each, but not one after the other (a page of
     * unindexed files on R2 took about 0.23 s per file). null where one fails.
     *
     * @param string[] $keys
     * @param array<array-key,array> $entries index entries, completing cut headers
     * @return array<array-key,?array>
     */
    private function getManyFromS3(string $disk, array $keys, array $entries = []): array
    {
        $out = array_fill_keys($keys, null);
        $client = $this->s3ClientOrNull($disk);
        if ($client === null) {
            return $out;
        }
        $bucket = $this->diskManager->config($disk)['bucket'] ?? '';
        $commands = array_map(
            static fn ($key) => $client->getCommand('HeadObject', ['Bucket' => $bucket, 'Key' => (string) $key]),
            $keys
        );
        (new \Aws\CommandPool($client, $commands, [
            'concurrency' => self::S3_HEAD_CONCURRENCY,
            'fulfilled'   => function ($head, $i) use (&$out, $keys, $entries): void {
                $out[$keys[$i]] = $this->metaFromS3Headers(
                    $head['Metadata'] ?? [],
                    static fn (): array => $entries[$keys[$i]] ?? []
                );
            },
        ]))->promise()->wait();
        return $out;
    }

    private static function hasEncodedText(array $entry): bool
    {
        foreach (self::ECHO_FIELDS as $field) {
            if (is_string($entry[$field] ?? null) && S3MetadataCodec::candidates($entry[$field]) !== []) {
                return true;
            }
        }
        return false;
    }

    /**
     * Index entries holding an encoded form an older version saved as text, set
     * right from the object's headers. A field is only replaced when it decodes
     * to what the headers hold; a failed HEAD leaves the entry as it is. Nothing
     * is written: the next save() of the object stores the decoded text.
     *
     * @param array<array-key,array> $entries key => entry
     * @return array<array-key,array>
     */
    private function repairFromHeaders(string $disk, array $entries): array
    {
        if ($entries === []) {
            return $entries;
        }
        $keys = array_map('strval', array_keys($entries));
        foreach ($this->getManyFromS3($disk, $keys, $entries) as $key => $meta) {
            foreach (self::ECHO_FIELDS as $field) {
                if ($meta !== null && S3MetadataCodec::isEchoOf($entries[$key][$field] ?? null, $meta[$field] ?? null)) {
                    $entries[$key][$field] = $meta[$field];
                }
            }
        }
        return $entries;
    }

    /**
     * Contents of one bookkeeping file, or null when it does not exist. On a bucket this
     * is a single GET (no existence check first), and ONLY a 404 means "absent": any
     * other failure throws, as the existence check did, so a network error is never taken
     * for an empty manifest that a later save would write back over the real one.
     */
    private function readManifest(string $disk, string $key): ?string
    {
        $client = $this->isS3Compatible($disk) ? $this->s3ClientOrNull($disk) : null;
        if ($client !== null) {
            try {
                $res = $client->getObject([
                    'Bucket' => $this->diskManager->config($disk)['bucket'] ?? '',
                    'Key'    => $key,
                ]);
                return (string) $res['Body'];
            } catch (\Aws\Exception\AwsException $e) {
                if ($e->getStatusCode() === 404) {
                    return null;
                }
                throw $e;
            }
        }
        $fs = $this->diskManager->disk($disk);
        if (!$fs->fileExists($key)) {
            return null;
        }
        try {
            return $fs->read($key);
        } catch (\Throwable $e) {
            return ''; // exists but unreadable: not valid JSON, so each caller applies its own rule
        }
    }

    /** @var array<string,bool> "disk|key" => the last read found a non-empty manifest nothing could decode */
    private array $corruptManifest = [];
    /** @var array<string,bool> "disk|key" => the last read recovered from the .bak copy */
    private array $healedFromBak = [];
    /** True while reconcileTrash() reads the manifest it is about to rebuild. */
    private bool $repairingTrash = false;

    /**
     * Decoded JSON-object manifest (index, trash, dirs). A manifest that exists and
     * is non-empty but does not decode (torn write, ENOSPC, operator edit) is NOT an
     * empty one: it falls back to the `.bak` copy kept by writeManifest(), and when
     * that is unusable too it reads as empty but is remembered as corrupt so the next
     * write refuses instead of replacing the real data with a fresh near-empty map.
     *
     * @return array<mixed>
     */
    private function readJsonManifest(string $disk, string $key): array
    {
        $flag = $disk . '|' . $key;
        $this->corruptManifest[$flag] = false;
        $this->healedFromBak[$flag] = false;
        $json = $this->readManifest($disk, $key);
        if ($json === null) {
            return [];
        }
        if (trim($json) !== '') {
            $data = json_decode($json, true);
            if (is_array($data)) {
                return $data;
            }
        }
        // Empty, unreadable or undecodable: look for the last good copy.
        $bakData = null;
        if (!$this->isS3Compatible($disk)) {
            try {
                $bak = $this->readManifest($disk, $key . '.bak');
                $bakData = ($bak !== null && trim($bak) !== '') ? json_decode($bak, true) : null;
            } catch (\Throwable $e) {
                $bakData = null;
            }
        }
        if (is_array($bakData)) {
            \FluxFiles\Log::warn("FluxFiles: {$key} on disk '{$disk}' is unreadable — using the last good copy ({$key}.bak)");
            $this->healedFromBak[$flag] = true;
            return $bakData;
        }
        if (trim($json) !== '') {
            $note = $this->repairingTrash && $key === self::TRASH_KEY ? '' : ' — refusing to overwrite it';
            \FluxFiles\Log::warn("FluxFiles: {$key} on disk '{$disk}' is corrupt and has no usable backup{$note}");
            $this->corruptManifest[$flag] = true;
        }
        return [];
    }

    private static function metadataCorrupt(string $key): ApiException
    {
        return new ApiException(
            "The metadata file {$key} is corrupt; refusing to overwrite it until it is repaired (see `fluxfiles trash:reconcile`)",
            409,
            'metadata_corrupt'
        );
    }

    /**
     * Write a manifest without ever leaving a half-written file in place: local and
     * SFTP disks write a temp file then move it over the target (rename is atomic on
     * a local filesystem; a bucket PUT is atomic already). The previous good content
     * is kept as `<key>.bak`. Refuses (metadata_corrupt) when the file on disk is
     * corrupt and was not recovered from the backup, so a mutation based on a failed
     * read can never replace the real data.
     */
    private function writeManifest(string $disk, string $key, string $json): void
    {
        $fs = $this->diskManager->disk($disk);
        $flag = $disk . '|' . $key;
        $dir = dirname($key);
        if ($dir !== '.' && !$fs->directoryExists($dir)) {
            $fs->createDirectory($dir);
        }
        if ($this->isS3Compatible($disk)) {
            if (!empty($this->corruptManifest[$flag])) {
                throw self::metadataCorrupt($key);
            }
            $fs->write($key, $json, self::INTERNAL_WRITE);
            return;
        }

        $current = null;
        if ($fs->fileExists($key)) {
            try {
                $current = $fs->read($key);
            } catch (\Throwable $e) {
                throw self::metadataCorrupt($key);
            }
        }
        $currentValid = $current !== null && trim($current) !== '' && is_array(json_decode($current, true));
        if ($current !== null && trim($current) !== '' && !$currentValid && empty($this->healedFromBak[$flag])) {
            throw self::metadataCorrupt($key);
        }
        if ($currentValid) {
            try {
                $fs->write($key . '.bak', $current, self::INTERNAL_WRITE);
            } catch (\Throwable $e) {
                \FluxFiles\Log::warn("FluxFiles: could not refresh {$key}.bak on disk '{$disk}' — " . $e->getMessage());
            }
        }

        $tmp = $key . '.tmp-' . bin2hex(random_bytes(4));
        $fs->write($tmp, $json, self::INTERNAL_WRITE);
        try {
            try {
                $fs->move($tmp, $key);
            } catch (\Throwable $e) {
                // SFTP servers refuse a rename onto an existing file: drop it, then rename.
                $fs->delete($key);
                $fs->move($tmp, $key);
            }
        } catch (\Throwable $e) {
            try { $fs->delete($tmp); } catch (\Throwable $e2) { /* leave the temp file */ }
            throw $e;
        }
        $this->corruptManifest[$flag] = false;
        $this->healedFromBak[$flag] = false;
    }

    /**
     * Fail early (before anything is moved) when a manifest the caller is about to
     * rewrite is corrupt.
     */
    public function assertTrashWritable(string $disk): void
    {
        $this->allTrash($disk);
        if (!empty($this->corruptManifest[$disk . '|' . self::TRASH_KEY])) {
            throw self::metadataCorrupt(self::TRASH_KEY);
        }
    }

    /**
     * Owner recorded in the search index for each key (null: not indexed or no
     * owner) — ONE index read, no sidecar/S3 HEAD fallback. The index can disagree
     * with the sidecar/object header (a lost update, an operator edit), and the
     * sidecar/header is what assertOwner() trusts, so callers may use this only to
     * DENY early, never to allow.
     *
     * @param string[] $keys
     * @return array<string,?string>
     */
    public function indexOwners(string $disk, array $keys): array
    {
        $index = $this->loadIndex($disk);
        $s3 = $this->isS3Compatible($disk);
        $out = [];
        foreach ($keys as $key) {
            $o = is_array($index[$key] ?? null) ? ($index[$key]['uploaded_by'] ?? null) : null;
            // An encoded word an older version saved as the owner denies nobody
            // here: the object's header decides.
            if ($s3 && is_string($o) && S3MetadataCodec::candidates($o) !== []) {
                $o = null;
            }
            $out[$key] = is_string($o) && $o !== '' ? $o : null;
        }
        return $out;
    }

    public function search(string $disk, string $query, int $limit = 50, string $pathPrefix = '', bool $includeHidden = false): array
    {
        $index = $this->loadIndex($disk);
        $prefix = trim($pathPrefix, '/');
        $q = mb_strtolower($query);
        $qAscii = preg_match('/[\x80-\xFF]/', $q) !== 1;
        $results = [];
        $suspects = [];
        $diskConfig = $this->diskManager->config($disk);
        $s3 = $this->isS3Compatible($disk);

        foreach ($index as $fileKey => $meta) {
            // loadIndex() can hand back an int key for a decimal-integer-looking
            // file name (PHP array-key coercion, see loadIndex()'s docblock).
            $fileKey = (string) $fileKey;
            // Never surface metadata sidecars or image variants as search hits.
            if ($this->isReservedPath($fileKey)) {
                continue;
            }
            // Adapter-written guard files (disk config `hidden_files`) are never hits.
            if (ReservedPaths::isGuardKey($diskConfig, $fileKey)) {
                continue;
            }
            // Dotfiles (.env, .gitignore, …) are hidden from search unless opted in.
            if (\FluxFiles\HiddenNames::matches($fileKey, $prefix)) {
                continue;
            }
            if (!$includeHidden && $this->isHiddenPath($fileKey)) {
                continue;
            }
            if ($prefix !== '' && $fileKey !== $prefix && strpos($fileKey, $prefix . '/') !== 0) {
                continue;
            }
            if (!is_array($meta)) {
                continue;
            }
            // The text fields as text: an index written before PUT /metadata checked
            // types can hold e.g. a tags array, which must not warn (or 500) here.
            $meta = MetadataFields::coerce($meta);
            $searchable = implode(' ', array_filter([
                $fileKey,
                $meta['title'] ?? '',
                $meta['alt_text'] ?? '',
                $meta['caption'] ?? '',
                $meta['tags'] ?? '',
            ]));
            // An entry polluted by an older version is found by its real text too.
            $encoded = $s3 && self::hasEncodedText($meta);
            if ($encoded) {
                foreach (MetadataFields::TEXT as $field) {
                    $searchable .= ' ' . implode(' ', S3MetadataCodec::candidates((string) ($meta[$field] ?? '')));
                }
            }
            // ASCII query: a plain stripos() hit is always a real hit; only a miss on
            // a haystack with non-ASCII bytes needs the full mb_strtolower() (it
            // folds e.g. the Kelvin sign to "k"), so ASCII-only rows skip it.
            $hit = $qAscii && stripos($searchable, $q) !== false;
            if (!$hit && (!$qAscii || preg_match('/[\x80-\xFF]/', $searchable) === 1)) {
                $hit = strpos(mb_strtolower($searchable), $q) !== false;
            }
            if ($hit) {
                $row = array_merge(['file_key' => $fileKey], $meta);
                unset($row['file_hash']);
                if ($encoded) {
                    $suspects[$fileKey] = $meta;
                }
                $results[] = $row;
                if (count($results) >= $limit) {
                    break;
                }
            }
        }
        // At most $limit HEADs: only the rows being returned are checked.
        $repaired = $this->repairFromHeaders($disk, $suspects);
        foreach ($results as &$row) {
            foreach (self::ECHO_FIELDS as $field) {
                if (isset($repaired[$row['file_key']][$field])) {
                    $row[$field] = $repaired[$row['file_key']][$field];
                }
            }
            $row['title_hl'] = $this->highlight($row['title'] ?? '', $query);
            $row['alt_hl'] = $this->highlight($row['alt_text'] ?? '', $query);
            $row['caption_hl'] = $this->highlight($row['caption'] ?? '', $query);
            $row['tags_hl'] = $this->highlight($row['tags'] ?? '', $query);
        }
        unset($row);
        return $results;
    }

    // ---------------------------------------------------------------------
    // Directory index (folder search)
    // ---------------------------------------------------------------------

    /**
     * True when any path segment is a reserved namespace (metadata sidecars in
     * _fluxfiles/ or image variants in _variants/). These must never enter the
     * folder index or surface in folder search at any depth.
     *
     * Delegates to ReservedPaths::isReservedKey() — the one case-insensitive
     * implementation of the rule (see its docblock for why the fold matters).
     */
    private function isReservedPath(string $key): bool
    {
        return ReservedPaths::isReservedKey($key);
    }

    /**
     * True when any path segment is a dotfile (starts with '.', e.g. .env,
     * .gitignore, or a file inside a .git/ folder). Such paths are hidden from
     * search/folder-search unless the caller opts in (see the $includeHidden args).
     */
    private function isHiddenPath(string $key): bool
    {
        foreach (explode('/', trim($key, '/')) as $seg) {
            if ($seg !== '' && $seg[0] === '.') {
                return true;
            }
        }
        return false;
    }

    public function trackDir(string $disk, string $dirKey): void
    {
        $dirKey = trim($dirKey, '/');
        if ($dirKey === '' || $dirKey === '.' || $this->isReservedPath($dirKey)) {
            return;
        }

        $this->acquireIndexLock($disk);
        try {
            $dirs = $this->loadDirsIndex($disk);
            if (!array_key_exists($dirKey, $dirs)) {
                $dirs[$dirKey] = time(); // record the folder's created time once
                $this->saveDirsIndex($disk, $dirs);
            } elseif (!empty($this->dirsLegacyShape[$disk])) {
                $this->saveDirsIndex($disk, $dirs); // one-time migration of a legacy list-shaped file
            }
        } finally {
            $this->releaseIndexLock($disk);
        }
    }

    public function trackParents(string $disk, string $key): void
    {
        $key = trim($key, '/');
        if ($key === '' || $key === '.' || $this->isReservedPath($key)) {
            return;
        }

        $dir = dirname($key);
        if ($dir === '.' || $dir === '') {
            return;
        }
        $dir = trim($dir, '/');
        if ($dir === '') {
            return;
        }

        $parts = explode('/', $dir);
        $acc = [];

        $this->acquireIndexLock($disk);
        try {
            $dirs = $this->loadDirsIndex($disk);
            $changed = false;
            foreach ($parts as $p) {
                if ($p === '' || $p === '.' || $p === '..') continue;
                $acc[] = $p;
                $d = implode('/', $acc);
                if ($this->isReservedPath($d)) continue;
                if (!array_key_exists($d, $dirs)) {
                    $dirs[$d] = time();
                    $changed = true;
                }
            }
            if ($changed || !empty($this->dirsLegacyShape[$disk])) {
                $this->saveDirsIndex($disk, $dirs);
            }
        } finally {
            $this->releaseIndexLock($disk);
        }
    }

    /**
     * Folder created timestamps (our own metadata, so it works on S3/R2 prefixes
     * too where storage has no folder mtime). Returns dirKey => ?int.
     *
     * @return array<string,?int>
     */
    public function dirsCreated(string $disk): array
    {
        return $this->loadDirsIndex($disk);
    }

    public function renameDirPrefix(string $disk, string $oldPrefix, string $newPrefix): int
    {
        $oldPrefix = trim($oldPrefix, '/');
        $newPrefix = trim($newPrefix, '/');
        if ($oldPrefix === '' || $oldPrefix === '_fluxfiles') return 0;

        $this->acquireIndexLock($disk);
        try {
            $dirs = $this->loadDirsIndex($disk);
            $count = 0;
            $updated = [];
            foreach ($dirs as $k => $_true) {
                $k = (string) $k; // an all-digit folder name is an int array key
                if ($k === $oldPrefix || str_starts_with($k, $oldPrefix . '/')) {
                    $newKey = $newPrefix . substr($k, strlen($oldPrefix));
                    $updated[$newKey] = $_true; // preserve the folder's created time
                    unset($dirs[$k]);
                    $count++;
                }
            }
            if ($count > 0) {
                $dirs = $dirs + $updated;
                $this->saveDirsIndex($disk, $dirs);
            }
            return $count;
        } finally {
            $this->releaseIndexLock($disk);
        }
    }

    public function deleteDirPrefix(string $disk, string $prefix): int
    {
        $prefix = trim($prefix, '/');
        if ($prefix === '' || $prefix === '_fluxfiles') return 0;

        $this->acquireIndexLock($disk);
        try {
            $dirs = $this->loadDirsIndex($disk);
            $count = 0;
            foreach (array_keys($dirs) as $k) {
                $k = (string) $k; // an all-digit folder name is an int array key
                if ($k === $prefix || str_starts_with($k, $prefix . '/')) {
                    unset($dirs[$k]);
                    $count++;
                }
            }
            if ($count > 0) {
                $this->saveDirsIndex($disk, $dirs);
            }
            return $count;
        } finally {
            $this->releaseIndexLock($disk);
        }
    }

    /**
     * Search folders across disk using directory index.
     * Returns rows: { dir_key, name }
     */
    public function searchFolders(string $disk, string $query, int $limit = 50, string $pathPrefix = '', bool $includeHidden = false): array
    {
        $dirs = $this->loadDirsIndex($disk);
        $prefix = trim($pathPrefix, '/');
        $q = mb_strtolower($query);
        $results = [];

        foreach ($dirs as $dirKey => $created) {
            $dirKey = (string) $dirKey; // an all-digit folder name is an int array key
            // Defend against indexes polluted before reserved dirs were filtered.
            if ($this->isReservedPath($dirKey)) {
                continue;
            }
            // Hidden folders (.git/, …) are excluded from folder search unless opted in.
            if (\FluxFiles\HiddenNames::matches($dirKey, $prefix)) {
                continue;
            }
            if (!$includeHidden && $this->isHiddenPath($dirKey)) {
                continue;
            }
            if ($prefix !== '' && $dirKey !== $prefix && strpos($dirKey, $prefix . '/') !== 0) {
                continue;
            }
            $name = basename($dirKey);
            $searchable = $dirKey . ' ' . $name;
            if (strpos(mb_strtolower($searchable), $q) !== false) {
                $results[] = [
                    'dir_key' => $dirKey,
                    'name'    => $name,
                    'created' => $created !== null ? (int) $created : null,
                ];
                if (count($results) >= $limit) break;
            }
        }

        return $results;
    }

    private function highlight(string $text, string $query): ?string
    {
        if ($text === '' || $query === '') {
            return null;
        }
        // Escape HTML first to prevent XSS, then apply highlight marks
        $escaped = htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $q = preg_quote(htmlspecialchars($query, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), '/');
        return preg_replace('/(' . $q . ')/iu', '<mark>$1</mark>', $escaped) ?: null;
    }

    public function countChildren(string $disk, string $prefix): int
    {
        $fs = $this->diskManager->disk($disk);
        $count = 0;
        foreach ($fs->listContents($prefix, true) as $item) {
            if ($item->isFile() && !str_ends_with($item->path(), '.meta.json')) {
                $count++;
            }
        }
        return $count;
    }

    public function saveHash(string $disk, string $key, string $hash): void
    {
        $this->acquireIndexLock($disk);
        try {
            $index = $this->loadIndex($disk);
            $existing = $index[$key] ?? [];
            $existing['file_hash'] = $hash;
            $index[$key] = $existing;
            $this->saveIndex($disk, $index);
        } finally {
            $this->releaseIndexLock($disk);
        }
    }

    public function findByHash(string $disk, string $hash, string $pathPrefix = '', ?string $ownerUserId = null): ?array
    {
        $index = $this->loadIndex($disk);
        $prefix = trim($pathPrefix, '/');
        foreach ($index as $fileKey => $meta) {
            // loadIndex() can hand back an int key for a decimal-integer-looking
            // file name (PHP array-key coercion, see loadIndex()'s docblock).
            $fileKey = (string) $fileKey;
            if (($meta['file_hash'] ?? '') !== $hash) {
                continue;
            }
            // Never surface internal paths as duplicates — they're hidden from
            // listing, so the user would see a "file already exists" message
            // pointing at a file they can't see.
            if ($this->isReservedPath($fileKey)) {
                continue;
            }
            // Never leak a file outside the caller's path scope — otherwise the
            // duplicate response reveals existence and metadata of files the
            // user cannot list or access.
            if ($prefix !== '' && $fileKey !== $prefix && strpos($fileKey, $prefix . '/') !== 0) {
                continue;
            }
            // When owner_only is in effect, only the original uploader can be
            // shown the duplicate; everyone else uploads a fresh copy.
            if ($ownerUserId !== null) {
                $owner = $meta['uploaded_by'] ?? null;
                if ($owner !== null && $owner !== $ownerUserId
                    && !($this->isS3Compatible($disk) && S3MetadataCodec::isEchoOf($owner, $ownerUserId))) {
                    continue;
                }
            }
            $row = ['file_key' => $fileKey];
            foreach (['title', 'alt_text', 'caption', 'tags'] as $k) {
                if (isset($meta[$k])) {
                    $row[$k] = $meta[$k];
                }
            }
            return $row;
        }
        return null;
    }

    /**
     * No-op: metadata is already stored in S3 object metadata.
     */
    public function syncToS3Tags(string $disk, string $key, array $data, DiskManager $diskManager): void
    {
        // Already handled in save()
    }

    public function readAudit(string $disk, ?string $userId = null): array
    {
        return $this->readAuditWindow($disk, null, null, $userId);
    }

    /**
     * Mirrors DbMetadataHandler::readAuditWindow() (same contract, so a caller
     * can use either backend). The live log is already capped by rotation, so
     * here $since/$limit are plain filters.
     *
     * @param ?int $since Only entries with created_at >= $since.
     * @param ?int $limit Only the NEWEST $limit matching entries (still oldest-first).
     */
    public function readAuditWindow(string $disk, ?int $since = null, ?int $limit = null, ?string $userId = null): array
    {
        $fs = $this->diskManager->disk($disk);
        if (!$fs->fileExists(self::AUDIT_KEY)) {
            return [];
        }
        try {
            $content = $fs->read(self::AUDIT_KEY);
            $lines = array_filter(explode("\n", $content));
            $entries = [];
            foreach ($lines as $line) {
                $row = json_decode($line, true);
                if (!is_array($row)) continue;
                $ctx = $row['context'] ?? [];
                if ($userId !== null && ($ctx['user_id'] ?? '') !== $userId) {
                    continue;
                }
                if ($since !== null && (int) ($row['ts'] ?? 0) < $since) {
                    continue;
                }
                $entries[] = [
                    'user_id'   => $ctx['user_id'] ?? '',
                    'action'    => $row['action'] ?? '',
                    'disk'      => $disk,
                    'file_key'  => $ctx['file_key'] ?? '',
                    'ip'        => $ctx['ip'] ?? null,
                    'user_agent' => $ctx['user_agent'] ?? null,
                    'detail'    => $ctx['detail'] ?? null,
                    'created_at' => $row['ts'] ?? 0,
                    'prev_hash' => $row['prev'] ?? null,
                    'entry_hash' => $row['hash'] ?? null,
                ];
            }
            if ($limit !== null) {
                return $limit > 0 ? array_slice($entries, -$limit) : [];
            }
            return $entries;
        } catch (\Throwable $e) {
            return [];
        }
    }

    public function audit(string $disk, string $action, array $context = []): void
    {
        // JSON_INVALID_UTF8_SUBSTITUTE is load-bearing, not tidiness: $context
        // carries request-controlled strings (User-Agent, IP, detail), and one
        // invalid byte made json_encode() return false. `false . "\n"` is just
        // "\n", so `User-Agent: A\xFFB` wrote a blank line and made any
        // destructive action unloggable while it still succeeded.
        $row = ['ts' => time(), 'action' => $action, 'context' => $context];
        if (json_encode($row, JSON_INVALID_UTF8_SUBSTITUTE) === false) {
            // Nothing request-controlled can reach here any more (recursion and
            // NAN/INF are the remaining causes), but an audit entry we cannot
            // encode must still leave a trace rather than a blank line.
            $row['context'] = ['encode_error' => json_last_error_msg()];
            if (json_encode($row, JSON_INVALID_UTF8_SUBSTITUTE) === false) {
                $row = ['ts' => $row['ts'], 'action' => 'audit_encode_failed', 'context' => []];
            }
        }
        $fs = $this->diskManager->disk($disk);
        // Unlocked read-modify-write here would drop entries under concurrent
        // writers (two requests both read the same content, each appends one line,
        // the second write clobbers the first's line) — same race updateIndex()
        // already guards against with acquireIndexLock(). Uses its own lock file
        // so a busy audit log can't stall unrelated metadata index writes.
        $this->acquireAuditLock($disk);
        try {
            $content = '';
            if ($fs->fileExists(self::AUDIT_KEY)) {
                $content = $fs->read(self::AUDIT_KEY);

                // Rotate if audit log exceeds size threshold
                if (strlen($content) > self::MAX_AUDIT_BYTES) {
                    $lines = array_filter(explode("\n", $content));
                    $kept = array_slice($lines, -self::AUDIT_KEEP_LINES);
                    $dropped = array_slice($lines, 0, count($lines) - count($kept));
                    // Archive the dropped prefix before it's gone for good — a
                    // rotation must never be the only copy of compliance history.
                    if ($dropped !== []) {
                        $archiveKey = self::AUDIT_ARCHIVE_DIR . 'audit-' . time() . '-' . bin2hex(random_bytes(3)) . '.jsonl';
                        $fs->write($archiveKey, implode("\n", $dropped) . "\n", self::INTERNAL_WRITE);
                    }
                    $content = implode("\n", $kept) . "\n";
                }
            }
            // Tamper-evidence: chain onto the newest chained entry, computed under
            // the same lock as the append so two writers can't fork the chain.
            $key = AuditChain::key();
            if ($key !== null) {
                $prev = self::lastChainHash($content);
                $row['prev'] = $prev;
                $row['hash'] = AuditChain::hash($key, $prev, self::chainFields($row));
            }
            $entry = json_encode($row, JSON_INVALID_UTF8_SUBSTITUTE);
            if ($entry === false) {
                $entry = '{"ts":' . time() . ',"action":"audit_encode_failed","context":{}}';
            }
            $content .= $entry . "\n";
            $fs->write(self::AUDIT_KEY, $content, self::INTERNAL_WRITE);
        } catch (\Throwable $e) {
            // Silent fail
        } finally {
            $this->releaseAuditLock($disk);
        }
    }

    /** Hash of the newest CHAINED line in the live log ('' = start a new chain). */
    private static function lastChainHash(string $content): string
    {
        $lines = explode("\n", rtrim($content, "\n"));
        for ($i = count($lines) - 1; $i >= 0; $i--) {
            if ($lines[$i] === '') {
                continue;
            }
            $r = json_decode($lines[$i], true);
            if (is_array($r) && is_string($r['hash'] ?? null) && $r['hash'] !== '') {
                return $r['hash'];
            }
        }
        return '';
    }

    /** @param array{ts:int,action:string,context:array} $row */
    private static function chainFields(array $row): array
    {
        $c = $row['context'];
        return [
            'ts' => $row['ts'], 'action' => $row['action'],
            'user_id' => $c['user_id'] ?? null, 'file_key' => $c['file_key'] ?? null,
            'ip' => $c['ip'] ?? null, 'user_agent' => $c['user_agent'] ?? null,
            'detail' => $c['detail'] ?? null,
        ];
    }

    /**
     * Every archived rotation file for a disk, parsed with the same row shape as
     * readAudit() — so callers can merge live + archived transparently.
     */
    public function readAuditArchive(string $disk): array
    {
        $fs = $this->diskManager->disk($disk);
        $entries = [];
        try {
            if (!$fs->directoryExists(self::AUDIT_ARCHIVE_DIR)) {
                return [];
            }
            foreach ($fs->listContents(self::AUDIT_ARCHIVE_DIR, false) as $item) {
                if (!$item->isFile() || !str_ends_with($item->path(), '.jsonl')) {
                    continue;
                }
                $content = $fs->read($item->path());
                foreach (array_filter(explode("\n", $content)) as $line) {
                    $row = json_decode($line, true);
                    if (!is_array($row)) continue;
                    $ctx = $row['context'] ?? [];
                    $entries[] = [
                        'user_id'    => $ctx['user_id'] ?? '',
                        'action'     => $row['action'] ?? '',
                        'disk'       => $disk,
                        'file_key'   => $ctx['file_key'] ?? '',
                        'ip'         => $ctx['ip'] ?? null,
                        'user_agent' => $ctx['user_agent'] ?? null,
                        'detail'     => $ctx['detail'] ?? null,
                        'created_at' => $row['ts'] ?? 0,
                        'prev_hash'  => $row['prev'] ?? null,
                        'entry_hash' => $row['hash'] ?? null,
                    ];
                }
            }
        } catch (\Throwable $e) {
            return $entries;
        }
        return $entries;
    }

    /**
     * Deletes archive files that are entirely older than $beforeTs, and trims the
     * live audit log of lines older than $beforeTs. Pure storage primitive — no
     * Claims/license awareness, that gating happens at the calling route since this
     * is destructive and per-disk (not per-tenant).
     *
     * @return array{archives_deleted:int, live_lines_removed:int}
     */
    public function purgeAuditBefore(string $disk, int $beforeTs): array
    {
        $fs = $this->diskManager->disk($disk);
        $archivesDeleted = 0;
        $liveLinesRemoved = 0;
        $this->acquireAuditLock($disk);
        try {
            if ($fs->directoryExists(self::AUDIT_ARCHIVE_DIR)) {
                foreach ($fs->listContents(self::AUDIT_ARCHIVE_DIR, false) as $item) {
                    if (!$item->isFile() || !str_ends_with($item->path(), '.jsonl')) {
                        continue;
                    }
                    $content = $fs->read($item->path());
                    $lines = array_filter(explode("\n", $content));
                    $allOld = true;
                    foreach ($lines as $line) {
                        $row = json_decode($line, true);
                        if (!is_array($row) || (int) ($row['ts'] ?? 0) >= $beforeTs) {
                            $allOld = false;
                            break;
                        }
                    }
                    if ($allOld) {
                        $fs->delete($item->path());
                        $archivesDeleted++;
                    }
                }
            }

            if ($fs->fileExists(self::AUDIT_KEY)) {
                $content = $fs->read(self::AUDIT_KEY);
                $lines = array_filter(explode("\n", $content));
                $kept = [];
                foreach ($lines as $line) {
                    $row = json_decode($line, true);
                    if (is_array($row) && (int) ($row['ts'] ?? 0) < $beforeTs) {
                        $liveLinesRemoved++;
                        continue;
                    }
                    $kept[] = $line;
                }
                if ($liveLinesRemoved > 0) {
                    $fs->write(self::AUDIT_KEY, $kept === [] ? '' : implode("\n", $kept) . "\n", self::INTERNAL_WRITE);
                }
            }
        } catch (\Throwable $e) {
            // Unlike audit()'s best-effort logging path, this is a destructive,
            // admin-only operation — a caller must be able to tell "purge failed"
            // from "purge succeeded, nothing matched the cutoff". Log for the
            // operator and surface a proper error instead of returning fake
            // success counts for a possibly-partial purge.
            \FluxFiles\Log::warn("FluxFiles audit purge failed on disk '{$disk}': " . $e->getMessage());
            throw new ApiException('Audit purge failed', 500, 'audit_purge_failed');
        } finally {
            $this->releaseAuditLock($disk);
        }

        return ['archives_deleted' => $archivesDeleted, 'live_lines_removed' => $liveLinesRemoved];
    }

    // --- Private ---

    private function isS3Compatible(string $disk): bool
    {
        $config = $this->diskManager->config($disk);
        return ($config['driver'] ?? '') === 's3';
    }

    private function getFromS3(string $disk, string $key): ?array
    {
        $head = $this->headS3($disk, $key);
        return $head === null ? null : $this->metaFromS3Headers(
            $head['Metadata'] ?? [],
            function () use ($disk, $key): array {
                try {
                    return $this->indexEntry($disk, $key);
                } catch (\Throwable $e) {
                    // The header's part is what there is; save() does not let it
                    // overwrite the whole value.
                    Log::warn("FluxFiles: index unreadable, '{$key}' is shown from its headers — " . $e->getMessage());
                    return [];
                }
            }
        );
    }

    /** HeadObject result, or null when the object can't be read. */
    private function headS3(string $disk, string $key): ?\Aws\Result
    {
        try {
            $client = $this->diskManager->s3Client($disk);
            $config = $this->diskManager->config($disk);
            return $client->headObject(['Bucket' => $config['bucket'] ?? '', 'Key' => $key]);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * headS3() for a read-merge-write: null only when the object does not exist.
     * Any other failure throws, because writing without the stored headers would
     * blank every omitted field and the owner.
     */
    private function headS3ForSave(string $disk, string $key): ?\Aws\Result
    {
        $client = $this->diskManager->s3Client($disk);
        try {
            return $client->headObject(['Bucket' => $this->diskManager->config($disk)['bucket'] ?? '', 'Key' => $key]);
        } catch (\Aws\Exception\AwsException $e) {
            if ($e->getStatusCode() === 404) {
                return null;
            }
            throw $e;
        }
    }

    private function indexEntry(string $disk, string $key): array
    {
        if (array_key_exists($disk, $this->indexSnapshot)) {
            $entry = ($this->indexSnapshot[$disk] ??= $this->loadIndex($disk))[$key] ?? null;
        } else {
            $entry = $this->loadIndex($disk)[$key] ?? null;
        }
        return is_array($entry) ? $entry : [];
    }

    /** The header-backed fields as the S3 `Metadata` map. @return array<string,string> */
    private function s3Headers(array $data): array
    {
        return S3MetadataCodec::encode($data, self::encodeOwnerHeader((string) ($data['uploaded_by'] ?? '')));
    }

    /**
     * S3 user metadata is an HTTP header: printable ASCII only. A user id outside that
     * range (`josé`, a CJK name) was dropped from presigned uploads and mangled by
     * some S3-compatible stores, leaving the file ownerless (owner_only then let any
     * user delete it). Such a value — anything already starting with the prefix, and
     * anything holding `=?`, which a store would decode into someone else's id — is
     * stored as `b64:` + base64; metaFromS3Headers() decodes it.
     */
    public static function encodeOwnerHeader(string $owner): string
    {
        if ($owner === '') {
            return '';
        }
        if (preg_match('/^[\x21-\x7E]([\x20-\x7E]*[\x21-\x7E])?$/D', $owner) === 1
            && !str_starts_with($owner, 'b64:') && !str_contains($owner, '=?')) {
            return substr($owner, 0, self::OWNER_BYTES);
        }
        return 'b64:' . base64_encode(mb_strcut($owner, 0, 760, 'UTF-8'));
    }

    public static function decodeOwnerHeader(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (str_starts_with($value, 'b64:')) {
            $raw = base64_decode(substr($value, 4), true);
            return ($raw === false || $raw === '') ? null : $raw;
        }
        return $value;
    }

    /**
     * S3 `Metadata` to hand to the PUT that creates $key, so its headers are born
     * with the object instead of being set by a follow-up self-copy. Remembers them
     * so the save() that follows the write needs neither a HEAD nor a copy. Null on
     * non-S3 disks (their sidecar is written by save()).
     *
     * @return array<string,string>|null
     */
    public function s3WriteMetadata(string $disk, string $key, array $data = []): ?array
    {
        if (!$this->isS3Compatible($disk)) {
            return null;
        }
        $headers = $this->s3Headers($data);
        $this->s3Known[$disk . "\0" . $key] = [$headers, $data];
        return $headers;
    }

    private function saveToS3(string $disk, string $key, array $data, ?\Aws\Result $head = null): void
    {
        $client = $this->diskManager->s3Client($disk);
        $config = $this->diskManager->config($disk);
        $bucket = $config['bucket'] ?? '';

        $metadata = $this->s3Headers($data);

        // Metadata lives in the object's headers, so saving it is a self-copy with
        // MetadataDirective=REPLACE — which replaces ALL of them: without carrying
        // the content headers over, an image came back as binary/octet-stream, and
        // without an ACL a public AWS disk's object turned private (its URL 403s).
        $params = [
            'Bucket' => $bucket,
            'Key' => $key,
            // CopySource is a URL path: each key segment must be percent-encoded, or
            // a key with a space/`+`/`?` copies the wrong object or fails.
            'CopySource' => $bucket . '/' . implode('/', array_map('rawurlencode', explode('/', $key))),
            'Metadata' => $metadata,
            'MetadataDirective' => 'REPLACE',
        ];
        $tooBig = false;
        try {
            $head ??= $client->headObject(['Bucket' => $bucket, 'Key' => $key]);
            // CopyObject is a single request, capped at 5 GiB, and the headers ARE the
            // metadata (get()/assertOwner() read nothing else): silently skipping would
            // leave them stale while the index shows the edit. Refuse instead, after
            // this try (it swallows throwables).
            if ((int) ($head['ContentLength'] ?? 0) > 5 * 1024 * 1024 * 1024) {
                $tooBig = true;
            }
            foreach (['ContentType', 'ContentDisposition', 'ContentEncoding', 'ContentLanguage', 'CacheControl', 'Expires'] as $h) {
                if (!empty($head[$h])) {
                    $params[$h] = $head[$h];
                }
            }
        } catch (\Throwable $e) {
            // No head → the copy below fails the same way; nothing to carry over.
        }
        if ($tooBig) {
            throw new ApiException(
                "'{$key}' is over 5 GiB: its S3 metadata headers can't be rewritten",
                422,
                'metadata_object_too_large'
            );
        }
        // Mirrors DiskManager: only a native AWS disk marked public writes public-read
        // (its client strips ACL for every other disk anyway).
        if (empty($config['endpoint']) && ($config['visibility'] ?? 'private') === 'public') {
            $params['ACL'] = 'public-read';
        }
        $client->copyObject($params);
    }

    /** @param callable():array $indexed the object's index entry, read only for a cut value */
    private function metaFromS3Headers(array $meta, callable $indexed): array
    {
        return S3MetadataCodec::decode($meta, $indexed) + ['uploaded_by' => self::ownerFromHeaders($meta)];
    }

    private static function ownerFromHeaders(array $meta): ?string
    {
        $raw = isset($meta['fm-uploaded-by']) ? (string) $meta['fm-uploaded-by'] : null;
        $owner = self::decodeOwnerHeader($raw);
        if ($owner !== null && !str_starts_with((string) $raw, 'b64:')) {
            // A non-ASCII id stored before the `b64:` form.
            $owner = S3MetadataCodec::decodeLegacy(S3MetadataCodec::utf8($owner));
        }
        return $owner;
    }

    private function getFromLocal(string $disk, string $key): ?array
    {
        $fs = $this->diskManager->disk($disk);
        $metaPath = $this->sidecarPath($key);
        if ($fs->fileExists($metaPath)) {
            return $this->decodeSidecar($fs, $metaPath);
        }

        // Backward compatibility: a legacy sidecar in the user namespace
        // ({key}.meta.json). Migrate it to the new protected location on first read.
        $legacy = $this->legacySidecarPath($key);
        if ($fs->fileExists($legacy)) {
            $data = $this->decodeSidecar($fs, $legacy);
            try {
                $this->writeSidecar($fs, $metaPath, $data ?? []);
                $fs->delete($legacy);
            } catch (\Throwable $e) {
                // best-effort migration; reading still succeeds
            }
            return $data;
        }
        return null;
    }

    private function saveToLocal(string $disk, string $key, array $data): void
    {
        $fs = $this->diskManager->disk($disk);
        $this->writeSidecar($fs, $this->sidecarPath($key), $data);
        // Remove any legacy sidecar left in the user namespace.
        $legacy = $this->legacySidecarPath($key);
        try {
            if ($fs->fileExists($legacy)) {
                $fs->delete($legacy);
            }
        } catch (\Throwable $e) {
            // best-effort cleanup
        }
    }

    /**
     * Where a local file's metadata sidecar lives. Sidecars are stored inside the
     * protected `_fluxfiles/` namespace, not the user's file namespace. A
     * `*.meta.json` filename is now a reserved name — FileManager::assertNotSystem()
     * rejects it on every write path (upload/rename/move/copy/extract), so a new
     * one can never be created there again. getFromLocal() below still reads (and
     * migrates) any legacy sidecar that predates that guard, for backward compat.
     */
    private function sidecarPath(string $key): string
    {
        return '_fluxfiles/meta/' . $key . '.json';
    }

    /**
     * Legacy sidecar location ({key}.meta.json next to the file) — read-only
     * fallback for files onboarded before `*.meta.json` became a reserved,
     * write-blocked filename shape. Only ever read + migrated, never written
     * fresh (see saveToLocal(), which only cleans one up after migration).
     */
    private function legacySidecarPath(string $key): string
    {
        return $key . '.meta.json';
    }

    /** @return array<string,mixed>|null */
    private function decodeSidecar($fs, string $path): ?array
    {
        try {
            $data = json_decode($fs->read($path), true);
            return is_array($data) ? $data : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function writeSidecar($fs, string $path, array $data): void
    {
        $dir = dirname($path);
        if ($dir !== '.' && !$fs->directoryExists($dir)) {
            $fs->createDirectory($dir);
        }
        $fs->write($path, json_encode([
            'title' => $data['title'] ?? '',
            'alt_text' => $data['alt_text'] ?? '',
            'caption' => $data['caption'] ?? '',
            'tags' => $data['tags'] ?? '',
            'uploaded_by' => $data['uploaded_by'] ?? null,
        ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), self::INTERNAL_WRITE);
    }

    /**
     * Acquire an exclusive lock for index operations — but ONLY for the local
     * driver, whose index lives on this server's filesystem. S3/R2 have no local
     * files, and an SFTP disk's `root` is a path on the REMOTE host (a local
     * mkdir/fopen on it would hit the app server's own filesystem — usually a
     * non-existent/unwritable `/var/www` — and falsely report "storage not
     * writable"). For those remote disks we skip the flock: index writes still
     * go through Flysystem (disk-aware), the lock is just best-effort and is
     * impossible to take locally anyway — same as S3 has always been.
     *
     * Re-entrant: nested holders (save() → updateIndex(), or a batch) only count.
     * Before this, the inner release dropped the outer holder's lock early.
     */
    private function acquireIndexLock(string $disk): void
    {
        $this->indexDepth[$disk] = ($this->indexDepth[$disk] ?? 0) + 1;
        if ($this->indexDepth[$disk] === 1) {
            try {
                $this->acquireLock($disk, 'index.lock', $this->indexLocks);
            } catch (\Throwable $e) {
                unset($this->indexDepth[$disk]);
                throw $e;
            }
            if (isset($this->indexLocks[$disk])) {
                $this->hookShutdown();
            }
        }
    }

    /** @var array<int,\WeakReference<self>> handlers that may hold an open batch at shutdown */
    private static array $shutdownRefs = [];
    private static bool $shutdownHooked = false;

    /**
     * `finally` does not run on a max_execution_time fatal, which would drop the
     * held (not yet written) index/dirs/trash changes and leave the lock to the
     * process teardown. A shutdown function writes them and releases the lock. One
     * static hook for all handlers (weak refs, so long-running workers don't
     * pin them); a batch that ended normally is already gone from indexDepth, so
     * nothing ever runs twice.
     */
    private function hookShutdown(): void
    {
        foreach (self::$shutdownRefs as $id => $ref) {
            if ($ref->get() === null) {
                unset(self::$shutdownRefs[$id]);
            }
        }
        self::$shutdownRefs[spl_object_id($this)] = \WeakReference::create($this);
        if (!self::$shutdownHooked) {
            self::$shutdownHooked = true;
            register_shutdown_function([self::class, 'flushOpenBatchesOnShutdown']);
        }
    }

    /** @internal shutdown hook */
    public static function flushOpenBatchesOnShutdown(): void
    {
        foreach (self::$shutdownRefs as $ref) {
            $h = $ref->get();
            if ($h !== null) {
                $h->abortOpenBatches();
            }
        }
    }

    private function abortOpenBatches(): void
    {
        foreach (array_keys($this->indexDepth) as $disk) {
            unset($this->indexDepth[$disk]);
            try {
                $this->finishBatch((string) $disk);
            } catch (\Throwable $e) {
                \FluxFiles\Log::warn('FluxFiles: flushing an open index batch at shutdown failed — ' . $e->getMessage());
            }
        }
    }

    /**
     * True only while a batch is open AND a real exclusive lock backs it. The
     * held copies (index, dirs, trash) are authoritative only under a lock that
     * excludes other writers; on a disk where acquireLock() takes none (S3/R2/
     * SFTP, or a local flock that failed) a held copy would overwrite whatever a
     * concurrent request wrote meanwhile, so those disks keep the per-operation
     * read-modify-write.
     */
    private function holdsLock(string $disk): bool
    {
        return ($this->indexDepth[$disk] ?? 0) > 0 && isset($this->indexLocks[$disk]);
    }

    private function releaseIndexLock(string $disk): void
    {
        $depth = ($this->indexDepth[$disk] ?? 1) - 1;
        if ($depth > 0) {
            $this->indexDepth[$disk] = $depth;
            return;
        }
        unset($this->indexDepth[$disk]);
        $this->finishBatch($disk);
    }

    /** Outermost end of a batch: write the held copies, drop them, release the lock. */
    private function finishBatch(string $disk): void
    {
        try {
            $this->flushHeld($disk);
        } finally {
            unset(
                $this->heldIndex[$disk], $this->heldIndexDirty[$disk],
                $this->heldDirs[$disk], $this->heldDirsDirty[$disk],
                $this->heldTrash[$disk], $this->heldTrashDirty[$disk]
            );
            $this->releaseLock($disk, $this->indexLocks);
        }
    }

    /**
     * Write every held copy that changed. Each one is attempted even when an
     * earlier write throws (the first error is rethrown afterwards), so what
     * landed in memory is never silently dropped.
     */
    private function flushHeld(string $disk): void
    {
        $first = null;
        foreach ([
            [&$this->heldIndexDirty, &$this->heldIndex, fn (array $d) => $this->writeIndex($disk, $d)],
            [&$this->heldDirsDirty, &$this->heldDirs, fn (array $d) => $this->writeDirsIndex($disk, $d)],
            [&$this->heldTrashDirty, &$this->heldTrash, fn (array $d) => $this->saveTrashNow($disk, $d)],
        ] as [&$dirty, &$held, $write]) {
            if (empty($dirty[$disk])) {
                continue;
            }
            try {
                $write($held[$disk]);
                unset($dirty[$disk]);
            } catch (\Throwable $e) {
                $first ??= $e;
            }
        }
        if ($first !== null) {
            throw $first;
        }
    }

    /**
     * Write the held copies to storage now, keeping the lock. A long bulk
     * operation calls this every few hundred entries so a crash loses at most
     * one window and the lock isn't held across one giant final write.
     * No-op outside a batch.
     */
    public function checkpointIndexBatch(string $disk): void
    {
        if (($this->indexDepth[$disk] ?? 0) > 0) {
            $this->flushHeld($disk);
        }
    }

    /**
     * Run several metadata writes for one disk as one index update: the index is
     * read once and written once, instead of once per call — an upload's hash +
     * metadata, or a rename's save + delete, each rewrote the whole disk-wide file.
     *
     * @template T
     * @param callable():T $fn
     * @return T
     */
    public function withIndexBatch(string $disk, callable $fn)
    {
        $this->acquireIndexLock($disk);
        try {
            return $fn();
        } finally {
            $this->releaseIndexLock($disk);
        }
    }

    /** Explicit form of withIndexBatch(); every begin needs an end (in a finally). */
    public function beginIndexBatch(string $disk): void
    {
        $this->acquireIndexLock($disk);
    }

    public function endIndexBatch(string $disk): void
    {
        $this->releaseIndexLock($disk);
    }

    private function acquireAuditLock(string $disk): void
    {
        $this->acquireLock($disk, 'audit.lock', $this->auditLocks);
    }

    private function releaseAuditLock(string $disk): void
    {
        $this->releaseLock($disk, $this->auditLocks);
    }

    /**
     * Shared file-lock plumbing for local-disk sidecar writes (index, audit log, …).
     * Same "local-only, best-effort flock, but an unwritable dir is a hard error"
     * contract as the original index-only version — see the class-level note above.
     *
     * @param resource[] &$locks Keyed by disk — the caller's own lock-slot array
     *        (e.g. $this->indexLocks), so index and audit locks stay independent
     *        (a slow audit write must not block metadata index reads/writes).
     */
    private function acquireLock(string $disk, string $lockFileName, array &$locks): void
    {
        $isLocal = ($this->diskManager->config($disk)['driver'] ?? '') === 'local';
        if (isset($locks[$disk])) {
            return;
        }
        if (!$isLocal) {
            $this->acquireHostLock($disk, $lockFileName, $locks);
            return;
        }
        $config = $this->diskManager->config($disk);
        $root = $config['root'] ?? __DIR__ . '/../storage/uploads';
        $lockDir = $root . '/_fluxfiles';
        // Suppress the native warning: under Laravel, HandleExceptions promotes a
        // bare mkdir()/fopen() warning to a fatal ErrorException, so a non-writable
        // uploads dir would surface as a cryptic 500 instead of an actionable error.
        if (!is_dir($lockDir) && !@mkdir($lockDir, 0700, true) && !is_dir($lockDir)) {
            throw new ApiException(
                "Storage is not writable: cannot create '{$lockDir}'. Grant the web "
                . "server user write access to the uploads directory.",
                500,
                'storage_not_writable'
            );
        }
        FluxDirGuard::ensureDir($root, '_fluxfiles');
        $lockFile = $lockDir . '/' . $lockFileName;
        $fp = @fopen($lockFile, 'c+');
        if ($fp === false) {
            throw new ApiException(
                "Storage is not writable: cannot open '{$lockFile}'. Grant the web "
                . "server user write access (chown/chmod) to the uploads directory.",
                500,
                'storage_not_writable'
            );
        }
        // flock can legitimately be unsupported on some filesystems — that stays
        // best-effort (we just don't hold a lock), but an unwritable dir does not.
        if (flock($fp, LOCK_EX)) {
            $locks[$disk] = $fp;
        } else {
            fclose($fp);
        }
    }

    /**
     * S3/R2/SFTP have no flock, so their sidecars (index, dirs, trash, holds, audit
     * log) used a bare read-modify-write: concurrent requests lost entries silently
     * (audit 2026-11-20 R6-1: 4 of 100 audit lines and 33 of 100 holds survived 5
     * writers). Serialise writers with a lock file on THIS host, keyed by the
     * storage location (not the disk name, so two disk names or BYOB tokens that
     * point at the same bucket/prefix share one lock). That covers every PHP worker
     * of a single server; several app servers writing one bucket still need the
     * DB backend (`FLUXFILES_STORAGE_BACKEND=db`), see docs/design/DB-STORAGE-MIGRATION-DESIGN.md.
     * Best-effort: when no lock directory is writable, nothing is locked (the old
     * behaviour) rather than failing the request.
     *
     * @param resource[] &$locks
     */
    private function acquireHostLock(string $disk, string $lockFileName, array &$locks): void
    {
        $dir = self::hostLockDir();
        if ($dir === null) {
            return;
        }
        $c = $this->diskManager->config($disk);
        $where = [];
        foreach (['driver', 'bucket', 'endpoint', 'region', 'prefix', 'root', 'host', 'port', 'path_style'] as $k) {
            if (isset($c[$k]) && is_scalar($c[$k])) {
                $where[$k] = (string) $c[$k];
            }
        }
        $file = $dir . '/' . sha1((string) json_encode($where)) . '-' . basename($lockFileName);
        $fp = @fopen($file, 'c+');
        if ($fp === false) {
            return;
        }
        @chmod($file, 0600);
        // Bounded wait: a holder that never lets go (a stuck worker, or a second
        // handler for the same storage inside this very process) must not hang
        // the request forever. Past the deadline the write goes ahead unlocked,
        // exactly as before this lock existed, and says so in the log.
        $deadline = microtime(true) + self::HOST_LOCK_WAIT_SECONDS;
        do {
            if (flock($fp, LOCK_EX | LOCK_NB)) {
                $locks[$disk] = $fp;
                return;
            }
            usleep(20000);
        } while (microtime(true) < $deadline);
        fclose($fp);
        \FluxFiles\Log::warn('FluxFiles: waited ' . self::HOST_LOCK_WAIT_SECONDS . " s for the {$lockFileName} host lock of disk '{$disk}'; writing without it");
    }

    /** How long a request waits for a host lock before writing without it. */
    private const HOST_LOCK_WAIT_SECONDS = 30;

    /** Writable directory for host-local locks, or null. Cached per process. */
    private static function hostLockDir(): ?string
    {
        static $dir = false;
        if ($dir !== false) {
            return $dir;
        }
        $env = static fn (string $k): string => (string) ($_ENV[$k] ?? (getenv($k) ?: ''));
        $candidates = [];
        if (strtolower($env('FLUXFILES_LOCK_PATH')) === 'off') {
            return $dir = null;   // operator opt-out: no host locks (the pre-1.6.7 behaviour)
        }
        if (TempDir::hasLockHost()) {
            // The host (WordPress) decides where locks live; never fall back to the
            // install's own folder.
            $dir = TempDir::lockDir('locks');
            if ($dir === null) {
                \FluxFiles\Log::warn('FluxFiles: the host lock directory is not writable; S3/SFTP metadata writes are not serialised');
            }
            return $dir;
        }
        if ($env('FLUXFILES_LOCK_PATH') !== '') {
            $candidates[] = rtrim($env('FLUXFILES_LOCK_PATH'), '/');
        }
        $candidates[] = rtrim($env('FLUXFILES_STORAGE_PATH') !== '' ? $env('FLUXFILES_STORAGE_PATH') : __DIR__ . '/../storage', '/') . '/locks';
        $candidates[] = TempDir::path() . '/fluxfiles-locks';
        foreach ($candidates as $d) {
            // Re-check is_dir() after a failed mkdir(): concurrent workers race to
            // create it, and a loser must not fall through to a DIFFERENT directory
            // (it would then lock a file nobody else holds).
            if ((is_dir($d) || @mkdir($d, 0700, true) || is_dir($d)) && is_writable($d)) {
                return $dir = $d;
            }
        }
        \FluxFiles\Log::warn('FluxFiles: no writable lock directory (FLUXFILES_LOCK_PATH); S3/SFTP metadata writes are not serialised');
        return $dir = null;
    }

    /** @param resource[] &$locks */
    private function releaseLock(string $disk, array &$locks): void
    {
        if (isset($locks[$disk])) {
            flock($locks[$disk], LOCK_UN);
            fclose($locks[$disk]);
            unset($locks[$disk]);
        }
    }

    // ---------------------------------------------------------------------
    // Trash index (soft-delete) — id => manifest, file-locked like the others.
    // ---------------------------------------------------------------------

    /** @return array<string,array> */
    public function allTrash(string $disk): array
    {
        if (isset($this->heldTrash[$disk])) {
            return $this->heldTrash[$disk];
        }
        $all = $this->readTrash($disk);
        if ($this->holdsLock($disk)) {
            $this->heldTrash[$disk] = $all;
        }
        return $all;
    }

    /** @return array<string,array> */
    private function readTrash(string $disk): array
    {
        $out = [];
        foreach ($this->readJsonManifest($disk, self::TRASH_KEY) as $id => $entry) {
            $out[(string) $id] = $entry; // PHP coerces an all-digit id to int
        }
        return $out;
    }

    public function getTrash(string $disk, string $id): ?array
    {
        $all = $this->allTrash($disk);
        return $all[$id] ?? null;
    }

    public function addTrash(string $disk, string $id, array $entry): void
    {
        $this->acquireIndexLock($disk);
        try {
            $all = $this->allTrash($disk);
            $all[$id] = $entry;
            $this->saveTrash($disk, $all);
        } finally {
            $this->releaseIndexLock($disk);
        }
    }

    public function removeTrash(string $disk, string $id): void
    {
        $this->acquireIndexLock($disk);
        try {
            $all = $this->allTrash($disk);
            unset($all[$id]);
            $this->saveTrash($disk, $all);
        } finally {
            $this->releaseIndexLock($disk);
        }
    }

    private function saveTrash(string $disk, array $all): void
    {
        if ($this->holdsLock($disk)) {
            $this->heldTrash[$disk] = $all;
            $this->heldTrashDirty[$disk] = true;
            return;
        }
        $this->saveTrashNow($disk, $all);
    }

    private function saveTrashNow(string $disk, array $all): void
    {
        $this->writeManifest($disk, self::TRASH_KEY, (string) json_encode($all, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /**
     * Rebuild trash.json from the payloads under `_fluxfiles/trash/<id>/`, for a
     * manifest that was lost or corrupted. The original location is not stored in a
     * payload, so a recovered entry restores to the disk root (files) or to
     * `recovered-<id>` (folders) with its metadata empty and no recorded owner. Entries
     * already in the manifest are never changed; entries whose payload is gone are
     * only dropped with $prune.
     *
     * @return array{recovered:string[],dangling:string[],applied:bool}
     */
    public function reconcileTrash(string $disk, bool $apply = true, bool $prune = false): array
    {
        $fs = $this->diskManager->disk($disk);
        $this->acquireIndexLock($disk);
        try {
            $this->repairingTrash = true;
            try {
                $all = $this->allTrash($disk);
            } finally {
                $this->repairingTrash = false;
            }
            // We are the repair: a corrupt manifest with no backup is rebuilt, not refused.
            $flag = $disk . '|' . self::TRASH_KEY;
            $corrupt = !empty($this->corruptManifest[$flag]);
            if ($corrupt) {
                $this->corruptManifest[$flag] = false;
                $this->healedFromBak[$flag] = true;
            }
            $onDisk = [];
            if ($fs->directoryExists('_fluxfiles/trash')) {
                foreach ($fs->listContents('_fluxfiles/trash', false) as $item) {
                    $id = basename($item->path());
                    if (!$item->isFile() && preg_match('/^[a-f0-9]{16}$/', $id)) {
                        $onDisk[$id] = $item->path();
                    }
                }
            }
            $recovered = [];
            foreach ($onDisk as $id => $dirPath) {
                $id = (string) $id; // an all-digit 16-hex id is an int array key
                if (isset($all[$id])) {
                    continue;
                }
                $entry = $this->trashEntryFromPayload($fs, $disk, $id, $dirPath);
                if ($entry !== null) {
                    $all[$id] = $entry;
                    $recovered[] = $id;
                }
            }
            $dangling = [];
            foreach (array_keys($all) as $id) {
                if (!isset($onDisk[(string) $id])) {
                    $dangling[] = (string) $id;
                }
            }
            if ($apply && $prune) {
                foreach ($dangling as $id) {
                    unset($all[$id]);
                }
            }
            // A corrupt manifest is replaced even when there is nothing to recover,
            // or every later trash write would keep answering 409.
            if ($apply && ($corrupt || $recovered !== [] || ($prune && $dangling !== []))) {
                $this->saveTrash($disk, $all);
            }
            return ['recovered' => $recovered, 'dangling' => $dangling, 'applied' => $apply];
        } finally {
            $this->releaseIndexLock($disk);
        }
    }

    private function trashEntryFromPayload($fs, string $disk, string $id, string $dirPath): ?array
    {
        $files = [];
        $dirs = [];
        $payloadFiles = [];
        $variants = [];
        $size = 0;
        $when = 0;
        $isDir = $fs->directoryExists($dirPath . '/payload');
        foreach ($fs->listContents($dirPath, true) as $item) {
            $rel = substr($item->path(), strlen($dirPath) + 1);
            if ($isDir) {
                if (!str_starts_with($rel, 'payload/') || $rel === 'payload/') {
                    continue;
                }
                $rel = substr($rel, 8);
                if ($item->isFile()) {
                    $files[] = ['rel' => $rel, 'meta' => []];
                    $size += (int) ($item->fileSize() ?? 0);
                } else {
                    $dirs[] = $rel;
                }
            } elseif ($item->isFile()) {
                if (str_starts_with($rel, 'v/')) {
                    $variants[] = basename($rel, '.webp');
                } elseif (!str_contains($rel, '/')) {
                    $payloadFiles[] = [$rel, (int) ($item->fileSize() ?? 0)];
                }
            }
            if ($item->isFile()) {
                $when = max($when, (int) ($item->lastModified() ?? 0));
            }
        }
        $base = [
            'disk'         => $disk,
            'deleted_at'   => $when > 0 ? $when : time(),
            'deleted_by'   => null,
            'reconstructed' => true,
        ];
        if ($isDir) {
            return $base + ['original_key' => 'recovered-' . $id, 'basename' => 'recovered-' . $id, 'is_dir' => true, 'size' => $size, 'files' => $files, 'dirs' => $dirs];
        }
        if ($payloadFiles === []) {
            return null;
        }
        [$name, $fsize] = $payloadFiles[0];
        return $base + ['original_key' => $name, 'basename' => $name, 'size' => $fsize, 'variants' => $variants, 'meta' => []];
    }

    // ---------------------------------------------------------------------
    // Legal hold index (fluxfiles-private-docs: design/RETENTION-LEGAL-HOLD-DESIGN.md §5) — id => manifest,
    // one JSON object per disk, file-locked under the SAME index lock as the
    // metadata index and trash (a hold is infrequent, so a fourth lock file
    // isn't warranted — unlike audit's own dedicated higher-volume lock).
    // ---------------------------------------------------------------------

    /**
     * Fails CLOSED: a manifest that exists but can't be read or decoded throws
     * instead of reading as "no holds". Every hold check sits in front of a
     * destructive operation, so an unreadable manifest must refuse the delete,
     * and addHold()/releaseHold() must never rewrite holds.json from a failed
     * read (that would replace every existing hold with just the new one).
     *
     * @return array<string,array>
     */
    protected function readHolds(string $disk): array
    {
        try {
            $json = $this->readManifest($disk, self::HOLDS_KEY);
            if ($json === null) {
                return [];
            }
            $data = json_decode($json, true);
        } catch (\Throwable $e) {
            $data = null;
        }
        if (!is_array($data)) {
            \FluxFiles\Log::warn("FluxFiles: legal hold manifest on disk '{$disk}' is unreadable — refusing hold-guarded operations");
            // No dedicated code: "treat everything as held" is exactly the
            // fail-closed behaviour, and it reuses the translated message.
            throw new ApiException(
                'The legal hold manifest is unreadable; refusing the change until it is repaired',
                403,
                'legal_hold_active'
            );
        }
        return $data;
    }

    public function getHold(string $disk, string $id): ?array
    {
        $all = $this->allHolds($disk);
        return $all[$id] ?? null;
    }

    public function addHold(string $disk, string $id, array $entry): void
    {
        $this->acquireIndexLock($disk);
        try {
            $all = $this->readHolds($disk);
            $all[$id] = $entry;
            $this->saveHolds($disk, $all);
        } finally {
            $this->releaseIndexLock($disk);
        }
    }

    /**
     * Marks a hold released — the entry is NEVER removed (a "was this file ever
     * held, and when was it lifted" question must still be answerable long after
     * release, mirroring Intake's revoke-writes-a-tombstone pattern).
     */
    public function releaseHold(string $disk, string $id, array $releaseInfo): void
    {
        $this->acquireIndexLock($disk);
        try {
            $all = $this->readHolds($disk);
            if (!isset($all[$id])) {
                return; // caller already validated existence before calling
            }
            $all[$id] = array_merge($all[$id], $releaseInfo);
            $this->saveHolds($disk, $all);
        } finally {
            $this->releaseIndexLock($disk);
        }
    }

    public function countActiveHolds(string $disk): int
    {
        $n = 0;
        foreach ($this->allHolds($disk) as $entry) {
            if (($entry['released_at'] ?? null) === null) {
                $n++;
            }
        }
        return $n;
    }

    public function holdCovering(string $disk, string $scopedPath): ?array
    {
        return $this->findOverlappingHold($disk, $scopedPath, false);
    }

    public function holdBlocking(string $disk, string $scopedPath): ?array
    {
        return $this->findOverlappingHold($disk, $scopedPath, true);
    }

    /**
     * Batch counterpart to holdCovering() — loads the holds manifest ONCE for
     * the whole page instead of once per item. Files\Listing::attachMetadata()'s
     * listing enrichment used to call holdCovering() per listed item, which
     * meant one full holds.json read+decode per item (O(N) manifest reads for
     * an N-item page instead of O(1)). Same overlap semantics as
     * holdCovering() (ancestor-or-self, non-bidirectional).
     *
     * @param array<int,string> $scopedPaths
     * @return array<string, array<string,mixed>|null> keyed by the given scoped path
     */
    public function holdsCoveringMany(string $disk, array $scopedPaths): array
    {
        // Listing badges only — every guard goes through holdBlocking(), which
        // still fails closed. An unreadable manifest must not take the whole
        // file listing down with it.
        try {
            $holds = $this->allHolds($disk);
        } catch (ApiException $e) {
            $holds = [];
        }
        $out = [];
        foreach ($scopedPaths as $scopedPath) {
            $out[$scopedPath] = self::matchOverlappingHold($holds, $scopedPath, false);
        }
        return $out;
    }

    /**
     * Shared path-prefix overlap check for holdCovering()/holdBlocking(). Hold
     * `H` and target `P` overlap when `H.path === P`, or `H.path` is a prefix of
     * `P` (ancestor-or-self — covers both flavors), or — bidirectional only —
     * `P` is a prefix of `H.path` (the target is an ancestor of the held path).
     * Only ACTIVE (released_at === null) entries are considered.
     */
    private function findOverlappingHold(string $disk, string $scopedPath, bool $bidirectional): ?array
    {
        return self::matchOverlappingHold($this->allHolds($disk), $scopedPath, $bidirectional);
    }

    /**
     * Pure matcher shared by findOverlappingHold() (single lookup) and
     * holdsCoveringMany() (batch lookup against an already-loaded manifest) —
     * keeps the manifest load and the overlap logic decoupled so callers can
     * choose how many times they pay for the former.
     *
     * @param array<string,array> $holds id => entry, as returned by allHolds()
     */
    private static function matchOverlappingHold(array $holds, string $scopedPath, bool $bidirectional): ?array
    {
        $scopedPath = trim($scopedPath, '/');
        foreach ($holds as $id => $entry) {
            if (($entry['released_at'] ?? null) !== null) {
                continue; // released holds never block/cover
            }
            if (self::holdPathOverlaps((string) ($entry['path'] ?? ''), $scopedPath, $bidirectional)) {
                // $id comes from a PHP array key (json_decode(..., true) on
                // holds.json casts any all-digit key to int) — cast back to
                // string or a numeric-looking hold id silently changes type.
                return ['hold_id' => (string) $id] + $entry;
            }
        }
        return null;
    }

    /**
     * Hold `H` and target `P` overlap when they are the same path, `H` is an
     * ancestor of `P`, or — bidirectional only — `P` is an ancestor of `H`.
     * Compared on canonicalHoldPath(), so case-INSENSITIVE on purpose: on a
     * case-insensitive filesystem (macOS/Windows local disks) `Contracts/a.pdf`
     * and `contracts/a.pdf` are one file, so an exact compare would let a
     * differently-cased path slip past the hold. Over-blocking a same-letters
     * sibling on a case-sensitive disk is the safe side. Shared with the DB
     * backend so the two can never diverge.
     */
    public static function holdPathOverlaps(string $holdPath, string $scopedPath, bool $bidirectional): bool
    {
        $holdPath = self::canonicalHoldPath($holdPath);
        $scopedPath = self::canonicalHoldPath($scopedPath);
        // A hold on the disk root (path '', '/', '.', '..', ...) covers everything
        // beneath it, including the root itself.
        if ($holdPath === '') {
            return true;
        }
        // The disk root is an ancestor of every held path: a bidirectional check
        // (an operation that would take the whole tree with it) is blocked by any
        // active hold; the ancestor-or-self check (badges/status) is not.
        if ($scopedPath === '') {
            return $bidirectional;
        }
        return $holdPath === $scopedPath
            || strpos($scopedPath, $holdPath . '/') === 0
            || ($bidirectional && strpos($holdPath, $scopedPath . '/') === 0);
    }

    /**
     * Comparison form of a hold or target path: holdSegments(), each folded the way
     * a case-insensitive filesystem compares names (ReservedPaths::fold()) and,
     * when ext-intl is there, in one Unicode normalization form. For comparisons
     * only. A local disk does not depend on intl for this: Files\AccessPolicy also
     * looks at the entry the path opens.
     */
    public static function canonicalHoldPath(string $path): string
    {
        // Memoized: matching N holds folds the same N paths on every check. The
        // result depends on the argument only, so it cannot go stale; the cap
        // and the length limit keep a long-running worker from growing without end.
        static $memo = [];
        if (isset($memo[$path])) {
            return $memo[$path];
        }
        $canonical = implode('/', array_map(static function (string $segment): string {
            $folded = self::decomposed(ReservedPaths::fold(self::decomposed($segment)));
            return $folded !== '' ? $folded : $segment;
        }, self::holdSegments($path)));
        if (strlen($path) <= 1024) {
            if (count($memo) >= 20000) {
                $memo = [];
            }
            $memo[$path] = $canonical;
        }
        return $canonical;
    }

    /**
     * Path segments with the same dot-segment handling as Claims::scopePath()
     * (backslash is a separator, "." / ".." / empty segments dropped), so every
     * spelling of the root ('', '/', '.', './', '..', '\\') is the same [] and
     * a hand-edited or migrated hold path cannot dodge the comparison.
     *
     * @return list<string>
     */
    public static function holdSegments(string $path): array
    {
        $parts = [];
        foreach (explode('/', str_replace(["\0", '\\'], ['', '/'], $path)) as $seg) {
            if ($seg !== '' && $seg !== '.' && $seg !== '..') {
                $parts[] = $seg;
            }
        }
        return $parts;
    }

    /** NFD, or $name unchanged without ext-intl or for bytes that are not UTF-8. */
    private static function decomposed(string $name): string
    {
        if (!class_exists(\Normalizer::class)) {
            return $name;
        }
        $out = \Normalizer::normalize($name, \Normalizer::FORM_D);
        return is_string($out) ? $out : $name;
    }

    private function saveHolds(string $disk, array $all): void
    {
        $fs = $this->diskManager->disk($disk);
        $dir = dirname(self::HOLDS_KEY);
        if ($dir !== '.' && !$fs->directoryExists($dir)) {
            $fs->createDirectory($dir);
        }
        $fs->write(self::HOLDS_KEY, json_encode($all, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), self::INTERNAL_WRITE);
    }

    private function loadIndex(string $disk): array
    {
        if (isset($this->heldIndex[$disk])) {
            return $this->heldIndex[$disk];
        }
        $index = $this->readIndex($disk);
        if ($this->holdsLock($disk)) {
            $this->heldIndex[$disk] = $index;
        }
        return $index;
    }

    private function readIndex(string $disk): array
    {
        // Note: json_decode() coerces decimal-integer-looking string keys
        // (e.g. "5", "0", "-3") into real PHP int array keys — this is a
        // fundamental PHP array behaviour (any canonical-decimal string key
        // is normalized to int), not something re-keying here can undo; a
        // rebuilt array with `(string) $k` keys still collapses "5" back to
        // int(5). Every caller that iterates this index and forwards the key
        // into a string-typed parameter (isReservedPath()/isHiddenPath() in
        // search(), strpos() in deleteChildren()/renameChildren(),
        // str_starts_with() in findByHash()) must therefore cast the loop key
        // with `(string)` before using it, to avoid a TypeError under
        // strict_types without silently dropping the entry.
        return $this->readJsonManifest($disk, self::INDEX_KEY);
    }

    private function saveIndex(string $disk, array $index): void
    {
        if ($this->holdsLock($disk)) {
            // Under the lock: keep it in memory, written once on the final release.
            $this->heldIndex[$disk] = $index;
            $this->heldIndexDirty[$disk] = true;
            return;
        }
        $this->writeIndex($disk, $index);
    }

    private function writeIndex(string $disk, array $index): void
    {
        $json = (string) json_encode($index, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        $this->writeManifest($disk, self::INDEX_KEY, $json);
        $this->warnIfIndexLarge($disk, strlen($json));
    }

    /**
     * Size of the disk-wide index in bytes, or null when there is none (or the
     * backend has no such file). The usage dashboard reports it to operators.
     */
    public function indexBytes(string $disk): ?int
    {
        try {
            $fs = $this->diskManager->disk($disk);
            return $fs->fileExists(self::INDEX_KEY) ? (int) $fs->fileSize(self::INDEX_KEY) : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Index size past which the JSON backend stops scaling (`FLUXFILES_INDEX_WARN_MB`,
     * default 5; 0 = never warn). The index is one file per DISK: every list page
     * reads and decodes all of it, and every upload/rename/delete rewrites all of
     * it under a lock — ~300 ms and ~270 MB of PHP memory per page at 100k files.
     * The database backend (FLUXFILES_STORAGE_BACKEND=db) has no such file.
     */
    public static function indexWarnBytes(): int
    {
        $v = $_ENV['FLUXFILES_INDEX_WARN_MB'] ?? getenv('FLUXFILES_INDEX_WARN_MB');
        $mb = ($v === false || $v === null || $v === '') ? 5.0 : (float) $v;
        return $mb > 0 ? (int) ($mb * 1024 * 1024) : 0;
    }

    /** error_log() once an hour per disk (per server) while the index is over the limit. */
    private function warnIfIndexLarge(string $disk, int $bytes): void
    {
        $limit = self::indexWarnBytes();
        if ($limit === 0 || $bytes < $limit) {
            return;
        }
        $cfg = $this->diskManager->config($disk);
        if (!WarnThrottle::due('index-warn|' . $disk . '|' . ($cfg['bucket'] ?? '') . '|' . ($cfg['root'] ?? ''), 3600)) {
            return;
        }
        \FluxFiles\Log::warn(sprintf(
            "FluxFiles: the metadata index for disk '%s' is %.1f MB. Every list page reads it in full and every "
            . 'write rewrites it, so lists and uploads slow down as it grows. Switch to the database backend '
            . '(FLUXFILES_STORAGE_BACKEND=db, then php scripts/migrate-json-to-db.php) — see docs/design/DB-STORAGE-MIGRATION-DESIGN.md.',
            $disk,
            $bytes / 1048576
        ));
    }

    private function updateIndex(string $disk, string $key, array $data): void
    {
        $this->acquireIndexLock($disk);
        try {
            $index = $this->loadIndex($disk);
            $existing = $index[$key] ?? [];
            $index[$key] = array_merge($existing, [
                'title' => $data['title'] ?? $existing['title'] ?? null,
                'alt_text' => $data['alt_text'] ?? $existing['alt_text'] ?? null,
                'caption' => $data['caption'] ?? $existing['caption'] ?? null,
                'tags' => $data['tags'] ?? $existing['tags'] ?? null,
                'uploaded_by' => $data['uploaded_by'] ?? $existing['uploaded_by'] ?? null,
                'mime' => $data['mime'] ?? $existing['mime'] ?? null,
                'width' => $data['width'] ?? $existing['width'] ?? null,
                'height' => $data['height'] ?? $existing['height'] ?? null,
                // size + modified let search results sort by size/date, not just name.
                'size' => $data['size'] ?? $existing['size'] ?? null,
                'modified' => $data['modified'] ?? $existing['modified'] ?? null,
                // created is the immutable first-seen time (existing wins on re-save).
                'created' => $existing['created'] ?? $data['created'] ?? null,
            ]);
            $this->saveIndex($disk, $index);
        } finally {
            $this->releaseIndexLock($disk);
        }
    }

    private function removeFromIndex(string $disk, string $key): void
    {
        $this->acquireIndexLock($disk);
        try {
            $index = $this->loadIndex($disk);
            unset($index[$key]);
            $this->saveIndex($disk, $index);
        } finally {
            $this->releaseIndexLock($disk);
        }
    }

    /**
     * @return array<string, true> Set of directory keys.
     */
    private function loadDirsIndex(string $disk): array
    {
        if (isset($this->heldDirs[$disk])) {
            return $this->heldDirs[$disk];
        }
        $dirs = $this->readDirsIndex($disk);
        if ($this->holdsLock($disk)) {
            $this->heldDirs[$disk] = $dirs;
        }
        return $dirs;
    }

    /** @return array<string,?int> */
    private function readDirsIndex(string $disk): array
    {
        $data = $this->readJsonManifest($disk, self::DIRS_KEY);
        // The folder index only holds created times and empty-folder markers, so a
        // corrupt one with no backup is rebuilt by the next write rather than refused.
        if (!empty($this->corruptManifest[$disk . '|' . self::DIRS_KEY])) {
            $this->corruptManifest[$disk . '|' . self::DIRS_KEY] = false;
            $this->healedFromBak[$disk . '|' . self::DIRS_KEY] = true;
        }
        // Two on-disk shapes: legacy list of keys `["a","b"]`, and the current
        // map `{"a": <created ts|null>}`. Normalize to key => (?int created).
        // (A map whose first key is "0" is a list by index only: legacy lists hold strings.)
        $isList = array_is_list($data) && count(array_filter($data, 'is_string')) === count($data);
        $this->dirsLegacyShape[$disk] = $isList;
        $set = [];
        foreach ($data as $kk => $vv) {
            $k = $isList ? $vv : $kk;
            // json_decode() turns an all-digit folder name ("2024") into an int key.
            if (is_int($k)) $k = (string) $k;
            if (!is_string($k)) continue;
            $k = trim($k, '/');
            if ($k === '' || ReservedPaths::isReservedKey($k)) continue;
            $set[$k] = $isList ? null : (is_numeric($vv) ? (int) $vv : null);
        }
        return $set;
    }

    /**
     * @param array<string, true> $dirs
     */
    private function saveDirsIndex(string $disk, array $dirs): void
    {
        unset($this->dirsLegacyShape[$disk]);
        if ($this->holdsLock($disk)) {
            $this->heldDirs[$disk] = $dirs;
            $this->heldDirsDirty[$disk] = true;
            return;
        }
        $this->writeDirsIndex($disk, $dirs);
    }

    private function writeDirsIndex(string $disk, array $dirs): void
    {
        ksort($dirs, SORT_STRING);

        try {
            // Map shape `{dirKey: <created ts|null>}` so folder created dates persist.
            $this->writeManifest($disk, self::DIRS_KEY, (string) json_encode((object) $dirs, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
        } catch (\Throwable $e) {
            // Best effort (the folder index is a convenience), but say so.
            \FluxFiles\Log::warn("FluxFiles: could not write the folder index on disk '{$disk}' — " . $e->getMessage());
        }
    }

}
