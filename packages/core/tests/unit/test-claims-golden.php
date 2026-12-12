<?php

/**
 * Golden decode test (CLAIM-REGISTRY-DESIGN.md, PR 3): Claims::fromJwtPayload() must give
 * exactly the object the frozen pre-registry decoder (tests/fixtures/LegacyClaimsDecoder.php)
 * gives, for every claim at absent / valid / boundary / wrong-type / hostile values, for the
 * rules that cross claims (R1-R3), and for a seeded fuzz of random multi-claim payloads. A
 * payload both decoders reject must be rejected by both, with the same exception class.
 *
 * It freezes today's behaviour, so the registry-driven decoder (PR 4) cannot change it. The
 * decoder walks the payload, so every payload is also decoded with its keys reversed and
 * shuffled (the result must not depend on key order), and the registry-driven isAllowed() and
 * value() are compared with the frozen pre-registry switch / the property itself.
 *
 * Usage: php tests/unit/test-claims-golden.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../fixtures/LegacyClaimsDecoder.php';

use FluxFiles\ClaimRegistry;
use FluxFiles\Claims;
use FluxFiles\CredentialEncryptor;
use FluxFiles\Tests\LegacyClaimsDecoder;

$passed = 0;
$failed = 0;
function check(string $label, bool $ok): void
{
    global $passed, $failed;
    if ($ok) {
        $passed++;
        return;
    }
    $failed++;
    echo "  \033[31mFAIL\033[0m $label\n";
}

$secret = str_repeat('s', 40);

/**
 * Everything observable about a decode: the object (private/protected state too, via an
 * array cast), the warnings and notices it raised (as a sorted list: which claim warns first
 * is not part of the contract), and for a throw its class, message and code (plus the
 * ApiException error code).
 *
 * @return array<string,mixed>
 */
function outcome(callable $decode): array
{
    $warnings = [];
    set_error_handler(static function (int $no, string $str) use (&$warnings) {
        $warnings[] = "$no: $str";
        return true;
    });
    try {
        $c = $decode();
        sort($warnings);
        return ['claims' => get_object_vars($c), 'state' => (array) $c, 'warnings' => $warnings];
    } catch (\Throwable $e) {
        sort($warnings);
        return [
            'threw' => get_class($e), 'message' => preg_replace('/, called in .+ on line \\d+/', '', $e->getMessage()), 'code' => $e->getCode(),
            'error_code' => $e instanceof \FluxFiles\ApiException ? $e->getErrorCode() : null,
            'warnings' => $warnings,
        ];
    } finally {
        restore_error_handler();
    }
}

function same(array $payload, string $label, string $secret, ?string $mustThrow = null): void
{
    $o = (object) $payload;
    $legacy = outcome(static fn () => LegacyClaimsDecoder::decode($o, $secret));
    $now = outcome(static fn () => Claims::fromJwtPayload($o, $secret));
    check($label, $legacy === $now);
    if ($mustThrow !== null) {
        check("$label: legacy throws $mustThrow", ($legacy['threw'] ?? null) === $mustThrow);
        check("$label: registry decoder throws $mustThrow", ($now['threw'] ?? null) === $mustThrow);
    }
    if ($legacy !== $now) {
        echo '    legacy: ' . substr(json_encode($legacy, JSON_PARTIAL_OUTPUT_ON_ERROR), 0, 300) . "\n";
        echo '    now:    ' . substr(json_encode($now, JSON_PARTIAL_OUTPUT_ON_ERROR), 0, 300) . "\n";
    }
}

$s3 = ['driver' => 's3', 'key' => 'k', 'secret' => 's', 'bucket' => 'b', 'region' => 'us-east-1'];
$blob = CredentialEncryptor::encrypt($s3, $secret);
$whBlob = CredentialEncryptor::encryptSecret('hook-secret-value', $secret);

