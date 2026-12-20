<?php

/**
 * ModuleHost (docs/design/MODULE-CONTRACT-DESIGN.md §2, §4): the one object a module
 * gets from core. Locks in that
 *  - every method is a thin delegate to the core owner it names (same result, same
 *    refusal), on a real FileManager over a temp local disk;
 *  - the public constants equal their core sources (no module-side copies to drift);
 *  - forPublic() wires the fail-closed virus/DLP scanners, quota and stream secret
 *    exactly like core (FileManagerFactory::wireForPublic());
 *  - FileManagerFactory resolves versioning/webhooks through ModuleRegistry, so a
 *    class registered with ModuleRegistry::register() is the one that runs;
 *  - the module-facing statics the design lists all exist (a rename breaks the level).
 *
 * Usage: php tests/unit/test-module-host.php
 */

declare(strict_types=1);

define('FLUXFILES_TESTING', true);

require_once __DIR__ . '/../../vendor/autoload.php';

use FluxFiles\ApiException;
use FluxFiles\AuditLogStorage;
use FluxFiles\Claims;
use FluxFiles\DiskManager;
use FluxFiles\FileManager;
use FluxFiles\FileManagerFactory;
use FluxFiles\LicenseCheckInterface;
use FluxFiles\Mail\MailMessage;
use FluxFiles\Mail\MailTransportInterface;
use FluxFiles\ModuleHost;
use FluxFiles\ModuleInterface;
use FluxFiles\ModuleRegistry;
use FluxFiles\StorageMetadataHandler;

$green = "\033[32m"; $red = "\033[31m"; $cyan = "\033[36m"; $reset = "\033[0m";
$passed = 0; $failed = 0;
function test(string $n, callable $f): void {
    global $passed, $failed, $green, $red, $reset;
    try { $f(); echo "  {$green}PASS{$reset} {$n}\n"; $passed++; }
    catch (\Throwable $e) { echo "  {$red}FAIL{$reset} {$n}: {$e->getMessage()}\n"; $failed++; }
    ModuleRegistry::reset();
    FakeRecorder::$calls = [];
}
function assertEqual($e, $a, string $m = ''): void { if ($e !== $a) throw new \RuntimeException(($m !== '' ? $m . ': ' : '') . 'expected ' . json_encode($e) . ' got ' . json_encode($a)); }
function assertTrue($c, string $m = ''): void { if (!$c) throw new \RuntimeException($m ?: 'expected true'); }
/** Run $fn, return the ApiException code it threw (or '' when it returned). */
function apiCode(callable $fn): string {
    try { $fn(); } catch (ApiException $e) { return (string) $e->getErrorCode(); }
    return '';
}
function prop(object $o, string $name) {
    if ($o instanceof \FluxFiles\FileManager && array_key_exists($name, $o->wiring())) {
        return $o->wiring()[$name];
    }
    $r = new ReflectionProperty($o, $name);
    $r->setAccessible(true);
    return $r->getValue($o);
}

// ── fakes ──────────────────────────────────────────────────────────────────

final class FakeRecorder { public static array $calls = []; }

final class LicenseAll implements LicenseCheckInterface {
    public function licensed(string $module): bool { return true; }
    public function status(): string { return 'active'; }
    public function info(): array { return ['edition' => 'enterprise', 'status' => 'active', 'modules' => []]; }
}
final class LicenseNone implements LicenseCheckInterface {
    public function licensed(string $module): bool { return false; }
    public function status(): string { return 'free'; }
    public function info(): array { return ['status' => 'free']; }
}
final class FakeVirus implements \FluxFiles\VersionedModuleInterface, \FluxFiles\Module\VirusScanner {
    public static function id(): string { return 'virus'; }
    public static function claim(): string { return 'allow_virus_scan'; }
    public static function coreApi(): int { return 2; }
    public function scanPath(string $p): array { FakeRecorder::$calls[] = ['virus', basename($p)]; return ['clean' => true, 'threat' => null]; }
}
final class FakeDlp implements \FluxFiles\VersionedModuleInterface, \FluxFiles\Module\DlpScanner {
    public static function id(): string { return 'dlp'; }
    public static function claim(): string { return 'allow_dlp_scan'; }
    public static function coreApi(): int { return 2; }
    public function scanPath(string $p, ?array $types, float $min): array { FakeRecorder::$calls[] = ['dlp']; return ['clean' => true]; }
}
final class FakeVersioning implements \FluxFiles\VersionedModuleInterface, \FluxFiles\Module\VersionHooks {
    public static function id(): string { return 'versioning'; }
    public static function claim(): string { return 'allow_versioning'; }
    public static function coreApi(): int { return 2; }
    public function keepWithHost(ModuleHost $h, string $disk, string $key, \League\Flysystem\FilesystemOperator $fs): void { FakeRecorder::$calls[] = ['keep', $key]; }
    public function purgeWithHost(ModuleHost $h, string $disk, string $key, \League\Flysystem\FilesystemOperator $fs): void { FakeRecorder::$calls[] = ['purge', $key]; }
    public function moveWithHost(ModuleHost $h, string $disk, string $from, string $to, \League\Flysystem\FilesystemOperator $fs): void { FakeRecorder::$calls[] = ['move', $from, $to]; }
}
/** A level-1 build (by-name keep/purge, no interface): core wires no hooks for it. */
final class FakeVersioningNoMove implements ModuleInterface {
    public static function id(): string { return 'versioning'; }
    public static function claim(): string { return 'allow_versioning'; }
    public function keep(...$a): void {}
    public function purge(...$a): void {}
}
final class FakeWebhooks implements \FluxFiles\VersionedModuleInterface, \FluxFiles\Module\WebhookEvents {
    public static function id(): string { return 'webhooks'; }
    public static function claim(): string { return 'allow_webhooks'; }
    public static function coreApi(): int { return 2; }
    public function dispatchWithHost(ModuleHost $h, string $event, array $ctx): void { FakeRecorder::$calls[] = ['hook', $event]; }
}
final class FakeMailer implements MailTransportInterface {
    public function send(MailMessage $message): void {}
    public function name(): string { return 'fake'; }
}

// ── fixture ────────────────────────────────────────────────────────────────

