<?php

/**
 * owner_only cannot be bypassed by spelling an existing path differently (letter case,
 * Unicode NFC/NFD) on a case- or normalization-insensitive local filesystem: the DB
 * backend looks ownership up by the exact key, so `REPORT.txt` used to miss Alice's
 * row, read as "legacy, no owner", and let Bob delete her `report.txt`.
 *
 * On a case-sensitive filesystem (Linux CI) `REPORT.txt` is simply another, missing
 * file; the checks that need case-insensitivity are skipped there.
 *
 * Usage: php tests/unit/test-owner-case.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use FluxFiles\ApiException;
use FluxFiles\Claims;
use FluxFiles\Db\Connection;
use FluxFiles\Db\DbMetadataHandler;
use FluxFiles\Db\MigrationRunner;
use FluxFiles\DiskManager;
use FluxFiles\FileManager;

$fail = 0;
$check = static function (string $name, bool $ok) use (&$fail): void {
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . "\n";
    $fail += $ok ? 0 : 1;
};
$code = static function (callable $fn): string {
    try {
        $fn();
    } catch (ApiException $e) {
        return (string) $e->getErrorCode();
    }
    return 'allowed';
};

$root = sys_get_temp_dir() . '/fluxfiles-ownercase-' . bin2hex(random_bytes(4));
mkdir($root . '/team/shared', 0777, true);
file_put_contents($root . '/team/report.txt', 'alice');
file_put_contents($root . '/team/shared/plan.txt', 'alice');
$caseInsensitive = file_exists($root . '/team/REPORT.txt');

$dbFile = $root . '.sqlite3';
$conn = new Connection('sqlite:' . $dbFile);
(new MigrationRunner($conn))->migrate(__DIR__ . '/../../db/migrations');
$dm = new DiskManager(['local' => ['driver' => 'local', 'root' => $root, 'url' => '/storage']]);
$meta = new DbMetadataHandler($conn, $dm);
$meta->save('local', 'team/report.txt', ['uploaded_by' => 'alice']);
$meta->save('local', 'team/shared/plan.txt', ['uploaded_by' => 'alice']);

$bob = new FileManager($dm, new Claims('bob', ['read', 'write', 'delete'], ['local'], 'team', 50, null, 0, true), $meta);

$check('exact spelling: Bob is refused (owner_only)', $code(fn () => $bob->delete('local', 'report.txt')) === 'owner_only');
if ($caseInsensitive) {
    $check('REPORT.txt: refused as a spelling mismatch', $code(fn () => $bob->delete('local', 'REPORT.txt')) === 'path_case_mismatch');
    $check('SHARED folder: refused as a spelling mismatch', $code(fn () => $bob->delete('local', 'SHARED')) === 'path_case_mismatch');
    $check('Shared/plan.txt: refused (mismatch in a folder segment)', $code(fn () => $bob->trash('local', 'Shared/plan.txt')) === 'path_case_mismatch');
    $check("Alice's files are still there", is_file($root . '/team/report.txt') && is_file($root . '/team/shared/plan.txt'));
} else {
    echo "skip (case-sensitive filesystem): spelling-variant checks\n";
}
$alice = new FileManager($dm, new Claims('alice', ['read', 'write', 'delete'], ['local'], 'team', 50, null, 0, true), $meta);
$check('Alice can still delete her own file', $code(fn () => $alice->delete('local', 'report.txt')) === 'allowed');

@unlink($dbFile);
exec('rm -rf ' . escapeshellarg($root));
exit($fail > 0 ? 1 : 0);
