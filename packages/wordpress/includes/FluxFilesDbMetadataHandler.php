<?php

defined('ABSPATH') || exit;

use FluxFiles\Db\MetadataRowLogic;
use FluxFiles\Db\MigrationImportInterface;
use FluxFiles\DiskManager;
use FluxFiles\MetadataRepositoryInterface;

/**
 * SQL-backed metadata store for the WordPress adapter
 * (fluxfiles_storage_backend option = 'db'), built directly on `$wpdb` — no
 * ORM, matching the design doc's explicit choice. Every method here is a
 * direct semantic port of \FluxFiles\Db\DbMetadataHandler (and, one level
 * further back, StorageMetadataHandler) — those classes are the reference
 * implementation for exact field names and edge-case behavior. WordPress is
 * always MySQL/MariaDB, so unlike core/Laravel there is no dialect branching.
 *
 * Every statement is a literal SQL string handed straight to $wpdb->prepare() at
 * its call site: table names go through %i (WordPress 6.2+), values through %s/%d.
 * A nullable column is bound as `IF(%d, NULL, %s)` (flag + value, see nul()/nulInt()),
 * because prepare() cannot be relied on to turn a PHP null into SQL NULL.
 */
class FluxFilesDbMetadataHandler implements MetadataRepositoryInterface, MigrationImportInterface
{
    // The storage-agnostic half (path predicates, row mapping, hold matching,
    // get(), trackParents(), audit-window shaping) is shared with core/Laravel.
    use MetadataRowLogic;

    private $wpdb;
    private DiskManager $diskManager;
    private string $tFileMeta;
    private string $tDirs;
    private string $tTrash;
    private string $tAudit;
    private string $tChainHead;
    private string $tHolds;

    public function __construct(DiskManager $diskManager)
    {
        global $wpdb;
        $this->wpdb = $wpdb;
        $this->diskManager = $diskManager;
        $this->tFileMeta = $wpdb->prefix . 'fluxfiles_file_metadata';
        $this->tDirs = $wpdb->prefix . 'fluxfiles_directories';
        $this->tTrash = $wpdb->prefix . 'fluxfiles_trash';
        $this->tAudit = $wpdb->prefix . 'fluxfiles_audit_log';
        $this->tChainHead = $wpdb->prefix . 'fluxfiles_audit_chain_head';
        $this->tHolds = $wpdb->prefix . 'fluxfiles_legal_holds';
    }

    /** Every method converts its disk with rowDisk(): BYOB rows are keyed by storage location. */
    protected function storageKeyedRows(): bool
    {
        return true;
    }

    /** Escape LIKE metacharacters in a bound value — never in the SQL string itself. */
    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    /** Bind pair for a nullable text column written as `IF(%d, NULL, %s)`. @return array{0:int,1:string} */
    private static function nul($value): array
    {
        return $value === null ? [1, ''] : [0, (string) $value];
    }

    /** Bind pair for a nullable integer column written as `IF(%d, NULL, %d)`. @return array{0:int,1:int} */
    private static function nulInt($value): array
    {
        return $value === null ? [1, 0] : [0, (int) $value];
    }

    private function fetchRow(string $disk, string $key): ?array
    {
        $db = $this->wpdb;
        $row = $db->get_row($db->prepare(
            'SELECT * FROM %i WHERE disk = %s AND path_hash = %s',
            $this->tFileMeta,
            $disk,
            $this->pathHash($key)
        ), ARRAY_A);
        return $row === null ? null : $row;
    }

