<?php

declare(strict_types=1);

namespace FluxFiles\Metadata;

/**
 * A cheap bulk owner read from a search index that may disagree with the
 * authoritative per-key metadata. Callers may use it only to DENY early, and must
 * confirm the rest with get(). See docs/design/METADATA-CAPABILITIES-DESIGN.md.
 */
interface IndexOwnerLookup
{
    /**
     * @param string[] $keys
     * @return array<string,?string> key => owner recorded in the index (null: none)
     */
    public function indexOwners(string $disk, array $keys): array;
}
