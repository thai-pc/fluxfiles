<?php

declare(strict_types=1);

namespace FluxFiles;

// phpcs:disable WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose, WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- core is a WordPress-independent library (it also runs standalone): streamed file handles, flock and atomic rename on storage-resident state cannot go through WP_Filesystem/wp_delete_file
// phpcs:disable WordPress.WP.AlternativeFunctions.parse_url_parse_url -- core is a WordPress-independent library; wp_parse_url() does not exist outside WordPress
// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- operator configuration read from the environment/server (not user input); core is a WordPress-independent library

/**
 * Upload-from-URL (v1, synchronous). Fetches a user-supplied public URL on the
 * server, validates it hard, and hands the result to the existing upload pipeline
 * (FileManager::upload) so it gets the same dedup / variants / AI-tag / metadata.
 *
 * Security model (see SsrfGuard):
 *   - Pre-fetch: SsrfGuard::assertSafeUrl on the URL and on EVERY redirect hop.
 *   - Per connection: SsrfGuard::assertConnectedIpSafe (DNS-rebinding backstop).
 *   - Streaming size cap (progress callback aborts past max), never buffer to RAM.
 *   - Magic-byte MIME (finfo) — never trust the remote Content-Type — plus a hard
 *     deny-list for executable / markup types, and SVG denied unless enabled.
 *
 * Redirects are followed manually (the HTTP client can't re-validate each hop's IP),
 * max 3. The socket itself is a {@see UrlFetcherInterface}: cURL by default,
 * wp_remote_get in the WordPress build.
 */
final class UrlImporter
{
    private const DEFAULT_MAX_MB = 50;
    /** Imports one user may run at the same time when neither the claim nor the env sets it. */
    private const DEFAULT_CONCURRENCY = 3;
    private const MAX_CONCURRENCY = 50;
    private const MAX_REDIRECTS = 3;

    /** Always rejected regardless of the upload extension policy. */
    private const DENIED_MIME = [
        'text/html', 'application/xhtml+xml',
        'application/x-php', 'application/x-httpd-php', 'text/x-php',
        'application/x-sh', 'text/x-shellscript', 'application/x-csh',
        'application/x-executable', 'application/x-msdos-program', 'application/x-msdownload',
        'application/x-dosexec', 'application/vnd.microsoft.portable-executable',
        'application/javascript', 'text/javascript',
    ];

    /** Detected MIME → canonical extension, so the upload policy sees a coherent name. */
    private const MIME_EXT = [
        'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif',
        'image/webp' => 'webp', 'image/avif' => 'avif', 'image/bmp' => 'bmp',
        'application/pdf' => 'pdf',
        'video/mp4' => 'mp4', 'video/webm' => 'webm', 'video/quicktime' => 'mov',
        'audio/mpeg' => 'mp3', 'audio/wav' => 'wav', 'audio/ogg' => 'ogg',
        'text/plain' => 'txt', 'text/csv' => 'csv', 'text/markdown' => 'md',
        'application/zip' => 'zip', 'application/json' => 'json',
    ];

    private ?UrlFetcherInterface $fetcher;

    public function __construct(private Claims $claims, private FileManager $fm, ?UrlFetcherInterface $fetcher = null)
    {
        $this->fetcher = $fetcher;
    }

    /**
     * Import $url into $disk. Returns the same record shape as FileManager::upload.
     *
     * @param array{path?:string,filename?:string,overwrite?:bool} $opts
     */
    public function import(string $disk, string $url, array $opts = []): array
    {
        if (!$this->claims->allowUrlImport) {
            throw new ApiException('URL import is not enabled for this account', 403, 'forbidden');
        }
        if (trim($url) === '') {
            throw new ApiException('A URL is required', 422, 'url_invalid');
        }

        // Limit is in MB (like max_upload / max_storage), converted to bytes here.
        $maxMb = $this->claims->maxImportMb > 0
            ? $this->claims->maxImportMb
            : (int) ($_ENV['FLUXFILES_IMPORT_MAX_MB'] ?? self::DEFAULT_MAX_MB);
        $maxBytes = $maxMb * 1024 * 1024;

        $slot = $this->acquireSlot();
        try {
            $tmp = TempDir::file('ffimp_');
            if ($tmp === false) {
                throw new ApiException('Could not allocate a temp file', 500, 'server_error');
            }
            try {
                $disposition = $this->fetchToTemp($url, $tmp, $maxBytes);
                return $this->finishImport($tmp, $disk, $url, $disposition, $opts);
            } finally {
                @unlink($tmp);
            }
        } finally {
            if ($slot !== null) {
                flock($slot, LOCK_UN);
                fclose($slot);
            }
        }
    }

