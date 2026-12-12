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
    Rec::$mailer = null;
    $_GET = [];
}
function assertEqual($e, $a, string $m = ''): void { if ($e !== $a) throw new \RuntimeException(($m !== '' ? $m . ': ' : '') . 'expected ' . json_encode($e) . ' got ' . json_encode($a)); }
function assertTrue($c, string $m = ''): void { if (!$c) throw new \RuntimeException($m ?: 'expected true'); }
function apiCode(callable $fn): string {
    try { $fn(); } catch (ApiException $e) { return (string) $e->getErrorCode(); }
    return '';
}

final class Rec { public static array $calls = []; public static ?object $mailer = null; }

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


// ── parity harness: a php://input wrapper + a recording module at each level ──

final class BodyStream {
    public static string $body = '';
    public $context;
    private int $pos = 0;
    private bool $mine = false;
    /** @var resource|null */
    private $real = null;
    public function stream_open(string $path, string $mode, int $options, ?string &$opened): bool {
        if ($path === 'php://input') { $this->mine = true; $this->pos = 0; return true; }
        stream_wrapper_restore('php');
        $this->real = @fopen($path, $mode);
        stream_wrapper_unregister('php');
        stream_wrapper_register('php', self::class);
        return $this->real !== false;
    }
    public function stream_read(int $n): string|false {
        if ($this->mine) { $chunk = substr(self::$body, $this->pos, $n); $this->pos += strlen($chunk); return $chunk; }
        return fread($this->real, $n);
    }
    public function stream_write(string $d): int { return $this->mine ? 0 : (int) fwrite($this->real, $d); }
    public function stream_eof(): bool { return $this->mine ? $this->pos >= strlen(self::$body) : feof($this->real); }
    public function stream_stat(): array|false { return []; }
    public function stream_set_option(int $o, int $a, ?int $b): bool { return false; }
    public function stream_close(): void { if ($this->real) { fclose($this->real); } }
}
function withBody(array $body, callable $fn) {
    BodyStream::$body = json_encode($body);
    stream_wrapper_unregister('php');
    stream_wrapper_register('php', BodyStream::class);
    try { return $fn(); } finally { stream_wrapper_restore('php'); }
}

/** Level 1: no interface; records every by-name call through __call. */
abstract class L1Base implements ModuleInterface {
    public const RET = ['ok' => 1, 'url' => 'u', 'token' => 't'];
    public static function claim(): string { return ''; }
    public function __call(string $n, array $a): array { Rec::$calls[] = [$n, $a]; return self::RET; }
}
final class L1Share extends L1Base { public static function id(): string { return 'share'; } }
final class L1Intake extends L1Base { public static function id(): string { return 'intake'; } }
final class L1Versioning extends L1Base { public static function id(): string { return 'versioning'; } }
final class L1Webhooks extends L1Base { public static function id(): string { return 'webhooks'; } }
final class L1Ai extends L1Base { public static function id(): string { return 'ai'; } }
final class L1Ocr extends L1Base { public static function id(): string { return 'ocr'; } }
final class L1Backup extends L1Base { public static function id(): string { return 'backup'; } }
final class L1C2pa extends L1Base { public static function id(): string { return 'c2pa'; } }

