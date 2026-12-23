<?php

/**
 * Test script for BYOB (Bring Your Own Bucket) feature.
 *
 * Usage:
 *   php tests/test-byob.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

// Load .env from packages/core/ if present, otherwise fall back to repo root.
foreach ([__DIR__ . '/../..', __DIR__ . '/../../../..'] as $envDir) {
    if (is_file($envDir . '/.env')) {
        Dotenv\Dotenv::createImmutable($envDir)->safeLoad();
        break;
    }
}

require_once __DIR__ . '/../../embed.php';

$green  = "\033[32m";
$red    = "\033[31m";
$yellow = "\033[33m";
$cyan   = "\033[36m";
$reset  = "\033[0m";

$passed = 0;
$failed = 0;

function test(string $name, callable $fn): void
{
    global $passed, $failed, $green, $red, $reset;
    try {
        $fn();
        echo "  {$green}PASS{$reset} {$name}\n";
        $passed++;
    } catch (\Throwable $e) {
        echo "  {$red}FAIL{$reset} {$name}: {$e->getMessage()}\n";
        $failed++;
    }
}

function assertEqual($expected, $actual, string $msg = ''): void
{
    if ($expected !== $actual) {
        throw new \RuntimeException(
            $msg ?: "Expected " . json_encode($expected) . " but got " . json_encode($actual)
        );
    }
}

function assertContains($needle, array $haystack, string $msg = ''): void
{
    if (!in_array($needle, $haystack, true)) {
        throw new \RuntimeException(
            $msg ?: json_encode($needle) . " not found in " . json_encode($haystack)
        );
    }
}

// Shared cross-language fixture (docs/testdata/byob-vectors.json,
// docs/design/PYTHON-TOKEN-SDK-DESIGN.md §6.1) — HKDF/AES-GCM known-answer vectors,
// generated once from this very PHP implementation and pinned forever after.
$byobVectorsPath = __DIR__ . '/../../../../docs/testdata/byob-vectors.json';
$byobVectors = json_decode(file_get_contents($byobVectorsPath), true);

function byobVector(string $name): array
{
    global $byobVectors;
    foreach ($byobVectors['decrypt_vectors'] as $v) {
        if ($v['name'] === $name) {
            return $v;
        }
    }
    throw new \RuntimeException("no byob-vectors.json decrypt_vectors entry named {$name}");
}

/**
 * `CredentialEncryptor::deriveKey()` is private — call it via reflection, the
 * same pattern already used for other private-method tests in this suite
 * (e.g. test-owner-only.php's `assertOwner`, test-visibility.php's `fileUrl`).
 */
function deriveByobKey(string $secret): string
{
    $ref = new ReflectionMethod(FluxFiles\CredentialEncryptor::class, 'deriveKey');
    return $ref->invoke(null, $secret);
}

$secret = $_ENV['FLUXFILES_SECRET'] ?? '';
if ($secret === '') {
    echo "{$red}ERROR: FLUXFILES_SECRET not set in .env{$reset}\n";
    exit(1);
}

echo "\n{$cyan}╔══════════════════════════════════════════════════╗{$reset}\n";
echo "{$cyan}║      FluxFiles BYOB Test Suite                   ║{$reset}\n";
echo "{$cyan}╚══════════════════════════════════════════════════╝{$reset}\n\n";

// ═══════════════════════════════════════════════════════════════
echo "{$yellow}► CredentialEncryptor{$reset}\n";
// ═══════════════════════════════════════════════════════════════

test('encrypt returns base64 string', function () use ($secret) {
    $config = ['driver' => 's3', 'bucket' => 'test', 'key' => 'k', 'secret' => 's'];
    $blob = FluxFiles\CredentialEncryptor::encrypt($config, $secret);
    assertEqual(false, empty($blob));
    // Must be valid base64
    assertEqual(true, base64_decode($blob, true) !== false);
});

