<?php

declare(strict_types=1);

namespace FluxFiles;

/**
 * Self-hosted update client for the commercial modules. No third-party platform:
 * the vendor runs a tiny update server (see docs/update-server.example.php) that
 * verifies the license and returns a SIGNED manifest pointing at the module zip.
 *
 * Trust chain (offline-verifiable, like LicenseManager):
 *   1. The manifest is an Ed25519-signed token (header.payload.sig) — the client
 *      verifies it with the embedded RELEASE public key, so a compromised server or
 *      a MITM can't feed a malicious version/URL.
 *   2. The manifest carries the zip's sha256; the client re-hashes the downloaded
 *      bytes and refuses a mismatch. So the zip's integrity is anchored to the
 *      signature even when it's served from a plain CDN/GitHub release.
 *
 * The runtime never *requires* this — modules already run offline (perpetual
 * licences keep working without the network). This only pulls NEW builds.
 */
final class UpdateClient
{
    /**
     * Embedded Ed25519 RELEASE public key(s) (base64), keyed by `kid`. The matching
     * private key signs manifests offline and never ships. Replace at release time.
     *
     * @var array<string,string>
     */
    private const RELEASE_PUBLIC_KEYS = [
        // Set at release time; matching private key signs manifests offline (gitignored).
        'r1' => 'v0LL3IVHN7DfqW8P4cp271O2O46NhBz6tOBictUHIhM=',
    ];

    /** @var array<string,string> */
    private array $keys;

    /** @var array<string,string>|null set only by overridePublicKeys() (CLI tests) */
    private static ?array $keyOverride = null;

    /** @param array<string,string>|null $publicKeys override (tests); null = embedded */
    public function __construct(?array $publicKeys = null)
    {
        $this->keys = $publicKeys ?? self::$keyOverride ?? array_filter(self::RELEASE_PUBLIC_KEYS);
    }

    /**
     * Test seam for the CLI e2e tests (a throwaway release key signs their manifests).
     * Honoured only in the CLI with FLUXFILES_TESTING defined and outside WordPress, like
     * LicenseManager::overridePublicKeys(), so no web request can swap the trust anchor.
     *
     * @param array<string,string>|null $keys
     */
    public static function overridePublicKeys(?array $keys): void
    {
        if (PHP_SAPI !== 'cli' || !defined('FLUXFILES_TESTING') || defined('ABSPATH')) {
            return;
        }
        self::$keyOverride = $keys;
    }

    /**
     * Verify a signed manifest token and return its payload, or null when invalid
     * (bad signature / unknown key / malformed / expired). Never throws.
     *
     * Token = base64url(headerJson).base64url(payloadJson).base64url(sig), where
     * header = {"alg":"Ed25519","kid":"r1"} and payload carries at least
     * {module, version, url, sha256}.
     *
     * @return array<string,mixed>|null
     */
    public function verifyManifest(string $token, ?int $now = null, ?string $expectedModule = null): ?array
    {
        if ($token === '' || !function_exists('sodium_crypto_sign_verify_detached')) {
            return null;
        }
        $parts = explode('.', trim($token));
        if (count($parts) !== 3) {
            return null;
        }
        [$h64, $p64, $s64] = $parts;
        $headerJson = self::b64urlDecode($h64);
        $payloadJson = self::b64urlDecode($p64);
        $sig = self::b64urlDecode($s64);
        if ($headerJson === null || $payloadJson === null || $sig === null) {
            return null;
        }
        $header = json_decode($headerJson, true);
        if (!is_array($header) || ($header['alg'] ?? '') !== 'Ed25519') {
            return null;
        }
        $pubB64 = $this->keys[(string) ($header['kid'] ?? '')] ?? null;
        if ($pubB64 === null || $pubB64 === '') {
            return null;
        }
        $pub = base64_decode($pubB64, true);
        if ($pub === false || strlen($pub) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES || strlen($sig) !== SODIUM_CRYPTO_SIGN_BYTES) {
            return null;
        }
        if (!sodium_crypto_sign_verify_detached($sig, $h64 . '.' . $p64, $pub)) {
            return null;
        }
        $payload = json_decode($payloadJson, true);
        if (!is_array($payload)
            || !is_string($payload['module'] ?? null) || $payload['module'] === ''
            || !is_string($payload['version'] ?? null) || $payload['version'] === ''
            || ($payload['url'] ?? '') === '' || ($payload['sha256'] ?? '') === '') {
            return null;
        }
        if ($expectedModule !== null && !hash_equals($expectedModule, $payload['module'])) {
            return null; // a signed manifest must still answer the requested module
        }
        // Optional freshness bound so an old manifest can't be replayed forever.
        if (isset($payload['expires']) && is_numeric($payload['expires']) && ($now ?? time()) > (int) $payload['expires']) {
            return null;
        }
        return $payload;
    }

    /** True when $bytes hash to the manifest's sha256 (timing-safe compare). */
    public static function verifyZip(string $bytes, string $sha256): bool
    {
        $expected = strtolower(trim($sha256));
        return $expected !== '' && hash_equals($expected, hash('sha256', $bytes));
    }

    /**
     * True when a manifest version is newer than the installed one (semver-ish:
     * numeric dotted compare, tolerant of a leading 'v').
     */
    public static function isNewer(string $candidate, string $current): bool
    {
        $norm = static fn (string $v): string => ltrim(trim($v), 'vV');
        return version_compare($norm($candidate), $norm($current), '>');
    }

