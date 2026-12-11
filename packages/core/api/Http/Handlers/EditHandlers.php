<?php

declare(strict_types=1);

namespace FluxFiles\Http\Handlers;

use FluxFiles\ApiException;
use FluxFiles\FileManager;

/** Image editing and per-file tools: presign, crop, watermark (+ remove), AI tags. */
final class EditHandlers
{
    // POST /api/fm/presign
    public static function presign(RouteContext $c): mixed
    {
        $fm = $c->fm;
        $claims = $c->claims;
        return self::handlePresign($fm, $claims);
    }

    // POST /api/fm/crop
    public static function crop(RouteContext $c): mixed
    {
        $fm = $c->fm;
        return self::handleCrop($fm);
    }

    /**
     * Watermark editor (free) — burn a logo/text watermark into an image at a
     * free position/size. Write perm; logo arrives as base64 in the JSON body.
     */
    // POST /api/fm/watermark
    public static function watermark(RouteContext $c): mixed
    {
        $fm = $c->fm;
        $body = json_decode(file_get_contents('php://input') ?: '{}', true) ?: [];
        $disk = (string) ($body['disk'] ?? 'local');
        $path = (string) ($body['path'] ?? '');
        if ($path === '') {
            throw new ApiException('Missing path', 400, 'missing_param');
        }
        $wm = [
            'type'      => ($body['type'] ?? 'logo') === 'text' ? 'text' : 'logo',
            'text'      => (string) ($body['text'] ?? ''),
            'x'         => (float) ($body['x'] ?? 0.7),
            'y'         => (float) ($body['y'] ?? 0.85),
            'scale'     => (float) ($body['scale'] ?? 0.25),
            'opacity'   => (float) ($body['opacity'] ?? 0.6),
            'font_size' => (int) ($body['font_size'] ?? 24),
            'color'     => (string) ($body['color'] ?? '#ffffff'),
        ];
        if (!empty($body['logo_data'])) {
            // data:URI or bare base64 → binary.
            $b64 = preg_replace('#^data:[^,]+,#', '', (string) $body['logo_data']);
            $bin = base64_decode((string) $b64, true);
            if ($bin === false || $bin === '') {
                throw new ApiException('Invalid logo data', 400, 'bad_request');
            }
            $wm['logo_data'] = $bin;
        }
        $dest = isset($body['dest']) && $body['dest'] !== '' ? (string) $body['dest'] : null;
        return $fm->applyWatermark($disk, $path, $wm, $dest);
    }

    /**
     * Remove an in-place burned-in watermark by restoring the kept original.
     */
    // POST /api/fm/watermark/remove
    public static function removeWatermark(RouteContext $c): mixed
    {
        $fm = $c->fm;
        return $fm->removeWatermark(...Input::fields('disk', 'path'));
    }

    // POST /api/fm/ai-tag
    public static function aiTag(RouteContext $c): mixed
    {
        $fm = $c->fm;
        return $fm->aiTag(...Input::fields('disk', 'path'));
    }

    private static function handlePresign(FileManager $fm, \FluxFiles\Claims $claims): array
    {
        $raw = file_get_contents('php://input');
        $body = json_decode($raw, true);

        if (!is_array($body)) {
            throw new ApiException('Invalid JSON body', 400, 'invalid_json');
        }

        foreach (['disk', 'path', 'method', 'ttl'] as $key) {
            if (!isset($body[$key])) {
                throw new ApiException("Missing required field: {$key}", 400);
            }
        }

        // A `method:"PUT"` presign is the same unscannable side door the chunk routes
        // are refused for (see the allowVirusScan/allowDlpScan guards in
        // routeRequest()): it mints a URL the browser PUTs straight to S3/R2, so the
        // bytes never reach this server and no scan can ever run on them. Refusing
        // only /api/fm/chunk/* while leaving this open would hand a tenant who paid
        // for fail-closed scanning a one-request bypass.
        //
        // The check lives HERE rather than beside the chunk guard because this route
        // is dispatched much earlier in routeRequest(), so a guard down there is
        // never reached. Two independent `if`s, exactly like the chunk pair — the two
        // claims are orthogonal, either (or both) can be on, each 409s on its own.
        // POST (a browser form upload straight to the bucket) is the same side door.
        if (in_array(strtoupper((string) $body['method']), ['PUT', 'POST'], true)) {
            if ($claims->allowVirusScan) {
                throw new ApiException(
                    'Direct-to-storage upload cannot be virus-scanned — use the standard upload, or turn off allow_virus_scan',
                    409,
                    'virus_unscannable'
                );
            }
            if ($claims->allowDlpScan) {
                throw new ApiException(
                    'Direct-to-storage upload cannot be scanned for PII — use the standard upload, or turn off allow_dlp_scan',
                    409,
                    'dlp_unscannable'
                );
            }
        }

        return $fm->presign(
            (string) $body['disk'],
            (string) $body['path'],
            strtoupper((string) $body['method']),
            (int) $body['ttl'],
            (int) ($body['size'] ?? $body['size_bytes'] ?? 0)
        );
    }

    private static function handleCrop(FileManager $fm): array
    {
        [$disk, $path, $x, $y, $width, $height] = Input::fields('disk', 'path', 'x', 'y', 'width', 'height');

        $raw = file_get_contents('php://input');
        $body = json_decode($raw, true);
        $savePath = $body['save_path'] ?? null;

        return $fm->cropImage(
            $disk,
            $path,
            (int) $x,
            (int) $y,
            (int) $width,
            (int) $height,
            $savePath
        );
    }
}
