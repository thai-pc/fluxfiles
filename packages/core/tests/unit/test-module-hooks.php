<?php

/**
 * Module contract 4b-2: the FileManagerFactory hooks (versioning keep/purge/move, webhook
 * dispatch, virus + DLP scan) through their own small interfaces, with the level-1 by-name
 * path kept until 2.0. The load-bearing part is FAIL CLOSED: an installed, licensed, claim-on
 * scanner module that cannot scan REFUSES the write; it never lets the file through.
 *
 * Usage: php tests/unit/test-module-hooks.php
 */

declare(strict_types=1);

define('FLUXFILES_TESTING', true);

require_once __DIR__ . '/../../vendor/autoload.php';

use FluxFiles\ApiException;
use FluxFiles\Claims;
use FluxFiles\DiskManager;
use FluxFiles\FileManager;
use FluxFiles\FileManagerFactory;
use FluxFiles\LicenseCheckInterface;
use FluxFiles\MetadataRepositoryInterface;
use FluxFiles\ModuleHost;
use FluxFiles\ModuleInterface;
use FluxFiles\ModuleRegistry;
use FluxFiles\Module as M;
use FluxFiles\RequestLicense;
use FluxFiles\StorageMetadataHandler;
use FluxFiles\VersionedModuleInterface;
use League\Flysystem\FilesystemOperator;

$green = "\033[32m"; $red = "\033[31m"; $cyan = "\033[36m"; $reset = "\033[0m";
$passed = 0; $failed = 0;
function test(string $n, callable $f): void {
    global $passed, $failed, $green, $red, $reset;
    try { $f(); echo "  {$green}PASS{$reset} {$n}\n"; $passed++; }
    catch (\Throwable $e) { echo "  {$red}FAIL{$reset} {$n}: {$e->getMessage()}\n"; $failed++; }
    ModuleRegistry::reset();
    Rec::$calls = [];
}
function assertEqual($e, $a, string $m = ''): void { if ($e !== $a) throw new \RuntimeException(($m !== '' ? $m . ': ' : '') . 'expected ' . json_encode($e) . ' got ' . json_encode($a)); }
function assertTrue($c, string $m = ''): void { if (!$c) throw new \RuntimeException($m ?: 'expected true'); }
function refused(callable $fn): array {
    try { $fn(); } catch (ApiException $e) { return [$e->getHttpCode(), (string) $e->getErrorCode()]; }
    return [0, ''];
}

final class Rec { public static array $calls = []; }

final class LicAll implements LicenseCheckInterface {
    public function licensed(string $module): bool { return true; }
    public function status(): string { return 'active'; }
    public function info(): array { return ['edition' => 'enterprise', 'status' => 'active', 'modules' => []]; }
}

const NEEDLE = 'X5O!P%@AP-FAKE';
const SSN = '123-45-6789';
function verdict(string $path, string $needle, string $key): array {
    $bad = str_contains((string) file_get_contents($path), $needle);
    return $key === 'threat' ? ['clean' => !$bad, 'threat' => $bad ? 'T' : null] : ['clean' => !$bad, 'entities' => $bad ? ['US_SSN'] : []];
}

// ── scanner modules ────────────────────────────────────────────────────────
final class Virus1 implements ModuleInterface {   // level 1: no interface
    public static function id(): string { return 'virus'; } public static function claim(): string { return 'allow_virus_scan'; }
    public function scanPath(string $p): array { Rec::$calls[] = ['virus', $p]; return verdict($p, NEEDLE, 'threat'); }
}
final class Virus2 implements VersionedModuleInterface, M\VirusScanner {
    public static function id(): string { return 'virus'; } public static function claim(): string { return 'allow_virus_scan'; }
    public static function coreApi(): int { return ModuleHost::API; }
    public function scanPath(string $p): array { Rec::$calls[] = ['virus', $p]; return verdict($p, NEEDLE, 'threat'); }
}
/** Installed, licensed, claim on, but it cannot scan: must REFUSE, never pass. */
final class VirusBad implements ModuleInterface {
    public static function id(): string { return 'virus'; } public static function claim(): string { return 'allow_virus_scan'; }
    public function scan(string $p): array { Rec::$calls[] = ['SCANNED?']; return ['clean' => true]; }
}
final class Dlp1 implements ModuleInterface {
    public static function id(): string { return 'dlp'; } public static function claim(): string { return 'allow_dlp_scan'; }
    public function scanPath(string $p, ?array $types, float $min): array { Rec::$calls[] = ['dlp', $p, $types, $min]; return verdict($p, SSN, 'entities'); }
}
final class Dlp2 implements VersionedModuleInterface, M\DlpScanner {
    public static function id(): string { return 'dlp'; } public static function claim(): string { return 'allow_dlp_scan'; }
    public static function coreApi(): int { return ModuleHost::API; }
    public function scanPath(string $p, ?array $types, float $min): array { Rec::$calls[] = ['dlp', $p, $types, $min]; return verdict($p, SSN, 'entities'); }
}
final class DlpBad implements ModuleInterface {
    public static function id(): string { return 'dlp'; } public static function claim(): string { return 'allow_dlp_scan'; }
}