$root = sys_get_temp_dir() . '/ff-mh-' . bin2hex(random_bytes(4));
mkdir($root, 0755, true);
register_shutdown_function(static function () use ($root) { exec('rm -rf ' . escapeshellarg($root)); });
$dm = new DiskManager(['local' => ['driver' => 'local', 'root' => $root, 'url' => '/storage']]);
$meta = new StorageMetadataHandler($dm);
$secret = str_repeat('s', 40);

function mhClaims(string $prefix = 'users/1'): Claims {
    return new Claims('u1', ['read', 'write', 'delete'], ['local'], $prefix, 50, null, 0, false);
}
/** @return array{0:ModuleHost,1:FileManager,2:Claims} */
function mhHost(DiskManager $dm, $meta, string $secret, ?Claims $c = null, ?callable $audit = null, ?MailTransportInterface $mailer = null): array {
    $c ??= mhClaims();
    $fm = FileManagerFactory::wire(new FileManager($dm, $c, $meta), $c, $dm, $meta, $secret);
    return [ModuleHost::for($fm, $c, $dm, $meta, $audit, $mailer, $secret), $fm, $c];
}

echo "\n{$cyan}══ ModuleHost ══{$reset}\n\n";

// ── constants ──────────────────────────────────────────────────────────────

test('constants equal their core sources', function () {
    assertEqual(StorageMetadataHandler::INTERNAL_WRITE, ModuleHost::INTERNAL_WRITE, 'INTERNAL_WRITE');
    assertEqual(FileManager::DANGEROUS_EXTENSIONS, ModuleHost::DANGEROUS_EXTENSIONS, 'DANGEROUS_EXTENSIONS');
    assertEqual(AuditLogStorage::MAX_LIST, ModuleHost::AUDIT_MAX_LIST, 'AUDIT_MAX_LIST');
    assertTrue(in_array('php', ModuleHost::DANGEROUS_EXTENSIONS, true) && in_array('phar', ModuleHost::DANGEROUS_EXTENSIONS, true));
});

test('DANGEROUS_EXTENSIONS is the list core enforces (a .phar write is refused)', function () use ($dm, $meta, $secret) {
    [$host] = mhHost($dm, $meta, $secret);
    assertEqual('ext_dangerous', apiCode(fn () => $host->writeFile('local', $host->validateUserPath('x.phar', 'local'), '<?php')), 'phar write refused');
});

test('for() refuses an unwired FileManager and Claims it does not enforce (LogicException)', function () use ($dm, $meta, $secret) {
    $c = mhClaims();
    $raw = new FileManager($dm, $c, $meta);
    foreach ([
        'unwired' => fn () => ModuleHost::for($raw, $c, $dm, $meta),
        'other claims' => fn () => ModuleHost::for(FileManagerFactory::wire(new FileManager($dm, $c, $meta), $c, $dm, $meta, $secret), mhClaims(), $dm, $meta),
    ] as $case => $fn) {
        try {
            $fn();
            throw new \RuntimeException("{$case}: accepted");
        } catch (\LogicException $e) {
        }
    }
    assertTrue(ModuleHost::for(FileManagerFactory::wire($raw, $c, $dm, $meta, $secret), $c, $dm, $meta) instanceof ModuleHost, 'wired + same claims');
});

test('__debugInfo() redacts the secret', function () use ($dm, $meta, $secret) {
    [$host] = mhHost($dm, $meta, $secret);
    $dump = print_r($host, true);
    assertTrue(!str_contains($dump, $secret), 'secret not dumped');
    assertTrue(str_contains($dump, '[redacted]'));
});

// ── identity + paths ───────────────────────────────────────────────────────

test('claims() is the request claims', function () use ($dm, $meta, $secret) {
    [$host, , $c] = mhHost($dm, $meta, $secret);
    assertTrue($host->claims() === $c);
});

test('path methods return what FileManager returns and refuse what it refuses', function () use ($dm, $meta, $secret) {
    [$host, $fm] = mhHost($dm, $meta, $secret);
    assertEqual($fm->validateUserPath('a/b.txt', 'local'), $host->validateUserPath('a/b.txt', 'local'));
    assertEqual('users/1/a/b.txt', $host->validateUserPath('a/b.txt'));
    assertEqual(apiCode(fn () => $fm->validateUserPath('_fluxfiles/x')), apiCode(fn () => $host->validateUserPath('_fluxfiles/x')));
    assertTrue(apiCode(fn () => $host->validateUserPath('_fluxfiles/x')) !== '', 'reserved path refused');

    assertEqual($fm->assertCanUseScopedPath('local', 'users/1/a.txt'), $host->assertCanUse('local', 'users/1/a.txt'));
    assertEqual($fm->assertCanModifyScopedPath('local', 'users/1/a.txt'), $host->assertCanModify('local', 'users/1/a.txt'));
    assertEqual('path_denied', apiCode(fn () => $host->assertCanUse('local', 'users/2/a.txt')), 'other tenant (use)');
    assertEqual('path_denied', apiCode(fn () => $host->assertCanModify('local', 'users/2/a.txt')), 'other tenant (modify)');
    $host->assertCanReadTree('local', 'users/1');

    assertEqual($fm->scopedKey('x/y.png'), $host->scopedKey('x/y.png'));
    assertEqual('users/1/x/y.png', $host->scopedKey('x/y.png'));
    assertEqual($fm->relativeKey('users/1/x/y.png'), $host->relativeKey('users/1/x/y.png'));
    assertEqual('x/y.png', $host->relativeKey('users/1/x/y.png'));
    assertEqual($fm->isVisibleKey('users/1/_fluxfiles/a'), $host->isVisibleKey('users/1/_fluxfiles/a'));
    assertEqual(true, $host->isVisibleKey('users/1/x.png'));
    assertEqual(false, $host->isVisibleKey('users/1/_fluxfiles/a'));
    assertEqual(true, $host->isReserved('_FLUXFILES/trash.json'));
    assertEqual(false, $host->isReserved('photo.png'));
});

