<?php

declare(strict_types=1);

namespace FluxFiles\Http\Handlers;

use FluxFiles\ApiException;

/** Soft delete: trash, restore, list, purge, empty. FileManager checks the `delete` permission. */
final class TrashHandlers
{
    public static function trash(RouteContext $c): mixed
    {
        return $c->fm->trash(...Input::fields('disk', 'path'));
    }

    public static function restore(RouteContext $c): mixed
    {
        $b = json_decode((string) file_get_contents('php://input'), true);
        if (!is_array($b) || !isset($b['disk'], $b['trash_id'])) {
            throw new ApiException('Missing required field: disk/trash_id', 400, 'missing_param');
        }
        return $c->fm->restore((string) $b['disk'], (string) $b['trash_id'], $b['path'] ?? null);
    }

    public static function list(RouteContext $c): mixed
    {
        return $c->fm->listTrash($_GET['disk'] ?? 'local');
    }

    public static function purge(RouteContext $c): mixed
    {
        return $c->fm->purgeTrash(...Input::fields('disk', 'trash_id'));
    }

    public static function empty(RouteContext $c): mixed
    {
        return $c->fm->emptyTrash(...Input::fields('disk'));
    }
}