// ── versioning modules: record what the file looks like AT the hook, to pin the order ──
function at(string $what, FilesystemOperator $fs, string $key): void {
    Rec::$calls[] = [$what, $key, $fs->fileExists($key) ? $fs->read($key) : null];
}
final class Ver1 implements ModuleInterface {
    public static function id(): string { return 'versioning'; } public static function claim(): string { return 'allow_versioning'; }
    public function keep($fs, string $key, Claims $c, DiskManager $dm, string $d, $meta): void { at('keep', $fs, $key); Rec::$calls[] = ['ids', $c, $dm, $meta, $d]; }
    public function purge($fs, string $key, DiskManager $dm, string $d): void { at('purge', $fs, $key); Rec::$calls[] = ['ids', null, $dm, null, $d]; }
    public function move($fs, string $from, string $to, DiskManager $dm, string $d, $meta): void { at('move', $fs, $from); Rec::$calls[] = ['to', $to, $fs->fileExists($to)]; Rec::$calls[] = ['ids', null, $dm, $meta, $d]; }
}
final class Ver1NoMove implements ModuleInterface {
    public static function id(): string { return 'versioning'; } public static function claim(): string { return 'allow_versioning'; }
    public function keep($fs, string $key, Claims $c, DiskManager $dm, string $d, $meta): void { at('keep', $fs, $key); }
    public function purge($fs, string $key, DiskManager $dm, string $d): void { at('purge', $fs, $key); }
}
final class Ver2 implements VersionedModuleInterface, M\VersionHooks {
    public static function id(): string { return 'versioning'; } public static function claim(): string { return 'allow_versioning'; }
    public static function coreApi(): int { return ModuleHost::API; }
    private function ids(ModuleHost $h, string $d): array {
        $get = fn (string $p) => (function () use ($p) { return $this->$p; })->call($h);
        return ['ids', $h->claims(), $get('disks'), $h->metadata(), $d, $get('fm')];
    }
    public function keepWithHost(ModuleHost $h, string $d, string $key, FilesystemOperator $fs): void { at('keep', $fs, $key); Rec::$calls[] = $this->ids($h, $d); }
    public function purgeWithHost(ModuleHost $h, string $d, string $key, FilesystemOperator $fs): void { at('purge', $fs, $key); Rec::$calls[] = $this->ids($h, $d); }
    public function moveWithHost(ModuleHost $h, string $d, string $from, string $to, FilesystemOperator $fs): void { at('move', $fs, $from); Rec::$calls[] = ['to', $to, $fs->fileExists($to)]; Rec::$calls[] = $this->ids($h, $d); }
}
/** Declares level 2 and the hooks interface but is a level-1 class (no VersionedModuleInterface): stays by name. */
final class VerUnversioned implements ModuleInterface, M\VersionHooks {
    public static function id(): string { return 'versioning'; } public static function claim(): string { return 'allow_versioning'; }
    public function keep($fs, string $key, Claims $c, DiskManager $dm, string $d, $meta): void { Rec::$calls[] = ['by-name keep']; }
    public function purge($fs, string $key, DiskManager $dm, string $d): void {}
    public function move($fs, string $from, string $to, DiskManager $dm, string $d, $meta): void {}
    public function keepWithHost(ModuleHost $h, string $d, string $key, FilesystemOperator $fs): void { Rec::$calls[] = ['WRONG PATH']; }
    public function purgeWithHost(ModuleHost $h, string $d, string $key, FilesystemOperator $fs): void {}
    public function moveWithHost(ModuleHost $h, string $d, string $from, string $to, FilesystemOperator $fs): void {}
}

