<?php

/**
 * PUT /metadata refuses non-text fields (422 invalid_metadata), normalises a tags
 * list, and /search keeps working over a bad value stored before that check, with
 * no PHP warning in the response (display_errors is on in this server on purpose).
 */

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use FluxFiles\JwtCompat;

if (!extension_loaded('curl')) {
    echo "SKIP: curl required\n"; exit(0);
}
$core = realpath(__DIR__ . '/../..');
$root = sys_get_temp_dir() . '/ff-meta-types-http-' . bin2hex(random_bytes(6));
mkdir($root . '/uploads/_fluxfiles/meta', 0777, true);
file_put_contents($root . '/uploads/photo.jpg', 'x');
file_put_contents($root . '/uploads/legacy.txt', 'x');
// What PUT /metadata used to store for `"tags": ["alpha","beta"]`.
$legacy = ['title' => 'old', 'tags' => ['alpha', 'beta']];
file_put_contents($root . '/uploads/_fluxfiles/index.json', json_encode(['legacy.txt' => $legacy]));
file_put_contents($root . '/uploads/_fluxfiles/meta/legacy.txt.json', json_encode($legacy));
$secret = bin2hex(random_bytes(32));
$probe = stream_socket_server('tcp://127.0.0.1:0');
$address = stream_socket_get_name($probe, false); fclose($probe);
$base = 'http://' . $address;
$env = array_merge(getenv(), [
    'FLUXFILES_SECRET' => $secret,
    'FLUXFILES_STORAGE_BACKEND' => 'json',
    'FLUXFILES_STORAGE_PATH' => $root,
    'FLUXFILES_LOCAL_ROOT' => $root . '/uploads',
    'FLUXFILES_RATE_LIMIT_READ' => '100000',
    'FLUXFILES_RATE_LIMIT_WRITE' => '100000',
]);
$proc = proc_open([PHP_BINARY, '-d', 'variables_order=EGPCS', '-d', 'display_errors=1', '-d', 'error_reporting=-1', '-S', $address, 'router.php'],
    [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, $core, $env);
if (!is_resource($proc)) throw new RuntimeException('Could not start test server');
$token = JwtCompat::encode([
    'sub' => 'alice', 'iat' => time(), 'exp' => time() + 300,
    'perms' => ['read', 'write'], 'disks' => ['local'],
], $secret);
function request(string $method, string $path, ?array $body = null): array {
    global $base, $token;
    $ch = curl_init($base . '/api/fm/' . $path);
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token, 'Content-Type: application/json']]);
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
try {
    for ($i = 0; $i < 50; $i++) {
        $socket = @stream_socket_client('tcp://' . $address, $errno, $errstr, .2);
        if ($socket) { fclose($socket); break; }
        usleep(100000);
    }
    test('search over a stored tags array is clean JSON', function () {
        [$status, $json, $raw] = request('GET', 'search?disk=local&q=alpha');
        check($status === 200 && is_array($json), "status $status: " . substr($raw, 0, 300));
        check(str_starts_with(ltrim($raw), '{') && !str_contains($raw, 'Warning'), 'warning in body: ' . substr($raw, 0, 300));
        $row = $json['data'][0] ?? [];
        check(($row['file_key'] ?? null) === 'legacy.txt' && ($row['tags'] ?? null) === 'alpha, beta', json_encode($json['data']));
    });
    foreach ([
        'a number' => ['title' => 5],
        'an object' => ['tags' => ['k' => 'v']],
        'a list holding a number' => ['tags' => ['a', 2]],
        'a list in caption' => ['caption' => ['a']],
    ] as $label => $fields) {
        test("PUT with $label is 422 invalid_metadata", function () use ($fields) {
            [$status, $json, $raw] = request('PUT', 'metadata', ['disk' => 'local', 'key' => 'photo.jpg'] + $fields);
            check($status === 422 && ($json['error_code'] ?? null) === 'invalid_metadata', "status $status: " . substr($raw, 0, 300));
            check(($json['error_params']['field'] ?? null) === array_key_first($fields), 'field param: ' . json_encode($json));
        });
    }
    test('PUT with a tags list is stored as ", "-joined text', function () {
        [$status, , $raw] = request('PUT', 'metadata', ['disk' => 'local', 'key' => 'photo.jpg', 'title' => 't', 'tags' => ['a', 'b']]);
        check($status === 200, "status $status: " . substr($raw, 0, 300));
        [, $json] = request('GET', 'metadata?disk=local&key=photo.jpg');
        check(($json['data']['tags'] ?? null) === 'a, b', 'stored: ' . json_encode($json));
        [$status, $json, $raw] = request('GET', 'search?disk=local&q=t');
        check($status === 200 && !str_contains($raw, 'Warning'), 'search after PUT: ' . substr($raw, 0, 300));
    });
} finally {
    proc_terminate($proc); proc_close($proc);
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $file) $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    rmdir($root);
}
echo "$passed passed, $failed failed\n";
exit($failed ? 1 : 0);
