<?php

use FluxFiles\Laravel\Http\Controllers\FluxFilesController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| FluxFiles API Routes (proxy mode)
|--------------------------------------------------------------------------
|
| These routes proxy all FluxFiles API endpoints through Laravel,
| so there's no need to deploy FluxFiles as a separate server.
|
*/

// Language routes (public, no auth needed). The UI fetches these WITHOUT its
// Bearer, so they must also skip FluxFilesAuth — which no longer mints a token
// for a Bearer-less request unless a claims resolver is configured.
Route::get('lang', [FluxFilesController::class, 'langList'])
    ->withoutMiddleware(['auth', \FluxFiles\Laravel\Http\Middleware\FluxFilesAuth::class]);
Route::get('lang/{locale}', [FluxFilesController::class, 'langGet'])
    ->withoutMiddleware(['auth', \FluxFiles\Laravel\Http\Middleware\FluxFilesAuth::class]);

// API routes
Route::get('list', [FluxFilesController::class, 'list']);
Route::post('upload', [FluxFilesController::class, 'upload']);
Route::post('import-url', [FluxFilesController::class, 'importUrl']);
Route::delete('delete', [FluxFilesController::class, 'delete']);
Route::post('rename', [FluxFilesController::class, 'rename']);
Route::post('move', [FluxFilesController::class, 'move']);
Route::post('copy', [FluxFilesController::class, 'copy']);
Route::post('mkdir', [FluxFilesController::class, 'mkdir']);
Route::post('cross-copy', [FluxFilesController::class, 'crossCopy']);
Route::post('cross-move', [FluxFilesController::class, 'crossMove']);
Route::post('crop', [FluxFilesController::class, 'crop']);
Route::post('watermark', [FluxFilesController::class, 'watermark']);
Route::post('watermark/remove', [FluxFilesController::class, 'watermarkRemove']);
Route::post('ai-tag', [FluxFilesController::class, 'aiTag']);
Route::post('ai/test', [FluxFilesController::class, 'aiTest']);
Route::post('presign', [FluxFilesController::class, 'presign']);
Route::get('meta', [FluxFilesController::class, 'meta']);

// Metadata
Route::get('metadata', [FluxFilesController::class, 'getMetadata']);
Route::put('metadata', [FluxFilesController::class, 'saveMetadata']);
Route::delete('metadata', [FluxFilesController::class, 'deleteMetadata']);

// Search
Route::get('search', [FluxFilesController::class, 'search']);
Route::get('search-folders', [FluxFilesController::class, 'searchFolders']);

// Trash (soft-delete) — gated by the 'delete' permission inside FileManager
Route::post('trash', [FluxFilesController::class, 'trash']);
Route::post('trash/restore', [FluxFilesController::class, 'trashRestore']);
Route::get('trash/list', [FluxFilesController::class, 'trashList']);
Route::post('trash/purge', [FluxFilesController::class, 'trashPurge']);
Route::post('trash/empty', [FluxFilesController::class, 'trashEmpty']);

// Bucket Doctor — diagnose a disk backend (creds/permissions/CORS/presign)
Route::get('disk/doctor', [FluxFilesController::class, 'diskDoctor']);

// Quota
Route::get('quota', [FluxFilesController::class, 'quota']);
Route::get('usage', [FluxFilesController::class, 'usage']);
Route::get('duplicates', [FluxFilesController::class, 'duplicates']);

// Commercial edition / license status (server-wide; free core → edition:free)
Route::get('license', [FluxFilesController::class, 'license']);
// Operator licence panel: per paid module, the missing step (audit perm + unscoped token only)
Route::get('license/status', [FluxFilesController::class, 'licenseStatus']);
// Paid modules this token enables but the server cannot serve (the UI hides their buttons)
Route::get('modules/unavailable', [FluxFilesController::class, 'modulesUnavailable']);

// Optimization (paid module; gated by ModuleRegistry → 501/402/403 when not entitled)
Route::post('optimize', [FluxFilesController::class, 'optimize']);

// Config / code editor (works on any disk)
Route::get('content', [FluxFilesController::class, 'getContent']);
Route::put('content', [FluxFilesController::class, 'putContent']);

// Extract a zip in place (works on any disk; returns JSON)
Route::post('extract', [FluxFilesController::class, 'extract']);