/** Level 2: implements the interface for real; records what it was handed. */
trait L2 {
    public static function claim(): string { return ''; }
    public static function coreApi(): int { return ModuleHost::API; }
    private function r(string $n, array $a): array { Rec::$calls[] = [$n, $a]; Rec::$mailer = $a[0]->mailer(); return L1Base::RET; }
}
final class L2Share implements VersionedModuleInterface, M\ShareProvider {
    use L2; public static function id(): string { return 'share'; }
    public function createShareWithHost(ModuleHost $h, array $b): array { return $this->r(__FUNCTION__, func_get_args()); }
    public function listSharesWithHost(ModuleHost $h, string $d): array { return $this->r(__FUNCTION__, func_get_args()); }
    public function revokeShareWithHost(ModuleHost $h, string $d, string $j): array { return $this->r(__FUNCTION__, func_get_args()); }
    public function analyticsWithHost(ModuleHost $h, string $d, string $j, int $l, int $o, ?string $e): array { return $this->r(__FUNCTION__, func_get_args()); }
}
final class L2Intake implements VersionedModuleInterface, M\IntakeProvider {
    use L2; public static function id(): string { return 'intake'; }
    public function createPortalWithHost(ModuleHost $h, array $b): array { return $this->r(__FUNCTION__, func_get_args()); }
    public function listPortalsWithHost(ModuleHost $h, string $d): array { return $this->r(__FUNCTION__, func_get_args()); }
    public function revokePortalWithHost(ModuleHost $h, string $d, string $j): array { return $this->r(__FUNCTION__, func_get_args()); }
    public function analyticsWithHost(ModuleHost $h, string $d, string $j, int $l, int $o, ?string $e): array { return $this->r(__FUNCTION__, func_get_args()); }
}
final class L2Versioning implements VersionedModuleInterface, M\VersioningProvider {
    use L2; public static function id(): string { return 'versioning'; }
    public function listVersionsWithHost(ModuleHost $h, string $d, string $p): array { return $this->r(__FUNCTION__, func_get_args()); }
    public function restoreWithHost(ModuleHost $h, string $d, string $p, string $v): array { return $this->r(__FUNCTION__, func_get_args()); }
}
final class L2Webhooks implements VersionedModuleInterface, M\WebhookDispatcher {
    use L2; public static function id(): string { return 'webhooks'; }
    public function testWithHost(ModuleHost $h): array { return $this->r(__FUNCTION__, func_get_args()); }
}
final class L2Ai implements VersionedModuleInterface, M\AiVisionProvider {
    use L2; public static function id(): string { return 'ai'; }
    public function runWithHost(ModuleHost $h, array $b): array { return $this->r(__FUNCTION__, func_get_args()); }
}
final class L2Ocr implements VersionedModuleInterface, M\OcrProvider {
    use L2; public static function id(): string { return 'ocr'; }
    public function runWithHost(ModuleHost $h, array $b): array { return $this->r(__FUNCTION__, func_get_args()); }
}
final class L2Backup implements VersionedModuleInterface, M\BackupProvider {
    use L2; public static function id(): string { return 'backup'; }
    public function runWithHost(ModuleHost $h, array $b): array { return $this->r(__FUNCTION__, func_get_args()); }
}
final class L2C2pa implements VersionedModuleInterface, M\C2paProvider {
    use L2; public static function id(): string { return 'c2pa'; }
    public function verifyWithHost(ModuleHost $h, array $b): array { return $this->r(__FUNCTION__, func_get_args()); }
    public function signWithHost(ModuleHost $h, array $b): array { return $this->r(__FUNCTION__, func_get_args()); }
}
/** A real claim() so the claim layer is reachable at unit level. */
final class ShareClaimed implements VersionedModuleInterface, M\ShareProvider {
    public static function id(): string { return 'share'; }
    public static function claim(): string { return 'allow_share'; }
    public static function coreApi(): int { return ModuleHost::API; }
    public function createShareWithHost(ModuleHost $h, array $b): array { return []; }
    public function listSharesWithHost(ModuleHost $h, string $d): array { Rec::$calls[] = ['claimed ran']; return []; }
    public function revokeShareWithHost(ModuleHost $h, string $d, string $j): array { return []; }
    public function analyticsWithHost(ModuleHost $h, string $d, string $j, int $l, int $o, ?string $e): array { return []; }
}
/** Implements the interface but declares no level: stays on the by-name path. */
final class ShareUnversionedImpl implements ModuleInterface, M\ShareProvider {
    public static function id(): string { return 'share'; }
    public static function claim(): string { return ''; }
    public function createShareWithHost(ModuleHost $h, array $b): array { Rec::$calls[] = ['WRONG v2']; return []; }
    public function listSharesWithHost(ModuleHost $h, string $d): array { Rec::$calls[] = ['WRONG v2']; return []; }
    public function revokeShareWithHost(ModuleHost $h, string $d, string $j): array { return []; }
    public function analyticsWithHost(ModuleHost $h, string $d, string $j, int $l, int $o, ?string $e): array { return []; }
    public function listShares($d, $c, string $disk): array { Rec::$calls[] = ['by-name']; return []; }
}
/** The old method exists but is not callable from outside. */
final class SharePrivateLegacy implements ModuleInterface {
    public static function id(): string { return 'share'; }
    public static function claim(): string { return ''; }
    private function listShares($d, $c, string $disk): array { return []; }
}

