<?php

declare(strict_types=1);

namespace FluxFiles\Files;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- JSON API exceptions: the message travels in the JSON error envelope and is never rendered as HTML

use FluxFiles\Claims;
use FluxFiles\CredentialEncryptor;
use FluxFiles\ImageToken;
use FluxFiles\MediaPoster;
use FluxFiles\StreamToken;

/**
 * The URLs a response carries for a file: the clean-original URL (static, gated
 * stream token or presigned GET), the permanent embed URL, the on-demand /img
 * endpoint and its responsive srcset, and the cached WebP variants. Split out
 * of FileManager unchanged.
 *
 * @internal Not part of the public API: reach it through FileManager.
 */
final class MediaUrl
{
    /** Longest presigned GET URL lifetime; FileManager::presign() shares it. */
    public const MAX_PRESIGN_TTL = 86400; // 24 hours

    private FileContext $ctx;

    private MetaSync $metaSync;

    public function __construct(FileContext $ctx, MetaSync $metaSync)
    {
        $this->ctx = $ctx;
        $this->metaSync = $metaSync;
    }

    /**
     * @param array<string,array<string,string>> $known existingVariants() result; a
     *        folder missing from it falls back to a per-file fileExists()
     */
    public function getFileVariants(string $disk, string $key, array $known = []): ?array
    {
        if (!$this->ctx->imageOptimizer->isImage($key)) {
            return null;
        }

        $variants = [];

        foreach (['thumb', 'medium', 'large'] as $size) {
            $vk = $this->metaSync->variantKey($key, $size);
            if ($this->variantExists($disk, $vk, $known)) {
                $variants[$size] = [
                    'url' => $this->fileUrl($disk, $vk, $known[dirname($vk)][$vk] ?? null),
                    'key' => $vk,
                ];
            }
        }

        return !empty($variants) ? $variants : null;
    }

    /**
     * The clean-original URL a response may carry, or null for a preview-only
     * token (allow_download=false). THE single gate shared by list() and every
     * operation that echoes a URL back (upload, rename, cross-copy/move, crop,
     * watermark): a stream token / presigned GET of the un-watermarked file is
     * exactly what presign/getContent/zip refuse such a token.
     */
    public function downloadUrl(string $disk, string $key, ?string $version = null): ?string
    {
        return $this->ctx->claims->allowDownload ? $this->fileUrl($disk, $key, $version) : null;
    }

    /**
     * getFileVariants() behind the same allow_download gate as downloadUrl().
     *
     * @param array<string,array<string,string>> $known see getFileVariants()
     */
    public function downloadVariants(string $disk, string $key, array $known = []): ?array
    {
        return $this->ctx->claims->allowDownload ? $this->getFileVariants($disk, $key, $known) : null;
    }

    /** Below this many candidates in a folder, per-file checks are cheaper than a listing. */
    private const VARIANT_LISTING_MIN = 8;

    /**
     * Look up existing variant files (thumb/medium/large WebP) for an image.
     *
     * The variant files that exist, per `_variants/` folder, for the images and
     * PDFs/videos among $items — one non-recursive listing per folder. Folders with
     * only a few candidates are left out (callers fall back to fileExists()), as is
     * any folder whose listing fails.
     *
     * @param array<int,array<string,mixed>> $items
     * @return array<string,array<string,string>> variants dir => [variant key => version (mtime-size)]
     */
    public function existingVariants(string $disk, array $items): array
    {
        $count = [];
        foreach ($items as $it) {
            if (($it['type'] ?? '') !== 'file') {
                continue;
            }
            $key = (string) $it['key'];
            if ($this->ctx->imageOptimizer->isImage($key) || MediaPoster::kindFor($key) !== null) {
                $dir = dirname($this->metaSync->variantKey($key, 'thumb'));
                $count[$dir] = ($count[$dir] ?? 0) + 1;
            }
        }
        $known = [];
        $fs = $this->ctx->disks->disk($disk);
        foreach ($count as $dir => $n) {
            if ($n < self::VARIANT_LISTING_MIN) {
                continue;
            }
            try {
                $set = [];
                foreach ($fs->listContents((string) $dir, false) as $v) {
                    if ($v->isFile()) {
                        $set[$v->path()] = $v->lastModified() . '-' . $v->fileSize();
                    }
                }
                $known[(string) $dir] = $set;
            } catch (\Throwable $e) {
                // fall back to per-file checks for this folder
            }
        }
        return $known;
    }

