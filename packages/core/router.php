<?php

/**
 * PHP built-in server router.
 *
 * Usage: php -S localhost:8000 router.php
 *
 * Routes /public/index.html through api/index.php so the locale
 * can be injected server-side (no flash of untranslated content).
 * Static files are served from an allowlist only (/public, /assets); anything else is 404.
 */

$uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$uri = is_string($uri) ? $uri : '/';

// Normalise BEFORE any prefix test: the built-in server decodes and resolves the path itself
// when a request falls through to the static handler, so a deny rule has to see the same
// path (`/%73torage/`, `/./storage/`, `/storage//x`; and `/Storage/` on a case-insensitive
// filesystem, handled by the strncasecmp below). `..` and NUL are refused outright.
$decoded = str_replace('\\', '/', rawurldecode($uri));
if (strpos($decoded, "\0") !== false) {
    http_response_code(400);
    echo 'Bad request';
    return true;
}
$segments = [];
foreach (explode('/', $decoded) as $seg) {
    if ($seg === '..') {
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Forbidden';
        return true;
    }
    if ($seg !== '' && $seg !== '.') {
        $segments[] = $seg;
    }
}
$uri = '/' . implode('/', $segments) . (count($segments) > 0 && substr($decoded, -1) === '/' ? '/' : '');

// Serve favicon as inline SVG
if ($uri === '/favicon.ico') {
    header('Content-Type: image/svg+xml');
    header('Cache-Control: public, max-age=604800');
    echo '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 32 32"><rect width="32" height="32" rx="6" fill="#4F46E5"/><path d="M8 10a2 2 0 012-2h4l2 2h6a2 2 0 012 2v10a2 2 0 01-2 2H10a2 2 0 01-2-2V10z" fill="white" fill-opacity="0.9"/><path d="M12 17l2.5-3 2 2 3.5-4" stroke="#4F46E5" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" fill="none"/></svg>';
    return true;
}

// Route /public/index.html (and /public/) through the API for locale injection
if ($uri === '/public/index.html' || $uri === '/public/' || $uri === '/public') {
    require __DIR__ . '/api/index.php';
    return true;
}

// Serve the browser SDK at the conventional /fluxfiles.js (and minified
// /fluxfiles.min.js) path. Core ships its own copy (packages/core/fluxfiles*.js,
// kept equal to packages/sdk by tests/unit/test-sdk-copy.php), so the Composer
// package and the Docker image serve it too; the packages/sdk fallback covers a
// monorepo checkout.
if ($uri === '/fluxfiles.js' || $uri === '/fluxfiles.min.js') {
    $name = basename($uri);
    $candidates = [
        __DIR__ . '/' . $name,          // core's own copy (Composer package, Docker image)
        __DIR__ . '/../sdk/' . $name,   // monorepo checkout
    ];
    foreach ($candidates as $path) {
        if (is_file($path)) {
            header('Content-Type: application/javascript; charset=utf-8');
            header('Cache-Control: public, max-age=300');
            readfile($path);
            return true;
        }
    }
}

// Dev convenience: serve the editor adapter packages (CKEditor 4 / TinyMCE) from
// their sibling dirs so the manual test pages under /tests/manual/ can load each
// plugin + its assets at a stable absolute path. Monorepo checkout only.
foreach (['ckeditor4', 'tinymce', 'summernote'] as $pkg) {
    if (strncmp($uri, "/{$pkg}/", strlen($pkg) + 2) === 0) {
        $base = realpath(__DIR__ . "/../{$pkg}");
        $file = realpath(__DIR__ . '/..' . $uri);
        if ($base !== false && $file !== false
            && strncmp($file, $base . DIRECTORY_SEPARATOR, strlen($base) + 1) === 0
            && is_file($file)
        ) {
            $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
            $types = ['js' => 'application/javascript', 'css' => 'text/css',
                      'png' => 'image/png', 'svg' => 'image/svg+xml', 'gif' => 'image/gif'];
            $ct = $types[$ext] ?? 'application/octet-stream';
            header('Content-Type: ' . $ct . (in_array($ext, ['js', 'css', 'svg'], true) ? '; charset=utf-8' : ''));
            header('Cache-Control: public, max-age=300');
            readfile($file);
            return true;
        }
    }
}

// Route /api/* through the API
if (strncmp($uri, '/api/', 5) === 0) {
    require __DIR__ . '/api/index.php';
    return true;
}

