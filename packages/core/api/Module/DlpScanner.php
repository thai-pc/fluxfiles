<?php

declare(strict_types=1);

namespace FluxFiles\Module;

/**
 * The paid `dlp` module's scan, called by FileManagerFactory's fail-closed scanner callback
 * on every write the token's `allow_dlp_scan` covers. Needs no host: it scans a local path
 * with the token's entity filter and threshold, so level 1 and level 2 share the signature.
 *
 * Module API level 2 (docs/design/MODULE-CONTRACT-DESIGN.md §3).
 * FROZEN once released: a class implementing an interface that later gains a method
 * is a compile-time fatal, so new methods go in a new small interface, never here.
 */
interface DlpScanner
{
    /**
     * @param array<int,string>|null $entityTypes the token's `dlp_entity_types` (null = every type)
     * @return array<string,mixed> the verdict, as WriteGuard::assertNoPii expects
     */
    public function scanPath(string $path, ?array $entityTypes, float $minScore): array;
}