    /**
     * `import_concurrency`: how many imports one user may run at the same time
     * (claim, else FLUXFILES_IMPORT_CONCURRENCY, else 3; at most 50). Each running
     * import holds an exclusive flock on one of N slot files; the OS drops the lock
     * when the request ends, even on a crash, so a slot can never stay taken. The
     * count is per server (slot files live in TempDir::lockDir()). If no slot file
     * can be opened at all, the import is not blocked (logged): the per-minute
     * `import_rate_limit` still applies.
     *
     * @return resource|null
     */
    private function acquireSlot()
    {
        $limit = $this->claims->importConcurrency > 0
            ? $this->claims->importConcurrency
            : (int) ($_ENV['FLUXFILES_IMPORT_CONCURRENCY'] ?? self::DEFAULT_CONCURRENCY);
        $limit = max(1, min(self::MAX_CONCURRENCY, $limit));
        $opened = false;
        if (self::slotDir() === null) {
            Log::warn('[fluxfiles] import_concurrency not enforced: no lock directory (TempDir::lockDir)');
            return null;
        }
        for ($i = 0; $i < $limit; $i++) {
            $fp = @fopen(self::slotFile($this->claims->userId, $i), 'c');
            if ($fp === false) {
                continue;
            }
            $opened = true;
            if (flock($fp, LOCK_EX | LOCK_NB)) {
                return $fp;
            }
            fclose($fp);
        }
        if (!$opened) {
            Log::warn('[fluxfiles] import_concurrency not enforced: no slot file could be opened in ' . self::slotDir());
            return null;
        }
        throw new ApiException('Too many imports are running at once. Try again when one finishes.', 429, 'rate_limited');
    }

    /** @internal Slot file $i of $userId (public for tests). Hashed: user ids never reach the file system. */
    public static function slotFile(string $userId, int $i): string
    {
        // __DIR__ keeps two installs on one host (same user ids) from sharing slots.
        return (self::slotDir() ?? TempDir::path()) . '/' . hash('sha256', __DIR__ . "\0" . $userId) . '.' . $i . '.lock';
    }

    /** Null when there is no usable lock directory: acquireSlot() then lets the import through (logged). */
    private static function slotDir(): ?string
    {
        return TempDir::lockDir('import-slots');
    }

    /**
     * Stream-fetch with per-hop SSRF re-validation. Returns the final
     * Content-Disposition header (or '') for filename resolution.
     */
    private function fetchToTemp(string $url, string $tmpPath, int $maxBytes): string
    {
        $allowlist = $this->claims->importUrlAllowlist;
        $timeout = (int) ($_ENV['FLUXFILES_IMPORT_TIMEOUT'] ?? 30);
        $current = $url;
        $disposition = '';

        for ($hop = 0; ; $hop++) {
            $safeIps = SsrfGuard::assertSafeUrl($current, $allowlist);   // every hop, before connecting

            $fetcher = $this->fetcher ??= HttpTransports::urlFetcher();
            $res = $fetcher->fetch($current, $safeIps, $safeIps, $tmpPath, $maxBytes, $timeout);
            $code = $res['status'];
            $redirectUrl = $res['redirect_url'];
            $disposition = $res['disposition'];

            // Redirect — re-validate the next hop.
            if ($code >= 300 && $code < 400 && $redirectUrl !== '') {
                if ($hop >= self::MAX_REDIRECTS) {
                    throw new ApiException('Too many redirects', 422, 'redirect_loop');
                }
                $current = $redirectUrl;
                continue;
            }
            if ($code === 401 || $code === 403) {
                throw new ApiException('The remote URL requires authentication', 422, 'auth_required');
            }
            if ($code < 200 || $code >= 300) {
                throw new ApiException('Could not download from this URL', 422, 'fetch_failed');
            }
            break;
        }

        // Final size cap (servers without Content-Length / mis-reporting).
        if (filesize($tmpPath) > $maxBytes) {
            throw new ApiException('File exceeds the import size limit', 422, 'size_exceeded');
        }
        if (filesize($tmpPath) === 0) {
            throw new ApiException('The URL returned an empty file', 422, 'fetch_failed');
        }
        return $disposition;
    }

