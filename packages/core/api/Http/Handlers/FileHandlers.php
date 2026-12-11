<?php

declare(strict_types=1);

namespace FluxFiles\Http\Handlers;

use FluxFiles\ApiException;
use FluxFiles\UrlImporter;

/** File operations: list, upload, URL import, delete, rename, move, copy, mkdir, cross-disk. */
final class FileHandlers
{
    public static function list(RouteContext $c): mixed
    {
        return $c->fm->list(
            $_GET['disk'] ?? 'local',
            $_GET['path'] ?? '',
            max(0, (int) Input::query('limit', '0')),
            Input::query('cursor'),
            Input::query('sort'),
            Input::query('order', 'asc'),
            Input::query('type', 'all'),
            Input::query('dirs_only') === '1',
            Input::query('compact_srcset') === '1'
        );
    }

    public static function upload(RouteContext $c): mixed
    {
        if (!isset($_FILES['file'])) {
            throw new ApiException('No file uploaded', 400, 'no_file');
        }
        return $c->fm->upload(
            $_POST['disk'] ?? 'local',
            $_POST['path'] ?? '',
            $_FILES['file'],
            filter_var($_POST['force_upload'] ?? false, FILTER_VALIDATE_BOOLEAN)
        );
    }

    /** Upload from URL: gated by the `allow_url_import` claim, with the SSRF guard inside. */
    public static function importUrl(RouteContext $c): mixed
    {
        $c->claims->requirePerm('write');
        $b = json_decode((string) file_get_contents('php://input'), true);
        if (!is_array($b) || empty($b['url'])) {
            throw new ApiException('Missing required field: url', 400, 'missing_param');
        }
        return (new UrlImporter($c->claims, $c->fm))->import(
            (string) ($b['disk'] ?? 'local'),
            (string) $b['url'],
            [
                'path'      => (string) ($b['path'] ?? ''),
                'filename'  => isset($b['filename']) ? (string) $b['filename'] : null,
                'overwrite' => filter_var($b['overwrite'] ?? false, FILTER_VALIDATE_BOOLEAN),
            ]
        );
    }

    public static function delete(RouteContext $c): mixed
    {
        return $c->fm->delete(...Input::fields('disk', 'path'));
    }

    public static function rename(RouteContext $c): mixed
    {
        return $c->fm->rename(...Input::fields('disk', 'path', 'name'));
    }

    public static function move(RouteContext $c): mixed
    {
        return $c->fm->move(...Input::fields('disk', 'from', 'to'));
    }

    public static function copy(RouteContext $c): mixed
    {
        return $c->fm->copy(...Input::fields('disk', 'from', 'to'));
    }

    public static function mkdir(RouteContext $c): mixed
    {
        return $c->fm->mkdir(...Input::fields('disk', 'path'));
    }

    public static function crossCopy(RouteContext $c): mixed
    {
        return $c->fm->crossCopy(...Input::fields('src_disk', 'src_path', 'dst_disk', 'dst_path'));
    }

    public static function crossMove(RouteContext $c): mixed
    {
        return $c->fm->crossMove(...Input::fields('src_disk', 'src_path', 'dst_disk', 'dst_path'));
    }
}
