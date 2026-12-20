<?php

declare(strict_types=1);

namespace FluxFiles\Files;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- JSON API exceptions: the message travels in the JSON error envelope and is never rendered as HTML

use FluxFiles\ApiException;
use FluxFiles\Claims;
use FluxFiles\HiddenNames;
use FluxFiles\ReservedPaths;

/**
 * Name rules: allowed/dangerous extensions, name characters and length, collision
 * names and target availability. Split out of FileManager unchanged.
 *
 * @internal Not part of the public API: reach it through FileManager.
 */
final class NamePolicy
{
    private FileContext $ctx;

    private Claims $claims;

    private AccessPolicy $access;

    public function __construct(FileContext $ctx, AccessPolicy $access)
    {
        $this->ctx = $ctx;
        $this->claims = $ctx->claims;
        $this->access = $access;
    }

    /**
     * Extensions that are always blocked regardless of allowedExt. Public so modules
     * read it through ModuleHost::DANGEROUS_EXTENSIONS; this stays its single home.
     */
    public const DANGEROUS_EXTENSIONS = [
        'php', 'phtml', 'phar', 'php3', 'php4', 'php5', 'php7', 'phps',
        // Handler-mapped on common Apache/cPanel (EasyApache `.php8`, older
        // Debian/Ubuntu `ph(p[3457]?|t|tml)`), plus server-side includes.
        'php2', 'php6', 'php8', 'php9', 'pht', 'phtm', 'phpt', 'pgif', 'shtml', 'shtm', 'stm',
        'cgi', 'pl', 'py', 'rb', 'sh', 'bash', 'bat', 'cmd', 'com',
        'exe', 'dll', 'msi', 'scr', 'vbs', 'wsf', 'jsp', 'jspx',
        'asp', 'aspx', 'asa', 'ashx', 'asmx', 'htaccess', 'htpasswd',
    ];

    /**
     * Whole filenames that reconfigure the web server / PHP for the directory
     * they land in, regardless of extension: `.user.ini` (PHP-FPM per-dir ini —
     * `auto_prepend_file` turns any upload into code), `web.config` (IIS
     * handler mappings). Compared case-insensitively.
     */
    private const DANGEROUS_FILENAMES = ['.user.ini', 'web.config', '.htaccess', '.htpasswd'];

    /**
     * Longest name (bytes) any entry may have. Filesystems cap a name at 255 bytes,
     * and FluxFiles derives longer names from it: the metadata sidecar adds `.json`
     * (5) and an image variant `_medium.webp` (12). Staying under 240 keeps every
     * derived name legal, so a long name is refused up front (400) instead of
     * failing halfway through a write.
     */
    private const MAX_NAME_BYTES = 240;

    /** Hard cap on the rename probe so a pathological folder can't loop forever. */
    private const MAX_COLLISION_TRIES = 10000;

    /**
     * Find a non-colliding filename in $dirUser by appending ` (1)`, ` (2)`, … to the
     * base name while preserving the extension (extension immutability), e.g.
     * `photo.jpg` → `photo (1).jpg` (Finder / Google Drive / Windows style).
     * $dirUser/$name are UNSCOPED (user-relative); returns the chosen unscoped
     * filename. Falls back to a short random suffix if the numeric probe is exhausted.
     */
    /** @var array<string,int> next ` (n)` to try per directory+name, so many same-name entries stay linear */
    private array $collisionHint = [];

