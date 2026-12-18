<?php

declare(strict_types=1);

namespace FluxFiles\Laravel\Http;

use FluxFiles\Http\Route as CoreRoute;
use FluxFiles\Http\RouteManifest;
use FluxFiles\Laravel\Http\Controllers\FluxFilesController;
use FluxFiles\Laravel\Http\Middleware\FluxFilesAuth;
use Illuminate\Support\Facades\Route;

/**
 * The core `/api/fm/*` routes this adapter registers, read from core's route manifest
 * (docs/design/ROUTE-MANIFEST-DESIGN.md, stage 3).
 *
 * The manifest decides WHICH routes Laravel serves (every row whose `laravel` host is true) and
 * their auth posture; this class only names the controller method for each one. A route the
 * manifest gives Laravel but HANDLERS does not name is skipped at runtime (it 404s, as an
 * unlisted route always did) and fails the smoke test, so a new core route cannot be forgotten.
 */
final class RouteTable
{
    /** The manifest's op id => the FluxFilesController method that serves it. */
    public const HANDLERS = [
        'ai_tag'                 => 'aiTag',
        'ai_vision'              => 'aiVision',
        'ai.test'                => 'aiTest',
        'audit'                  => 'audit',
        'audit.export'           => 'auditExport',
        'audit.purge'            => 'auditPurge',
        'audit.verify'           => 'auditVerify',
        'backup'                 => 'backup',
        'c2pa'                   => 'c2pa',
        'c2pa.sign'              => 'c2paSign',
        'chmod.get'              => 'getChmod',
        'chmod.post'             => 'setChmod',
        'chunk.abort'            => 'chunkAbort',
        'chunk.complete'         => 'chunkComplete',
        'chunk.init'             => 'chunkInit',
        'chunk.presign'          => 'chunkPresign',
        'compliance.scorecard'   => 'complianceScorecard',
        'content.get'            => 'getContent',
        'content.put'            => 'putContent',
        'copy'                   => 'copy',
        'crop'                   => 'crop',
        'cross_copy'             => 'crossCopy',
        'cross_move'             => 'crossMove',
        'delete'                 => 'delete',
        'disk.doctor'            => 'diskDoctor',
        'duplicates'             => 'duplicates',
        'extract'                => 'extract',
        'fixity.check'           => 'fixityCheck',
        'hold'                   => 'hold',
        'hold.list'              => 'holdList',
        'hold.release'           => 'holdRelease',
        'hold.status'            => 'holdStatus',
        'img'                    => 'img',
        'import_url'             => 'importUrl',
        'intake'                 => 'intake',
        'intake.analytics'       => 'intakeAnalytics',
        'intake.info'            => 'intakeInfo',
        'intake.list'            => 'intakeList',
        'intake.page'            => 'intakePage',
        'intake.revoke'          => 'intakeRevoke',
        'intake.upload'          => 'intakeUpload',
        'lang'                   => 'langList',
        'lang.locale'            => 'langGet',
        'license'                => 'license',
        'license.status'         => 'licenseStatus',
        'license.activate'       => 'licenseActivate',
        'list'                   => 'list',
        'meta'                   => 'meta',
        'metadata.get'           => 'getMetadata',
        'metadata.put'           => 'saveMetadata',
        'metadata.delete'        => 'deleteMetadata',
        'mkdir'                  => 'mkdir',
        'modules.unavailable'    => 'modulesUnavailable',
        'move'                   => 'move',
        'notify.mute'            => 'notifyMute',
        'notify.run'             => 'notifyRun',
        'notify.test'            => 'notifyTest',
        'ocr'                    => 'ocr',
        'optimize'               => 'optimize',
        'presign'                => 'presign',
        'quota'                  => 'quota',
        'rename'                 => 'rename',
        'retention.run'          => 'retentionRun',
        'search'                 => 'search',
        'search_folders'         => 'searchFolders',
        'share'                  => 'share',
        'share.analytics'        => 'shareAnalytics',
        'share.file'             => 'shareFile',
        'share.info'             => 'shareInfo',
        'share.list'             => 'shareList',
        'share.page'             => 'sharePage',
        'share.revoke'           => 'shareRevoke',
        'share.unlock'           => 'shareUnlock',
        'stream'                 => 'stream',
        'trash'                  => 'trash',
        'trash.empty'            => 'trashEmpty',
        'trash.list'             => 'trashList',
        'trash.purge'            => 'trashPurge',
        'trash.restore'          => 'trashRestore',
        'upload'                 => 'upload',
        'usage'                  => 'usage',
        'versions'               => 'versions',
        'versions.restore'       => 'versionsRestore',
        'virus.scan'             => 'virusScan',
        'watermark'              => 'watermark',
        'watermark.remove'       => 'watermarkRemove',
        'webhooks.test'          => 'webhooksTest',
        'zip'                    => 'zip',
    ];

    /**
     * Public routes that stay inside the session ('web') middleware group and only drop the auth
     * layers: the UI fetches its translations WITHOUT its Bearer, and FluxFilesAuth no longer
     * mints a token for a Bearer-less request unless a claims resolver is configured.
     */
    public const SESSION_PUBLIC = ['lang', 'lang.locale'];

    /** @return list<array{0: CoreRoute, 1: string}> each Laravel-served manifest row with its controller method */
    public static function routes(): array
    {
        $out = [];
        foreach (RouteManifest::all() as $route) {
            if ($route->servedBy('laravel') && isset(self::HANDLERS[$route->op])) {
                $out[] = [$route, self::HANDLERS[$route->op]];
            }
        }
        return $out;
    }

    /**
     * The routes inside the FluxFilesAuth group (routes/fluxfiles.php): every bearer route, plus
     * the session-public translations with the auth layers removed.
     */
    public static function registerProxied(): void
    {
        foreach (self::routes() as [$route, $action]) {
            if ($route->auth === 'bearer') {
                Route::match([$route->method], self::uri($route), [FluxFilesController::class, $action]);
            } elseif (in_array($route->op, self::SESSION_PUBLIC, true)) {
                Route::match([$route->method], self::uri($route), [FluxFilesController::class, $action])
                    ->withoutMiddleware(['auth', FluxFilesAuth::class]);
            }
        }
    }

    /**
     * The routes outside every middleware group, not even 'web' (FluxFilesServiceProvider):
     * Share/Intake recipient routes and pages, authenticated only by the share/portal token, and
     * the gated media routes, reached with a per-file signed token in the query string. 'web'
     * applies CSRF verification, which would 403 an external POST (share/unlock,
     * intake/upload), and the FluxFilesAuth group would 401 the very people these links are for.
     * See FluxFilesController::publicLink() before "tightening" these into the auth group.
     */
    public static function registerPublic(string $prefix): void
    {
        foreach (self::routes() as [$route, $action]) {
            if (($route->auth === 'public' && !in_array($route->op, self::SESSION_PUBLIC, true)) || $route->auth === 'media') {
                Route::prefix($prefix)->match([$route->method], self::uri($route), [FluxFilesController::class, $action]);
            }
        }
    }

    /** '/api/fm/lang/{locale}' → 'lang/{locale}' (the group/prefix supplies the rest). */
    private static function uri(CoreRoute $route): string
    {
        return substr($route->path, strlen('/api/fm/'));
    }
}