// ── webhook modules ────────────────────────────────────────────────────────
final class Wh1 implements ModuleInterface {
    public static function id(): string { return 'webhooks'; } public static function claim(): string { return 'allow_webhooks'; }
    public function dispatch(Claims $c, string $secret, string $event, array $ctx): void { Rec::$calls[] = ['wh', $event, $ctx, $secret, $c]; }
}
final class Wh2 implements VersionedModuleInterface, M\WebhookEvents {
    public static function id(): string { return 'webhooks'; } public static function claim(): string { return 'allow_webhooks'; }
    public static function coreApi(): int { return ModuleHost::API; }
    public function dispatchWithHost(ModuleHost $h, string $event, array $ctx): void { Rec::$calls[] = ['wh', $event, $ctx, $h->streamSecret(), $h->claims()]; }
    public function dispatch(Claims $c, string $secret, string $event, array $ctx): void { Rec::$calls[] = ['wh by name', $event]; }
}
final class Wh2NoWrapper implements VersionedModuleInterface, M\WebhookEvents {
    public static function id(): string { return 'webhooks'; } public static function claim(): string { return 'allow_webhooks'; }
    public static function coreApi(): int { return ModuleHost::API; }
    public function dispatchWithHost(ModuleHost $h, string $event, array $ctx): void { Rec::$calls[] = ['wh2', $event]; }
}

// ── world ──────────────────────────────────────────────────────────────────
/** @param array<string,class-string> $mods registered BEFORE wiring, as an installed module is */
function world(array $mods = [], ?callable $claimSetup = null, bool $versioning = true, ?LicenseCheckInterface $lic = null): array {
    $lic ??= new LicAll();
    $root = sys_get_temp_dir() . '/ff-hooks-' . bin2hex(random_bytes(4));
    mkdir($root, 0755, true);
    register_shutdown_function(static function () use ($root) { exec('rm -rf ' . escapeshellarg($root)); });
    $dm = new DiskManager(['local' => ['driver' => 'local', 'root' => $root]]);
    $meta = new StorageMetadataHandler($dm);
    $c = new Claims('u1', ['read', 'write', 'delete'], ['local'], '', 10, null, 0);
    $c->allowVersioning = $versioning;
    if ($claimSetup) { $claimSetup($c); }
    foreach ($mods as $id => $class) { ModuleRegistry::register($id, $class); }
    ModuleRegistry::setLicenseResolver(static fn () => $lic);
    $fm = FileManagerFactory::wire(new FileManager($dm, $c, $meta), $c, $dm, $meta, str_repeat('s', 40), null, new RequestLicense($lic));
    return [$fm, $c, $dm, $meta, $root];
}
function put(FileManager $fm, string $key, string $body): void {
    $s = fopen('php://memory', 'w+'); fwrite($s, $body); rewind($s);
    $fm->writeScopedStream('local', $key, $s);
}

echo "\n{$cyan}══ Module hooks (4b-2): fail-closed scanners, version hooks, webhooks ══{$reset}\n\n";

// ── the interfaces ─────────────────────────────────────────────────────────
test('the three new interfaces declare exactly what core calls; `move` is required', function () {
    $m = fn (string $i) => array_map(fn ($x) => $x->getName(), (new ReflectionClass($i))->getMethods());
    assertEqual(['scanPath'], $m(M\DlpScanner::class));
    $v = $m(M\VersionHooks::class); sort($v);
    assertEqual(['keepWithHost', 'moveWithHost', 'purgeWithHost'], $v);
    assertEqual(['dispatchWithHost'], $m(M\WebhookEvents::class));
});

test('the 4a interfaces were not extended (a method added to a released interface is a load-time fatal)', function () {
    assertEqual(2, count((new ReflectionClass(M\VersioningProvider::class))->getMethods()));
    assertEqual(1, count((new ReflectionClass(M\WebhookDispatcher::class))->getMethods()));
    assertEqual(1, count((new ReflectionClass(M\VirusScanner::class))->getMethods()));
});

