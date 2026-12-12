<?php

/**
 * Module capability interfaces + the dual-path dispatch
 * (docs/design/MODULE-CONTRACT-DESIGN.md §3, plan step 4). Locks in that
 *  - every capability interface has exactly the methods core calls (a rename or a dropped
 *    method breaks level 2 for the private modules, which core's CI cannot see);
 *  - a route reaches a level-2 module through its interface with a ModuleHost, a level-1
 *    module through the by-name method with the old arguments, and a module with neither
 *    gets 501 module_update_required (not a fatal);
 *  - a module declaring a too-high API level is refused with core_update_required before
 *    any method runs;
 *  - the level-1 branches are counted, so removing them in 2.0 is a checklist.
 *
 * Usage: php tests/unit/test-module-dispatch.php
 */

declare(strict_types=1);

define('FLUXFILES_TESTING', true);

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../../api/helpers.php';

use FluxFiles\ApiException;
use FluxFiles\AuditLogStorage;
use FluxFiles\ChunkUploader;
use FluxFiles\Claims;
use FluxFiles\DiskManager;
use FluxFiles\FileManager;
use FluxFiles\FileManagerFactory;
use FluxFiles\Http\Handlers\ModuleDispatch;
use FluxFiles\Http\Handlers\ModuleHandlers;
use FluxFiles\Http\Handlers\RouteContext;
use FluxFiles\Http\Handlers\SharingHandlers;
use FluxFiles\LicenseCheckInterface;
use FluxFiles\ModuleHost;
use FluxFiles\ModuleInterface;
use FluxFiles\ModuleRegistry;
use FluxFiles\Module as M;
use FluxFiles\QuotaManager;
use FluxFiles\StorageMetadataHandler;
use FluxFiles\VersionedModuleInterface;

$green = "\033[32m"; $red = "\033[31m"; $cyan = "\033[36m"; $reset = "\033[0m";
$passed = 0; $failed = 0;
function test(string $n, callable $f): void {
    global $passed, $failed, $green, $red, $reset;
    try { $f(); echo "  {$green}PASS{$reset} {$n}\n"; $passed++; }
    catch (\Throwable $e) { echo "  {$red}FAIL{$reset} {$n}: {$e->getMessage()}\n"; $failed++; }
    ModuleRegistry::reset();
    Rec::$calls = [];
    $_GET = [];
}
function assertEqual($e, $a, string $m = ''): void { if ($e !== $a) throw new \RuntimeException(($m !== '' ? $m . ': ' : '') . 'expected ' . json_encode($e) . ' got ' . json_encode($a)); }
function assertTrue($c, string $m = ''): void { if (!$c) throw new \RuntimeException($m ?: 'expected true'); }
function apiCode(callable $fn): string {
    try { $fn(); } catch (ApiException $e) { return (string) $e->getErrorCode(); }
    return '';
}

final class Rec { public static array $calls = []; }

final class LicAll implements LicenseCheckInterface {
    public function licensed(string $module): bool { return true; }
    public function status(): string { return 'active'; }
    public function info(): array { return ['edition' => 'enterprise', 'status' => 'active', 'modules' => []]; }
}

/** Level 2: the interface, plus level-1 wrappers under their old names (coexistence). */
final class ShareV2 implements VersionedModuleInterface, M\ShareProvider {
    public static function id(): string { return 'share'; }
    public static function claim(): string { return ''; }
    public static function coreApi(): int { return ModuleHost::API; }
    public function createShareWithHost(ModuleHost $host, array $body): array { Rec::$calls[] = ['v2 create', $host->claims()->userId, $body]; return ['token' => 't']; }
    public function listSharesWithHost(ModuleHost $host, string $disk): array { Rec::$calls[] = ['v2 list', $disk, $host->streamSecret()]; return ['shares' => []]; }
    public function revokeShareWithHost(ModuleHost $host, string $disk, string $jti): array { Rec::$calls[] = ['v2 revoke', $disk, $jti]; return []; }
    public function analyticsWithHost(ModuleHost $host, string $disk, string $jti, int $limit, int $offset, ?string $event): array { Rec::$calls[] = ['v2 analytics', $disk, $jti, $limit, $offset, $event]; return []; }
    public function listShares($d, $c, string $disk): array { Rec::$calls[] = ['LEGACY list']; return []; }
}
/** Level 1: no VersionedModuleInterface, no capability interface, by-name only. */
final class ShareV1 implements ModuleInterface {
    public static function id(): string { return 'share'; }
    public static function claim(): string { return ''; }
    public function createShare(FileManager $fm, DiskManager $d, Claims $c, string $secret, array $body): array { Rec::$calls[] = ['v1 create', $c->userId, $secret, $body]; return ['token' => 't1']; }
    public function listShares(DiskManager $d, Claims $c, string $disk): array { Rec::$calls[] = ['v1 list', $disk]; return ['shares' => []]; }
    public function revokeShare(DiskManager $d, Claims $c, string $disk, string $jti): array { Rec::$calls[] = ['v1 revoke', $disk, $jti]; return []; }
    public function analytics(DiskManager $d, Claims $c, string $disk, string $jti, int $limit = 100, int $offset = 0, ?string $event = null): array { Rec::$calls[] = ['v1 analytics', $disk, $jti, $limit, $offset, $event]; return []; }
}
/** An installed module that has neither the interface nor the old method. */
final class ShareBare implements ModuleInterface {
    public static function id(): string { return 'share'; }
    public static function claim(): string { return ''; }
}
/** Declares a level this core does not run: no method may run. */
final class ShareFuture implements VersionedModuleInterface {
    public static function id(): string { return 'share'; }
    public static function claim(): string { return ''; }
    public static function coreApi(): int { return ModuleHost::API + 1; }
    public function listShares($d, $c, string $disk): array { Rec::$calls[] = ['FUTURE ran']; return []; }
}
final class VirusV1 implements ModuleInterface {
    public static function id(): string { return 'virus'; }
    public static function claim(): string { return ''; }
    public function scanPath(string $p): array { Rec::$calls[] = ['virus', basename($p)]; return ['clean' => true, 'threat' => null]; }
}