    public function uniqueName($fs, string $dirUser, string $name, array $planned = []): string
    {
        $dot  = strrpos($name, '.');
        $base = $dot === false ? $name : substr($name, 0, $dot);
        $ext  = $dot === false ? '' : substr($name, $dot); // includes the leading dot
        $prefix = $dirUser === '' ? '' : $dirUser . '/';
        // Keep the suffixed name inside MAX_NAME_BYTES (cut the base on a character boundary).
        $room = max(1, self::MAX_NAME_BYTES - strlen($ext) - 14);
        if (strlen($base) > $room) {
            $base = mb_strcut($base, 0, $room, 'UTF-8');
        }

        // A zip with thousands of same-name entries asked for ` (1)`, ` (2)`, … from 1 every
        // time (quadratic): resume where the last call for this name stopped. Names below
        // the hint were taken when it was set, so skipping them never picks a taken name.
        $hintKey = mb_strtolower($prefix . $base . $ext);
        $useHint = $planned !== [];   // only an extract tracks what it has claimed; a presign claims nothing, so a repeat must see ` (1)` again
        for ($i = $useHint ? ($this->collisionHint[$hintKey] ?? 1) : 1; $i <= self::MAX_COLLISION_TRIES; $i++) {
            $candidate = $base . ' (' . $i . ')' . $ext;
            $scopedCandidate = $this->access->scopedPath($prefix . $candidate);
            // $planned: case-folded keys an in-progress extract has already claimed.
            if (!isset($planned[mb_strtolower($scopedCandidate)]) && !$fs->fileExists($scopedCandidate)) {
                if ($useHint) {
                    $this->collisionHint[$hintKey] = $i + 1;
                }
                return $candidate;
            }
        }
        // Exhausted (extremely unlikely) — random suffix is effectively collision-free.
        return $base . ' (' . bin2hex(random_bytes(4)) . ')' . $ext;
    }

    public function assertExt(string $ext): void
    {
        if ($this->claims->allowedExt === null) {
            return;
        }
        if (!in_array($ext, $this->claims->allowedExt, true)) {
            throw new ApiException("File extension not allowed: {$ext}", 403, 'ext_not_allowed', ['ext' => $ext]);
        }
    }

    /**
     * A relocation (move/copy, same- or cross-disk) may rename a file but must
     * not change its type: the destination extension has to match the source
     * AND stay within the JWT allowedExt policy. This closes the move/copy
     * vectors for bypassing the upload extension rules (mirrors rename).
     */
    public function assertRelocationExt(string $scopedFrom, string $scopedTo): void
    {
        // Only rename() used to call assertSafeFilename() — move/copy/crossMove/
        // crossCopy all funnel through here, so checking it once here closes the
        // double-extension gap (e.g. "shell.php.jpg") for all four at once.
        $this->assertSafeFilename(basename($scopedTo));

        $srcExt = strtolower(pathinfo($scopedFrom, PATHINFO_EXTENSION));
        $dstExt = strtolower(pathinfo($scopedTo, PATHINFO_EXTENSION));
        if ($srcExt !== $dstExt) {
            throw new ApiException(
                'Changing the file extension is not allowed',
                400,
                'ext_changed',
                ['from' => $srcExt, 'to' => $dstExt]
            );
        }
        $this->assertExt($dstExt);
    }

    /**
     * Check ALL extensions in a filename to block double-extension attacks
     * like "shell.php.jpg" which some servers may execute as PHP.
     */
    public function assertSafeFilename(string $name): void
    {
        // Trailing dots/spaces are dropped by Windows filesystems, so "x.php " or
        // "x.php." lands as "x.php" — compare on the name Windows would keep.
        $name = rtrim($name, ". \t");
        // Folded as a case-insensitive filesystem would, not just ASCII-lowercased.
        $folded = rtrim(ReservedPaths::fold($name), ". \t");
        if (in_array($folded, self::DANGEROUS_FILENAMES, true)
            || in_array(ReservedPaths::canonicalName($name), self::DANGEROUS_FILENAMES, true)) {
            throw new ApiException("Dangerous filename: {$name}", 403, 'ext_dangerous');
        }
        $parts = explode('.', $folded);
        array_shift($parts); // remove the base name
        foreach ($parts as $part) {
            $part = rtrim(explode(':', $part, 2)[0], " \t"); // NTFS `x.ext:stream`
            if (in_array($part, self::DANGEROUS_EXTENSIONS, true)) {
                throw new ApiException("Dangerous extension detected in filename: {$part}", 403, 'ext_dangerous');
            }
        }
    }

