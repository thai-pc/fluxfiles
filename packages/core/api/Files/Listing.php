<?php

declare(strict_types=1);

namespace FluxFiles\Files;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- JSON API exceptions: the message travels in the JSON error envelope and is never rendered as HTML
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- core is a WordPress-independent library (it also runs standalone): streamed file handles on storage-resident state cannot go through WP_Filesystem/wp_delete_file

use FluxFiles\ApiException;
use FluxFiles\HiddenNames;
use FluxFiles\MediaPoster;
use FluxFiles\ReservedPaths;
use League\Flysystem\FileAttributes;
use League\Flysystem\StorageAttributes;

/**
 * Folder listings (list(): paging, sort, type filter, S3 shortcuts, per-row URLs
 * and metadata), the duplicate finder and the visible-file walk the module
 * sweeps use. Split out of FileManager unchanged.
 *
 * @internal Not part of the public API: reach it through FileManager.
 */
final class Listing
{
    private FileContext $ctx;

    private AccessPolicy $access;

    private MetaSync $metaSync;

    private MediaUrl $media;

    public function __construct(FileContext $ctx, AccessPolicy $access, MetaSync $metaSync, MediaUrl $media)
    {
        $this->ctx = $ctx;
        $this->access = $access;
        $this->metaSync = $metaSync;
        $this->media = $media;
    }

    /** The disk's filesystem after the disk and permission gates (same as FileManager::filesystemFor()). */
    private function filesystemFor(string $disk, string $perm = 'read'): \League\Flysystem\FilesystemOperator
    {
        $this->access->assertDisk($disk);
        $this->access->assertPerm($perm);
        return $this->ctx->disks->disk($disk);
    }

    /** Sort keys list() accepts ('' = key order, the original API behaviour). */
    public const LIST_SORTS = ['', 'name', 'date', 'size', 'type'];
    /** File kinds list() can filter on — the same buckets as the UI's fileIcon(). */
    public const LIST_TYPES = ['all', 'image', 'video', 'audio', 'document', 'other'];
    /** Extension → kind. Mirrors fileIcon() in assets/fm.js; keep the two in step. */
    private const LIST_KIND_EXT = [
        'image'    => ['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg', 'bmp'],
        'video'    => ['mp4', 'webm', 'mov', 'avi'],
        'audio'    => ['mp3', 'wav', 'ogg', 'flac'],
        'document' => ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx'],
    ];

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
        $this->access->assertDisk($disk);
        $this->access->assertPerm('read');
        $this->listDirsMemo = null;
        $this->compactSrcset = $compactSrcset;
        $order = $order === '' ? 'asc' : $order;
        $type = $type === '' ? 'all' : $type;
        if (!in_array($sort, self::LIST_SORTS, true)) {
            throw new ApiException('Invalid sort', 400, 'invalid_sort');
        }
        if ($order !== 'asc' && $order !== 'desc') {
            throw new ApiException('Invalid order', 400, 'invalid_order');
        }
        if (!in_array($type, self::LIST_TYPES, true)) {
            throw new ApiException('Invalid type filter', 400, 'invalid_type');
        }

        $scoped = $this->access->scopedPath($path);
        $this->access->assertNotSystem($scoped);
        // The per-entry dotfile filter below only hides a dot-NAMED child; listing
        // a dot-directory by path (`.ssh`) would still enumerate its contents.
        $this->access->assertNotHidden($scoped);
        $fs = $this->ctx->disks->disk($disk);

        // S3/R2, a later page that resumes among the FILES (folders sort first, so
        // they were all on earlier pages): ask the bucket for the keys after the
        // cursor instead of re-listing the whole folder — 1000 keys per LIST call,
        // so a 50k-file folder cost ~50 calls for every page. `total` is only
        // known from a full listing, so it is null on these pages (the UI keeps
        // the first page's count).
        // Only in key order: StartAfter resumes in the bucket's byte order.
        if (!$dirsOnly && $limit > 0 && $cursor !== '' && $sort === '' && $order === 'asc') {
            $tail = $this->listS3FilesAfter($disk, $fs, $scoped, $this->access->scopedPath($cursor), $limit, $type);
            if ($tail !== null) {
                [$page, $hasMore] = $tail;
                $this->attachMetadata($disk, $page);
                return [
                    'items'       => $this->access->unscopeItems($page),
                    'next_cursor' => $hasMore ? $this->access->outKey($page[count($page) - 1]['key']) : null,
                    'total'       => null,
                    'disk_driver' => 's3',
                ];
            }
        }