// ── fixture ────────────────────────────────────────────────────────────────

$root = sys_get_temp_dir() . '/ff-md-' . bin2hex(random_bytes(4));
mkdir($root, 0755, true);
register_shutdown_function(static function () use ($root) { exec('rm -rf ' . escapeshellarg($root)); });
$dm = new DiskManager(['local' => ['driver' => 'local', 'root' => $root, 'url' => '/storage']]);
$meta = new StorageMetadataHandler($dm);
$secret = str_repeat('s', 40);
$_ENV['FLUXFILES_SECRET'] = $secret;

function ctx(DiskManager $dm, $meta, string $secret): RouteContext {
    $claims = new Claims('u1', ['read', 'write', 'delete'], ['local'], 'users/1', 50, null, 0, false);
    $fm = FileManagerFactory::wire(new FileManager($dm, $claims, $meta), $claims, $dm, $meta, $secret);
    return new RouteContext('GET', '/api/fm/share/list', $fm, $meta, $dm, $claims, new AuditLogStorage($meta, ['local']), new ChunkUploader($dm), new QuotaManager($dm));
}
function useModule(string $id, string $class): void {
    ModuleRegistry::register($id, $class);
    ModuleRegistry::setLicenseResolver(static fn () => new LicAll());
}

echo "\n{$cyan}══ Module capability interfaces + dual-path dispatch ══{$reset}\n\n";

// ── the interfaces ─────────────────────────────────────────────────────────

/** interface => [method => static?] */
$contract = [
    M\ShareProvider::class => ['createShareWithHost', 'listSharesWithHost', 'revokeShareWithHost', 'analyticsWithHost'],
    M\IntakeProvider::class => ['createPortalWithHost', 'listPortalsWithHost', 'revokePortalWithHost', 'analyticsWithHost'],
    M\VersioningProvider::class => ['listVersionsWithHost', 'restoreWithHost'],
    M\WebhookDispatcher::class => ['testWithHost'],
    M\AiVisionProvider::class => ['configured', 'runWithHost'],
    M\OcrProvider::class => ['available', 'runWithHost'],
    M\VirusScanner::class => ['available', 'scanPath'],
    M\BackupProvider::class => ['runWithHost'],
    M\C2paProvider::class => ['available', 'verifyWithHost', 'signWithHost'],
];

test('each capability interface declares exactly the methods core calls', function () use ($contract) {
    foreach ($contract as $iface => $methods) {
        assertTrue(interface_exists($iface), "{$iface} exists");
        $have = array_map(fn ($m) => $m->getName(), (new ReflectionClass($iface))->getMethods());
        sort($have);
        $want = $methods;
        sort($want);
        assertEqual($want, $have, $iface);
    }
});

test('every level-2 route method takes ModuleHost first; nothing takes FileManager, DiskManager or Claims', function () use ($contract) {
    foreach ($contract as $iface => $methods) {
        foreach ((new ReflectionClass($iface))->getMethods() as $m) {
            $params = $m->getParameters();
            if (str_ends_with($m->getName(), 'WithHost')) {
                assertEqual(ModuleHost::class, (string) $params[0]->getType(), "{$iface}::{$m->getName()} first param");
            }
            foreach ($params as $p) {
                assertTrue(!in_array((string) $p->getType(), [FileManager::class, DiskManager::class, Claims::class], true), "{$iface}::{$m->getName()} leaks a core service");
            }
        }
    }
});

