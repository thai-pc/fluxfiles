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
        $fm = $c->fm;
        $metaRepo = $c->metaRepo;
        $diskManager = $c->diskManager;
        $claims = $c->claims;
        $module = \FluxFiles\ModuleRegistry::require('versioning', \FluxFiles\ModuleRegistry::license(), $claims);
        return $module->listVersions($fm, $diskManager, $claims, ff_str_param($_GET, 'disk', 'local'), ff_str_param($_GET, 'path'), $metaRepo);
    }

    // POST /api/fm/versions/restore
    public static function versionRestore(RouteContext $c): mixed
    {
        $fm = $c->fm;
        $metaRepo = $c->metaRepo;
        $diskManager = $c->diskManager;
        $claims = $c->claims;
        $module = \FluxFiles\ModuleRegistry::require('versioning', \FluxFiles\ModuleRegistry::license(), $claims);
        $body = json_decode(file_get_contents('php://input') ?: '{}', true) ?: [];
        return $module->restore($fm, $diskManager, $claims, (string) ($body['disk'] ?? 'local'), (string) ($body['path'] ?? ''), (string) ($body['version_id'] ?? ''), $metaRepo);
    }

    /**
     * Webhooks — send a test ping to the configured endpoint so operators can verify it.
     */
    // POST /api/fm/webhooks/test
    public static function webhookTest(RouteContext $c): mixed
    {
        $claims = $c->claims;
        $module = \FluxFiles\ModuleRegistry::require('webhooks', \FluxFiles\ModuleRegistry::license(), $claims);
        return $module->test($claims, (string) ($_ENV['FLUXFILES_SECRET'] ?? ''));
    }

    // POST /api/fm/notify/test
    public static function notifyTest(RouteContext $c): mixed
    {
        $claims = $c->claims;
        $why = null;
        $mailer = \FluxFiles\Mail\MailTransportFactory::fromEnv(null, null, $why);
        return \FluxFiles\NotifyEndpoint::test($claims, $mailer, Input::optionalJson(), null, $why);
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
        return \FluxFiles\NotifyEndpoint::run($diskManager, $claims, \FluxFiles\Mail\MailTransportFactory::fromEnv(), Input::optionalJson(), null, (string) ($_ENV['FLUXFILES_SECRET'] ?? ''), $notifyAudit);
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
        $fm = $c->fm;
        $diskManager = $c->diskManager;
        $claims = $c->claims;
        $module = \FluxFiles\ModuleRegistry::require('ai', \FluxFiles\ModuleRegistry::license(), $claims);
        $body = json_decode(file_get_contents('php://input') ?: '{}', true) ?: [];
        return $module->run($fm, $diskManager, new \FluxFiles\ImageOptimizer(), $claims, $body);
    }

    /**
     * On-demand scan of an already-stored file (paid `virus` module, 3-layer gate).
     */
    // POST /api/fm/virus/scan
    public static function virusScan(RouteContext $c): mixed
    {
        $fm = $c->fm;
        $claims = $c->claims;
        /** @var \FluxFiles\Virus\VirusScanModule $virus */
        $virus = \FluxFiles\ModuleRegistry::require('virus', \FluxFiles\ModuleRegistry::license(), $claims);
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
        $fm = $c->fm;
        $diskManager = $c->diskManager;
        $claims = $c->claims;
        $module = \FluxFiles\ModuleRegistry::require('ocr', \FluxFiles\ModuleRegistry::license(), $claims);
        $body = json_decode(file_get_contents('php://input') ?: '{}', true) ?: [];
        return $module->run($fm, $diskManager, $claims, $body);
    }

    // POST /api/fm/backup
    public static function backup(RouteContext $c): mixed
    {
        $fm = $c->fm;
        $diskManager = $c->diskManager;
        $claims = $c->claims;
        $module = \FluxFiles\ModuleRegistry::require('backup', \FluxFiles\ModuleRegistry::license(), $claims);
        $body = json_decode(file_get_contents('php://input') ?: '{}', true) ?: [];
        return $module->run($fm, $diskManager, $claims, $body);
    }

    // POST /api/fm/c2pa
    public static function c2paVerify(RouteContext $c): mixed
    {
        $fm = $c->fm;
        $diskManager = $c->diskManager;
        $claims = $c->claims;
        $module = \FluxFiles\ModuleRegistry::require('c2pa', \FluxFiles\ModuleRegistry::license(), $claims);
        $body = json_decode(file_get_contents('php://input') ?: '{}', true) ?: [];
        return $module->verify($fm, $diskManager, $claims, $body);
    }

    // POST /api/fm/c2pa/sign
    public static function c2paSign(RouteContext $c): mixed
    {
        $fm = $c->fm;
        $diskManager = $c->diskManager;
        $claims = $c->claims;
        $module = \FluxFiles\ModuleRegistry::require('c2pa', \FluxFiles\ModuleRegistry::license(), $claims);
        $body = json_decode(file_get_contents('php://input') ?: '{}', true) ?: [];
        return $module->sign($fm, $diskManager, $claims, $body);
    }
}