    /**
     * Atomic upsert into file_metadata via ON DUPLICATE KEY UPDATE (disk, path_hash).
     *
     * @param array<string,mixed> $c every column of the row (file_hash only for 'full'/'hash')
     * @param string $mode 'full' = all columns incl. file_hash, 'nohash' = leave file_hash untouched, 'hash' = write only file_hash
     */
    private function upsertFileMetadata(array $c, string $mode): void
    {
        $db = $this->wpdb;
        if ($mode === 'nohash') {
            $db->query($db->prepare(
                'INSERT INTO %i (disk, owner, path, path_hash, title, alt_text, caption, tags, mime, size, width, height, created_at, modified_at)'
                . ' VALUES (%s, IF(%d, NULL, %s), %s, %s, IF(%d, NULL, %s), IF(%d, NULL, %s), IF(%d, NULL, %s), IF(%d, NULL, %s), IF(%d, NULL, %s),'
                . ' IF(%d, NULL, %d), IF(%d, NULL, %d), IF(%d, NULL, %d), IF(%d, NULL, %d), IF(%d, NULL, %d))'
                . ' ON DUPLICATE KEY UPDATE owner = VALUES(owner), title = VALUES(title), alt_text = VALUES(alt_text), caption = VALUES(caption),'
                . ' tags = VALUES(tags), mime = VALUES(mime), size = VALUES(size), width = VALUES(width), height = VALUES(height),'
                . ' created_at = VALUES(created_at), modified_at = VALUES(modified_at)',
                $this->tFileMeta,
                $c['disk'],
                ...self::nul($c['owner']),
                ...[$c['path'], $c['path_hash']],
                ...self::nul($c['title']),
                ...self::nul($c['alt_text']),
                ...self::nul($c['caption']),
                ...self::nul($c['tags']),
                ...self::nul($c['mime']),
                ...self::nulInt($c['size']),
                ...self::nulInt($c['width']),
                ...self::nulInt($c['height']),
                ...self::nulInt($c['created_at']),
                ...self::nulInt($c['modified_at'])
            ));
            return;
        }
        if ($mode === 'hash') {
            $db->query($db->prepare(
                'INSERT INTO %i (disk, owner, path, path_hash, title, alt_text, caption, tags, mime, size, width, height, created_at, modified_at, file_hash)'
                . ' VALUES (%s, IF(%d, NULL, %s), %s, %s, IF(%d, NULL, %s), IF(%d, NULL, %s), IF(%d, NULL, %s), IF(%d, NULL, %s), IF(%d, NULL, %s),'
                . ' IF(%d, NULL, %d), IF(%d, NULL, %d), IF(%d, NULL, %d), IF(%d, NULL, %d), IF(%d, NULL, %d), IF(%d, NULL, %s))'
                . ' ON DUPLICATE KEY UPDATE file_hash = VALUES(file_hash)',
                $this->tFileMeta,
                $c['disk'],
                ...self::nul($c['owner']),
                ...[$c['path'], $c['path_hash']],
                ...self::nul($c['title']),
                ...self::nul($c['alt_text']),
                ...self::nul($c['caption']),
                ...self::nul($c['tags']),
                ...self::nul($c['mime']),
                ...self::nulInt($c['size']),
                ...self::nulInt($c['width']),
                ...self::nulInt($c['height']),
                ...self::nulInt($c['created_at']),
                ...self::nulInt($c['modified_at']),
                ...self::nul($c['file_hash'])
            ));
            return;
        }
        $db->query($db->prepare(
            'INSERT INTO %i (disk, owner, path, path_hash, title, alt_text, caption, tags, mime, size, width, height, created_at, modified_at, file_hash)'
            . ' VALUES (%s, IF(%d, NULL, %s), %s, %s, IF(%d, NULL, %s), IF(%d, NULL, %s), IF(%d, NULL, %s), IF(%d, NULL, %s), IF(%d, NULL, %s),'
            . ' IF(%d, NULL, %d), IF(%d, NULL, %d), IF(%d, NULL, %d), IF(%d, NULL, %d), IF(%d, NULL, %d), IF(%d, NULL, %s))'
            . ' ON DUPLICATE KEY UPDATE owner = VALUES(owner), title = VALUES(title), alt_text = VALUES(alt_text), caption = VALUES(caption),'
            . ' tags = VALUES(tags), mime = VALUES(mime), size = VALUES(size), width = VALUES(width), height = VALUES(height),'
            . ' created_at = VALUES(created_at), modified_at = VALUES(modified_at), file_hash = VALUES(file_hash)',
            $this->tFileMeta,
            $c['disk'],
            ...self::nul($c['owner']),
            ...[$c['path'], $c['path_hash']],
            ...self::nul($c['title']),
            ...self::nul($c['alt_text']),
            ...self::nul($c['caption']),
            ...self::nul($c['tags']),
            ...self::nul($c['mime']),
            ...self::nulInt($c['size']),
            ...self::nulInt($c['width']),
            ...self::nulInt($c['height']),
            ...self::nulInt($c['created_at']),
            ...self::nulInt($c['modified_at']),
            ...self::nul($c['file_hash'])
        ));
    }

    // ---------------------------------------------------------------------
    // File metadata
    // ---------------------------------------------------------------------

    public function save(string $disk, string $key, array $data): void
    {
        $disk = $this->rowDisk($disk);
        $existing = $this->fetchRow($disk, $key);
        $ex = $existing ?? [];

        $title    = $data['title'] ?? ($ex['title'] ?? '');
        $altText  = $data['alt_text'] ?? ($ex['alt_text'] ?? '');
        $caption  = $data['caption'] ?? ($ex['caption'] ?? '');
        $tags     = $data['tags'] ?? ($ex['tags'] ?? '');
        $owner    = $data['uploaded_by'] ?? ($ex['owner'] ?? null);
        $mime     = $data['mime'] ?? ($ex['mime'] ?? null);
        $size     = $data['size'] ?? ($ex['size'] ?? null);
        $width    = $data['width'] ?? ($ex['width'] ?? null);
        $height   = $data['height'] ?? ($ex['height'] ?? null);
        $modified = $data['modified'] ?? ($ex['modified_at'] ?? null);
        $created  = ($ex['created_at'] ?? null) ?? ($data['created'] ?? null);

        $insertCols = [
            'disk' => $disk, 'owner' => $owner, 'path' => $key, 'path_hash' => $this->pathHash($key),
            'title' => $title, 'alt_text' => $altText, 'caption' => $caption, 'tags' => $tags,
            'mime' => $mime, 'size' => $size, 'width' => $width, 'height' => $height,
            'created_at' => $created, 'modified_at' => $modified,
        ];

        $this->upsertFileMetadata($insertCols, 'nohash');
    }

    public function indexFile(string $disk, string $key, array $data, bool $overwrite = false): bool
    {
        $disk = $this->rowDisk($disk);
        $existing = $this->fetchRow($disk, $key);
        if (!$overwrite && $existing !== null) {
            return false;
        }
        $ex = $existing ?? [];

        $title    = $data['title'] ?? ($ex['title'] ?? null);
        $altText  = $data['alt_text'] ?? ($ex['alt_text'] ?? null);
        $caption  = $data['caption'] ?? ($ex['caption'] ?? null);
        $tags     = $data['tags'] ?? ($ex['tags'] ?? null);
        $owner    = $data['uploaded_by'] ?? ($ex['owner'] ?? null);
        $mime     = $data['mime'] ?? ($ex['mime'] ?? null);
        $width    = $data['width'] ?? ($ex['width'] ?? null);
        $height   = $data['height'] ?? ($ex['height'] ?? null);
        $size     = $data['size'] ?? ($ex['size'] ?? null);
        $modified = $data['modified'] ?? ($ex['modified_at'] ?? null);
        $created  = ($ex['created_at'] ?? null) ?? ($data['created'] ?? null);
        $fileHash = isset($data['file_hash']) ? $data['file_hash'] : ($ex['file_hash'] ?? null);

        $insertCols = [
            'disk' => $disk, 'owner' => $owner, 'path' => $key, 'path_hash' => $this->pathHash($key),
            'title' => $title, 'alt_text' => $altText, 'caption' => $caption, 'tags' => $tags,
            'mime' => $mime, 'size' => $size, 'width' => $width, 'height' => $height,
            'created_at' => $created, 'modified_at' => $modified, 'file_hash' => $fileHash,
        ];

        $this->upsertFileMetadata($insertCols, 'full');
        return true;
    }

