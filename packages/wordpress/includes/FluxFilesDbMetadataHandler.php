<?php

defined('ABSPATH') || exit;

use FluxFiles\Db\DbMetadataHandler;
use FluxFiles\DiskManager;

/**
 * The DB storage backend (the fluxfiles_storage_backend option = 'db') on WordPress:
 * core's own \FluxFiles\Db\DbMetadataHandler, run through FluxFilesWpdbExecutor on the
 * plugin's `{prefix}fluxfiles_*` tables (FluxFilesDbSchema). See
 * docs/design/ONE-SQL-HANDLER-DESIGN.md. Kept as a class for its constructor, which
 * FluxFilesApi and the WP-CLI migration command use.
 *
 * No S3 breadcrumb: core's S3 repair tool does not ship in the plugin, so stamping
 * objects would cost a HEAD + CopyObject per new file for nothing.
 */
class FluxFilesDbMetadataHandler extends DbMetadataHandler
{
    public function __construct(DiskManager $diskManager)
    {
        parent::__construct(new FluxFilesWpdbExecutor(), $diskManager, false);
    }
}