// ── fail-closed scanners ───────────────────────────────────────────────────
foreach (['virus' => [Virus1::class, Virus2::class, VirusBad::class, 'allowVirusScan', NEEDLE, 'virus_detected'],
          'dlp' => [Dlp1::class, Dlp2::class, DlpBad::class, 'allowDlpScan', SSN, 'pii_detected']] as $id => [$l1, $l2, $bad, $claim, $needle, $detected]) {
    $setup = function (Claims $c) use ($claim) { $c->$claim = true; $c->dlpScanExtensions = ['txt']; $c->dlpEntityTypes = ['US_SSN']; $c->dlpMinScore = 0.7; };
    foreach ([$l1 => 'level-1', $l2 => 'level-2'] as $class => $label) {
        test("{$id} {$label}: a clean file is written, an infected one is refused, the scanner really ran", function () use ($id, $class, $setup, $needle, $detected) {
            [$fm, , , , $root] = world([$id => $class], $setup);
            put($fm, 'ok.txt', 'fine');
            assertEqual('fine', file_get_contents($root . '/ok.txt'));
            assertEqual(1, count(Rec::$calls), 'scanned once');
            assertEqual([422, $detected], refused(fn () => put($fm, 'bad.txt', $needle)));
            assertTrue(!file_exists($root . '/bad.txt'), 'nothing stored');
            if ($id === 'dlp') { assertEqual([['US_SSN'], 0.7], [Rec::$calls[0][2], Rec::$calls[0][3]], 'the token filter reaches the module'); }
        });
    }
    test("{$id}: an installed, licensed, claim-on module that cannot scan REFUSES the write (501), never skips the scan", function () use ($id, $bad, $setup) {
        [$fm, , , , $root] = world([$id => $bad], $setup);
        assertEqual([501, 'module_update_required'], refused(fn () => put($fm, 'x.txt', 'harmless')));
        assertTrue(!file_exists($root . '/x.txt'), 'the unscanned file was NOT stored');
        assertEqual([], Rec::$calls);
    });
    test("{$id}: the other gates still answer 501/402 first; claim off wires no scanner", function () use ($id, $l2, $setup) {
        [$fm] = world([], $setup);
        assertEqual([501, 'module_not_installed'], refused(fn () => put($fm, 'a.txt', 'x')));
        $none = new class implements LicenseCheckInterface {
            public function licensed(string $m): bool { return false; } public function status(): string { return 'free'; } public function info(): array { return []; } };
        [$fm] = world([$id => $l2], $setup, true, $none);
        assertEqual([402, 'license_required'], refused(fn () => put($fm, 'a.txt', 'x')));
        [$fm] = world([$id => $l2]);
        assertEqual(null, $fm->wiring()[$id === 'virus' ? 'virusScanner' : 'dlpScanner']);
        put($fm, 'a.txt', 'x');
    });
}

// ── versioning hooks ───────────────────────────────────────────────────────
/** Overwrite, rename, delete; returns what the module saw. */
function versionRun(string $class, bool $versioning = true): array {
    [$fm, $c, $dm, $meta] = world(['versioning' => $class], null, $versioning);
    put($fm, 'a.txt', 'v1');
    put($fm, 'a.txt', 'v2');          // overwrite: keep must see v1
    $fm->rename('local', 'a.txt', 'b.txt');
    $fm->delete('local', 'b.txt');
    return [Rec::$calls, $c, $dm, $meta, $fm];
}
/** The observed file state, without the instance tags. */
function observed(array $calls): array { return array_values(array_filter($calls, fn ($e) => $e[0] !== 'ids')); }