test('decrypt returns original config', function () use ($secret) {
    $config = [
        'driver'   => 's3',
        'region'   => 'eu-west-1',
        'bucket'   => 'my-bucket-123',
        'key'      => 'AKIAIOSFODNN7EXAMPLE',
        'secret'   => 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY',
        'endpoint' => 'https://s3.custom.endpoint.com',
    ];
    $blob = FluxFiles\CredentialEncryptor::encrypt($config, $secret);
    $decrypted = FluxFiles\CredentialEncryptor::decrypt($blob, $secret);
    assertEqual($config, $decrypted);
});

// This config is also the source the shared cross-language fixture's
// `s3_with_endpoint` decrypt vector was generated from (docs/testdata/
// byob-vectors.json, docs/design/PYTHON-TOKEN-SDK-DESIGN.md §6.1) — assert PHP's own
// decrypt against the pinned blob too, alongside the fresh-encrypt round-trip
// above (which the fixture can't exercise, since it tests nonce-uniqueness).
test('decrypt matches the pinned s3_with_endpoint fixture vector', function () {
    $vector = byobVector('s3_with_endpoint');
    $decrypted = FluxFiles\CredentialEncryptor::decrypt($vector['blob_base64'], $vector['secret']);
    assertEqual($vector['expected_config'], $decrypted);
});

// ═══════════════════════════════════════════════════════════════
echo "\n{$yellow}► HKDF known-answer (docs/testdata/byob-vectors.json){$reset}\n";
// ═══════════════════════════════════════════════════════════════

test('deriveKey matches the pinned HKDF known-answer vector', function () use ($byobVectors) {
    foreach ($byobVectors['hkdf_key_vectors'] as $vector) {
        $key = deriveByobKey($vector['secret']);
        assertEqual($vector['expected_key_hex'], bin2hex($key), "HKDF vector '{$vector['name']}'");
    }
});

test('each encryption produces unique ciphertext', function () use ($secret) {
    $config = ['driver' => 's3', 'bucket' => 'test', 'key' => 'k', 'secret' => 's'];
    $blob1 = FluxFiles\CredentialEncryptor::encrypt($config, $secret);
    $blob2 = FluxFiles\CredentialEncryptor::encrypt($config, $secret);
    if ($blob1 === $blob2) {
        throw new \RuntimeException('Two encryptions should not produce identical blobs (nonce must differ)');
    }
    // But both should decrypt to the same value
    assertEqual(
        FluxFiles\CredentialEncryptor::decrypt($blob1, $secret),
        FluxFiles\CredentialEncryptor::decrypt($blob2, $secret)
    );
});

test('tampered blob throws 401', function () use ($secret) {
    $config = ['driver' => 's3', 'bucket' => 'test', 'key' => 'k', 'secret' => 's'];
    $blob = FluxFiles\CredentialEncryptor::encrypt($config, $secret);
    $raw = base64_decode($blob);
    // Flip a byte in the middle
    $raw[strlen($raw) / 2] = chr(ord($raw[strlen($raw) / 2]) ^ 0xFF);
    $tampered = base64_encode($raw);
    try {
        FluxFiles\CredentialEncryptor::decrypt($tampered, $secret);
        throw new \RuntimeException('Should have thrown');
    } catch (FluxFiles\ApiException $e) {
        assertEqual(401, $e->getCode());
    }
});

test('wrong secret throws 401', function () use ($secret) {
    $config = ['driver' => 's3', 'bucket' => 'test', 'key' => 'k', 'secret' => 's'];
    $blob = FluxFiles\CredentialEncryptor::encrypt($config, $secret);
    try {
        FluxFiles\CredentialEncryptor::decrypt($blob, 'totally-wrong-secret-key-123456');
        throw new \RuntimeException('Should have thrown');
    } catch (FluxFiles\ApiException $e) {
        assertEqual(401, $e->getCode());
    }
});