$long = str_repeat('a', 3000);
$values = [
    null, true, false, 0, 1, -1, 5, 50, 99, 100, 101, 300, 3600, 51200, 99999999, 3.7, 0.5, 1.5, -0.2,
    '', ' ', '0', '1', 'true', 'x', 'X', 'rename', 'Overwrite', 'reject', 'ebook', 'PRINTER', 'bogus',
    'https://a.example/x', 'http://a.example', ' https://a.example/p ', 'HTTPS://A.EXAMPLE', 'https://a b', 'https://a.example/{url}',
    'javascript:alert(1)', 'data:text/html,x', 'ftp://a.example', '//a.example', "https://a.example/\n", 'https://a.example/"q"',
    '#fff', '#FFFFFF', '#12345g', '#ffff', 'red', '<b>Brand</b>', "x\0y", "tab\tname", 'Ünï ✓', "bad\xC3utf8",
    'a@example.com', 'A@Example.com, b@example.com', 'not an email', 'example.com', '@example.com', 'Asia/Ho_Chi_Minh', '+07:00', 'Nope/Zone', 'vi', 'VI', 'xx',
    'intake_received', 'intake_received,share_expired', 'bogus_event', 'US_SSN', 'txt, .CSV', '../etc', 'a/../b', '/abs/path', 'a\\b',
    $long, [], [1], [1, 2, 3], ['a'], ['a', 'B', ' c '], ['a,b'], ['txt', '.csv', 'bad ext'], ['https://a.example', 'x'], [320, '640', 'x', -5, 7.5, 5000],
    ['thumb' => 100, 'medium' => 5, 'large' => 9000, 'x' => 1], [['path' => 'a/../b', 'days' => 5, 'action' => 'DELETE'], ['days' => 0], 'x', ['days' => 99999999]],
    array_fill(0, 30, ['path' => 'p', 'days' => 3]), ['intake_received', 'bogus', 'share_expired', 5],
    (object) [], (object) ['a' => 1], (object) ['thumb' => 200, 'large' => 16], (object) ['d' => $blob], (object) ['d' => 'garbage'], (object) ['x' => 1, 'y' => [1]],
    [[1, [2, [3]]]], [null], [true], [['x']],
];
// A few claim-specific values the generic list cannot reach (sealed secrets).
$specific = [
    'byob_disks' => [(object) ['mydisk' => $blob], (object) ['a' => $blob, 'b' => $blob], (object) ['mydisk' => 'garbage'], (object) []],
    'webhook_secret_enc' => [$whBlob, 'garbage', ''],
    'webhook_secret' => ['plain', '', 0, '0'],
    'prefix' => ['users/42', 'users/../x', 'a\\b', "a\0b", '/lead/', 'a//b', '.', '..', 'a/./b'],
    'webhook_events' => ['A, b ,,c', ' ', 'push', ['Upload', ' DELETE ', 5, null, '']],
    'import_url_allowlist' => [['*.Example.com', ' x ', ''], '*.a.com', [], [' ']],
];

$names = ClaimRegistry::names();
$extra = ['unknown_claim', 'allowShare', 'ALLOW_SHARE', 'allow-share', '__proto__', 'role', 'edition', 'iat', 'exp', 'jti', 't', 'wp_cap', 'hidden_files', '0'];

// 1. Empty payload and the base shape every claim test starts from.
same([], 'empty payload', $secret);
same(['sub' => 'u1', 'perms' => ['read', 'write'], 'disks' => ['local', 's3'], 'prefix' => 'users/u1', 'max_upload' => 25, 'allowed_ext' => ['jpg'], 'max_storage' => 100, 'owner_only' => true], 'typical token', $secret);

// 2. Every claim x every value, alone and on top of a typical base (so R1/R2/R3 see context).
$base = ['sub' => 'u1', 'perms' => ['read', 'write'], 'disks' => ['local'], 'prefix' => 'users/u1', 'owner_only' => true, 'webp_max_width' => 800];
foreach (array_merge($names, $extra) as $name) {
    foreach (array_merge($values, $specific[$name] ?? []) as $i => $v) {
        same([$name => $v], "$name = value #$i", $secret);
        same($base + [$name => $v], "$name = value #$i on base", $secret);
        $ownerless = $base;
        unset($ownerless['owner_only']);
        same([$name => $v] + $ownerless, "$name = value #$i without owner_only", $secret);
    }
}