// ── fixture ────────────────────────────────────────────────────────────────

$root = sys_get_temp_dir() . '/ff-md-' . bin2hex(random_bytes(4));
mkdir($root, 0755, true);
register_shutdown_function(static function () use ($root) { exec('rm -rf ' . escapeshellarg($root)); });
$dm = new DiskManager(['local' => ['driver' => 'local', 'root' => $root, 'url' => '/storage']]);
$meta = new StorageMetadataHandler($dm);
$secret = str_repeat('s', 40);
$_ENV['FLUXFILES_SECRET'] = $secret;

function ctx(DiskManager $dm, $meta, string $secret, ?Claims $claims = null): RouteContext {
    $claims ??= new Claims('u1', ['read', 'write', 'delete'], ['local'], 'users/1', 50, null, 0, false);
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
    M\AiVisionProvider::class => ['runWithHost'],
    M\OcrProvider::class => ['runWithHost'],
    M\VirusScanner::class => ['scanPath'],
    M\BackupProvider::class => ['runWithHost'],
    M\C2paProvider::class => ['verifyWithHost', 'signWithHost'],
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

/** The level-1 method names core called by name before this contract, per interface. */
$level1 = [
    M\ShareProvider::class => ['createShare', 'listShares', 'revokeShare', 'analytics'],
    M\IntakeProvider::class => ['createPortal', 'listPortals', 'revokePortal', 'analytics'],
    M\VersioningProvider::class => ['listVersions', 'restore'],
    M\WebhookDispatcher::class => ['test'],
    M\AiVisionProvider::class => ['run'],
    M\OcrProvider::class => ['run'],
    M\BackupProvider::class => ['run'],
    M\C2paProvider::class => ['verify', 'sign'],
];

test('every level-1 name has a distinct <name>WithHost twin and the interface never declares the level-1 name', function () use ($level1) {
    foreach ($level1 as $iface => $names) {
        $have = array_map(fn ($m) => $m->getName(), (new ReflectionClass($iface))->getMethods());
        foreach ($names as $name) {
            assertTrue(!in_array($name, $have, true), "{$iface} must not declare level-1 name {$name}");
            assertTrue(in_array($name . 'WithHost', $have, true), "{$iface} lacks {$name}WithHost");
        }
        foreach ($have as $m) {
            assertTrue(in_array(substr($m, 0, -8), $names, true), "{$iface}::{$m} has no level-1 counterpart");
        }
    }
});

test('a class can implement a capability interface AND keep its level-1 methods (the naming rule works)', function () {
    $r = new ReflectionClass(ShareV2::class);
    assertTrue($r->implementsInterface(M\ShareProvider::class) && $r->hasMethod('listShares') && $r->hasMethod('listSharesWithHost'));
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

test('ModuleDispatch::host() builds a wired host for the request', function () use ($dm, $meta, $secret) {
    $c = ctx($dm, $meta, $secret);
    $host = ModuleDispatch::host($c);
    assertTrue($host->claims() === $c->claims);
    assertEqual($secret, $host->streamSecret());
    $host->audit('probe', 'local', 'users/1/a.txt', 'd');
});


// ── table-driven parity: every handler, both levels ───────────────────────

$SECRET = $secret;
$rows = [
    // label, handler, id, GET, body, [level-1 name, level-1 args], [level-2 name, level-2 args]
    ['versions', [ModuleHandlers::class, 'versions'], 'versioning', ['disk' => 'local', 'path' => 'a.txt'], [],
        ['listVersions', ['@fm', '@dm', '@claims', 'local', 'a.txt', '@meta']], ['listVersionsWithHost', ['@host', 'local', 'a.txt']]],
    ['versionRestore', [ModuleHandlers::class, 'versionRestore'], 'versioning', [], ['disk' => 'local', 'path' => 'a.txt', 'version_id' => 'v1'],
        ['restore', ['@fm', '@dm', '@claims', 'local', 'a.txt', 'v1', '@meta']], ['restoreWithHost', ['@host', 'local', 'a.txt', 'v1']]],
    ['webhookTest', [ModuleHandlers::class, 'webhookTest'], 'webhooks', [], [],
        ['test', ['@claims', $SECRET]], ['testWithHost', ['@host']]],
    ['aiVision', [ModuleHandlers::class, 'aiVision'], 'ai', [], ['path' => 'a.png', 'mode' => 'tags'],
        ['run', ['@fm', '@dm', '@opt', '@claims', ['path' => 'a.png', 'mode' => 'tags']]], ['runWithHost', ['@host', ['path' => 'a.png', 'mode' => 'tags']]]],
    ['ocr', [ModuleHandlers::class, 'ocr'], 'ocr', [], ['path' => 'a.png', 'lang' => 'eng'],
        ['run', ['@fm', '@dm', '@claims', ['path' => 'a.png', 'lang' => 'eng']]], ['runWithHost', ['@host', ['path' => 'a.png', 'lang' => 'eng']]]],
    ['backup', [ModuleHandlers::class, 'backup'], 'backup', [], ['disk' => 'local', 'target' => 'b'],
        ['run', ['@fm', '@dm', '@claims', ['disk' => 'local', 'target' => 'b']]], ['runWithHost', ['@host', ['disk' => 'local', 'target' => 'b']]]],
    ['c2paVerify', [ModuleHandlers::class, 'c2paVerify'], 'c2pa', [], ['path' => 'a.jpg'],
        ['verify', ['@fm', '@dm', '@claims', ['path' => 'a.jpg']]], ['verifyWithHost', ['@host', ['path' => 'a.jpg']]]],
    ['c2paSign', [ModuleHandlers::class, 'c2paSign'], 'c2pa', [], ['path' => 'a.jpg'],
        ['sign', ['@fm', '@dm', '@claims', ['path' => 'a.jpg']]], ['signWithHost', ['@host', ['path' => 'a.jpg']]]],
    ['share', [SharingHandlers::class, 'share'], 'share', [], ['path' => 'a.txt', 'ttl' => 60],
        ['createShare', ['@fm', '@dm', '@claims', $SECRET, ['path' => 'a.txt', 'ttl' => 60]]], ['createShareWithHost', ['@host', ['path' => 'a.txt', 'ttl' => 60]]]],
    ['shareList', [SharingHandlers::class, 'shareList'], 'share', ['disk' => 'local'], [],
        ['listShares', ['@dm', '@claims', 'local']], ['listSharesWithHost', ['@host', 'local']]],
    ['shareRevoke', [SharingHandlers::class, 'shareRevoke'], 'share', [], ['disk' => 'local', 'jti' => 'j1'],
        ['revokeShare', ['@dm', '@claims', 'local', 'j1']], ['revokeShareWithHost', ['@host', 'local', 'j1']]],
    ['shareAnalytics', [SharingHandlers::class, 'shareAnalytics'], 'share', ['disk' => 'local', 'jti' => 'j1', 'limit' => '7', 'offset' => '3', 'event' => 'view'], [],
        ['analytics', ['@dm', '@claims', 'local', 'j1', 7, 3, 'view']], ['analyticsWithHost', ['@host', 'local', 'j1', 7, 3, 'view']]],
    ['intake', [SharingHandlers::class, 'intake'], 'intake', [], ['path' => 'in', 'ttl' => 60],
        ['createPortal', ['@fm', '@dm', '@claims', $SECRET, ['path' => 'in', 'ttl' => 60], null, '@fn']], ['createPortalWithHost', ['@host', ['path' => 'in', 'ttl' => 60]]]],
    ['intakeList', [SharingHandlers::class, 'intakeList'], 'intake', ['disk' => 'local'], [],
        ['listPortals', ['@dm', '@claims', 'local']], ['listPortalsWithHost', ['@host', 'local']]],
    ['intakeRevoke', [SharingHandlers::class, 'intakeRevoke'], 'intake', [], ['disk' => 'local', 'jti' => 'j9'],
        ['revokePortal', ['@dm', '@claims', 'local', 'j9']], ['revokePortalWithHost', ['@host', 'local', 'j9']]],
    ['intakeAnalytics', [SharingHandlers::class, 'intakeAnalytics'], 'intake', ['disk' => 'local', 'jti' => 'j9'], [],
        ['analytics', ['@dm', '@claims', 'local', 'j9', 100, 0, null]], ['analyticsWithHost', ['@host', 'local', 'j9', 100, 0, null]]],
];

/** Replace core objects by tags, asserting they are THE request's instances. */
function tagArgs(array $args, RouteContext $c): array {
    $out = [];
    foreach ($args as $a) {
        if ($a instanceof ModuleHost) { assertTrue($a->claims() === $c->claims, 'host carries the request claims'); $out[] = '@host'; }
        elseif ($a instanceof FileManager) { assertTrue($a === $c->fm, 'the request FileManager'); $out[] = '@fm'; }
        elseif ($a instanceof DiskManager) { assertTrue($a === $c->diskManager, 'the request DiskManager'); $out[] = '@dm'; }
        elseif ($a instanceof Claims) { assertTrue($a === $c->claims, 'the request Claims'); $out[] = '@claims'; }
        elseif ($a === $c->metaRepo) { $out[] = '@meta'; }
        elseif ($a instanceof \FluxFiles\ImageOptimizer) { $out[] = '@opt'; }
        elseif ($a instanceof \Closure) { $out[] = '@fn'; }
        else { $out[] = $a; }
    }
    return $out;
}

test('parity: every handler hands a level-1 and a level-2 module the same request values (16 routes)', function () use ($rows, $dm, $meta, $secret) {
    assertEqual(16, count($rows));
    foreach ($rows as [$label, $handler, $id, $get, $body, $v1, $v2]) {
        foreach ([1 => [$v1, 'L1'], 2 => [$v2, 'L2']] as $level => [$expect, $prefix]) {
            ModuleRegistry::reset();
            Rec::$calls = [];
            useModule($id, $prefix . ucfirst($id));
            $_GET = $get;
            $c = ctx($dm, $meta, $secret);
            $res = withBody($body, fn () => $handler($c));
            assertEqual(L1Base::RET, array_intersect_key($res, L1Base::RET), "{$label} L{$level}: the module's result is returned");
            assertEqual(1, count(Rec::$calls), "{$label} L{$level}: exactly one module call");
            [$name, $args] = Rec::$calls[0];
            assertEqual($expect[0], $name, "{$label} L{$level}: method");
            assertEqual($expect[1], tagArgs($args, $c), "{$label} L{$level}: arguments");
        }
    }
});

test('parity: the body each level sees is the request body even when the module ignores it (stream wrapper sanity)', function () use ($dm, $meta, $secret) {
    useModule('ocr', L2Ocr::class);
    $c = ctx($dm, $meta, $secret);
    withBody(['path' => 'zzz.png'], fn () => ModuleHandlers::ocr($c));
    assertEqual(['path' => 'zzz.png'], Rec::$calls[0][1][1]);
});

test('the claim layer: a module with a real claim() answers 403 <claim>_forbidden, and runs once the token has it', function () use ($dm, $meta, $secret) {
    useModule('share', ShareClaimed::class);
    $_GET = ['disk' => 'local'];
    $without = ctx($dm, $meta, $secret);
    assertEqual('allow_share_forbidden', apiCode(fn () => SharingHandlers::shareList($without)));
    assertEqual([], Rec::$calls, 'the module did not run');
    $with = ctx($dm, $meta, $secret, Claims::fromJwtPayload((object) ['sub' => 'u1', 'perms' => ['read'], 'disks' => ['local'], 'prefix' => 'users/1', 'allow_share' => true]));
    SharingHandlers::shareList($with);
    assertEqual([['claimed ran']], Rec::$calls);
});

test('a class that implements the interface without declaring level 2 stays on the by-name path', function () use ($dm, $meta, $secret) {
    useModule('share', ShareUnversionedImpl::class);
    $_GET = ['disk' => 'local'];
    SharingHandlers::shareList(ctx($dm, $meta, $secret));
    assertEqual([['by-name']], Rec::$calls);
});

test('a private level-1 method is not callable: 501 module_update_required, not an Error', function () use ($dm, $meta, $secret) {
    useModule('share', SharePrivateLegacy::class);
    assertEqual('module_update_required', apiCode(fn () => SharingHandlers::shareList(ctx($dm, $meta, $secret))));
});

test('virus: a working level-1 module is called with the file path through scanForViruses', function () use ($dm, $meta, $secret) {
    useModule('virus', VirusV1::class);
    $c = ctx($dm, $meta, $secret);
    $c->fm->upload('local', '', ['name' => 'clean.txt', 'tmp_name' => tempnam(sys_get_temp_dir(), 'ffv'), 'size' => 0, 'error' => 0, 'type' => 'text/plain'], true);
    $res = withBody(['disk' => 'local', 'path' => 'clean.txt'], fn () => ModuleHandlers::virusScan($c));
    assertEqual(1, count(Rec::$calls), 'scanPath ran once');
    assertTrue(str_starts_with(Rec::$calls[0][1], 'ffscan'), 'on a local scan copy');
    assertTrue(is_array($res));
});

test('virus: an installed module without scanPath is 501 module_update_required', function () use ($dm, $meta, $secret) {
    useModule('virus', ShareBare::class);
    assertEqual('module_update_required', apiCode(fn () => withBody(['disk' => 'local', 'path' => 'x'], fn () => ModuleHandlers::virusScan(ctx($dm, $meta, $secret)))));
});

test('nothing precedes the gate: the mailer is built only after the licence/claim layers pass', function () use ($dm, $meta, $secret) {
    $built = 0;
    $thunk = function () use (&$built) { $built++; return null; };
    ModuleRegistry::register('share', L2Share::class);
    ModuleRegistry::setLicenseResolver(static fn () => new class implements LicenseCheckInterface {
        public function licensed(string $module): bool { return false; }
        public function status(): string { return 'free'; }
        public function info(): array { return ['status' => 'free']; }
    });
    $c = ctx($dm, $meta, $secret);
    assertEqual('license_required', apiCode(fn () => ModuleDispatch::call($c, 'share', M\ShareProvider::class, 'listShares', fn () => 1, fn () => 1, $thunk)));
    assertEqual(0, $built, 'not built when unlicensed');
    ModuleRegistry::reset();
    useModule('share', L1Share::class);
    $c = ctx($dm, $meta, $secret); // the licence is cached per request context
    ModuleDispatch::call($c, 'share', M\ShareProvider::class, 'listShares', fn () => 1, fn () => 1, $thunk);
    assertEqual(1, $built, 'built once the gate passed');
});

test('intake send_now: the transport reaches a level-2 host and a level-1 module; without send_now it is null', function () use ($dm, $meta, $secret) {
    $_ENV['FLUXFILES_MAIL_TRANSPORT'] = 'log';
    try {
        foreach (['L2Intake', 'L1Intake'] as $cls) {
            foreach ([true, false] as $sendNow) {
                ModuleRegistry::reset();
                Rec::$calls = [];
                Rec::$mailer = null;
                useModule('intake', $cls);
                $c = ctx($dm, $meta, $secret);
                withBody(['path' => 'in', 'request' => ['send_now' => $sendNow]], fn () => SharingHandlers::intake($c));
                $got = $cls === 'L2Intake' ? Rec::$mailer : Rec::$calls[0][1][5];
                assertEqual($sendNow, $got !== null, "{$cls} send_now={$sendNow}");
            }
        }
    } finally {
        unset($_ENV['FLUXFILES_MAIL_TRANSPORT']);
    }
});

// ── the level-1 branches are counted ──────────────────────────────────────

test('level-1 branches carry the marker and the count is pinned (delete them all in 2.0)', function () {
    $n = 0;
    foreach (glob(__DIR__ . '/../../api/Http/Handlers/*.php') as $f) {
        $n += substr_count((string) file_get_contents($f), '// level-1, remove in 2.0');
    }
    assertEqual(3, $n, 'markers in api/Http/Handlers (ModuleDispatch call + server + virus). Update when a call site moves');
});

echo "\n";
echo $failed === 0 ? "{$green}All {$passed} tests passed{$reset}\n" : "{$red}{$failed} failed{$reset}, {$passed} passed\n";
exit($failed === 0 ? 0 : 1);