test('versioning level-1 vs level-2: same events and order relative to the write, same core instances', function () {
    [$one, $c1, $dm1, $meta1] = versionRun(Ver1::class);
    Rec::$calls = [];
    [$two, $c2, $dm2, $meta2, $fm2] = versionRun(Ver2::class);
    foreach ([[$one, $c1, $dm1, $meta1, null], [$two, $c2, $dm2, $meta2, $fm2]] as [$calls, $c, $dm, $meta, $fm]) {
        foreach ($calls as $e) {
            if ($e[0] !== 'ids') { continue; }
            assertTrue($e[2] === $dm, 'the request DiskManager');
            assertTrue($e[1] === null || $e[1] === $c, 'the request Claims');
            assertTrue($e[3] === null || $e[3] === $meta, 'the request metadata repository');
            assertTrue($fm === null || $e[5] === $fm, 'the request FileManager');
            assertEqual('local', $e[4]);
        }
    }
    assertEqual(observed($one), observed($two), 'level 2 sees what level 1 sees');
    assertEqual([['keep', 'a.txt', 'v1'], ['move', 'a.txt', null], ['to', 'b.txt', true], ['purge', 'b.txt', 'v2']], observed($two),
        'keep runs BEFORE the overwrite lands; move after the rename (source gone); purge before the delete');
    assertEqual(3, count(array_filter($two, fn ($e) => $e[0] === 'ids')), 'keep, move and purge each got a host');
});

test('versioning: a token without allow_versioning still gets the passive purger/mover (and no keeper) at both levels', function () {
    foreach ([Ver1::class, Ver2::class] as $class) {
        Rec::$calls = [];
        [$calls] = versionRun($class, false);
        assertEqual([['move', 'a.txt', null], ['to', 'b.txt', true], ['purge', 'b.txt', 'v2']], observed($calls), $class);
    }
});

test('versioning: an older level-1 module without move() keeps keep+purge and gets no mover', function () {
    [$fm] = world(['versioning' => Ver1NoMove::class]);
    $w = $fm->wiring();
    assertTrue(is_callable($w['versionKeeper']) && is_callable($w['versionPurger']));
    assertEqual(null, $w['versionMover']);
});

test('versioning: a class that implements VersionHooks but declares no level stays on the by-name path', function () {
    [$calls] = versionRun(VerUnversioned::class);
    assertTrue(in_array(['by-name keep'], $calls, true) && !in_array(['WRONG PATH'], $calls, true));
});

// ── webhook dispatch ───────────────────────────────────────────────────────
function hookClaims(): Claims {
    $c = new Claims('u1', ['read', 'write'], ['local'], '', 10, null, 0);
    $c->allowWebhooks = true;
    $c->webhookUrl = 'https://example.com/hook';
    return $c;
}
test('webhook level-1 vs level-2: same event, context, secret and claims; level 2 gets a host', function () {
    $secret = str_repeat('w', 40);
    $out = [];
    foreach ([Wh1::class, Wh2::class] as $class) {
        Rec::$calls = [];
        [$fm, , $dm, $meta] = world([]);
        ModuleRegistry::register('webhooks', $class);
        $c = hookClaims();
        $fm = FileManagerFactory::wire(new FileManager($dm, $c, $meta), $c, $dm, $meta, $secret, null, new RequestLicense(new LicAll()));
        $d = FileManagerFactory::webhookDispatcher($c, $secret, new RequestLicense(new LicAll()), $fm, $dm, $meta);
        assertTrue(is_callable($d));
        $d('upload', ['disk' => 'local', 'path' => 'a.txt']);
        assertEqual(1, count(Rec::$calls));
        assertTrue(Rec::$calls[0][4] === $c, 'the request Claims');
        $out[] = array_slice(Rec::$calls[0], 0, 4);
    }
    assertEqual($out[0], $out[1]);
    assertEqual(['wh', 'upload', ['disk' => 'local', 'path' => 'a.txt'], $secret], $out[1]);
});
test('webhook: a level-2 module is called through its interface (not by name) when core passes its host inputs', function () {
    [$fm, , $dm, $meta] = world([]);
    ModuleRegistry::register('webhooks', Wh2::class);
    $c = hookClaims();
    $fm = FileManagerFactory::wire(new FileManager($dm, $c, $meta), $c, $dm, $meta, 'k', null, new RequestLicense(new LicAll()));
    FileManagerFactory::webhookDispatcher($c, 'k', new RequestLicense(new LicAll()), $fm, $dm, $meta)('delete', []);
    assertEqual('wh', Rec::$calls[0][0]);
});
test('webhook: an adapter that passes no FileManager still dispatches by name; a module without that wrapper is a quiet no-op', function () {
    ModuleRegistry::register('webhooks', Wh2::class);
    ModuleRegistry::setLicenseResolver(static fn () => new LicAll());
    $c = hookClaims();
    FileManagerFactory::webhookDispatcher($c, 'k', new RequestLicense(new LicAll()))('upload', []);
    assertEqual([['wh by name', 'upload']], Rec::$calls);
    Rec::$calls = [];
    ModuleRegistry::register('webhooks', Wh2NoWrapper::class);
    FileManagerFactory::webhookDispatcher($c, 'k', new RequestLicense(new LicAll()))('upload', []);
    assertEqual([], Rec::$calls, 'best-effort: never throws');
});
test('webhook: index.php fires the dispatcher AFTER the response is flushed (at-most-once, no retry/queue)', function () {
    $src = (string) file_get_contents(__DIR__ . '/../../api/index.php');
    $echo = strpos($src, "echo json_encode(['data' => \$data, 'error' => null]);");
    $finish = strpos($src, 'fastcgi_finish_request();', (int) $echo);
    $fire = strpos($src, '$webhookDispatcher($webhookEvent[0], $webhookEvent[1]);', (int) $finish);
    assertTrue($echo !== false && $finish !== false && $fire !== false && $echo < $finish && $finish < $fire, 'echo < flush < dispatch');
    assertEqual(1, substr_count($src, '$webhookDispatcher($webhookEvent['), 'one dispatch site on the response path');
});

