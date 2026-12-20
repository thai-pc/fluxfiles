<?php

declare(strict_types=1);

namespace FluxFiles;

/**
 * The module-facing side of core (docs/design/MODULE-CONTRACT-DESIGN.md §2).
 *
 * API is the major level of everything a paid module may use. It changes only when
 * something modules use breaks; additions keep it and are expressed through a
 * module's `requires_core` floor instead.
 *
 *  - 1: the unversioned convention (modules without VersionedModuleInterface).
 *       Accepted until core 2.0.
 *  - 2: ModuleHost plus one capability interface per module.
 *
 * An instance is request-scoped and built by core ({@see for()}); a module receives it
 * instead of FileManager, DiskManager, Claims and the metadata repository. Every method
 * calls the Files\* service that owns that part directly (through FileManager's @internal
 * accessors), not the FileManager facade, so the facade can change without touching a
 * module. $disks and $meta must be the instances the FileManager was built with.
 *
 * Core helpers modules call statically (ApiException, JwtCompat, SsrfGuard, …) are
 * listed in the design and pinned by tests/unit/test-module-host.php.
 */
final class ModuleHost
{
    public const API = 2;

    /** Lowest level this core runs. Level 1 (modules calling core services by name) ended in core 2.0. */
    public const API_MIN = 2;

    /** Flysystem write config for FluxFiles-internal objects (private ACL on S3/R2). */
    public const INTERNAL_WRITE = StorageMetadataHandler::INTERNAL_WRITE;

    /** Extensions core refuses on every write, whatever `allowed_ext` says. */
    public const DANGEROUS_EXTENSIONS = FileManager::DANGEROUS_EXTENSIONS;

    /** Most audit entries one list call returns. */
    public const AUDIT_MAX_LIST = AuditLogStorage::MAX_LIST;

    private FileManager $fm;
    private Claims $claims;
    private DiskManager $disks;
    private MetadataRepositoryInterface $meta;
    /** @var (callable(Claims,string,string,string,string):void)|null */
    private $audit;
    private ?Mail\MailTransportInterface $mailer;
    private string $streamSecret;

    private function __construct(
        FileManager $fm,
        Claims $claims,
        DiskManager $disks,
        MetadataRepositoryInterface $meta,
        ?callable $audit,
        ?Mail\MailTransportInterface $mailer,
        #[\SensitiveParameter] string $streamSecret
    ) {
        $this->fm = $fm;
        $this->claims = $claims;
        $this->disks = $disks;
        $this->meta = $meta;
        $this->audit = $audit;
        $this->mailer = $mailer;
        $this->streamSecret = $streamSecret;
    }

    /**
     * The host for one request. $fm must come from FileManagerFactory::wire() and enforce
     * this exact $claims instance: a hand-built FileManager has no quota and no
     * fail-closed scanners, so a module writing through it would fail OPEN. Any of
     * these mistakes (also a DiskManager/metadata repository that is not the FileManager's own) is a LogicException (a host bug, never a request error).
     *
     * @param (callable(Claims $actor, string $action, string $disk, string $key, string $detail):void)|null $audit
     *        writes one audit line as $actor (the host's claims: the owner on a
     *        forPublic() host); null = auditing is a no-op
     */
    public static function for(
        FileManager $fm,
        Claims $claims,
        DiskManager $disks,
        MetadataRepositoryInterface $meta,
        ?callable $audit = null,
        ?Mail\MailTransportInterface $mailer = null,
        #[\SensitiveParameter] string $streamSecret = ''
    ): self {
        if (!$fm->isFactoryWired()) {
            throw new \LogicException('ModuleHost::for() needs a FileManager wired by FileManagerFactory');
        }
        if (!$fm->enforces($claims)) {
            throw new \LogicException('ModuleHost::for() was given Claims other than the ones its FileManager enforces');
        }
        if (!$fm->usesStores($disks, $meta)) {
            throw new \LogicException('ModuleHost::for() was given a DiskManager or metadata repository other than the ones its FileManager was built with');
        }
        return new self($fm, $claims, $disks, $meta, $audit, $mailer, $streamSecret);
    }

    /**
     * The level a module class declares: coreApi() for a VersionedModuleInterface,
     * 1 for anything older.
     *
     * @param class-string $class
     */
    public static function levelOf(string $class): int
    {
        return is_subclass_of($class, VersionedModuleInterface::class) ? (int) $class::coreApi() : 1;
    }