test('invalid base64 throws 401', function () use ($secret) {
    try {
        FluxFiles\CredentialEncryptor::decrypt('not-valid-base64!!!', $secret);
        throw new \RuntimeException('Should have thrown');
    } catch (FluxFiles\ApiException $e) {
        assertEqual(401, $e->getCode());
    }
});

test('too short blob throws 401', function () use ($secret) {
    try {
        FluxFiles\CredentialEncryptor::decrypt(base64_encode('short'), $secret);
        throw new \RuntimeException('Should have thrown');
    } catch (FluxFiles\ApiException $e) {
        assertEqual(401, $e->getCode());
    }
});

// ═══════════════════════════════════════════════════════════════
echo "\n{$yellow}► CredentialEncryptor::validate{$reset}\n";
// ═══════════════════════════════════════════════════════════════

test('local driver rejected with 403', function () {
    try {
        FluxFiles\CredentialEncryptor::validate('bad', ['driver' => 'local', 'root' => '/etc']);
        throw new \RuntimeException('Should have thrown');
    } catch (FluxFiles\ApiException $e) {
        assertEqual(403, $e->getCode());
    }
});

test('unknown driver rejected with 400', function () {
    try {
        FluxFiles\CredentialEncryptor::validate('d', ['driver' => 'ftp', 'bucket' => 'x', 'key' => 'k', 'secret' => 's']);
        throw new \RuntimeException('Should have thrown');
    } catch (FluxFiles\ApiException $e) {
        assertEqual(400, $e->getCode());
    }
});

test('missing bucket rejected', function () {
    try {
        FluxFiles\CredentialEncryptor::validate('d', ['driver' => 's3', 'key' => 'k', 'secret' => 's']);
        throw new \RuntimeException('Should have thrown');
    } catch (FluxFiles\ApiException $e) {
        assertEqual(400, $e->getCode());
    }
});

test('missing key rejected', function () {
    try {
        FluxFiles\CredentialEncryptor::validate('d', ['driver' => 's3', 'bucket' => 'b', 'secret' => 's']);
        throw new \RuntimeException('Should have thrown');
    } catch (FluxFiles\ApiException $e) {
        assertEqual(400, $e->getCode());
    }
});

test('missing secret rejected', function () {
    try {
        FluxFiles\CredentialEncryptor::validate('d', ['driver' => 's3', 'bucket' => 'b', 'key' => 'k']);
        throw new \RuntimeException('Should have thrown');
    } catch (FluxFiles\ApiException $e) {
        assertEqual(400, $e->getCode());
    }
});

test('valid S3 config passes validation', function () {
    FluxFiles\CredentialEncryptor::validate('my-s3', [
        'driver' => 's3', 'bucket' => 'b', 'key' => 'k', 'secret' => 's', 'region' => 'us-east-1',
    ]);
    // No exception = pass
});

// ── SSRF guard on custom endpoints ──
$byobBase = ['driver' => 's3', 'bucket' => 'b', 'key' => 'k', 'secret' => 's'];

test('endpoint to a public host passes and returns a pinned IP', function () use ($byobBase) {
    $pinnedIp = FluxFiles\CredentialEncryptor::validate('r2', $byobBase + ['endpoint' => 'https://acc.r2.cloudflarestorage.com']);
    assertEqual(true, is_string($pinnedIp) && $pinnedIp !== '', 'expected a non-empty pinned IP for a resolvable public endpoint');
});

$blockedEndpoints = [
    'localhost'        => 'http://localhost:9000',
    'loopback IP'      => 'http://127.0.0.1:9000',
    'cloud metadata'   => 'http://169.254.169.254/latest/meta-data/',
    'private 10.x'     => 'http://10.1.2.3:9000',
    'private 192.168'  => 'https://192.168.1.5',
    'non-http scheme'  => 'ftp://example.com',
];
foreach ($blockedEndpoints as $label => $ep) {
    test("SSRF: {$label} endpoint rejected", function () use ($byobBase, $ep) {
        try {
            FluxFiles\CredentialEncryptor::validate('evil', $byobBase + ['endpoint' => $ep]);
            throw new \RuntimeException('should have thrown');
        } catch (FluxFiles\ApiException $e) {
            assertEqual(true, in_array($e->getHttpCode(), [400, 403], true), 'expected 400/403');
        }
    });
}

