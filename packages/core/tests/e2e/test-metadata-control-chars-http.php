<?php

/**
 * PUT /metadata with line breaks and other control characters in title / alt_text /
 * caption / tags: never a 500, and the text reads back byte for byte from GET
 * /metadata, the listing and /search. Runs on a local disk (sidecar JSON), and on
 * an S3 disk too when FXTEST_S3_BUCKET/KEY/SECRET/ENDPOINT point at a scratch
 * bucket (LocalStack), where these values travel as `x-amz-meta-*` headers.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use FluxFiles\JwtCompat;

if (!extension_loaded('curl')) {
    echo "SKIP: curl required\n"; exit(0);
}
$core = realpath(__DIR__ . '/../..');
$root = sys_get_temp_dir() . '/ff-meta-ctl-http-' . bin2hex(random_bytes(6));
mkdir($root . '/uploads', 0777, true);
file_put_contents($root . '/uploads/photo.jpg', 'x');
$secret = bin2hex(random_bytes(32));

$s3 = ['bucket' => getenv('FXTEST_S3_BUCKET') ?: '', 'key' => getenv('FXTEST_S3_KEY') ?: '',
    'secret' => getenv('FXTEST_S3_SECRET') ?: '', 'endpoint' => getenv('FXTEST_S3_ENDPOINT') ?: '',
    'region' => getenv('FXTEST_S3_REGION') ?: 'us-east-1'];
$withS3 = $s3['bucket'] !== '' && $s3['key'] !== '' && $s3['secret'] !== ''
    && preg_match('/(test|dev|scratch|sandbox|staging|livetest)/i', $s3['bucket']) === 1;
$prefix = 'fluxfiles-livetest/ctl-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(3));
$disks = ['local' => ['driver' => 'local', 'root' => $root . '/uploads']];
if ($withS3) {
    $disks['s3a'] = ['driver' => 's3', 'region' => $s3['region'], 'bucket' => $s3['bucket'],
        'key' => $s3['key'], 'secret' => $s3['secret'], 'visibility' => 'private']
        + ($s3['endpoint'] !== '' ? ['endpoint' => $s3['endpoint']] : []);
}
file_put_contents($root . '/disks.php', '<?php return ' . var_export($disks, true) . ";\n");

$probe = stream_socket_server('tcp://127.0.0.1:0');
$address = stream_socket_get_name($probe, false); fclose($probe);
$base = 'http://' . $address;
$env = array_merge(getenv(), [
    'FLUXFILES_SECRET' => $secret,
    'FLUXFILES_STORAGE_BACKEND' => 'json',
    'FLUXFILES_STORAGE_PATH' => $root,
    'FLUXFILES_DISKS_CONFIG' => $root . '/disks.php',
    'FLUXFILES_RATE_LIMIT_READ' => '100000',
    'FLUXFILES_RATE_LIMIT_WRITE' => '100000',
]);
$proc = proc_open([PHP_BINARY, '-d', 'variables_order=EGPCS', '-S', $address, 'router.php'],
    [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', getenv('FXTEST_SERVER_LOG') ?: '/dev/null', 'a']], $pipes, $core, $env);
if (!is_resource($proc)) throw new RuntimeException('Could not start test server');
$token = JwtCompat::encode([
    'sub' => 'alice', 'iat' => time(), 'exp' => time() + 600,
    'perms' => ['read', 'write', 'delete'], 'disks' => array_keys($disks),
    'prefix' => $withS3 ? $prefix : '',
], $secret);
$localToken = JwtCompat::encode([
    'sub' => 'alice', 'iat' => time(), 'exp' => time() + 600,
    'perms' => ['read', 'write', 'delete'], 'disks' => ['local'],
], $secret);
function request(string $method, string $path, ?array $body = null, ?string $tok = null): array {
    global $base, $token;
    $ch = curl_init($base . '/api/fm/' . $path);
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . ($tok ?? $token), 'Content-Type: application/json']]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
    $raw = (string) curl_exec($ch); $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    return [$status, json_decode($raw, true), $raw];
}
function check(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
$passed = 0; $failed = 0;
function test(string $name, callable $fn): void {
    global $passed, $failed;
    try { $fn(); $passed++; echo "PASS $name\n"; }
    catch (Throwable $e) { $failed++; echo "FAIL $name: {$e->getMessage()}\n"; }
}

$samples = [
    'LF'          => ["line one\nline two", 'line two'],
    'CRLF'        => ["a\r\nb: injected", 'injected'],
    'CR'          => ["a\rb", 'a'],
    'trailing LF' => ["ends with a break\n", 'ends'],
    'leading LF'  => ["\nstarts with a break", 'starts'],
    'only breaks' => ["\r\n\r\n", null],
    'NUL and C0'  => ["a\x00b\x01c\x1fd", 'd'],
    'DEL and tab' => ["a\x7fb\tc", 'c'],
    'NEL and LS'  => ["a\u{85}b\u{2028}c", 'c'],
    'long'        => [str_repeat("long\nline\r\n", 300), 'line'],
];

try {
    for ($i = 0; $i < 50; $i++) {
        $socket = @stream_socket_client('tcp://' . $address, $errno, $errstr, .2);
        if ($socket) { fclose($socket); break; }
        usleep(100000);
    }
    $targets = [['local', 'photo.jpg', $localToken]];
    if ($withS3) {
        $client = new Aws\S3\S3Client(['version' => 'latest', 'region' => $s3['region'], 'use_path_style_endpoint' => true,
            'credentials' => ['key' => $s3['key'], 'secret' => $s3['secret']]]
            + ($s3['endpoint'] !== '' ? ['endpoint' => $s3['endpoint']] : []));
        try { if (!$client->doesBucketExist($s3['bucket'])) $client->createBucket(['Bucket' => $s3['bucket']]); } catch (Throwable $e) {}
        $targets[] = ['s3a', 'photo.jpg', $token];
    } else {
        echo "note: S3 part skipped (no FXTEST_S3_*)\n";
    }
    foreach ($targets as [$disk, $file, $tok]) {
        if ($disk === 's3a') {
            $client->putObject(['Bucket' => $s3['bucket'], 'Key' => $prefix . '/' . $file, 'Body' => 'x']);
        }
        foreach ($samples as $label => [$text, $needle]) {
            foreach (['title', 'alt_text', 'caption', 'tags'] as $field) {
                test("$disk: $label in $field saves and reads back", function () use ($disk, $file, $tok, $text, $field) {
                    [$status, , $raw] = request('PUT', 'metadata', ['disk' => $disk, 'key' => $file, $field => $text], $tok);
                    check($status === 200, "PUT status $status: " . substr($raw, 0, 300));
                    [$status, $json, $raw] = request('GET', 'metadata?disk=' . $disk . '&key=' . $file, null, $tok);
                    check($status === 200 && ($json['data'][$field] ?? null) === $text, "GET $status: " . substr($raw, 0, 300));
                });
            }
        }
        test("$disk: every field at once, then search, copy and move", function () use ($disk, $file, $tok, $samples) {
            $all = ['title' => $samples['CRLF'][0], 'alt_text' => $samples['LF'][0], 'caption' => $samples['NUL and C0'][0], 'tags' => "x\ny, z\r"];
            [$status, , $raw] = request('PUT', 'metadata', ['disk' => $disk, 'key' => $file] + $all, $tok);
            check($status === 200, "PUT status $status: " . substr($raw, 0, 300));
            [$status, $json, $raw] = request('GET', 'search?disk=' . $disk . '&q=injected', null, $tok);
            check($status === 200 && ($json['data'][0]['title'] ?? null) === $all['title'], "search $status: " . substr($raw, 0, 300));
            [$status, , $raw] = request('POST', 'copy', ['disk' => $disk, 'from' => $file, 'to' => 'copy.jpg'], $tok);
            check($status === 200, "copy $status: " . substr($raw, 0, 300));
            [$status, , $raw] = request('POST', 'move', ['disk' => $disk, 'from' => 'copy.jpg', 'to' => 'moved/copy.jpg'], $tok);
            check($status === 200, "move $status: " . substr($raw, 0, 300));
            [$status, $json, $raw] = request('GET', 'metadata?disk=' . $disk . '&key=moved/copy.jpg', null, $tok);
            foreach ($all as $f => $v) {
                check($status === 200 && ($json['data'][$f] ?? null) === $v, "moved copy $f: " . substr($raw, 0, 300));
            }
        });
    }
} finally {
    proc_terminate($proc); proc_close($proc);
    if ($withS3) {
        try { (new FluxFiles\DiskManager(['s3a' => $disks['s3a']]))->disk('s3a')->deleteDirectory($prefix); } catch (Throwable $e) {}
    }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $file) $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    rmdir($root);
}
echo "$passed passed, $failed failed\n";
exit($failed ? 1 : 0);