    /** @param array<string,array<string,string>> $known */
    public function variantExists(string $disk, string $variantKey, array $known): bool
    {
        $dir = dirname($variantKey);
        if (isset($known[$dir])) {
            return isset($known[$dir][$variantKey]);
        }
        return $this->ctx->disks->disk($disk)->fileExists($variantKey);
    }

    /**
     * Shape ImageOptimizer::process() output for a response, behind the same
     * allow_download gate as downloadUrl() — clean WebP variants are as much a
     * copy of the original as its URL.
     *
     * @param array<string,array{key:string,width:int,height:int}> $processed
     */
    public function variantUrls(string $disk, array $processed): ?array
    {
        if (!$this->ctx->claims->allowDownload) {
            return null;
        }
        $out = [];
        foreach ($processed as $sizeName => $info) {
            $out[$sizeName] = [
                'url'    => $this->fileUrl($disk, $info['key']),
                'key'    => $info['key'],
                'width'  => $info['width'],
                'height' => $info['height'],
            ];
        }
        return $out;
    }

    /**
     * Is this a local disk served through gated per-file stream tokens? True only
     * when the disk is local, marked `'private' => true`, and a stream secret is
     * configured (setStreamSecret). Such a disk has no static/permanent URL.
     */
    public function isGatedLocal(array $config): bool
    {
        return ($config['driver'] ?? '') === 'local'
            && !empty($config['private'])
            && $this->ctx->streamSecret !== '';
    }

    /**
     * `{apiBasePath}{route}?token=…`. A base that already carries a query string (WordPress
     * on plain permalinks: `…/index.php?rest_route=/fluxfiles/v1/api/fm`) must be joined with
     * `&`, not a second `?` — otherwise the token is swallowed into the `rest_route` value and
     * every /img and /stream link 404s (broken previews, dead private-storage links).
     */
    public function mediaRouteUrl(string $route, string $token): string
    {
        $sep = strpos($this->ctx->apiBasePath, '?') !== false ? '&' : '?';
        return $this->ctx->apiBasePath . $route . $sep . 'token=' . rawurlencode($token);
    }

    /** Mint the /api/fm/stream?token=… URL for one file on a gated local disk. */
    public function gatedLocalUrl(string $disk, string $path): string
    {
        $byob = $this->mediaTokenByob($disk);
        $token = StreamToken::mint($disk, $path, $this->ctx->claims->userId, $this->mediaTokenTtl($disk), $this->ctx->streamSecret, $this->ctx->claims->auditReads, $byob);
        return $this->mediaRouteUrl('/stream', $token);
    }

    /**
     * Lifetime of a per-file media token. One for a BYOB disk carries (encrypted)
     * credentials in a URL, so it gets the same ceiling as a BYOB access JWT.
     */
    public function mediaTokenTtl(string $disk): int
    {
        $ttl = $this->ctx->claims->streamTokenTtl > 0 ? $this->ctx->claims->streamTokenTtl : 3600;
        return $this->ctx->claims->isByobDisk($disk) ? min($ttl, 1800) : $ttl;
    }

    /**
     * A BYOB disk's config, encrypted for a per-file media token: /stream and /img are
     * authenticated by that token alone, so they have no access JWT to read it from.
     * One blob per request, since a listing mints a token per file.
     */
    public function mediaTokenByob(string $disk): ?string
    {
        $config = $this->ctx->claims->getByobConfig($disk);
        if ($config === null) {
            return null;
        }
        unset($config['_pinned_ip']); // re-resolved when the endpoint opens the blob
        return $this->ctx->mediaByobBlobs[$disk] ??= CredentialEncryptor::encrypt($config, $this->ctx->streamSecret);
    }

