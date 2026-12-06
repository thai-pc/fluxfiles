<?php

/**
 * show_hidden is one rule for every route: a token that can't list a dotfile can't
 * delete, trash, create, un-watermark or find it in the trash or the usage breakdown
 * either. (WordPress.org review round 4 found metadata reads and hold status reading
 * hidden paths; an audit then found the routes below.)
 *
 * Usage: php tests/unit/test-hidden-path-routes.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use FluxFiles\ApiException;
use FluxFiles\Claims;
use FluxFiles\DiskManager;
use FluxFiles\FileManager;
use FluxFiles\QuotaManager;
use FluxFiles\StorageMetadataHandler;

$fail = 0;
$check = static function (string $name, bool $ok) use (&$fail): void {
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . "\n";
    $fail += $ok ? 0 : 1;
};
$denied = static function (callable $fn): bool {
    try {
        $fn();
    } catch (ApiException $e) {
        return $e->getHttpCode() === 403;
    }
    return false;
};

$root = sys_get_temp_dir() . '/fluxfiles-hidden-' . bin2hex(random_bytes(4));
mkdir($root . '/.git', 0777, true);
mkdir($root . '/docs', 0777, true);
file_put_contents($root . '/.env', 'SECRET=1');
file_put_contents($root . '/.git/config', str_repeat('g', 300));
file_put_contents($root . '/docs/a.txt', 'hello');

$dm = new DiskManager(['local' => ['driver' => 'local', 'root' => $root, 'url' => '/storage']]);
$meta = new StorageMetadataHandler($dm);
$plain = new Claims('u', ['read', 'write', 'delete'], ['local'], '', 50, null, 0, false);
$admin = new Claims('u', ['read', 'write', 'delete'], ['local'], '', 50, null, 0, false);
$admin->showHidden = true;
$fm = new FileManager($dm, $plain, $meta);
$fmAdmin = new FileManager($dm, $admin, $meta);

$check('delete(.env) refused without show_hidden', $denied(fn () => $fm->delete('local', '.env')));
$check('trash(.env) refused without show_hidden', $denied(fn () => $fm->trash('local', '.env')));
$check('trash(.git/config) refused (hidden folder segment)', $denied(fn () => $fm->trash('local', '.git/config')));
$check('mkdir(.cache) refused without show_hidden', $denied(fn () => $fm->mkdir('local', '.cache')));
$check('mkdir(docs/.x) refused without show_hidden', $denied(fn () => $fm->mkdir('local', 'docs/.x')));
$check('removeWatermark(.env) refused without show_hidden', $denied(fn () => $fm->removeWatermark('local', '.env')));
$check('the file is still there', is_file($root . '/.env'));
$check('assertCanReadScopedPath(.env) refused', $denied(fn () => $fm->assertCanReadScopedPath('.env', 'local')));

// Visible paths are unaffected.
$fm->mkdir('local', 'docs/sub');
$check('mkdir of a visible folder still works', is_dir($root . '/docs/sub'));

// show_hidden may act on them; a trashed dotfile stays out of a plain token's trash list.
$fmAdmin->trash('local', '.env');
$check('show_hidden token can trash .env', !is_file($root . '/.env'));
$adminList = array_map(static fn ($e) => $e['original_key'] ?? $e['path'] ?? '', $fmAdmin->listTrash('local')['items'] ?? $fmAdmin->listTrash('local'));
$plainList = array_map(static fn ($e) => $e['original_key'] ?? $e['path'] ?? '', $fm->listTrash('local')['items'] ?? $fm->listTrash('local'));
$check('show_hidden token sees it in the trash', in_array('.env', $adminList, true));
$check('plain token does not', !in_array('.env', $plainList, true));
$fm->trash('local', 'docs/a.txt');
$plainList = array_map(static fn ($e) => $e['original_key'] ?? $e['path'] ?? '', $fm->listTrash('local')['items'] ?? $fm->listTrash('local'));
$check('plain token still sees its visible trashed file', in_array('docs/a.txt', $plainList, true));

// Usage breakdown: dot-folder names only for show_hidden; bytes count either way.
$qm = new QuotaManager($dm);
$folders = static fn (array $b): array => array_map(static fn ($f) => $f['path'], $b['by_folder']);
$hidden = $qm->getUsageBreakdown('local', '', 10, 1, false);
$shown = $qm->getUsageBreakdown('local', '', 10, 1, true);
$check('breakdown without show_hidden names no dot-folder', !in_array('/.git', $folders($hidden), true));
$check('breakdown with show_hidden names it', in_array('/.git', $folders($shown), true));
$check('totals are the same either way', $hidden['total_size'] === $shown['total_size'] && $hidden['file_count'] === $shown['file_count']);
$check('default (old callers) keeps the old breakdown', $folders($qm->getUsageBreakdown('local', '', 10, 1)) === $folders($shown));

// cleanup
$rm = static function (string $d) use (&$rm): void {
    foreach (array_diff((array) scandir($d), ['.', '..']) as $e) {
        is_dir("$d/$e") && !is_link("$d/$e") ? $rm("$d/$e") : @unlink("$d/$e");
    }
    @rmdir($d);
};
$rm($root);

exit($fail ? 1 : 0);
