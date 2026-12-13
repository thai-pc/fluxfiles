<?php

/**
 * PUT /metadata is a partial update on the JSON and db backends: an omitted (or
 * null) field keeps its stored value, "" clears it.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use FluxFiles\JwtCompat;

if (!extension_loaded('curl')) {
    echo "SKIP: curl required\n"; exit(0);
}
$core = realpath(__DIR__ . '/../..');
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
$secret = bin2hex(random_bytes(32));
$token = JwtCompat::encode([
    'sub' => 'alice', 'iat' => time(), 'exp' => time() + 300,
    'perms' => ['read', 'write'], 'disks' => ['local'],
], $secret);

$backends = ['json'];
if (extension_loaded('pdo_sqlite')) {
    $backends[] = 'db';
}
foreach ($backends as $backend) {
    $root = sys_get_temp_dir() . '/ff-meta-partial-http-' . bin2hex(random_bytes(6));
    mkdir($root . '/uploads', 0777, true);
    file_put_contents($root . '/uploads/photo.jpg', 'x');
    $probe = stream_socket_server('tcp://127.0.0.1:0');
    $address = stream_socket_get_name($probe, false); fclose($probe);
    $base = 'http://' . $address;
    $env = array_merge(getenv(), [
        'FLUXFILES_SECRET' => $secret,
        'FLUXFILES_STORAGE_BACKEND' => $backend,
        'FLUXFILES_DB_DSN' => 'sqlite:' . $root . '/meta.sqlite3',
        'FLUXFILES_DB_AUTO_MIGRATE' => 'true',
        'FLUXFILES_STORAGE_PATH' => $root,
        'FLUXFILES_LOCAL_ROOT' => $root . '/uploads',
        'FLUXFILES_RATE_LIMIT_READ' => '100000',
        'FLUXFILES_RATE_LIMIT_WRITE' => '100000',
    ]);
    $proc = proc_open([PHP_BINARY, '-d', 'variables_order=EGPCS', '-d', 'display_errors=1', '-d', 'error_reporting=-1', '-S', $address, 'router.php'],
        [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, $core, $env);
    if (!is_resource($proc)) throw new RuntimeException('Could not start test server');
    try {
        for ($i = 0; $i < 50; $i++) {
            $socket = @stream_socket_client('tcp://' . $address, $errno, $errstr, .2);
            if ($socket) { fclose($socket); break; }
            usleep(100000);
        }
        $put = static function (array $fields): void {
            [$status, , $raw] = request('PUT', 'metadata', ['disk' => 'local', 'key' => 'photo.jpg'] + $fields);
            check($status === 200, "PUT status $status: " . substr($raw, 0, 300));
        };
        $expect = static function (array $expected): void {
            [, $json, $raw] = request('GET', 'metadata?disk=local&key=photo.jpg');
            foreach ($expected as $field => $value) {
                check(($json['data'][$field] ?? null) === $value, "$field: " . substr($raw, 0, 300));
            }
            // The search index must say the same as the record.
            [, $json, $raw] = request('GET', 'search?disk=local&q=photo');
            $row = $json['data'][0] ?? [];
            foreach ($expected as $field => $value) {
                check(($row[$field] ?? null) === $value, "search $field: " . substr($raw, 0, 300));
            }
        };
        $all = ['title' => 'T', 'alt_text' => 'A', 'caption' => 'C', 'tags' => 'x, y'];

        test("$backend: a partial PUT keeps the fields it does not send", function () use ($put, $expect, $all) {
            $put($all);
            $put(['title' => 'T2']);
            $expect(['title' => 'T2'] + $all);
            $put(['alt_text' => 'A2', 'tags' => null]);
            $expect(['title' => 'T2', 'alt_text' => 'A2'] + $all);
            $put([]);
            $expect(['title' => 'T2', 'alt_text' => 'A2'] + $all);
        });
        foreach (array_keys($all) as $field) {
            test("$backend: an empty string clears $field only", function () use ($put, $expect, $all, $field) {
                $put($all);
                $put([$field => '']);
                $expect(array_merge($all, [$field => '']));
            });
        }
    } finally {
        proc_terminate($proc); proc_close($proc);
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $file) $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        rmdir($root);
    }
}
echo "$passed passed, $failed failed\n";
exit($failed ? 1 : 0);
