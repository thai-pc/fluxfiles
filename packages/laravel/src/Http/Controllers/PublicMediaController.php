<?php

declare(strict_types=1);

namespace FluxFiles\Laravel\Http\Controllers;

use FluxFiles\Laravel\LocalDisk;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use League\MimeTypeDetection\ExtensionMimeTypeDetector;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Public, permanent file URLs for a `local` disk whose root is outside the web
 * root: what the `public/storage` symlink did, minus `_fluxfiles/`. Anonymous on
 * purpose (a picked URL ends up in published content), so it builds nothing but
 * the response: no token, no database, no session.
 */
final class PublicMediaController
{
    public static function register(Router $router): void
    {
        $router->get(ltrim(LocalDisk::MEDIA_URL, '/') . '/{path}', [self::class, 'show'])->where('path', '.*');
    }

    public function show(Request $request, string $path): BinaryFileResponse
    {
        $file = LocalDisk::publicFile((array) (LocalDisk::disks()['local'] ?? []), $path);
        if ($file === null) {
            abort(404);
        }

        // By extension, as a static server would; Range requests are Symfony's.
        $mime = (new ExtensionMimeTypeDetector())->detectMimeTypeFromPath($file) ?? 'application/octet-stream';
        $response = new BinaryFileResponse($file, 200, [
            'Content-Type'           => $mime,
            'X-Content-Type-Options' => 'nosniff',
        ]);
        $response->headers->set('Cache-Control', 'public, no-cache');

        // Uploads are data on the app's own origin: an opened document must not run
        // script. PDF is exempt because a sandboxed one does not render in Chrome.
        if ($mime !== 'application/pdf') {
            $response->headers->set('Content-Security-Policy', 'sandbox');
        }
        if (preg_match('/\.(html?|xht(ml)?|shtml?|xml|xslt?|svgz?)(\.|$)/i', basename($file)) === 1) {
            $response->headers->set('Content-Disposition', 'attachment');
        }
        $response->isNotModified($request);

        return $response;
    }
}
