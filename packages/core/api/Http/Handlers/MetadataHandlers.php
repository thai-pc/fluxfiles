<?php

declare(strict_types=1);

namespace FluxFiles\Http\Handlers;

use FluxFiles\ApiException;
use FluxFiles\Claims;
use FluxFiles\DiskManager;
use FluxFiles\FileManager;
use FluxFiles\MetadataFields;
use FluxFiles\MetadataRepositoryInterface;

/** File metadata: the stat-like summary (/meta), the editable title/alt/caption/tags record (/metadata), and the DB-backend export/import. */
final class MetadataHandlers
{
    // GET /api/fm/meta
    public static function meta(RouteContext $c): mixed
    {
        $fm = $c->fm;
        $path = $_GET['path'] ?? null;
        if ($path === null) {
            throw new ApiException('Missing path parameter', 400, 'missing_param');
        }
        return $fm->fileMeta($_GET['disk'] ?? 'local', $path);
    }

    // GET /api/fm/metadata
    public static function get(RouteContext $c): mixed
    {
        $fm = $c->fm;
        $metaRepo = $c->metaRepo;
        $claims = $c->claims;
        return self::handleGetMetadata($metaRepo, $claims, $fm);
    }

    // PUT /api/fm/metadata
    public static function save(RouteContext $c): mixed
    {
        $fm = $c->fm;
        $metaRepo = $c->metaRepo;
        $diskManager = $c->diskManager;
        $claims = $c->claims;
        return self::handleSaveMetadata($metaRepo, $diskManager, $claims, $fm);
    }

    // DELETE /api/fm/metadata
    public static function delete(RouteContext $c): mixed
    {
        $fm = $c->fm;
        $metaRepo = $c->metaRepo;
        $claims = $c->claims;
        return self::handleDeleteMetadata($metaRepo, $claims, $fm);
    }