    /**
     * Base URL for the on-demand WebP endpoint of one image file, or null when
     * the feature is off (claim disabled, no stream secret, or not an image). The
     * host appends `&width=…&quality=…`. Reuses the stream secret (= FLUXFILES_SECRET).
     */
    public function imgBaseUrl(string $disk, string $path, ?string $version = null): ?string
    {
        if (!$this->ctx->claims->webpEnabled || $this->ctx->streamSecret === ''
            || !$this->ctx->imageOptimizer->isImage($path)) {
            return null;
        }
        $ttl = $this->mediaTokenTtl($disk);
        $maxWidth = $this->ctx->claims->webpMaxWidth > 0 ? $this->ctx->claims->webpMaxWidth : 2000;
        $token = ImageToken::mint(
            $disk,
            $path,
            $this->ctx->claims->userId,
            $ttl,
            $this->ctx->streamSecret,
            $maxWidth,
            $this->ctx->claims->webpDefaultQuality,
            $this->ctx->claims->watermark,
            // A preview-only token must not get the clean original out of /img's
            // fall-through paths either — presign/getContent/zip all refuse it.
            $this->ctx->claims->allowDownload,
            $this->mediaTokenByob($disk),
            // A watermark logo can change without the source file changing, and the version
            // only tracks the source: those URLs stay unique per listing. A BYOB token is
            // unique anyway (random blob), so it keeps its full lifetime.
            empty($this->ctx->claims->watermark['enabled']) && !$this->ctx->claims->isByobDisk($disk) ? $version : null
        );
        return $this->mediaRouteUrl('/img', $token);
    }

    /**
     * Build a responsive `srcset` string from an image's on-demand endpoint base
     * and the tenant's width ladder. Pure metadata — no image is read. Widths are
     * capped at the source width (the transform never upsizes) and webp_max_width;
     * the largest serveable 100px-multiple of the source is always offered as the
     * full-resolution candidate. Returns '' when there's nothing useful to emit.
     */
    public function buildSrcset(string $imgBase, int $naturalWidth): string
    {
        $parts = [];
        foreach ($this->srcsetWidthList($imgBase, $naturalWidth) as $w) {
            $parts[] = $imgBase . '&width=' . $w . ' ' . $w . 'w';
        }
        return implode(', ', $parts);
    }

    /** The candidate widths buildSrcset() renders (ascending); [] = no responsive set. @return int[] */
    public function srcsetWidthList(string $imgBase, int $naturalWidth): array
    {
        // A BYOB disk with key auth makes each URL several KB; one per width would bloat
        // every listing. img_base still works, so the image just isn't responsive.
        if (strlen($imgBase) > 3000) {
            return [];
        }
        // Too small to bother with responsive variants.
        if ($naturalWidth > 0 && $naturalWidth < 100) {
            return [];
        }
        $maxWidth = $this->ctx->claims->webpMaxWidth > 0 ? $this->ctx->claims->webpMaxWidth : 2000;
        // Largest 100px-multiple we can honestly serve (floor → never claim upscale).
        $ceiling = $naturalWidth > 0
            ? min($maxWidth, max(100, (int) floor($naturalWidth / 100) * 100))
            : $maxWidth;

        $widths = [];
        foreach ($this->ctx->claims->srcsetWidths as $w) {
            if ($w >= 100 && $w <= $ceiling) {
                $widths[$w] = true;
            }
        }
        $widths[$ceiling] = true;   // always offer the full-resolution candidate
        $widths = array_keys($widths);
        sort($widths);
        return $widths;
    }