// ── Fail-closed: an endpoint host that doesn't resolve at all must be REJECTED,
// not silently let through unpinned (the SSRF TOCTOU this method exists to close —
// see CredentialEncryptor::assertSafeEndpoint()). `.invalid` is reserved by RFC 2606
// to never resolve, so this is deterministic without touching real network state.
test('SSRF: unresolvable endpoint host is rejected fail-closed', function () use ($byobBase) {
    try {
        FluxFiles\CredentialEncryptor::validate('evil-dns', $byobBase + ['endpoint' => 'https://this-host-does-not-exist.invalid']);
        throw new \RuntimeException('should have thrown');
    } catch (FluxFiles\ApiException $e) {
        assertEqual('endpoint_unresolved', $e->getErrorCode(), 'expected endpoint_unresolved error code');
        assertEqual(403, $e->getHttpCode(), 'expected 403');
    }
});

// ═══════════════════════════════════════════════════════════════
echo "\n{$yellow}► Claims with BYOB{$reset}\n";
// ═══════════════════════════════════════════════════════════════

test('Claims without byob_disks is backward compatible', function () use ($secret) {
    $payload = (object) [
        'sub' => 'user-1',
        'perms' => ['read'],
        'disks' => ['local'],
        'prefix' => '',
        'max_upload' => 10,
    ];
    $claims = FluxFiles\Claims::fromJwtPayload($payload, $secret);
    assertEqual('user-1', $claims->userId);
    assertEqual(0, count($claims->byobDisks));
    assertEqual(false, $claims->isByobDisk('local'));
});

test('Claims decrypts BYOB disks from JWT payload', function () use ($secret) {
    $s3Config = ['driver' => 's3', 'bucket' => 'user-bucket', 'key' => 'AK', 'secret' => 'SK', 'region' => 'us-west-2'];
    $encrypted = FluxFiles\CredentialEncryptor::encrypt($s3Config, $secret);

    $payload = (object) [
        'sub' => 'user-byob',
        'perms' => ['read', 'write'],
        'disks' => ['local', 'my-s3'],
        'prefix' => '',
        'max_upload' => 10,
        'byob_disks' => (object) ['my-s3' => $encrypted],
    ];
    $claims = FluxFiles\Claims::fromJwtPayload($payload, $secret);

    assertEqual(true, $claims->isByobDisk('my-s3'));
    assertEqual(false, $claims->isByobDisk('local'));
    assertEqual('user-bucket', $claims->getByobConfig('my-s3')['bucket']);
    assertEqual('AK', $claims->getByobConfig('my-s3')['key']);
    assertEqual(null, $claims->getByobConfig('local'));
});

// ═══════════════════════════════════════════════════════════════
echo "\n{$yellow}► DiskManager BYOB registration{$reset}\n";
// ═══════════════════════════════════════════════════════════════

test('registerByobDisk adds S3 config', function () {
    $dm = new FluxFiles\DiskManager([]);
    $dm->registerByobDisk('my-s3', [
        'driver' => 's3', 'bucket' => 'b', 'key' => 'k', 'secret' => 's', 'region' => 'us-east-1',
    ]);
    assertEqual('s3', $dm->config('my-s3')['driver']);
    assertEqual('b', $dm->config('my-s3')['bucket']);
});

test('registerByobDisk rejects local driver', function () {
    $dm = new FluxFiles\DiskManager([]);
    try {
        $dm->registerByobDisk('evil', ['driver' => 'local', 'root' => '/etc']);
        throw new \RuntimeException('Should have thrown');
    } catch (FluxFiles\ApiException $e) {
        assertEqual(403, $e->getCode());
    }
});

