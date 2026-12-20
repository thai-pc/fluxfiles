<?php

declare(strict_types=1);

namespace FluxFiles\Files;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- JSON API exceptions: the message travels in the JSON error envelope and is never rendered as HTML

use FluxFiles\ApiException;
use FluxFiles\Claims;
use FluxFiles\DirListings;
use FluxFiles\HiddenNames;
use FluxFiles\Metadata;
use FluxFiles\PinnedHolds;
use FluxFiles\ReservedPaths;
use FluxFiles\StorageMetadataHandler;

/**
 * Who may touch which path: key scoping, disk/permission gates, system and hidden
 * path rules, owner_only and legal-hold checks. Split out of FileManager unchanged.
 *
 * @internal Not part of the public API: reach it through FileManager.
 */
final class AccessPolicy
{
    private FileContext $ctx;

    private Claims $claims;

    public function __construct(FileContext $ctx)
    {
        $this->ctx = $ctx;
        $this->claims = $ctx->claims;
    }

    public function scopedPath(string $path): string
    {
        $path = str_replace(["\0", "\x00"], '', $path);
        // Split on "\" as well as "/" — Flysystem's WhitespacePathNormalizer does
        // str_replace('\\', '/') BEFORE popping ".." segments, so anything that
        // only explodes on "/" sees "a\..\..\b" as one opaque segment, passes it
        // through, and lets Flysystem resolve it back out of the tenant prefix
        // (and past ReservedPaths::isReserved(), which matches a literal "_fluxfiles/").
        // Keep this in sync with Claims::stripDotSegments().
        $path = str_replace('\\', '/', $path);
        $parts = explode('/', $path);
        $safe = [];
        foreach ($parts as $part) {
            if ($part === '..' || $part === '.') {
                continue;
            }
            if ($part !== '') {
                $safe[] = $part;
            }
        }

        $relative = implode('/', $safe);
        $prefix = trim($this->claims->pathPrefix, '/');

        if ($prefix !== '') {
            // Idempotent prefixing. list() returns full prefixed keys (e.g.
            // "user_1/posts" internally) and accepts relative paths from the UI,
            // so a path already inside the prefix must NOT be prefixed again (which
            // produced "user_1/user_1/posts" → empty folder). `..`/`.` were stripped above
            // and the trailing-"/" boundary blocks prefix confusion (user_1 vs
            // user_10), so anything not under the prefix is still sandboxed into it.
            if ($relative === $prefix || strpos($relative, $prefix . '/') === 0) {
                return $relative;
            }

            // Fail closed on a cross-tenant path. When the prefix has a parent
            // (e.g. "users/42" → parent "users"), a path that targets a sibling
            // under that same parent ("users/99/…") is unambiguously another
            // tenant's tree — reject it instead of silently sandboxing it into an
            // empty phantom folder. A flat single-segment prefix ("user_1") has no
            // parent, so "user_2/…" is indistinguishable from a real subfolder and
            // stays sandboxed (still safe — it can never reach user_2's files).
            $parent = (strpos($prefix, '/') !== false) ? substr($prefix, 0, strrpos($prefix, '/')) : '';
            if ($parent !== '' && strpos($relative, $parent . '/') === 0) {
                throw new ApiException('Access denied to path', 403, 'path_denied');
            }

            return $relative === '' ? $prefix : $prefix . '/' . $relative;
        }

        return $relative;
    }

    /**
     * Strip the tenant prefix from an outbound navigation key so the client sees
     * paths relative to ITS root (the prefix is an internal sandbox detail). The
     * inverse of scopedPath(); idempotent. See Claims::unscopePath().
     */
    public function outKey(string $key): string
    {
        return $this->claims->unscopePath($key);
    }

    /**
     * Apply outKey() to the navigation keys in a result set (item `key` and each
     * variant `key`). `url`/`permanent_url` are deliberately left untouched —
     * those are real storage URLs and must keep the full path.
     */
    public function unscopeItems(array $items): array
    {
        foreach ($items as &$it) {
            if (isset($it['key']) && is_string($it['key'])) {
                $it['key'] = $this->outKey($it['key']);
            }
            if (!empty($it['variants']) && is_array($it['variants'])) {
                foreach ($it['variants'] as &$v) {
                    if (isset($v['key']) && is_string($v['key'])) {
                        $v['key'] = $this->outKey($v['key']);
                    }
                }
                unset($v);
            }
        }
        unset($it);
        return $items;
    }

