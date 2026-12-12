<?php

/**
 * Recording paid modules for the adapter's dual-path tests (docs/design/MODULE-CONTRACT-DESIGN.md,
 * Transition step 5). The same file lives in packages/laravel/tests and packages/wordpress/tests
 * (each package is split to its own repo, so each carries a copy; keep them identical).
 *
 *  - Level 1 (`L1*`): no VersionedModuleInterface, no capability interface; records every by-name
 *    call. Loads on any core, which is how the old-floor run proves the fallback.
 *  - Level 2 (`L2*`): implements the capability interface for real. Declared only when this core
 *    has the interfaces (a core at the adapter's floor does not).
 *  - `Bare*`: installed, but with neither the interface nor the old method (the 501 case).
 *
 * `routes()` is the table both adapters' tests walk: one entry per module route group.
 */

declare(strict_types=1);

namespace FxDual;

use FluxFiles\Claims;
use FluxFiles\DiskManager;
use FluxFiles\FileManager;
use FluxFiles\LicenseCheckInterface;
use FluxFiles\ModuleInterface;

final class Rec
{
    /** @var list<array{0:string,1:list<mixed>}> */
    public static array $calls = [];
    public static ?string $hostUser = null;
    public static int $hostCalls = 0;
    public static ?string $hostMailer = null;
    public static string $hostSecret = '';

    public static function reset(): void
    {
        self::$calls = [];
        self::$hostUser = null;
        self::$hostCalls = 0;
        self::$hostMailer = null;
        self::$hostSecret = '';
    }

    /**
     * What a call did, comparable across levels: the method name without its WithHost suffix,
     * and the plain values (objects, closures and the server secret are not part of "what
     * the request meant").
     *
     * @return list<array{0:string,1:list<mixed>}>
     */
    public static function normalized(string $secret): array
    {
        $out = [];
        foreach (self::$calls as [$name, $args]) {
            $keep = [];
            foreach ($args as $a) {
                if (is_object($a) || $a === $secret || $a === null) {
                    continue;
                }
                $keep[] = $a;
            }
            $out[] = [preg_replace('/WithHost$/', '', $name), $keep];
        }
        return $out;
    }
}

final class LicAll implements LicenseCheckInterface
{
    public function licensed(string $module): bool { return true; }
    public function status(): string { return 'active'; }
    public function info(): array { return ['edition' => 'enterprise', 'status' => 'active', 'modules' => []]; }
}

/** What every recording module returns: enough keys for each route's own post-processing. */
const RET = [
    'ok' => 1, 'url' => 'u', 'token' => 't',
    'items' => [], 'acted' => 0, 'held' => 0, 'dry_run' => true,
    'checked' => 0, 'changed_unexplained' => [], 'missing_unexplained' => [],
];

// ── Level 1 ─────────────────────────────────────────────────────────────────

/**
 * Level 1, with EXPLICIT methods (no __call: is_callable() is true for anything on a magic
 * class, so a typo'd method name in the adapter would pass). The names are the real modules'.
 */
trait L1Rec
{
    public static function claim(): string { return ''; }
    /** @param list<mixed> $a */
    private function rec(string $n, array $a): array { Rec::$calls[] = [$n, $a]; return RET; }
}
final class L1Share implements ModuleInterface
{
    use L1Rec; public static function id(): string { return 'share'; }
    public function createShare(...$a): array { return $this->rec(__FUNCTION__, $a); }
    public function listShares(...$a): array { return $this->rec(__FUNCTION__, $a); }
    public function revokeShare(...$a): array { return $this->rec(__FUNCTION__, $a); }
    public function analytics(...$a): array { return $this->rec(__FUNCTION__, $a); }
}
final class L1Intake implements ModuleInterface
{
    use L1Rec; public static function id(): string { return 'intake'; }
    public function createPortal(...$a): array { return $this->rec(__FUNCTION__, $a); }
    public function listPortals(...$a): array { return $this->rec(__FUNCTION__, $a); }
    public function revokePortal(...$a): array { return $this->rec(__FUNCTION__, $a); }
    public function analytics(...$a): array { return $this->rec(__FUNCTION__, $a); }
}
final class L1Versioning implements ModuleInterface
{
    use L1Rec; public static function id(): string { return 'versioning'; }
    public function listVersions(...$a): array { return $this->rec(__FUNCTION__, $a); }
    public function restore(...$a): array { return $this->rec(__FUNCTION__, $a); }
}
final class L1Ai implements ModuleInterface
{
    use L1Rec; public static function id(): string { return 'ai'; }
    public function run(...$a): array { return $this->rec(__FUNCTION__, $a); }
}
final class L1Ocr implements ModuleInterface
{
    use L1Rec; public static function id(): string { return 'ocr'; }
    public function run(...$a): array { return $this->rec(__FUNCTION__, $a); }
}
final class L1Backup implements ModuleInterface
{
    use L1Rec; public static function id(): string { return 'backup'; }
    public function run(...$a): array { return $this->rec(__FUNCTION__, $a); }
}
final class L1C2pa implements ModuleInterface
{
    use L1Rec; public static function id(): string { return 'c2pa'; }
    public function verify(...$a): array { return $this->rec(__FUNCTION__, $a); }
    public function sign(...$a): array { return $this->rec(__FUNCTION__, $a); }
}

