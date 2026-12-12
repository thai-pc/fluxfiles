<?php

declare(strict_types=1);

namespace FluxFiles\Http\Handlers;

use FluxFiles\ApiException;
use FluxFiles\Mail\MailTransportInterface;
use FluxFiles\ModuleHost;
use FluxFiles\ModuleRegistry;

/**
 * The dual path every module route takes (docs/design/MODULE-CONTRACT-DESIGN.md, plan step 4).
 *
 * The three-layer gate and the API-level check run first ({@see ModuleRegistry::require()}).
 * Then:
 *  - the module implements the route's capability interface → the level-2 closure runs with a
 *    request-scoped {@see ModuleHost};
 *  - else it still has the level-1 method core always called by name → the level-1 closure runs
 *    (every such branch carries a "level-1, remove in 2.0" marker; test-module-dispatch.php
 *    counts them);
 *  - else it is too old for this route → 501 module_update_required, never a fatal.
 */
final class ModuleDispatch
{
    /**
     * @param class-string $interface      the capability interface of this route group
     * @param string       $legacyMethod   the level-1 method the by-name closure calls
     * @param callable(object,ModuleHost):mixed $viaHost  level 2
     * @param callable(object):mixed            $byName   level 1
     */
    public static function call(
        RouteContext $c,
        string $id,
        string $interface,
        string $legacyMethod,
        callable $viaHost,
        callable $byName,
        ?MailTransportInterface $mailer = null
    ): mixed {
        $module = ModuleRegistry::require($id, ModuleRegistry::license(), $c->claims);
        if ($module instanceof $interface) {
            return $viaHost($module, self::host($c, $mailer));
        }
        // level-1, remove in 2.0
        if (method_exists($module, $legacyMethod)) {
            return $byName($module);
        }
        throw new ApiException("The '{$id}' module is too old for this FluxFiles core; update it", 501, 'module_update_required', ['module' => $id]);
    }

    /** The request-scoped host for a route handler's services. */
    public static function host(RouteContext $c, ?MailTransportInterface $mailer = null): ModuleHost
    {
        $auditLog = $c->auditLog;
        $audit = static function (\FluxFiles\Claims $actor, string $action, string $disk, string $key, string $detail) use ($auditLog): void {
            $auditLog->log($actor->userId, $action, $disk, $key, null, null, $detail);
        };
        return ModuleHost::for($c->fm, $c->claims, $c->diskManager, $c->metaRepo, $audit, $mailer, (string) ($_ENV['FLUXFILES_SECRET'] ?? ''));
    }
}