test('isHeld() and assertCanModify() see a legal hold; assertCanUse() does not block on it', function () use ($dm, $meta, $secret, $root) {
    [$host, $fm] = mhHost($dm, $meta, $secret);
    @mkdir($root . '/users/1/held', 0755, true);
    file_put_contents($root . '/users/1/held/deal.pdf', 'x');
    assertEqual(false, $host->isHeld('local', 'users/1/held/deal.pdf'));
    $meta->addHold('local', 'mh1', ['path' => 'users/1/held', 'released_at' => null, 'placed_at' => 1]);
    assertEqual($fm->isHeld('local', 'users/1/held/deal.pdf'), $host->isHeld('local', 'users/1/held/deal.pdf'));
    assertEqual(true, $host->isHeld('local', 'users/1/held/deal.pdf'));
    assertEqual('legal_hold_active', apiCode(fn () => $host->assertCanModify('local', 'users/1/held/deal.pdf')));
    assertEqual('users/1/held/deal.pdf', $host->assertCanUse('local', 'users/1/held/deal.pdf'));
    $meta->releaseHold('local', 'mh1', ['released_at' => time(), 'released_by' => 't']);
});

// ── storage ────────────────────────────────────────────────────────────────

test('filesystem(), diskConfig(), presignGetUrl(), visibleFiles() delegate', function () use ($dm, $meta, $secret, $root) {
    [$host, $fm] = mhHost($dm, $meta, $secret);
    assertTrue($host->filesystem('local') === $fm->filesystemFor('local'));
    assertEqual('disk_denied', apiCode(fn () => $host->filesystem('nope')));
    $ro = new Claims('u1', ['read'], ['local'], 'users/1', 50, null, 0, false);
    [$roHost] = mhHost($dm, $meta, $secret, $ro);
    assertEqual('permission_denied', apiCode(fn () => $roHost->filesystem('local', 'write')));

    assertEqual($dm->config('local'), $host->diskConfig('local'));
    assertEqual($dm->presignGetUrl('local', 'users/1/x', 60), $host->presignGetUrl('local', 'users/1/x', 60));
    assertEqual(null, $host->presignGetUrl('local', 'users/1/x'), 'local disk: no presign');

    @mkdir($root . '/users/1/vf', 0755, true);
    file_put_contents($root . '/users/1/vf/a.txt', 'a');
    $mine = iterator_to_array($host->visibleFiles('local', 'vf'), false);
    $theirs = iterator_to_array($fm->visibleFiles('local', 'vf'), false);
    assertEqual($theirs, $mine);
    assertEqual(['users/1/vf/a.txt'], array_column($mine, 'key'));
});

// ── writes ─────────────────────────────────────────────────────────────────

test('writeFile()/writeStream() write through FileManager (scope + metadata)', function () use ($dm, $meta, $secret, $root) {
    [$host] = mhHost($dm, $meta, $secret);
    $host->writeFile('local', 'users/1/w/one.txt', 'one');
    assertEqual('one', file_get_contents($root . '/users/1/w/one.txt'));
    assertEqual('u1', $meta->get('local', 'users/1/w/one.txt')['uploaded_by'] ?? null, 'owner recorded');
    $s = fopen('php://memory', 'r+');
    fwrite($s, 'two');
    rewind($s);
    $host->writeStream('local', 'users/1/w/two.txt', $s);
    assertEqual('two', file_get_contents($root . '/users/1/w/two.txt'));
    assertEqual('path_denied', apiCode(fn () => $host->writeFile('local', 'users/2/x.txt', 'x')), 'out of scope');
});

test('attachDerivedFile()/attachCopiedFile() copy ownership metadata', function () use ($dm, $meta, $secret, $root) {
    [$host] = mhHost($dm, $meta, $secret);
    $host->writeFile('local', 'users/1/d/src.txt', 'src');
    $meta->save('local', 'users/1/d/src.txt', ['title' => 'Source']);
    $host->writeFile('local', 'users/1/d/derived.txt', 'd');
    $host->attachDerivedFile('local', 'users/1/d/src.txt', 'users/1/d/derived.txt');
    assertEqual('Source', $meta->get('local', 'users/1/d/derived.txt')['title'] ?? null, 'derived');
    $host->writeFile('local', 'users/1/d/copied.txt', 'c');
    $host->attachCopiedFile('local', 'users/1/d/src.txt', 'local', 'users/1/d/copied.txt');
    assertEqual('Source', $meta->get('local', 'users/1/d/copied.txt')['title'] ?? null, 'copied');
});

test('removeKeys() and withIndexBatch() delegate', function () use ($dm, $meta, $secret, $root) {
    [$host] = mhHost($dm, $meta, $secret);
    $host->writeFile('local', 'users/1/r/a.txt', 'a');
    $host->writeFile('local', 'users/1/r/b.txt', 'b');
    $seen = [];
    $host->removeKeys('local', ['users/1/r/a.txt', 'users/2/r/z.txt'], 'delete', function (string $key, string $rel, ?ApiException $e) use (&$seen) {
        $seen[$rel] = $e?->getErrorCode();
    });
    assertTrue(!is_file($root . '/users/1/r/a.txt'), 'a deleted');
    assertTrue(array_key_exists('r/a.txt', $seen) && $seen['r/a.txt'] === null, 'a: no error');
    assertEqual('path_denied', $seen['users/2/r/z.txt'] ?? null, 'out-of-scope key refused');
    assertEqual(42, $host->withIndexBatch('local', fn () => 42));
    try {
        $host->removeKeys('local', [], 'shred', fn () => null);
        throw new \RuntimeException('bad mode accepted');
    } catch (\InvalidArgumentException $e) {
    }
});

// ── metadata, policy, services ─────────────────────────────────────────────