    /**
     * Post-fetch (no network): magic-byte MIME + deny-list, derive a safe filename
     * with the right extension, then hand the temp file to FileManager::upload.
     *
     * @param array{path?:string,filename?:string,overwrite?:bool} $opts
     */
    public function finishImport(string $tmpPath, string $disk, string $sourceUrl, string $disposition = '', array $opts = []): array
    {
        $mime = $this->detectMime($tmpPath);
        if (in_array($mime, self::DENIED_MIME, true)) {
            throw new ApiException('This file type cannot be imported', 422, 'content_denied');
        }
        // SVG only with an explicit opt-in (it can carry script); denied by default in v1.
        if ($mime === 'image/svg+xml' && ($_ENV['FLUXFILES_IMPORT_ALLOW_SVG'] ?? '') !== 'true') {
            throw new ApiException('SVG import is disabled', 422, 'content_denied');
        }

        $name = $this->resolveFilename($sourceUrl, $disposition, $opts['filename'] ?? null, $mime);

        // A path forced by the JWT claim wins over the request path.
        $path = $this->claims->importPath !== null && $this->claims->importPath !== ''
            ? $this->claims->importPath
            : (string) ($opts['path'] ?? '');

        $file = [
            'name'     => $name,
            'type'     => $mime,
            'tmp_name' => $tmpPath,
            'size'     => (int) filesize($tmpPath),
            'error'    => 0,
        ];

        // Same pipeline as a normal upload: extension/quota/dedup/variants/AI-tag.
        // `overwrite` maps to upload()'s $forceUpload, which only skips the
        // content-dedup check: replacing an existing file of the same name still
        // requires the operator's `upload_collision=overwrite` (a request flag must
        // not override a `reject`/`rename` policy).
        return $this->fm->upload($disk, $path, $file, (bool) ($opts['overwrite'] ?? false));
    }

    /** Detect the real MIME from the file's magic bytes, not the remote header. */
    private function detectMime(string $tmpPath): string
    {
        $mime = @mime_content_type($tmpPath);
        return is_string($mime) && $mime !== '' ? strtolower($mime) : 'application/octet-stream';
    }

    /**
     * Filename priority: user input → Content-Disposition → URL path → fallback.
     * Always sanitized to a basename, and given an extension matching the detected
     * MIME so the upload extension policy stays coherent.
     */
    public function resolveFilename(string $url, string $disposition, ?string $userFilename, string $mime): string
    {
        $candidate = '';
        if ($userFilename !== null && trim($userFilename) !== '') {
            $candidate = $userFilename;
        } elseif ($disposition !== '' && preg_match('/filename\*?=(?:UTF-8\'\')?"?([^";]+)"?/i', $disposition, $m)) {
            $candidate = urldecode($m[1]);
        } else {
            $path = (string) parse_url($url, PHP_URL_PATH);
            $candidate = $path !== '' ? rawurldecode(basename($path)) : '';
        }

        $candidate = basename(str_replace(['\\', "\0"], ['/', ''], $candidate)); // strip traversal/null
        $candidate = preg_replace('/[^A-Za-z0-9._-]+/', '-', $candidate) ?? '';
        $candidate = trim($candidate, '-._');
        if ($candidate === '' || $candidate === '.') {
            $candidate = 'import';
        }

        // Ensure an extension that matches the detected MIME.
        $wantExt = self::MIME_EXT[$mime] ?? null;
        $curExt = strtolower(pathinfo($candidate, PATHINFO_EXTENSION));
        if ($wantExt !== null && $curExt !== $wantExt) {
            // jpeg/jpg are interchangeable; don't rename a valid jpg to jpg twice.
            if (!($wantExt === 'jpg' && in_array($curExt, ['jpg', 'jpeg'], true))) {
                $base = $curExt !== '' ? substr($candidate, 0, -(strlen($curExt) + 1)) : $candidate;
                $candidate = $base . '.' . $wantExt;
            }
        } elseif ($curExt === '' && $wantExt === null) {
            $candidate .= '.bin';
        }

        return $candidate;
    }
}
