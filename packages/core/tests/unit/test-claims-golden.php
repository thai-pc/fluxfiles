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

/** @return array{claims?:array,threw?:string} */
function outcome(callable $decode): array
{
    set_error_handler(static fn () => true);
    try {
        $c = $decode();
        return ['claims' => get_object_vars($c)];
    } catch (\Throwable $e) {
        return ['threw' => get_class($e)];
    } finally {
        restore_error_handler();
    }
}

function same(array $payload, string $label, string $secret): void
{
    $o = (object) $payload;
    $legacy = outcome(static fn () => LegacyClaimsDecoder::decode($o, $secret));
    $now = outcome(static fn () => Claims::fromJwtPayload($o, $secret));
    check($label, $legacy === $now);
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
foreach ($names as $name) {
    if ($vc->value($name) !== $vc->{ClaimRegistry::get($name)['property']}) {
        $badValue[] = $name;
    }
}
check('value() reads every registry claim through its property' . ($badValue ? ' (' . implode(',', $badValue) . ')' : ''), $badValue === []);
check('value() known values', $vc->value('share_url_ttl') === 120 && $vc->value('allow_share') === true && $vc->value('brand_name') === 'Acme' && is_array($vc->value('watermark_text')));
check('value() of an unknown name is null', $vc->value('nope') === null && $vc->value('allowShare') === null && $vc->value('') === null);

echo "\n";
if ($failed > 0) {
    echo "\033[31m$failed of " . ($passed + $failed) . " checks failed.\033[0m\n";
    exit(1);
}
echo "\033[32mAll $passed checks passed!\033[0m\n";