    /**
     * When owner_only is enabled, verify the current user owns the file.
     * Skips check for directories (no ownership metadata) and for files
     * without uploaded_by (legacy files uploaded before owner tracking).
     */
    public function assertOwner(string $disk, string $scopedPath): void
    {
        if (!$this->claims->ownerOnly) {
            return;
        }
        $this->assertExactLocalSpelling($disk, $scopedPath);

        $owner = $this->recordedOwner($disk, $scopedPath);
        if ($owner === null) {
            // No metadata or no owner: a directory or legacy file; allow
            return;
        }

        if ($owner !== $this->claims->userId) {
            throw new ApiException('You can only modify files you uploaded', 403, 'owner_only');
        }
    }

    /** The owner ownership is judged by: a failed read throws, it never reads as "no owner". */
    private function recordedOwner(string $disk, string $key): ?string
    {
        if ($this->ctx->meta instanceof Metadata\StrictOwner) {
            return $this->ctx->meta->getOwnerStrict($disk, $key);
        }
        $meta = $this->ctx->meta instanceof Metadata\StrictRead
            ? $this->ctx->meta->getStrict($disk, $key)
            : $this->ctx->meta->get($disk, $key);
        return $meta['uploaded_by'] ?? null;
    }

    /**
     * owner_only looks ownership up by the exact key (the DB backend hashes it), but a
     * local disk on a case- or normalization-insensitive filesystem (macOS APFS, NTFS,
     * SMB/NFS mounts, casefold ext4) resolves `REPORT.pdf` or an NFC/NFD variant to the
     * same file as `report.pdf`. The lookup then missed, the file read as "legacy, no
     * owner", and another user could delete or overwrite it. So on a local disk every
     * existing segment must be spelled exactly as stored; a different spelling of an
     * existing entry is refused. A path that does not exist yet passes (nothing to own).
     */
    public function assertExactLocalSpelling(string $disk, string $scopedPath, ?DirListings $listings = null): void
    {
        $cfg = $this->ctx->disks->config($disk);
        if (($cfg['driver'] ?? 'local') !== 'local' || empty($cfg['root'])) {
            return;
        }
        $dir = rtrim((string) $cfg['root'], '/\\');
        foreach (explode('/', trim($scopedPath, '/')) as $seg) {
            if ($seg === '' || $seg === '.') {
                continue;
            }
            if ($listings === null) {
                $entries = @scandir($dir);
                $listed = $entries === false ? null : in_array($seg, $entries, true);
            } else {
                clearstatcache(true, $dir . '/' . $seg);
                $entry = @lstat($dir . '/' . $seg);
                if ($entry === false) {
                    return; // nothing opens under this name
                }
                $listed = $listings->contains($dir, $seg, $entry);
            }
            if ($listed === null) {
                return; // not a directory we can read: the operation itself will fail
            }
            if (!$listed) {
                if (file_exists($dir . '/' . $seg)) {
                    throw new ApiException('The path differs from the stored name (letter case or Unicode form)', 403, 'path_case_mismatch');
                }
                return; // does not exist (yet)
            }
            $dir .= '/' . $seg;
        }
    }

