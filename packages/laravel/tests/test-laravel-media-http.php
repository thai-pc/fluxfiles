<?php

/**
 * Real HTTP requests against the public media route: the package's own route
 * registration and controller, Illuminate's router and Symfony's file response,
 * served by `php -S` (this file is also the server's router script).
 *
 * Usage (after `composer install -d packages/laravel`):
 *   php packages/laravel/tests/test-laravel-media-http.php
 */

declare(strict_types=1);

// ── Server side ─────────────────────────────────────────────────────────────
if (PHP_SAPI === 'cli-server') {
    function storage_path(string $path = ''): string
    {
        return getenv('FXTEST_STORAGE') . ($path !== '' ? '/' . $path : '');
    }
    function config(string $key, mixed $default = null): mixed
    {
        return $key === 'fluxfiles.disks'
            ? ['local' => ['driver' => 'local', 'root' => null, 'url' => null]]
            : $default;
    }
    function abort(int $code): never
    {
        throw new \Symfony\Component\HttpKernel\Exception\HttpException($code);
    }

    require __DIR__ . '/../vendor/autoload.php';
    require __DIR__ . '/../src/LocalDisk.php';
    require __DIR__ . '/../src/Http/Controllers/PublicMediaController.php';

    $container = new \Illuminate\Container\Container();
    $router = new \Illuminate\Routing\Router(new \Illuminate\Events\Dispatcher($container), $container);
    $container->instance(\Illuminate\Routing\Contracts\CallableDispatcher::class, new \Illuminate\Routing\CallableDispatcher($container));
    $container->instance(\Illuminate\Routing\Contracts\ControllerDispatcher::class, new \Illuminate\Routing\ControllerDispatcher($container));
    \FluxFiles\Laravel\Http\Controllers\PublicMediaController::register($router);

    $request = \Illuminate\Http\Request::capture();
    $container->instance(\Illuminate\Http\Request::class, $request);
    try {
        $router->dispatch($request)->send();
    } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
        http_response_code($e->getStatusCode());
    }
    return true;
}

// ── Client side ─────────────────────────────────────────────────────────────
$green = "\033[32m"; $red = "\033[31m"; $reset = "\033[0m";
$passed = 0; $failed = 0;

function test(string $name, callable $fn): void
{
    global $passed, $failed, $green, $red, $reset;
    try { $fn(); echo "  {$green}PASS{$reset} {$name}\n"; $passed++; }
    catch (\Throwable $e) { echo "  {$red}FAIL{$reset} {$name}: {$e->getMessage()}\n"; $failed++; }
}
function assertEqual($e, $a, string $m = ''): void
{
    if ($e !== $a) throw new \RuntimeException($m . ' expected ' . json_encode($e) . ' got ' . json_encode($a));
}

/** @return array{0:int,1:array<string,string>,2:string} status, lower-cased headers, body */
function http(string $url, array $headers = [], string $method = 'GET'): array
{
    $ctx = stream_context_create(['http' => [
        'method' => $method, 'header' => implode("\r\n", $headers), 'ignore_errors' => true, 'timeout' => 5,
    ]]);
    $body = file_get_contents($url, false, $ctx);
    $lines = $http_response_header ?? [];
    $out = [];
    foreach (array_slice($lines, 1) as $line) {
        [$k, $v] = array_pad(explode(':', $line, 2), 2, '');
        $out[strtolower($k)] = trim($v);
    }
    return [(int) (explode(' ', $lines[0] ?? '  0')[1] ?? 0), $out, (string) $body];
}

$storage = sys_get_temp_dir() . '/ff-media-http-' . bin2hex(random_bytes(4));
$root = $storage . '/app/fluxfiles/uploads';
$files = [
    'a.txt' => 'hello world', 'photos/b c.txt' => 'spaced', 'page.html' => '<script>1</script>',
    'icon.svg' => '<svg xmlns="http://www.w3.org/2000/svg"/>', 'doc.pdf' => '%PDF-1.4',
    '_variants/a.webp' => 'webp', '_fluxfiles/audit.jsonl' => 'SECRET', '.htaccess' => 'guard',
];
foreach ($files as $name => $body) {
    @mkdir(dirname("$root/$name"), 0775, true);
    file_put_contents("$root/$name", $body);
}

