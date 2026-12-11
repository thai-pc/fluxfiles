<?php

/**
 * The repo-root Docker context (Makefile test/shell, docker-compose, CI image builds)
 * must never carry what a dev checkout keeps out of git: the licence and release
 * signing keys, private docs and the proprietary paid modules. `docker/Dockerfile`
 * does `COPY . .`, so a path missing from .dockerignore lands in the image.
 * Every private entry in .gitignore (docs/*, packages/<paid module>/) must be
 * repeated in .dockerignore.
 *
 * Usage: php tests/unit/test-dockerignore-private.php
 */

declare(strict_types=1);

$root = dirname(__DIR__, 4);
$git = (string) @file_get_contents($root . '/.gitignore');
$docker = (string) @file_get_contents($root . '/.dockerignore');
if ($git === '' || $docker === '') {
    echo "SKIP: .gitignore/.dockerignore not found (not a monorepo checkout)\n";
    exit(0);
}

$dockerLines = array_map(static fn ($l) => rtrim(trim($l), '/'), explode("\n", $docker));
$failed = 0;
$checked = 0;
// The data dir holds a licence key and proprietary module code (ACTIVATION-UX-DESIGN.md):
// neither may reach git or an image, whatever the checkout ran locally.
foreach (['packages/core/storage/modules/', 'packages/core/storage/license/'] as $must) {
    $checked++;
    if (!str_contains($git, $must)) {
        echo "  FAIL .gitignore lacks '{$must}'\n";
        $failed++;
    }
}
foreach (['**/storage/modules', '**/storage/license'] as $must) {
    $checked++;
    if (!in_array($must, $dockerLines, true)) {
        echo "  FAIL .dockerignore lacks '{$must}' (a key or paid module code would be baked into the image)\n";
        $failed++;
    }
}
foreach (explode("\n", $git) as $line) {
    $line = trim($line);
    if ($line === '' || $line[0] === '#' || $line[0] === '!') {
        continue;
    }
    $isPrivateDoc = str_starts_with($line, 'docs/');
    $isModule = (bool) preg_match('#^packages/[a-z0-9-]+/$#', $line)
        && !preg_match('#^packages/(react|vue|node)/#', $line);
    if (!$isPrivateDoc && !$isModule) {
        continue;
    }
    $checked++;
    if (!in_array(rtrim($line, '/'), $dockerLines, true)) {
        echo "  FAIL .dockerignore lacks '{$line}' (it is private in .gitignore)\n";
        $failed++;
    }
}
foreach (['docs/*.key', 'docs/*.SECRET.txt', 'packages/wordpress-pro', '**/.env', '**/.env.*', '**/*.sqlite', '**/*.sqlite3', '**/*.sqlite-*', '**/storage/license'] as $must) {
    $checked++;
    if (!in_array($must, $dockerLines, true)) {
        echo "  FAIL .dockerignore lacks '{$must}'\n";
        $failed++;
    }
}
echo $failed === 0 ? "  PASS {$checked} private paths are excluded from the Docker context\n" : '';
exit($failed > 0 ? 1 : 0);