// 3. Rules that span claims.
$wm = ['watermark_enabled' => true, 'watermark_type' => 'logo', 'watermark_text' => 'WM', 'watermark_logo_path' => 'l.png', 'watermark_position' => 'center', 'watermark_opacity' => 0.3, 'watermark_font_size' => 40];
foreach ([[], ['allow_download' => true], ['allow_download' => false], ['watermark_enabled' => false], ['watermark_opacity' => 9], ['watermark_font_size' => 1], ['watermark_position' => 'nowhere'], ['watermark_type' => 'x']] as $k => $over) {
    same($over + $wm, "watermark combination #$k", $secret);
}
foreach ([true, false, 1, 0, null, 'x'] as $ownerOnly) {
    foreach ([[], ['allow_chmod' => true], ['allow_chmod' => false], ['allow_chmod' => null]] as $k => $chmod) {
        same(['owner_only' => $ownerOnly] + $chmod, 'chmod/owner_only ' . json_encode($ownerOnly) . " #$k", $secret);
    }
}
foreach ([0, 100, 640, 5000] as $w) {
    foreach ([null, [], [320, 700, 1900], ['x'], [99999]] as $k => $ws) {
        same(['webp_max_width' => $w, 'srcset_widths' => $ws], "srcset vs webp_max_width $w #$k", $secret);
    }
}
foreach (['share', 'intake'] as $p) {
    $brand = [$p . '_brand_name' => ' Acme ', $p . '_brand_logo_url' => 'https://a.example/l.png', $p . '_brand_color' => '#abc', $p . '_brand_link_url' => 'http://a.example'];
    same($brand, "$p brand complete", $secret);
    foreach (array_keys($brand) as $key) {
        same([$key => $brand[$key]], "$p brand only $key", $secret);
    }
}
same(['byob_disks' => (object) ['mydisk' => $blob]], 'byob with secret', $secret);
same(['byob_disks' => (object) ['mydisk' => $blob]], 'byob without secret', '');
same(['webhook_secret_enc' => $whBlob, 'webhook_secret' => 'plain'], 'webhook secrets, no server secret', '');

// 3b. Sealed BYOB configs the decoder must refuse at decode time (SSRF / local driver): the
// validation inside CredentialEncryptor::openForDisk() is part of the decode, so a decoder that
// only decrypted would let an internal endpoint through.
$s3Base = ['driver' => 's3', 'key' => 'k', 'secret' => 's', 'bucket' => 'b', 'region' => 'us-east-1'];
$hostile = [
    'loopback endpoint' => $s3Base + ['endpoint' => 'http://127.0.0.1:9000'],
    'metadata endpoint' => $s3Base + ['endpoint' => 'http://169.254.169.254/latest'],
    'private endpoint' => $s3Base + ['endpoint' => 'http://10.0.0.5:9000'],
    'localhost endpoint' => $s3Base + ['endpoint' => 'http://localhost:9000'],
    'local driver' => ['driver' => 'local', 'root' => '/etc'],
    'sftp to loopback' => ['driver' => 'sftp', 'host' => '127.0.0.1', 'username' => 'u', 'password' => 'p'],
    'sftp key file path' => ['driver' => 'sftp', 'host' => 'example.org', 'username' => 'u', 'private_key' => '/etc/passwd'],
];
foreach ($hostile as $label => $cfg) {
    same(['byob_disks' => (object) ['d' => CredentialEncryptor::encrypt($cfg, $secret)]], "byob refused: $label", $secret, 'FluxFiles\\ApiException');
}
same(['byob_disks' => (object) ['good' => $blob, 'bad' => CredentialEncryptor::encrypt($hostile['loopback endpoint'], $secret)]], 'byob: one good + one hostile disk refuses the token', $secret, 'FluxFiles\\ApiException');

