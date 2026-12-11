<?php

declare(strict_types=1);

namespace FluxFiles\Metadata;

/**
 * Marker: on S3 the owner (`uploaded_by`) lives in the object's own headers, not
 * in a database row. A multipart upload must then carry the owner header at
 * initiate, because the completion cannot self-copy a >5 GiB object to add it.
 * See docs/design/METADATA-CAPABILITIES-DESIGN.md.
 */
interface OwnerInObjectHeaders
{
}