// Public uploads: each non-private `local` disk's folder is served at the path of its
// `url` (default: /storage/uploads → storage/uploads; FLUXFILES_LOCAL_ROOT +
// FLUXFILES_LOCAL_URL move both, e.g. a Composer install that keeps its data outside
// vendor/). The config is read the way api/index.php reads it. A disk with
// `private => true` (FLUXFILES_LOCAL_PRIVATE) is never served statically: its files go
// through /api/fm/stream, so its URL falls through to the denies below. An absolute
// `url` (a CDN) is not ours to serve, and a mount may not shadow the app's own trees.
//
// The same file rules as the static asset trees below (never a dot-prefixed segment, never
// a script extension), and a mount whose root is, or contains, the runtime-state dir is
// refused outright: that dir holds locks, rate-limit state and the licence key.
$routerHiddenSegment = static function (array $segs): bool {
    foreach ($segs as $seg) {
        $seg = \FluxFiles\ReservedPaths::fold($seg);
        if ($seg !== '' && $seg[0] === '.') {
            return true;
        }
    }
    return false;
};
$routerScriptExt = static fn (string $ext): bool => preg_match('/^(php[0-9]?|pht|phtml?|phar|phps|inc|sh|cgi|pl|py)$/', \FluxFiles\ReservedPaths::fold($ext)) === 1;

require_once __DIR__ . '/autoload.php';
$uploadMounts = []; // URL path prefix (no trailing slash) => realpath of the disk root
try {
    // Inside the try: a malformed .env must not turn every static request into a 500.
    \FluxFiles\EnvBootstrap::load(\FluxFiles\EnvBootstrap::serverDirs(__DIR__));
    $routerDisks = \FluxFiles\DiskConfig::load();
} catch (\Throwable $e) {
    $routerDisks = []; // a broken FLUXFILES_DISKS_CONFIG serves nothing (the API reports it)
}
$routerState = trim((string) ($_ENV['FLUXFILES_STORAGE_PATH'] ?? ''));
$routerState = realpath($routerState !== '' ? $routerState : __DIR__ . '/storage');
foreach ($routerDisks as $routerDisk) {
    if (!is_array($routerDisk) || ($routerDisk['driver'] ?? '') !== 'local' || !empty($routerDisk['private'])) {
        continue;
    }
    $mountUrl = (string) ($routerDisk['url'] ?? '');
    $mountRoot = realpath((string) ($routerDisk['root'] ?? ''));
    if ($mountRoot === false || $mountUrl === '' || $mountUrl[0] !== '/' || str_starts_with($mountUrl, '//')) {
        continue;
    }
    $mountSegs = array_values(array_filter(explode('/', $mountUrl), static fn ($p) => $p !== '' && $p !== '.'));
    if ($mountSegs === [] || in_array('..', $mountSegs, true)
        || in_array(strtolower($mountSegs[0]), ['api', 'public', 'assets', 'tests'], true)
    ) {
        continue;
    }
    // A root that is, or contains, the state dir would publish locks/, the licence key, ...
    // (a root INSIDE it, like the default storage/uploads, only publishes its own subtree).
    if ($routerState !== false
        && ($mountRoot === $routerState || strncmp($routerState, $mountRoot . DIRECTORY_SEPARATOR, strlen($mountRoot) + 1) === 0)
    ) {
        continue;
    }
    $uploadMounts['/' . implode('/', $mountSegs)] = $mountRoot;
}
uksort($uploadMounts, static fn ($a, $b) => strlen($b) <=> strlen($a)); // most specific first