test('a WithHost name never equals a level-1 name (a module can implement both)', function () use ($contract) {
    foreach ($contract as $iface => $methods) {
        foreach ($methods as $name) {
            if (str_ends_with($name, 'WithHost')) {
                assertTrue(!in_array(substr($name, 0, -8), ['create', 'list', 'revoke'], true));
            }
        }
    }
});

// ── dispatch ───────────────────────────────────────────────────────────────

test('a level-2 module is reached through its interface with a ModuleHost, not by name', function () use ($dm, $meta, $secret) {
    useModule('share', ShareV2::class);
    $_GET = ['disk' => 'local'];
    SharingHandlers::shareList(ctx($dm, $meta, $secret));
    assertEqual([['v2 list', 'local', $secret]], Rec::$calls);
});

test('a level-2 module gets the request body, owner and secret through the host', function () use ($dm, $meta, $secret) {
    useModule('share', ShareV2::class);
    $_GET = ['disk' => 'local', 'jti' => 'j1', 'limit' => '9999', 'event' => 'view'];
    SharingHandlers::shareAnalytics(ctx($dm, $meta, $secret));
    assertEqual([['v2 analytics', 'local', 'j1', 500, 0, 'view']], Rec::$calls, 'limit capped at 500');
});

test('a level-1 module is called by name with the old arguments (unchanged behaviour)', function () use ($dm, $meta, $secret) {
    useModule('share', ShareV1::class);
    $_GET = ['disk' => 'local'];
    SharingHandlers::shareList(ctx($dm, $meta, $secret));
    assertEqual([['v1 list', 'local']], Rec::$calls);
    Rec::$calls = [];
    $_GET = ['disk' => 'local', 'jti' => 'j2'];
    SharingHandlers::shareAnalytics(ctx($dm, $meta, $secret));
    assertEqual([['v1 analytics', 'local', 'j2', 100, 0, null]], Rec::$calls);
});

test('an installed module with neither path answers 501 module_update_required, not a fatal', function () use ($dm, $meta, $secret) {
    useModule('share', ShareBare::class);
    assertEqual('module_update_required', apiCode(fn () => SharingHandlers::shareList(ctx($dm, $meta, $secret))));
    assertEqual('module_not_installed', apiCode(fn () => ModuleHandlers::versions(ctx($dm, $meta, $secret))), 'versioning not installed');
});

test('a module that is not installed still answers 501 module_not_installed', function () use ($dm, $meta, $secret) {
    ModuleRegistry::setLicenseResolver(static fn () => new LicAll());
    assertEqual('module_not_installed', apiCode(fn () => ModuleHandlers::ocr(ctx($dm, $meta, $secret))));
});

test('a module built for a newer API level is refused before any method runs', function () use ($dm, $meta, $secret) {
    useModule('share', ShareFuture::class);
    assertEqual('core_update_required', apiCode(fn () => SharingHandlers::shareList(ctx($dm, $meta, $secret))));
    assertEqual([], Rec::$calls, 'nothing ran');
});

test('the gate still runs first: no licence -> 402 and no module method runs', function () use ($dm, $meta, $secret) {
    ModuleRegistry::register('share', ShareV2::class);
    $c = ctx($dm, $meta, $secret);
    assertEqual('license_required', apiCode(fn () => SharingHandlers::shareList($c)), 'unlicensed');
    assertEqual([], Rec::$calls, 'nothing ran');
});

test('a level-1 virus module (same scanPath signature) still scans; one without scanPath is 501', function () use ($dm, $meta, $secret) {
    useModule('virus', VirusV1::class);
    $c = ctx($dm, $meta, $secret);
    assertTrue(ModuleRegistry::require('virus', ModuleRegistry::license(), $c->claims) instanceof VirusV1);
    useModule('virus', ShareBare::class);
    assertEqual('module_update_required', apiCode(fn () => ModuleHandlers::virusScan($c)));
});

test('ModuleDispatch::host() builds a wired host for the request', function () use ($dm, $meta, $secret) {
    $c = ctx($dm, $meta, $secret);
    $host = ModuleDispatch::host($c);
    assertTrue($host->claims() === $c->claims);
    assertEqual($secret, $host->streamSecret());
    $host->audit('probe', 'local', 'users/1/a.txt', 'd');
});

// ── the level-1 branches are counted ──────────────────────────────────────

test('level-1 branches carry the marker and the count is pinned (delete them all in 2.0)', function () {
    $n = 0;
    foreach (glob(__DIR__ . '/../../api/Http/Handlers/*.php') as $f) {
        $n += substr_count((string) file_get_contents($f), '// level-1, remove in 2.0');
    }
    assertEqual(2, $n, 'markers in api/Http/Handlers (ModuleDispatch + virus). Update when a call site moves');
});

echo "\n";
echo $failed === 0 ? "{$green}All {$passed} tests passed{$reset}\n" : "{$red}{$failed} failed{$reset}, {$passed} passed\n";
exit($failed === 0 ? 0 : 1);