// 3c. Two failing claims in one token: which one throws first is part of the contract.
$obj = (object) ['x' => 1];
$bothThrow = [
    'sealed webhook secret vs plaintext object' => ['webhook_secret_enc' => 'garbage', 'webhook_secret' => $obj],
    'sealed webhook secret vs later object claim' => ['upload_collision' => $obj, 'webhook_secret_enc' => 'garbage'],
    'sealed webhook secret vs earlier object claim' => ['import_path' => $obj, 'webhook_secret_enc' => 'garbage'],
    'sealed webhook secret vs dlp object entry' => ['dlp_scan_extensions' => [$obj], 'webhook_secret_enc' => 'garbage'],
    'byob garbage vs object sub' => ['sub' => $obj, 'byob_disks' => (object) ['d' => 'garbage']],
    'byob garbage vs bad prefix' => ['prefix' => '..', 'byob_disks' => (object) ['d' => 'garbage']],
    'byob garbage vs sealed webhook secret' => ['webhook_secret_enc' => 'garbage', 'byob_disks' => (object) ['d' => 'garbage']],
    'bad prefix vs object sub' => ['sub' => $obj, 'prefix' => '..'],
    'bad prefix vs object webhook secret' => ['webhook_secret' => $obj, 'prefix' => 'a/../b'],
    'bad prefix vs sealed webhook secret' => ['webhook_secret_enc' => 'garbage', 'prefix' => '..'],
    'object pdf_level vs object upload_collision' => ['upload_collision' => $obj, 'pdf_level' => $obj],
];
foreach ($bothThrow as $label => $p) {
    same($p, "two failing claims: $label", $secret);
    same(array_reverse($p, true), "two failing claims (reversed): $label", $secret);
}

// 3d. A table row with a sanitizer id the decoder does not implement must throw, never hand back the raw value.
$decodeClaim = new ReflectionMethod(Claims::class, 'decodeClaim');
$decodeClaim->setAccessible(true);
try {
    $decodeClaim->invoke(null, 'made_up', ['madeUp', 'string', '', 'no_such_sanitizer', null, false], 'raw', (object) [], '');
    check('unknown sanitizer id throws', false);
} catch (\LogicException $e) {
    check('unknown sanitizer id throws a LogicException naming it', str_contains($e->getMessage(), 'no_such_sanitizer'));
}

// 4. Seeded fuzz: random multi-claim payloads.
mt_srand(20261212);
$pool = array_merge($names, $extra);
$vals = array_merge($values, $specific['byob_disks'], $specific['webhook_secret_enc'], $specific['prefix']);
for ($n = 0; $n < 2000; $n++) {
    $payload = [];
    for ($k = mt_rand(1, 12), $j = 0; $j < $k; $j++) {
        $payload[$pool[mt_rand(0, count($pool) - 1)]] = $vals[mt_rand(0, count($vals) - 1)];
    }
    same($payload, "fuzz #$n", $secret);
    same(array_reverse($payload, true), "fuzz #$n reversed", $secret);
    $keys = array_keys($payload);
    shuffle($keys);
    same(array_replace(array_flip($keys), $payload), "fuzz #$n shuffled", $secret);
}

