<?php

/**
 * RequestLicense: one licence resolution (one Ed25519 verify) per request, as an instance on
 * the request's object graph (CLAIM-REGISTRY-DESIGN section 5). Counts the real verifies,
 * proves two requests in one process never share a licence (the long-lived-host case: php -S,
 * Octane, RoadRunner), that a clock crossing expiry is seen by the NEXT request, and that no
 * gate in core calls the uncached resolver any more.
 *
 * Usage: php tests/unit/test-request-license.php
 */

declare(strict_types=1);

namespace FluxFiles {
    /** Counts every real Ed25519 verification (an unqualified call in FluxFiles\ resolves here first). */
    final class VerifyCounter { public static int $n = 0; }
    function sodium_crypto_sign_verify_detached(string $sig, string $msg, string $pub): bool
    {
        VerifyCounter::$n++;
        return \sodium_crypto_sign_verify_detached($sig, $msg, $pub);
    }
}

namespace {

define('FLUXFILES_TESTING', true);

require_once __DIR__ . '/../../vendor/autoload.php';

use FluxFiles\ApiException;
use FluxFiles\Claims;
use FluxFiles\DiskManager;
use FluxFiles\FileManager;
use FluxFiles\FileManagerFactory;
use FluxFiles\Http\Handlers\RouteContext;
use FluxFiles\LicenseCheckInterface;
use FluxFiles\LicenseManager;
use FluxFiles\ModuleInterface;
use FluxFiles\ModuleRegistry;
use FluxFiles\NoLicense;
use FluxFiles\RequestLicense;
use FluxFiles\VerifyCounter;

$green = "\033[32m"; $red = "\033[31m"; $cyan = "\033[36m"; $reset = "\033[0m";
$passed = 0; $failed = 0;
function test(string $n, callable $f): void {
    global $passed, $failed, $green, $red, $reset;
    try { $f(); echo "  {$green}PASS{$reset} {$n}\n"; $passed++; }
    catch (\Throwable $e) { echo "  {$red}FAIL{$reset} {$n}: {$e->getMessage()}\n"; $failed++; }
}
function assertTrue($c, string $m = ''): void { if (!$c) throw new \RuntimeException($m ?: 'expected true'); }
function assertEqual($e, $a, string $m = ''): void { if ($e !== $a) throw new \RuntimeException(($m ? $m . ': ' : '') . 'expected ' . json_encode($e) . ' got ' . json_encode($a)); }

$b64 = static fn (string $s): string => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
$kp = sodium_crypto_sign_keypair();
$SEC = sodium_crypto_sign_secretkey($kp);
LicenseManager::overridePublicKeys(['k1' => base64_encode(sodium_crypto_sign_publickey($kp))]);
$mint = static function (array $over = []) use ($b64, $SEC): string {
    $p = array_merge(['customer' => 'acme', 'edition' => 'pro', 'modules' => ['virus', 'dlp'], 'issued' => time() - 100, 'expires' => time() + 86400, 'grace' => 0,
        'jti' => bin2hex(random_bytes(12)), 'enforcement' => 'subscription'], $over);
    $h = $b64((string) json_encode(['alg' => 'Ed25519', 'kid' => 'k1']));
    $pl = $b64((string) json_encode($p));
    return $h . '.' . $pl . '.' . $b64(sodium_crypto_sign_detached($h . '.' . $pl, $SEC));
};

final class ScanModule implements ModuleInterface {
    public static function id(): string { return 'virus'; }
    public static function claim(): string { return 'allow_virus_scan'; }
    public function scanPath(string $p): array { return ['clean' => true]; }
}
final class DlpFake implements ModuleInterface {
    public static function id(): string { return 'dlp'; }
    public static function claim(): string { return 'allow_dlp_scan'; }
    public function scanPath(string $p, $e = null, $m = null): array { return ['clean' => true]; }
}
final class Counting implements LicenseCheckInterface {
    public function __construct(public int $calls = 0) {}
    public function licensed(string $module): bool { return true; }
    public function status(): string { return 'active'; }
    public function info(): array { return ['edition' => 'x', 'status' => 'active', 'modules' => []]; }
}

echo "\n{$cyan}══ RequestLicense ══{$reset}\n\n";

$savedKey = $_ENV['FLUXFILES_LICENSE_KEY'] ?? null;
$savedFile = $_ENV['FLUXFILES_LICENSE_FILE'] ?? null;
$dir = sys_get_temp_dir() . '/ff-reqlic-' . bin2hex(random_bytes(4));
mkdir($dir);
$_ENV['FLUXFILES_LICENSE_FILE'] = $dir . '/none.json';
$_ENV['FLUXFILES_LICENSE_KEY'] = $mint();
ModuleRegistry::setLicenseResolver(null);

test('get() is the same object every time and verifies once', function () {
    $rl = new RequestLicense();
    VerifyCounter::$n = 0;
    $a = $rl->get();
    for ($i = 0; $i < 25; $i++) { assertTrue($rl->get() === $a); }
    assertEqual(1, VerifyCounter::$n, 'Ed25519 verifications');
    assertTrue($a instanceof LicenseManager && $a->licensed('virus'));
});

test('no get() → no resolution (lazy: a plain read pays nothing)', function () {
    VerifyCounter::$n = 0;
    new RequestLicense();
    assertEqual(0, VerifyCounter::$n);
});

test('ModuleRegistry::license() stays uncached (one verify per call)', function () {
    VerifyCounter::$n = 0;
    ModuleRegistry::license(); ModuleRegistry::license();
    assertEqual(2, VerifyCounter::$n);
});

test('a fixed licence is returned as is and never resolved', function () {
    $fixed = new Counting();
    VerifyCounter::$n = 0;
    assertTrue((new RequestLicense($fixed))->get() === $fixed);
    assertEqual(0, VerifyCounter::$n);
});

test('the scanner closures of ONE wire() share one verify across 50 scanned files (was 2 + 2N)', function () use ($dir, $mint) {
    ModuleRegistry::register('virus', ScanModule::class);
    ModuleRegistry::register('dlp', DlpFake::class);
    try {
        $dm = new DiskManager(['local' => ['driver' => 'local', 'root' => $dir]]);
        $claims = Claims::fromJwtPayload((object) ['sub' => 'u', 'allow_virus_scan' => true, 'allow_dlp_scan' => true], 'secret');
        $fm = new FileManager($dm, $claims, new \FluxFiles\StorageMetadataHandler($dm));
        $rl = new RequestLicense();
        FileManagerFactory::wire($fm, $claims, $dm, new \FluxFiles\StorageMetadataHandler($dm), 'secret', null, $rl);
        $ctx = (new \ReflectionClass($fm))->getProperty('ctx');
        $ctx->setAccessible(true);
        $c = $ctx->getValue($fm);
        VerifyCounter::$n = 0;
        for ($i = 0; $i < 50; $i++) {
            assertEqual(['clean' => true], ($c->virusScanner)('/x'));
            assertEqual(['clean' => true], ($c->dlpScanner)('/x', 'a.txt'));
        }
        assertEqual(1, VerifyCounter::$n, 'one verify for 100 gate checks');
    } finally {
        ModuleRegistry::reset();
    }
});

test('wire() / webhookDispatcher() / wireForPublic() without the new argument still work (adapter floor)', function () use ($dir) {
    $dm = new DiskManager(['local' => ['driver' => 'local', 'root' => $dir]]);
    $claims = Claims::fromJwtPayload((object) ['sub' => 'u'], 'secret');
    $meta = new \FluxFiles\StorageMetadataHandler($dm);
    $fm = FileManagerFactory::wire(new FileManager($dm, $claims, $meta), $claims, $dm, $meta, 'secret');
    assertTrue($fm instanceof FileManager);
    assertEqual(null, FileManagerFactory::webhookDispatcher($claims, 'secret'));
    assertTrue(FileManagerFactory::wireForPublic($claims, $dm, $meta, 'secret') instanceof FileManager);
});

test('two requests in one process get distinct licences: a resolver swapped between them is seen', function () {
    $first = new RequestLicense();
    ModuleRegistry::setLicenseResolver(fn () => new Counting());
    try {
        $second = new RequestLicense();
        assertTrue($second->get() instanceof Counting);
        ModuleRegistry::setLicenseResolver(fn () => new NoLicense());
        // $second keeps its licence: a change in the middle of a request is not seen (documented)
        assertTrue($second->get() instanceof Counting);
        $third = new RequestLicense();
        assertTrue($third->get() instanceof NoLicense);
        assertTrue($first !== $second && $second !== $third);
    } finally {
        ModuleRegistry::setLicenseResolver(null);
    }
});

test('a resolver consulted once per request, however many gates ask', function () {
    $calls = 0;
    ModuleRegistry::setLicenseResolver(function () use (&$calls) { $calls++; return new Counting(); });
    try {
        $rl = new RequestLicense();
        for ($i = 0; $i < 40; $i++) { $rl->get(); }
        assertEqual(1, $calls);
        (new RequestLicense())->get();
        assertEqual(2, $calls, 'the next request resolves again');
    } finally {
        ModuleRegistry::setLicenseResolver(null);
    }
});

test('a throwing resolver: NoLicense for that request only; the next request recovers', function () {
    $fail = true;
    \FluxFiles\Log::setSink(function (string $m): void {});
    ModuleRegistry::setLicenseResolver(function () use (&$fail) { if ($fail) { throw new \RuntimeException('gone'); } return new Counting(); });
    try {
        $a = new RequestLicense();
        assertTrue($a->get() instanceof NoLicense);
        $fail = false;
        assertTrue($a->get() instanceof NoLicense, 'same request: still the fail-closed licence');
        assertTrue((new RequestLicense())->get() instanceof Counting, 'next request: working licence');
    } finally {
        \FluxFiles\Log::setSink(null);
        ModuleRegistry::setLicenseResolver(null);
    }
});

test('worker mode: the clock crossing expiry is seen by the NEXT request in the same process', function () use ($mint) {
    $now = 1_000_000;
    $key = $mint(['issued' => 900_000, 'expires' => 1_000_100, 'grace' => 0]);
    ModuleRegistry::register('virus', ScanModule::class);
    ModuleRegistry::setLicenseResolver(function () use ($key, &$now) { return new LicenseManager($key, null, $now); });
    try {
        $r1 = new RequestLicense();
        assertEqual('active', $r1->get()->status());
        assertTrue($r1->get()->licensed('virus'));
        $now = 1_000_500;   // the worker lives on; the licence has expired
        $r2 = new RequestLicense();
        assertEqual('expired', $r2->get()->status(), 'a new request never serves the old verdict');
        assertEqual(false, $r2->get()->licensed('virus'));
        try { ModuleRegistry::requireServer('virus', $r2->get()); throw new \RuntimeException('no throw'); }
        catch (ApiException $e) { assertEqual(402, $e->getHttpCode()); }
        // an in-flight request keeps the clock it started with (LicenseManager freezes now): that is its lifetime
        assertEqual('active', $r1->get()->status());
    } finally {
        ModuleRegistry::reset();
    }
});

test('RouteContext carries one RequestLicense: given or its own', function () {
    $rc = (new \ReflectionClass(RouteContext::class));
    $p = $rc->getProperty('license');
    assertEqual(RequestLicense::class, (string) $p->getType());
    $params = $rc->getConstructor()->getParameters();
    assertEqual('license', end($params)->getName(), 'the new argument is last and optional');
    assertTrue(end($params)->isOptional());
});

test('guard: no uncached licence resolution in the request path (handlers, factory, notify, public context)', function () {
    $root = realpath(__DIR__ . '/../../api');
    $files = array_merge(glob($root . '/Http/Handlers/*.php'), [$root . '/FileManagerFactory.php', $root . '/NotifyEndpoint.php', $root . '/PublicContext.php']);
    foreach ($files as $f) {
        $src = (string) file_get_contents($f);
        assertTrue(!str_contains($src, 'ModuleRegistry::license(') && !str_contains($src, 'LicenseManager::fromEnv('), basename($f) . ' resolves the licence outside RequestLicense');
    }
    $idx = (string) file_get_contents($root . '/index.php');
    assertTrue(!str_contains($idx, 'ModuleRegistry::license('), 'index.php');
});

ModuleRegistry::reset();
if ($savedKey === null) { unset($_ENV['FLUXFILES_LICENSE_KEY']); } else { $_ENV['FLUXFILES_LICENSE_KEY'] = $savedKey; }
if ($savedFile === null) { unset($_ENV['FLUXFILES_LICENSE_FILE']); } else { $_ENV['FLUXFILES_LICENSE_FILE'] = $savedFile; }
exec('rm -rf ' . escapeshellarg($dir));
echo "\n{$passed} passed, {$failed} failed\n";
exit($failed ? 1 : 0);
}