    /**
     * Refuse a release the running core cannot host. A module's `requires_core`
     * (its composer `fluxfiles/fluxfiles` constraint, carried in the signed manifest)
     * is otherwise enforced only by Composer, which this channel bypasses: installing
     * a module that needs a newer core fatals on load and takes down every route that
     * touches it. A manifest without `requires_core` (older catalogue) is accepted.
     *
     * An unknown core version (git checkout, `dev-*`) is not guessed at: it throws
     * unless $force, in which case a warning string is returned for the caller to print.
     *
     * @param array<string,mixed> $manifest
     * @return string|null warning to show the operator, or null
     * @throws ApiException core_update_required
     */
    public static function assertCoreCompatible(array $manifest, ?string $coreVersion, bool $force = false): ?string
    {
        $need = trim((string) ($manifest['requires_core'] ?? ''));
        if ($need === '') {
            return null;
        }
        $module = (string) ($manifest['module'] ?? 'module');
        $version = (string) ($manifest['version'] ?? '');
        if ($coreVersion === null || CoreVersion::normalize($coreVersion) === null) {
            $msg = "Cannot determine the installed FluxFiles core version, and {$module} {$version} requires core {$need}.";
            if ($force) {
                return $msg . ' Installing anyway (--force).';
            }
            throw new ApiException($msg . ' Re-run with --force if you are sure.', 409, 'core_update_required');
        }
        if (!CoreVersion::satisfies($coreVersion, $need)) {
            throw new ApiException(
                "{$module} {$version} requires FluxFiles core {$need}, but core {$coreVersion} is installed. "
                . 'Update core first (composer update fluxfiles/fluxfiles), then retry.',
                409,
                'core_update_required'
            );
        }
        return null;
    }

    /**
     * Extract a verified module zip into $destDir (replacing its contents). Guards
     * against path traversal (Zip Slip) — every entry must resolve inside $destDir.
     * The stage and backup live beside $destDir, not in the system temp directory:
     * both renames therefore stay on one filesystem and a failed activation restores
     * the previous module. Throws ApiException on any failure.
     */
    public function install(string $zipBytes, string $destDir): void
    {
        if (!class_exists('ZipArchive')) {
            throw new ApiException('ext-zip is required to install updates', 500, 'zip_unavailable');
        }
        $tmpZip = TempDir::file('ffupd_');
        $parent = dirname($destDir);
        $nonce = bin2hex(random_bytes(8));
        $stage = $parent . '/.fluxfiles-update-' . $nonce;
        $backup = $parent . '/.fluxfiles-backup-' . $nonce;
        $activated = false;
        try {
            if ($tmpZip === false || @file_put_contents($tmpZip, $zipBytes) === false) {
                throw new ApiException('Cannot stage update', 500, 'update_failed');
            }
            $zip = new \ZipArchive();
            if ($zip->open($tmpZip) !== true) {
                throw new ApiException('Downloaded update is not a valid zip', 422, 'update_corrupt');
            }
            @mkdir($parent, 0755, true);
            if (!@mkdir($stage, 0755, true) && !is_dir($stage)) {
                throw new ApiException('Cannot create update stage', 500, 'update_failed');
            }
            $stageReal = realpath($stage) ?: $stage;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string) $zip->getNameIndex($i);
                if ($name === '' || str_contains($name, '..') || str_starts_with($name, '/')) {
                    $zip->close();
                    throw new ApiException('Unsafe path in update zip', 422, 'update_unsafe');
                }
            }
            if (!$zip->extractTo($stage)) {
                $zip->close();
                throw new ApiException('Failed to extract update', 500, 'update_failed');
            }
            $zip->close();
            // Belt-and-braces: nothing escaped the stage dir.
            foreach (self::walk($stage) as $path) {
                if (strncmp((string) realpath($path), $stageReal, strlen($stageReal)) !== 0) {
                    throw new ApiException('Unsafe path in update zip', 422, 'update_unsafe');
                }
            }
            // Swap on one filesystem. Keep the prior installation until the new
            // directory has become active, then delete the backup.
            if (is_dir($destDir)) {
                if (!@rename($destDir, $backup)) {
                    throw new ApiException('Failed to prepare existing module for update', 500, 'update_failed');
                }
            }
            if (!@rename($stage, $destDir)) {
                if (is_dir($backup)) {
                    @rename($backup, $destDir);
                }
                throw new ApiException('Failed to activate update', 500, 'update_failed');
            }
            $activated = true;
            if (is_dir($backup)) {
                self::rrmdir($backup);
            }
        } finally {
            if (is_string($tmpZip)) {
                @unlink($tmpZip);
            }
            if (is_dir($stage)) {
                self::rrmdir($stage);
            }
            if (!$activated && is_dir($backup) && !is_dir($destDir)) {
                @rename($backup, $destDir);
            }
        }
    }

    /** @return iterable<string> every file path under $dir */
    private static function walk(string $dir): iterable
    {
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($it as $f) {
            yield $f->getPathname();
        }
    }

    private static function rrmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($dir);
    }

    private static function b64urlDecode(string $s): ?string
    {
        $s = strtr($s, '-_', '+/');
        $pad = strlen($s) % 4;
        if ($pad) {
            $s .= str_repeat('=', 4 - $pad);
        }
        $out = base64_decode($s, true);
        return $out === false ? null : $out;
    }
}