test('registerByobDisk cannot override a statically configured disk (disk-hijack guard)', function () {
    // A BYOB claim (a JWT object key, plaintext-controlled by whoever mints the
    // token) must never be able to shadow a disk name the operator's own
    // config/disks.php already defined — that would silently redirect any code
    // calling $diskManager->disk('my-s3') to attacker/tenant-supplied credentials
    // for the rest of the request.
    $dm = new FluxFiles\DiskManager([
        'my-s3' => ['driver' => 's3', 'bucket' => 'old', 'key' => 'old', 'secret' => 'old'],
    ]);
    try {
        $dm->registerByobDisk('my-s3', [
            'driver' => 's3', 'bucket' => 'new', 'key' => 'new', 'secret' => 'new',
        ]);
        throw new \RuntimeException('Should have thrown');
    } catch (FluxFiles\ApiException $e) {
        assertEqual(403, $e->getCode());
        assertEqual('byob_disk_collision', $e->getErrorCode());
    }
    // Static config must be untouched even on the throw path.
    assertEqual('old', $dm->config('my-s3')['bucket']);
});

test('registerByobDisk overrides a previously-BYOB-registered disk (not a static one)', function () {
    $dm = new FluxFiles\DiskManager([]);
    $dm->registerByobDisk('tenant-disk', [
        'driver' => 's3', 'bucket' => 'old', 'key' => 'old', 'secret' => 'old',
    ]);
    $dm->registerByobDisk('tenant-disk', [
        'driver' => 's3', 'bucket' => 'new', 'key' => 'new', 'secret' => 'new',
    ]);
    assertEqual('new', $dm->config('tenant-disk')['bucket']);
});

// ═══════════════════════════════════════════════════════════════
echo "\n{$yellow}► Token generation functions{$reset}\n";
// ═══════════════════════════════════════════════════════════════

test('fluxfiles_byob_token creates valid JWT with encrypted credentials', function () use ($secret) {
    $token = fluxfiles_byob_token(
        userId: 'byob-user',
        byobDisks: [
            'my-s3' => ['driver' => 's3', 'bucket' => 'ub', 'key' => 'uk', 'secret' => 'us', 'region' => 'eu-west-1'],
        ],
        perms: ['read', 'write', 'delete']
    );

    $payload = \FluxFiles\JwtCompat::decode($token, $secret);
    assertContains('my-s3', (array) $payload->disks);
    assertEqual(true, isset($payload->byob_disks->{'my-s3'}));

    // Full roundtrip
    $claims = FluxFiles\Claims::fromJwtPayload($payload, $secret);
    assertEqual('byob-user', $claims->userId);
    assertEqual(true, $claims->isByobDisk('my-s3'));
    assertEqual('ub', $claims->getByobConfig('my-s3')['bucket']);
});

test('fluxfiles_mixed_token includes both server and BYOB disks', function () use ($secret) {
    $token = fluxfiles_mixed_token(
        userId: 'mixed-user',
        serverDisks: ['local'],
        byobDisks: [
            'user-r2' => ['driver' => 's3', 'endpoint' => 'https://x.r2.cloudflarestorage.com', 'bucket' => 'rb', 'key' => 'rk', 'secret' => 'rs', 'region' => 'auto'],
        ]
    );

    $payload = \FluxFiles\JwtCompat::decode($token, $secret);
    $disks = (array) $payload->disks;
    assertContains('local', $disks);
    assertContains('user-r2', $disks);

    $claims = FluxFiles\Claims::fromJwtPayload($payload, $secret);
    assertEqual(false, $claims->isByobDisk('local'));
    assertEqual(true, $claims->isByobDisk('user-r2'));
    assertEqual('rb', $claims->getByobConfig('user-r2')['bucket']);
});

