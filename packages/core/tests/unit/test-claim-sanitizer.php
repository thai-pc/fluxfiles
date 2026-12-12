<?php

/**
 * Pins the http(s)-URL claim rule (CLAIM-REGISTRY-DESIGN.md, PR 2): every URL claim
 * must accept/reject exactly what the old per-claim copies did, and
 * ClaimSanitizer::httpUrl() must agree with them.
 *
 * Usage: php tests/unit/test-claim-sanitizer.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

$passed = 0;
$failed = 0;
function check(string $label, bool $ok): void
{
    global $passed, $failed;
    if ($ok) {
        $passed++;
        echo "  \033[32mPASS\033[0m $label\n";
    } else {
        $failed++;
        echo "  \033[31mFAIL\033[0m $label\n";
    }
}

// [input, expected after the 1.x rule (trim + ^https?:// prefix)]
$cases = [
    'https://x.test/a' => ['https://x.test/a', 'https://x.test/a'],
    'http upper' => ['HTTP://x.test', 'HTTP://x.test'],
    'trimmed' => ["  https://x.test/p?q=1 \n", 'https://x.test/p?q=1'],
    'placeholder' => ['https://x.test/?u={url}', 'https://x.test/?u={url}'],
    'trailing junk kept' => ['https://x.test/a b"<>', 'https://x.test/a b"<>'],
    'javascript' => ['javascript:alert(1)', ''],
    'data' => ['data:text/html,x', ''],
    'ftp' => ['ftp://x.test', ''],
    'protocol relative' => ['//x.test', ''],
    'empty' => ['', ''],
    'scheme only no slashes' => ['https:x.test', ''],
    'inner leading nbsp' => ["\xC2\xA0https://x.test", ''],
    'array' => [['https://x.test'], ''],
    'null' => [null, ''],
    'int' => [5, ''],
    'bool' => [true, ''],
];
$long = 'https://x.test/' . str_repeat('a', 3000);
$cases['3000 chars (unbounded in 1.x)'] = [$long, $long];

// 1. the shared sanitizer
if (class_exists(\FluxFiles\ClaimSanitizer::class)) {
    echo "ClaimSanitizer::httpUrl\n";
    foreach ($cases as $label => [$in, $out]) {
        check("httpUrl: $label", \FluxFiles\ClaimSanitizer::httpUrl($in) === $out);
    }
    echo "ClaimSanitizer::httpUrl (https only)\n";
    check('https only accepts https', \FluxFiles\ClaimSanitizer::httpUrl('https://x.test', true) === 'https://x.test');
    check('https only rejects http', \FluxFiles\ClaimSanitizer::httpUrl('http://x.test', true) === '');
}

// 2. every claim that carries the rule
$claims = [
    'terminal_pty_url' => 'terminalPtyUrl',
    'pdf_tools_url' => 'pdfToolsUrl',
    'office_url' => 'officeUrl',
    'esign_url' => 'esignUrl',
    'share_base_url' => 'shareBaseUrl',
    'intake_base_url' => 'intakeBaseUrl',
    'webhook_url' => 'webhookUrl',
];
$secret = str_repeat('k', 32);
foreach ($claims as $name => $prop) {
    echo "Claims: $name\n";
    foreach ($cases as $label => [$in, $out]) {
        $c = \FluxFiles\Claims::fromJwtPayload((object) [$name => $in], $secret);
        check("$name: $label", $c->{$prop} === $out);
    }
}

// share/intake brand: logo_url + link_url use the rule, other fields untouched
foreach (['share' => 'shareBrand', 'intake' => 'intakeBrand'] as $mod => $prop) {
    foreach (['logo_url', 'link_url'] as $field) {
        echo "Claims: {$mod}_brand_$field\n";
        foreach ($cases as $label => [$in, $out]) {
            $c = \FluxFiles\Claims::fromJwtPayload((object) ["{$mod}_brand_name" => 'Acme', "{$mod}_brand_$field" => $in], $secret);
            check("{$mod}_brand_$field: $label", ($c->{$prop}[$field] ?? null) === $out);
        }
    }
}

// brand_logo_url (https only, own stricter rule) and notify_app_url must stay as they are
$c = \FluxFiles\Claims::fromJwtPayload((object) ['brand_logo_url' => 'http://x.test/l.png', 'notify_app_url' => 'https://x.test/a b'], $secret);
check('brand_logo_url rejects http', $c->brandLogoUrl === '');
check('notify_app_url rejects whitespace', $c->notifyAppUrl === '');
$c = \FluxFiles\Claims::fromJwtPayload((object) ['brand_logo_url' => 'https://x.test/l.png', 'notify_app_url' => 'https://x.test/a'], $secret);
check('brand_logo_url accepts https', $c->brandLogoUrl === 'https://x.test/l.png');
check('notify_app_url accepts clean url', $c->notifyAppUrl === 'https://x.test/a');

echo "\nTotal: " . ($passed + $failed) . "  Passed: $passed  Failed: $failed\n";
exit($failed > 0 ? 1 : 0);