    /**
     * The last segment of a key — locale-independent, unlike basename(), so it
     * can be compared byte-for-byte against a validated name.
     */
    public static function leafOf(string $key): string
    {
        $key = rtrim($key, '/');
        $pos = strrpos($key, '/');
        return $pos === false ? $key : substr($key, $pos + 1);
    }

    /**
     * Name checks on the FINAL storage key of a file write — never on the
     * client-supplied name it was built from, since scopedPath() can collapse
     * `.`/`..`/empty segments and promote a different segment to the leaf.
     * Refuses a target that is the tenant root itself or a dot-only leaf, then
     * applies the allowed_ext and dangerous-name rules (upload()'s order) to the
     * real leaf.
     */
    public function assertFileLeaf(string $scopedKey): void
    {
        $leaf = self::leafOf($scopedKey);
        if (trim($this->access->outKey($scopedKey), '/') === '' || trim($leaf, ". \t") === '') {
            throw new ApiException('Name contains invalid characters', 400, 'name_invalid');
        }
        $this->assertExt(strtolower(pathinfo($leaf, PATHINFO_EXTENSION)));
        $this->assertSafeFilename($leaf);
        $this->assertNameNotHidden($leaf);
    }

    /**
     * Reject if a file or directory already exists at the destination, so
     * rename/move/copy never silently overwrite. Some adapters throw on the
     * directoryExists() probe — that is treated as "not a directory", not a hard error.
     */
    public function assertTargetAvailable($fs, string $target): void
    {
        try {
            if ($fs->fileExists($target) || $fs->directoryExists($target)) {
                throw new ApiException('A file or folder with that name already exists', 409, 'name_exists');
            }
        } catch (ApiException $e) {
            throw $e;
        } catch (\Throwable $e) {
            // Some adapters may throw on the existence probe; allow the operation.
        }
    }

    public function assertUploadSize(float $sizeMb): void
    {
        if ($sizeMb > $this->claims->maxUploadMb) {
            throw new ApiException(
                "File too large: {$sizeMb}MB exceeds limit of {$this->claims->maxUploadMb}MB",
                413,
                'upload_too_large',
                ['max' => $this->claims->maxUploadMb . 'MB']
            );
        }
    }

    /**
     * ONE name rule for upload, mkdir, rename, extract and restore: not empty / dots
     * only (a path segment, not a name), none of `<>:"/\|?*` or a control character,
     * and within MAX_NAME_BYTES. `$checkChars = false` keeps only the length rule (a
     * restore of a name that was legal when it was stored).
     */
    public function assertValidName(string $name, bool $checkChars = true): void
    {
        if ($checkChars) {
            if (trim($name, ". \t") === '' || preg_match('/[<>:"\/\\\\|?*\x00-\x1f\x7f]/', $name)) {
                throw new ApiException('Name contains invalid characters', 400, 'name_invalid');
            }
            $this->assertNameNotHidden($name);
        }
        if (strlen($name) > self::MAX_NAME_BYTES) {
            throw new ApiException('Name is too long', 400, 'name_too_long', ['max' => self::MAX_NAME_BYTES]);
        }
    }

    /** A hidden name would vanish from the listing the moment it was written. */
    public function assertNameNotHidden(string $name): void
    {
        if (HiddenNames::matches($name)) {
            throw new ApiException("This name is reserved and hidden: {$name}", 400, 'name_hidden', ['name' => $name]);
        }
    }

    public function validateUploadName(string $name, int $sizeBytes = 0): void
    {
        $this->assertValidName($name);
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $this->assertExt($ext);
        $this->assertSafeFilename($name);
        if ($sizeBytes > 0) {
            $this->assertUploadSize($sizeBytes / (1024 * 1024));
        }
    }
}
