<?php

/**
 * FLUXFILES_HIDDEN_NAMES: hidden from listings and search, refused as a new name,
 * and nothing changes when unset.
 *
 * Usage:
 *   php tests/unit/test-hidden-names.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use FluxFiles\ApiException;
use FluxFiles\Claims;
use FluxFiles\DiskManager;
use FluxFiles\FileManager;
use FluxFiles\HiddenNames;
use FluxFiles\StorageMetadataHandler;

$green = "\033[32m"; $red = "\033[31m"; $reset = "\033[0m";
$passed = 0; $failed = 0;

function test(string $name, callable $fn): void
{
    global $passed, $failed, $green, $red, $reset;
    try { $fn(); echo "  {$green}PASS{$reset} {$name}\n"; $passed++; }
    catch (\Throwable $e) { echo "  {$red}FAIL{$reset} {$name}: {$e->getMessage()}\n"; $failed++; }
}
function assertTrue($c, string $m): void { if (!$c) throw new \RuntimeException($m); }
function refused(callable $fn): string
{
    try { $fn(); } catch (ApiException $e) { return $e->getErrorCode() ?? ''; }
    return 'accepted';
}

$root = sys_get_temp_dir() . '/fx-hidden-' . bin2hex(random_bytes(4));
mkdir($root . '/t1/_Thumbs/sub', 0777, true);
mkdir($root . '/t1/photos', 0777, true);
file_put_contents($root . '/t1/_Thumbs/a.txt', 'a');
file_put_contents($root . '/t1/photos/Thumbs.db', 'b');
file_put_contents($root . '/t1/photos/cat.txt', 'c');

$disks = new DiskManager(['local' => ['driver' => 'local', 'root' => $root, 'url' => '/x']]);
$claims = Claims::fromJwtPayload((object) [
    'sub' => 'u', 'perms' => ['read', 'write', 'delete'], 'disks' => ['local'], 'prefix' => 't1',
    'max_upload' => 10, 'show_hidden' => true, 'exp' => time() + 60,
]);
$meta = new StorageMetadataHandler($disks);
$fm = new FileManager($disks, $claims, $meta);

$names = function (string $path) use ($fm): array {
    $res = $fm->list('local', $path);
    $items = $res['items'] ?? $res;
    $n = array_column($items, 'name');
    sort($n);
    return $n;
};

test('unset hides nothing', function () use ($names) {
    unset($_ENV['FLUXFILES_HIDDEN_NAMES']);
    assertTrue($names('') === ['_Thumbs', 'photos'], implode(',', $names('')));
    assertTrue(!HiddenNames::matches('_Thumbs'), 'no match when unset');
});

$_ENV['FLUXFILES_HIDDEN_NAMES'] = ' _thumbs , Thumbs.db,, t1 ';

test('listing drops hidden files and folders, any depth, any case', function () use ($names) {
    assertTrue($names('') === ['photos'], 'root: ' . implode(',', $names('')));
    assertTrue($names('photos') === ['cat.txt'], 'photos: ' . implode(',', $names('photos')));
});
test('the token prefix is never judged', function () use ($names) {
    assertTrue($names('') !== [], 'prefix t1 is in the list but the tree must stay');
    assertTrue(!HiddenNames::matches('t1/photos', 't1'), 'prefix stripped');
});
test('only whole names match', function () {
    assertTrue(!HiddenNames::matches('my_thumbs/x') && !HiddenNames::matches('_thumbs2'), 'partial matched');
});
test('creating a hidden name is refused', function () use ($fm) {
    $got = [
        refused(fn () => $fm->mkdir('local', '_thumbs')),
        refused(fn () => $fm->mkdir('local', 'photos/Thumbs.db/x')),
        refused(fn () => $fm->rename('local', 'photos/cat.txt', 'THUMBS.DB')),
        refused(fn () => $fm->move('local', 'photos/cat.txt', 'thumbs.db')),
        refused(fn () => $fm->copy('local', 'photos/cat.txt', 'thumbs.db')),
        refused(fn () => $fm->validateUploadName('thumbs.db')),
    ];
    assertTrue($got === array_fill(0, 6, 'name_hidden'), implode(',', $got));
});
test('search leaves hidden paths out', function () use ($meta) {
    $meta->save('local', 't1/_Thumbs/a.txt', ['title' => 'needle']);
    $meta->save('local', 't1/photos/cat.txt', ['title' => 'needle']);
    $keys = array_column($meta->search('local', 'needle', 50, 't1', true), 'file_key');
    assertTrue($keys === ['t1/photos/cat.txt'], implode(',', $keys));
});
test('visibleFiles-style checks agree', function () use ($fm) {
    assertTrue(!$fm->isVisibleKey('t1/_Thumbs/a.txt') && $fm->isVisibleKey('t1/photos/cat.txt'), 'visibility');
});

exec('rm -rf ' . escapeshellarg($root));
echo "\n  Total: " . ($passed + $failed) . "  {$green}Passed: {$passed}{$reset}  {$red}Failed: {$failed}{$reset}\n\n";
exit($failed > 0 ? 1 : 0);
