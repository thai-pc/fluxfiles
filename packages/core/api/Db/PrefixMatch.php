<?php

declare(strict_types=1);

namespace FluxFiles\Db;

/**
 * "path is $prefix or lies under $prefix/", byte-exact on every dialect.
 *
 * `path LIKE 'p/%'` alone is not enough: SQLite's LIKE ignores ASCII case, so a
 * folder `DOCS` matched every `docs/...` row (deleting another user's owner rows
 * and bypassing owner_only; a tenant `acme` searched `ACME`'s rows). The LIKE
 * stays for index use; the SUBSTR equality is the exact test (path columns are
 * binary-collated on every dialect).
 */
final class PrefixMatch
{
    /**
     * @return array{0:string,1:list<string>} SQL fragment (in parentheses) and its params, in order
     */
    public static function sql(Dialect $dialect, string $col, string $prefix): array
    {
        $under = $prefix . '/';
        $like = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $prefix) . '/%';
        $len = mb_strlen($under, 'UTF-8');
        $esc = $dialect->likeEscapeClause();
        $b = $dialect instanceof BinaryCompareDialect
            ? static fn (string $e): string => $dialect->binaryCompare($e)
            : static fn (string $e): string => $e;
        return [
            '(' . $b($col) . ' = ' . $b('?') . " OR ({$col} LIKE ? {$esc} AND " . $b("SUBSTR({$col}, 1, {$len})") . ' = ' . $b('?') . '))',
            [$prefix, $like, $under],
        ];
    }
}
