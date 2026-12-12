<?php
declare(strict_types=1);

/**
 * src/main.js's FM_VENDOR_VER and FM_CHUNK_VER (the ?v= of the lazily loaded CodeMirror files)
 * must equal the content hash of those vendor trees, so a vendor-only update
 * changes the URL and the long-lived immutable cache can't pin the old file.
 * Fix: `bash scripts/build-ui.sh` (runs scripts/stamp-ver.mjs).
 */

$assets = dirname(__DIR__, 2) . '/assets';
$pass = 0;
$fail = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    if ($ok) { $pass++; echo "  \033[32m✓\033[0m {$name}\n"; }
    else { $fail++; echo "  \033[31m✗\033[0m {$name} {$detail}\n"; }
}

function treeHash(string $dir): string
{
    $files = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if ($f->isFile()) {
            $files[] = str_replace('\\', '/', substr($f->getPathname(), strlen($dir) + 1));
        }
    }
    sort($files, SORT_STRING);
    $h = hash_init('md5');
    foreach ($files as $r) {
        hash_update($h, $r . "\0");
        hash_update($h, (string) file_get_contents($dir . '/' . $r));
        hash_update($h, "\0");
    }
    return substr(hash_final($h), 0, 10);
}

echo "FM_VENDOR_VER matches vendor trees\n";
$js = (string) file_get_contents($assets . '/src/main.js');
check('src/main.js declares FM_VENDOR_VER', preg_match("/^const FM_VENDOR_VER = \\{ codemirror: '([0-9a-f]{10})' \\}; \\/\\/ vendor-ver\$/m", $js, $m) === 1);
foreach (['codemirror' => 1] as $name => $i) {
    $want = treeHash($assets . '/vendor/' . $name);
    check("{$name} hash is current", ($m[$i] ?? '') === $want, "(src/main.js has " . ($m[$i] ?? 'none') . ", files hash to {$want} - run bash scripts/build-ui.sh)");
}
check('no leftover FM_ASSETS_VER', !str_contains($js, 'FM_ASSETS_VER'));

echo "\nFM_CHUNK_VER matches assets/ui/*.min.js\n";
check('src/main.js declares FM_CHUNK_VER', preg_match("/^const FM_CHUNK_VER = \\{ (.*) \\}; \\/\\/ chunk-ver\$/m", $js, $cm) === 1);
$stamped = [];
preg_match_all("/'([a-z0-9-]+)': '([0-9a-f]{10})'/", $cm[1] ?? '', $pairs, PREG_SET_ORDER);
foreach ($pairs as [, $n, $h]) {
    $stamped[$n] = $h;
}
$onDisk = [];
foreach (glob($assets . '/ui/*.min.js') ?: [] as $f) {
    $onDisk[basename($f, '.min.js')] = substr(md5_file($f), 0, 10);
}
ksort($stamped);
ksort($onDisk);
check('the stamped chunks are exactly the built ones', array_keys($stamped) === array_keys($onDisk), '(stamped ' . implode(',', array_keys($stamped)) . ' / built ' . implode(',', array_keys($onDisk)) . ' - run bash scripts/build-ui.sh)');
foreach ($stamped as $n => $h) {
    check("chunk {$n} hash is current", ($onDisk[$n] ?? '') === $h, "(src/main.js has {$h}, file hashes to " . ($onDisk[$n] ?? 'none') . ' - run bash scripts/build-ui.sh)');
}

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail > 0 ? 1 : 0);
