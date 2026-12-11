<?php

declare(strict_types=1);

namespace FluxFiles\Laravel;

use FluxFiles\Db\DbMetadataHandler;
use FluxFiles\DiskManager;

/**
 * The DB storage backend (FLUXFILES_STORAGE_BACKEND=db) on a Laravel connection: core's
 * own handler, run through LaravelSqlExecutor on this package's `fluxfiles_*` tables
 * (docs/design/ONE-SQL-HANDLER-DESIGN.md). Kept as a class for its constructor, which the
 * controller and the console commands use.
 *
 * No S3 breadcrumb: core's S3 repair tool does not run on Laravel, so stamping objects
 * would cost a HEAD + CopyObject per new file for nothing.
 */
class LaravelDbMetadataHandler extends DbMetadataHandler
{
    public function __construct(DiskManager $diskManager, ?string $connection = null)
    {
        parent::__construct(new LaravelSqlExecutor($connection), $diskManager, false);
    }
}