test('metadata(), retentionRules(), license(), mailer(), streamSecret()', function () use ($dm, $meta, $secret) {
    $c = Claims::fromJwtPayload((object) [
        'sub' => 'u1', 'perms' => ['read', 'write', 'delete'], 'disks' => ['local'], 'prefix' => 'users/1',
        'retention_rules' => [['path' => 'tmp', 'days' => 7, 'action' => 'trash']],
    ]);
    $mailer = new FakeMailer();
    [$host, $fm] = mhHost($dm, $meta, $secret, $c, null, $mailer);
    assertTrue($host->metadata() === $meta);
    assertEqual($fm->retentionRules(), $host->retentionRules());
    assertEqual(1, count($host->retentionRules()), 'rule parsed');
    $lic = new LicenseAll();
    ModuleRegistry::setLicenseResolver(fn () => $lic);
    assertTrue($host->license() === $lic, 'license() is the registry licence');
    assertTrue($host->mailer() === $mailer);
    assertEqual($secret, $host->streamSecret());
    [$bare] = mhHost($dm, $meta, $secret);
    assertEqual(null, $bare->mailer());
});

test('audit() forwards to the host callable, is a no-op without one, never throws', function () use ($dm, $meta, $secret) {
    $lines = [];
    [$host, , $c] = mhHost($dm, $meta, $secret, null, function (Claims $actor, string $a, string $d, string $k, string $detail) use (&$lines) {
        $lines[] = [$actor, $a, $d, $k, $detail];
    });
    $host->audit('share_create', 'local', 'users/1/a.txt', 'x');
    assertEqual([[$c, 'share_create', 'local', 'users/1/a.txt', 'x']], $lines);
    [$none] = mhHost($dm, $meta, $secret);
    $none->audit('x', 'local', 'k');
    [$boom] = mhHost($dm, $meta, $secret, null, function () { throw new \RuntimeException('disk full'); });
    $boom->audit('x', 'local', 'k');
});

// ── public side ────────────────────────────────────────────────────────────

/** A portal-style owner token: write-only, scoped to the drop folder, scanners on. */
function portalOwner(): Claims {
    $c = new Claims('owner', ['write'], ['local'], 'users/1/inbox', 50, null, 5, false);
    $c->allowVirusScan = true;
    $c->allowDlpScan = true;
    $c->dlpScanExtensions = ['txt'];
    $c->dlpMaxScanKb = 100;
    return $c;
}

test('forPublic(): a new host acting as the owner, wired like core (quota, secret, scanners)', function () use ($dm, $meta, $secret) {
    [$host] = mhHost($dm, $meta, $secret, null, fn () => null, new FakeMailer());
    $owner = portalOwner();
    $pub = $host->forPublic($owner);
    assertTrue($pub !== $host && $pub->claims() === $owner);
    assertTrue($pub->metadata() === $meta && $pub->mailer() === $host->mailer());
    assertEqual($secret, $pub->streamSecret());
    $fm = prop($pub, 'fm');
    assertTrue($fm !== prop($host, 'fm'), 'its own FileManager');
    assertTrue(prop($fm, 'quotaManager') instanceof \FluxFiles\QuotaManager, 'quota');
    assertTrue(prop(prop($fm, 'quotaManager'), 'meta') === $meta, 'quota reads the metadata repository');
    assertEqual($secret, prop($fm, 'streamSecret'), 'stream secret');
    assertTrue(is_callable(prop($fm, 'virusScanner')), 'virus scanner');
    assertTrue(is_callable(prop($fm, 'dlpScanner')), 'dlp scanner');
    // Operator-request features are not wired for a recipient.
    foreach (['uploadOptimizer', 'aiTagger'] as $p) {
        assertEqual(null, prop($fm, $p), $p);
    }
});

test('forPublic(): audit() records the OWNER as the actor, not the operator', function () use ($dm, $meta, $secret) {
    $actors = [];
    [$host, , $operator] = mhHost($dm, $meta, $secret, null, function (Claims $actor, string $action) use (&$actors) {
        $actors[] = [$actor, $action];
    });
    $owner = portalOwner();
    $host->forPublic($owner)->audit('intake_upload', 'local', 'users/1/inbox/a.txt');
    $host->audit('intake_create', 'local', 'users/1/inbox');
    assertTrue($actors[0][0] === $owner && $actors[0][1] === 'intake_upload', 'public host → owner');
    assertTrue($actors[1][0] === $operator, 'operator host → operator');
});

test('forPublic(): passive version hooks when installed + licensed; keeper only on the owner\'s allow_versioning', function () use ($dm, $meta, $secret) {
    ModuleRegistry::register('versioning', FakeVersioning::class);
    ModuleRegistry::setLicenseResolver(fn () => new LicenseAll());
    [$host] = mhHost($dm, $meta, $secret);
    $owner = portalOwner();
    $fm = prop($host->forPublic($owner), 'fm');
    assertEqual(null, prop($fm, 'versionKeeper'), 'no keeper without the claim');
    assertTrue(is_callable(prop($fm, 'versionPurger')) && is_callable(prop($fm, 'versionMover')), 'passive hooks');
    $owner->allowVersioning = true;
    $fm = prop($host->forPublic($owner), 'fm');
    assertTrue(is_callable(prop($fm, 'versionKeeper')), 'keeper on the owner claim');
    (prop($fm, 'versionKeeper'))('local', 'users/1/inbox/k', $dm->disk('local'));
    assertEqual([['keep', 'users/1/inbox/k']], FakeRecorder::$calls);

    ModuleRegistry::setLicenseResolver(fn () => new LicenseNone());
    $fm = prop($host->forPublic($owner), 'fm');
    foreach (['versionKeeper', 'versionPurger', 'versionMover'] as $p) {
        assertEqual(null, prop($fm, $p), "unlicensed {$p}");
    }
});

test('forPublic(): a write runs the registered virus + DLP modules', function () use ($dm, $meta, $secret, $root) {
    ModuleRegistry::register('virus', FakeVirus::class);
    ModuleRegistry::register('dlp', FakeDlp::class);
    ModuleRegistry::setLicenseResolver(fn () => new LicenseAll());
    [$host] = mhHost($dm, $meta, $secret);
    $pub = $host->forPublic(portalOwner());
    $pub->writeFile('local', 'users/1/inbox/drop.txt', 'hello');
    assertEqual('hello', file_get_contents($root . '/users/1/inbox/drop.txt'));
    assertEqual(['virus', 'dlp'], array_column(FakeRecorder::$calls, 0), 'both scanners invoked');
});

