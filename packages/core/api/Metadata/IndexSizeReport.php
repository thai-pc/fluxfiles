<?php

declare(strict_types=1);

namespace FluxFiles\Metadata;

/**
 * The backend keeps a disk-wide index file whose size the usage dashboard reports
 * to operators. See docs/design/METADATA-CAPABILITIES-DESIGN.md.
 */
interface IndexSizeReport
{
    /** Size of the disk-wide index in bytes, or null when there is none. */
    public function indexBytes(string $disk): ?int;
}
