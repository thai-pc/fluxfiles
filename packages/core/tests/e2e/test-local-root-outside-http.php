<?php

declare(strict_types=1);

/**
 * A `local` disk whose root lives OUTSIDE the package (what a Composer install must do,
 * see VendorStorageGuard): router.php serves the file URLs the API returns from the
 * configured FLUXFILES_LOCAL_ROOT, still denies `_fluxfiles/`, and serves nothing
 * statically for a private disk. Then a fake Composer layout (core copied to
 * <project>/vendor/fluxfiles/fluxfiles) proves `fluxfiles serve` and the API refuse to
 * run while the data would land inside vendor/, and run once it is moved out.
 *
 * Self-booting (own `php -S` on ephemeral ports); needs curl.
 */

require_once __DIR__ . '/../../vendor/autoload.php';

use FluxFiles\JwtCompat;

if (!extension_loaded('curl')) {
    echo "SKIP: curl required\n"; exit(0);
}
$core = realpath(__DIR__ . '/../..');
$secret = bin2hex(random_bytes(32));
$tmp = (string) realpath(sys_get_temp_dir()) . '/ff-localroot-' . bin2hex(random_bytes(4));
$dataRoot = $tmp . '/data/uploads';
$stateDir = $tmp . '/data/state';
mkdir($dataRoot, 0777, true);
mkdir($stateDir, 0777, true);