test('forPublic(): scanners FAIL CLOSED when the module is missing or unlicensed', function () use ($dm, $meta, $secret, $root) {
    ModuleRegistry::register('virus', 'FluxFiles\\Nope\\MissingVirus');
    ModuleRegistry::setLicenseResolver(fn () => new LicenseAll());
    [$host] = mhHost($dm, $meta, $secret);
    $pub = $host->forPublic(portalOwner());
    assertEqual('module_not_installed', apiCode(fn () => $pub->writeFile('local', 'users/1/inbox/no1.txt', 'x')));
    assertTrue(!is_file($root . '/users/1/inbox/no1.txt'), 'nothing written');

    ModuleRegistry::reset();
    ModuleRegistry::register('virus', FakeVirus::class);
    ModuleRegistry::register('dlp', FakeDlp::class);
    ModuleRegistry::setLicenseResolver(fn () => new LicenseNone());
    $pub = $host->forPublic(portalOwner());
    assertEqual('license_required', apiCode(fn () => $pub->writeFile('local', 'users/1/inbox/no2.txt', 'x')));
    assertTrue(!is_file($root . '/users/1/inbox/no2.txt'), 'nothing written');
    assertEqual([], FakeRecorder::$calls, 'no scan ran');
});

test('forPublic(): the owner token\'s scope and perms bind the recipient', function () use ($dm, $meta, $secret) {
    [$host] = mhHost($dm, $meta, $secret);
    $owner = portalOwner();
    $owner->allowVirusScan = false;
    $owner->allowDlpScan = false;
    $pub = $host->forPublic($owner);
    assertEqual('path_denied', apiCode(fn () => $pub->writeFile('local', 'users/1/elsewhere.txt', 'x')));
    assertEqual('permission_denied', apiCode(fn () => $pub->filesystem('local', 'delete')));
});

// ── FileManagerFactory through ModuleRegistry ──────────────────────────────

test('wire(): versioning hooks come from the registered class', function () use ($dm, $meta, $secret) {
    ModuleRegistry::register('versioning', FakeVersioning::class);
    ModuleRegistry::setLicenseResolver(fn () => new LicenseAll());
    $c = mhClaims();
    $c->allowVersioning = true;
    $fm = FileManagerFactory::wire(new FileManager($dm, $c, $meta), $c, $dm, $meta, $secret);
    $fs = $dm->disk('local');
    (prop($fm, 'versionKeeper'))('local', 'k1', $fs);
    (prop($fm, 'versionPurger'))('local', 'k2', $fs);
    (prop($fm, 'versionMover'))('local', 'k3', 'k4', $fs);
    assertEqual([['keep', 'k1'], ['purge', 'k2'], ['move', 'k3', 'k4']], FakeRecorder::$calls);
});

test('wire(): passive versioning hooks without the claim; keeper only on allow_versioning', function () use ($dm, $meta, $secret) {
    ModuleRegistry::register('versioning', FakeVersioning::class);
    ModuleRegistry::setLicenseResolver(fn () => new LicenseAll());
    $c = mhClaims();
    $fm = FileManagerFactory::wire(new FileManager($dm, $c, $meta), $c, $dm, $meta, $secret);
    assertEqual(null, prop($fm, 'versionKeeper'), 'no keeper');
    assertTrue(is_callable(prop($fm, 'versionPurger')), 'purger');
    assertTrue(is_callable(prop($fm, 'versionMover')), 'mover');
});

test('wire(): no versioning hooks when unlicensed or not installed; no mover for an old build', function () use ($dm, $meta, $secret) {
    $c = mhClaims();
    $c->allowVersioning = true;
    ModuleRegistry::register('versioning', FakeVersioning::class);
    ModuleRegistry::setLicenseResolver(fn () => new LicenseNone());
    $fm = FileManagerFactory::wire(new FileManager($dm, $c, $meta), $c, $dm, $meta, $secret);
    foreach (['versionKeeper', 'versionPurger', 'versionMover'] as $p) {
        assertEqual(null, prop($fm, $p), "unlicensed {$p}");
    }
    ModuleRegistry::register('versioning', 'FluxFiles\\Nope\\MissingVersioning');
    ModuleRegistry::setLicenseResolver(fn () => new LicenseAll());
    $fm = FileManagerFactory::wire(new FileManager($dm, $c, $meta), $c, $dm, $meta, $secret);
    foreach (['versionKeeper', 'versionPurger', 'versionMover'] as $p) {
        assertEqual(null, prop($fm, $p), "missing {$p}");
    }
    ModuleRegistry::register('versioning', FakeVersioningNoMove::class);
    $fm = FileManagerFactory::wire(new FileManager($dm, $c, $meta), $c, $dm, $meta, $secret);
    foreach (['versionKeeper', 'versionPurger', 'versionMover'] as $p) {
        assertEqual(null, prop($fm, $p), "level-1 build: no {$p}");
    }
});

test('webhookDispatcher(): the registered class dispatches; gated on claim, url, install, licence', function () use ($secret) {
    ModuleRegistry::register('webhooks', FakeWebhooks::class);
    ModuleRegistry::setLicenseResolver(fn () => new LicenseAll());
    $c = mhClaims();
    assertEqual(null, FileManagerFactory::webhookDispatcher($c, $secret), 'no claim');
    $c->allowWebhooks = true;
    assertEqual(null, FileManagerFactory::webhookDispatcher($c, $secret), 'no url');
    $c->webhookUrl = 'https://example.com/hook';
    assertEqual(null, FileManagerFactory::webhookDispatcher($c, $secret), 'no host inputs, no dispatcher');
    $wdm = new DiskManager(['local' => ['driver' => 'local', 'root' => sys_get_temp_dir()]]);
    $wmeta = new StorageMetadataHandler($wdm);
    $wfm = FileManagerFactory::wire(new FileManager($wdm, $c, $wmeta), $c, $wdm, $wmeta, $secret);
    $d = FileManagerFactory::webhookDispatcher($c, $secret, null, $wfm, $wdm, $wmeta);
    assertTrue(is_callable($d));
    $d('upload', ['path' => 'a']);
    assertEqual([['hook', 'upload']], FakeRecorder::$calls);
    ModuleRegistry::setLicenseResolver(fn () => new LicenseNone());
    assertEqual(null, FileManagerFactory::webhookDispatcher($c, $secret), 'unlicensed');
    ModuleRegistry::register('webhooks', 'FluxFiles\\Nope\\MissingWebhooks');
    ModuleRegistry::setLicenseResolver(fn () => new LicenseAll());
    assertEqual(null, FileManagerFactory::webhookDispatcher($c, $secret), 'not installed');
});