    /**
     * A stable, non-expiring URL for embedding (editors, saved content), or null
     * when none exists. Local disks and public disks / disks with a `public_url`
     * (CDN / custom domain) have one; a private bucket without a public domain
     * does not (its only URL is a short-lived presigned one).
     */
    public function permanentUrl(string $disk, string $path): ?string
    {
        $config = $this->ctx->disks->config($disk);

        if (($config['driver'] ?? '') === 'local') {
            // A gated (private) local disk has no stable URL — only the short-lived
            // tokened stream URL — so there's no permanent URL to embed.
            if ($this->isGatedLocal($config)) {
                return null;
            }
            return rtrim($config['url'] ?? '/storage/uploads', '/') . '/' . $path;
        }

        $publicUrl = rtrim($config['public_url'] ?? '', '/');
        if ($publicUrl !== '') {
            return $publicUrl . '/' . $path;
        }

        if (($config['visibility'] ?? 'private') === 'public') {
            $bucket = $config['bucket'] ?? '';
            if (!empty($config['endpoint'])) {
                return rtrim($config['endpoint'], '/') . '/' . $bucket . '/' . $path;
            }
            $region = $config['region'] ?? 'us-east-1';
            // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- public URL of a file in the OPERATOR'S OWN S3 bucket (BYOB storage the user configured); the plugin ships and loads no script, style or image from any third party
            return "https://{$bucket}.s3.{$region}.amazonaws.com/{$path}";
        }

        return null;
    }

    /** @param ?string $version mtime-size of $path; lets a presigned image URL repeat, see presignGetUrl() */
    public function fileUrl(string $disk, string $path, ?string $version = null): string
    {
        $config = $this->ctx->disks->config($disk);

        if (($config['driver'] ?? '') === 'local') {
            // Gated local disk → tokened stream URL; otherwise the static disk URL.
            if ($this->isGatedLocal($config)) {
                return $this->gatedLocalUrl($disk, $path);
            }
            $baseUrl = rtrim($config['url'] ?? '/storage/uploads', '/');
            return $baseUrl . '/' . $path;
        }

        // SFTP has neither a static URL nor presigned URLs — every download/preview
        // is streamed through the app via a tokened /api/fm/stream link (the same
        // mechanism gated local media uses). Needs a stream secret to be set.
        if (($config['driver'] ?? '') === 'sftp') {
            return $this->ctx->streamSecret !== ''
                ? $this->gatedLocalUrl($disk, $path)
                : ''; // feature off → no servable URL
        }

        // S3/R2. Private disks (the default) are served through short-lived presigned
        // GET URLs so objects work even on private buckets. Public disks return a direct
        // URL — using public_url (CDN / R2 custom domain) when set, otherwise the
        // bucket/endpoint URL.
        $visibility = $config['visibility'] ?? 'private';
        if ($visibility !== 'public') {
            // Media files get a longer presigned TTL (preview_url_ttl) so a long
            // video doesn't expire mid-playback; everything else uses the disk default.
            $ttlOverride = ($this->ctx->claims->previewUrlTtl > 0 && Claims::isMediaPath($path))
                ? $this->ctx->claims->previewUrlTtl
                : null;
            $signed = $this->presignGetUrl($disk, $path, $config, $ttlOverride, $version);
            if ($signed !== null) {
                return $signed;
            }
            // Fall through to a direct URL if presigning is unavailable.
        }

        $publicUrl = rtrim($config['public_url'] ?? '', '/');
        if ($publicUrl !== '') {
            return $publicUrl . '/' . $path;
        }

        $bucket = $config['bucket'] ?? '';
        if (!empty($config['endpoint'])) {
            return rtrim($config['endpoint'], '/') . '/' . $bucket . '/' . $path;
        }
        $region = $config['region'] ?? 'us-east-1';
        // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- public URL of a file in the OPERATOR'S OWN S3 bucket (BYOB storage the user configured); the plugin ships and loads no script, style or image from any third party
        return "https://{$bucket}.s3.{$region}.amazonaws.com/{$path}";
    }

