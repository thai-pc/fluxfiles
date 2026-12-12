<?php

/**
 * End-to-end HTTP test of the level-2 webhook path in index.php (module contract 4b-2).
 * A stub `webhooks` module that implements WebhookEvents (and has NO by-name dispatch()) is
 * registered by a tiny router wrapper, with an allow-all licence resolver, so the whole
 * thing runs in CI without the private module or a signing key. It proves:
 *
 *   - index.php hands the module a WORKING ModuleHost (claims, raw server secret, a usable
 *     filesystem, path validation): dropping the host arguments from the
 *     FileManagerFactory::webhookDispatcher() call there leaves the module un-called;
 *   - the event fires for a real upload, with the event name and context core builds;
 *   - a module that throws never breaks the request: still HTTP 200 with ONE JSON body.
 *
 * Usage: php tests/e2e/test-webhook-events-http.php   (requires the curl extension)
 */

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use FluxFiles\JwtCompat;

if (!extension_loaded('curl')) { echo "SKIP: curl required\n"; exit(0); }

$core = realpath(__DIR__ . '/../..');
$prefix = 'whev-' . bin2hex(random_bytes(6));
$uploadDir = $core . '/storage/uploads/' . $prefix;
mkdir($uploadDir, 0777, true);
$secret = str_repeat('whev-secret-', 4);
$work = sys_get_temp_dir() . '/ff-whev-' . bin2hex(random_bytes(4));
mkdir($work, 0700, true);
$logFile = $work . '/events.jsonl';
$boot = $work . '/boot.php';
file_put_contents($boot, <<<'PHP'
<?php
declare(strict_types=1);
require getenv('FF_CORE') . '/vendor/autoload.php';

final class StubWebhooks implements \FluxFiles\VersionedModuleInterface, \FluxFiles\Module\WebhookEvents
{
    public static function id(): string { return 'webhooks'; }
    public static function claim(): string { return 'allow_webhooks'; }
    public static function coreApi(): int { return \FluxFiles\ModuleHost::API; }
    public function dispatchWithHost(\FluxFiles\ModuleHost $host, string $event, array $context): void
    {
        $key = $host->validateUserPath('probe.txt', 'local');
        file_put_contents((string) getenv('FF_LOG'), json_encode([
            'event' => $event, 'context' => $context,
            'user' => $host->claims()->userId,
            'secret_ok' => $host->streamSecret() === getenv('FLUXFILES_SECRET'),
            'fs_ok' => $host->filesystem('local') instanceof \League\Flysystem\FilesystemOperator,
            'key' => $key,
        ]) . "\n", FILE_APPEND);
        if (str_starts_with((string) ($context['name'] ?? ''), 'boom')) {
            throw new \RuntimeException('stub endpoint exploded');
        }
    }
}
final class AllowAll implements \FluxFiles\LicenseCheckInterface
{
    public function licensed(string $module): bool { return true; }
    public function status(): string { return 'active'; }
    public function info(): array { return ['edition' => 'enterprise', 'status' => 'active', 'modules' => []]; }
}
\FluxFiles\ModuleRegistry::register('webhooks', StubWebhooks::class);
\FluxFiles\ModuleRegistry::setLicenseResolver(static fn () => new AllowAll());
return require getenv('FF_CORE') . '/router.php';
PHP);

$probe = stream_socket_server('tcp://127.0.0.1:0');
$address = stream_socket_get_name($probe, false); fclose($probe);
$base = 'http://' . $address;
$env = array_merge(getenv(), [
    'FLUXFILES_SECRET' => $secret, 'FF_CORE' => $core, 'FF_LOG' => $logFile,
    'FLUXFILES_RATE_LIMIT_READ' => '100000', 'FLUXFILES_RATE_LIMIT_WRITE' => '100000',
]);
$proc = proc_open([PHP_BINARY, '-d', 'variables_order=EGPCS', '-S', $address, $boot],
    [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, $core, $env);
if (!is_resource($proc)) { fwrite(STDERR, "could not start server\n"); exit(1); }
for ($i = 0; $i < 50; $i++) { $c = @fsockopen('127.0.0.1', (int) explode(':', $address)[1]); if ($c) { fclose($c); break; } usleep(100000); }

function token(string $user): string {
    global $prefix, $secret;
    return JwtCompat::encode([
        'sub' => $user, 'iat' => time(), 'exp' => time() + 300,
        'perms' => ['read', 'write', 'delete'], 'disks' => ['local'], 'prefix' => $prefix,
        'allow_webhooks' => true, 'webhook_url' => 'https://example.com/hook',
    ], $secret);
}
/** @return array{0:int,1:string} */
function upload(string $tok, string $name, string $bytes): array {
    global $base;
    $tmp = tempnam(sys_get_temp_dir(), 'ffwh'); file_put_contents($tmp, $bytes);
    $ch = curl_init($base . '/api/fm/upload');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $tok],
        CURLOPT_POSTFIELDS => ['disk' => 'local', 'path' => '', 'file' => new CURLFile($tmp, 'text/plain', $name)]]);
    $body = (string) curl_exec($ch); $st = curl_getinfo($ch, CURLINFO_RESPONSE_CODE); @unlink($tmp);
    return [$st, $body];
}
function events(): array {
    global $logFile;
    return is_file($logFile) ? array_map(fn ($l) => json_decode($l, true), array_filter(explode("\n", (string) file_get_contents($logFile)))) : [];
}
function check(bool $ok, string $m): void { if (!$ok) { throw new RuntimeException($m); } }
$passed = 0; $failed = 0;
function test(string $name, callable $fn): void {
    global $passed, $failed;
    try { $fn(); $passed++; echo "  PASS $name\n"; } catch (Throwable $e) { $failed++; echo "  FAIL $name: {$e->getMessage()}\n"; }
}

echo "\n== Level-2 webhook events over HTTP (e2e) ==\n\n";
try {
    test('an upload reaches the level-2 module with a working ModuleHost (claims, raw secret, filesystem, path validation)', function () use ($secret, $prefix) {
        [$st, $body] = upload(token('whev-user'), 'ok.txt', 'hello');
        check($st === 200, "upload {$st}: {$body}");
        $ev = events();
        check(count($ev) === 1, 'expected 1 event, got ' . count($ev) . ' (the host arguments never reached webhookDispatcher()?)');
        check($ev[0]['event'] === 'upload', 'event ' . json_encode($ev[0]));
        check($ev[0]['user'] === 'whev-user', 'host carries the request claims');
        check($ev[0]['secret_ok'] === true, 'the host carries the raw server secret');
        check($ev[0]['fs_ok'] === true, 'the host filesystem works');
        check(str_contains((string) $ev[0]['key'], $prefix), 'validateUserPath is scoped by the token prefix: ' . $ev[0]['key']);
        check(($ev[0]['context']['name'] ?? '') === 'ok.txt', 'context ' . json_encode($ev[0]['context']));
    });
    test('a module that throws after a successful write still answers 200 with ONE well-formed JSON body', function () use ($uploadDir) {
        [$st, $body] = upload(token('whev-user'), 'boom.txt', 'x');
        check($st === 200, "status {$st}: {$body}");
        $j = json_decode($body, true);
        check(is_array($j) && ($j['error'] ?? null) === null, 'one JSON document, no error: ' . $body);
        check(is_file($uploadDir . '/boom.txt'), 'the write stands');
        check(count(events()) === 2, 'dispatched once, never retried');
    });
} finally {
    proc_terminate($proc); proc_close($proc);
    exec('rm -rf ' . escapeshellarg($uploadDir) . ' ' . escapeshellarg($work));
}
echo "\n  {$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