        $all = [];

        // `dirs_only` (the sidebar tree): folders only, no per-file entries. On S3/R2
        // a Delimiter listing reads just the CommonPrefixes. Same hidden-name rules,
        // scope and entry shape as the full listing; null → fall through to it.
        $prefixes = $dirsOnly ? $this->listS3Prefixes($disk, $scoped) : null;
        foreach ($prefixes ?? [] as $p) {
            $name = basename($p);
            if (!$this->hiddenFromListing($name, false, $p, $fs, $disk)) {
                $all[] = ['key' => $p, 'name' => $name, 'type' => 'dir'];
            }
        }

        /** @var StorageAttributes $item */
        foreach ($prefixes === null ? $fs->listContents($scoped, false) : [] as $item) {
            if ($dirsOnly && $item->isFile()) {
                continue;
            }
            $name = basename($item->path());
            if ($this->hiddenFromListing($name, $item->isFile(), $item->path(), $fs, $disk)) {
                continue;
            }

            if ($item->isFile()) {
                /** @var FileAttributes $item */
                $entry = $this->fileListEntry($item->path(), $item->fileSize(), $item->lastModified());
            } else {
                $entry = ['key' => $item->path(), 'name' => $name, 'type' => 'dir'];
                // Surface the folder mtime when the adapter provides one (local
                // does; S3/R2 prefixes don't) so the UI can sort folders by date.
                try {
                    $mtime = $item->lastModified();
                    if ($mtime !== null) {
                        $entry['modified'] = $mtime;
                    }
                } catch (\Throwable $e) { /* prefix without a timestamp */ }
            }

            $all[] = $entry;
        }

        if ($type !== 'all') {
            $all = array_values(array_filter($all, fn (array $e): bool =>
                $e['type'] === 'dir' || self::listKind($e['name']) === $type));
        }

        // Deterministic order for cursor pagination: folders first, then files, by
        // the requested sort with the key as the final tie-break, so a cursor (the
        // last key handed out) always resumes at the same place.
        $all = $this->sortListing($disk, $all, $sort, $order);

        $total = count($all);

        if ($limit > 0) {
            // Skip past cursor (exclusive). The client echoes the relative cursor
            // we handed out, so re-scope it to the absolute key space first.
            if ($cursor !== '') {
                $absCursor = $this->access->scopedPath($cursor);
                $start = null;
                foreach ($all as $i => $it) {
                    if ($it['key'] === $absCursor) {
                        $start = $i + 1;
                        break;
                    }
                }
                if ($start === null && $sort !== '') {
                    // The cursor row is gone (deleted, renamed, or no longer matching
                    // the filter). In a sorted listing its place can't be recovered
                    // from the key alone, and restarting at row 0 would silently
                    // re-walk the folder — tell the client to reload instead.
                    throw new ApiException('The listing changed; reload it', 409, 'cursor_stale');
                }
                // Key order (the original API): unchanged — an unknown cursor restarts.
                $all = array_slice($all, $start ?? 0);
            }

            $page = array_slice($all, 0, $limit);
            $nextCursor = (count($page) === $limit && $limit < count($all))
                ? $this->access->outKey($page[count($page) - 1]['key'])
                : null;

            $this->attachMetadata($disk, $page);

            return [
                'items'       => $this->access->unscopeItems($page),
                'next_cursor' => $nextCursor,
                'total'       => $total,
                // Lets the UI show driver-specific actions (e.g. chmod on SFTP).
                'disk_driver' => $this->ctx->disks->config($disk)['driver'] ?? '',
            ];
        }

