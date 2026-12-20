<?php

declare(strict_types=1);

namespace FluxFiles\Http\Handlers;

use FluxFiles\ApiException;
use FluxFiles\Mail\MailTransportInterface;
use FluxFiles\ModuleHost;
use FluxFiles\ModuleRegistry;

/**
 * The path every module route takes (docs/design/MODULE-CONTRACT-DESIGN.md).
 *
 * The three-layer gate and the API-level check run first ({@see ModuleRegistry::require()}).
 * Then the module must implement the route's capability interface and declare a supported
 * level: the closure runs with a request-scoped {@see ModuleHost}. Anything else (a module
 * written for the removed level-1 API, which called core services by name) is 501
 * module_update_required, never a fatal.
 */
final class ModuleDispatch
{
    /**
     * @param class-string $interface the capability interface of this route group
     * @param callable(object,ModuleHost):mixed $viaHost
     * @param (callable():?MailTransportInterface)|null $mailer built only after the gate passed
     *        (building it can log), then handed to the host
     */
    public static function call(
        RouteContext $c,
        string $id,
        string $interface,
        callable $viaHost,
        ?callable $mailer = null
    ): mixed {
        $module = ModuleRegistry::require($id, $c->license->get(), $c->claims);
        $transport = $mailer === null ? null : $mailer();
        if ($module instanceof $interface && ModuleHost::levelOf($module::class) >= ModuleHost::API_MIN) {
            return $viaHost($module, self::host($c, $transport));
        }
        throw new ApiException("The '{$id}' module is too old for this FluxFiles core; update it", 501, 'module_update_required', ['module' => $id]);
    }

    /**
     * The gate for a PRE-AUTH route (SSO): layers 1+2 only, no Claims. The three SSO methods
     * take no core service; the module has to implement the interface and declare a supported
     * level, else 501 module_update_required instead of a PHP fatal.
     *
     * @param class-string $interface
     */
    public static function server(string $id, string $interface, \FluxFiles\LicenseCheckInterface $license): object
    {
        $module = ModuleRegistry::requireServer($id, $license);
        if ($module instanceof $interface && ModuleHost::levelOf($module::class) >= ModuleHost::API_MIN) {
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
