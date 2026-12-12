<?php

declare(strict_types=1);

namespace FluxFiles\Files;

/**
 * What a write is about to do, as WriteGuard::check() needs to know it.
 *
 * @internal Not part of the public API.
 */
final class WriteIntent
{
    /** A new file, or an overwrite of one (a module write: bytes in, bytes at $key). */
    public const CREATE = 'create';

    /**
     * @param string   $disk  Disk name.
     * @param string   $key   Scoped storage key to write (check() returns it normalised).
     * @param string   $op    Operation label for diagnostics (e.g. 'module_write').
     * @param string   $kind  One of the kind constants.
     * @param int|null $bytes Size of the new content when already known; null = the
     *                        caller checks the quota itself once the bytes are staged.
     */
    public function __construct(
        public string $disk,
        public string $key,
        public string $op = 'write',
        public string $kind = self::CREATE,
        public ?int $bytes = null,
    ) {
    }
}