// ── scanner verdicts: every way a scan can go wrong refuses the write ──────
final class Beh { public static $v = null; }
function behave(string $p) { if (Beh::$v instanceof \Throwable) { throw Beh::$v; } return Beh::$v; }
final class VirusP1 implements ModuleInterface {   // level 1: may return anything
    public static function id(): string { return 'virus'; } public static function claim(): string { return 'allow_virus_scan'; }
    public function scanPath(string $p) { return behave($p); }
}
final class VirusP2 implements VersionedModuleInterface, M\VirusScanner {
    public static function id(): string { return 'virus'; } public static function claim(): string { return 'allow_virus_scan'; }
    public static function coreApi(): int { return ModuleHost::API; }
    public function scanPath(string $p): array { return behave($p); }
}
final class DlpP1 implements ModuleInterface {
    public static function id(): string { return 'dlp'; } public static function claim(): string { return 'allow_dlp_scan'; }
    public function scanPath(string $p, ?array $t, float $m) { return behave($p); }
}
final class DlpP2 implements VersionedModuleInterface, M\DlpScanner {
    public static function id(): string { return 'dlp'; } public static function claim(): string { return 'allow_dlp_scan'; }
    public static function coreApi(): int { return ModuleHost::API; }
    public function scanPath(string $p, ?array $t, float $m): array { return behave($p); }
}
/** Level-1 modules whose scanPath cannot be called as core calls it. */
final class VirusArity implements ModuleInterface {
    public static function id(): string { return 'virus'; } public static function claim(): string { return 'allow_virus_scan'; }
    public function scanPath(string $p, string $mustHave) { Rec::$calls[] = ['SCANNED?']; return ['clean' => true]; }
}
final class DlpArity implements ModuleInterface {
    public static function id(): string { return 'dlp'; } public static function claim(): string { return 'allow_dlp_scan'; }
    public function scanPath(string $p, ?array $t, float $m, string $mustHave) { Rec::$calls[] = ['SCANNED?']; return ['clean' => true]; }
}
final class VirusType implements ModuleInterface {
    public static function id(): string { return 'virus'; } public static function claim(): string { return 'allow_virus_scan'; }
    public function scanPath(array $p) { Rec::$calls[] = ['SCANNED?']; return ['clean' => true]; }
}
final class DlpType implements ModuleInterface {
    public static function id(): string { return 'dlp'; } public static function claim(): string { return 'allow_dlp_scan'; }
    public function scanPath(string $p, string $t, float $m) { Rec::$calls[] = ['SCANNED?']; return ['clean' => true]; }
}