    /**
     * Carry the whole index row (owner, mime/size/dims, created/modified, hash and
     * the exact null-vs-"" of the text columns) after a rename/move/copy. Called by
     * core's FileManager::copyMetadata() when present; no-op without a source row.
     * (No S3 breadcrumb here — this adapter has none; $objectMoved is accepted for
     * signature parity with core's DB handler.) A COPY keeps the destination's owner
     * (as save() just decided); a MOVE ($objectMoved) carries the source's, so a
     * leftover destination row never decides. $fresh (a copy) stamps created/modified now.
     */
    public function copyIndexEntry(string $srcDisk, string $srcKey, string $dstDisk, string $dstKey, bool $objectMoved = false, bool $fresh = false): void
    {
        $srcDisk = $this->rowDisk($srcDisk);
        $dstDisk = $this->rowDisk($dstDisk);
        $src = $this->fetchRow($srcDisk, $srcKey);
        if ($src === null) {
            return;
        }
        $dst = $this->fetchRow($dstDisk, $dstKey);
        $now = time();
        $insertCols = [
            'disk' => $dstDisk, 'owner' => $dst !== null && !$objectMoved ? $dst['owner'] : $src['owner'], 'path' => $dstKey, 'path_hash' => $this->pathHash($dstKey),
            'title' => $src['title'], 'alt_text' => $src['alt_text'], 'caption' => $src['caption'], 'tags' => $src['tags'],
            'mime' => $src['mime'], 'size' => $src['size'], 'width' => $src['width'], 'height' => $src['height'],
            'created_at' => $fresh ? $now : $src['created_at'], 'modified_at' => $fresh ? $now : $src['modified_at'], 'file_hash' => $src['file_hash'],
        ];

        $this->upsertFileMetadata($insertCols, 'full');
    }

    public function delete(string $disk, string $key): void
    {
        $disk = $this->rowDisk($disk);
        $db = $this->wpdb;
        $db->query($db->prepare(
            'DELETE FROM %i WHERE disk = %s AND path_hash = %s',
            $this->tFileMeta,
            $disk,
            $this->pathHash($key)
        ));
    }

    public function deleteChildren(string $disk, string $prefix): int
    {
        $disk = $this->rowDisk($disk);
        $like = $this->escapeLike($prefix) . '/%';
        $db = $this->wpdb;
        return (int) $db->query($db->prepare(
            'DELETE FROM %i WHERE disk = %s AND (CAST(path AS BINARY) = CAST(%s AS BINARY) OR (path LIKE %s ESCAPE \'\\\\\''
            . ' AND CAST(LEFT(path, %d) AS BINARY) = CAST(%s AS BINARY)))',
            $this->tFileMeta,
            $disk,
            $prefix,
            $like,
            mb_strlen($prefix . '/', 'UTF-8'),
            $prefix . '/'
        ));
    }

    public function renameChildren(string $disk, string $oldPrefix, string $newPrefix): int
    {
        $disk = $this->rowDisk($disk);
        $like = $this->escapeLike($oldPrefix) . '/%';
        $db = $this->wpdb;
        $candidates = $db->get_results($db->prepare(
            'SELECT id, path FROM %i WHERE disk = %s AND (path = %s OR path LIKE %s ESCAPE \'\\\\\')',
            $this->tFileMeta,
            $disk,
            $oldPrefix,
            $like
        ), ARRAY_A) ?: [];

        $matches = [];
        foreach ($candidates as $row) {
            $k = $row['path'];
            if ($k === $oldPrefix || strpos($k, $oldPrefix . '/') === 0) {
                $matches[] = $row;
            }
        }
        if ($matches === []) {
            return 0;
        }

        $this->wpdb->query('START TRANSACTION');
        try {
            foreach ($matches as $row) {
                $newKey = $newPrefix . substr($row['path'], strlen($oldPrefix));
                $newHash = $this->pathHash($newKey);
                // Source wins on collision: clear whatever's already at the destination.
                $db->query($db->prepare(
                    'DELETE FROM %i WHERE disk = %s AND path_hash = %s',
                    $this->tFileMeta,
                    $disk,
                    $newHash
                ));
                $db->query($db->prepare(
                    'UPDATE %i SET path = %s, path_hash = %s WHERE id = %d',
                    $this->tFileMeta,
                    $newKey,
                    $newHash,
                    (int) $row['id']
                ));
            }
            $this->wpdb->query('COMMIT');
        } catch (\Throwable $e) {
            $this->wpdb->query('ROLLBACK');
            throw $e;
        }

        return count($matches);
    }

    public function getBulk(string $disk, array $keys): array
    {
        $disk = $this->rowDisk($disk);
        $result = [];
        foreach ($keys as $key) {
            $result[$key] = null;
        }
        // One IN (...) query per chunk of keys instead of a SELECT per key.
        $byHash = [];
        foreach (array_keys($result) as $key) {
            $byHash[$this->pathHash((string) $key)][] = $key;
        }
        // A literal IN (...) of 128 slots; the last chunk is padded by repeating its first hash.
        $db = $this->wpdb;
        foreach (array_chunk(array_keys($byHash), 128) as $hashes) {
            $hashes = array_pad($hashes, 128, $hashes[0]);
            $rows = $db->get_results($db->prepare(
                'SELECT * FROM %i WHERE disk = %s AND path_hash IN (%s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s, %s)',
                $this->tFileMeta,
                $disk,
                ...$hashes
            ), ARRAY_A) ?: [];
            foreach ($rows as $row) {
                $row = (array) $row;
                foreach ($byHash[$row['path_hash']] ?? [] as $key) {
                    $result[$key] = [
                        'title'       => $row['title'],
                        'alt_text'    => $row['alt_text'],
                        'caption'     => $row['caption'],
                        'tags'        => $row['tags'],
                        'uploaded_by' => $row['owner'],
                        'mime'        => $row['mime'],
                        'width'       => $row['width'],
                        'height'      => $row['height'],
                        'size'        => $row['size'],
                        'modified'    => $row['modified_at'],
                        'created'     => $row['created_at'],
                    ];
                }
            }
        }
        return $result;
    }