test('fluxfiles_byob_token has shorter TTL (1800s default)', function () use ($secret) {
    $token = fluxfiles_byob_token(
        userId: 'ttl-user',
        byobDisks: [
            's' => ['driver' => 's3', 'bucket' => 'b', 'key' => 'k', 'secret' => 's'],
        ]
    );

    $payload = \FluxFiles\JwtCompat::decode($token, $secret);
    $ttl = $payload->exp - $payload->iat;
    assertEqual(1800, $ttl, "Expected TTL 1800 but got {$ttl}");
});

test('fluxfiles_byob_token rejects local driver in byobDisks', function () {
    try {
        fluxfiles_byob_token(
            userId: 'evil',
            byobDisks: ['hack' => ['driver' => 'local', 'root' => '/etc']],
        );
        throw new \RuntimeException('Should have thrown');
    } catch (FluxFiles\ApiException $e) {
        assertEqual(403, $e->getCode());
    }
});

// ═══════════════════════════════════════════════════════════════
echo "\n{$yellow}► BYOB + role/edition presets (docs/testdata/token-vectors.json){$reset}\n";
// ═══════════════════════════════════════════════════════════════
// Shared cross-language fixture (docs/design/PYTHON-TOKEN-SDK-DESIGN.md §5.1/§6.1) — a BYOB
// token minted with `role`/`edition` must carry BOTH the preset's claim bundle AND the
// encrypted `byob_disks` claim, per the 8-step merge order fluxfiles_byob_token() now
// follows (same as Laravel/WordPress already did). Loaded here and by Node's
// token.test.ts (and, eventually, the Python SDK's own suite).

$tokenVectorsPath = __DIR__ . '/../../../../docs/testdata/token-vectors.json';
$tokenVectors = json_decode(file_get_contents($tokenVectorsPath), true);
if (!is_array($tokenVectors)) {
    echo "{$red}ERROR: could not load {$tokenVectorsPath}{$reset}\n";
    exit(1);
}

foreach ($tokenVectors['byob_role_presets'] ?? [] as $vector) {
    test($vector['name'], function () use ($vector, $secret) {
        $input = $vector['input'];
        $token = fluxfiles_byob_token(
            userId: $input['user_id'],
            byobDisks: $input['byob_disks'],
            role: $input['role'] ?? null,
            edition: $input['edition'] ?? null,
        );
        $payload = \FluxFiles\JwtCompat::decode($token, $secret);

        foreach ($vector['expect'] ?? [] as $key => $expected) {
            $actual = $payload->{$key} ?? null;
            if (is_array($expected)) {
                $actual = (array) $actual;
            }
            assertEqual($expected, $actual, "{$vector['name']}: {$key} expected " . json_encode($expected) . " got " . json_encode($actual));
        }
        foreach ($vector['expect_true'] ?? [] as $claim) {
            assertEqual(true, $payload->{$claim} ?? null, "{$vector['name']}: expected {$claim} to be true");
        }
        if (!empty($vector['expect_byob_disks_present'])) {
            $byobDisks = isset($payload->byob_disks) ? (array) $payload->byob_disks : [];
            assertEqual(true, count($byobDisks) > 0, "{$vector['name']}: expected byob_disks to be present and non-empty");
            // Round-trip: each disk's blob must decrypt back to its original config —
            // proves the ciphertext isn't just present but actually correct.
            foreach ($byobDisks as $name => $blob) {
                $decrypted = FluxFiles\CredentialEncryptor::decrypt($blob, $secret);
                assertEqual($input['byob_disks'][$name], $decrypted, "{$vector['name']}: {$name} round-trips to the original config");
            }
        }
    });
}

// ═══════════════════════════════════════════════════════════════
echo "\n{$yellow}► Full JWT roundtrip (token → decode → Claims → DiskManager){$reset}\n";
// ═══════════════════════════════════════════════════════════════