    /**
     * Metadata export/import (FREE/core, DB backend only) — bulk backup/restore
     * for FLUXFILES_STORAGE_BACKEND=db (docs/design/DB-STORAGE-MIGRATION-DESIGN.md §7).
     * Per-tenant, not admin-only: a scoped token exports/imports only its own
     * pathPrefix/owner, the same trust model as every other disk-scoped route —
     * unlike /audit/purge, this data belongs to the tenant, not the whole disk.
     */
    // GET /api/fm/metadata/export
    public static function export(RouteContext $c): mixed
    {
        $fm = $c->fm;
        $claims = $c->claims;
        $dbConn = $c->dbConn;
        if (!$claims->hasPerm('read')) {
            throw new ApiException('Permission denied', 403, 'forbidden');
        }
        if ($dbConn === null) {
            throw new ApiException('Metadata export requires FLUXFILES_STORAGE_BACKEND=db', 501, 'metadata_export_unavailable');
        }
        $disk = (string) ($_GET['disk'] ?? 'local');
        if (!$claims->hasDisk($disk)) {
            throw new ApiException('Disk not allowed', 403, 'disk_not_allowed');
        }
        $requestedPrefix = trim((string) ($_GET['prefix'] ?? ''), '/');
        $tenantPrefix = trim($claims->pathPrefix, '/');
        if ($requestedPrefix !== '' && !$claims->isPathInScope($requestedPrefix)) {
            throw new ApiException('Prefix out of scope', 403, 'forbidden');
        }
        // A scoped token's tenantPrefix always wins — an unscoped token may
        // additionally narrow itself via ?prefix=, but a scoped one cannot widen.
        $effectivePrefix = $tenantPrefix !== '' ? $tenantPrefix : $requestedPrefix;
        $ownerFilter = $claims->ownerOnly ? $claims->userId : null;
        $format = ((string) ($_GET['format'] ?? 'ndjson')) === 'csv' ? 'csv' : 'ndjson';

        // A bulk read of every path/owner/hash under the prefix: record who pulled it (best-effort,
        // like disk_doctor; the handler streams and exits, so the proxy audit never sees it).
        try {
            $c->auditLog->log($claims->userId, 'metadata_export', $disk, $effectivePrefix, null, null, null);
        } catch (\Throwable $ignored) {
        }
        $exporter = new \FluxFiles\Db\MetadataExporter($dbConn);
        $filename = 'metadata-export-' . preg_replace('/[^a-zA-Z0-9_-]/', '_', $disk) . '.' . $format;
        header('Content-Type: ' . ($format === 'csv' ? 'text/csv' : 'application/x-ndjson') . '; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        $out = fopen('php://output', 'w');
        // Same visibility as a listing: no dotfiles without show_hidden (their path,
        // size and content hash would leak), no reserved system paths.
        // BYOB rows are keyed by storage location (DiskManager::storageKey), not by the tenant's disk label:
        // without it a BYOB export was empty, and two tenants sharing a label shared one namespace here.
        $exporter->streamTo($out, $c->diskManager->storageKey($disk), $format, $effectivePrefix, $ownerFilter, fn (string $p): bool => $fm->isPathVisibleToToken($p), $disk);
        fclose($out);
        exit;
    }

    // POST /api/fm/metadata/import
    public static function import(RouteContext $c): mixed
    {
        $fm = $c->fm;
        $claims = $c->claims;
        $dbConn = $c->dbConn;
        if (!$claims->hasPerm('write')) {
            throw new ApiException('Permission denied', 403, 'forbidden');
        }
        if ($dbConn === null) {
            throw new ApiException('Metadata import requires FLUXFILES_STORAGE_BACKEND=db', 501, 'metadata_import_unavailable');
        }
        $body = json_decode(file_get_contents('php://input') ?: '{}', true) ?: [];
        $disk = (string) ($body['disk'] ?? 'local');
        if (!$claims->hasDisk($disk)) {
            throw new ApiException('Disk not allowed', 403, 'disk_not_allowed');
        }
        $entries = is_array($body['entries'] ?? null) ? $body['entries'] : [];
        if ($entries === []) {
            throw new ApiException('entries must be a non-empty array', 400, 'missing_param');
        }
        // Canonicalize each row's path before it's scope-checked/hashed/stored —
        // isPathInScope() only validates, it doesn't sanitize (see Claims::
        // normalizeKey()'s doc-comment), so an un-normalized "a/../b" would
        // both pass a naive check and land in file_metadata under a path_hash
        // that no normal GET /metadata lookup (which now normalizes too) could
        // ever reach again.
        foreach ($entries as &$entry) {
            if (is_array($entry) && isset($entry['path'])) {
                $entry['path'] = $claims->normalizeKey((string) $entry['path']);
            }
        }
        unset($entry);
        $importer = new \FluxFiles\Db\MetadataImporter($dbConn);
        $result = $importer->import($c->diskManager->storageKey($disk), $entries, function (string $path) use ($claims, $fm, $disk): bool {
            if (!$claims->isPathInScope($path)) {
                return false;
            }
            try {
                $fm->assertCanModifyScopedPath($disk, $path);
                return true;
            } catch (ApiException $e) {
                return false;
            }
        }, $claims->ownerOnly ? $claims->userId : null);
        if ($result['errors'] !== []) {
            // Only type errors: say so, not "out of scope".
            $types = array_column($result['errors'], 'error');
            if (array_unique($types) === ['invalid_metadata']) {
                throw new ApiException('Invalid metadata field', 422, 'invalid_metadata', ['field' => (string) ($result['errors'][0]['field'] ?? ''), 'errors' => $result['errors']]);
            }
            throw new ApiException('Import rejected — one or more rows are out of scope or invalid', 422, 'metadata_import_rejected', ['errors' => $result['errors']]);
        }
        return $result;
    }

    private static function handleGetMetadata(MetadataRepositoryInterface $metaRepo, \FluxFiles\Claims $claims, FileManager $fm): ?array
    {
        $disk = $_GET['disk'] ?? null;
        $key  = $_GET['key'] ?? null;
        if ($disk === null) {
            throw new ApiException('Missing disk parameter', 400, 'missing_param');
        }
        if ($key === null) {
            throw new ApiException('Missing key parameter', 400, 'missing_param');
        }
        $claims->requireDisk($disk);
        $claims->requirePerm('read');
        // The UI sends the RELATIVE key list() handed it (the tenant prefix is an
        // internal detail), so a prefixed tenant used to get 403 path_denied on every
        // metadata read/save/delete. scopePath() prefixes it — idempotent for an
        // already-scoped key — and refuses a sibling tenant's path (403 path_denied).
        $key = $claims->scopePath((string) $key);
        // Normalize BEFORE building any downstream path — isPathInScope() only
        // validates, it doesn't sanitize. See validateScopedPath()'s doc-comment.
        // and refuse a dotfile path the token can't see (show_hidden), as fileMeta() does.
        $key = $fm->assertCanReadScopedPath($key, (string) $disk);
        return $metaRepo->get($disk, $key);
    }

    private static function handleSaveMetadata(MetadataRepositoryInterface $metaRepo, DiskManager $diskManager, \FluxFiles\Claims $claims, FileManager $fm): array
    {
        $raw = file_get_contents('php://input');
        $body = json_decode($raw, true);

        if (!is_array($body)) {
            throw new ApiException('Invalid JSON body', 400, 'invalid_json');
        }

        $disk = $body['disk'] ?? null;
        $key  = $body['key'] ?? null;
        if ($disk === null) {
            throw new ApiException('Missing disk', 400, 'missing_param');
        }
        if ($key === null) {
            throw new ApiException('Missing key', 400, 'missing_param');
        }
        $claims->requireDisk($disk);
        $claims->requirePerm('write');
        // The UI sends the RELATIVE key list() handed it (the tenant prefix is an
        // internal detail), so a prefixed tenant used to get 403 path_denied on every
        // metadata read/save/delete. scopePath() prefixes it — idempotent for an
        // already-scoped key — and refuses a sibling tenant's path (403 path_denied).
        $key = $claims->scopePath((string) $key);
        // Normalize BEFORE building any downstream path — see validateScopedPath().
        $key = $fm->assertCanModifyScopedPath($disk, $key);

        // Text or null only (tags may be a list of strings, joined as the UI does):
        // an array stored here broke every later search on the disk.
        $data = MetadataFields::fromInput($body);

        $metaRepo->save($disk, $key, $data);
        $metaRepo->syncToS3Tags($disk, $key, $data, $diskManager);

        return ['saved' => true];
    }

    private static function handleDeleteMetadata(MetadataRepositoryInterface $metaRepo, \FluxFiles\Claims $claims, FileManager $fm): array
    {
        [$disk, $key] = Input::fields('disk', 'key');
        $claims->requireDisk($disk);
        $claims->requirePerm('write');
        // The UI sends the RELATIVE key list() handed it (the tenant prefix is an
        // internal detail), so a prefixed tenant used to get 403 path_denied on every
        // metadata read/save/delete. scopePath() prefixes it — idempotent for an
        // already-scoped key — and refuses a sibling tenant's path (403 path_denied).
        $key = $claims->scopePath((string) $key);
        // Normalize BEFORE building any downstream path — see validateScopedPath().
        $key = $fm->assertCanModifyScopedPath($disk, $key);
        $metaRepo->delete($disk, $key);
        return ['deleted' => true];
    }
}