    // ── Identity ────────────────────────────────────────────────────────────

    public function claims(): Claims
    {
        return $this->claims;
    }

    // ── Paths ───────────────────────────────────────────────────────────────

    /** A tenant-relative path → its scoped key, refusing system and hidden paths. */
    public function validateUserPath(string $path, string $disk = ''): string
    {
        return $this->fm->access()->validateUserPath($path, $disk);
    }

    /** A scoped key a module reads from (no legal-hold check). Returns the safe key. */
    public function assertCanUse(string $disk, string $scopedPath): string
    {
        return $this->fm->access()->assertCanUseScopedPath($disk, $scopedPath);
    }

    /** A scoped key a module changes (owner_only + legal hold). Returns the safe key. */
    public function assertCanModify(string $disk, string $scopedPath): string
    {
        return $this->fm->access()->assertCanModifyScopedPath($disk, $scopedPath);
    }

    /** owner_only over a whole subtree a module walks itself. */
    public function assertCanReadTree(string $disk, string $scopedDir): void
    {
        $this->fm->access()->assertCanReadTree($disk, $scopedDir);
    }

    public function scopedKey(string $rel): string
    {
        return $this->fm->access()->scopedPath($rel);
    }

    public function relativeKey(string $key): string
    {
        return $this->fm->access()->outKey($key);
    }

    public function isVisibleKey(string $key): bool
    {
        return $this->fm->access()->isPathVisibleToToken($key);
    }

    /** Is this key FluxFiles-internal (`_fluxfiles/`, `_variants/`, sidecars)? */
    public function isReserved(string $key): bool
    {
        return ReservedPaths::isReserved($key);
    }

    public function isHeld(string $disk, string $key): bool
    {
        $this->fm->access()->assertDisk($disk);
        return $this->fm->access()->blockingHold($disk, $key) !== null;
    }

    // ── Storage ─────────────────────────────────────────────────────────────

    /** The disk's filesystem, after the disk and permission gates for `$perm`. */
    public function filesystem(string $disk, string $perm = 'read'): \League\Flysystem\FilesystemOperator
    {
        $access = $this->fm->access();
        $access->assertDisk($disk);
        $access->assertPerm($perm);
        return $this->disks->disk($disk);
    }

    /**
     * The disk's raw config. SENSITIVE: it carries the operator's S3/R2 keys and, for a
     * BYOB disk, the token's decrypted credentials. Read the fields you need; never
     * log, echo, return or store it.
     *
     * @return array<string,mixed>
     */
    public function diskConfig(string $disk): array
    {
        return $this->disks->config($disk);
    }

    /** Presigned GET URL on an S3-compatible disk, or null (not S3, or signing failed). */
    public function presignGetUrl(string $disk, string $key, int $ttl = 3600, ?string $disposition = null): ?string
    {
        return $this->disks->presignGetUrl($disk, $key, $ttl, $disposition);
    }

    /** @return iterable<int,array{key:string,rel:string,mtime:int,size:int}> */
    public function visibleFiles(string $disk, string $relRoot = '', string $perm = 'read'): iterable
    {
        return $this->fm->listing()->visibleFiles($disk, $relRoot, $perm);
    }

    // ── Writes ──────────────────────────────────────────────────────────────

    /**
     * A file arriving like a user upload (Intake's portal drop on a {@see forPublic()}
     * host): every upload check, scanner and quota applies.
     *
     * @param array{name:string,tmp_name:string,size:int,type?:string,error?:int} $file
     */
    public function upload(string $disk, string $path, array $file, bool $forceUpload = false): array
    {
        return $this->fm->uploads()->upload($disk, $path, $file, $forceUpload);
    }

    /**
     * Module-generated bytes. Runs the whole write guard (disk, permission, scope,
     * reserved and hidden paths, name and extension, owner_only, holds, quota,
     * scanners), so a forgotten assertCanModify() no longer bypasses owner_only.
     */
    public function writeFile(string $disk, string $scopedPath, string $content): void
    {
        $this->fm->uploads()->writeScopedFile($disk, $scopedPath, $content);
    }

    /**
     * Stream counterpart to writeFile(); the same guard applies.
     *
     * @param resource $stream
     */
    public function writeStream(string $disk, string $scopedPath, $stream): void
    {
        $this->fm->uploads()->writeScopedStream($disk, $scopedPath, $stream);
    }

