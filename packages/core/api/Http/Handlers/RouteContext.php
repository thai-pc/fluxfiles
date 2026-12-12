<?php

declare(strict_types=1);

namespace FluxFiles\Http\Handlers;

use FluxFiles\AiTagger;
use FluxFiles\AuditLogStorage;
use FluxFiles\ChunkUploader;
use FluxFiles\Claims;
use FluxFiles\Db\Connection;
use FluxFiles\DiskManager;
use FluxFiles\FileManager;
use FluxFiles\MetadataRepositoryInterface;
use FluxFiles\QuotaManager;
use FluxFiles\RequestLicense;

/** What a standalone route handler gets: the services index.php built for this request. */
final class RouteContext
{
    /** This request's licence: one resolution (one Ed25519 verify) shared by every gate. */
    public readonly RequestLicense $license;

    public function __construct(
        public readonly string $method,
        public readonly string $uri,
        public readonly FileManager $fm,
        public readonly MetadataRepositoryInterface $metaRepo,
        public readonly DiskManager $diskManager,
        public readonly Claims $claims,
        public readonly AuditLogStorage $auditLog,
        public readonly ChunkUploader $chunker,
        public readonly QuotaManager $quotaManager,
        public readonly ?Connection $dbConn = null,
        public readonly ?AiTagger $aiTagger = null,
        ?RequestLicense $license = null,
    ) {
        $this->license = $license ?? new RequestLicense();
    }
}
