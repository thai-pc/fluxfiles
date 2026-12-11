<?php

declare(strict_types=1);

namespace FluxFiles\Http\Handlers;

use FluxFiles\Http\RouteManifest;

/**
 * Route manifest op → the handler that serves it in the standalone app (stage 3 of
 * docs/design/ROUTE-MANIFEST-DESIGN.md). index.php's routeRequest() asks here first; a route
 * not listed yet is still served by its legacy branch there, until its area moves over.
 * CI (test-route-manifest.php) holds every op here to a core-served bearer route of the
 * manifest, every handler to an existing public static method, and a moved route to have no
 * branch left in index.php.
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