// Download a selection as a streamed zip. The UI's `canZip` gate defaults to ON
// (allow_zip defaults true in Claims), so the toolbar's "Download ZIP" button
// renders in proxy mode too — it 404'd here until this route existed.
Route::post('zip', [FluxFilesController::class, 'zip']);

// SFTP file permissions. SFTP reaches proxy mode via a BYOB sftp disk in the
// token, so it is proxied.
Route::get('chmod', [FluxFilesController::class, 'getChmod']);
Route::post('chmod', [FluxFilesController::class, 'setChmod']);

// Audit
Route::get('audit', [FluxFilesController::class, 'audit']);

// Compliance Readiness Scorecard (free/core) — read-only capability checklist,
// gated by the 'audit' perm, not a module/license check on the route itself.
Route::get('compliance/scorecard', [FluxFilesController::class, 'complianceScorecard']);

// Audit export/purge (paid module)
Route::get('audit/export', [FluxFilesController::class, 'auditExport']);
Route::get('audit/verify', [FluxFilesController::class, 'auditVerify']);
Route::post('fixity/check', [FluxFilesController::class, 'fixityCheck']);
Route::post('retention/run', [FluxFilesController::class, 'retentionRun']);
Route::post('audit/purge', [FluxFilesController::class, 'auditPurge']);

// Legal hold (paid module) — place/release/list are gated; status is free/core
// visibility. Enforcement itself lives inside FileManager, inherited from core.
Route::get('hold/status', [FluxFilesController::class, 'holdStatus']);
Route::post('hold', [FluxFilesController::class, 'hold']);
Route::post('hold/release', [FluxFilesController::class, 'holdRelease']);
Route::get('hold/list', [FluxFilesController::class, 'holdList']);

// Webhooks (paid module) — send a test ping to the configured endpoint
Route::post('webhooks/test', [FluxFilesController::class, 'webhooksTest']);

// E-mail notices (Intake/Share modules) — test the transport, run the sweep, mute one record
Route::post('notify/test', [FluxFilesController::class, 'notifyTest']);
Route::post('notify/run', [FluxFilesController::class, 'notifyRun']);
Route::post('notify/mute', [FluxFilesController::class, 'notifyMute']);

// File versioning (paid module) — list prior versions of a file / restore one
Route::get('versions', [FluxFilesController::class, 'versions']);
Route::post('versions/restore', [FluxFilesController::class, 'versionsRestore']);

// AI Vision / OCR / Backup Bridge / C2PA (paid modules)
Route::post('ai-vision', [FluxFilesController::class, 'aiVision']);
Route::post('ocr', [FluxFilesController::class, 'ocr']);
Route::post('virus/scan', [FluxFilesController::class, 'virusScan']);
Route::post('backup', [FluxFilesController::class, 'backup']);
Route::post('c2pa', [FluxFilesController::class, 'c2pa']);
Route::post('c2pa/sign', [FluxFilesController::class, 'c2paSign']);

// Share + Intake (paid module) — operator side: create/list/revoke/analytics.
// The public recipient routes (share/info, share/unlock, share/file, intake/info,
// intake/upload) and the recipient landing pages are registered separately in
// FluxFilesServiceProvider, outside the auth middleware group.
Route::post('share', [FluxFilesController::class, 'share']);
Route::get('share/list', [FluxFilesController::class, 'shareList']);
Route::post('share/revoke', [FluxFilesController::class, 'shareRevoke']);
Route::get('share/analytics', [FluxFilesController::class, 'shareAnalytics']);
Route::post('intake', [FluxFilesController::class, 'intake']);
Route::get('intake/list', [FluxFilesController::class, 'intakeList']);
Route::post('intake/revoke', [FluxFilesController::class, 'intakeRevoke']);
Route::get('intake/analytics', [FluxFilesController::class, 'intakeAnalytics']);

// Chunk upload (multipart)
Route::post('chunk/init', [FluxFilesController::class, 'chunkInit']);
Route::post('chunk/presign', [FluxFilesController::class, 'chunkPresign']);
Route::post('chunk/complete', [FluxFilesController::class, 'chunkComplete']);
Route::post('chunk/abort', [FluxFilesController::class, 'chunkAbort']);