    /**
     * Build a presigned GET URL for an S3/R2 object so private buckets can serve it.
     * TTL is taken from the disk's `url_ttl` (default 1 hour), clamped to MAX_PRESIGN_TTL.
     * Returns null if signing is not possible so the caller can fall back.
     */
    public function presignGetUrl(string $disk, string $path, array $config, ?int $ttlOverride = null, ?string $version = null): ?string
    {
        $ttl = $ttlOverride ?? (int) ($config['url_ttl'] ?? 3600);
        if ($ttl < 1) {
            $ttl = 3600;
        }
        if ($ttl > self::MAX_PRESIGN_TTL) {
            $ttl = self::MAX_PRESIGN_TTL;
        }

        try {
            $client = $this->ctx->disks->s3Client($disk);
            $params = [
                'Bucket'                     => $config['bucket'] ?? '',
                'Key'                        => $path,
                'ResponseContentDisposition' => $this->presignDisposition($path),
                'ResponseContentType'        => self::presignContentType($path),
            ];
            $start = time();
            // Images in a listing: sign from a window boundary, so opening a folder again
            // returns the same URLs and the browser reuses what it has. Never valid for longer
            // than $ttl. The version makes the URL change with the object (S3 ignores it in
            // the header, but it is part of the signed query).
            $window = min(900, intdiv($ttl, 4));
            if ($version !== null && $window > 1 && $this->ctx->imageOptimizer->isImage($path)) {
                $start -= $start % $window;
                $params['ResponseCacheControl'] = 'private, max-age=' . $window . ', ff-v=' . $version;
            }
            $cmd = $client->getCommand('GetObject', $params);
            $request = $client->createPresignedRequest($cmd, $start + $ttl, ['start_time' => $start]);
            return (string) $request->getUri();
        } catch (\Throwable $e) {
            \FluxFiles\Log::warn('FluxFiles: presign GET URL failed — ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Content-Type (by extension) and, for a type not safe to render inline, an
     * attachment Content-Disposition, for any write that creates an S3 object.
     *
     * @return array{ContentType:string,ContentDisposition?:string}
     */
    public static function s3TypeHeaders(string $key): array
    {
        $type = self::presignContentType($key);
        $out = ['ContentType' => $type];
        if (!preg_match('#^(video/|audio/|image/(?!svg))|^application/pdf$#', $type)) {
            $out['ContentDisposition'] = 'attachment';
        }
        return $out;
    }

    /**
     * Content-Type to sign into a presigned S3/R2 GET URL, derived from the
     * extension — never from what the object was stored with. The stored
     * Content-Type is client-controlled: it is not part of a presigned PUT's
     * signature, and Flysystem sniffs it from the bytes on a string write. So a
     * `photo.png` PUT with `Content-Type: text/html` would otherwise come back
     * from the bucket as inline (by extension, above) HTML. Overriding it here
     * keeps the disposition and the type in agreement.
     */
    public static function presignContentType(string $path): string
    {
        return (new \League\MimeTypeDetection\ExtensionMimeTypeDetector())
            ->detectMimeTypeFromPath($path) ?? 'application/octet-stream';
    }

    /**
     * Content-Disposition to sign into a presigned S3/R2 GET URL.
     *
     * The same inline-safe set as MediaEndpoint::stream() and the Share route: media,
     * raster images and PDF stay inline so <video>/<img>/pdf preview works, and
     * everything else — .svg and .html above all — is forced to attachment.
     *
     * This matters even though the bucket is a different origin from FluxFiles (so
     * no main JWT is reachable): an .svg served inline still executes as active
     * content in the BUCKET's origin, and a custom R2/CDN domain is commonly a
     * subdomain of the host app's site, which makes it same-site for SameSite=Lax
     * cookies. Nothing sanitizes SVG on the way in (ImageOptimizer leaves it alone
     * by design), so the disposition is the control.
     */
    public function presignDisposition(string $path): string
    {
        // MIME by extension, never sniffed — an .html that sniffs as text/html must
        // not become active content.
        $mime = (new \League\MimeTypeDetection\ExtensionMimeTypeDetector())
            ->detectMimeTypeFromPath($path) ?? 'application/octet-stream';
        $inline = (bool) preg_match('#^(video/|audio/|image/(?!svg))|^application/pdf$#', $mime);

        $name  = basename($path);
        $ascii = preg_replace('/[^\x20-\x7E]/', '_', $name) ?? 'file';
        $ascii = str_replace(['"', '\\'], '_', $ascii);

        return ($inline ? 'inline' : 'attachment')
            . '; filename="' . $ascii . '"'
            . "; filename*=UTF-8''" . rawurlencode($name);
    }
}