    /**
     * When owner_only is enabled, verify the current user owns every file inside a
     * directory before a folder-level delete/rename/move. Without this, the dir-path
     * assertOwner() (which skips directories) would let a user wipe/relocate a folder
     * full of other people's files. Files with no owner (legacy / pre-existing) are
     * allowed; a tree that cannot be enumerated is refused (fail-closed) unless a caller passes `$failClosed = false`.
     */
    public function assertOwnsTree(string $disk, string $scopedDir, bool $failClosed = true): void
    {
        if (!$this->claims->ownerOnly) {
            return;
        }
        $this->assertExactLocalSpelling($disk, $scopedDir);

        $fs = $this->ctx->disks->disk($disk);
        try {
            $keys = [];
            foreach ($fs->listContents($scopedDir, true) as $item) {
                if (!$item->isFile()) {
                    continue;
                }
                $key = $item->path();
                if (ReservedPaths::isReserved($key)) {
                    continue;
                }
                $keys[] = $key;
            }
            // JSON backend: the index owner may only DENY early (one index read). It can
            // disagree with the sidecar/S3 header that assertOwner() trusts, so anything
            // it doesn't deny is confirmed with the per-key get() exactly as before — the
            // check is never laxer. DB backends keep metadata and index in the same row,
            // so the bulk read already is the answer (no second query per row).
            if ($keys === []) {
                return;
            }
            if ($this->ctx->meta instanceof Metadata\IndexOwnerLookup) {
                $idxOwners = $this->ctx->meta->indexOwners($disk, $keys);
                foreach ($keys as $key) {
                    $idx = $idxOwners[$key] ?? null;
                    if ($idx !== null && $idx !== $this->claims->userId) {
                        throw new ApiException('This folder contains files you do not own', 403, 'owner_only');
                    }
                }
                foreach ($keys as $key) {
                    try {
                        $owner = $this->recordedOwner($disk, $key);
                    } catch (\Throwable $e) {
                        // Not an enumeration failure: the catch below must not allow it.
                        throw new ApiException('Folder ownership could not be verified', 403, 'owner_only');
                    }
                    if ($owner !== null && $owner !== $this->claims->userId) {
                        throw new ApiException('This folder contains files you do not own', 403, 'owner_only');
                    }
                }
            } else {
                foreach ($this->ctx->meta->getBulk($disk, $keys) as $key => $meta) {
                    // A handler whose bulk rows omit uploaded_by altogether (third-party
                    // MetadataRepositoryInterface) must not read as "no owner".
                    if (is_array($meta) && !array_key_exists('uploaded_by', $meta)) {
                        $meta = $this->ctx->meta->get($disk, (string) $key);
                    }
                    $owner = is_array($meta) ? ($meta['uploaded_by'] ?? null) : null;
                    if ($owner !== null && $owner !== $this->claims->userId) {
                        throw new ApiException('This folder contains files you do not own', 403, 'owner_only');
                    }
                }
            }
        } catch (ApiException $e) {
            throw $e;
        } catch (\Throwable $e) {
            // Could not enumerate the tree: with owner_only on, an unverifiable folder is
            // refused rather than waved through (a listing that fails for one caller can
            // succeed for another, so "best effort" was a way around the owner check).
            if ($failClosed) {
                throw new ApiException('Folder ownership could not be verified', 403, 'owner_only');
            }
        }
    }

    /**
     * Refuses an operation on the token's own prefix root (`path` "" or ".").
     * No-op for an unscoped token (that is the disk root, see assertNotDiskRoot()).
     */
    public function assertNotTenantRoot(string $scopedKey): void
    {
        $prefix = trim($this->claims->pathPrefix, '/');
        if ($prefix !== '' && trim($scopedKey, '/') === $prefix) {
            throw new ApiException('The root of your file space cannot be renamed', 403, 'root_forbidden');
        }
    }

    /**
     * Refuse delete/trash/rename/move of the disk root itself (every spelling of
     * it normalises to '' in scopedPath()). Taking the root would sweep up
     * `_fluxfiles/` — the audit chain, the holds manifest, the trash — and every
     * legal hold with it. A prefix-scoped token's own tenant root is a different
     * (non-empty) key and stays a legitimate target; holds still apply to it.
     */
    public function assertNotDiskRoot(string $scopedKey): void
    {
        if (trim($scopedKey, '/') === '') {
            throw new ApiException('The disk root cannot be deleted, trashed, renamed or moved', 403, 'root_forbidden');
        }
    }