    public function search(string $disk, string $query, int $limit = 50, string $pathPrefix = '', bool $includeHidden = false): array
    {
        $disk = $this->rowDisk($disk);
        $prefix = trim($pathPrefix, '/');
        $cap = max($limit * 20, 500);
        $likeQ = '%' . $this->escapeLike($query) . '%';

        // %d = 0 switches the optional path-prefix scope off (same single literal either way).
        $db = $this->wpdb;
        $rows = $db->get_results($db->prepare(
            'SELECT * FROM %i WHERE disk = %s AND (%d = 0 OR CAST(path AS BINARY) = CAST(%s AS BINARY) OR (path LIKE %s ESCAPE \'\\\\\''
            . ' AND CAST(LEFT(path, %d) AS BINARY) = CAST(%s AS BINARY)))'
            . ' AND (LOWER(path) LIKE LOWER(%s) ESCAPE \'\\\\\' OR LOWER(title) LIKE LOWER(%s) ESCAPE \'\\\\\''
            . ' OR LOWER(alt_text) LIKE LOWER(%s) ESCAPE \'\\\\\' OR LOWER(caption) LIKE LOWER(%s) ESCAPE \'\\\\\''
            . ' OR LOWER(tags) LIKE LOWER(%s) ESCAPE \'\\\\\') ORDER BY id ASC LIMIT %d',
            $this->tFileMeta,
            $disk,
            $prefix === '' ? 0 : 1,
            $prefix,
            $this->escapeLike($prefix) . '/%',
            mb_strlen($prefix . '/', 'UTF-8'),
            $prefix . '/',
            $likeQ,
            $likeQ,
            $likeQ,
            $likeQ,
            $likeQ,
            $cap
        ), ARRAY_A) ?: [];

        $results = [];
        $diskConfig = $this->diskManager->config($this->publicDisk($disk));
        foreach ($rows as $row) {
            $fileKey = $row['path'];
            if ($this->isReservedPath($fileKey) || \FluxFiles\FileManager::isGuardKey($diskConfig, $fileKey)) {
                continue;
            }
            if (!$includeHidden && $this->isHiddenPath($fileKey)) {
                continue;
            }
            $out = [
                'file_key'    => $fileKey,
                'title'       => $row['title'],
                'alt_text'    => $row['alt_text'],
                'caption'     => $row['caption'],
                'tags'        => $row['tags'],
                'uploaded_by' => $row['owner'],
                'mime'        => $row['mime'],
                'width'       => $row['width'],
                'height'      => $row['height'],
                'size'        => $row['size'],
                'modified'    => $row['modified_at'],
                'created'     => $row['created_at'],
            ];
            $out['title_hl']   = $this->highlight($out['title'] ?? '', $query);
            $out['alt_hl']     = $this->highlight($out['alt_text'] ?? '', $query);
            $out['caption_hl'] = $this->highlight($out['caption'] ?? '', $query);
            $out['tags_hl']    = $this->highlight($out['tags'] ?? '', $query);
            $results[] = $out;
            if (count($results) >= $limit) {
                break;
            }
        }
        return $results;
    }

    public function saveHash(string $disk, string $key, string $hash): void
    {
        $disk = $this->rowDisk($disk);
        $pathHash = $this->pathHash($key);
        $insertCols = [
            'disk' => $disk, 'owner' => null, 'path' => $key, 'path_hash' => $pathHash,
            'title' => null, 'alt_text' => null, 'caption' => null, 'tags' => null,
            'mime' => null, 'size' => null, 'width' => null, 'height' => null,
            'created_at' => null, 'modified_at' => null, 'file_hash' => $hash,
        ];
        $this->upsertFileMetadata($insertCols, 'hash');
    }

    public function findByHash(string $disk, string $hash, string $pathPrefix = '', ?string $ownerUserId = null): ?array
    {
        $disk = $this->rowDisk($disk);
        $prefix = trim($pathPrefix, '/');
        $db = $this->wpdb;
        $rows = $db->get_results($db->prepare(
            'SELECT * FROM %i WHERE disk = %s AND file_hash = %s ORDER BY id ASC',
            $this->tFileMeta,
            $disk,
            $hash
        ), ARRAY_A) ?: [];

        foreach ($rows as $row) {
            $fileKey = $row['path'];
            if (str_starts_with($fileKey, '_fluxfiles/')
                || str_starts_with($fileKey, '_variants/')
                || str_contains($fileKey, '/_fluxfiles/')
                || str_contains($fileKey, '/_variants/')) {
                continue;
            }
            if ($prefix !== '' && $fileKey !== $prefix && strpos($fileKey, $prefix . '/') !== 0) {
                continue;
            }
            if ($ownerUserId !== null) {
                $owner = $row['owner'];
                if ($owner !== null && $owner !== $ownerUserId) {
                    continue;
                }
            }
            $out = ['file_key' => $fileKey];
            foreach (['title', 'alt_text', 'caption', 'tags'] as $k) {
                if (isset($row[$k])) {
                    $out[$k] = $row[$k];
                }
            }
            return $out;
        }
        return null;
    }