        // Legacy mode: return flat array with all items + metadata.
        $this->attachMetadata($disk, $all);
        return $this->access->unscopeItems($all);
    }

    /**
     * Immediate sub-prefixes of a folder on an S3/R2 disk (ListObjectsV2 with
     * Delimiter, CommonPrefixes only), as keys without the trailing slash; null when
     * this isn't an S3 disk or the bucket call failed (the caller then lists normally).
     *
     * @return string[]|null
     */
    private function listS3Prefixes(string $disk, string $scoped): ?array
    {
        $cfg = $this->ctx->disks->config($disk);
        if (($cfg['driver'] ?? '') !== 's3') {
            return null;
        }
        $prefix = trim($scoped, '/') === '' ? '' : trim($scoped, '/') . '/';
        try {
            $client = $this->ctx->disks->s3Client($disk);
            $params = ['Bucket' => (string) ($cfg['bucket'] ?? ''), 'Prefix' => $prefix, 'Delimiter' => '/', 'MaxKeys' => 1000];
            $out = [];
            do {
                $res = $client->listObjectsV2($params);
                foreach ((array) ($res['CommonPrefixes'] ?? []) as $cp) {
                    $p = rtrim((string) ($cp['Prefix'] ?? ''), '/');
                    if ($p !== '') {
                        $out[] = $p;
                    }
                }
                $token = !empty($res['IsTruncated']) ? (string) ($res['NextContinuationToken'] ?? '') : '';
                $params['ContinuationToken'] = $token;
            } while ($token !== '');
            return $out;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** image|video|audio|document|other for a file name — fileIcon() in assets/fm.js. */
    private static function listKind(string $name): string
    {
        $ext = strtolower((string) pathinfo($name, PATHINFO_EXTENSION));
        foreach (self::LIST_KIND_EXT as $kind => $exts) {
            if (in_array($ext, $exts, true)) {
                return $kind;
            }
        }
        return 'other';
    }

    /** list(compact_srcset): rows carry `img_widths` instead of the (token-repeating) `img_srcset`. */
    private bool $compactSrcset = false;

    /** dirs.json as sortListing() read it, for attachMetadata() of the same list() call. */
    private ?array $listDirsMemo = null;

    /**
     * Folders first, then files, in the requested order — the same order the UI's
     * comparators (_compareItems / filteredFolders in assets/fm.js) produce:
     *  - names: ICU root collation with numeric ordering (ext-intl), which is what
     *    the browser's localeCompare(…, {numeric: true}) uses — "img2" before
     *    "img10", and "Ảnh", "éclair" where a reader expects them, not after "Z".
     *    Without ext-intl, strnatcasecmp() (byte order for non-ASCII).
     *  - date: files by storage mtime; folders by their tracked creation time,
     *    else mtime (S3/R2 prefixes have none). Size/type don't apply to folders.
     *  - ties: a FILE tie under date/size/type breaks by name ascending (like the
     *    UI); name sorts and folder ties follow the direction; the key is last.
     * Sort keys are computed once per row, not per comparison: a page re-sorts the
     * whole folder, so this is the cost that grows with folder size.
     *
     * @param array<int,array<string,mixed>> $all
     * @return array<int,array<string,mixed>>
     */
    private function sortListing(string $disk, array $all, string $sort, string $order): array
    {
        $dir = $order === 'desc' ? -1 : 1;
        if ($sort === '') {
            usort($all, static function (array $a, array $b) use ($dir): int {
                if ($a['type'] !== $b['type']) {
                    return $a['type'] === 'dir' ? -1 : 1;
                }
                return strcmp($a['key'], $b['key']) * $dir;
            });
            return $all;
        }

        $coll = self::listCollator();
        $created = [];
        if ($sort === 'date') {
            try {
                $created = $this->ctx->meta->dirsCreated($disk);
                $this->listDirsMemo = $created; // attachMetadata() of this same list() reuses it
            } catch (\Throwable $e) {
                $created = [];
            }
        }
        $rows = [];
        foreach ($all as $e) {
            $isDir = $e['type'] === 'dir';
            $name = (string) $e['name'];
            $nameKey = $coll !== null ? $coll->getSortKey($name) : false;
            $v = 0;
            if ($sort === 'date') {
                $v = $isDir
                    ? (int) ($created[$e['key']] ?? $e['modified'] ?? 0)
                    : (int) ($e['modified'] ?? 0);
            } elseif ($sort === 'size' && !$isDir) {
                $v = (int) ($e['size'] ?? 0);
            } elseif ($sort === 'type' && !$isDir) {
                // The UI's icon name for "other" is 'file' — sort on the same strings.
                $kind = self::listKind($name);
                $v = $kind === 'other' ? 'file' : $kind;
            }
            $rows[] = ['e' => $e, 'd' => $isDir, 'n' => $nameKey !== false ? $nameKey : $name,
                'nat' => $nameKey === false, 'v' => $v, 'k' => (string) $e['key']];
        }
        usort($rows, static function (array $a, array $b) use ($sort, $dir): int {
            if ($a['d'] !== $b['d']) {
                return $a['d'] ? -1 : 1;
            }
            if ($sort !== 'name' && ($sort === 'date' || !$a['d'])) {
                $p = $a['v'] <=> $b['v'];
                if ($p !== 0) {
                    return $p * $dir;
                }
            }
            $nameDir = ($sort === 'name' || $a['d']) ? $dir : 1;
            $n = ($a['nat'] || $b['nat']) ? strnatcasecmp((string) $a['e']['name'], (string) $b['e']['name']) : strcmp($a['n'], $b['n']);
            if ($n !== 0) {
                return $n * $nameDir;
            }
            return strcmp($a['k'], $b['k']) * $nameDir;
        });
        return array_column($rows, 'e');
    }

    /** ICU root collation with numeric ordering, or null without ext-intl. */
    private static function listCollator(): ?\Collator
    {
        static $coll = false;
        if ($coll === false) {
            $coll = null;
            if (class_exists(\Collator::class)) {
                $c = new \Collator('root');
                $c->setAttribute(\Collator::NUMERIC_COLLATION, \Collator::ON);
                $coll = $c;
            }
        }
        return $coll;
    }

    /** Entries list() never shows: system folders, dotfiles (unless show_hidden), legacy sidecars. */
    private function hiddenFromListing(string $name, bool $isFile, string $path, $fs, string $disk = ''): bool
    {
        // Adapter-written guard files (disk config `hidden_files`), disk-root only.
        if ($isFile && $disk !== '' && ReservedPaths::isGuardKey($this->ctx->disks->config($disk), $path)) {
            return true;
        }
        // Hide internal system directories (any spelling the filesystem resolves to them).
        if (ReservedPaths::isReservedKey($name)) {
            return true;
        }
        // The operator's FLUXFILES_HIDDEN_NAMES (not tied to show_hidden).
        if (HiddenNames::matches($this->ctx->claims->unscopePath($path))) {
            return true;
        }
        // Hide dotfiles (.env, .gitignore, .git/…) unless the token opts in —
        // matches Finder / cPanel / Nextcloud, and keeps a `.env` out of sight.
        if (!$this->ctx->claims->showHidden && $name !== '' && $name[0] === '.') {
            return true;
        }
        // Hide a LEGACY sidecar ({file}.meta.json next to its file) but show genuine
        // user-uploaded *.meta.json files (no matching base file). New sidecars live
        // under _fluxfiles/meta/ and are already hidden by the check above.
        return substr($name, -10) === '.meta.json' && $isFile && $fs->fileExists(substr($path, 0, -10));
    }

    /**
     * A file row as list() scans it. No URL yet: on S3/R2 that is a presign per
     * file, and the scan covers the WHOLE folder while only one page is returned —
     * attachMetadata() adds it to the page's rows only. (Signing every row first
     * cost ~10k presigns, 10+ s, per 200-item page of a 10k-file folder.)
     *
     * @return array<string,mixed>
     */
    private function fileListEntry(string $path, ?int $size, ?int $mtime): array
    {
        return ['key' => $path, 'name' => basename($path), 'type' => 'file', 'size' => $size, 'modified' => $mtime];
    }

    /**
     * The next page of FILES after $absCursor in folder $scoped, straight from an
     * S3/R2 bucket (ListObjectsV2 StartAfter), or null when this shortcut doesn't
     * apply — not an S3 disk, the cursor is a folder (still among the folders,
     * which sort first) or gone, or the bucket call failed — and list() falls
     * back to a full listing. Same filters and entry shape as the full listing;
     * keys come back in byte order, which is what list()'s strcmp sort uses.
     *
     * @return array{0: array<int,array<string,mixed>>, 1: bool}|null [page, has more]
     */
    private function listS3FilesAfter(string $disk, $fs, string $scoped, string $absCursor, int $limit, string $type = 'all'): ?array
    {
        $cfg = $this->ctx->disks->config($disk);
        if (($cfg['driver'] ?? '') !== 's3') {
            return null;
        }
        $prefix = trim($scoped, '/') === '' ? '' : trim($scoped, '/') . '/';
        if (strpos($absCursor, $prefix) !== 0 || strpos(substr($absCursor, strlen($prefix)), '/') !== false) {
            return null;
        }
        try {
            if (!$fs->fileExists($absCursor)) {
                return null;
            }
            $client = $this->ctx->disks->s3Client($disk);
            $params = ['Bucket' => (string) ($cfg['bucket'] ?? ''), 'Prefix' => $prefix, 'Delimiter' => '/',
                'StartAfter' => $absCursor, 'MaxKeys' => min(1000, $limit + 1)];
            $out = [];
            do {
                $res = $client->listObjectsV2($params);
                foreach ((array) ($res['Contents'] ?? []) as $o) {
                    $key = (string) ($o['Key'] ?? '');
                    if ($key === '' || substr($key, -1) === '/') {
                        continue; // folder marker object
                    }
                    if ($this->hiddenFromListing(basename($key), true, $key, $fs, $disk)) {
                        continue;
                    }
                    if ($type !== 'all' && self::listKind(basename($key)) !== $type) {
                        continue;
                    }
                    $mtime = $o['LastModified'] ?? null;
                    $out[] = $this->fileListEntry($key, isset($o['Size']) ? (int) $o['Size'] : null,
                        $mtime instanceof \DateTimeInterface ? $mtime->getTimestamp() : null);
                    if (count($out) > $limit) {
                        return [array_slice($out, 0, $limit), true];
                    }
                }
                $token = !empty($res['IsTruncated']) ? (string) ($res['NextContinuationToken'] ?? '') : '';
                unset($params['StartAfter']);
                $params['ContinuationToken'] = $token;
                $params['MaxKeys'] = 1000;
            } while ($token !== '');
            return [$out, false];
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Merge metadata + variants into file entries in place.
     *
     * @param array<int,array<string,mixed>> $items
     */
    private function attachMetadata(string $disk, array &$items): void
    {
        $fileKeys = [];
        foreach ($items as $it) {
            if (($it['type'] ?? '') === 'file') {
                $fileKeys[] = $it['key'];
            }
        }
        $metaMap = !empty($fileKeys) ? $this->ctx->meta->getBulk($disk, $fileKeys) : [];
        // Folder created timestamps live in our own dirs index (works on S3/R2 too).
        $dirsCreated = $this->listDirsMemo ?? $this->ctx->meta->dirsCreated($disk);
        $this->listDirsMemo = null;

        // Legal hold enrichment — free/core, unconditional (docs/RETENTION-LEGAL-HOLD-
        // DESIGN.md §4.2). holdsCoveringMany() loads the holds manifest/table ONCE
        // for the whole page and returns a path => hold map, so a page of N items
        // costs a single manifest read + N in-memory lookups — not N separate
        // holdCovering() calls, each of which used to re-read+re-parse the entire
        // manifest (O(N) redundant reads for an N-item page).
        $holdMap = $this->ctx->meta->holdsCoveringMany($disk, array_column($items, 'key'));
        $canSeeHoldDetail = $this->ctx->claims->hasPerm('audit');
        // Which variants/posters exist, from ONE listing per `_variants/` folder
        // instead of 3–4 fileExists() per file — on S3/R2/SFTP each of those is a
        // round trip, so a 200-image page cost ~600 requests before it rendered.
        $variantSet = $this->ctx->claims->allowDownload ? $this->media->existingVariants($disk, $items) : [];

        foreach ($items as &$item) {
            $hold = $holdMap[$item['key']] ?? null;
            $item['on_hold'] = $hold !== null;
            if ($hold !== null && $canSeeHoldDetail) {
                $item['hold_id']        = $hold['hold_id'] ?? null;
                $item['hold_reason']    = $hold['reason'] ?? null;
                $item['hold_placed_by'] = $hold['placed_by'] ?? null;
                $item['hold_placed_at'] = $hold['placed_at'] ?? null;
            }

            if (($item['type'] ?? '') === 'dir') {
                $c = $dirsCreated[$item['key']] ?? null;
                if ($c !== null) {
                    $item['created'] = (int) $c;
                }
                continue;
            }
            if (($item['type'] ?? '') === 'file') {
                // Preview-only tokens (allow_download=false) get no clean download URL.
                $version = isset($item['modified']) ? $item['modified'] . '-' . ($item['size'] ?? '') : null;
                $url = $this->media->downloadUrl($disk, $item['key'], $version);
                if ($url !== null) {
                    $item['url'] = $url;
                }
                $item['meta'] = $metaMap[$item['key']] ?? null;
                // Preview-only tokens get no stable URL and no clean WebP variants —
                // the (watermarked) img_base is the only image view they receive.
                if ($this->ctx->claims->allowDownload) {
                    $perm = $this->media->permanentUrl($disk, $item['key']);
                    if ($perm !== null) {
                        $item['permanent_url'] = $perm;
                    }
                }
                if (is_array($item['meta'])) {
                    foreach (['mime', 'width', 'height', 'created'] as $attr) {
                        if (isset($item['meta'][$attr]) && $item['meta'][$attr] !== null) {
                            $item[$attr] = $item['meta'][$attr];
                        }
                    }
                }
                $item['variants'] = $this->media->downloadVariants($disk, $item['key'], $variantSet);
                // Poster for a PDF/video (page 1 / a frame). Withheld from
                // preview-only tokens like the clean variants above — it is an
                // un-watermarked render of the content.
                if ($this->ctx->claims->allowDownload && MediaPoster::kindFor($item['key']) !== null) {
                    $pk = $this->metaSync->variantKey($item['key'], 'thumb');
                    try {
                        if ($this->media->variantExists($disk, $pk, $variantSet)) {
                            $item['poster'] = $this->media->fileUrl($disk, $pk, $variantSet[dirname($pk)][$pk] ?? null);
                        }
                    } catch (\Throwable $e) {
                        // no poster
                    }
                }
                $imgBase = $this->media->imgBaseUrl($disk, $item['key'], $version);
                if ($imgBase !== null) {
                    $item['img_base'] = $imgBase;
                    $natural = isset($item['width']) ? (int) $item['width'] : 0;
                    $widths = $this->media->srcsetWidthList($imgBase, $natural);
                    if ($widths !== []) {
                        // Widths always; the srcset string repeats the whole token once per
                        // width (~2.7 KB/image), so a compact listing leaves it to the client.
                        $item['img_widths'] = $widths;
                        if (!$this->compactSrcset) {
                            $item['img_srcset'] = $this->media->buildSrcset($imgBase, $natural);
                        }
                        if ($this->ctx->claims->srcsetSizes !== '') {
                            $item['img_sizes'] = $this->ctx->claims->srcsetSizes;
                        }
                    }
                }
            }
        }
        unset($item);
    }

    public function fileMeta(string $disk, string $path): array
    {
        $this->access->assertDisk($disk);
        $this->access->assertPerm('read');

        $scoped = $this->access->scopedPath($path);
        $this->access->assertNotSystem($scoped);
        $this->access->assertNotHidden($scoped);
        $fs = $this->ctx->disks->disk($disk);

        // A path with no object at all is a 404, not a 200 full of nulls: callers (the
        // MCP write tool, any "does it exist?" probe) read a 200 as "it is there". A
        // folder is a valid target too, reported as type 'dir' (its size/modified are
        // null on S3/SFTP). The token's scope root always exists (the tenant's empty
        // folder, same as /list answering 200 with no items). If the existence probe
        // itself fails, don't turn a transient backend error into a false 404, and
        // don't guess either: type stays null (unknown) unless a check succeeded.
        $type = null;
        if ($scoped === trim($this->ctx->claims->pathPrefix, '/')) {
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
        $this->access->assertDisk($disk);
        $this->access->assertPerm('read');
        $root = $this->access->scopedPath('');
        $fs = $this->ctx->disks->disk($disk);

        $bySize = [];
        $scanned = 0;
        foreach ($fs->listContents($root, true) as $item) {
            if (!$item->isFile()) {
                continue;
            }
            $key = $item->path();
            if (!$this->access->isPathVisibleToToken($key)
                || ReservedPaths::isGuardKey($this->ctx->disks->config($disk), $key)) {
                continue;
            }
            $size = (int) ($item->fileSize() ?? 0);
            if ($size <= 0) {
                continue;
            }
            $scanned++;
            $bySize[$size][] = ['key' => $key, 'modified' => $item->lastModified()];
        }

        $byHash = [];
        $budget = $hashBudgetBytes;
        $truncated = false;
        krsort($bySize); // biggest first: those waste the most, so they get the budget
        foreach ($bySize as $size => $files) {
            if (count($files) < 2) {
                continue;
            }
            foreach ($files as $f) {
                if ($budget < $size) {
                    $truncated = true;
                    break 2;
                }
                $stream = $fs->readStream($f['key']);
                $ctx = hash_init('sha256');
                hash_update_stream($ctx, $stream);
                if (is_resource($stream)) {
                    fclose($stream);
                }
                $budget -= $size;
                $byHash[$size . ':' . hash_final($ctx)][] = $f;
            }
        }

        $groups = [];
        $totalWasted = 0;
        foreach ($byHash as $id => $files) {
            if (count($files) < 2) {
                continue;
            }
            [$size, $hash] = explode(':', $id, 2);
            $wasted = (int) $size * (count($files) - 1);
            $totalWasted += $wasted;
            usort($files, static fn ($a, $b) => ($a['modified'] ?? 0) <=> ($b['modified'] ?? 0)); // oldest = the "original"
            $groups[] = [
                'hash'   => $hash,
                'size'   => (int) $size,
                'count'  => count($files),
                'wasted' => $wasted,
                'files'  => array_map(fn ($f) => ['key' => $this->access->outKey($f['key']), 'modified' => $f['modified']], $files),
            ];
        }
        usort($groups, static fn ($a, $b) => $b['wasted'] <=> $a['wasted']);

        return [
            'groups'        => array_slice($groups, 0, max(1, $maxGroups)),
            'total_wasted'  => $totalWasted,
            'scanned_files' => $scanned,
            'truncated'     => $truncated,
        ];
    }

    /**
     * Every visible file under a tenant-relative root, recursively. The disk and
     * permission gates run when this is called, not on first iteration. Reserved and
     * hidden keys are skipped; a listing failure ends the sequence quietly (a sweep
     * is best-effort per root). It does NOT filter by
     * `owner_only`: a listing never did. Ownership is enforced when a key is acted on
     * ({@see \FluxFiles\FileManager::removeKeys()} refuses another user's file). Collect before acting:
     * trashing while a lazy listing is still being iterated skips entries.
     *
     * @return iterable<int,array{key:string,rel:string,mtime:int,size:int}> `key` is the storage key
     */
    public function visibleFiles(string $disk, string $relRoot = '', string $perm = 'read'): iterable
    {
        $fs = $this->filesystemFor($disk, $perm);
        $root = $this->access->scopedPath($relRoot);
        return $this->walkVisibleFiles($fs, $root, $this->ctx->disks->config($disk));
    }

    private function walkVisibleFiles(\League\Flysystem\FilesystemOperator $fs, string $root, array $diskConfig = []): \Generator
    {
        if (ReservedPaths::isReserved($root)) {
            return;
        }
        $now = time();
        try {
            foreach ($fs->listContents($root, true) as $item) {
                if (!$item->isFile()) {
                    continue;
                }
                $key = $item->path();
                if (!$this->access->isPathVisibleToToken($key) || ReservedPaths::isGuardKey($diskConfig, $key)) {
                    continue;
                }
                $size = 0;
                try {
                    $size = $item instanceof \League\Flysystem\FileAttributes ? (int) ($item->fileSize() ?? 0) : 0;
                } catch (\Throwable $e) {
                    // size is advisory
                }
                yield ['key' => $key, 'rel' => $this->access->outKey($key), 'mtime' => (int) ($item->lastModified() ?? $now), 'size' => $size];
            }
        } catch (\Throwable $e) {
            return;
        }
    }
}
