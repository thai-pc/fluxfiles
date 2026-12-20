<?php

/**
 * Legacy non-ASCII metadata as stores return it. AWS S3 hands back the whole value as encoded words;
 * Cloudflare R2 (checked against a live bucket, 2026-12-20) encodes per word and leaves the ASCII
 * words between them. Both must decode to the text that was typed, and text a user typed must not
 * be touched.
 *
 * Usage: php tests/unit/test-s3-metadata-mixed-words.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use FluxFiles\S3MetadataCodec as C;

$passed = 0; $failed = 0;
function check(string $name, bool $ok, string $detail = ''): void {
    global $passed, $failed;
    if ($ok) { $passed++; echo "  \033[32mPASS\033[0m {$name}\n"; } else { $failed++; echo "  \033[31mFAIL\033[0m {$name} {$detail}\n"; }
}

echo "\n\033[36m══ S3 legacy metadata: encoded words mixed with plain ones ══\033[0m\n\n";

$r2 = [
    'Ảnh đẹp 2024'            => '=?utf-8?Q?=E1=BA=A2nh?= =?utf-8?Q?_=C4=91=E1=BA=B9p?= 2024',
    '2024 Ảnh đẹp'            => '2024 =?utf-8?Q?=E1=BA=A2nh?= =?utf-8?Q?_=C4=91=E1=BA=B9p?=',
    'Report Tiếng Việt final' => 'Report =?utf-8?Q?Ti=E1=BA=BFng?= =?utf-8?Q?_Vi=E1=BB=87t?= final',
    'naïve café'              => '=?utf-8?Q?na=C3=AFve?= =?utf-8?Q?_caf=C3=A9?=',
];
foreach ($r2 as $text => $header) {
    check("R2 style decodes: {$text}", C::decodeLegacy($header) === $text, 'got ' . json_encode(C::decodeLegacy($header), JSON_UNESCAPED_UNICODE));
    check("R2 style is a candidate: {$text}", in_array($text, C::candidates($header), true));
}
check('S3 style (whole value as one word) still decodes',
    C::decodeLegacy('=?UTF-8?B?' . base64_encode('Tiếng Việt') . '?=') === 'Tiếng Việt');
check('adjacent encoded words: the whitespace between them is not text',
    C::decodeLegacy('=?utf-8?Q?Ti=E1=BA=BFng?= =?utf-8?Q?Vi=E1=BB=87t?=') === 'TiếngViệt');
check('plain ASCII text is untouched', C::decodeLegacy('Report final 2024') === 'Report final 2024');
check('an ASCII-only encoded word is somebody\'s text', C::decodeLegacy('see =?UTF-8?Q?abc?= here') === 'see =?UTF-8?Q?abc?= here');
check('a plain non-ASCII token next to a word means typed text, not an encoding',
    C::decodeLegacy('Ảnh =?utf-8?Q?=C4=91=E1=BA=B9p?=') === 'Ảnh =?utf-8?Q?=C4=91=E1=BA=B9p?=');
check('a Base64 or uppercase word next to plain text is typed text (only the lowercase Q shape a store emits is a mix)',
    C::decodeLegacy('x =?UTF-8?B?' . base64_encode('Tiếng Việt') . '?=') === 'x =?UTF-8?B?' . base64_encode('Tiếng Việt') . '?='
    && C::decodeLegacy('x =?UTF-8?Q?Ti=E1=BA=BFng?=') === 'x =?UTF-8?Q?Ti=E1=BA=BFng?=');
check('text with no encoded word at all is untouched', C::decodeLegacy('Tiếng Việt') === 'Tiếng Việt');

// decode(): a header that R2 returned, completed from the index when it is the cut of a longer text
$vi = 'Tiếng Việt';
$meta = ['fm-title' => 'Report =?utf-8?Q?Ti=E1=BA=BFng?= =?utf-8?Q?_Vi=E1=BB=87t?= final'];
$out = C::decode($meta, static fn (): array => []);
check('decode() of an R2 header reads the typed text', $out['title'] === 'Report ' . $vi . ' final', json_encode($out['title'], JSON_UNESCAPED_UNICODE));

echo "\n  Total: " . ($passed + $failed) . "  \033[32mPassed: {$passed}\033[0m  \033[31mFailed: {$failed}\033[0m\n";
exit($failed > 0 ? 1 : 0);
