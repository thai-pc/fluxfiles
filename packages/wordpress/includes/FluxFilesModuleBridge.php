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
 *  - the module implements the route's capability interface AND declares level 2
 *    (VersionedModuleInterface) -> the level-2 closure runs with a request-scoped ModuleHost;
 *  - else it still has the level-1 method this plugin always called by name -> the by-name
 *    closure runs;
 *  - else it is too old for this route -> 501 module_update_required, never a PHP fatal.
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
     * @param string       $legacyMethod   the level-1 method the by-name closure calls
     * @param callable(?MailTransportInterface):ModuleHost $hostFor builds the host (level 2 only)
     * @param callable(object,ModuleHost):mixed $viaHost  level 2
     * @param callable(object,?MailTransportInterface):mixed $byName level 1
     * @param (callable():?MailTransportInterface)|null $mailer built only after the gate passed
     * @param class-string|null $legacyInterface when the level-1 route was always gated by a
     *        released interface (retention, fixity), the by-name branch needs the module to
     *        implement it, not just to have the method
     */
    public static function prepare(
        LicenseCheckInterface $license,
        Claims $claims,
        string $id,
        string $interface,
        string $legacyMethod,
        callable $hostFor,
        callable $viaHost,
        callable $byName,
        ?callable $mailer = null,
        ?string $legacyInterface = null
    ): \Closure {
        $module = ModuleRegistry::require($id, $license, $claims);
        $transport = $mailer === null ? null : $mailer();
        if (self::isLevel2($module, $interface)) {
            return static fn () => $viaHost($module, $hostFor($transport));
        }
        // level-1, remove in 2.0
        if ($legacyInterface !== null ? $module instanceof $legacyInterface : is_callable([$module, $legacyMethod])) {
            return static fn () => $byName($module, $transport);
        }
        throw self::tooOld($id);
    }

    /** {@see prepare()} and run in one step. */
    public static function call(
        LicenseCheckInterface $license,
        Claims $claims,
        string $id,
        string $interface,
        string $legacyMethod,
        callable $hostFor,
        callable $viaHost,
        callable $byName,
        ?callable $mailer = null,
        ?string $legacyInterface = null
    ): mixed {
        return (self::prepare($license, $claims, $id, $interface, $legacyMethod, $hostFor, $viaHost, $byName, $mailer, $legacyInterface))();
    }

    /**
     * A module whose method has the same signature at both levels (the scanners): the gate is
     * all the dispatch needs. A module with neither the interface nor the method is 501.
     *
     * @param class-string $interface
     */
    public static function sameSignature(LicenseCheckInterface $license, Claims $claims, string $id, string $interface, string $method): object
    {
        $module = ModuleRegistry::require($id, $license, $claims);
        if (!$module instanceof $interface && !is_callable([$module, $method])) { // level-1, remove in 2.0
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
