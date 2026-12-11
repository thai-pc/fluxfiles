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

/** What a standalone route handler gets: the services index.php built for this request. */
final class RouteContext
{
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
    ) {
    }
}
