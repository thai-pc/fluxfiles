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
 * is a thin delegate to whichever core service owns that part today, so splitting
 * FileManager later changes what is behind a method, never its name or signature.
 *
 * Core helpers modules call statically (ApiException, JwtCompat, SsrfGuard, …) are
 * listed in the design and pinned by tests/unit/test-module-host.php.
 */
final class ModuleHost
{
    public const API = 2;

    /** Lowest level this core still runs. Raised to API in core 2.0. */
    public const API_MIN = 1;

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
     * fail-closed scanners, so a module writing through it would fail OPEN. Either
     * mistake is a LogicException (a host bug, never a request error).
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
        return $this->fm->validateUserPath($path, $disk);
    }

    /** A scoped key a module reads from (no legal-hold check). Returns the safe key. */
    public function assertCanUse(string $disk, string $scopedPath): string
    {
        return $this->fm->assertCanUseScopedPath($disk, $scopedPath);
    }

    /** A scoped key a module changes (owner_only + legal hold). Returns the safe key. */
    public function assertCanModify(string $disk, string $scopedPath): string
    {
        return $this->fm->assertCanModifyScopedPath($disk, $scopedPath);
    }

    /** owner_only over a whole subtree a module walks itself. */
    public function assertCanReadTree(string $disk, string $scopedDir): void
    {
        $this->fm->assertCanReadTree($disk, $scopedDir);
    }

    public function scopedKey(string $rel): string
    {
        return $this->fm->scopedKey($rel);
    }

    public function relativeKey(string $key): string
    {
        return $this->fm->relativeKey($key);
    }

    public function isVisibleKey(string $key): bool
    {
        return $this->fm->isVisibleKey($key);
    }

    /** Is this key FluxFiles-internal (`_fluxfiles/`, `_variants/`, sidecars)? */
    public function isReserved(string $key): bool
    {
        return ReservedPaths::isReserved($key);
    }

    public function isHeld(string $disk, string $key): bool
    {
        return $this->fm->isHeld($disk, $key);
    }

    // ── Storage ─────────────────────────────────────────────────────────────

    /** The disk's filesystem, after the disk and permission gates for `$perm`. */
    public function filesystem(string $disk, string $perm = 'read'): \League\Flysystem\FilesystemOperator
    {
        return $this->fm->filesystemFor($disk, $perm);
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
        return $this->fm->visibleFiles($disk, $relRoot, $perm);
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
        return $this->fm->upload($disk, $path, $file, $forceUpload);
    }

    /**
     * Module-generated bytes. Runs the whole write guard (disk, permission, scope,
     * reserved and hidden paths, name and extension, owner_only, holds, quota,
     * scanners), so a forgotten assertCanModify() no longer bypasses owner_only.
     */
    public function writeFile(string $disk, string $scopedPath, string $content): void
    {
        $this->fm->writeScopedFile($disk, $scopedPath, $content);
    }

    /**
     * Stream counterpart to writeFile(); the same guard applies.
     *
     * @param resource $stream
     */
    public function writeStream(string $disk, string $scopedPath, $stream): void
    {
        $this->fm->writeScopedStream($disk, $scopedPath, $stream);
    }

    public function attachDerivedFile(string $disk, string $srcScopedPath, string $dstScopedPath): void
    {
        $this->fm->attachDerivedFile($disk, $srcScopedPath, $dstScopedPath);
    }

    public function attachCopiedFile(string $srcDisk, string $srcScopedPath, string $dstDisk, string $dstScopedPath): void
    {
        $this->fm->attachCopiedFile($srcDisk, $srcScopedPath, $dstDisk, $dstScopedPath);
    }

    /**
     * @param string[] $keys
     * @param 'trash'|'delete' $mode
     * @param callable(string,string,?ApiException):void $each
     */
    public function removeKeys(string $disk, array $keys, string $mode, callable $each): void
    {
        $this->fm->removeKeys($disk, $keys, $mode, $each);
    }

    /**
     * @template T
     * @param callable():T $fn
     * @return T
     */
    public function withIndexBatch(string $disk, callable $fn)
    {
        return $this->fm->withIndexBatch($disk, $fn);
    }

    // ── Metadata / policy ───────────────────────────────────────────────────

    public function metadata(): MetadataRepositoryInterface
    {
        return $this->meta;
    }

    /** @return array<int,array{path:string,days:int,action:string}> */
    public function retentionRules(): array
    {
        return $this->fm->retentionRules();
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