foreach ($uploadMounts as $mountPrefix => $mountRoot) {
    if (strncasecmp($uri, $mountPrefix . '/', strlen($mountPrefix) + 1) !== 0) {
        continue;
    }

    // Never expose storage-resident bookkeeping (metadata sidecars, the search/folder
    // index, audit.jsonl + its archives, trash.json and the soft-deleted bytes under
    // trash/<id>/, and _fluxfiles/originals/ — the pre-watermark masters the
    // preview-only overlay model depends on staying private). Mirrors
    // docker/nginx.conf's `_fluxfiles` deny rules.
    //
    // `_fluxfiles/` is matched as a path SEGMENT at any depth, not as a fixed
    // `<mount>/_fluxfiles/` prefix: a path-scoped token puts the tenant's
    // bookkeeping at `<prefix>/_fluxfiles/…`, so the un-nested spelling is the rare
    // case (an unscoped token), not the common one. Case-INSENSITIVE, because on a
    // case-insensitive filesystem (APFS/Windows/SMB) `_FLUXFILES/` resolves to the
    // very same directory — same reasoning as FileManager::isReservedKey(). Checked
    // on the request AND on the resolved path (a symlink inside the root).
    //
    // `_variants/` is deliberately NOT blocked: variant URLs are public by design.
    $file = realpath($mountRoot . substr($uri, strlen($mountPrefix)));
    $inRoot = $file !== false && strncmp($file, $mountRoot . DIRECTORY_SEPARATOR, strlen($mountRoot) + 1) === 0;
    $checkSegs = explode('/', trim($uri, '/'));
    if ($inRoot) {
        $checkSegs = array_merge($checkSegs, explode(DIRECTORY_SEPARATOR, substr($file, strlen($mountRoot) + 1)));
    }
    foreach ($checkSegs as $segment) {
        if (\FluxFiles\ReservedPaths::canonicalName($segment) === '_fluxfiles') {
            http_response_code(403);
            header('Content-Type: text/plain; charset=utf-8');
            echo 'Forbidden';
            return true;
        }
    }

    // Dotfiles (.env, .htaccess) and scripts (source) are never public, as in the asset trees.
    if ($routerHiddenSegment($checkSegs) || ($inRoot && $routerScriptExt(strtolower(pathinfo($file, PATHINFO_EXTENSION))))) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Forbidden';
        return true;
    }

    // Path-traversal guard: the resolved file must live inside the disk root.
    if ($inRoot && is_file($file)) {
        $mimeTypes = [
            'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png',
            'gif' => 'image/gif', 'webp' => 'image/webp', 'svg' => 'image/svg+xml',
            'pdf' => 'application/pdf', 'mp4' => 'video/mp4', 'mp3' => 'audio/mpeg',
            'txt' => 'text/plain', 'doc' => 'application/msword', 'zip' => 'application/zip',
            'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        ];
        $ext = \FluxFiles\ReservedPaths::fold(pathinfo($file, PATHINFO_EXTENSION));
        $mime = $mimeTypes[$ext] ?? mime_content_type($file) ?: 'application/octet-stream';
        header('Content-Type: ' . $mime);
        header('Content-Length: ' . filesize($file));
        header('Cache-Control: public, max-age=86400');

        // Stop browsers MIME-sniffing user uploads, and neutralize active content
        // (e.g. <script> inside an SVG/HTML) so user files can't run as same-origin
        // XSS. `CSP: sandbox` lets images still render but disables scripts/plugins.
        header('X-Content-Type-Options: nosniff');
        header('Content-Security-Policy: sandbox');
        // HTML-family files are never safe to render inline — force download.
        if (in_array($ext, ['html', 'htm', 'xht', 'xhtml', 'shtml', 'shtm', 'xml', 'xsl', 'xslt', 'svg', 'svgz'], true)) {
            header('Content-Disposition: attachment; filename="' . basename($file) . '"');
        }

        readfile($file);
        return true;
    }
    break;
}

// Everything else under storage/ is server runtime state, not public content
// (ephemeral BYOB private keys, rate-limit state, locks).
// Without this the built-in server would happily serve it verbatim.
// Mirrors docker/nginx.conf's `location ^~ /storage/ { deny all; }`.
if (strncasecmp($uri, '/storage/', 9) === 0) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Forbidden';
    return true;
}

// Aliases the prefix tests cannot see (Windows 8.3 short names `STORAG~1`, symlinks): whatever
// resolves under storage/ but not under storage/uploads/ is runtime state, and bookkeeping
// directories stay private even inside uploads/.
$realUri = realpath(__DIR__ . $uri);
$realStorage = realpath(__DIR__ . '/storage');
if ($realUri !== false && $realStorage !== false && strncasecmp($realUri, $realStorage . DIRECTORY_SEPARATOR, strlen($realStorage) + 1) === 0) {
    $realUploads = realpath(__DIR__ . '/storage/uploads');
    $inUploads = $realUploads !== false && strncasecmp($realUri, $realUploads . DIRECTORY_SEPARATOR, strlen($realUploads) + 1) === 0;
    $hasBookkeeping = false;
    foreach (explode(DIRECTORY_SEPARATOR, $realUri) as $seg) {
        if (\FluxFiles\ReservedPaths::canonicalName($seg) === '_fluxfiles') { $hasBookkeeping = true; }
    }
    if (!$inUploads || $hasBookkeeping) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Forbidden';
        return true;
    }
}

// Static files: an ALLOWLIST, never "whatever exists under the document root". The built-in
// server executes any .php it falls through to and serves dotfiles verbatim, so the old
// `return false;` exposed /.env, /composer.json, /vendor/**, /scripts/*.php and
// /tests/generate-token.php (a 24 h full-privilege JWT). Only the UI's own asset trees are
// served (and `/tests/manual/` fixtures in a monorepo checkout), only as non-script files,
// never through a dotfile segment, and only when the resolved path stays inside that tree.
foreach (['/public/', '/assets/', '/tests/manual/'] as $staticPrefix) {
    if (strncasecmp($uri, $staticPrefix, strlen($staticPrefix)) !== 0) {
        continue;
    }
    if ($routerHiddenSegment($segments)) {
        break;
    }
    $treeBase = realpath(__DIR__ . rtrim($staticPrefix, '/'));
    $real = realpath(__DIR__ . $uri);
    $realExt = $real !== false ? strtolower(pathinfo($real, PATHINFO_EXTENSION)) : '';
    if ($treeBase !== false && $real !== false && is_file($real)
        && strncmp($real, $treeBase . DIRECTORY_SEPARATOR, strlen($treeBase) + 1) === 0
        && !$routerScriptExt($realExt)
    ) {
        return false; // the built-in server serves it, with its own content type
    }
    break;
}

http_response_code(404);
header('Content-Type: text/plain; charset=utf-8');
echo 'Not found';
return true;