final class L1Webhooks implements ModuleInterface
{
    use L1Rec; public static function id(): string { return 'webhooks'; }
    public function test(...$a): array { return $this->rec(__FUNCTION__, $a); }
    /** @param array<string,mixed> $context */
    public function dispatch(Claims $claims, string $secret, string $event, array $context): void
    {
        Rec::$calls[] = ['dispatch', [$event, $context]];
    }
}

/** The legal-hold module as it was before level 2: the retention interface + by-name place/release/list. */
final class L1LegalHold implements ModuleInterface, \FluxFiles\RetentionProviderInterface
{
    use L1Rec; public static function id(): string { return 'legal-hold'; }
    public function place(...$a): array { return $this->rec(__FUNCTION__, $a); }
    public function release(...$a): array { return $this->rec(__FUNCTION__, $a); }
    public function list(...$a): array { return $this->rec(__FUNCTION__, $a); }
    public function runRetention(FileManager $fm, string $disk, bool $dryRun = true, int $maxActions = 500): array
    {
        Rec::$calls[] = ['runRetention', [$fm, $disk, $dryRun]];
        return RET;
    }
}

/** audit-export before level 2: fixity + verifier interfaces, by-name export/purge. */
final class L1AuditExport implements ModuleInterface, \FluxFiles\FixityProviderInterface, \FluxFiles\AuditVerifierInterface
{
    use L1Rec; public static function id(): string { return 'audit-export'; }
    public function export(...$a): array { return $this->rec(__FUNCTION__, $a); }
    public function purge(...$a): array { return $this->rec(__FUNCTION__, $a); }
    public function runFixityCheck(FileManager $fm, string $disk, $auditEntries, int $budgetBytes = 1073741824, bool $rebaseline = false): array
    {
        Rec::$calls[] = ['runFixityCheck', [$fm, $disk, $auditEntries, $budgetBytes, $rebaseline]];
        return RET;
    }
    public function verifyChain(array $entries): array { Rec::$calls[] = ['verifyChain', []]; return ['ok' => true]; }
}

/** The method but NOT the released interface: retention/fixity were always gated by the interface. */
final class MethodOnlyLegalHold implements ModuleInterface
{
    use L1Rec; public static function id(): string { return 'legal-hold'; }
    public function runRetention(...$a): array { return $this->rec(__FUNCTION__, $a); }
}
final class MethodOnlyAuditExport implements ModuleInterface
{
    use L1Rec; public static function id(): string { return 'audit-export'; }
    public function runFixityCheck(...$a): array { return $this->rec(__FUNCTION__, $a); }
}

final class L1Virus implements ModuleInterface
{
    public static function id(): string { return 'virus'; }
    public static function claim(): string { return 'allow_virus_scan'; }
    public function scanPath(string $p): array { Rec::$calls[] = ['scanPath', [basename($p)]]; return ['clean' => true, 'threat' => null]; }
}

/** Installed, but neither the interface nor the old method. */
final class Bare implements ModuleInterface
{
    public static string $id = 'share';
    public static function id(): string { return self::$id; }
    public static function claim(): string { return ''; }
}
final class BareVirus implements ModuleInterface
{
    public static function id(): string { return 'virus'; }
    public static function claim(): string { return 'allow_virus_scan'; }
}

// ── Level 2 (only on a core that has the interfaces) ────────────────────────

