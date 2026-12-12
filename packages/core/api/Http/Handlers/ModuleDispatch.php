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
     * @param callable(object,?MailTransportInterface):mixed $byName level 1
     * @param (callable():?MailTransportInterface)|null $mailer built only after the gate passed
     *        (building it can log), then handed to the host (level 2) or the closure (level 1)
     * @param class-string|null $legacyInterface when the level-1 route was always gated by a
     *        released interface (retention, fixity), the level-1 branch needs the module to
     *        implement it, not just to have the method
     */
    public static function call(
        RouteContext $c,
        string $id,
        string $interface,
        string $legacyMethod,
        callable $viaHost,
        callable $byName,
        ?callable $mailer = null,
        ?string $legacyInterface = null
    ): mixed {
        $module = ModuleRegistry::require($id, $c->license->get(), $c->claims);
        $transport = $mailer === null ? null : $mailer();
        // The interface route needs a module that declares level 2; a level-1 class that happens
        // to implement the interface keeps the by-name path it was built for.
        if ($module instanceof $interface && ModuleHost::levelOf($module::class) >= 2) {
            return $viaHost($module, self::host($c, $transport));
        }
        // level-1, remove in 2.0
        if ($legacyInterface !== null ? $module instanceof $legacyInterface : is_callable([$module, $legacyMethod])) {
            return $byName($module, $transport);
        }
        throw new ApiException("The '{$id}' module is too old for this FluxFiles core; update it", 501, 'module_update_required', ['module' => $id]);
    }

    /**
     * The gate for a PRE-AUTH route (SSO): layers 1+2 only, no Claims. The three SSO methods
     * take no core service, so both levels share their signatures; the module only has to
     * offer them, as the interface or (level 1) as callable methods. Anything else is 501
     * module_update_required instead of a PHP fatal.
     *
     * @param class-string $interface
     */
    public static function server(string $id, string $interface, string $method, \FluxFiles\LicenseCheckInterface $license): object
    {
        $module = ModuleRegistry::requireServer($id, $license);
        // A level-2 module is trusted for the interface's methods (it cannot implement it without
        // them); anything else must have the method callable. A class that implements the interface
        // but declares no level is level 1, so it is held to the callable check like any other.
        $isLevel2 = $module instanceof $interface && ModuleHost::levelOf($module::class) >= 2;
        if ($isLevel2 || is_callable([$module, $method])) { // level-1, remove in 2.0 (the callable half)
            return $module;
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
