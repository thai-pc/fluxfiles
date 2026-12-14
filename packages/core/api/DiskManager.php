<?php

declare(strict_types=1);

namespace FluxFiles;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- JSON API exceptions: the message travels in the JSON error envelope and is never rendered as HTML
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- core is a WordPress-independent library (it also runs standalone): streamed file handles, flock and atomic rename on storage-resident state cannot go through WP_Filesystem/wp_delete_file
// phpcs:disable WordPress.WP.AlternativeFunctions.parse_url_parse_url -- core is a WordPress-independent library; wp_parse_url() does not exist outside WordPress

use Aws\CommandInterface;
use Aws\Middleware;
use Aws\S3\S3Client;
use League\Flysystem\AwsS3V3\AwsS3V3Adapter;
use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use League\Flysystem\UnixVisibility\PortableVisibilityConverter;
use League\Flysystem\Visibility;

class DiskManager
{
    private array $disks = [];
    private array $s3Clients = [];
    private array $configs;
    private array $staticDiskNames;
    /** @var array<string,true> names registered by registerByobDisk() this request */
    private array $byobNames = [];

    private ?DirListings $dirListings = null;

    public function __construct(array $configs)
    {
        $this->configs = $configs;
        // Names present at construction time (the operator's config/disks.php set).
        // A BYOB claim is never allowed to shadow one of these later — see
        // registerByobDisk() below.
        $this->staticDiskNames = array_keys($configs);
    }

    /** Listing cache of the local disks; their adapters report removals to it. */
    public function dirListings(): DirListings
    {
        return $this->dirListings ??= new DirListings();
    }

    public function disk(string $name): Filesystem
    {
        if (!isset($this->disks[$name])) {
            if (!isset($this->configs[$name])) {
                throw new ApiException("Disk '{$name}' is not configured", 400);
            }
            $this->disks[$name] = $this->build($name, $this->configs[$name]);
        }

        return $this->disks[$name];
    }

    public function s3Client(string $name): S3Client
    {
        if (!isset($this->s3Clients[$name])) {
            // Force disk init which also creates the S3 client
            $this->disk($name);
        }

        if (!isset($this->s3Clients[$name])) {
            throw new ApiException("Disk '{$name}' is not an S3-compatible disk", 400);
        }

        return $this->s3Clients[$name];
    }

    /**
     * A throwaway SFTP filesystem for the Bucket Doctor: same disk config but a short
     * connect timeout and a single attempt, so an unreachable host fails the check in
     * seconds instead of holding the run for timeout x maxTries. Not cached, and the
     * disk's normal adapter (used for file operations) is left untouched.
     */
    public function sftpDoctorDisk(string $name, int $timeout = 8): Filesystem
    {
        $cfg = $this->config($name);
        if (($cfg['driver'] ?? '') !== 'sftp') {
            throw new ApiException("Disk '{$name}' is not an SFTP disk", 400);
        }
        $cfg['timeout'] = max(1, min($timeout, (int) ($cfg['timeout'] ?? $timeout)));
        return new Filesystem(self::buildSftpAdapter($cfg, 1));
    }