if (interface_exists(\FluxFiles\Module\WebhookEvents::class) && class_exists(\FluxFiles\ModuleHost::class)) {
    trait L2
    {
        public static function claim(): string { return ''; }
        public static function coreApi(): int { return \FluxFiles\ModuleHost::API; }
        /** @param list<mixed> $a */
        private function r(string $n, array $a): array
        {
            Rec::$calls[] = [$n, $a];
            Rec::$hostUser = $a[0]->claims()->userId;
            Rec::$hostCalls++;
            Rec::$hostMailer = $a[0]->mailer() === null ? null : get_class($a[0]->mailer());
            Rec::$hostSecret = $a[0]->streamSecret();
            $a[0]->audit('dual_probe', 'local', 'probe-key', 'via-host');
            return RET;
        }
    }
    final class L2Share implements \FluxFiles\VersionedModuleInterface, \FluxFiles\Module\ShareProvider
    {
        use L2; public static function id(): string { return 'share'; }
        public function createShareWithHost(\FluxFiles\ModuleHost $h, array $b): array { return $this->r(__FUNCTION__, func_get_args()); }
        public function listSharesWithHost(\FluxFiles\ModuleHost $h, string $d): array { return $this->r(__FUNCTION__, func_get_args()); }
        public function revokeShareWithHost(\FluxFiles\ModuleHost $h, string $d, string $j): array { return $this->r(__FUNCTION__, func_get_args()); }
        public function analyticsWithHost(\FluxFiles\ModuleHost $h, string $d, string $j, int $l, int $o, ?string $e): array { return $this->r(__FUNCTION__, func_get_args()); }
    }
    final class L2Intake implements \FluxFiles\VersionedModuleInterface, \FluxFiles\Module\IntakeProvider
    {
        use L2; public static function id(): string { return 'intake'; }
        public function createPortalWithHost(\FluxFiles\ModuleHost $h, array $b): array { return $this->r(__FUNCTION__, func_get_args()); }
        public function listPortalsWithHost(\FluxFiles\ModuleHost $h, string $d): array { return $this->r(__FUNCTION__, func_get_args()); }
        public function revokePortalWithHost(\FluxFiles\ModuleHost $h, string $d, string $j): array { return $this->r(__FUNCTION__, func_get_args()); }
        public function analyticsWithHost(\FluxFiles\ModuleHost $h, string $d, string $j, int $l, int $o, ?string $e): array { return $this->r(__FUNCTION__, func_get_args()); }
    }
    final class L2Versioning implements \FluxFiles\VersionedModuleInterface, \FluxFiles\Module\VersioningProvider
    {
        use L2; public static function id(): string { return 'versioning'; }
        public function listVersionsWithHost(\FluxFiles\ModuleHost $h, string $d, string $p): array { return $this->r(__FUNCTION__, func_get_args()); }
        public function restoreWithHost(\FluxFiles\ModuleHost $h, string $d, string $p, string $v): array { return $this->r(__FUNCTION__, func_get_args()); }
    }
    final class L2Webhooks implements \FluxFiles\VersionedModuleInterface, \FluxFiles\Module\WebhookDispatcher, \FluxFiles\Module\WebhookEvents
    {
        use L2; public static function id(): string { return 'webhooks'; }
        public function testWithHost(\FluxFiles\ModuleHost $h): array { return $this->r(__FUNCTION__, func_get_args()); }
        /** @param array<string,mixed> $context */
        public function dispatchWithHost(\FluxFiles\ModuleHost $h, string $event, array $context): void { $this->r(__FUNCTION__, [$h, $event, $context]); }
    }
    final class L2Ai implements \FluxFiles\VersionedModuleInterface, \FluxFiles\Module\AiVisionProvider
    {
        use L2; public static function id(): string { return 'ai'; }
        public function runWithHost(\FluxFiles\ModuleHost $h, array $b): array { return $this->r(__FUNCTION__, func_get_args()); }
    }
    final class L2Ocr implements \FluxFiles\VersionedModuleInterface, \FluxFiles\Module\OcrProvider
    {
        use L2; public static function id(): string { return 'ocr'; }
        public function runWithHost(\FluxFiles\ModuleHost $h, array $b): array { return $this->r(__FUNCTION__, func_get_args()); }
    }
    final class L2Backup implements \FluxFiles\VersionedModuleInterface, \FluxFiles\Module\BackupProvider
    {
        use L2; public static function id(): string { return 'backup'; }
        public function runWithHost(\FluxFiles\ModuleHost $h, array $b): array { return $this->r(__FUNCTION__, func_get_args()); }
    }
    final class L2C2pa implements \FluxFiles\VersionedModuleInterface, \FluxFiles\Module\C2paProvider
    {
        use L2; public static function id(): string { return 'c2pa'; }
        public function verifyWithHost(\FluxFiles\ModuleHost $h, array $b): array { return $this->r(__FUNCTION__, func_get_args()); }
        public function signWithHost(\FluxFiles\ModuleHost $h, array $b): array { return $this->r(__FUNCTION__, func_get_args()); }
    }
    final class L2LegalHold implements \FluxFiles\VersionedModuleInterface, \FluxFiles\Module\LegalHoldProvider, \FluxFiles\Module\RetentionProvider
    {
        use L2; public static function id(): string { return 'legal-hold'; }
        public function placeWithHost(\FluxFiles\ModuleHost $h, string $d, string $p, string $r): array { return $this->r(__FUNCTION__, func_get_args()); }
        public function releaseWithHost(\FluxFiles\ModuleHost $h, string $d, string $i, string $r): array { return $this->r(__FUNCTION__, func_get_args()); }
        public function listWithHost(\FluxFiles\ModuleHost $h, string $d, bool $inc): array { return $this->r(__FUNCTION__, func_get_args()); }
        public function runRetentionWithHost(\FluxFiles\ModuleHost $h, string $disk, bool $dryRun, int $maxActions = 500): array { return $this->r(__FUNCTION__, func_get_args()); }
    }
    final class L2AuditExport implements \FluxFiles\VersionedModuleInterface, \FluxFiles\Module\AuditExportProvider, \FluxFiles\Module\FixityProvider, \FluxFiles\AuditVerifierInterface
    {
        use L2; public static function id(): string { return 'audit-export'; }
        public function exportWithHost(\FluxFiles\ModuleHost $h, array $f, string $fmt): void { $this->r(__FUNCTION__, func_get_args()); }
        public function purgeWithHost(\FluxFiles\ModuleHost $h, string $d, int $b): array { return $this->r(__FUNCTION__, func_get_args()); }
        public function runFixityCheckWithHost(\FluxFiles\ModuleHost $h, string $d, array|callable $a, int $b, bool $r): array { return $this->r(__FUNCTION__, func_get_args()); }
        public function verifyChain(array $entries): array { Rec::$calls[] = ['verifyChain', []]; return ['ok' => true]; }
    }
    /** Has the interface AND the old method, but declares no level: it stays on the by-name path. */
    final class ShareHalf implements ModuleInterface, \FluxFiles\Module\ShareProvider
    {
        public static function id(): string { return 'share'; }
        public static function claim(): string { return ''; }
        public function createShareWithHost(\FluxFiles\ModuleHost $h, array $b): array { Rec::$calls[] = ['LEVEL2 ran', []]; return RET; }
        public function listSharesWithHost(\FluxFiles\ModuleHost $h, string $d): array { Rec::$calls[] = ['LEVEL2 ran', []]; return RET; }
        public function revokeShareWithHost(\FluxFiles\ModuleHost $h, string $d, string $j): array { Rec::$calls[] = ['LEVEL2 ran', []]; return RET; }
        public function analyticsWithHost(\FluxFiles\ModuleHost $h, string $d, string $j, int $l, int $o, ?string $e): array { Rec::$calls[] = ['LEVEL2 ran', []]; return RET; }
        public function listShares(DiskManager $d, Claims $c, string $disk): array { Rec::$calls[] = ['listShares', [$disk]]; return RET; }
    }
    /** Declares a level this core does not run: no method may run. */
    final class ShareFuture implements \FluxFiles\VersionedModuleInterface
    {
        public static function id(): string { return 'share'; }
        public static function claim(): string { return ''; }
        public static function coreApi(): int { return \FluxFiles\ModuleHost::API + 1; }
        public function listShares(DiskManager $d, Claims $c, string $disk): array { Rec::$calls[] = ['FUTURE ran', []]; return RET; }
    }
    final class L2Virus implements \FluxFiles\VersionedModuleInterface, \FluxFiles\Module\VirusScanner
    {
        public static function id(): string { return 'virus'; }
        public static function claim(): string { return 'allow_virus_scan'; }
        public static function coreApi(): int { return \FluxFiles\ModuleHost::API; }
        public function scanPath(string $p): array { Rec::$calls[] = ['scanPath', [basename($p)]]; return ['clean' => true, 'threat' => null]; }
    }
}