test('end-to-end BYOB flow', function () use ($secret) {
    // 1. Host app creates BYOB token
    $token = fluxfiles_mixed_token(
        userId: 'e2e-user',
        serverDisks: ['local'],
        byobDisks: [
            'my-s3' => [
                'driver' => 's3',
                'region' => 'ap-southeast-1',
                'bucket' => 'customer-prod',
                'key'    => 'AKIA_REAL_KEY',
                'secret' => 'real_secret_value',
            ],
        ],
        perms: ['read', 'write', 'delete']
    );

    // 2. Server decodes JWT (simulating JwtMiddleware)
    $payload = \FluxFiles\JwtCompat::decode($token, $secret);
    $claims = FluxFiles\Claims::fromJwtPayload($payload, $secret);

    // 3. Server creates DiskManager and registers BYOB disks
    $diskConfigs = ['local' => ['driver' => 'local', 'root' => '/tmp/test']];
    $dm = new FluxFiles\DiskManager($diskConfigs);
    foreach ($claims->byobDisks as $name => $cfg) {
        $dm->registerByobDisk($name, $cfg);
    }

    // 4. Verify
    assertEqual('e2e-user', $claims->userId);
    assertEqual(true, $claims->hasDisk('local'));
    assertEqual(true, $claims->hasDisk('my-s3'));
    assertEqual(false, $claims->isByobDisk('local'));
    assertEqual(true, $claims->isByobDisk('my-s3'));
    assertEqual('customer-prod', $dm->config('my-s3')['bucket']);
    assertEqual('AKIA_REAL_KEY', $dm->config('my-s3')['key']);
    assertEqual('local', $dm->config('local')['driver']);
});

// ═══════════════════════════════════════════════════════════════
// Summary
// ═══════════════════════════════════════════════════════════════
// BYOB SFTP (M3) — a user's own SFTP server, SSRF-guarded
// ═══════════════════════════════════════════════════════════════

test('BYOB SFTP: valid config (public host) passes validation', function () {
    FluxFiles\CredentialEncryptor::validate('my-vps', [
        'driver' => 'sftp', 'host' => 'github.com', 'username' => 'deploy', 'password' => 'pw', 'root' => '/srv',
    ]);
    assertEqual(true, true, 'no exception');
});

test('BYOB SFTP: private-key auth (no password) passes', function () {
    FluxFiles\CredentialEncryptor::validate('vps', [
        'driver' => 'sftp', 'host' => 'github.com', 'username' => 'deploy',
        'private_key' => "-----BEGIN OPENSSH PRIVATE KEY-----\nb3BlbnNzaC1rZXk=\n-----END OPENSSH PRIVATE KEY-----",
    ]);
    assertEqual(true, true, 'key auth ok');
});

test('BYOB SFTP: PuTTY and RFC 4716 key text is accepted', function () {
    foreach (["PuTTY-User-Key-File-3: ssh-ed25519\nEncryption: none\n", "---- BEGIN SSH2 PRIVATE KEY ----\nAAAA\n---- END SSH2 PRIVATE KEY ----"] as $k) {
        FluxFiles\CredentialEncryptor::validate('vps', ['driver' => 'sftp', 'host' => 'github.com', 'username' => 'deploy', 'private_key' => $k]);
    }
    assertEqual(true, true, 'accepted');
});

// Audit 2026-11-20 R1-1: Flysystem loads a private_key that names a readable
// file, so a BYOB user could make the server log in with the server's own key.
test('BYOB SFTP: a private_key that is a file path (or not key text) → 400', function () {
    $keyFile = tempnam(sys_get_temp_dir(), 'fxkey');
    file_put_contents($keyFile, "-----BEGIN OPENSSH PRIVATE KEY-----\nx\n-----END OPENSSH PRIVATE KEY-----\n");
    foreach ([$keyFile, '/etc/hosts', '~/.ssh/id_ed25519', 'KEYPEM', '-----BEGIN one line no newline-----'] as $bad) {
        try {
            FluxFiles\CredentialEncryptor::validate('vps', ['driver' => 'sftp', 'host' => 'github.com', 'username' => 'deploy', 'private_key' => $bad]);
            throw new \RuntimeException('accepted ' . $bad);
        } catch (FluxFiles\ApiException $e) {
            assertEqual(400, $e->getCode(), 'expected 400 for ' . $bad);
        }
    }
    @unlink($keyFile);
});