    // ---------------------------------------------------------------------
    // Directory index (folder search)
    // ---------------------------------------------------------------------

    public function trackDir(string $disk, string $dirKey): void
    {
        $disk = $this->rowDisk($disk);
        $dirKey = trim($dirKey, '/');
        if ($dirKey === '' || $dirKey === '.' || $this->isReservedPath($dirKey)) {
            return;
        }
        $hash = $this->pathHash($dirKey);
        $db = $this->wpdb;
        $exists = $db->get_var($db->prepare(
            'SELECT 1 FROM %i WHERE disk = %s AND path_hash = %s',
            $this->tDirs,
            $disk,
            $hash
        ));
        if ($exists !== null) {
            return;
        }
        $db->query($db->prepare(
            'INSERT INTO %i (disk, path, path_hash, created_at) VALUES (%s, %s, %s, %d)',
            $this->tDirs,
            $disk,
            $dirKey,
            $hash,
            time()
        ));
    }

    public function dirsCreated(string $disk): array
    {
        $disk = $this->rowDisk($disk);
        $db = $this->wpdb;
        $rows = $db->get_results($db->prepare('SELECT path, created_at FROM %i WHERE disk = %s', $this->tDirs, $disk), ARRAY_A) ?: [];
        $out = [];
        foreach ($rows as $row) {
            $out[$row['path']] = $row['created_at'] !== null ? (int) $row['created_at'] : null;
        }
        return $out;
    }

    public function insertDirectoriesPreservingTimestamp(string $disk, array $dirs): int
    {
        $disk = $this->rowDisk($disk);
        $inserted = 0;
        $db = $this->wpdb;
        foreach ($dirs as $path => $createdAt) {
            $path = trim((string) $path, '/');
            if ($path === '' || $path === '.' || $this->isReservedPath($path)) {
                continue;
            }
            $affected = (int) $db->query($db->prepare(
                'INSERT IGNORE INTO %i (disk, path, path_hash, created_at) VALUES (%s, %s, %s, %d)',
                $this->tDirs,
                $disk,
                $path,
                $this->pathHash($path),
                $createdAt
            ));
            $inserted += $affected;
        }
        return $inserted;
    }

    public function renameDirPrefix(string $disk, string $oldPrefix, string $newPrefix): int
    {
        $disk = $this->rowDisk($disk);
        $oldPrefix = trim($oldPrefix, '/');
        $newPrefix = trim($newPrefix, '/');
        if ($oldPrefix === '' || $oldPrefix === '_fluxfiles') {
            return 0;
        }

        $like = $this->escapeLike($oldPrefix) . '/%';
        $db = $this->wpdb;
        $candidates = $db->get_results($db->prepare(
            'SELECT path, path_hash FROM %i WHERE disk = %s AND (path = %s OR path LIKE %s ESCAPE \'\\\\\')',
            $this->tDirs,
            $disk,
            $oldPrefix,
            $like
        ), ARRAY_A) ?: [];

        $matches = [];
        foreach ($candidates as $row) {
            $k = $row['path'];
            if ($k === $oldPrefix || str_starts_with($k, $oldPrefix . '/')) {
                $matches[] = $row;
            }
        }
        if ($matches === []) {
            return 0;
        }

        $this->wpdb->query('START TRANSACTION');
        try {
            foreach ($matches as $row) {
                $newKey = $newPrefix . substr($row['path'], strlen($oldPrefix));
                $newHash = $this->pathHash($newKey);
                $db->query($db->prepare(
                    'DELETE FROM %i WHERE disk = %s AND path_hash = %s',
                    $this->tDirs,
                    $disk,
                    $row['path_hash']
                ));
                // Destination-existing wins on collision (matches the JSON backend's
                // `$dirs + $updated` array-union semantics — left operand wins).
                $existsAtDest = $db->get_var($db->prepare(
                    'SELECT 1 FROM %i WHERE disk = %s AND path_hash = %s',
                    $this->tDirs,
                    $disk,
                    $newHash
                ));
                if ($existsAtDest === null) {
                    $db->query($db->prepare(
                        'INSERT INTO %i (disk, path, path_hash, created_at) VALUES (%s, %s, %s, %d)',
                        $this->tDirs,
                        $disk,
                        $newKey,
                        $newHash,
                        time()
                    ));
                }
            }
            $this->wpdb->query('COMMIT');
        } catch (\Throwable $e) {
            $this->wpdb->query('ROLLBACK');
            throw $e;
        }

        return count($matches);
    }

    public function deleteDirPrefix(string $disk, string $prefix): int
    {
        $disk = $this->rowDisk($disk);
        $prefix = trim($prefix, '/');
        if ($prefix === '' || $prefix === '_fluxfiles') {
            return 0;
        }
        $like = $this->escapeLike($prefix) . '/%';
        $db = $this->wpdb;
        return (int) $db->query($db->prepare(
            'DELETE FROM %i WHERE disk = %s AND (CAST(path AS BINARY) = CAST(%s AS BINARY) OR (path LIKE %s ESCAPE \'\\\\\''
            . ' AND CAST(LEFT(path, %d) AS BINARY) = CAST(%s AS BINARY)))',
            $this->tDirs,
            $disk,
            $prefix,
            $like,
            mb_strlen($prefix . '/', 'UTF-8'),
            $prefix . '/'
        ));
    }

