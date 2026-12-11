<?php

declare(strict_types=1);

namespace FluxFiles\Metadata;

/**
 * The backend can hold its disk-wide index files (index, dirs, trash manifest) in
 * memory under the index lock and write them once, instead of once per entry.
 * FileManager wraps bulk loops (extract, folder restore, empty trash, retention) in
 * a batch when the backend has this ability. See
 * docs/design/METADATA-CAPABILITIES-DESIGN.md.
 */
interface IndexBatching
{
    /** Start (or nest into) a batch for $disk; takes the index lock. */
    public function beginIndexBatch(string $disk): void;

    /** End one level of the batch; the outermost end writes the held copies and releases the lock. */
    public function endIndexBatch(string $disk): void;

    /**
     * Write the held copies to storage now, keeping the lock, so a crash loses at
     * most one window. No-op outside a batch.
     */
    public function checkpointIndexBatch(string $disk): void;
}