test('BYOB SFTP: missing host / username / auth → 400', function () {
    foreach ([
        ['driver' => 'sftp', 'username' => 'u', 'password' => 'p'],            // no host
        ['driver' => 'sftp', 'host' => 'github.com', 'password' => 'p'],       // no username
        ['driver' => 'sftp', 'host' => 'github.com', 'username' => 'u'],       // no auth
    ] as $bad) {
        try {
            FluxFiles\CredentialEncryptor::validate('x', $bad);
            throw new \RuntimeException('should have thrown for ' . json_encode($bad));
        } catch (FluxFiles\ApiException $e) {
            assertEqual(400, $e->getCode(), 'missing field → 400');
        }
    }
});

test('BYOB SFTP: private/metadata host blocked by SSRF guard', function () {
    foreach (['169.254.169.254', '127.0.0.1', '10.1.2.3', 'localhost'] as $bad) {
        try {
            FluxFiles\CredentialEncryptor::validate('x', ['driver' => 'sftp', 'host' => $bad, 'username' => 'u', 'password' => 'p']);
            throw new \RuntimeException("should have blocked $bad");
        } catch (FluxFiles\ApiException $e) {
            assertEqual('ssrf_blocked', $e->getErrorCode(), "blocked $bad");
        }
    }
});

test('BYOB SFTP: encrypt → decrypt round-trips the SFTP config', function () use ($secret) {
    $cfg = ['driver' => 'sftp', 'host' => 'sftp.example.org', 'username' => 'deploy', 'password' => 'sekret', 'root' => '/var/www'];
    $blob = FluxFiles\CredentialEncryptor::encrypt($cfg, $secret);
    assertEqual($cfg, FluxFiles\CredentialEncryptor::decrypt($blob, $secret), 'creds survive encryption');
});

// This config is also the source the shared fixture's `sftp_basic` decrypt
// vector was generated from — same treatment as the S3 vector above.
test('BYOB SFTP: decrypt matches the pinned sftp_basic fixture vector', function () {
    $vector = byobVector('sftp_basic');
    $decrypted = FluxFiles\CredentialEncryptor::decrypt($vector['blob_base64'], $vector['secret']);
    assertEqual($vector['expected_config'], $decrypted);
});

test('public_url with a non-http scheme is refused', function () {
    $base = ['driver' => 's3', 'bucket' => 'b', 'key' => 'k', 'secret' => 's', 'region' => 'us-east-1'];
    foreach (['javascript:alert(1)//', " JavaScript:x", "java\tscript:x", 'data:text/html,x', 'vbscript:x', 'http:no-slashes', ['x']] as $bad) {
        try {
            \FluxFiles\CredentialEncryptor::validate('d', $base + ['public_url' => $bad]);
        } catch (\FluxFiles\ApiException $e) {
            continue;
        }
        throw new \RuntimeException('accepted ' . json_encode($bad));
    }
    foreach (['', null, 'https://cdn.example.com', 'HTTP://cdn.example.com/x', '//cdn.example.com', '/files', 'cdn.example.com'] as $ok) {
        \FluxFiles\CredentialEncryptor::validate('d', $base + ['public_url' => $ok]);
    }
});

echo "\n{$cyan}══════════════════════════════════════════════════{$reset}\n";
echo "{$cyan}  Results: {$green}{$passed} passed{$reset}";
if ($failed > 0) {
    echo ", {$red}{$failed} failed{$reset}";
}
echo "\n{$cyan}══════════════════════════════════════════════════{$reset}\n\n";

exit($failed > 0 ? 1 : 0);
