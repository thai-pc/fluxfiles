<?php

declare(strict_types=1);

namespace FluxFiles\Http\Handlers;

/** Per-file paid-module tools (versions, AI vision, virus scan, OCR, backup, C2PA), webhook and e-mail notices, and the AI connection test. */
final class ModuleHandlers
{
    /**
     * File versioning — list prior versions of a file / restore one. Same 3-layer gate.
     */
    // GET /api/fm/versions
    public static function versions(RouteContext $c): mixed
    {
        $disk = ff_str_param($_GET, 'disk', 'local');
        $path = ff_str_param($_GET, 'path');
        return ModuleDispatch::call($c, 'versioning', \FluxFiles\Module\VersioningProvider::class,
            static fn ($m, $host) => $m->listVersionsWithHost($host, $disk, $path));
    }

    // POST /api/fm/versions/restore
    public static function versionRestore(RouteContext $c): mixed
    {
        $body = json_decode(file_get_contents('php://input') ?: '{}', true) ?: [];
        $disk = (string) ($body['disk'] ?? 'local');
        $path = (string) ($body['path'] ?? '');
        $versionId = (string) ($body['version_id'] ?? '');
        return ModuleDispatch::call($c, 'versioning', \FluxFiles\Module\VersioningProvider::class,
            static fn ($m, $host) => $m->restoreWithHost($host, $disk, $path, $versionId));
    }

    /**
     * Webhooks — send a test ping to the configured endpoint so operators can verify it.
     */
    // POST /api/fm/webhooks/test
    public static function webhookTest(RouteContext $c): mixed
    {
        return ModuleDispatch::call($c, 'webhooks', \FluxFiles\Module\WebhookDispatcher::class,
            static fn ($m, $host) => $m->testWithHost($host));
    }

    // POST /api/fm/notify/test
    public static function notifyTest(RouteContext $c): mixed
    {
        $claims = $c->claims;
        $why = null;
        $mailer = \FluxFiles\Mail\MailTransportFactory::fromEnv(null, null, $why);
        return \FluxFiles\NotifyEndpoint::test($claims, $mailer, Input::optionalJson(), $c->license->get(), $why);
    }

    // POST /api/fm/notify/run
    public static function notifyRun(RouteContext $c): mixed
    {
        $diskManager = $c->diskManager;
        $claims = $c->claims;
        $auditLog = $c->auditLog;
        // One notify_sent line per e-mail the sweep sends (the run itself is audited as notify_run).
        $notifyAudit = static function (string $disk, string $key, string $detail) use ($auditLog, $claims): void {
            try {
                $auditLog->log($claims->userId, 'notify_sent', $disk, $key, null, null, $detail);
            } catch (\Throwable $ignored) {
            }
        };
        return \FluxFiles\NotifyEndpoint::run($diskManager, $claims, \FluxFiles\Mail\MailTransportFactory::fromEnv(), Input::optionalJson(), $c->license->get(), (string) ($_ENV['FLUXFILES_SECRET'] ?? ''), $notifyAudit);
    }

    // POST /api/fm/notify/mute
    public static function notifyMute(RouteContext $c): mixed
    {
        $diskManager = $c->diskManager;
        $claims = $c->claims;
        return \FluxFiles\NotifyEndpoint::mute($diskManager, $claims, Input::optionalJson());
    }

    /**
     * AI connection test: same eligibility as /ai-tag (disk + write + provider configured).
     */
    // POST /api/fm/ai/test
    public static function aiTest(RouteContext $c): mixed
    {
        $claims = $c->claims;
        $aiTagger = $c->aiTagger;
        return \FluxFiles\AiTestEndpoint::run($claims, $aiTagger, Input::optionalJson());
    }

    // POST /api/fm/ai-vision
    public static function aiVision(RouteContext $c): mixed
    {
        $body = json_decode(file_get_contents('php://input') ?: '{}', true) ?: [];
        return ModuleDispatch::call($c, 'ai', \FluxFiles\Module\AiVisionProvider::class,
            static fn ($m, $host) => $m->runWithHost($host, $body));
    }

    /**
     * On-demand scan of an already-stored file (paid `virus` module, 3-layer gate).
     */
    // POST /api/fm/virus/scan
    public static function virusScan(RouteContext $c): mixed
    {
        $fm = $c->fm;
        $virus = \FluxFiles\ModuleRegistry::require('virus', $c->license->get(), $c->claims);
        if (!$virus instanceof \FluxFiles\Module\VirusScanner) {
            throw new \FluxFiles\ApiException("The 'virus' module is too old for this FluxFiles core; update it", 501, 'module_update_required', ['module' => 'virus']);
        }
        $body = Input::json();
        return $fm->scanForViruses(
            (string) ($body['disk'] ?? 'local'),
            (string) ($body['path'] ?? ''),
            static fn (string $p): array => $virus->scanPath($p)
        );
    }

    // POST /api/fm/ocr
    public static function ocr(RouteContext $c): mixed
    {
        $body = json_decode(file_get_contents('php://input') ?: '{}', true) ?: [];
        return ModuleDispatch::call($c, 'ocr', \FluxFiles\Module\OcrProvider::class,
            static fn ($m, $host) => $m->runWithHost($host, $body));
    }

    // POST /api/fm/backup
    public static function backup(RouteContext $c): mixed
    {
        $body = json_decode(file_get_contents('php://input') ?: '{}', true) ?: [];
        return ModuleDispatch::call($c, 'backup', \FluxFiles\Module\BackupProvider::class,
            static fn ($m, $host) => $m->runWithHost($host, $body));
    }

    // POST /api/fm/c2pa
    public static function c2paVerify(RouteContext $c): mixed
    {
        $body = json_decode(file_get_contents('php://input') ?: '{}', true) ?: [];
        return ModuleDispatch::call($c, 'c2pa', \FluxFiles\Module\C2paProvider::class,
            static fn ($m, $host) => $m->verifyWithHost($host, $body));
    }

    // POST /api/fm/c2pa/sign
    public static function c2paSign(RouteContext $c): mixed
    {
        $body = json_decode(file_get_contents('php://input') ?: '{}', true) ?: [];
        return ModuleDispatch::call($c, 'c2pa', \FluxFiles\Module\C2paProvider::class,
            static fn ($m, $host) => $m->signWithHost($host, $body));
    }
}
