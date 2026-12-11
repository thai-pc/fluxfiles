<?php

/**
 * Db\PrefixMatch: the SQL fragment for "path is $prefix or lies under it", and the
 * BinaryCompareDialect hook WordPress uses (docs/design/ONE-SQL-HANDLER-DESIGN.md).
 */

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use FluxFiles\Db\BinaryCompareDialect;
use FluxFiles\Db\MysqlDialect;
use FluxFiles\Db\PrefixMatch;
use FluxFiles\Db\SqliteDialect;

$passed = 0;
$failed = 0;
function test(string $name, callable $fn): void
{
    global $passed, $failed;
    try {
        $fn();
        echo "  PASS {$name}\n";
        $passed++;
    } catch (\Throwable $e) {
        echo "  FAIL {$name}: {$e->getMessage()}\n";
        $failed++;
    }
}
function eq($expected, $actual, string $msg): void
{
    if ($expected !== $actual) {
        throw new \RuntimeException($msg . ': expected ' . json_encode($expected) . ' got ' . json_encode($actual));
    }
}

test('core dialects: plain comparisons (the column collation makes them exact)', function () {
    [$sql, $params] = PrefixMatch::sql(new MysqlDialect(), 'path', 'a_b%');
    eq("(path = ? OR (path LIKE ? ESCAPE '\\\\' AND SUBSTR(path, 1, 5) = ?))", $sql, 'mysql');
    eq(['a_b%', 'a\\_b\\%/%', 'a_b%/'], $params, 'params: LIKE metacharacters escaped in the bound value only');
    [$sql] = PrefixMatch::sql(new SqliteDialect(), 'path', 'docs');
    eq("(path = ? OR (path LIKE ? ESCAPE '\\' AND SUBSTR(path, 1, 5) = ?))", $sql, 'sqlite');
});

test('a BinaryCompareDialect wraps both sides of both equalities, never the LIKE', function () {
    $d = new class extends MysqlDialect implements BinaryCompareDialect {
        public function binaryCompare(string $expr): string
        {
            return "CAST({$expr} AS BINARY)";
        }
    };
    [$sql, $params] = PrefixMatch::sql($d, 'path', 'docs');
    eq("(CAST(path AS BINARY) = CAST(? AS BINARY) OR (path LIKE ? ESCAPE '\\\\' AND CAST(SUBSTR(path, 1, 5) AS BINARY) = CAST(? AS BINARY)))", $sql, 'sql');
    eq(['docs', 'docs/%', 'docs/'], $params, 'same params, same order');
});

test('the SUBSTR length counts characters, not bytes', function () {
    [$sql] = PrefixMatch::sql(new MysqlDialect(), 'path', 'ü');
    eq(true, str_contains($sql, 'SUBSTR(path, 1, 2)'), 'ü + / is 2 characters');
});

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed > 0 ? 1 : 0);