/** [status, error_code] the router would answer for what the write threw. */
function answered(callable $fn): array {
    try { $fn(); } catch (\Throwable $e) { [$st, $body] = \FluxFiles\ApiErrorMapper::fromThrowable($e); return [$st, (string) ($body['error_code'] ?? '')]; }
    return [0, ''];
}
foreach (['virus' => [VirusP1::class, VirusP2::class, 'allowVirusScan', 'virus_detected', VirusArity::class, VirusType::class, 1],
          'dlp' => [DlpP1::class, DlpP2::class, 'allowDlpScan', 'pii_detected', DlpArity::class, DlpType::class, 3]] as $id => [$p1, $p2, $claim, $detected, $arity, $type, $nargs]) {
    $setup = function (Claims $c) use ($claim) { $c->$claim = true; $c->dlpScanExtensions = ['txt']; };
    $cases = [  // verdict => [label, level-1 only?, expected [status, code]]
        ['throws', new \RuntimeException('engine down'), false, [500, 'server_error']],
        ['throws ApiException', new ApiException('down', 502, 'virus_engine_unavailable'), false, [502, 'virus_engine_unavailable']],
        ['[]', [], false, [422, $detected]],
        ["['clean'=>'true']", ['clean' => 'true'], false, [422, $detected]],
        ["['clean'=>1]", ['clean' => 1], false, [422, $detected]],
        ['no clean key', ['threat' => null, 'entities' => []], false, [422, $detected]],
        ["['clean'=>false]", ['clean' => false], false, [422, $detected]],
        ['null', null, true, [400, 'invalid_param']],
        ['false', false, true, [400, 'invalid_param']],
        ['a string', 'clean', true, [400, 'invalid_param']],
    ];
    foreach ([[$p1, 'level-1'], [$p2, 'level-2']] as [$class, $label]) {
        test("{$id} {$label}: every failed or malformed scan result refuses the write and stores nothing", function () use ($id, $class, $label, $setup, $cases) {
            foreach ($cases as [$name, $verdict, $l1only, $want]) {
                if ($l1only && $label === 'level-2') { continue; } // the interface's `: array` forbids returning it
                [$fm, , , , $root] = world([$id => $class], $setup);
                Beh::$v = $verdict;
                assertEqual($want, answered(fn () => put($fm, 'v.txt', 'harmless')), "{$label} {$id}: {$name}");
                assertTrue(!file_exists($root . '/v.txt'), "{$name}: nothing stored");
            }
            Beh::$v = ['clean' => true];
            [$fm, , , , $root] = world([$id => $class], $setup);
            put($fm, 'v.txt', 'harmless');
            assertTrue(file_exists($root . '/v.txt'), 'control: a literal clean=true verdict stores the file');
        });
    }
    foreach ([$arity => 'too many required parameters (501)', $type => 'a wrong parameter type (still a refusal)'] as $class => $what) {
        test("{$id} level-1 module with {$what}: refused, the file is not stored and no scan is skipped", function () use ($id, $class, $setup, $arity) {
            [$fm, , , , $root] = world([$id => $class], $setup);
            $got = answered(fn () => put($fm, 'w.txt', 'harmless'));
            assertEqual($class === $arity ? [501, 'module_update_required'] : [400, 'invalid_param'], $got);
            assertTrue(!file_exists($root . '/w.txt'));
            assertEqual([], Rec::$calls);
        });
    }
}