/**
 * One row per module route: [label, module id, level-1 class, level-2 class (null = none here),
 * Laravel action, WordPress handler, HTTP verb, request fields, the by-name method the module
 * records at level 1, the per-route claims/perms the token needs].
 *
 * @return list<array<string,mixed>>
 */
function routes(): array
{
    $audit = ['perms' => ['read', 'write', 'delete', 'audit']];
    $ns = __NAMESPACE__ . '\\';
    $l2 = static fn (string $c): ?string => class_exists($ns . $c) ? $ns . $c : null;
    return [
        ['label' => 'share create',     'id' => 'share',        'l1' => $ns . 'L1Share',       'l2' => $l2('L2Share'),       'lv' => 'share',     'wp' => 'handleShareCreate',     'verb' => 'POST', 'req' => ['disk' => 'local', 'path' => 'a.txt'], 'name' => 'createShare', 'tok' => []],
        ['label' => 'share list',       'id' => 'share',        'l1' => $ns . 'L1Share',       'l2' => $l2('L2Share'),       'lv' => 'shareList',       'wp' => 'handleShareList',       'verb' => 'GET',  'req' => ['disk' => 'local'], 'name' => 'listShares', 'tok' => []],
        ['label' => 'share revoke',     'id' => 'share',        'l1' => $ns . 'L1Share',       'l2' => $l2('L2Share'),       'lv' => 'shareRevoke',     'wp' => 'handleShareRevoke',     'verb' => 'POST', 'req' => ['disk' => 'local', 'jti' => 'j1'], 'name' => 'revokeShare', 'tok' => []],
        ['label' => 'share analytics',  'id' => 'share',        'l1' => $ns . 'L1Share',       'l2' => $l2('L2Share'),       'lv' => 'shareAnalytics',  'wp' => 'handleShareAnalytics',  'verb' => 'GET',  'req' => ['disk' => 'local', 'jti' => 'j1', 'limit' => '7', 'offset' => '2', 'event' => 'view'], 'name' => 'analytics', 'tok' => []],
        ['label' => 'intake create',    'id' => 'intake',       'l1' => $ns . 'L1Intake',      'l2' => $l2('L2Intake'),      'lv' => 'intake',          'wp' => 'handleIntakeCreate',    'verb' => 'POST', 'req' => ['disk' => 'local', 'path' => 'in'], 'name' => 'createPortal', 'tok' => []],
        ['label' => 'intake list',      'id' => 'intake',       'l1' => $ns . 'L1Intake',      'l2' => $l2('L2Intake'),      'lv' => 'intakeList',      'wp' => 'handleIntakeList',      'verb' => 'GET',  'req' => ['disk' => 'local'], 'name' => 'listPortals', 'tok' => []],
        ['label' => 'intake revoke',    'id' => 'intake',       'l1' => $ns . 'L1Intake',      'l2' => $l2('L2Intake'),      'lv' => 'intakeRevoke',    'wp' => 'handleIntakeRevoke',    'verb' => 'POST', 'req' => ['disk' => 'local', 'jti' => 'j2'], 'name' => 'revokePortal', 'tok' => []],
        ['label' => 'intake analytics', 'id' => 'intake',       'l1' => $ns . 'L1Intake',      'l2' => $l2('L2Intake'),      'lv' => 'intakeAnalytics', 'wp' => 'handleIntakeAnalytics', 'verb' => 'GET',  'req' => ['disk' => 'local', 'jti' => 'j2'], 'name' => 'analytics', 'tok' => []],
        ['label' => 'versions list',    'id' => 'versioning',   'l1' => $ns . 'L1Versioning',  'l2' => $l2('L2Versioning'),  'lv' => 'versions',        'wp' => 'handleVersions',        'verb' => 'GET',  'req' => ['disk' => 'local', 'path' => 'a.txt'], 'name' => 'listVersions', 'tok' => []],
        ['label' => 'versions restore', 'id' => 'versioning',   'l1' => $ns . 'L1Versioning',  'l2' => $l2('L2Versioning'),  'lv' => 'versionsRestore', 'wp' => 'handleVersionsRestore', 'verb' => 'POST', 'req' => ['disk' => 'local', 'path' => 'a.txt', 'version_id' => 'v1'], 'name' => 'restore', 'tok' => []],
        ['label' => 'webhooks test',    'id' => 'webhooks',     'l1' => $ns . 'L1Webhooks',    'l2' => $l2('L2Webhooks'),    'lv' => 'webhooksTest',    'wp' => 'handleWebhooksTest',    'verb' => 'POST', 'req' => [], 'name' => 'test', 'tok' => []],
        ['label' => 'ai vision',        'id' => 'ai',           'l1' => $ns . 'L1Ai',          'l2' => $l2('L2Ai'),          'lv' => 'aiVision',        'wp' => 'handleAiVision',        'verb' => 'POST', 'req' => ['disk' => 'local', 'path' => 'a.png', 'op' => 'bg_remove'], 'name' => 'run', 'tok' => []],
        ['label' => 'ocr',              'id' => 'ocr',          'l1' => $ns . 'L1Ocr',         'l2' => $l2('L2Ocr'),         'lv' => 'ocr',             'wp' => 'handleOcr',             'verb' => 'POST', 'req' => ['disk' => 'local', 'path' => 'a.png'], 'name' => 'run', 'tok' => []],
        ['label' => 'backup',           'id' => 'backup',       'l1' => $ns . 'L1Backup',      'l2' => $l2('L2Backup'),      'lv' => 'backup',          'wp' => 'handleBackup',          'verb' => 'POST', 'req' => ['from_disk' => 'local', 'to_disk' => 'local', 'path' => ''], 'name' => 'run', 'tok' => []],
        ['label' => 'c2pa verify',      'id' => 'c2pa',         'l1' => $ns . 'L1C2pa',        'l2' => $l2('L2C2pa'),        'lv' => 'c2pa',            'wp' => 'handleC2pa',            'verb' => 'POST', 'req' => ['disk' => 'local', 'path' => 'a.png'], 'name' => 'verify', 'tok' => []],
        ['label' => 'c2pa sign',        'id' => 'c2pa',         'l1' => $ns . 'L1C2pa',        'l2' => $l2('L2C2pa'),        'lv' => 'c2paSign',        'wp' => 'handleC2paSign',        'verb' => 'POST', 'req' => ['disk' => 'local', 'path' => 'a.png'], 'name' => 'sign', 'tok' => []],
        ['label' => 'hold place',       'id' => 'legal-hold',   'l1' => $ns . 'L1LegalHold',   'l2' => $l2('L2LegalHold'),   'lv' => 'hold',            'wp' => 'handleHold',            'verb' => 'POST', 'req' => ['disk' => 'local', 'path' => 'a.txt', 'reason' => 'case 7'], 'name' => 'place', 'tok' => $audit],
        ['label' => 'hold release',     'id' => 'legal-hold',   'l1' => $ns . 'L1LegalHold',   'l2' => $l2('L2LegalHold'),   'lv' => 'holdRelease',     'wp' => 'handleHoldRelease',     'verb' => 'POST', 'req' => ['disk' => 'local', 'hold_id' => 'h1', 'reason' => 'done'], 'name' => 'release', 'tok' => $audit],
        ['label' => 'hold list',        'id' => 'legal-hold',   'l1' => $ns . 'L1LegalHold',   'l2' => $l2('L2LegalHold'),   'lv' => 'holdList',        'wp' => 'handleHoldList',        'verb' => 'GET',  'req' => ['disk' => 'local', 'include_released' => '1'], 'name' => 'list', 'tok' => $audit],
        ['label' => 'retention run',    'id' => 'legal-hold',   'l1' => $ns . 'L1LegalHold',   'l2' => $l2('L2LegalHold'),   'lv' => 'retentionRun',    'wp' => 'handleRetentionRun',    'verb' => 'POST', 'req' => ['disk' => 'local', 'dry_run' => false], 'name' => 'runRetention', 'tok' => $audit],
        ['label' => 'fixity check',     'id' => 'audit-export', 'l1' => $ns . 'L1AuditExport', 'l2' => $l2('L2AuditExport'), 'lv' => 'fixityCheck',     'wp' => 'handleFixityCheck',     'verb' => 'POST', 'req' => ['disk' => 'local', 'rebaseline' => true], 'name' => 'runFixityCheck', 'tok' => $audit],
        ['label' => 'audit purge',      'id' => 'audit-export', 'l1' => $ns . 'L1AuditExport', 'l2' => $l2('L2AuditExport'), 'lv' => 'auditPurge',      'wp' => 'handleAuditPurge',      'verb' => 'POST', 'req' => ['disk' => 'local', 'before' => 1700000000], 'name' => 'purge', 'tok' => $audit],
    ];
}