test('FileManagerFactory names no module class (resolution goes through ModuleRegistry)', function () {
    $src = (string) file_get_contents(__DIR__ . '/../../api/FileManagerFactory.php');
    $code = preg_replace('#/\*.*?\*/|//[^\n]*#s', '', $src);
    foreach (['Versioning\\VersioningModule', 'Webhooks\\WebhooksModule', 'Virus\\VirusScanModule', 'Dlp\\DlpModule'] as $cls) {
        assertTrue(!str_contains($code, $cls), "names {$cls}");
    }
});

// ── module-facing statics (design §2) ──────────────────────────────────────

test('module-facing statics: the pinned list exists', function () {
    // Changing any of these breaks ModuleHost::API. Adding one here is a design change.
    $types = [
        'ApiException', 'JwtCompat', 'Log', 'I18n',
        'Mail\\MailMessage', 'Mail\\MailTransportInterface', 'Mail\\MailException', 'NotifySupport',
        'RangeStreamer', 'ShareGrant', 'ImageToken', 'MediaEndpoint',
        'SsrfGuard', 'OidcDiscovery', 'SsoBootToken', 'SsoStateToken', 'HttpTransportInterface',
        'AuditChain', 'AuditLogStorage', 'PublicContext', 'ImageOptimizer', 'ReservedPaths',
        'ModuleHost', 'ModuleInterface', 'VersionedModuleInterface',
    ];
    foreach ($types as $t) {
        $fq = 'FluxFiles\\' . $t;
        assertTrue(class_exists($fq) || interface_exists($fq), "missing {$fq}");
    }
    assertTrue(method_exists(\FluxFiles\MediaEndpoint::class, 'xaccelUri'), 'MediaEndpoint::xaccelUri');
    assertTrue((new ReflectionMethod(\FluxFiles\MediaEndpoint::class, 'xaccelUri'))->isStatic(), 'xaccelUri is static');
    assertTrue(method_exists(AuditLogStorage::class, 'exportAll'), 'AuditLogStorage::exportAll');
    require_once __DIR__ . '/../../embed.php';
    assertTrue(function_exists('fluxfiles_token'), 'fluxfiles_token()');
});

test('ModuleHost: every method in the design §2 table exists and is public', function () {
    $methods = [
        'for', 'claims',
        'validateUserPath', 'assertCanUse', 'assertCanModify', 'assertCanReadTree', 'scopedKey', 'relativeKey', 'isVisibleKey', 'isReserved', 'isHeld',
        'filesystem', 'diskConfig', 'presignGetUrl', 'visibleFiles',
        'upload', 'writeFile', 'writeStream', 'attachDerivedFile', 'attachCopiedFile', 'removeKeys', 'withIndexBatch',
        'metadata', 'retentionRules', 'auditEntries',
        'audit', 'license', 'mailer', 'streamSecret',
        'forPublic', 'levelOf', '__debugInfo',
    ];
    $public = array_map(fn ($m) => $m->getName(), (new ReflectionClass(ModuleHost::class))->getMethods(ReflectionMethod::IS_PUBLIC));
    sort($public);
    $expected = $methods;
    sort($expected);
    assertEqual($expected, $public, 'public surface');
    assertTrue((new ReflectionClass(ModuleHost::class))->isFinal(), 'final');
});

test('ModuleHost: public signatures are pinned (module-facing contract)', function () {
    $sig = [];
    foreach ((new ReflectionClass(ModuleHost::class))->getMethods(ReflectionMethod::IS_PUBLIC) as $m) {
        $params = array_map(fn ($p) => ($p->getType() ? $p->getType() . ' ' : '') . '$' . $p->getName() . ($p->isOptional() ? '=' : ''), $m->getParameters());
        $sig[$m->getName()] = '(' . implode(', ', $params) . ')' . ($m->getReturnType() ? ':' . $m->getReturnType() : '');
    }
    assertEqual('(string $disk, string $scopedPath, $stream):void', $sig['writeStream']);
    assertEqual('(string $disk, string $scopedPath, string $content):void', $sig['writeFile']);
    assertEqual('(string $disk, string $path, array $file, bool $forceUpload=):array', $sig['upload']);
    assertEqual('(string $disk, array $keys, string $mode, callable $each):void', $sig['removeKeys']);
    assertEqual('(string $path, string $disk=):string', $sig['validateUserPath']);
    assertEqual('(string $disk, string $scopedPath):string', $sig['assertCanModify']);
    assertEqual('(string $disk, string $relRoot=, string $perm=):iterable', $sig['visibleFiles']);
    assertEqual('(string $disk, string $perm=):League\Flysystem\FilesystemOperator', $sig['filesystem']);
    assertEqual('(string $disk, callable $fn)', $sig['withIndexBatch']);
});

