<?php

declare(strict_types=1);

namespace FluxFiles\Http\Handlers;

use FluxFiles\Http\RouteManifest;

/**
 * Route manifest op → the handler that serves it in the standalone app (stage 3 of
 * docs/design/ROUTE-MANIFEST-DESIGN.md). index.php's routeRequest() serves every bearer
 * route through here. CI (test-route-manifest.php) holds the keys to exactly the manifest's
 * core bearer routes (tus is dispatched before routeRequest), every handler to an existing
 * public static method, and routeRequest() to have no route branch of its own.
 */
final class Registry
{
    /** @var array<string,array{class-string,string}> */
    public const HANDLERS = [
        // files
        'list'       => [FileHandlers::class, 'list'],
        'upload'     => [FileHandlers::class, 'upload'],
        'import_url' => [FileHandlers::class, 'importUrl'],
        'delete'     => [FileHandlers::class, 'delete'],
        'rename'     => [FileHandlers::class, 'rename'],
        'move'       => [FileHandlers::class, 'move'],
        'copy'       => [FileHandlers::class, 'copy'],
        'mkdir'      => [FileHandlers::class, 'mkdir'],
        'cross_copy' => [FileHandlers::class, 'crossCopy'],
        'cross_move' => [FileHandlers::class, 'crossMove'],
        // trash
        'trash'         => [TrashHandlers::class, 'trash'],
        'trash.restore' => [TrashHandlers::class, 'restore'],
        'trash.list'    => [TrashHandlers::class, 'list'],
        'trash.purge'   => [TrashHandlers::class, 'purge'],
        'trash.empty'   => [TrashHandlers::class, 'empty'],
        // metadata
        'meta'            => [MetadataHandlers::class, 'meta'],
        'metadata.get'    => [MetadataHandlers::class, 'get'],
        'metadata.put'    => [MetadataHandlers::class, 'save'],
        'metadata.delete' => [MetadataHandlers::class, 'delete'],
        'metadata.export' => [MetadataHandlers::class, 'export'],
        'metadata.import' => [MetadataHandlers::class, 'import'],
        // editing
        'presign'          => [EditHandlers::class, 'presign'],
        'crop'             => [EditHandlers::class, 'crop'],
        'watermark'        => [EditHandlers::class, 'watermark'],
        'watermark.remove' => [EditHandlers::class, 'removeWatermark'],
        'ai_tag'           => [EditHandlers::class, 'aiTag'],
        // file tools
        'content.get'    => [ToolHandlers::class, 'content'],
        'content.put'    => [ToolHandlers::class, 'saveContent'],
        'zip'            => [ToolHandlers::class, 'zip'],
        'extract'        => [ToolHandlers::class, 'extract'],
        'chmod.get'      => [ToolHandlers::class, 'chmod'],
        'chmod.post'     => [ToolHandlers::class, 'setChmod'],
        'search'         => [ToolHandlers::class, 'search'],
        'search_folders' => [ToolHandlers::class, 'searchFolders'],
        'optimize'       => [ToolHandlers::class, 'optimize'],
        // licence
        'license'             => [LicenseHandlers::class, 'license'],
        'license.status'      => [LicenseHandlers::class, 'status'],
        'license.activate'    => [LicenseHandlers::class, 'activate'],
        'modules.unavailable' => [LicenseHandlers::class, 'unavailableModules'],
        // share + intake (operator side; the public side is PublicRoutes)
        'share'            => [SharingHandlers::class, 'share'],
        'share.list'       => [SharingHandlers::class, 'shareList'],
        'share.revoke'     => [SharingHandlers::class, 'shareRevoke'],
        'share.analytics'  => [SharingHandlers::class, 'shareAnalytics'],
        'intake'           => [SharingHandlers::class, 'intake'],
        'intake.list'      => [SharingHandlers::class, 'intakeList'],
        'intake.revoke'    => [SharingHandlers::class, 'intakeRevoke'],
        'intake.analytics' => [SharingHandlers::class, 'intakeAnalytics'],
        // paid-module tools and connection tests
        'versions'         => [ModuleHandlers::class, 'versions'],
        'versions.restore' => [ModuleHandlers::class, 'versionRestore'],
        'webhooks.test'    => [ModuleHandlers::class, 'webhookTest'],
        'notify.test'      => [ModuleHandlers::class, 'notifyTest'],
        'notify.run'       => [ModuleHandlers::class, 'notifyRun'],
        'notify.mute'      => [ModuleHandlers::class, 'notifyMute'],
        'ai.test'          => [ModuleHandlers::class, 'aiTest'],
        'ai_vision'        => [ModuleHandlers::class, 'aiVision'],
        'virus.scan'       => [ModuleHandlers::class, 'virusScan'],
        'ocr'              => [ModuleHandlers::class, 'ocr'],
        'backup'           => [ModuleHandlers::class, 'backup'],
        'c2pa'             => [ModuleHandlers::class, 'c2paVerify'],
        'c2pa.sign'        => [ModuleHandlers::class, 'c2paSign'],
        // usage
        'quota'      => [UsageHandlers::class, 'quota'],
        'usage'      => [UsageHandlers::class, 'usage'],
        'duplicates' => [UsageHandlers::class, 'duplicates'],
        // audit, compliance, retention, legal hold
        'audit'                => [ComplianceHandlers::class, 'audit'],
        'compliance.scorecard' => [ComplianceHandlers::class, 'scorecard'],
        'audit.export'         => [ComplianceHandlers::class, 'auditExport'],
        'retention.run'        => [ComplianceHandlers::class, 'retentionRun'],
        'fixity.check'         => [ComplianceHandlers::class, 'fixityCheck'],
        'audit.verify'         => [ComplianceHandlers::class, 'auditVerify'],
        'audit.purge'          => [ComplianceHandlers::class, 'auditPurge'],
        'hold.status'          => [ComplianceHandlers::class, 'holdStatus'],
        'hold'                 => [ComplianceHandlers::class, 'hold'],
        'hold.release'         => [ComplianceHandlers::class, 'holdRelease'],
        'hold.list'            => [ComplianceHandlers::class, 'holdList'],
        'disk.doctor'          => [ComplianceHandlers::class, 'diskDoctor'],
        // chunked (S3 multipart) uploads
        'chunk.init'     => [ChunkHandlers::class, 'init'],
        'chunk.presign'  => [ChunkHandlers::class, 'presign'],
        'chunk.complete' => [ChunkHandlers::class, 'complete'],
        'chunk.abort'    => [ChunkHandlers::class, 'abort'],
    ];

    /** The handler of this request, or null when its route is still served by index.php. */
    public static function for(string $method, string $uri): ?callable
    {
        $route = RouteManifest::find($method, $uri);
        if ($route === null || !isset(self::HANDLERS[$route->op])) {
            return null;
        }
        return self::HANDLERS[$route->op];
    }
}
