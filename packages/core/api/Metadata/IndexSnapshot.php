<?php

declare(strict_types=1);

namespace FluxFiles\Metadata;

/**
 * For a caller that reads the metadata of many keys one by one and writes none:
 * whatever a read needs from the disk-wide index is fetched once.
 */
interface IndexSnapshot
{
    /**
     * @template T
     * @param callable():T $reads
     * @return T
     */
    public function withIndexSnapshot(string $disk, callable $reads);
}