/** A FileManager whose every facade method ModuleHost used to call throws: ModuleHost must reach the services, not these. */
class TrapFm extends FileManager {
    /** @var string[] */
    public array $touched = [];
    private function bypass(string $m): never { throw new \LogicException("facade bypass: {$m}()"); }
    public function access(): \FluxFiles\Files\AccessPolicy { $this->touched[] = 'access'; return parent::access(); }
    public function uploads(): \FluxFiles\Files\Uploads { $this->touched[] = 'uploads'; return parent::uploads(); }
    public function listing(): \FluxFiles\Files\Listing { $this->touched[] = 'listing'; return parent::listing(); }
    public function trashService(): \FluxFiles\Files\Trash { $this->touched[] = 'trashService'; return parent::trashService(); }
    public function metaSync(): \FluxFiles\Files\MetaSync { $this->touched[] = 'metaSync'; return parent::metaSync(); }
    public function validateUserPath(string $path, string $disk = ''): string { $this->bypass(__FUNCTION__); }
    public function assertCanUseScopedPath(string $disk, string $scopedPath): string { $this->bypass(__FUNCTION__); }
    public function assertCanModifyScopedPath(string $disk, string $scopedPath): string { $this->bypass(__FUNCTION__); }
    public function assertCanReadTree(string $disk, string $scopedDir): void { $this->bypass(__FUNCTION__); }
    public function scopedKey(string $rel): string { $this->bypass(__FUNCTION__); }
    public function relativeKey(string $key): string { $this->bypass(__FUNCTION__); }
    public function isVisibleKey(string $key): bool { $this->bypass(__FUNCTION__); }
    public function isHeld(string $disk, string $key): bool { $this->bypass(__FUNCTION__); }
    public function filesystemFor(string $disk, string $perm = 'read'): \League\Flysystem\FilesystemOperator { $this->bypass(__FUNCTION__); }
    public function visibleFiles(string $disk, string $relRoot = '', string $perm = 'read'): iterable { $this->bypass(__FUNCTION__); }
    public function upload(string $disk, string $path, array $file, bool $forceUpload = false): array { $this->bypass(__FUNCTION__); }
    public function writeScopedFile(string $disk, string $scopedPath, string $content): void { $this->bypass(__FUNCTION__); }
    public function writeScopedStream(string $disk, string $scopedPath, $stream): void { $this->bypass(__FUNCTION__); }
    public function attachDerivedFile(string $disk, string $srcScopedPath, string $dstScopedPath): void { $this->bypass(__FUNCTION__); }
    public function attachCopiedFile(string $srcDisk, string $srcScopedPath, string $dstDisk, string $dstScopedPath): void { $this->bypass(__FUNCTION__); }
    public function removeKeys(string $disk, array $keys, string $mode, callable $each): void { $this->bypass(__FUNCTION__); }
    public function withIndexBatch(string $disk, callable $fn) { $this->bypass(__FUNCTION__); }
    public function retentionRules(): array { $this->bypass(__FUNCTION__); }
}

test('ModuleHost reaches the owning Files service for every method (trap: any facade call throws)', function () use ($dm, $meta, $secret) {
    $c = mhClaims();
    $fm = FileManagerFactory::wire(new TrapFm($dm, $c, $meta), $c, $dm, $meta, $secret);
    $host = ModuleHost::for($fm, $c, $dm, $meta, null, null, $secret);
    $used = function (callable $fn) use ($fm): array { $fm->touched = []; $fn(); return array_values(array_unique($fm->touched)); };
    $host->writeFile('local', 'users/1/tr/a.txt', 'a');
    $src = 'users/1/tr/a.txt';
    $cases = [
        'validateUserPath' => ['access', fn () => $host->validateUserPath('x.txt', 'local')],
        'assertCanUse' => ['access', fn () => $host->assertCanUse('local', $src)],
        'assertCanModify' => ['access', fn () => $host->assertCanModify('local', $src)],
        'assertCanReadTree' => ['access', fn () => $host->assertCanReadTree('local', 'users/1')],
        'scopedKey' => ['access', fn () => $host->scopedKey('x')],
        'relativeKey' => ['access', fn () => $host->relativeKey($src)],
        'isVisibleKey' => ['access', fn () => $host->isVisibleKey($src)],
        'isHeld' => ['access', fn () => $host->isHeld('local', $src)],
        'filesystem' => ['access', fn () => $host->filesystem('local')],
        'visibleFiles' => ['listing', fn () => iterator_to_array($host->visibleFiles('local', 'tr'))],
        'writeFile' => ['uploads', fn () => $host->writeFile('local', 'users/1/tr/b.txt', 'b')],
        'writeStream' => ['uploads', function () use ($host) { $s = fopen('php://memory', 'r+'); fwrite($s, 'c'); rewind($s); $host->writeStream('local', 'users/1/tr/c.txt', $s); }],
        'attachDerivedFile' => ['uploads', fn () => $host->attachDerivedFile('local', $src, 'users/1/tr/b.txt')],
        'attachCopiedFile' => ['uploads', fn () => $host->attachCopiedFile('local', $src, 'local', 'users/1/tr/b.txt')],
        'removeKeys' => ['trashService', fn () => $host->removeKeys('local', [], 'trash', fn () => null)],
        'withIndexBatch' => ['metaSync', fn () => $host->withIndexBatch('local', fn () => 1)],
        'upload' => ['uploads', function () use ($host) {
            $tmp = tempnam(sys_get_temp_dir(), 'ffmh');
            file_put_contents($tmp, 'u');
            try { $host->upload('local', 'tr', ['name' => 'u.txt', 'tmp_name' => $tmp, 'size' => 1, 'error' => 0]); } finally { @unlink($tmp); }
        }],
    ];
    foreach ($cases as $name => [$svc, $fn]) {
        $got = $used($fn);
        assertTrue(in_array($svc, $got, true), "{$name} must reach {$svc}, touched " . json_encode($got));
    }
    assertEqual([], $used(fn () => $host->retentionRules()), 'retentionRules reads the claims, no service');
});

test('ModuleHost source never calls a FileManager facade method (reflection-derived, alias-proof)', function () {
    $src = file_get_contents(__DIR__ . '/../../api/ModuleHost.php');
    // Tokens only: drop comments so a docblock mentioning a method does not count.
    $code = '';
    foreach (token_get_all($src) as $t) {
        if (is_array($t) && in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true)) {
            continue;
        }
        $code .= is_array($t) ? $t[1] : $t;
    }
    $allowed = ['access', 'uploads', 'listing', 'trashService', 'metaSync', 'isFactoryWired', 'enforces', 'usesStores', '__construct'];
    $facade = [];
    foreach ((new ReflectionClass(FileManager::class))->getMethods(ReflectionMethod::IS_PUBLIC) as $m) {
        if (!$m->isStatic() && !in_array($m->getName(), $allowed, true)) {
            $facade[] = $m->getName();
        }
    }
    assertTrue(count($facade) > 30, 'reflection found the facade methods');
    // A call on anything that is not itself a call result: $this->fm->x(), $fm->x(), $alias->x().
    foreach ($facade as $name) {
        assertTrue(!preg_match('/(?<!\))->' . preg_quote($name, '/') . '\s*\(/', $code), "ModuleHost calls facade ->{$name}()");
    }
    // No alias of the facade: $this->fm may only be followed by an allowed accessor call, or assigned in __construct.
    $n = preg_match_all('/\$this->fm\b(?!\s*->\s*(?:access|uploads|listing|trashService|metaSync)\s*\()/', $code, $mm);
    assertEqual(1, $n, 'only the constructor assignment may mention $this->fm besides accessor calls');
    // $fm (the parameter) is only used inside for() and the constructor.
    assertTrue(substr_count($code, '$fm->') === substr_count($code, '$fm->isFactoryWired()') + substr_count($code, '$fm->enforces(') + substr_count($code, '$fm->usesStores('), 'a bare $fm-> call outside the for() checks');
});