    /**
     * Legal hold enforcement — free/core and license-independent (see
     * fluxfiles-private-docs: design/RETENTION-LEGAL-HOLD-DESIGN.md §2/§5). Unlike every other paid-module
     * hook on this class (virusScanner/dlpScanner/versionKeeper/…), this check
     * has NO installed/licensed/claim gate at all: once a hold exists in
     * holds.json, it blocks delete/trash/rename/move/cross-move/purge
     * unconditionally, so a lapsed license or an uninstalled module can never
     * silently stop enforcing an already-placed hold. Only PLACING/RELEASING a
     * hold (the `legal-hold` module's own routes) is paid-gated.
     *
     * $onDisk = false is for a key that is only a record of where something was
     * (a trash entry's original_key): nothing on the disk is touched through it,
     * so only the path comparison applies.
     */
    public function assertNoActiveHold(string $disk, string $scopedPath, bool $onDisk = true): void
    {
        $this->withOneHoldRead(function () use ($disk, $scopedPath, $onDisk): void {
            $this->checkNoActiveHold($disk, $scopedPath, $onDisk);
        });
    }

    /**
     * Read the holds once for all the lookups of one check. Nothing is carried
     * over to the next one, so a hold placed or released meanwhile is seen.
     *
     * @return mixed
     */
    private function withOneHoldRead(callable $check)
    {
        $meta = $this->ctx->meta;
        return $meta instanceof PinnedHolds ? $meta->withPinnedHolds($check) : $check();
    }

    private function checkNoActiveHold(string $disk, string $scopedPath, bool $onDisk): void
    {
        $hold = $onDisk
            ? $this->blockingHold($disk, $scopedPath)
            : $this->ctx->meta->holdBlocking($disk, $scopedPath);
        if ($hold !== null) {
            // The client sees its own (tenant-relative) path, never the internal prefix.
            $params = ['hold_id' => $hold['hold_id'] ?? null, 'path' => $this->outKey($scopedPath)];
            if ($this->claims->hasPerm('audit')) {
                $params['reason'] = $hold['reason'] ?? null;
                $params['placed_by'] = $hold['placed_by'] ?? null;
                $params['placed_at'] = $hold['placed_at'] ?? null;
            }
            throw new ApiException('This item is under legal hold and cannot be modified', 403, 'legal_hold_active', $params);
        }
        // With a hold on the disk, an existing entry may only be changed under its
        // stored spelling. This also covers mounts whose inode numbers are not
        // stable enough for holdOnSameEntry().
        if ($onDisk && $this->activeHolds($disk) !== []) {
            $this->assertExactLocalSpelling($disk, $scopedPath, $this->ctx->disks->dirListings());
        }
    }

    /**
     * The active hold that forbids changing $scopedPath (the path itself, a parent
     * or anything under it), matched by path and, on a local disk, by the entry
     * the two paths actually open.
     */
    public function blockingHold(string $disk, string $scopedPath): ?array
    {
        return $this->withOneHoldRead(function () use ($disk, $scopedPath): ?array {
            return $this->ctx->meta->holdBlocking($disk, $scopedPath) ?? $this->holdOnSameEntry($disk, $scopedPath);
        });
    }

    /** @return array<string,array> id => entry */
    private function activeHolds(string $disk): array
    {
        return array_filter(
            $this->ctx->meta->allHolds($disk),
            static fn ($entry): bool => ($entry['released_at'] ?? null) === null
        );
    }

    /**
     * A local filesystem may open one entry under several spellings (letter case,
     * Unicode form, ignored code points, short names), and the hold itself may have
     * been placed under any of them. Comparing device and inode asks the filesystem
     * instead of guessing its rules, and matches nothing extra on a case-sensitive
     * one (only a link to a held entry, which changes the same bytes).
     */
    private function holdOnSameEntry(string $disk, string $scopedPath): ?array
    {
        $cfg = $this->ctx->disks->config($disk);
        if (($cfg['driver'] ?? 'local') !== 'local' || empty($cfg['root'])) {
            return null;
        }
        $holds = $this->activeHolds($disk);
        if ($holds === []) {
            return null;
        }
        $root = rtrim((string) $cfg['root'], '/\\');
        // Holds often share folders: stat each path once within this check.
        $stats = [];
        [$target, $targetSelf] = $this->entryIds($root, $scopedPath, $stats);
        foreach ($holds as $id => $entry) {
            [$held, $heldSelf] = $this->entryIds($root, (string) ($entry['path'] ?? ''), $stats);
            if (($heldSelf !== null && in_array($heldSelf, $target, true))
                || ($targetSelf !== null && in_array($targetSelf, $held, true))) {
                return ['hold_id' => (string) $id] + $entry;
            }
        }
        return null;
    }