    /**
     * Presigned GET URL for an object on an S3-compatible disk, or null when the
     * disk isn't S3 or presigning fails. Lets a caller redirect (302) to the
     * bucket instead of proxying the bytes through the app server.
     *
     * $disposition (optional) is signed into the URL as ResponseContentDisposition,
     * so a redirected download lands with the right filename/inline behaviour
     * instead of the raw object key.
     */
    public function presignGetUrl(string $name, string $key, int $ttl = 3600, ?string $disposition = null): ?string
    {
        $cfg = $this->config($name);
        if (($cfg['driver'] ?? '') !== 's3') {
            return null;
        }
        try {
            $client = $this->s3Client($name);
            $params = ['Bucket' => $cfg['bucket'] ?? '', 'Key' => $key];
            if ($disposition !== null && $disposition !== '') {
                $params['ResponseContentDisposition'] = $disposition;
                // Pin the type to the extension too — see FileManager::presignContentType().
                $params['ResponseContentType'] = FileManager::presignContentType($key);
            }
            $cmd = $client->getCommand('GetObject', $params);
            return (string) $client->createPresignedRequest($cmd, '+' . max(1, $ttl) . ' seconds')->getUri();
        } catch (\Throwable $e) {
            \FluxFiles\Log::warn('FluxFiles: presign GET failed — ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Register a BYOB (Bring Your Own Bucket) disk at runtime.
     * Only S3-compatible drivers are allowed — local driver is rejected for security.
     */
    public function registerByobDisk(string $name, array $config): void
    {
        if (in_array($name, $this->staticDiskNames, true)) {
            throw new ApiException("BYOB disk '{$name}' collides with a statically configured disk", 403, 'byob_disk_collision');
        }

        if (($config['driver'] ?? '') === 'local') {
            throw new ApiException("BYOB disk '{$name}' cannot use local driver", 403);
        }

        // `byob:` is the namespace of the DB metadata row keys (storageKey()): a BYOB
        // disk named like one could otherwise address another location's rows.
        if (str_starts_with($name, 'byob:')) {
            throw new ApiException("BYOB disk name '{$name}' is reserved", 403, 'byob_disk_name_reserved');
        }

        $this->configs[$name] = $config;
        $this->byobNames[$name] = true;

        // Clear cached instances so next call rebuilds with new config
        unset($this->disks[$name], $this->s3Clients[$name]);
    }

    public function config(string $name): array
    {
        return $this->configs[$name] ?? [];
    }

    /** True for a disk registered from a token's `byob_disks` claim (not the operator's config). */
    public function isByob(string $name): bool
    {
        return isset($this->byobNames[$name]);
    }

    /**
     * Where a disk's bytes live, as a stable hash: only location fields (no credential,
     * nothing that changes per request such as a pinned IP). Two disks with the same
     * identity hold the same objects.
     */
    public function storageIdentity(string $name): string
    {
        $cfg = $this->configs[$name] ?? [];
        $where = [];
        foreach (['driver', 'bucket', 'endpoint', 'region', 'prefix', 'root', 'host', 'port', 'path_style', 'username'] as $k) {
            if (isset($cfg[$k]) && is_scalar($cfg[$k])) {
                $where[$k] = (string) $cfg[$k];
            }
        }
        return hash('sha256', (string) json_encode($where, JSON_UNESCAPED_SLASHES));
    }

    /**
     * The value the DB metadata backend stores in its `disk` columns. An operator disk
     * keeps its name (existing rows stay valid). A BYOB disk is keyed by its storage
     * identity, so two tokens that give the same name to different buckets never share
     * rows (metadata, search index, trash, holds, audit), and the same bucket under
     * any name does. Always 45 characters, within every `disk` column (64). Idempotent:
     * a key is not a registered BYOB name, so it maps to itself.
     */
    public function storageKey(string $name): string
    {
        if (!isset($this->byobNames[$name])) {
            return $name;
        }
        return 'byob:' . substr($this->storageIdentity($name), 0, 40);
    }

    private function build(string $name, array $cfg): Filesystem
    {
        $driver = $cfg['driver'] ?? 'local';

        if ($driver === 'local') {
            $root = $cfg['root'] ?? __DIR__ . '/../storage/uploads';
            if (!is_dir($root)) {
                mkdir($root, 0755, true);
            }
            // Flysystem creates directories 0700 by default, so a web server running as
            // a different user than PHP couldn't read files in any new folder of a
            // public disk. Public disks get 0755 directories; a private disk (served
            // only through /api/fm/stream) keeps 0700.
            $visibility = PortableVisibilityConverter::fromArray(
                [],
                empty($cfg['private']) ? Visibility::PUBLIC : Visibility::PRIVATE
            );
            $adapter = new GuardedLocalAdapter(new LocalFilesystemAdapter($root, $visibility), $root, $this->dirListings());
        } elseif ($driver === 's3') {
            $s3Params = [
                'credentials' => [
                    'key'    => $cfg['key'] ?? '',
                    'secret' => $cfg['secret'] ?? '',
                ],
                'region'  => $cfg['region'] ?? 'us-east-1',
                'version' => 'latest',
            ];

            if (!empty($cfg['endpoint'])) {
                $s3Params['endpoint'] = $cfg['endpoint'];
                $s3Params['use_path_style_endpoint'] = true;

                // Pin the connection to the IP CredentialEncryptor::validate() already
                // resolved+validated this request (see Claims::fromJwtPayload), instead
                // of letting curl re-resolve the host at actual-connect time — which
                // could be much later in the request and is exactly the DNS-rebinding
                // TOCTOU window UrlImporter::assertConnectedIpSafe() defends against
                // for plain fetches. CURLOPT_RESOLVE keeps the original host for TLS
                // SNI/cert verification while forcing the connection to that one IP.
                // No pin (e.g. this disk wasn't built from a JWT-decoded BYOB config,
                // or the host didn't resolve at validation time) → unchanged behavior.
                if (!empty($cfg['_pinned_ip'])) {
                    $epHost = strtolower(trim((string) (parse_url((string) $cfg['endpoint'], PHP_URL_HOST) ?? ''), '[]'));
                    $epPort = parse_url((string) $cfg['endpoint'], PHP_URL_PORT)
                        ?? (strtolower((string) parse_url((string) $cfg['endpoint'], PHP_URL_SCHEME)) === 'http' ? 80 : 443);
                    if ($epHost !== '') {
                        $s3Params['http']['curl'][CURLOPT_RESOLVE] = ["{$epHost}:{$epPort}:{$cfg['_pinned_ip']}"];
                    }
                }
            }

            $client = new S3Client($s3Params);

            // Only native AWS S3 marked public should send an object ACL (public-read).
            // Everyone else — private AWS disks, and all R2/MinIO endpoint disks — must
            // NOT send an ACL: modern S3 buckets default to "Bucket owner enforced"
            // (ACLs disabled) and reject any ACL header, and R2 has no ACL support.
            // Strip the ACL param from every command so writes/copies/multipart succeed.
            $wantsAcl = empty($cfg['endpoint']) && ($cfg['visibility'] ?? 'private') === 'public';
            if (!$wantsAcl) {
                $client->getHandlerList()->appendInit(
                    Middleware::mapCommand(static function (CommandInterface $command) {
                        unset($command['ACL']);
                        return $command;
                    }),
                    'fluxfiles.strip_acl'
                );
            }

            $this->s3Clients[$name] = $client;

            $adapter = new AwsS3V3Adapter($client, $cfg['bucket'] ?? '');

            // R2/MinIO: disable retain_visibility to avoid GetObjectAcl reads. Public
            // access is handled at the URL layer (public_url / public bucket).
            if (!empty($cfg['endpoint'])) {
                return new Filesystem($adapter, ['retain_visibility' => false]);
            }

            // Native AWS S3 public disk → default writes to public-read ACL so the
            // direct object URL is readable (requires a bucket that allows ACLs).
            if ($wantsAcl) {
                return new Filesystem($adapter, ['visibility' => 'public']);
            }
        } elseif ($driver === 'sftp') {
            $adapter = self::buildSftpAdapter($cfg);
        } else {
            throw new ApiException("Unknown disk driver: {$driver}", 400);
        }

        return new Filesystem($adapter);
    }

    /**
     * Build a Flysystem SFTP adapter (connect/disconnect per request — no pool,
     * no DB). Auth is password OR private key (key wins when both are set). The
     * host is SSRF-checked so an SFTP disk can't be pointed at a loopback /
     * link-local / cloud-metadata address the way a BYOB S3 endpoint is guarded.
     *
     * @param array<string,mixed> $cfg host, port, username, password, private_key,
     *        private_key_passphrase, root
     */
    private static function buildSftpAdapter(array $cfg, int $maxTries = 2)
    {
        $root = (string) ($cfg['root'] ?? '/');
        return new \League\Flysystem\PhpseclibV3\SftpAdapter(self::buildSftpProvider($cfg, $maxTries), $root);
    }

    /**
     * Build the SFTP connection provider from a disk config (SSRF-checking the
     * host). Shared by the Flysystem adapter and the raw-connection path used for
     * chmod (which Flysystem only exposes as coarse public/private visibility).
     */
    private static function buildSftpProvider(array $cfg, int $maxTries = 2): \League\Flysystem\PhpseclibV3\SftpConnectionProvider
    {
        $host = (string) ($cfg['host'] ?? '');
        if ($host === '') {
            throw new ApiException('SFTP disk: missing host', 400, 'sftp_config');
        }
        // Reuse the SSRF denylist (same guard the BYOB S3 endpoint check uses):
        // reject loopback / RFC1918 / link-local / CGNAT / cloud-metadata targets.
        // Connect to the validated IP itself rather than the hostname — SFTP has no
        // TLS/SNI to preserve, so pinning to the already-checked IP (instead of
        // letting phpseclib re-resolve the host moments later) closes the same
        // DNS-rebinding TOCTOU window the BYOB S3 endpoint pin closes.
        if (\class_exists('\\FluxFiles\\SsrfGuard')) {
            $safeIps = SsrfGuard::assertHostSafe($host, (int) ($cfg['port'] ?? 22));
            if ($safeIps !== [] && !filter_var($host, FILTER_VALIDATE_IP)) {
                $host = $safeIps[0];
            }
        }
        // Host-key pinning: when a fingerprint is configured, the provider rejects
        // a server whose host key doesn't match (anti-MITM). Comma-separated →
        // an array so several keys are accepted (rotation). Empty → null (the
        // provider then trusts any host key — backward-compatible default).
        $fpRaw = trim((string) ($cfg['host_fingerprint'] ?? ''));
        $hostFingerprint = null;
        if ($fpRaw !== '') {
            $list = array_values(array_filter(array_map('trim', explode(',', $fpRaw)), 'strlen'));
            $hostFingerprint = count($list) === 1 ? $list[0] : $list;
        }

        // Fail-closed host verification: an operator who wants to guarantee no
        // connection ever trusts an unpinned key opts in here — without it, a
        // missing host_fingerprint silently falls back to trust-any-key above
        // (kept as the default for backward compatibility with existing disks).
        if (!empty($cfg['require_host_key']) && $hostFingerprint === null) {
            throw new ApiException(
                "SFTP disk requires host_fingerprint to be set (require_host_key is on)",
                400,
                'sftp_host_key_required'
            );
        }

        return \League\Flysystem\PhpseclibV3\SftpConnectionProvider::fromArray([
            'host'                => $host,
            'username'            => (string) ($cfg['username'] ?? ''),
            'password'            => ($cfg['password'] ?? '') !== '' ? (string) $cfg['password'] : null,
            'privateKey'          => ($cfg['private_key'] ?? '') !== '' ? (string) $cfg['private_key'] : null,
            'passphrase'          => ($cfg['private_key_passphrase'] ?? '') !== '' ? (string) $cfg['private_key_passphrase'] : null,
            'port'                => (int) ($cfg['port'] ?? 22),
            'useAgent'            => false, // never reach for a local ssh-agent on the server
            'hostFingerprint'     => $hostFingerprint,
            'timeout'             => (int) ($cfg['timeout'] ?? 20),
            'maxTries'            => $maxTries,
            'preferredAlgorithms' => !empty($cfg['strict_algorithms']) ? self::modernSshAlgorithms() : [],
        ]);
    }

    /**
     * THE single source for the modern-only KEX/hostkey/cipher/MAC allowlist.
     * Every algorithm name is already OpenSSH's own IANA-registry naming (the same
     * strings phpseclib's preferredAlgorithms takes). Excludes everything phpseclib still offers for
     * legacy-server compat: SHA-1 KEX (incl. group1/group14-sha1), RC4 (arcfour),
     * 3DES, Blowfish/Twofish, CBC-mode ciphers, ssh-dss, SHA-1-only ssh-rsa, and
     * MD5/SHA-1 MACs.
     *
     * @return array{kex:string[],hostkey:string[],ciphers:string[],macs:string[]}
     */
    private static function modernSshAlgorithmLists(): array
    {
        return [
            'kex' => [
                'curve25519-sha256', 'curve25519-sha256@libssh.org',
                'ecdh-sha2-nistp256', 'ecdh-sha2-nistp384', 'ecdh-sha2-nistp521',
                'diffie-hellman-group-exchange-sha256',
                'diffie-hellman-group16-sha512', 'diffie-hellman-group18-sha512',
                'diffie-hellman-group14-sha256',
            ],
            'hostkey' => [
                'ssh-ed25519', 'ecdsa-sha2-nistp256', 'ecdsa-sha2-nistp384',
                'ecdsa-sha2-nistp521', 'rsa-sha2-512', 'rsa-sha2-256',
            ],
            'ciphers' => [
                'aes256-gcm@openssh.com', 'chacha20-poly1305@openssh.com',
                'aes128-gcm@openssh.com', 'aes256-ctr', 'aes192-ctr', 'aes128-ctr',
            ],
            'macs' => [
                'hmac-sha2-256-etm@openssh.com', 'hmac-sha2-512-etm@openssh.com',
                'hmac-sha2-256', 'hmac-sha2-512',
            ],
        ];
    }

    /**
     * KEX/cipher/MAC/host-key allowlist for `strict_algorithms`, shaped for
     * phpseclib's `preferredAlgorithms`. Opt-in (default off) since some
     * old/embedded SFTP servers only speak the legacy set — turning this on for
     * such a host will fail the handshake outright rather than silently
     * downgrading. UNCHANGED signature/return shape — now a thin reshape of
     * modernSshAlgorithmLists().
     *
     * @return array{kex:string[],hostkey:string[],client_to_server:array,server_to_client:array}
     */
    private static function modernSshAlgorithms(): array
    {
        $l = self::modernSshAlgorithmLists();
        return [
            'kex' => $l['kex'],
            'hostkey' => $l['hostkey'],
            'client_to_server' => ['crypt' => $l['ciphers'], 'mac' => $l['macs']],
            'server_to_client' => ['crypt' => $l['ciphers'], 'mac' => $l['macs']],
        ];
    }

    /**
     * The raw phpseclib SFTP connection for a disk + the disk root, so a caller
     * can read/set Unix file modes (chmod) — beyond Flysystem's public/private
     * visibility. Throws for a non-SFTP disk.
     *
     * @return array{0:\phpseclib3\Net\SFTP,1:string} [connection, root]
     */
    public function sftpConnection(string $name): array
    {
        if (!isset($this->configs[$name])) {
            throw new ApiException("Disk '{$name}' is not configured", 400);
        }
        $cfg = $this->configs[$name];
        if (($cfg['driver'] ?? '') !== 'sftp') {
            throw new ApiException("Disk '{$name}' is not an SFTP disk", 400, 'not_sftp');
        }
        $conn = self::buildSftpProvider($cfg)->provideConnection();
        return [$conn, rtrim((string) ($cfg['root'] ?? '/'), '/')];
    }
}
