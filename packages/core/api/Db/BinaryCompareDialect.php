<?php

declare(strict_types=1);

namespace FluxFiles\Db;

/**
 * A dialect whose path columns may not carry a binary collation, so a byte-exact
 * comparison has to be written into the SQL. PrefixMatch wraps both sides of its
 * comparisons with binaryCompare() when the dialect implements this. WordPress uses it,
 * because its schema adds the binary collation only when the site has a charset.
 * Core's own dialects rely on the column collation instead.
 */
interface BinaryCompareDialect
{
    /** $expr compared as bytes, e.g. "CAST({$expr} AS BINARY)". */
    public function binaryCompare(string $expr): string;
}
