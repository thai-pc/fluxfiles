<?php

/**
 * The Laravel and WordPress smokes drive the same recording modules from
 * `tests/module-dual-path-fixtures.php`. Each package is split to its own repo, so each carries
 * its own copy and neither can check the other: this monorepo-level guard makes sure the two
 * copies stay byte-identical. A package checked out alone (no sibling) has nothing to compare,
 * and this test is not part of its own CI.
 *
 * Usage: php packages/core/tests/unit/test-adapter-dual-path-fixtures.php
 */

declare(strict_types=1);

$laravel = __DIR__ . '/../../../laravel/tests/module-dual-path-fixtures.php';
$wp = __DIR__ . '/../../../wordpress/tests/module-dual-path-fixtures.php';

if (!is_file($laravel) || !is_file($wp)) {
    echo "  SKIP both adapter packages are not in this checkout\n";
    exit(0);
}
if (hash_file('sha256', $laravel) !== hash_file('sha256', $wp)) {
    echo "  FAIL module-dual-path-fixtures.php differs between packages/laravel/tests and packages/wordpress/tests (keep them identical: cp one over the other)\n";
    exit(1);
}
echo "  PASS the adapters' module fixtures are identical\n";