    /**
     * "device:inode" of every existing entry along $path, and of the path itself
     * (null when it does not exist).
     *
     * @param array<string,array|false> $stats stat() results of the current check
     * @return array{0:list<string>,1:?string}
     */
    private function entryIds(string $root, string $path, array &$stats): array
    {
        $ids = [];
        $self = null;
        $full = $root;
        foreach (StorageMetadataHandler::holdSegments($path) as $seg) {
            $full .= '/' . $seg;
            if (!isset($stats[$full])) {
                clearstatcache(true, $full);
                $stats[$full] = @stat($full);
            }
            $stat = $stats[$full];
            if ($stat === false) {
                return [$ids, null];
            }
            // inode 0: the filesystem reports none, so there is nothing to compare.
            $self = $stat['ino'] > 0 ? $stat['dev'] . ':' . $stat['ino'] : null;
            if ($self !== null) {
                $ids[] = $self;
            }
        }
        return [$ids, $self];
    }

    /**
     * Block access to internal system paths (_fluxfiles/, _variants/) and to the
     * reserved "{name}.meta.json" filename shape. The latter is a normal, writable
     * path in the user's own namespace, but StorageMetadataHandler treats any
     * legacy sidecar found there as authoritative (including `uploaded_by`) — so
     * without this guard a plain `write`-permission upload/rename/move/copy could
     * forge one and hijack ownership of the real target file. Reading pre-existing
     * legacy sidecars still works (backward compat); this only closes new writes.
     *
     * $disk is optional and ADDITIVE: when given and the disk is SFTP, this also
     * refuses any path with a `.git` segment (see isGitInternalSegment() for why
     * SFTP specifically: a writable `.git/config` is a code-execution vector for
     * anything that later runs git there). Pure-read call sites
     * (list/getContent/fileMeta/presign/getMode) intentionally omit $disk —
     * this check targets writes, which is where the attack actually lands.
     */
    public function assertNotSystem(string $scopedPath, string $disk = ''): void
    {
        if (ReservedPaths::isReserved($scopedPath)) {
            throw new ApiException('Access denied: system path', 403, 'system_path');
        }
        if ($disk !== '' && self::isGitInternalSegment($scopedPath)
            && ($this->ctx->disks->config($disk)['driver'] ?? '') === 'sftp') {
            throw new ApiException('Access denied: git-internal path', 403, 'git_internal_path');
        }
        // The disk root's protection files (UploadRootGuard's .htaccess / index.html,
        // adapter `hidden_files`) are not user files: overwriting, renaming or deleting
        // one turns the guard off. Case-folded, as the disk may be case-insensitive.
        if ($disk !== '') {
            $cfg = $this->ctx->disks->config($disk);
            $canonical = implode('/', array_map([ReservedPaths::class, 'canonicalName'], explode('/', trim($scopedPath, '/'))));
            if (ReservedPaths::isGuardKey($cfg, $scopedPath) || ReservedPaths::isGuardKey($cfg, $canonical)
                || (is_array($cfg['hidden_files'] ?? null)
                    && in_array($canonical, array_map([ReservedPaths::class, 'fold'], $cfg['hidden_files']), true))) {
                throw new ApiException('Access denied: system path', 403, 'system_path');
            }
        }
    }

    /**
     * `show_hidden=false` used to be list()-only cosmetics: a dotfile (`.env`,
     * `.git/config`, `.htpasswd`) was hidden from the listing yet still readable by
     * name through /content, /presign, /zip, /meta. Enforce it on direct access too,
     * so the claim means what operators reasonably read it as. Judged on the path
     * RELATIVE to the tenant prefix, so a prefix that itself has a dotted segment
     * never hides the tenant's whole tree.
     */
    public function assertNotHidden(string $scopedPath): void
    {
        if ($this->isHiddenForToken($scopedPath)) {
            throw new ApiException('Access denied to path', 403, 'path_denied');
        }
    }