function rrm(string $d): void
{
    if (is_link($d) || is_file($d)) { @unlink($d); return; }
    foreach (array_diff(scandir($d) ?: [], ['.', '..']) as $f) { rrm("$d/$f"); }
    @rmdir($d);
}
/** Start `php -S` with $env on a free port in $docroot; returns [proc, base URL]. */
function boot(string $docroot, array $env): array
{
    $probe = stream_socket_server('tcp://127.0.0.1:0');
    $address = stream_socket_get_name($probe, false); fclose($probe);
    $proc = proc_open([PHP_BINARY, '-d', 'variables_order=EGPCS', '-S', $address, 'router.php'],
        [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, $docroot, $env);
    if (!is_resource($proc)) { throw new RuntimeException('Could not start test server'); }
    for ($i = 0; $i < 50; $i++) {
        $socket = @stream_socket_client('tcp://' . $address, $errno, $errstr, .2);
        if ($socket) { fclose($socket); break; }
        usleep(100000);
    }
    return [$proc, 'http://' . $address];
}
function stop($proc): void { proc_terminate($proc); proc_close($proc); }
/** @return array{0:int,1:string,2:array<string,string>} status, body, lower-cased headers */
function http(string $url, array $opts = []): array
{
    $headers = [];
    $ch = curl_init($url);
    curl_setopt_array($ch, $opts + [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10,
        CURLOPT_HEADERFUNCTION => static function ($ch, $line) use (&$headers) {
            $p = strpos($line, ':');
            if ($p !== false) { $headers[strtolower(trim(substr($line, 0, $p)))] = trim(substr($line, $p + 1)); }
            return strlen($line);
        }]);
    $body = (string) curl_exec($ch);
    return [curl_getinfo($ch, CURLINFO_RESPONSE_CODE), $body, $headers];
}
function token(string $secret, string $prefix): string
{
    return JwtCompat::encode(['sub' => 'u1', 'iat' => time(), 'exp' => time() + 300,
        'perms' => ['read', 'write', 'delete'], 'disks' => ['local'], 'prefix' => $prefix], $secret);
}
function check(bool $ok, string $message): void { if (!$ok) { throw new RuntimeException($message); } }
$passed = 0; $failed = 0;
function test(string $name, callable $fn): void
{
    global $passed, $failed;
    try { $fn(); $passed++; echo "PASS $name\n"; }
    catch (Throwable $e) { $failed++; echo "FAIL $name: {$e->getMessage()}\n"; }
}

$baseEnv = array_merge(getenv(), [
    'FLUXFILES_SECRET' => $secret,
    'FLUXFILES_STORAGE_PATH' => $stateDir,
    'FLUXFILES_LOCAL_ROOT' => $dataRoot,
    'FLUXFILES_RATE_LIMIT_READ' => '100000',
    'FLUXFILES_RATE_LIMIT_WRITE' => '100000',
]);
$procs = [];
try {
    // ── 1. monorepo core, local root outside the package ──
    [$proc, $base] = boot($core, $baseEnv);
    $procs[] = $proc;
    $prefix = 'outside-' . bin2hex(random_bytes(4));
    $upload = $tmp . '/hello.txt';
    file_put_contents($upload, 'hello from outside the package');
    $url = null;

    test('upload lands in FLUXFILES_LOCAL_ROOT, not the package storage/uploads', function () use ($base, $secret, $prefix, $upload, $dataRoot, $core, &$url) {
        [$st, $body] = http($base . '/api/fm/upload', [CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . token($secret, $prefix)],
            CURLOPT_POSTFIELDS => ['disk' => 'local', 'path' => '', 'file' => new CURLFile($upload, 'text/plain', 'hello.txt')]]);
        $json = json_decode($body, true);
        check($st === 200, "upload status $st: $body");
        $url = (string) ($json['data']['url'] ?? '');
        check($url !== '', 'no url in the upload answer: ' . $body);
        check(is_file("$dataRoot/$prefix/hello.txt"), 'file not in the configured root');
        check(!file_exists("$core/storage/uploads/$prefix"), 'file went to the package storage/uploads');
    });

    test('GET the returned URL → 200 with the upload headers (B2)', function () use ($base, &$url) {
        $path = (string) parse_url((string) $url, PHP_URL_PATH);
        check(str_starts_with($path, '/storage/uploads/'), 'unexpected url ' . $url);
        [$st, $body, $h] = http($base . $path);
        check($st === 200, "status $st");
        check($body === 'hello from outside the package', 'wrong bytes');
        check(($h['x-content-type-options'] ?? '') === 'nosniff', 'nosniff missing');
        check(($h['content-security-policy'] ?? '') === 'sandbox', 'CSP sandbox missing');
    });

    test('_fluxfiles/ under the configured root is denied (any depth, any case)', function () use ($base, $dataRoot, $prefix) {
        // The upload wrote the bookkeeping; plant a file to be sure there is something to leak.
        @mkdir("$dataRoot/_fluxfiles", 0777, true);
        file_put_contents("$dataRoot/_fluxfiles/probe.json", '{"secret":1}');
        foreach (['/storage/uploads/_fluxfiles/probe.json', '/storage/uploads/_FLUXFILES/probe.json',
                  '/storage/uploads/%5ffluxfiles/probe.json', "/storage/uploads/$prefix/_fluxfiles/index.json"] as $p) {
            [$st, $body] = http($base . $p);
            check(in_array($st, [403, 404], true), "$p status $st");
            check(strpos($body, 'secret') === false, "$p leaked");
        }
    });

    test('a symlink inside the root pointing at _fluxfiles/ is denied too', function () use ($base, $dataRoot) {
        if (!@symlink("$dataRoot/_fluxfiles", "$dataRoot/innocent")) {
            return; // no symlink support (Windows without privilege)
        }
        [$st, $body] = http($base . '/storage/uploads/innocent/probe.json');
        check(in_array($st, [403, 404], true), "status $st");
        check(strpos($body, 'secret') === false, 'leaked through a symlink');
    });

    test('traversal and a PHP file under the root are never executed or escaped', function () use ($base, $dataRoot) {
        file_put_contents("$dataRoot/x.php", "<?php echo 'EXECUTED';");
        [$st, $body] = http($base . '/storage/uploads/x.php');
        check($st !== 200 || str_starts_with($body, '<?php'), 'php executed'); // served as text at most
        [$st] = http($base . '/storage/uploads/../../.env');
        check(in_array($st, [400, 403, 404], true), "traversal status $st");
    });

    test('dotfiles and script sources under the root are refused (as in the asset trees)', function () use ($base, $dataRoot) {
        mkdir("$dataRoot/sub/.hid", 0777, true);
        file_put_contents("$dataRoot/.env", 'FLUXFILES_SECRET=leak');
        file_put_contents("$dataRoot/.htaccess", 'Require all denied');
        file_put_contents("$dataRoot/sub/y.php", '<?php // source-leak');
        file_put_contents("$dataRoot/sub/y.phtml", 'source-leak');
        file_put_contents("$dataRoot/sub/.hid/ok.txt", 'source-leak');
        file_put_contents("$dataRoot/sub/run.sh", 'source-leak');
        foreach (['/.env', '/.htaccess', '/sub/y.php', '/sub/y.phtml', '/sub/.hid/ok.txt', '/sub/run.sh', '/%2eenv'] as $p) {
            [$st, $body] = http($base . '/storage/uploads' . $p);
            check(in_array($st, [403, 404], true), "$p status $st");
            check(strpos($body, 'leak') === false, "$p leaked");
        }
    });

    stop(array_pop($procs));

    // ── 1b. a root that contains the state dir is never served ──
    [$proc, $base] = boot($core, ['FLUXFILES_LOCAL_ROOT' => "$tmp/data", 'FLUXFILES_STORAGE_PATH' => $stateDir] + $baseEnv);
    $procs[] = $proc;
    test('a root containing the state dir is not served (locks, licence key)', function () use ($base, $stateDir, $tmp) {
        mkdir("$stateDir/locks", 0777, true);
        file_put_contents("$stateDir/locks/k.lock", 'state-leak');
        mkdir("$stateDir/license", 0777, true);
        file_put_contents("$stateDir/license/key.json", 'state-leak');
        file_put_contents("$tmp/data/plain.txt", 'state-leak');
        foreach (['/storage/uploads/state/locks/k.lock', '/storage/uploads/state/license/key.json', '/storage/uploads/plain.txt'] as $p) {
            [$st, $body] = http($base . $p);
            check(in_array($st, [403, 404], true), "$p status $st");
            check(strpos($body, 'state-leak') === false, "$p leaked");
        }
    });
    stop(array_pop($procs));

    // ── 2. the same root marked private: nothing is served statically ──
    [$proc, $base] = boot($core, ['FLUXFILES_LOCAL_PRIVATE' => 'true'] + $baseEnv);
    $procs[] = $proc;
    test('FLUXFILES_LOCAL_PRIVATE=true: the static URL is not served', function () use ($base, $prefix) {
        [$st, $body] = http($base . "/storage/uploads/$prefix/hello.txt");
        check(in_array($st, [403, 404], true), "status $st");
        check(strpos($body, 'hello from outside') === false, 'private file served statically');
    });
    stop(array_pop($procs));

    // ── 3. a custom FLUXFILES_LOCAL_URL is served from the root; reserved trees are not shadowed ──
    [$proc, $base] = boot($core, ['FLUXFILES_LOCAL_URL' => '/files'] + $baseEnv);
    $procs[] = $proc;
    test('FLUXFILES_LOCAL_URL=/files serves the root there', function () use ($base, $prefix) {
        [$st, $body] = http($base . "/files/$prefix/hello.txt");
        check($st === 200 && $body === 'hello from outside the package', "status $st");
        [$st] = http($base . '/files/_fluxfiles/probe.json');
        check(in_array($st, [403, 404], true), "_fluxfiles status $st");
    });
    stop(array_pop($procs));
    [$proc, $base] = boot($core, ['FLUXFILES_LOCAL_URL' => '/assets'] + $baseEnv);
    $procs[] = $proc;
    test('a local URL on /assets cannot shadow the UI assets', function () use ($base, $prefix) {
        [$st] = http($base . "/assets/$prefix/hello.txt");
        check($st === 404, "status $st");
        [$st] = http($base . '/assets/fm.js');
        check($st === 200, "fm.js status $st");
    });
    stop(array_pop($procs));

    // ── 4. fake Composer layout: core at <project>/vendor/fluxfiles/fluxfiles ──
    $project = $tmp . '/project';
    $vendor = $project . '/vendor';
    $pkg = $vendor . '/fluxfiles/fluxfiles';
    mkdir($pkg . '/storage/uploads', 0777, true);
    mkdir($vendor . '/composer', 0777, true);
    // Code that locates the package from its own __DIR__ (api/, bin/, config/disks.php) must
    // be a real copy: PHP resolves symlinks in __DIR__. Read-only trees can be symlinks.
    $copy = static function (string $from, string $to) use (&$copy): void {
        mkdir($to, 0777, true);
        foreach (array_diff(scandir($from) ?: [], ['.', '..']) as $f) {
            is_dir("$from/$f") ? $copy("$from/$f", "$to/$f") : copy("$from/$f", "$to/$f");
        }
    };
    foreach (['api', 'bin', 'config'] as $dir) {
        $copy("$core/$dir", "$pkg/$dir");
    }
    foreach (['lang', 'public', 'assets', 'db'] as $dir) {
        symlink("$core/$dir", "$pkg/$dir");
    }
    foreach (['router.php', 'autoload.php', 'modules-autoload.php', 'embed.php'] as $f) {
        copy("$core/$f", "$pkg/$f");
    }
    // The host autoloader: FluxFiles\ from the copied package first, everything else from core's vendor.
    // Registered after (and prepended over) Composer's own loader, which prepends itself.
    file_put_contents("$vendor/autoload.php", '<?php
require ' . var_export($core . '/vendor/autoload.php', true) . ';
spl_autoload_register(static function (string $c): void {
    if (str_starts_with($c, "FluxFiles\\\\")) {
        $f = __DIR__ . "/fluxfiles/fluxfiles/api/" . str_replace("\\\\", "/", substr($c, 10)) . ".php";
        if (is_file($f)) { require $f; }
    }
}, true, true);
');

    $vendorEnv = $baseEnv;
    unset($vendorEnv['FLUXFILES_STORAGE_PATH'], $vendorEnv['FLUXFILES_LOCAL_ROOT']);

    test('Composer layout, defaults: `fluxfiles serve` refuses and names the env vars', function () use ($pkg, $project, $vendorEnv) {
        $p = proc_open([PHP_BINARY, "$pkg/bin/fluxfiles", 'serve', '--host=256.0.0.1', '--port=1'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $project, $vendorEnv);
        $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        $code = proc_close($p);
        check($code === 1, "exit $code: $out");
        check(str_contains($out, 'FLUXFILES_STORAGE_PATH') && str_contains($out, 'FLUXFILES_LOCAL_ROOT') && str_contains($out, 'outside vendor/'), $out);
    });

    test('Composer layout, defaults: `fluxfiles doctor` refuses too', function () use ($pkg, $project, $vendorEnv) {
        $p = proc_open([PHP_BINARY, "$pkg/bin/fluxfiles", 'doctor'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $project, $vendorEnv);
        $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        $code = proc_close($p);
        check($code === 1 && str_contains($out, 'outside vendor/'), "exit $code: $out");
    });

    [$proc, $base] = boot($pkg, $vendorEnv);
    $procs[] = $proc;
    test('Composer layout, defaults: the API answers 500 storage_inside_vendor, no path leaked', function () use ($base, $secret, $pkg) {
        [$st, $body] = http($base . '/api/fm/list?disk=local&path=', [CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . token($secret, 'p')]]);
        $json = json_decode($body, true);
        check($st === 500 && ($json['error_code'] ?? '') === 'storage_inside_vendor', "status $st: $body");
        check(strpos($body, $pkg) === false, 'path leaked');
        [$st] = http($base . '/public/');
        check($st === 200, "the UI page still loads (to show the translated error), got $st");
    });
    stop(array_pop($procs));

    [$proc, $base] = boot($pkg, $baseEnv);
    $procs[] = $proc;
    test('Composer layout, data outside vendor/: the API works and the file URL is served', function () use ($base, $secret, $prefix) {
        [$st, $body] = http($base . '/api/fm/list?disk=local&path=', [CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . token($secret, $prefix)]]);
        check($st === 200, "list status $st: $body");
        [$st, $body] = http($base . "/storage/uploads/$prefix/hello.txt");
        check($st === 200 && $body === 'hello from outside the package', "file status $st");
    });
    stop(array_pop($procs));
} finally {
    foreach ($procs as $p) { stop($p); }
    rrm($tmp);
}
echo "$passed passed, $failed failed\n";
exit($failed ? 1 : 0);
