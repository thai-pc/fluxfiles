<?php

defined('ABSPATH') || exit;

/**
 * MySQL as WordPress runs it: the site's tables are created with a binary collation only
 * when the site has a charset (FluxFilesDbSchema), so path prefixes are compared as bytes
 * explicitly. A collation would otherwise make `docs/` match `DOCS/`.
 */
final class FluxFilesWpdbDialect extends \FluxFiles\Db\MysqlDialect implements \FluxFiles\Db\BinaryCompareDialect
{
    public function binaryCompare(string $expr): string
    {
        return "CAST({$expr} AS BINARY)";
    }
}