    /**
     * May this token see that a file exists at $scopedPath (bulk exports, reports)?
     * False for reserved system paths and, without show_hidden, for dotfiles.
     */
    public function isPathVisibleToToken(string $scopedPath): bool
    {
        return !ReservedPaths::isReserved($scopedPath) && !$this->isHiddenForToken($scopedPath)
            && !HiddenNames::matches($this->claims->unscopePath($scopedPath));
    }

    public function isHiddenForToken(string $scopedPath): bool
    {
        if ($this->claims->showHidden) {
            return false;
        }
        foreach (explode('/', trim($this->claims->unscopePath($scopedPath), '/')) as $seg) {
            $seg = ReservedPaths::fold($seg); // a leading ignorable code point is not part of the name
            if ($seg !== '' && $seg[0] === '.') {
                return true;
            }
        }
        return false;
    }

    /**
     * True when any path segment is `.git` (case-insensitively, same reasoning
     * as ReservedPaths::isReservedKey()'s case-fold — an SFTP server may sit on a
     * case-insensitive filesystem too). `.gitignore`/`.gitattributes` are
     * SIBLING files at a repo's root, not a `.git` segment, so they are
     * unaffected and stay writable; only the internal directory itself (and
     * anything nested under it, e.g. `.git/config`, `.git/hooks/post-merge`)
     * is blocked.
     */
    public static function isGitInternalSegment(string $key): bool
    {
        foreach (explode('/', trim($key, '/')) as $seg) {
            // `git~1` is the NTFS short name of `.git`.
            if (in_array(ReservedPaths::canonicalName($seg), ['.git', 'git~1'], true)) {
                return true;
            }
        }
        return false;
    }

    public function assertDisk(string $disk): void
    {
        if (!$this->claims->hasDisk($disk)) {
            throw new ApiException("Access denied to disk: {$disk}", 403, 'disk_denied');
        }
    }

    public function assertPerm(string $perm): void
    {
        if (!$this->claims->hasPerm($perm)) {
            throw new ApiException("Permission denied: {$perm}", 403, 'permission_denied');
        }
    }

    /**
     * $disk is optional for backward compatibility with module callers; pass it
     * on any WRITE so the SFTP `.git` block in assertNotSystem() applies too.
     */
    public function validateUserPath(string $path, string $disk = ''): string
    {
        $scoped = $this->scopedPath($path);
        $this->assertNotSystem($scoped, $disk);
        // show_hidden=false covers module callers too (share/ocr/ai/c2pa/backup/
        // versioning/intake all scope through here) — otherwise a public share
        // link or an OCR read of `.env` sidesteps the claim core enforces.
        $this->assertNotHidden($scoped);
        return $scoped;
    }

    /**
     * Despite the name, callers historically passed an already-prefixed key
     * that was NEVER routed through scopedPath()/Claims::normalizeKey() first
     * (the metadata and chunk-upload endpoints in index.php) — so a raw
     * "user_1/../user_2/x" traversal reached assertNotSystem() untouched and
     * then the caller's own downstream path-building untouched too. Normalize
     * here as the defense-in-depth safety net the name implies, and RETURN
     * the safe value — callers must use it (not their original variable) for
     * anything built from this path afterwards. Idempotent on an already
     * scoped/normalized path.
     */
    public function validateScopedPath(string $scopedPath, string $disk = ''): string
    {
        $scopedPath = $this->claims->normalizeKey($scopedPath);
        // A module that passed a raw request key here must not reach another
        // tenant's tree: the key has to lie under this token's prefix.
        $this->assertScopedKeyInScope($scopedPath);
        $this->assertNotSystem($scopedPath, $disk);
        return $scopedPath;
    }