// 5. isAllowed(): the 18 names the frozen switch answered (property per name), plus the three
// boolean allow_* gates the registry adds (the one deliberate widening); everything else denied.
$legacyGates = [
    'allow_optimize' => 'allowOptimize', 'allow_code_edit' => 'allowCodeEdit', 'allow_zip' => 'allowZip', 'allow_extract' => 'allowExtract',
    'allow_chmod' => 'allowChmod', 'allow_download' => 'allowDownload', 'allow_share' => 'allowShare', 'allow_intake' => 'allowIntake',
    'allow_versioning' => 'allowVersioning', 'allow_webhooks' => 'allowWebhooks', 'allow_ai_vision' => 'allowAiVision', 'allow_ocr' => 'allowOcr',
    'allow_virus_scan' => 'allowVirusScan', 'allow_backup' => 'allowBackup', 'allow_c2pa' => 'allowC2pa', 'allow_audit_export' => 'allowAuditExport',
    'allow_dlp_scan' => 'allowDlpScan', 'allow_legal_hold' => 'allowLegalHold',
];
$widened = ['allow_url_import' => 'allowUrlImport', 'allow_presign_put' => 'allowPresignPut', 'allow_chunk_upload' => 'allowChunkUpload'];
mt_srand(7);
$gateNames = array_keys($legacyGates + $widened);
for ($n = 0; $n < 300; $n++) {
    $payload = [];
    foreach ($gateNames as $g) {
        if (mt_rand(0, 2) > 0) {
            $payload[$g] = [true, false, 1, 0, 'x', '', null][mt_rand(0, 6)];
        }
    }
    $c = Claims::fromJwtPayload((object) $payload, $secret);
    $bad = [];
    foreach ($legacyGates + $widened as $g => $prop) {
        if ($c->isAllowed($g) !== $c->$prop) {
            $bad[] = $g;
        }
    }
    foreach (array_merge($names, $extra, ['', 'allow_', 'allow_nothing', 'ALLOW_SHARE']) as $other) {
        if (!isset($legacyGates[$other]) && !isset($widened[$other]) && $c->isAllowed($other)) {
            $bad[] = "$other must be denied";
        }
    }
    check("isAllowed() #$n" . ($bad ? ' (' . implode(',', $bad) . ')' : ''), $bad === []);
}
// value(): the decoded property of every claim, null for an unknown name.
$vc = Claims::fromJwtPayload((object) ['allow_share' => true, 'share_url_ttl' => 120, 'brand_name' => ' Acme ', 'watermark_enabled' => true, 'watermark_text' => 'W'], $secret);
$badValue = [];
foreach (array_diff($names, ClaimRegistry::SECRET_CLAIMS) as $name) {
    if ($vc->value($name) !== $vc->{ClaimRegistry::get($name)['property']}) {
        $badValue[] = $name;
    }
}
check('value() reads every registry claim through its property' . ($badValue ? ' (' . implode(',', $badValue) . ')' : ''), $badValue === []);
check('value() known values', $vc->value('share_url_ttl') === 120 && $vc->value('allow_share') === true && $vc->value('brand_name') === 'Acme' && is_array($vc->value('watermark_text')));
foreach (['nope', 'allowShare', 'ALLOW_SHARE', ''] as $unknown) {
    try {
        $vc->value($unknown);
        check("value('$unknown') throws", false);
    } catch (\InvalidArgumentException $e) {
        check("value('$unknown') throws InvalidArgumentException", true);
    }
}
check('value() of an unset unrestricted claim is null, not an error', $vc->value('allowed_ext') === null && $vc->value('variants') === null && $vc->value('ai_auto_tag') === null);
$sealed = Claims::fromJwtPayload((object) ['byob_disks' => (object) ['d' => $blob], 'webhook_secret_enc' => $whBlob, 'webhook_secret' => 'plain'], $secret);
check('the sealed claims decoded (so the refusal below is not vacuous)', $sealed->byobDisks !== [] && $sealed->webhookSecret === 'hook-secret-value');
foreach (ClaimRegistry::SECRET_CLAIMS as $secretClaim) {
    try {
        $leak = $sealed->value($secretClaim);
        check("value('$secretClaim') refuses", false);
    } catch (\InvalidArgumentException $e) {
        check("value('$secretClaim') refuses and the message carries no secret", !str_contains($e->getMessage(), 'hook-secret-value') && !str_contains($e->getMessage(), 'secret"'));
    }
}
check("value('webhook_secret') is only the was-sent flag", $sealed->value('webhook_secret') === true);

echo "\n";
if ($failed > 0) {
    echo "\033[31m$failed of " . ($passed + $failed) . " checks failed.\033[0m\n";
    exit(1);
}
echo "\033[32mAll $passed checks passed!\033[0m\n";
