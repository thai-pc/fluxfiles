<?php

declare(strict_types=1);

namespace FluxFiles;

// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- core is a WordPress-independent library (it also runs standalone); this writes one small guard file into a local disk root

/**
 * Defense in depth for uploaded files on LOCAL disks served straight by Apache.
 *
 * `.html/.htm/.xhtml/.xml/.svg` uploads are allowed by default, so a file served
 * from the disk root would run as same-origin script. `router.php` / `nginx.conf`
 * already answer those with `CSP: sandbox` + `attachment`; Apache needs the same in
 * an `.htaccess`. On the first write into a local disk root core drops one there
 * (CSP sandbox, nosniff, attachment for the active-content types, no script
 * execution), exactly like FluxDirGuard does for `_fluxfiles/`:
 *   - never overwrites an operator's `.htaccess` (or the WordPress plugin's);
 *     only an unmodified older copy of OUR guard is refreshed;
 *   - skipped when the root has an `index.php` (it is then a site docroot, where
 *     "no PHP" would break the site);
 *   - best-effort, a failure is logged and never thrown.
 * nginx ignores .htaccess; its config must carry the same headers (see nginx.conf).
 */
final class UploadRootGuard
{
    public const FILENAME = '.htaccess';

    public const HTACCESS = <<<'HTACCESS'
# FluxFiles upload-root guard: uploaded files are data, never code. (v2)
# (Only FileInfo/AuthConfig-level directives: no php_flag/Options, which a stricter
# AllowOverride would turn into a 500 for every upload.)
# Apache maps EVERY extension in a name (mod_mime), so `a.html.zz` is served as
# text/html: the type matches below end in `(\.|$)`, not `$`.
<IfModule mod_headers.c>
    Header always set X-Content-Type-Options "nosniff"
    # Every file, whatever its name: an opened document cannot run script, while
    # images and media still display.
    Header always set Content-Security-Policy "sandbox"
    <FilesMatch "\.(?i:html?|xht(ml)?|shtml?|xml|xslt?|svgz?)(\.|$)">
        Header always set Content-Disposition "attachment"
    </FilesMatch>
</IfModule>
# HTML/XML-family documents are never rendered, even without mod_headers.
<FilesMatch "\.(?i:html?|xht(ml)?|shtml?|xml|xslt?)(\.|$)">
    ForceType application/octet-stream
</FilesMatch>
<IfModule !mod_headers.c>
    # No CSP sandbox available: no upload may render as a document (SVG, RDF,
    # MathML, any +xml type), so every file is served as plain bytes.
    ForceType application/octet-stream
</IfModule>
<FilesMatch "\.(?i:php[0-9]?|phtml|phar|pht|phps)(\.|$)">
    <IfModule mod_authz_core.c>
        Require all denied
    </IfModule>
    <IfModule !mod_authz_core.c>
        Order deny,allow
        Deny from all
    </IfModule>
</FilesMatch>

HTACCESS;

    private const MARKER = '# FluxFiles upload-root guard';

    /**
     * sha256 of every earlier guard body core wrote. Only an exact match is
     * refreshed: an operator who edited the generated file keeps their edits
     * (a warning is logged instead).
     */
    private const PREVIOUS_SHA256 = [
        'da0c4af8bff16029e6b1931bd286fb0d1a2d628859084a472cb51e3a88bb5823', // v1 (core <= 1.8.5)
    ];

    /** @var array<string,true> */
    private static array $done = [];
    /** @var array<string,bool> root => is the root .htaccess ours (per-request cache) */
    private static array $ours = [];

    /** Drop the guard into $root when it is missing. */
    public static function ensure(string $root): void
    {
        $root = rtrim($root, '/\\');
        if ($root === '' || isset(self::$done[$root])) {
            return;
        }
        self::$done[$root] = true;
        try {
            $path = $root . '/' . self::FILENAME;
            if (!is_dir($root) || file_exists($root . '/index.php')) {
                return;
            }
            if (file_exists($path)) {
                // Only an unmodified older copy of OUR guard is refreshed (it was too
                // narrow before v2); an operator's own or edited file is never touched.
                $current = (string) @file_get_contents($path);
                if ($current === self::HTACCESS || !str_starts_with($current, self::MARKER)) {
                    return;
                }
                if (!in_array(hash('sha256', $current), self::PREVIOUS_SHA256, true)) {
                    if (WarnThrottle::due('upload-root-guard-edited|' . $root, 86400)) {
                        Log::warn('FluxFiles: ' . $path . ' is an edited copy of an older upload-root guard and'
                            . ' was left alone. Compare it with UploadRootGuard::HTACCESS: the old one does not'
                            . ' sandbox names such as a.html.zz.');
                    }
                    return;
                }
            }
            if (@file_put_contents($path, self::HTACCESS) !== false) {
                self::$ours[$root] = true;
            }
        } catch (\Throwable $e) {
            \FluxFiles\Log::warn('FluxFiles: could not write the upload-root guard: ' . $e->getMessage());
        }
    }

    /**
     * Is this DISK-relative key the guard file core wrote at a local disk root (so it is
     * hidden from listings, quota and indexing)? Only OUR file qualifies (marker line):
     * an operator's own root `.htaccess` stays an ordinary, visible file.
     *
     * @param array<string,mixed> $diskConfig
     */
    public static function isRootGuardKey(array $diskConfig, string $key): bool
    {
        if (trim($key, '/') !== self::FILENAME || ($diskConfig['driver'] ?? 'local') !== 'local' || empty($diskConfig['root'])) {
            return false;
        }
        $root = rtrim((string) $diskConfig['root'], '/\\');
        if (!isset(self::$ours[$root])) {
            $head = is_file($root . '/' . self::FILENAME) ? (string) @file_get_contents($root . '/' . self::FILENAME, false, null, 0, 64) : '';
            self::$ours[$root] = str_starts_with($head, self::MARKER);
        }
        return self::$ours[$root];
    }

    /** Test hook: forget the per-request cache. */
    public static function reset(): void
    {
        self::$done = [];
        self::$ours = [];
    }
}
