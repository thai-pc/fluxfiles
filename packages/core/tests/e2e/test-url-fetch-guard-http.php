<?php

declare(strict_types=1);

/**
 * Self-booting: the URL fetcher and the SSRF guard against a real local server.
 *   - a compressed response may not put more than the size cap on disk;
 *   - a host curl would rewrite before looking it up (percent escape, Unicode) is refused
 *     before any request, so the address pin cannot be skipped.
 *
 * Run: php tests/e2e/test-url-fetch-guard-http.php
 */

require __DIR__ . '/../../vendor/autoload.php';

use FluxFiles\ApiException;
use FluxFiles\CredentialEncryptor;
use FluxFiles\CurlUrlFetcher;
use FluxFiles\SsrfGuard;

$passed = 0;
$failed = 0;
function check(string $label, bool $ok): void
{
    global $passed, $failed;
    $ok ? $passed++ : $failed++;
    echo ($ok ? '  PASS  ' : '  FAIL  ') . $label . "\n";
}
function refusal(callable $fn): string
{
    try {
        $fn();
    } catch (ApiException $e) {
        return (string) $e->getErrorCode();
    }
    return '';
}

$dir = sys_get_temp_dir() . '/ff-fetch-' . bin2hex(random_bytes(6));
mkdir($dir, 0700);
$gz = gzopen($dir . '/bomb.gz', 'wb9');
for ($i = 0; $i < 40; $i++) {
    gzwrite($gz, str_repeat("\0", 1 << 20));
}
gzclose($gz);
file_put_contents($dir . '/router.php', '<?php if ($_SERVER["REQUEST_URI"] === "/bomb") { header("Content-Encoding: gzip"); '
    . 'readfile(__DIR__ . "/bomb.gz"); } else { echo "plain body"; }');

$sock = stream_socket_server('tcp://127.0.0.1:0');
$port = (int) substr((string) strrchr((string) stream_socket_get_name($sock, false), ':'), 1);
fclose($sock);
$server = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$port}", $dir . '/router.php'], [1 => ['file', $dir . '/log', 'w'], 2 => ['file', $dir . '/log', 'a']], $pipes);
for ($i = 0; $i < 100 && @fsockopen('127.0.0.1', $port) === false; $i++) {
    usleep(50000);
}

try {
    $fetch = static fn (string $path, int $cap) => (new CurlUrlFetcher())->fetch(
        "http://127.0.0.1:{$port}{$path}", ['127.0.0.1'], ['127.0.0.1'], $dir . '/out', $cap, 20
    );

    $res = $fetch('/ok', 1 << 20);
    check('a body under the cap is written in full', $res['status'] === 200 && file_get_contents($dir . '/out') === 'plain body');

    $code = refusal(static fn () => $fetch('/bomb', 1 << 20));
    clearstatcache();
    check('a gzip body that expands past the cap is refused', $code === 'size_exceeded');
    check('and never writes more than the cap to disk (' . filesize($dir . '/out') . ' bytes)', filesize($dir . '/out') <= (1 << 20));

    foreach (['local%68ost', 'x%2e127.0.0.1', "\u{24db}ocalhost"] as $host) {
        $url = "http://{$host}:{$port}/x";
        check("URL check refuses {$host}", refusal(static fn () => SsrfGuard::assertSafeUrl($url)) === 'url_invalid');
        check("pinning refuses {$host}", refusal(static fn () => SsrfGuard::curlOptionsForIps($url, ['93.184.216.34'])) === 'fetch_failed');
    }
    $byob = ['b' => ['driver' => 's3', 'bucket' => 'x', 'key' => 'k', 'secret' => 's', 'region' => 'us-east-1', 'endpoint' => 'https://ex%61mple.com']];
    check('a BYOB endpoint with a percent escape is refused', refusal(static function () use ($byob) {
        CredentialEncryptor::validate('b', $byob['b']);
    }) === 'endpoint_blocked');

    check('ordinary names, IPv4 and IPv6 literals stay accepted', SsrfGuard::isPlainHost('s3.eu-west-1.amazonaws.com')
        && SsrfGuard::isPlainHost('minio_1') && SsrfGuard::isPlainHost('93.184.216.34') && SsrfGuard::isPlainHost('2606:2800:220:1::1'));
} finally {
    proc_terminate($server);
    proc_close($server);
    array_map('unlink', glob($dir . '/*') ?: []);
    rmdir($dir);
}

echo "\n  Total: " . ($passed + $failed) . "  Passed: {$passed}  Failed: {$failed}\n";
exit($failed === 0 ? 0 : 1);
