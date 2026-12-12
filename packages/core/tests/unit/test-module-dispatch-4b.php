<?php

/**
 * Module contract step 4b-1 (docs/design/MODULE-CONTRACT-DESIGN.md): the audit-export,
 * legal-hold and sso capability interfaces, plus the level-2 twins of the retention and
 * fixity capability interfaces. Locks in that
 *  - each new interface declares exactly the methods core calls, takes ModuleHost first
 *    (SsoProvider: nothing, it is pre-auth) and never leaks FileManager/DiskManager/Claims;
 *  - the released RetentionProviderInterface / FixityProviderInterface were NOT changed
 *    (a changed signature is a compile-time fatal for every installed module);
 *  - every route reaches a level-2 module through its interface and a level-1 module by name
 *    with the same request values and the same request-scoped instances;
 *  - the gate (501/402/403) runs before any module code, a module with neither path gets
 *    501 module_update_required, and the pre-auth SSO routes keep their order
 *    (SSO_ENABLED, rate limit, gate, module) byte for byte.
 *
 * Usage: php tests/unit/test-module-dispatch-4b.php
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
use FluxFiles\FixityProviderInterface;
use FluxFiles\Http\Handlers\ComplianceHandlers;
use FluxFiles\Http\Handlers\ModuleDispatch;
use FluxFiles\Http\Handlers\RouteContext;
use FluxFiles\LicenseCheckInterface;
use FluxFiles\ModuleHost;
use FluxFiles\ModuleInterface;
use FluxFiles\ModuleRegistry;
use FluxFiles\Module as M;
use FluxFiles\QuotaManager;
use FluxFiles\RetentionProviderInterface;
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
    Rec::$ret = null;
    $_GET = [];
}
function assertEqual($e, $a, string $m = ''): void { if ($e !== $a) throw new \RuntimeException(($m !== '' ? $m . ': ' : '') . 'expected ' . json_encode($e) . ' got ' . json_encode($a)); }
function assertTrue($c, string $m = ''): void { if (!$c) throw new \RuntimeException($m ?: 'expected true'); }
function apiCode(callable $fn): string {
    try { $fn(); } catch (ApiException $e) { return (string) $e->getErrorCode(); }
    return '';
}

final class Rec { public static array $calls = []; public static ?array $ret = null; }

final class LicAll implements LicenseCheckInterface {
    public function licensed(string $module): bool { return true; }
    public function status(): string { return 'active'; }
    public function info(): array { return ['edition' => 'enterprise', 'status' => 'active', 'modules' => []]; }
}
final class LicNone implements LicenseCheckInterface {
    public function licensed(string $module): bool { return false; }
    public function status(): string { return 'free'; }
    public function info(): array { return ['status' => 'free']; }
}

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

const RET = ['ok' => 1, 'items' => [], 'changed_unexplained' => [], 'missing_unexplained' => []];

/** Level 1: no VersionedModuleInterface; the old interfaces + by-name methods core always called. */
final class L1AuditExport implements ModuleInterface, FixityProviderInterface {
    public static function id(): string { return 'audit-export'; }
    public static function claim(): string { return ''; }
    public function export(AuditLogStorage $a, Claims $c, array $f, string $fmt): void { Rec::$calls[] = ['export', func_get_args()]; }
    public function purge($meta, Claims $c, string $disk, int $before): array { Rec::$calls[] = ['purge', func_get_args()]; return RET; }
    public function runFixityCheck(FileManager $fm, string $disk, $rows, int $budget = 1073741824, bool $rebaseline = false): array { Rec::$calls[] = ['runFixityCheck', func_get_args()]; return RET; }
}
final class L1LegalHold implements ModuleInterface, RetentionProviderInterface {
    public static function id(): string { return 'legal-hold'; }
    public static function claim(): string { return ''; }
    public function place($meta, DiskManager $d, Claims $c, string $disk, string $path, string $reason): array { Rec::$calls[] = ['place', func_get_args()]; return RET; }
    public function release($meta, Claims $c, string $disk, string $id, string $reason): array { Rec::$calls[] = ['release', func_get_args()]; return RET; }
    public function list($meta, Claims $c, string $disk, bool $inc): array { Rec::$calls[] = ['list', func_get_args()]; return RET; }
    public function runRetention(FileManager $fm, string $disk, bool $dryRun, int $max = 500): array { Rec::$calls[] = ['runRetention', func_get_args()]; return Rec::$ret ?? RET; }
}
/** Level 2: only the new interfaces, none of the level-1 methods. */
final class L2AuditExport implements VersionedModuleInterface, M\AuditExportProvider, M\FixityProvider {
    public static function id(): string { return 'audit-export'; }
    public static function claim(): string { return ''; }
    public static function coreApi(): int { return ModuleHost::API; }
    public function exportWithHost(ModuleHost $h, array $f, string $fmt): void { Rec::$calls[] = ['exportWithHost', func_get_args()]; }
    public function purgeWithHost(ModuleHost $h, string $disk, int $before): array { Rec::$calls[] = ['purgeWithHost', func_get_args()]; return RET; }
    public function runFixityCheckWithHost(ModuleHost $h, string $disk, $rows, int $budget, bool $rebaseline): array { Rec::$calls[] = ['runFixityCheckWithHost', func_get_args()]; return RET; }
}
final class L2LegalHold implements VersionedModuleInterface, M\LegalHoldProvider, M\RetentionProvider {
    public static function id(): string { return 'legal-hold'; }
    public static function claim(): string { return ''; }
    public static function coreApi(): int { return ModuleHost::API; }
    public function placeWithHost(ModuleHost $h, string $disk, string $path, string $reason): array { Rec::$calls[] = ['placeWithHost', func_get_args()]; return RET; }
    public function releaseWithHost(ModuleHost $h, string $disk, string $id, string $reason): array { Rec::$calls[] = ['releaseWithHost', func_get_args()]; return RET; }
    public function listWithHost(ModuleHost $h, string $disk, bool $inc): array { Rec::$calls[] = ['listWithHost', func_get_args()]; return RET; }
    public function runRetentionWithHost(ModuleHost $h, string $disk, bool $dryRun, int $max = 500): array { Rec::$calls[] = ['runRetentionWithHost', func_get_args()]; return Rec::$ret ?? RET; }
}
/** Has the by-name methods but not the released interfaces: retention/fixity were always gated by them. */
final class MethodsOnlyAudit implements ModuleInterface {
    public static function id(): string { return 'audit-export'; }
    public static function claim(): string { return ''; }
    public function runFixityCheck(FileManager $fm, string $disk, $rows, int $budget = 1073741824, bool $rebaseline = false): array { Rec::$calls[] = ['WRONG']; return RET; }
}
final class MethodsOnlyHold implements ModuleInterface {
    public static function id(): string { return 'legal-hold'; }
    public static function claim(): string { return ''; }
    public function runRetention(FileManager $fm, string $disk, bool $dryRun): array { Rec::$calls[] = ['WRONG']; return RET; }
}
/** A level-1 fixity that predates $rebaseline. */
final class OldFixity implements ModuleInterface, FixityProviderInterface {
    public static function id(): string { return 'audit-export'; }
    public static function claim(): string { return ''; }
    public function runFixityCheck(FileManager $fm, string $disk, $rows, int $budget = 1073741824): array { Rec::$calls[] = ['ran']; return RET; }
}
final class BareAudit implements ModuleInterface {
    public static function id(): string { return 'audit-export'; }
    public static function claim(): string { return ''; }
}
final class BareHold implements ModuleInterface {
    public static function id(): string { return 'legal-hold'; }
    public static function claim(): string { return ''; }
}
final class HoldFuture implements VersionedModuleInterface {
    public static function id(): string { return 'legal-hold'; }
    public static function claim(): string { return ''; }
    public static function coreApi(): int { return ModuleHost::API + 1; }
    public function place(...$a): array { Rec::$calls[] = ['FUTURE ran']; return []; }
}
/** Implements the interfaces but declares no level: stays on the by-name path. */
final class UnversionedHold implements ModuleInterface, M\LegalHoldProvider {
    public static function id(): string { return 'legal-hold'; }
    public static function claim(): string { return ''; }
    public function placeWithHost(ModuleHost $h, string $disk, string $path, string $reason): array { Rec::$calls[] = ['WRONG v2']; return []; }
    public function releaseWithHost(ModuleHost $h, string $disk, string $id, string $reason): array { return []; }
    public function listWithHost(ModuleHost $h, string $disk, bool $inc): array { return []; }
    public function place($meta, DiskManager $d, Claims $c, string $disk, string $path, string $reason): array { Rec::$calls[] = ['by-name']; return RET; }
}
/** A real claim() so the claim layer is reachable at unit level. */
final class ClaimedHold implements VersionedModuleInterface, M\LegalHoldProvider {
    public static function id(): string { return 'legal-hold'; }
    public static function claim(): string { return 'allow_legal_hold'; }
    public static function coreApi(): int { return ModuleHost::API; }
    public function placeWithHost(ModuleHost $h, string $disk, string $path, string $reason): array { Rec::$calls[] = ['claimed ran']; return RET; }
    public function releaseWithHost(ModuleHost $h, string $disk, string $id, string $reason): array { return []; }
    public function listWithHost(ModuleHost $h, string $disk, bool $inc): array { return []; }
}
final class L1Sso implements ModuleInterface {
    public static function id(): string { return 'sso'; }
    public static function claim(): string { return ''; }
    public function login(string $r): void {}
    public function callback(string $c, string $s): void {}
    public function exchange(string $t): array { return []; }
}
final class L2Sso implements VersionedModuleInterface, M\SsoProvider {
    public static function id(): string { return 'sso'; }
    public static function claim(): string { return ''; }
    public static function coreApi(): int { return ModuleHost::API; }
    public function login(string $r): void {}
    public function callback(string $c, string $s): void {}
    public function exchange(#[\SensitiveParameter] string $t): array { return []; }
}
/** Implements the interface at level 1 and has only SOME methods callable: only login exists by name. */
final class PartialSso implements ModuleInterface {
    public static function id(): string { return 'sso'; }
    public static function claim(): string { return ''; }
    public function login(string $r): void {}
}
final class SsoFuture implements VersionedModuleInterface {
    public static function id(): string { return 'sso'; }
    public static function claim(): string { return ''; }
    public static function coreApi(): int { return ModuleHost::API + 1; }
    public function login(string $r): void { Rec::$calls[] = ['FUTURE ran']; }
}
final class UnversionedSso implements ModuleInterface, M\SsoProvider {
    public static function id(): string { return 'sso'; }
    public static function claim(): string { return ''; }
    public function login(string $r): void {}
    public function callback(string $c, string $s): void {}
    public function exchange(#[\SensitiveParameter] string $t): array { return []; }
}
final class PrivateSso implements VersionedModuleInterface {
    public static function id(): string { return 'sso'; }
    public static function claim(): string { return ''; }
    public static function coreApi(): int { return 1; }
    private function login(string $r): void {}
}
final class BareSso implements ModuleInterface {
    public static function id(): string { return 'sso'; }
    public static function claim(): string { return ''; }
}

$root = sys_get_temp_dir() . '/ff-md4-' . bin2hex(random_bytes(4));
mkdir($root, 0755, true);
register_shutdown_function(static function () use ($root) { exec('rm -rf ' . escapeshellarg($root)); });
mkdir($root . '-other', 0755, true);
register_shutdown_function(static function () use ($root) { exec('rm -rf ' . escapeshellarg($root . '-other')); });
$dm = new DiskManager(['local' => ['driver' => 'local', 'root' => $root, 'url' => '/storage'], 'other' => ['driver' => 'local', 'root' => $root . '-other', 'url' => '/storage2']]);
$meta = new StorageMetadataHandler($dm);
$secret = str_repeat('s', 40);
$_ENV['FLUXFILES_SECRET'] = $secret;

function ctx(DiskManager $dm, $meta, string $secret, ?Claims $claims = null): RouteContext {
    $claims ??= new Claims('u1', ['read', 'write', 'delete', 'audit'], ['local', 'other'], '', 50, null, 0, false);
    $fm = FileManagerFactory::wire(new FileManager($dm, $claims, $meta), $claims, $dm, $meta, $secret);
    return new RouteContext('GET', '/api/fm/audit/export', $fm, $meta, $dm, $claims, new AuditLogStorage($meta, $claims->allowedDisks), new ChunkUploader($dm), new QuotaManager($dm));
}
function useModule(string $id, string $class): void {
    ModuleRegistry::register($id, $class);
    ModuleRegistry::setLicenseResolver(static fn () => new LicAll());
}

echo "\n{$cyan}══ Module contract 4b-1: audit-export, legal-hold, retention, fixity, sso ══{$reset}\n\n";

// ── the interfaces ─────────────────────────────────────────────────────────

$contract = [
    M\AuditExportProvider::class => ['exportWithHost', 'purgeWithHost'],
    M\LegalHoldProvider::class => ['placeWithHost', 'releaseWithHost', 'listWithHost'],
    M\RetentionProvider::class => ['runRetentionWithHost'],
    M\FixityProvider::class => ['runFixityCheckWithHost'],
    M\SsoProvider::class => ['login', 'callback', 'exchange'],
];

test('each new capability interface declares exactly the methods core calls', function () use ($contract) {
    foreach ($contract as $iface => $methods) {
        assertTrue(interface_exists($iface), "{$iface} exists");
        $have = array_map(fn ($m) => $m->getName(), (new ReflectionClass($iface))->getMethods());
        sort($have);
        $want = $methods;
        sort($want);
        assertEqual($want, $have, $iface);
    }
});

test('route methods take ModuleHost first; no interface leaks FileManager, DiskManager or Claims; SsoProvider takes no host', function () use ($contract) {
    foreach ($contract as $iface => $methods) {
        foreach ((new ReflectionClass($iface))->getMethods() as $m) {
            $params = $m->getParameters();
            if ($iface === M\SsoProvider::class) {
                foreach ($params as $p) { assertEqual('string', (string) $p->getType(), "{$m->getName()} param"); }
            } else {
                assertTrue(str_ends_with($m->getName(), 'WithHost'), "{$iface}::{$m->getName()} is a <name>WithHost");
                assertEqual(ModuleHost::class, (string) $params[0]->getType(), "{$iface}::{$m->getName()} first param");
            }
            foreach ($params as $p) {
                assertTrue(!in_array((string) $p->getType(), [FileManager::class, DiskManager::class, Claims::class], true), "{$iface}::{$m->getName()} leaks a core service");
            }
        }
    }
});

test('the level-1 names are never declared by the interfaces (a module keeps them as wrappers)', function () {
    $names = [
        M\AuditExportProvider::class => ['export', 'purge'],
        M\LegalHoldProvider::class => ['place', 'release', 'list'],
        M\RetentionProvider::class => ['runRetention'],
        M\FixityProvider::class => ['runFixityCheck'],
    ];
    foreach ($names as $iface => $level1) {
        $have = array_map(fn ($m) => $m->getName(), (new ReflectionClass($iface))->getMethods());
        foreach ($level1 as $n) {
            assertTrue(!in_array($n, $have, true), "{$iface} declares {$n}");
            assertTrue(in_array($n . 'WithHost', $have, true), "{$iface} lacks {$n}WithHost");
        }
    }
});

test('the released interfaces are untouched (changing a signature would fatal every installed module)', function () {
    $sig = fn (string $c, string $m) => implode(',', array_map(fn ($p) => $p->getName(), (new ReflectionMethod($c, $m))->getParameters()));
    assertEqual('fm,disk,auditEntries,budgetBytes', $sig(FixityProviderInterface::class, 'runFixityCheck'));
    assertEqual('fm,disk,dryRun,maxActions', $sig(RetentionProviderInterface::class, 'runRetention'));
    assertEqual(['runFixityCheck'], array_map(fn ($m) => $m->getName(), (new ReflectionClass(FixityProviderInterface::class))->getMethods()));
    assertEqual(['runRetention'], array_map(fn ($m) => $m->getName(), (new ReflectionClass(RetentionProviderInterface::class))->getMethods()));
});

test('the nine interfaces frozen in 4a still declare exactly their 4a methods', function () {
    $frozen = [
        M\ShareProvider::class => 4, M\IntakeProvider::class => 4, M\VersioningProvider::class => 2, M\WebhookDispatcher::class => 1,
        M\AiVisionProvider::class => 1, M\OcrProvider::class => 1, M\VirusScanner::class => 1, M\BackupProvider::class => 1, M\C2paProvider::class => 2,
    ];
    foreach ($frozen as $iface => $n) {
        assertEqual($n, count((new ReflectionClass($iface))->getMethods()), $iface);
    }
});

test('a class can implement the new interfaces AND keep its level-1 methods (the naming rule works)', function () {
    assertTrue(method_exists(L2AuditExport::class, 'exportWithHost') && (new ReflectionClass(L1AuditExport::class))->hasMethod('export'));
    $r = new ReflectionClass(UnversionedHold::class);
    assertTrue($r->implementsInterface(M\LegalHoldProvider::class) && $r->hasMethod('place') && $r->hasMethod('placeWithHost'));
});

// ── ModuleHost::auditEntries ───────────────────────────────────────────────

test('ModuleHost::auditEntries equals what the level-1 route read (AuditLogStorage::exportAll)', function () use ($dm, $meta, $secret) {
    $c = ctx($dm, $meta, $secret);
    $c->auditLog->log('u1', 'upload', 'local', 'a.txt');
    $c->auditLog->log('u2', 'delete', 'local', 'b.txt');
    $host = ModuleDispatch::host($c);
    foreach ([[], ['action' => 'delete'], ['actor' => 'u1'], ['path' => 'a.txt']] as $f) {
        assertEqual($c->auditLog->exportAll($c->claims, $f), $host->auditEntries($f), json_encode($f));
    }
    assertEqual(2, count($host->auditEntries()));
});

// ── table-driven parity ────────────────────────────────────────────────────

const GB = 1073741824;
$noFilters = ['action' => null, 'from' => null, 'to' => null, 'path' => null, 'actor' => null];
$rows = [
    // label, handler, id, GET, body, [level-1 name, args], [level-2 name, args], list of the result is returned?
    ['auditExport', [ComplianceHandlers::class, 'auditExportRun'], 'audit-export', ['format' => 'csv', 'action' => 'upload', 'from' => '5'], [],
        ['export', ['@audit', '@claims', ['action' => 'upload', 'from' => '5'] + $noFilters, 'csv']], ['exportWithHost', ['@host', ['action' => 'upload', 'from' => '5'] + $noFilters, 'csv']]],
    ['auditExport default', [ComplianceHandlers::class, 'auditExportRun'], 'audit-export', [], [],
        ['export', ['@audit', '@claims', $noFilters, 'ndjson']], ['exportWithHost', ['@host', $noFilters, 'ndjson']]],
    ['auditPurge', [ComplianceHandlers::class, 'auditPurge'], 'audit-export', [], ['disk' => 'local', 'before' => 1000],
        ['purge', ['@meta', '@claims', 'local', 1000]], ['purgeWithHost', ['@host', 'local', 1000]]],
    ['fixityCheck', [ComplianceHandlers::class, 'fixityCheck'], 'audit-export', [], ['disk' => 'local'],
        ['runFixityCheck', ['@fm', 'local', '@fn', GB, false]], ['runFixityCheckWithHost', ['@host', 'local', '@fn', GB, false]]],
    ['fixityCheck rebaseline', [ComplianceHandlers::class, 'fixityCheck'], 'audit-export', [], ['disk' => 'local', 'rebaseline' => true],
        ['runFixityCheck', ['@fm', 'local', '@fn', GB, true]], ['runFixityCheckWithHost', ['@host', 'local', '@fn', GB, true]]],
    ['retentionRun', [ComplianceHandlers::class, 'retentionRun'], 'legal-hold', [], ['disk' => 'local'],
        ['runRetention', ['@fm', 'local', true]], ['runRetentionWithHost', ['@host', 'local', true]]],
    ['retentionRun live', [ComplianceHandlers::class, 'retentionRun'], 'legal-hold', [], ['disk' => 'local', 'dry_run' => false],
        ['runRetention', ['@fm', 'local', false]], ['runRetentionWithHost', ['@host', 'local', false]]],
    ['hold', [ComplianceHandlers::class, 'hold'], 'legal-hold', [], ['disk' => 'local', 'path' => 'a.txt', 'reason' => 'case 7'],
        ['place', ['@meta', '@dm', '@claims', 'local', 'a.txt', 'case 7']], ['placeWithHost', ['@host', 'local', 'a.txt', 'case 7']]],
    ['holdRelease', [ComplianceHandlers::class, 'holdRelease'], 'legal-hold', [], ['disk' => 'local', 'hold_id' => 'h1', 'reason' => 'done'],
        ['release', ['@meta', '@claims', 'local', 'h1', 'done']], ['releaseWithHost', ['@host', 'local', 'h1', 'done']]],
    ['holdList', [ComplianceHandlers::class, 'holdList'], 'legal-hold', ['disk' => 'local', 'include_released' => '1'], [],
        ['list', ['@meta', '@claims', 'local', true]], ['listWithHost', ['@host', 'local', true]]],
    ['holdList default', [ComplianceHandlers::class, 'holdList'], 'legal-hold', [], [],
        ['list', ['@meta', '@claims', 'local', false]], ['listWithHost', ['@host', 'local', false]]],
];

/** Replace core objects by tags, asserting they are THE request's instances. */
function tagArgs(array $args, RouteContext $c): array {
    $out = [];
    foreach ($args as $a) {
        if ($a instanceof ModuleHost) { assertTrue($a->claims() === $c->claims, 'host carries the request claims'); $out[] = '@host'; }
        elseif ($a instanceof FileManager) { assertTrue($a === $c->fm, 'the request FileManager'); $out[] = '@fm'; }
        elseif ($a instanceof DiskManager) { assertTrue($a === $c->diskManager, 'the request DiskManager'); $out[] = '@dm'; }
        elseif ($a instanceof Claims) { assertTrue($a === $c->claims, 'the request Claims'); $out[] = '@claims'; }
        elseif ($a instanceof AuditLogStorage) { assertTrue($a === $c->auditLog, 'the request AuditLogStorage'); $out[] = '@audit'; }
        elseif ($a === $c->metaRepo) { $out[] = '@meta'; }
        elseif ($a instanceof \Closure) { $out[] = '@fn'; }
        else { $out[] = $a; }
    }
    return $out;
}

/** The same table aimed at another disk: a handler that hard-codes `local` fails it. */
$rowsOther = array_values(array_filter($rows, fn ($r) => isset($r[3]['disk']) || isset($r[4]['disk']) || str_starts_with($r[0], 'auditExport')));
array_walk_recursive($rowsOther, static function (&$v) { if ($v === 'local') { $v = 'other'; } });

function runParity(array $rows, string $tag, DiskManager $dm, $meta, string $secret, ?Claims $claims, bool $scoped): void {
    foreach ($rows as [$label, $handler, $id, $get, $body, $v1, $v2]) {
        if ($scoped && $label === 'auditPurge') { continue; } // admin-only: refused for a scoped token (tested below)
        foreach ([1 => [$v1, 'L1'], 2 => [$v2, 'L2']] as $level => [$expect, $prefix]) {
            ModuleRegistry::reset();
            Rec::$calls = [];
            useModule($id, $prefix . ($id === 'legal-hold' ? 'LegalHold' : 'AuditExport'));
            $_GET = $get;
            $c = ctx($dm, $meta, $secret, $claims);
            $res = withBody($body, fn () => $handler($c));
            if ($res !== null) {
                assertEqual(RET['ok'], $res['ok'], "{$tag} {$label} L{$level}: the module's result is returned");
            }
            assertEqual(1, count(Rec::$calls), "{$tag} {$label} L{$level}: exactly one module call");
            [$name, $args] = Rec::$calls[0];
            assertEqual($expect[0], $name, "{$tag} {$label} L{$level}: method");
            assertEqual($expect[1], tagArgs($args, $c), "{$tag} {$label} L{$level}: arguments");
        }
    }
}

test('parity: every compliance route hands a level-1 and a level-2 module the same request values (disk local, unscoped token)', function () use ($rows, $dm, $meta, $secret) {
    assertEqual(11, count($rows));
    runParity($rows, 'local', $dm, $meta, $secret, null, false);
});

test('parity: the same on disk `other` (nothing hard-codes `local`)', function () use ($rowsOther, $dm, $meta, $secret) {
    runParity($rowsOther, 'other', $dm, $meta, $secret, null, false);
});

test('parity: a prefixed (scoped) token reaches the module with its own Claims, on both disks', function () use ($rows, $rowsOther, $dm, $meta, $secret) {
    $scoped = new Claims('u1', ['read', 'write', 'delete', 'audit'], ['local', 'other'], 'users/1', 50, null, 0, false);
    runParity($rows, 'scoped local', $dm, $meta, $secret, $scoped, true);
    runParity($rowsOther, 'scoped other', $dm, $meta, $secret, $scoped, true);
});

test('a level-2 module with ONLY the new interfaces works on every route (no level-1 method needed)', function () use ($rows, $dm, $meta, $secret) {
    foreach ($rows as [$label, $handler, $id, $get, $body, , $v2]) {
        ModuleRegistry::reset();
        Rec::$calls = [];
        useModule($id, $id === 'legal-hold' ? L2LegalHold::class : L2AuditExport::class);
        $_GET = $get;
        withBody($body, fn () => $handler(ctx($dm, $meta, $secret)));
        assertEqual($v2[0], Rec::$calls[0][0], $label);
    }
});

test('a class that implements the interface without declaring level 2 stays on the by-name path', function () use ($dm, $meta, $secret) {
    useModule('legal-hold', UnversionedHold::class);
    withBody(['disk' => 'local', 'path' => 'a', 'reason' => 'r'], fn () => ComplianceHandlers::hold(ctx($dm, $meta, $secret)));
    assertEqual([['by-name']], Rec::$calls);
});

// ── 501 / 402 / 403 ───────────────────────────────────────────────────────

test('an installed module with neither path answers 501 module_update_required on every route (no fatal)', function () use ($rows, $dm, $meta, $secret) {
    foreach ($rows as [$label, $handler, $id, $get, $body]) {
        ModuleRegistry::reset();
        Rec::$calls = [];
        useModule($id, $id === 'legal-hold' ? BareHold::class : BareAudit::class);
        $_GET = $get;
        assertEqual('module_update_required', apiCode(fn () => withBody($body, fn () => $handler(ctx($dm, $meta, $secret)))), $label);
    }
});

test('retention/fixity keep their level-1 gate: the released interface, not just the method', function () use ($dm, $meta, $secret) {
    useModule('legal-hold', MethodsOnlyHold::class);
    assertEqual('module_update_required', apiCode(fn () => withBody(['disk' => 'local'], fn () => ComplianceHandlers::retentionRun(ctx($dm, $meta, $secret)))));
    ModuleRegistry::reset();
    useModule('audit-export', MethodsOnlyAudit::class);
    assertEqual('module_update_required', apiCode(fn () => withBody(['disk' => 'local'], fn () => ComplianceHandlers::fixityCheck(ctx($dm, $meta, $secret)))));
    assertEqual([], Rec::$calls, 'no module method ran');
});

test('a level-1 fixity without $rebaseline still refuses rebaseline with 501 and runs without it', function () use ($dm, $meta, $secret) {
    useModule('audit-export', OldFixity::class);
    assertEqual('module_update_required', apiCode(fn () => withBody(['disk' => 'local', 'rebaseline' => true], fn () => ComplianceHandlers::fixityCheck(ctx($dm, $meta, $secret)))));
    assertEqual([], Rec::$calls);
    withBody(['disk' => 'local'], fn () => ComplianceHandlers::fixityCheck(ctx($dm, $meta, $secret)));
    assertEqual([['ran']], Rec::$calls);
});

test('the gate runs first on every route: not installed 501, unlicensed 402, claim 403; no module code runs', function () use ($rows, $dm, $meta, $secret) {
    foreach ($rows as [$label, $handler, $id, $get, $body]) {
        // not installed
        ModuleRegistry::reset();
        $_GET = $get;
        assertEqual('module_not_installed', apiCode(fn () => withBody($body, fn () => $handler(ctx($dm, $meta, $secret)))), "{$label} not installed");
        // installed, unlicensed
        ModuleRegistry::reset();
        ModuleRegistry::register($id, $id === 'legal-hold' ? L2LegalHold::class : L2AuditExport::class);
        ModuleRegistry::setLicenseResolver(static fn () => new LicNone());
        assertEqual('license_required', apiCode(fn () => withBody($body, fn () => $handler(ctx($dm, $meta, $secret)))), "{$label} unlicensed");
        assertEqual([], Rec::$calls, "{$label}: no module method ran");
    }
});

test('the claim layer: 403 allow_legal_hold_forbidden without the claim, runs with it', function () use ($dm, $meta, $secret) {
    useModule('legal-hold', ClaimedHold::class);
    assertEqual('allow_legal_hold_forbidden', apiCode(fn () => withBody(['disk' => 'local', 'path' => 'a'], fn () => ComplianceHandlers::hold(ctx($dm, $meta, $secret)))));
    assertEqual([], Rec::$calls, 'the module did not run');
    $claims = Claims::fromJwtPayload((object) ['sub' => 'u1', 'perms' => ['audit'], 'disks' => ['local'], 'prefix' => '', 'allow_legal_hold' => true]);
    $fm = FileManagerFactory::wire(new FileManager($dm, $claims, $meta), $claims, $dm, $meta, $secret);
    $c = new RouteContext('POST', '/api/fm/hold', $fm, $meta, $dm, $claims, new AuditLogStorage($meta, ['local']), new ChunkUploader($dm), new QuotaManager($dm));
    withBody(['disk' => 'local', 'path' => 'a'], fn () => ComplianceHandlers::hold($c));
    assertEqual([['claimed ran']], Rec::$calls);
});

test('a module built for a newer API level is refused before any method runs', function () use ($dm, $meta, $secret) {
    useModule('legal-hold', HoldFuture::class);
    assertEqual('core_update_required', apiCode(fn () => withBody(['disk' => 'local', 'path' => 'a'], fn () => ComplianceHandlers::hold(ctx($dm, $meta, $secret)))));
    assertEqual([], Rec::$calls);
});

test('the permission checks still come before the gate (a token without audit never reaches the module)', function () use ($rows, $dm, $meta, $secret) {
    foreach ($rows as [$label, $handler, $id, $get, $body]) {
        ModuleRegistry::reset();
        useModule($id, $id === 'legal-hold' ? L2LegalHold::class : L2AuditExport::class);
        $claims = new Claims('u1', ['read'], ['local'], '', 50, null, 0, false);
        $fm = FileManagerFactory::wire(new FileManager($dm, $claims, $meta), $claims, $dm, $meta, $secret);
        $c = new RouteContext('GET', '/x', $fm, $meta, $dm, $claims, new AuditLogStorage($meta, ['local']), new ChunkUploader($dm), new QuotaManager($dm));
        $_GET = $get;
        assertEqual('forbidden', apiCode(fn () => withBody($body, fn () => $handler($c))), $label);
        assertEqual([], Rec::$calls, $label);
    }
});

// ── route guards that live in core (they must not depend on the module) ─────

test('every disk-taking route refuses a disk the token lacks (403 disk_not_allowed) before the module', function () use ($rows, $dm, $meta, $secret) {
    foreach ($rows as [$label, $handler, $id, $get, $body]) {
        $get = array_map(fn ($v) => $v === 'local' ? 'nope' : $v, $get);
        $body = array_map(fn ($v) => $v === 'local' ? 'nope' : $v, $body);
        ModuleRegistry::reset();
        useModule($id, $id === 'legal-hold' ? L2LegalHold::class : L2AuditExport::class);
        if (str_starts_with($label, 'auditExport') || !isset($get['disk']) && !isset($body['disk'])) { continue; } // no disk parameter
        $_GET = $get;
        assertEqual('disk_not_allowed', apiCode(fn () => withBody($body, fn () => $handler(ctx($dm, $meta, $secret)))), $label);
        assertEqual([], Rec::$calls, $label);
    }
});

test('purge: no cutoff -> 400 audit_purge_no_cutoff before the module; a token audit_retention_days supplies one', function () use ($dm, $meta, $secret) {
    useModule('audit-export', L2AuditExport::class);
    assertEqual('audit_purge_no_cutoff', apiCode(fn () => withBody(['disk' => 'local'], fn () => ComplianceHandlers::auditPurge(ctx($dm, $meta, $secret)))));
    assertEqual('audit_purge_no_cutoff', apiCode(fn () => withBody(['disk' => 'local', 'before' => ''], fn () => ComplianceHandlers::auditPurge(ctx($dm, $meta, $secret)))));
    assertEqual('audit_purge_no_cutoff', apiCode(fn () => withBody(['disk' => 'local', 'before' => 0], fn () => ComplianceHandlers::auditPurge(ctx($dm, $meta, $secret)))));
    assertEqual([], Rec::$calls, 'the module did not run');
    $c = Claims::fromJwtPayload((object) ['sub' => 'u1', 'perms' => ['audit'], 'disks' => ['local'], 'prefix' => '', 'audit_retention_days' => 30]);
    $t0 = time();
    withBody(['disk' => 'local'], fn () => ComplianceHandlers::auditPurge(ctx($dm, $meta, $secret, $c)));
    $before = Rec::$calls[0][1][2];
    assertTrue(abs($before - ($t0 - 30 * 86400)) <= 5, 'cutoff = now - audit_retention_days');
});

test('purge and verify are admin-only: a path-scoped token is refused 403 before the module', function () use ($dm, $meta, $secret) {
    useModule('audit-export', L2AuditExport::class);
    $scoped = new Claims('u1', ['audit'], ['local'], 'users/1', 50, null, 0, false);
    assertEqual('forbidden', apiCode(fn () => withBody(['disk' => 'local', 'before' => 1000], fn () => ComplianceHandlers::auditPurge(ctx($dm, $meta, $secret, $scoped)))));
    assertEqual('forbidden', apiCode(function () use ($dm, $meta, $secret, $scoped) { $_GET = ['disk' => 'local']; ComplianceHandlers::auditVerify(ctx($dm, $meta, $secret, $scoped)); }));
    assertEqual([], Rec::$calls);
});

test('a live retention sweep writes one retention_<action> audit line per trashed/deleted item (both levels, scoped key); a dry run writes none', function () use ($dm, $meta, $secret) {
    $items = [
        ['path' => 'old/a.txt', 'action' => 'trash', 'age_days' => 40, 'result' => 'trashed'],
        ['path' => 'old/b.txt', 'action' => 'delete', 'age_days' => 90, 'result' => 'deleted'],
        ['path' => 'old/c.txt', 'action' => 'trash', 'age_days' => 41, 'result' => 'held'],
    ];
    foreach (['L1LegalHold', 'L2LegalHold'] as $cls) {
        foreach ([false, true] as $dry) {
            ModuleRegistry::reset();
            useModule('legal-hold', $cls);
            Rec::$ret = ['items' => $items] + RET;
            $claims = new Claims('u1', ['read', 'write', 'delete', 'audit'], ['local'], 'users/1', 50, null, 0, false);
            $m = new StorageMetadataHandler($dm);
            $c = ctx($dm, $m, $secret, $claims);
            withBody(['disk' => 'local', 'dry_run' => $dry], fn () => ComplianceHandlers::retentionRun($c));
            $rows = array_values(array_filter($m->readAudit('local'), fn ($r) => str_starts_with((string) ($r['action'] ?? ''), 'retention_')));
            if ($dry) {
                assertEqual([], $rows, "{$cls} dry run");
                continue;
            }
            $got = array_map(fn ($r) => [$r['action'], $r['file_key'], $r['detail'] ?? null], $rows);
            sort($got);
            assertEqual([['retention_delete', 'users/1/old/b.txt', 'age_days=90'], ['retention_trash', 'users/1/old/a.txt', 'age_days=40']], $got, "{$cls} live");
            $m->purgeAuditBefore('local', time() + 10); // fresh log for the next iteration
        }
    }
});

test('ModuleHost::auditEntries: scoped to the token (path prefix) and to ITS disks, not a fixed list', function () use ($dm, $secret) {
    $m = new StorageMetadataHandler($dm);
    $claims = new Claims('u1', ['read', 'audit'], ['local', 'other'], 'users/1', 50, null, 0, false);
    $c = ctx($dm, $m, $secret, $claims);
    $log = new AuditLogStorage($m, ['local', 'other']);
    $log->log('u1', 'upload', 'local', 'users/1/a.txt');
    $log->log('u1', 'upload', 'other', 'users/1/b.txt');
    $log->log('u2', 'upload', 'local', 'users/2/secret.txt');
    $log->log('u2', 'upload', 'other', 'users/2/secret2.txt');
    $got = array_map(fn ($r) => $r['file_key'], ModuleDispatch::host($c)->auditEntries());
    sort($got);
    assertEqual(['users/1/a.txt', 'users/1/b.txt'], $got, 'both disks, only the prefix');
    // A token limited to one disk sees only that disk.
    $one = new Claims('u1', ['read', 'audit'], ['other'], '', 50, null, 0, false);
    $got = array_map(fn ($r) => $r['file_key'], ModuleDispatch::host(ctx($dm, $m, $secret, $one))->auditEntries());
    sort($got);
    assertEqual(['users/1/b.txt', 'users/2/secret2.txt'], $got, 'only its disk');
});

test('ModuleHost::auditEntries enforces the audit permission itself (a read-only host hands out nothing)', function () use ($dm, $secret) {
    $m = new StorageMetadataHandler($dm);
    (new AuditLogStorage($m, ['local']))->log('u1', 'upload', 'local', 'a.txt');
    $ro = new Claims('u1', ['read', 'write', 'delete'], ['local'], '', 50, null, 0, false);
    $host = ModuleDispatch::host(ctx($dm, $m, $secret, $ro));
    assertEqual('permission_denied', apiCode(fn () => $host->auditEntries()));
    assertEqual('permission_denied', apiCode(fn () => $host->auditEntries(['action' => 'upload'])));
});

// ── SSO: pre-auth ──────────────────────────────────────────────────────────

test('sso: server() returns a level-2 module and a level-1 module; bare/partial modules are 501, never a fatal', function () {
    $lic = new LicAll();
    foreach ([[L2Sso::class, 'login'], [L1Sso::class, 'callback'], [L1Sso::class, 'exchange'], [PartialSso::class, 'login']] as [$cls, $method]) {
        ModuleRegistry::reset();
        ModuleRegistry::register('sso', $cls);
        assertTrue(ModuleDispatch::server('sso', M\SsoProvider::class, $method, $lic) instanceof $cls, "{$cls}::{$method}");
    }
    foreach ([[BareSso::class, 'login'], [PartialSso::class, 'callback'], [PartialSso::class, 'exchange']] as [$cls, $method]) {
        ModuleRegistry::reset();
        ModuleRegistry::register('sso', $cls);
        assertEqual('module_update_required', apiCode(fn () => ModuleDispatch::server('sso', M\SsoProvider::class, $method, $lic)), "{$cls}::{$method}");
    }
});

test('sso: server() judges the level: an interface at level 1 is held to the callable check; a private method is 501', function () {
    $lic = new LicAll();
    ModuleRegistry::register('sso', UnversionedSso::class);
    assertTrue(ModuleDispatch::server('sso', M\SsoProvider::class, 'exchange', $lic) instanceof UnversionedSso);
    ModuleRegistry::reset();
    ModuleRegistry::register('sso', PrivateSso::class);
    assertEqual('module_update_required', apiCode(fn () => ModuleDispatch::server('sso', M\SsoProvider::class, 'login', $lic)));
});

test('sso: server() keeps layers 1+2 (501 not installed, 402 unlicensed) and refuses a newer API level', function () {
    assertEqual('module_not_installed', apiCode(fn () => ModuleDispatch::server('sso', M\SsoProvider::class, 'login', new LicAll())));
    ModuleRegistry::register('sso', L2Sso::class);
    assertEqual('license_required', apiCode(fn () => ModuleDispatch::server('sso', M\SsoProvider::class, 'login', new LicNone())));
});

test('sso: a module built for a newer API level is refused by the server gate', function () {
    ModuleRegistry::register('sso', SsoFuture::class);
    assertEqual('core_update_required', apiCode(fn () => ModuleDispatch::server('sso', M\SsoProvider::class, 'login', new LicAll())));
});

test('sso: index.php keeps its order per route: SSO_ENABLED, rate limit, gate, module call; the module is never touched earlier', function () {
    $src = (string) file_get_contents(__DIR__ . '/../../api/index.php');
    foreach (['handleSsoLogin' => 'login', 'handleSsoCallback' => 'callback', 'handleSsoExchange' => 'exchange'] as $fn => $method) {
        assertTrue(preg_match('/function ' . $fn . '\(\): void\n\{(.*?)\n\}\n/s', $src, $m) === 1, $fn);
        $body = $m[1];
        $order = [
            strpos($body, "FLUXFILES_SSO_ENABLED'] ?? '') !== 'true'"),
            strpos($body, "ff_sso_rate_limit('{$method}')"),
            strpos($body, "ModuleDispatch::server('sso', \\FluxFiles\\Module\\SsoProvider::class, '{$method}'"),
            strpos($body, "\$module->{$method}("),
        ];
        assertTrue(!in_array(false, $order, true), "{$fn}: all four steps present");
        $sorted = $order;
        sort($sorted);
        assertEqual($sorted, $order, "{$fn}: order");
    }
});

// ── structure ──────────────────────────────────────────────────────────────

test('ComplianceHandlers no longer calls a module by name or resolves it itself, except the host-less chain check', function () {
    $src = preg_replace('#/\*.*?\*/|//[^\n]*#s', '', (string) file_get_contents(__DIR__ . '/../../api/Http/Handlers/ComplianceHandlers.php'));
    assertEqual(1, substr_count($src, 'ModuleRegistry::requireCapability('), 'only verifyChain');
    assertEqual(0, substr_count($src, 'ModuleRegistry::require('), 'everything else goes through ModuleDispatch');
    assertEqual(0, substr_count($src, 'new \\FluxFiles\\RequestLicense'), 'the request licence, never a fresh one');
});

test('level-1 branches carry the marker and the count is pinned (delete them all in 2.0)', function () {
    $n = 0;
    foreach (glob(__DIR__ . '/../../api/Http/Handlers/*.php') as $f) {
        $n += substr_count((string) file_get_contents($f), '// level-1, remove in 2.0');
    }
    assertEqual(3, $n, 'ModuleDispatch::call + ::server + virus scan');
});

echo "\n";
echo $failed === 0 ? "{$green}All {$passed} tests passed{$reset}\n" : "{$red}{$failed} failed{$reset}, {$passed} passed\n";
exit($failed === 0 ? 0 : 1);