    /**
     * validateScopedPath() plus the token's show_hidden rule, for a READ of data
     * about one path that is not the file's bytes (its metadata). Same checks as
     * fileMeta(): a token that can't list a dotfile can't read what's recorded
     * about it either. Returns the safe path.
     */
    public function assertCanReadScopedPath(string $scopedPath, string $disk = ''): string
    {
        $scopedPath = $this->validateScopedPath($scopedPath, $disk);
        $this->assertNotHidden($scopedPath);
        return $scopedPath;
    }

    /**
     * Same defense-in-depth normalization as validateScopedPath() above, plus
     * the owner_only check. Returns the safe path — see validateScopedPath()'s
     * doc-comment for why callers must use the return value.
     */
    public function assertCanModifyScopedPath(string $disk, string $scopedPath): string
    {
        $scopedPath = $this->claims->normalizeKey($scopedPath);
        $this->assertScopedKeyInScope($scopedPath);
        $this->assertNotSystem($scopedPath, $disk);
        $this->assertNotHidden($scopedPath);
        $this->assertOwner($disk, $scopedPath);
        $this->assertNoHoldIfExists($disk, $scopedPath);
        return $scopedPath;
    }

    /**
     * READ-type counterpart to assertCanModifyScopedPath(), for modules that use
     * a file as a SOURCE without changing it (share link, OCR, AI Vision / C2PA
     * input). Same normalization, scope, system-path, show_hidden and owner_only
     * checks — but NO legal-hold check: a hold freezes a record against change,
     * it doesn't forbid reading, sharing or processing a copy of it (doing so
     * made a held file unshareable — legal_hold_active on a pure read). Any
     * module WRITE still goes through assertCanModifyScopedPath() /
     * writeScopedFile(), which do check holds. Returns the safe path — callers
     * must use the return value (see validateScopedPath()).
     */
    public function assertCanUseScopedPath(string $disk, string $scopedPath): string
    {
        $scopedPath = $this->claims->normalizeKey($scopedPath);
        $this->assertScopedKeyInScope($scopedPath);
        $this->assertNotSystem($scopedPath);
        $this->assertNotHidden($scopedPath);
        $this->assertOwner($disk, $scopedPath);
        return $scopedPath;
    }

    /** Fail closed on an already-scoped key that isn't under the token's prefix. */
    public function assertScopedKeyInScope(string $scopedKey): void
    {
        if (!$this->claims->isPathInScope($scopedKey)) {
            throw new ApiException('Access denied to path', 403, 'path_denied');
        }
    }

    /**
     * Legal hold for an OVERWRITE: only an existing file can be "modified" — a new
     * file landing inside a held folder is allowed, exactly like move() lets a
     * file be moved INTO a held subtree.
     */
    public function assertNoHoldIfExists(string $disk, string $scopedPath): void
    {
        $this->withOneHoldRead(function () use ($disk, $scopedPath): void {
            $this->checkNoHoldIfExists($disk, $scopedPath);
        });
    }

    private function checkNoHoldIfExists(string $disk, string $scopedPath): void
    {
        // Hold lookup first: it's one cached manifest/table read and almost always
        // empty, so the per-path existence probe only runs on a disk with holds.
        if ($this->ctx->meta->holdBlocking($disk, $scopedPath) === null && $this->activeHolds($disk) === []) {
            return;
        }
        try {
            $exists = $this->ctx->disks->disk($disk)->fileExists($scopedPath);
        } catch (\Throwable $e) {
            $exists = true; // can't tell → fail closed on a held path
        }
        if ($exists) {
            $this->assertNoActiveHold($disk, $scopedPath);
        }
    }

    /**
     * Public wrapper around assertOwnsTree() for external modules (e.g. Backup)
     * that enumerate a directory subtree via raw Flysystem access rather than
     * FileManager's own per-file operations. Without this, owner_only would be
     * enforced on every FileManager write path but silently skipped by a module
     * that lists/copies bytes directly — same fail-closed check folder
     * delete/rename/move already get. No-op when owner_only is off.
     */
    public function assertCanReadTree(string $disk, string $scopedDir): void
    {
        $this->assertOwnsTree($disk, $scopedDir);
    }
}