    public function searchFolders(string $disk, string $query, int $limit = 50, string $pathPrefix = '', bool $includeHidden = false): array
    {
        $disk = $this->rowDisk($disk);
        $prefix = trim($pathPrefix, '/');
        $cap = max($limit * 20, 500);
        $likeQ = '%' . $this->escapeLike($query) . '%';

        $db = $this->wpdb;
        $rows = $db->get_results($db->prepare(
            'SELECT path, created_at FROM %i WHERE disk = %s AND (%d = 0 OR CAST(path AS BINARY) = CAST(%s AS BINARY) OR (path LIKE %s ESCAPE \'\\\\\''
            . ' AND CAST(LEFT(path, %d) AS BINARY) = CAST(%s AS BINARY)))'
            . ' AND LOWER(path) LIKE LOWER(%s) ESCAPE \'\\\\\' ORDER BY path ASC LIMIT %d',
            $this->tDirs,
            $disk,
            $prefix === '' ? 0 : 1,
            $prefix,
            $this->escapeLike($prefix) . '/%',
            mb_strlen($prefix . '/', 'UTF-8'),
            $prefix . '/',
            $likeQ,
            $cap
        ), ARRAY_A) ?: [];

        $results = [];
        foreach ($rows as $row) {
            $dirKey = $row['path'];
            if ($this->isReservedPath($dirKey)) {
                continue;
            }
            if (!$includeHidden && $this->isHiddenPath($dirKey)) {
                continue;
            }
            $results[] = [
                'dir_key' => $dirKey,
                'name'    => basename($dirKey),
                'created' => $row['created_at'] !== null ? (int) $row['created_at'] : null,
            ];
            if (count($results) >= $limit) {
                break;
            }
        }
        return $results;
    }

    // ---------------------------------------------------------------------
    // Audit log
    // ---------------------------------------------------------------------

    public function readAudit(string $disk, ?string $userId = null): array
    {
        $disk = $this->rowDisk($disk);
        return $this->readAuditWindow($disk, null, null, $userId);
    }

    /**
     * readAudit() narrowed in SQL (a page of /audit, a fixity window) — same
     * contract as Db\DbMetadataHandler::readAuditWindow(); the row mapping comes
     * from MetadataRowLogic, the SQL is written out here as literals.
     *
     * @param ?int $since Only rows with created_at >= $since.
     * @param ?int $limit Only the NEWEST $limit matching rows (still oldest-first).
     */
    public function readAuditWindow(string $disk, ?int $since = null, ?int $limit = null, ?string $userId = null): array
    {
        $disk = $this->rowDisk($disk);
        $db = $this->wpdb;
        $byUser = $userId === null ? 0 : 1;
        $bySince = $since === null ? 0 : 1;
        if ($limit !== null) {
            // The newest $limit rows; auditWindowEntries() restores chronological order.
            $rows = $db->get_results($db->prepare(
                'SELECT * FROM %i WHERE disk = %s AND (%d = 0 OR owner = %s) AND (%d = 0 OR created_at >= %d) ORDER BY id DESC LIMIT %d',
                $this->tAudit,
                $disk,
                $byUser,
                (string) $userId,
                $bySince,
                (int) $since,
                max(0, $limit)
            ), ARRAY_A) ?: [];
        } else {
            $rows = $db->get_results($db->prepare(
                'SELECT * FROM %i WHERE disk = %s AND (%d = 0 OR owner = %s) AND (%d = 0 OR created_at >= %d) ORDER BY id ASC',
                $this->tAudit,
                $disk,
                $byUser,
                (string) $userId,
                $bySince,
                (int) $since
            ), ARRAY_A) ?: [];
        }
        return $this->auditWindowEntries($rows, $disk, $limit);
    }