    public function attachDerivedFile(string $disk, string $srcScopedPath, string $dstScopedPath): void
    {
        $this->fm->uploads()->attachDerivedFile($disk, $srcScopedPath, $dstScopedPath);
    }

    public function attachCopiedFile(string $srcDisk, string $srcScopedPath, string $dstDisk, string $dstScopedPath): void
    {
        $this->fm->uploads()->attachCopiedFile($srcDisk, $srcScopedPath, $dstDisk, $dstScopedPath);
    }

    /**
     * @param string[] $keys
     * @param 'trash'|'delete' $mode
     * @param callable(string,string,?ApiException):void $each
     */
    public function removeKeys(string $disk, array $keys, string $mode, callable $each): void
    {
        $this->fm->trashService()->removeKeys($disk, $keys, $mode, $each);
    }

    /**
     * @template T
     * @param callable():T $fn
     * @return T
     */
    public function withIndexBatch(string $disk, callable $fn)
    {
        return $this->fm->metaSync()->withIndexBatch($disk, $fn);
    }

    // ── Metadata / policy ───────────────────────────────────────────────────

    public function metadata(): MetadataRepositoryInterface
    {
        return $this->meta;
    }

    /** @return array<int,array{path:string,days:int,action:string}> */
    public function retentionRules(): array
    {
        return $this->claims->retentionRules;
    }

    /**
     * The audit history this token may see (live + archived, scoped and filtered like
     * `GET /api/fm/audit/export`; capped at AuditLogStorage::MAX_EXPORT). For the
     * `audit-export` module's download. Needs the `audit` permission (403
     * `permission_denied`), so a host built for a read-only token never hands out audit rows,
     * whatever route the module is called from.
     *
     * @param array{action?:?string,from?:?string,to?:?string,path?:?string,actor?:?string} $filters
     * @return array<int,array<string,mixed>>
     */
    public function auditEntries(array $filters = []): array
    {
        $this->fm->access()->assertPerm('audit');
        return (new AuditLogStorage($this->meta, $this->claims->allowedDisks))->exportAll($this->claims, $filters);
    }

    // ── Services ────────────────────────────────────────────────────────────

    /** One best-effort audit line as this host's acting user (claims()). Never throws. */
    public function audit(string $action, string $disk, string $key, string $detail = ''): void
    {
        if ($this->audit === null) {
            return;
        }
        try {
            ($this->audit)($this->claims, $action, $disk, $key, $detail);
        } catch (\Throwable $e) {
            Log::warn('[fluxfiles] module ' . $action . ' audit failed: ' . $e->getMessage());
        }
    }

    public function license(): LicenseCheckInterface
    {
        return ModuleRegistry::license();
    }

    /** The host's mail transport, or null when mail is not configured. */
    public function mailer(): ?Mail\MailTransportInterface
    {
        return $this->mailer;
    }

    /**
     * FLUXFILES_SECRET: the server's HMAC key. It signs /stream and /img tokens,
     * module-issued links (share, intake) and the main JWT itself, so treat it like a
     * password: never log, echo or store it.
     */
    public function streamSecret(): string
    {
        return $this->streamSecret;
    }

    /** var_dump()/print_r() must not show the secret, disk credentials or the claims. */
    public function __debugInfo(): array
    {
        return [
            'user' => $this->claims->userId,
            'streamSecret' => $this->streamSecret === '' ? '' : '[redacted]',
            'audit' => $this->audit !== null,
            'mailer' => $this->mailer?->name(),
        ];
    }

    // ── Public side ─────────────────────────────────────────────────────────

    /**
     * A host for a recipient request (an Intake drop) acting with $owner's claims,
     * typically decoded from the portal token. Its file manager is wired by
     * FileManagerFactory::wireForPublic(): quota, fail-closed virus/DLP scanners, version
     * hooks and stream secret exactly as core wires its own. audit() on it records
     * $owner as the actor.
     */
    public function forPublic(Claims $owner): self
    {
        $fm = FileManagerFactory::wireForPublic($owner, $this->disks, $this->meta, $this->streamSecret);
        return new self($fm, $owner, $this->disks, $this->meta, $this->audit, $this->mailer, $this->streamSecret);
    }
}
