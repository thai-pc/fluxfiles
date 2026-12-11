<?php

declare(strict_types=1);

namespace FluxFiles\Http\Handlers;

use FluxFiles\ApiException;

/** File tools: text content (read/save), zip download, archive extract, SFTP chmod, search, folder search, optimize. */
final class ToolHandlers
{
    /**
     * Config / code editor — read a file's text content, or overwrite it.
     */
    // GET /api/fm/content
    public static function content(RouteContext $c): mixed
    {
        $fm = $c->fm;
        return $fm->getContent($_GET['disk'] ?? 'local', $_GET['path'] ?? '');
    }

    // PUT /api/fm/content
    public static function saveContent(RouteContext $c): mixed
    {
        $fm = $c->fm;
        [$disk, $path, $content] = Input::fields('disk', 'path', 'content');
        return $fm->putContent((string) $disk, (string) $path, (string) $content);
    }

    /**
     * Zip download — stream a zip of the selected files/folders. Read op; bypasses
     * the JSON encoder (ZipStream sends its own headers + body, then we exit). A
     * guard/size violation in zipManifest throws before any byte → normal JSON error.
     */
    // POST /api/fm/zip
    public static function zip(RouteContext $c): mixed
    {
        $fm = $c->fm;
        $claims = $c->claims;
        $auditLog = $c->auditLog;
        $body = json_decode(file_get_contents('php://input') ?: '{}', true) ?: [];
        $zipDisk = (string) ($body['disk'] ?? 'local');
        $zipPaths = is_array($body['paths'] ?? null) ? $body['paths'] : [];
        $fm->streamZip(
            $zipDisk,
            $zipPaths,
            isset($body['name']) ? (string) $body['name'] : null,
            true,
            // A bulk download is the classic exfiltration shape, and this route
            // exits before the generic write audit below ever runs — so record it
            // here, once every guard has passed and before the first byte is sent.
            static function (array $manifest) use ($auditLog, $claims, $zipDisk, $zipPaths): void {
                try {
                    $auditLog->log(
                        $claims->userId,
                        'zip_download',
                        $zipDisk,
                        $claims->scopePath((string) ($zipPaths[0] ?? '')),
                        null,
                        null,
                        \FluxFiles\AuditPolicy::zipDetail($manifest)
                    );
                } catch (\Throwable $ignored) {
                }
            }
        );
        exit;
    }

    /**
     * Extract a zip in place (returns JSON; guarded against slip/bomb/quota/dangerous-ext).
     */
    // POST /api/fm/extract
    public static function extract(RouteContext $c): mixed
    {
        $fm = $c->fm;
        $body = json_decode(file_get_contents('php://input') ?: '{}', true) ?: [];
        return $fm->extractZip(
            (string) ($body['disk'] ?? 'local'),
            (string) ($body['path'] ?? ''),
            isset($body['dest']) ? (string) $body['dest'] : null
        );
    }

    /**
     * SFTP file permissions (chmod). Read the current mode, or set a new one.
     */
    // GET /api/fm/chmod
    public static function chmod(RouteContext $c): mixed
    {
        $fm = $c->fm;
        return $fm->getMode($_GET['disk'] ?? '', $_GET['path'] ?? '');
    }

    // POST /api/fm/chmod
    public static function setChmod(RouteContext $c): mixed
    {
        $fm = $c->fm;
        $claims = $c->claims;
        if (!$claims->allowChmod) {
            throw new ApiException('Changing permissions is not allowed', 403, 'chmod_forbidden');
        }
        [$disk, $path, $mode] = Input::fields('disk', 'path', 'mode');
        return $fm->setMode((string) $disk, (string) $path, (string) $mode);
    }

    /**
     * Search
     */
    // GET /api/fm/search
    public static function search(RouteContext $c): mixed
    {
        $metaRepo = $c->metaRepo;
        $claims = $c->claims;
        $q = $_GET['q'] ?? null;
        if ($q === null) {
            throw new ApiException('Missing search query', 400, 'missing_param');
        }
        $disk = $_GET['disk'] ?? 'local';
        $claims->requireDisk($disk);
        $claims->requirePerm('read');
        $rows = $metaRepo->search($disk, $q, \FluxFiles\QueryLimit::clamp($_GET['limit'] ?? null), $claims->pathPrefix, $claims->showHidden);
        // Strip the tenant prefix so search keys are relative to the client root,
        // matching list()/navigation (the prefix stays an internal detail).
        foreach ($rows as &$row) {
            if (isset($row['file_key'])) {
                $row['file_key'] = $claims->unscopePath((string) $row['file_key']);
            }
        }
        unset($row);
        return $rows;
    }

    /**
     * Search folders (directory index)
     */
    // GET /api/fm/search-folders
    public static function searchFolders(RouteContext $c): mixed
    {
        $metaRepo = $c->metaRepo;
        $claims = $c->claims;
        $q = $_GET['q'] ?? null;
        if ($q === null) {
            throw new ApiException('Missing search query', 400, 'missing_param');
        }
        $disk = $_GET['disk'] ?? 'local';
        $claims->requireDisk($disk);
        $claims->requirePerm('read');
        $rows = $metaRepo->searchFolders($disk, $q, \FluxFiles\QueryLimit::clamp($_GET['limit'] ?? null), $claims->pathPrefix, $claims->showHidden);
        foreach ($rows as &$row) {
            if (isset($row['dir_key'])) {
                $row['dir_key'] = $claims->unscopePath((string) $row['dir_key']);
            }
        }
        unset($row);
        return $rows;
    }

    /**
     * Optimization (FREE/core) — recompress images to WebP + compress PDFs. Opt-in
     * per token via `allow_optimize` (it replaces/deletes originals, so it's a
     * deliberate capability, not on by default); the module itself enforces write.
     */
    // POST /api/fm/optimize
    public static function optimize(RouteContext $c): mixed
    {
        $fm = $c->fm;
        $diskManager = $c->diskManager;
        $claims = $c->claims;
        if (!$claims->allowOptimize) {
            throw new ApiException('This token may not use optimization', 403, 'optimize_forbidden');
        }
        $module = new \FluxFiles\OptimizeModule();
        $body = json_decode(file_get_contents('php://input') ?: '{}', true) ?: [];
        return $module->run($fm, $diskManager, new \FluxFiles\ImageOptimizer(), $claims, $body);
    }
}
