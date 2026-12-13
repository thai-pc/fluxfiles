<?php

declare(strict_types=1);

namespace FluxFiles\Metadata;

/**
 * Who owns a key, for owner_only checks that need nothing else: cheaper than
 * StrictRead::getStrict() where completing the text fields costs extra reads.
 */
interface StrictOwner
{
    /** The owner, null when none is recorded. A failed read throws. */
    public function getOwnerStrict(string $disk, string $key): ?string;
}
