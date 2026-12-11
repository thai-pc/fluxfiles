<?php

declare(strict_types=1);

namespace FluxFiles\Http\Handlers;

use FluxFiles\ApiException;
use FluxFiles\Claims;

/** Chunked uploads (S3 multipart): init, presign a part, complete, abort. */
final class ChunkHandlers
{
    /**
     * Chunk upload. S3 multipart sends the bytes browser→S3 on presigned URLs, so they
     * never reach this server and CANNOT be scanned. A tenant that asked for virus
     * scanning must not have an unscannable side door: refuse the route rather than
     * let it quietly become the way around the scanner. Same for DLP; the two claims
     * are orthogonal, so each check stands on its own. Load-bearing: do not relax.
     */
    public static function refuseUnscannable(Claims $claims): void
    {
        if ($claims->allowVirusScan) {
            throw new ApiException(
                'Chunked upload cannot be virus-scanned — use the standard upload, or turn off allow_virus_scan',
                409,
                'virus_unscannable'
            );
        }
        if ($claims->allowDlpScan) {
            throw new ApiException(
                'Chunked upload cannot be scanned for PII — use the standard upload, or turn off allow_dlp_scan',
                409,
                'dlp_unscannable'
            );
        }
    }

    // POST /api/fm/chunk/init
    public static function init(RouteContext $c): mixed
    {
        self::refuseUnscannable($c->claims);
        $fm = $c->fm;
        $claims = $c->claims;
        $chunker = $c->chunker;
        $quotaManager = $c->quotaManager;
        return handleChunkInit($chunker, $claims, $fm, $quotaManager);
    }

    // POST /api/fm/chunk/presign
    public static function presign(RouteContext $c): mixed
    {
        self::refuseUnscannable($c->claims);
        $fm = $c->fm;
        $claims = $c->claims;
        $chunker = $c->chunker;
        return handleChunkPresign($chunker, $claims, $fm);
    }

    // POST /api/fm/chunk/complete
    public static function complete(RouteContext $c): mixed
    {
        self::refuseUnscannable($c->claims);
        $fm = $c->fm;
        $metaRepo = $c->metaRepo;
        $diskManager = $c->diskManager;
        $claims = $c->claims;
        $chunker = $c->chunker;
        $quotaManager = $c->quotaManager;
        return handleChunkComplete($chunker, $claims, $fm, $metaRepo, $diskManager, $quotaManager);
    }

    // POST /api/fm/chunk/abort
    public static function abort(RouteContext $c): mixed
    {
        self::refuseUnscannable($c->claims);
        $fm = $c->fm;
        $claims = $c->claims;
        $chunker = $c->chunker;
        return handleChunkAbort($chunker, $claims, $fm);
    }
}
