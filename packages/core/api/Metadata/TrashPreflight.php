<?php

declare(strict_types=1);

namespace FluxFiles\Metadata;

/**
 * The trash manifest can be unwritable (corrupt) in a way that must refuse a trash
 * BEFORE anything is moved. See docs/design/METADATA-CAPABILITIES-DESIGN.md.
 */
interface TrashPreflight
{
    /** Throws ApiException when the trash manifest of $disk cannot take a new entry. */
    public function assertTrashWritable(string $disk): void;
}