    public function audit(string $disk, string $action, array $context = []): void
    {
        $disk = $this->rowDisk($disk);
        $cols = [
            'disk' => $disk,
            'owner' => $context['user_id'] ?? null,
            'action' => $action,
            'file_key' => $context['file_key'] ?? null,
            'ip' => $context['ip'] ?? null,
            'user_agent' => $context['user_agent'] ?? null,
            'detail' => $context['detail'] ?? null,
            'created_at' => time(),
        ];
        $key = \FluxFiles\AuditChain::key();
        if ($key === null) {
            try {
                $db = $this->wpdb;
                $db->query($db->prepare(
                    'INSERT INTO %i (disk, owner, action, file_key, ip, user_agent, detail, created_at)'
                    . ' VALUES (%s, IF(%d, NULL, %s), %s, IF(%d, NULL, %s), IF(%d, NULL, %s), IF(%d, NULL, %s), IF(%d, NULL, %s), %d)',
                    $this->tAudit,
                    $disk,
                    ...self::nul($cols['owner']),
                    ...[$action],
                    ...self::nul($cols['file_key']),
                    ...self::nul($cols['ip']),
                    ...self::nul($cols['user_agent']),
                    ...self::nul($cols['detail']),
                    ...[$cols['created_at']]
                ));
            } catch (\Throwable $e) {
                // Silent fail — matches StorageMetadataHandler::audit()'s best-effort contract.
            }
            return;
        }
        // Tamper-evident chain (core's DbMetadataHandler::audit() twin): advance the
        // per-disk head under a row lock so concurrent writers can't fork it.
        $entry = [
            'ts' => $cols['created_at'], 'action' => $action, 'user_id' => $cols['owner'],
            'file_key' => $cols['file_key'], 'ip' => $cols['ip'],
            'user_agent' => $cols['user_agent'], 'detail' => $cols['detail'],
        ];
        $db = $this->wpdb;
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $db->query('START TRANSACTION');
            try {
                $prev = $db->get_var($db->prepare('SELECT head_hash FROM %i WHERE disk = %s FOR UPDATE', $this->tChainHead, $disk));
                $haveHead = $prev !== null;
                if (!$haveHead) {
                    $prev = $db->get_var($db->prepare(
                        'SELECT entry_hash FROM %i WHERE disk = %s AND entry_hash IS NOT NULL ORDER BY id DESC LIMIT 1',
                        $this->tAudit,
                        $disk
                    ));
                }
                $prev = is_string($prev) ? $prev : '';
                $hash = \FluxFiles\AuditChain::hash($key, $prev, $entry);
                $inserted = $db->query($db->prepare(
                    'INSERT INTO %i (disk, owner, action, file_key, ip, user_agent, detail, created_at, prev_hash, entry_hash)'
                    . ' VALUES (%s, IF(%d, NULL, %s), %s, IF(%d, NULL, %s), IF(%d, NULL, %s), IF(%d, NULL, %s), IF(%d, NULL, %s), %d, %s, %s)',
                    $this->tAudit,
                    $disk,
                    ...self::nul($cols['owner']),
                    ...[$action],
                    ...self::nul($cols['file_key']),
                    ...self::nul($cols['ip']),
                    ...self::nul($cols['user_agent']),
                    ...self::nul($cols['detail']),
                    ...[$cols['created_at'], $prev, $hash]
                ));
                if ($inserted === false) {
                    throw new \RuntimeException('audit insert failed');
                }
                $ok = $haveHead
                    ? $db->query($db->prepare('UPDATE %i SET head_hash = %s WHERE disk = %s', $this->tChainHead, $hash, $disk))
                    : $db->query($db->prepare('INSERT INTO %i (disk, head_hash) VALUES (%s, %s)', $this->tChainHead, $disk, $hash));
                if ($ok === false) {
                    throw new \RuntimeException('audit chain head update failed');
                }
                $db->query('COMMIT');
                return;
            } catch (\Throwable $e) {
                $db->query('ROLLBACK');
            }
        }
    }

    public function purgeAuditBefore(string $disk, int $beforeTs): array
    {
        $disk = $this->rowDisk($disk);
        $db = $this->wpdb;
        $affected = (int) $db->query($db->prepare('DELETE FROM %i WHERE disk = %s AND created_at < %d', $this->tAudit, $disk, $beforeTs));
        return ['archives_deleted' => 0, 'live_lines_removed' => $affected];
    }

    public function insertAuditEntries(string $disk, array $entries): int
    {
        $disk = $this->rowDisk($disk);
        $inserted = 0;
        $db = $this->wpdb;
        foreach ($entries as $entry) {
            $detail = $entry['detail'] ?? null;
            if ($detail !== null && !is_scalar($detail)) {
                $detail = json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
            $affected = (int) $db->query($db->prepare(
                'INSERT IGNORE INTO %i (disk, owner, action, file_key, ip, user_agent, detail, created_at, content_hash, prev_hash, entry_hash)'
                . ' VALUES (%s, IF(%d, NULL, %s), %s, IF(%d, NULL, %s), IF(%d, NULL, %s), IF(%d, NULL, %s), IF(%d, NULL, %s), %d, %s, IF(%d, NULL, %s), IF(%d, NULL, %s))',
                $this->tAudit,
                $disk,
                ...self::nul($entry['user_id'] ?? null),
                ...[(string) $entry['action']],
                ...self::nul($entry['file_key'] ?? null),
                ...self::nul($entry['ip'] ?? null),
                ...self::nul($entry['user_agent'] ?? null),
                ...self::nul($detail),
                ...[(int) $entry['created_at'], (string) $entry['content_hash']],
                ...self::nul($entry['prev_hash'] ?? null),
                ...self::nul($entry['entry_hash'] ?? null)
            ));
            $inserted += $affected;
        }
        return $inserted;
    }

    public function existingAuditContentHashes(string $disk, array $contentHashes): array
    {
        $disk = $this->rowDisk($disk);
        if ($contentHashes === []) {
            return [];
        }
        // One indexed lookup per hash (a literal statement; this only runs on an audit import).
        $db = $this->wpdb;
        $found = [];
        foreach ($contentHashes as $hash) {
            $got = $db->get_var($db->prepare(
                'SELECT content_hash FROM %i WHERE disk = %s AND content_hash = %s',
                $this->tAudit,
                $disk,
                (string) $hash
            ));
            if ($got !== null) {
                $found[] = $got;
            }
        }
        return $found;
    }

    // ---------------------------------------------------------------------
    // Trash index (soft-delete)
    // ---------------------------------------------------------------------

    public function allTrash(string $disk): array
    {
        $disk = $this->rowDisk($disk);
        $db = $this->wpdb;
        $rows = $db->get_results($db->prepare('SELECT * FROM %i WHERE disk = %s', $this->tTrash, $disk), ARRAY_A) ?: [];
        $out = [];
        foreach ($rows as $row) {
            $out[$row['id']] = $this->rowToTrashEntry($row);
        }
        return $out;
    }

    public function getTrash(string $disk, string $id): ?array
    {
        $disk = $this->rowDisk($disk);
        $db = $this->wpdb;
        $row = $db->get_row($db->prepare('SELECT * FROM %i WHERE disk = %s AND id = %s', $this->tTrash, $disk, $id), ARRAY_A);
        return $row === null ? null : $this->rowToTrashEntry($row);
    }

    public function addTrash(string $disk, string $id, array $entry): void
    {
        $disk = $this->rowDisk($disk);
        $json = static fn ($v): string => (string) json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $db = $this->wpdb;
        $db->query($db->prepare(
            'INSERT INTO %i (disk, id, owner, original_key, basename, is_dir, size, deleted_at, variants, meta, files, dirs)'
            . ' VALUES (%s, %s, IF(%d, NULL, %s), %s, IF(%d, NULL, %s), %d, IF(%d, NULL, %d), IF(%d, NULL, %d), %s, %s, %s, %s)'
            . ' ON DUPLICATE KEY UPDATE owner = VALUES(owner), original_key = VALUES(original_key), basename = VALUES(basename),'
            . ' is_dir = VALUES(is_dir), size = VALUES(size), deleted_at = VALUES(deleted_at), variants = VALUES(variants),'
            . ' meta = VALUES(meta), files = VALUES(files), dirs = VALUES(dirs)',
            $this->tTrash,
            $disk,
            $id,
            ...self::nul($entry['deleted_by'] ?? null),
            ...[(string) ($entry['original_key'] ?? '')],
            ...self::nul($entry['basename'] ?? null),
            ...[!empty($entry['is_dir']) ? 1 : 0],
            ...self::nulInt($entry['size'] ?? null),
            ...self::nulInt($entry['deleted_at'] ?? null),
            ...[$json($entry['variants'] ?? []), $json($entry['meta'] ?? []), $json($entry['files'] ?? []), $json($entry['dirs'] ?? [])]
        ));
    }

    public function removeTrash(string $disk, string $id): void
    {
        $disk = $this->rowDisk($disk);
        $db = $this->wpdb;
        $db->query($db->prepare('DELETE FROM %i WHERE disk = %s AND id = %s', $this->tTrash, $disk, $id));
    }

    // ---------------------------------------------------------------------
    // Legal hold (retention) — direct port of FluxFiles\Db\DbMetadataHandler's
    // legal_holds table, same field shape. Free/core storage primitives;
    // enforcement lives in FileManager::assertNoActiveHold(), not here.
    // ---------------------------------------------------------------------

    public function allHolds(string $disk): array
    {
        $disk = $this->rowDisk($disk);
        $db = $this->wpdb;
        $rows = $db->get_results($db->prepare('SELECT * FROM %i WHERE disk = %s', $this->tHolds, $disk), ARRAY_A) ?: [];
        $out = [];
        foreach ($rows as $row) {
            $out[$row['id']] = $this->rowToHoldEntry($row);
        }
        return $out;
    }

    public function getHold(string $disk, string $id): ?array
    {
        $disk = $this->rowDisk($disk);
        $db = $this->wpdb;
        $row = $db->get_row($db->prepare('SELECT * FROM %i WHERE disk = %s AND id = %s', $this->tHolds, $disk, $id), ARRAY_A);
        return $row === null ? null : $this->rowToHoldEntry($row);
    }

    public function addHold(string $disk, string $id, array $entry): void
    {
        $disk = $this->rowDisk($disk);
        // The placing token's scope (a narrower token may not release the hold).
        // Schema 1.4.0 adds the column via dbDelta on the next admin page load; a
        // hold placed before that is still written, just without the scope.
        if (array_key_exists('placed_by_scope', $entry) && $this->upsertHold($disk, $id, $entry, true) !== false) {
            return;
        }
        $this->upsertHold($disk, $id, $entry, false);
    }

    /** @param array<string,mixed> $entry @return int|bool */
    private function upsertHold(string $disk, string $id, array $entry, bool $withScope)
    {
        $db = $this->wpdb;
        $isDir = !empty($entry['is_dir']) ? 1 : 0;
        if ($withScope) {
            return $db->query($db->prepare(
                'INSERT INTO %i (disk, id, path, is_dir, reason, placed_by, placed_at, released_at, released_by, release_reason, placed_by_scope)'
                . ' VALUES (%s, %s, %s, %d, IF(%d, NULL, %s), IF(%d, NULL, %s), IF(%d, NULL, %d), IF(%d, NULL, %d), IF(%d, NULL, %s), IF(%d, NULL, %s), IF(%d, NULL, %s))'
                . ' ON DUPLICATE KEY UPDATE path = VALUES(path), is_dir = VALUES(is_dir), reason = VALUES(reason), placed_by = VALUES(placed_by),'
                . ' placed_at = VALUES(placed_at), released_at = VALUES(released_at), released_by = VALUES(released_by),'
                . ' release_reason = VALUES(release_reason), placed_by_scope = VALUES(placed_by_scope)',
                $this->tHolds,
                $disk,
                $id,
                (string) ($entry['path'] ?? ''),
                $isDir,
                ...self::nul($entry['reason'] ?? null),
                ...self::nul($entry['placed_by'] ?? null),
                ...self::nulInt($entry['placed_at'] ?? null),
                ...self::nulInt($entry['released_at'] ?? null),
                ...self::nul($entry['released_by'] ?? null),
                ...self::nul($entry['release_reason'] ?? null),
                ...self::nul($entry['placed_by_scope'] ?? null)
            ));
        }
        return $db->query($db->prepare(
            'INSERT INTO %i (disk, id, path, is_dir, reason, placed_by, placed_at, released_at, released_by, release_reason)'
            . ' VALUES (%s, %s, %s, %d, IF(%d, NULL, %s), IF(%d, NULL, %s), IF(%d, NULL, %d), IF(%d, NULL, %d), IF(%d, NULL, %s), IF(%d, NULL, %s))'
            . ' ON DUPLICATE KEY UPDATE path = VALUES(path), is_dir = VALUES(is_dir), reason = VALUES(reason), placed_by = VALUES(placed_by),'
            . ' placed_at = VALUES(placed_at), released_at = VALUES(released_at), released_by = VALUES(released_by),'
            . ' release_reason = VALUES(release_reason)',
            $this->tHolds,
            $disk,
            $id,
            (string) ($entry['path'] ?? ''),
            $isDir,
            ...self::nul($entry['reason'] ?? null),
            ...self::nul($entry['placed_by'] ?? null),
            ...self::nulInt($entry['placed_at'] ?? null),
            ...self::nulInt($entry['released_at'] ?? null),
            ...self::nul($entry['released_by'] ?? null),
            ...self::nul($entry['release_reason'] ?? null)
        ));
    }

    public function countActiveHolds(string $disk): int
    {
        $disk = $this->rowDisk($disk);
        $db = $this->wpdb;
        return (int) $db->get_var($db->prepare('SELECT COUNT(*) FROM %i WHERE disk = %s AND released_at IS NULL', $this->tHolds, $disk));
    }
}
