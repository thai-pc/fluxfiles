<?php

declare(strict_types=1);

namespace FluxFiles\Metadata;

/**
 * get() answers null both for "no metadata" and for a storage failure. A caller
 * that would then allow an owner_only action, or rewrite an object's headers
 * with nothing, has to tell them apart.
 */
interface StrictRead
{
    /** get(), except that a failed read throws. Null only when there is nothing stored. */
    public function getStrict(string $disk, string $key): ?array;
}