test('for() refuses a DiskManager or metadata repository that is not the FileManager\'s own', function () use ($dm, $meta, $secret, $root) {
    $c = mhClaims();
    $fm = FileManagerFactory::wire(new FileManager($dm, $c, $meta), $c, $dm, $meta, $secret);
    $otherDm = new DiskManager(['local' => ['driver' => 'local', 'root' => $root . '-other', 'url' => '/storage']]);
    $otherMeta = new StorageMetadataHandler($dm);
    foreach (['other disks' => [$otherDm, $meta], 'other meta' => [$dm, $otherMeta]] as $case => [$d, $m]) {
        try {
            ModuleHost::for($fm, $c, $d, $m);
            throw new \RuntimeException("{$case}: accepted");
        } catch (\LogicException $e) {
        }
    }
    assertTrue(ModuleHost::for($fm, $c, $dm, $meta) instanceof ModuleHost, 'own stores accepted');
    // forPublic() keeps the pairing.
    assertTrue(ModuleHost::for($fm, $c, $dm, $meta)->forPublic(portalOwner()) instanceof ModuleHost);
});

test('attachCopiedFile() copies metadata across disks; attachDerivedFile() does not', function () use ($secret) {
    $r1 = sys_get_temp_dir() . '/ff-mh-a-' . bin2hex(random_bytes(3));
    $r2 = sys_get_temp_dir() . '/ff-mh-b-' . bin2hex(random_bytes(3));
    mkdir($r1, 0755, true); mkdir($r2, 0755, true);
    try {
        $dm2 = new DiskManager([
            'local' => ['driver' => 'local', 'root' => $r1, 'url' => '/storage'],
            'other' => ['driver' => 'local', 'root' => $r2, 'url' => '/storage'],
        ]);
        $meta2 = new StorageMetadataHandler($dm2);
        $c = new Claims('u1', ['read', 'write', 'delete'], ['local', 'other'], 'users/1', 50, null, 0, false);
        $fm = FileManagerFactory::wire(new FileManager($dm2, $c, $meta2), $c, $dm2, $meta2, $secret);
        $host = ModuleHost::for($fm, $c, $dm2, $meta2, null, null, $secret);
        assertTrue($host->filesystem('other') === $dm2->disk('other'), 'filesystem() resolves the requested disk');
        $host->writeFile('local', 'users/1/s.txt', 's');
        $meta2->save('local', 'users/1/s.txt', ['title' => 'Cross']);
        $host->writeFile('other', 'users/1/s.txt', 'd');
        $host->attachCopiedFile('local', 'users/1/s.txt', 'other', 'users/1/s.txt');
        assertEqual('Cross', $meta2->get('other', 'users/1/s.txt')['title'] ?? null, 'copied across disks');
        $host->writeFile('other', 'users/1/t.txt', 't');
        $host->attachDerivedFile('local', 'users/1/s.txt', 'users/1/t.txt');
        assertTrue(($meta2->get('other', 'users/1/t.txt')['title'] ?? null) !== 'Cross', 'derived stays on one disk');
    } finally {
        exec('rm -rf ' . escapeshellarg($r1) . ' ' . escapeshellarg($r2));
    }
});

test('upload() honours $forceUpload (dedupe_uploads refuses a duplicate unless forced)', function () use ($dm, $meta, $secret) {
    $c = mhClaims();
    $c->dedupeUploads = true;
    [$host] = mhHost($dm, $meta, $secret, $c);
    $up = function (string $name, bool $force) use ($host): array {
        $tmp = tempnam(sys_get_temp_dir(), 'ffmh');
        file_put_contents($tmp, 'same-bytes-for-dedupe');
        try { return $host->upload('local', 'dd', ['name' => $name, 'tmp_name' => $tmp, 'size' => 21, 'error' => 0], $force); } finally { @unlink($tmp); }
    };
    $first = $up('one.txt', false);
    assertTrue(empty($first['duplicate']), 'first upload is stored');
    $dup = $up('two.txt', false);
    assertEqual(true, $dup['duplicate'] ?? false, 'second identical upload is reported as duplicate');
    $forced = $up('three.txt', true);
    assertTrue(empty($forced['duplicate']), 'forceUpload stores it anyway');
});

test('visibleFiles() honours $perm (a read-only token cannot ask for write)', function () use ($dm, $meta, $secret) {
    $ro = new Claims('u1', ['read'], ['local'], 'users/1', 50, null, 0, false);
    [$host] = mhHost($dm, $meta, $secret, $ro);
    assertEqual('permission_denied', apiCode(fn () => $host->visibleFiles('local', '', 'write')), 'write perm refused');
    assertEqual('permission_denied', apiCode(fn () => $host->visibleFiles('local', '', 'delete')), 'delete perm refused');
    assertTrue(is_iterable($host->visibleFiles('local', '', 'read')), 'read perm allowed');
});

test('isHeld() and filesystem() use the stores the host was built with', function () use ($dm, $meta, $secret) {
    [$host, $fm] = mhHost($dm, $meta, $secret);
    assertTrue($host->filesystem('local') === $dm->disk('local'), 'filesystem() is the host disk');
    assertEqual(false, $host->isHeld('local', 'users/1/none.txt'));
});

echo "\n  Total: " . ($passed + $failed) . "  {$green}Passed: {$passed}{$reset}  {$red}Failed: {$failed}{$reset}\n";
exit($failed > 0 ? 1 : 0);