// ── webhooks never break the request, at either level ──────────────────────
final class WhBoom1 implements ModuleInterface {
    public static function id(): string { return 'webhooks'; } public static function claim(): string { return 'allow_webhooks'; }
    public function dispatch(Claims $c, string $secret, string $event, array $ctx): void { Rec::$calls[] = ['boom1']; throw new \RuntimeException('endpoint exploded'); }
}
final class WhBoom2 implements VersionedModuleInterface, M\WebhookEvents {
    public static function id(): string { return 'webhooks'; } public static function claim(): string { return 'allow_webhooks'; }
    public static function coreApi(): int { return ModuleHost::API; }
    public function dispatchWithHost(ModuleHost $h, string $event, array $ctx): void { Rec::$calls[] = ['boom2']; throw new \Error('module bug'); }
}
function warnMarker(string $key): string { return \FluxFiles\TempDir::path() . DIRECTORY_SEPARATOR . 'fluxfiles-warn-' . substr(hash('sha256', $key), 0, 16); }
function captureLog(callable $fn): array {
    $lines = [];
    \FluxFiles\Log::setSink(static function (string $m) use (&$lines) { $lines[] = $m; });
    try { $fn(); } finally { \FluxFiles\Log::setSink(null); }
    return $lines;
}
foreach ([WhBoom1::class => 'level-1', WhBoom2::class => 'level-2'] as $class => $label) {
    test("webhook {$label}: a module that throws is logged and swallowed (no retry, the request is not broken)", function () use ($class) {
        [$fm, , $dm, $meta] = world([]);
        ModuleRegistry::register('webhooks', $class);
        $c = hookClaims();
        $fm = FileManagerFactory::wire(new FileManager($dm, $c, $meta), $c, $dm, $meta, 'k', null, new RequestLicense(new LicAll()));
        $d = FileManagerFactory::webhookDispatcher($c, 'k', new RequestLicense(new LicAll()), $fm, $dm, $meta);
        $lines = captureLog(function () use ($d) { $d('upload', []); });
        assertEqual(1, count(Rec::$calls), 'called once, never retried');
        assertTrue(count($lines) === 1 && str_contains($lines[0], 'webhook dispatch failed'), 'logged: ' . json_encode($lines));
    });
}
test('webhook: a level-2-only module reached by an adapter (no host) warns once an hour, and stays a no-op', function () {
    @unlink(warnMarker('webhooks-no-dispatch'));
    ModuleRegistry::register('webhooks', Wh2NoWrapper::class);
    $d = FileManagerFactory::webhookDispatcher(hookClaims(), 'k', new RequestLicense(new LicAll()));
    $lines = captureLog(function () use ($d) { $d('upload', []); $d('delete', []); });
    assertEqual([], Rec::$calls);
    assertEqual(1, count($lines), 'throttled to one line: ' . json_encode($lines));
    assertTrue(str_contains($lines[0], 'no by-name dispatch'));
    @unlink(warnMarker('webhooks-no-dispatch'));
});

// ── versioning: an old level-1 module without keep/purge ──────────────────
final class VerNoKeep implements ModuleInterface {
    public static function id(): string { return 'versioning'; } public static function claim(): string { return 'allow_versioning'; }
}
test('versioning level-1 without keep()/purge(): the write still succeeds and the log line is rate-limited', function () {
    @unlink(warnMarker('versioning-no-keep')); @unlink(warnMarker('versioning-no-purge'));
    [$fm, , , , $root] = world(['versioning' => VerNoKeep::class]);
    $lines = captureLog(function () use ($fm) {
        put($fm, 'a.txt', 'v1'); put($fm, 'a.txt', 'v2'); put($fm, 'a.txt', 'v3');
        $fm->delete('local', 'a.txt');
    });
    assertEqual(1, count(array_filter($lines, fn ($l) => str_contains($l, 'no keep()'))), json_encode($lines));
    assertEqual(1, count(array_filter($lines, fn ($l) => str_contains($l, 'no purge()'))), json_encode($lines));
    @unlink(warnMarker('versioning-no-keep')); @unlink(warnMarker('versioning-no-purge'));
});

// ── structure ──────────────────────────────────────────────────────────────
test('FileManagerFactory names no module class and probes nothing with method_exists; level-1 branches are marked and counted', function () {
    $raw = (string) file_get_contents(__DIR__ . '/../../api/FileManagerFactory.php');
    $code = preg_replace('#/\*.*?\*/#s', '', $raw);
    $code = preg_replace('#^\s*//[^\n]*$#m', '', $code);
    assertEqual(0, substr_count($code, 'method_exists('), 'the move probe is gone');
    assertEqual(0, preg_match('~\\\\FluxFiles\\\\(Virus|Dlp|Versioning|Webhooks)\\\\~', $code), 'no module class by name');
    assertEqual(4, substr_count($raw, '// level-1, remove in 2.0'), 'webhook, versioning, virus, dlp');
});

echo "\n";
echo $failed === 0 ? "{$green}All {$passed} tests passed{$reset}\n" : "{$red}{$failed} failed{$reset}, {$passed} passed\n";
exit($failed === 0 ? 0 : 1);