$probe = stream_socket_server('tcp://127.0.0.1:0');
$port = (int) substr((string) strrchr(stream_socket_get_name($probe, false), ':'), 1);
fclose($probe);
$server = proc_open(
    [PHP_BINARY, '-S', "127.0.0.1:{$port}", __FILE__],
    [1 => ['file', '/dev/null', 'w'], 2 => ['file', "$storage/server.log", 'w']],
    $pipes,
    __DIR__,
    getenv() + ['FXTEST_STORAGE' => $storage]
);
for ($i = 0; $i < 100 && !($c = @fsockopen('127.0.0.1', $port)); $i++) {
    usleep(50000);
}
$base = "http://127.0.0.1:{$port}/fluxfiles-media";

test('a file is served with its type, nosniff, a sandbox and revalidation', function () use ($base) {
    [$status, $h, $body] = http("$base/a.txt");
    assertEqual(200, $status);
    assertEqual('hello world', $body);
    assertEqual(true, str_starts_with($h['content-type'] ?? '', 'text/plain'), 'content-type');
    assertEqual('nosniff', $h['x-content-type-options'] ?? null, 'nosniff');
    assertEqual('sandbox', $h['content-security-policy'] ?? null, 'csp');
    assertEqual('no-cache, public', $h['cache-control'] ?? null, 'cache-control');
    assertEqual(false, isset($h['content-disposition']), 'inline');
    assertEqual(false, isset($h['set-cookie']), 'no session');
});

test('nested names, variants and HEAD work', function () use ($base) {
    assertEqual('spaced', http("$base/photos/b%20c.txt")[2]);
    assertEqual(200, http("$base/_variants/a.webp")[0]);
    [$status, , $body] = http("$base/a.txt", [], 'HEAD');
    assertEqual([200, ''], [$status, $body]);
});

test('Range answers 206 and a matching If-Modified-Since 304', function () use ($base) {
    [$status, $h, $body] = http("$base/a.txt", ['Range: bytes=0-4']);
    assertEqual([206, 'hello', 'bytes 0-4/11'], [$status, $body, $h['content-range'] ?? null]);
    [, $h] = http("$base/a.txt");
    assertEqual(304, http("$base/a.txt", ['If-Modified-Since: ' . $h['last-modified']])[0]);
});

test('active documents are downloads; a PDF is not sandboxed', function () use ($base) {
    foreach (['page.html', 'icon.svg'] as $name) {
        [$status, $h] = http("$base/$name");
        assertEqual([200, 'attachment', 'sandbox'], [$status, $h['content-disposition'] ?? null, $h['content-security-policy'] ?? null], $name);
    }
    [$status, $h] = http("$base/doc.pdf");
    assertEqual([200, false, 'nosniff'], [$status, isset($h['content-security-policy']), $h['x-content-type-options'] ?? null]);
});

test('bookkeeping, dotfiles, traversal and other spellings answer 404', function () use ($base) {
    foreach ([
        '_fluxfiles/audit.jsonl', '_FluxFiles/audit.jsonl', '_fluxfile%C5%BF/audit.jsonl', '_flux%EF%AC%81les/audit.jsonl',
        '_%EF%AC%82uxfiles/audit.jsonl', '%5Ffluxfiles/audit.jsonl', 'photos/..%2F_fluxfiles/audit.jsonl',
        '.htaccess', '%2e%2e/%2e%2e/a.txt', 'photos%5C..%5C_fluxfiles/audit.jsonl', 'missing.txt', 'photos',
    ] as $path) {
        [$status, , $body] = http("$base/$path");
        assertEqual(404, $status, $path);
        assertEqual(false, str_contains($body, 'SECRET'), $path);
    }
});

proc_terminate($server);
proc_close($server);
$it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($storage, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
foreach ($it as $entry) {
    $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
}
rmdir($storage);

echo "\n  Total: " . ($passed + $failed) . "  Passed: {$passed}  Failed: {$failed}\n";
exit($failed === 0 ? 0 : 1);
