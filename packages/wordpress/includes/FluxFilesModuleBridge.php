<?php

defined('ABSPATH') || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- JSON API exceptions: the message travels in the JSON error envelope and is never rendered as HTML

use FluxFiles\ApiException;
use FluxFiles\AuditLogStorage;
use FluxFiles\Claims;
use FluxFiles\DiskManager;
use FluxFiles\FileManager;
use FluxFiles\LicenseCheckInterface;
use FluxFiles\Mail\MailTransportInterface;
use FluxFiles\MetadataRepositoryInterface;
use FluxFiles\ModuleHost;
use FluxFiles\ModuleRegistry;

/**
 * The plugin side of core's `Http\Handlers\ModuleDispatch`
 * (docs/design/MODULE-CONTRACT-DESIGN.md, Transition step 5): the same dual path for the
 * routes this plugin serves itself.
 *
 *  - the module implements the route's capability interface AND declares a supported level
 *    (VersionedModuleInterface) -> the closure runs with a request-scoped ModuleHost;
 *  - else it is too old for this route (the removed level-1 API) -> 501 module_update_required,
 *    never a PHP fatal.
 *
 * The 3-layer gate ({@see ModuleRegistry::require()}) runs first, exactly as before.
 *
 * Core's ModuleDispatch needs a RouteContext (index.php's services), which this plugin does
 * not have, and it does not exist at the core floor composer.json declares. So the level-2
 * half is feature-detected: a core without ModuleHost never takes it, and every route behaves
 * as it did before this class existed.
 */
final class FluxFilesModuleBridge
{
    /**
     * Gate and decide now, run later: the 501/402/403 must surface before a streaming route
     * starts its response, but the module call itself runs when the returned closure does.
     *
     * @param class-string $interface      the capability interface of this route group
     * @param callable(?MailTransportInterface):ModuleHost $hostFor builds the host
     * @param callable(object,ModuleHost):mixed $viaHost
     * @param (callable():?MailTransportInterface)|null $mailer built only after the gate passed
     */
    public static function prepare(
        LicenseCheckInterface $license,
        Claims $claims,
        string $id,
        string $interface,
        callable $hostFor,
        callable $viaHost,
        ?callable $mailer = null
    ): \Closure {
        $module = ModuleRegistry::require($id, $license, $claims);
        $transport = $mailer === null ? null : $mailer();
        if (self::isLevel2($module, $interface)) {
            return static fn () => $viaHost($module, $hostFor($transport));
        }
        throw self::tooOld($id);
    }

    /** {@see prepare()} and run in one step. */
    public static function call(
        LicenseCheckInterface $license,
        Claims $claims,
        string $id,
        string $interface,
        callable $hostFor,
        callable $viaHost,
        ?callable $mailer = null
    ): mixed {
        return (self::prepare($license, $claims, $id, $interface, $hostFor, $viaHost, $mailer))();
    }

    /**
     * A module whose method takes no core service (the scanners): the gate is all the dispatch
     * needs, but it must implement the capability interface (a pre-2.0 module is 501).
     *
     * @param class-string $interface
     */
    public static function sameSignature(LicenseCheckInterface $license, Claims $claims, string $id, string $interface): object
    {
        $module = ModuleRegistry::require($id, $license, $claims);
        if (!$module instanceof $interface) {
            throw self::tooOld($id);
        }
        return $module;
    }

    /** The request's ModuleHost, built the way core's ModuleDispatch::host() builds it. */
    public static function host(
        FileManager $fm,
        Claims $claims,
        DiskManager $disks,
        MetadataRepositoryInterface $meta,
        AuditLogStorage $auditLog,
        ?MailTransportInterface $mailer,
        #[\SensitiveParameter] string $secret
    ): ModuleHost {
        $audit = static function (Claims $actor, string $action, string $disk, string $key, string $detail) use ($auditLog): void {
            $auditLog->log($actor->userId, $action, $disk, $key, null, null, $detail);
        };
        return ModuleHost::for($fm, $claims, $disks, $meta, $audit, $mailer, $secret);
    }

    /**
     * Does this core ship the complete level-2 module API (ModuleHost, the capability interfaces,
     * FileManager::enforces())? WebhookEvents is the newest piece, so its presence implies the
     * rest; an older core (the adapters' floors) answers false and every route stays by-name.
     */
    public static function coreHasHost(): bool
    {
        // core < 1.14, remove when the floor passes it
        return interface_exists(\FluxFiles\Module\WebhookEvents::class) && class_exists(ModuleHost::class);
    }

    /** @param class-string $interface */
    private static function isLevel2(object $module, string $interface): bool
    {
        // core < 1.14, remove when the floor passes it (the class_exists half)
        return self::coreHasHost() && $module instanceof $interface && ModuleHost::levelOf($module::class) >= 2;
    }

    private static function tooOld(string $id): ApiException
    {
        return new ApiException("The '{$id}' module is too old for this FluxFiles core; update it", 501, 'module_update_required', ['module' => $id]);
    }
}
