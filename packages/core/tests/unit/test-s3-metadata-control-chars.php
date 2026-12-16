<?php

/**
 * S3MetadataCodec: a line break or any other control character in a text field
 * never reaches a header as it is (a header value with a CR/LF is refused by the
 * HTTP client, which answered the metadata save with a 500). Every header is
 * printable ASCII and the field reads back exactly.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use FluxFiles\S3MetadataCodec;
use FluxFiles\StorageMetadataHandler;

$passed = 0; $failed = 0;
function check(bool $ok, string $name): void
{
    global $passed, $failed;
    if ($ok) { $passed++; echo "PASS $name\n"; } else { $failed++; echo "FAIL $name\n"; }
}

$values = ["a\nb", "a\r\nb: x", "a\rb", "end\n", "\nstart", "\r\n", "a\x00b", "a\x1fb", "a\x7fb", "a\tb", "a\u{85}b", "a\u{2028}b", str_repeat("l\r\n", 900)];
foreach (range(0, 31) as $c) {
    $values[] = 'x' . chr($c) . 'y';
}
$allOk = true;
$roundTrip = true;
foreach ($values as $v) {
    $headers = S3MetadataCodec::encode(['title' => $v, 'alt_text' => $v, 'caption' => $v, 'tags' => $v], StorageMetadataHandler::encodeOwnerHeader("o\nwner"));
    $size = 0;
    foreach ($headers as $name => $h) {
        $size += strlen($name) + strlen($h);
        if (preg_match('/^[\x20-\x7E]*$/D', $h) !== 1) {
            $allOk = false;
        }
    }
    $allOk = $allOk && $size <= 2048;
    $meta = [];
    foreach ($headers as $name => $h) {
        $meta[$name] = $h;
    }
    $out = S3MetadataCodec::decode($meta, static fn (): array => ['title' => $v, 'alt_text' => $v, 'caption' => $v, 'tags' => $v]);
    foreach (['title', 'alt_text', 'caption', 'tags'] as $f) {
        $roundTrip = $roundTrip && $out[$f] === $v;
    }
    $roundTrip = $roundTrip && StorageMetadataHandler::decodeOwnerHeader($headers['fm-uploaded-by']) === "o\nwner";
}
check($allOk, 'headers are printable ASCII within 2 KB for control characters');
check($roundTrip, 'control characters read back exactly');
check(S3MetadataCodec::needsEncoding("abc\n") && S3MetadataCodec::needsEncoding("\nabc") && S3MetadataCodec::needsEncoding("a\rb"), 'a line break always needs encoding');

echo "$passed passed, $failed failed\n";
exit($failed ? 1 : 0);
