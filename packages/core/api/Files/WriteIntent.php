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
     * @param bool     $strictName Apply the name character/length rules (V). Off only for
     *                         copies of objects that already exist elsewhere (writeScopedStream:
     *                         Backup), whose legacy names must keep working.
     * @param int|null $bytes Size of the new content when already known; null = the
     *                        caller checks the quota itself once the bytes are staged.
     */
    /** Size of the file check() found at $key (null = none, or not looked up). Set by check() when $bytes is known. */
    public ?int $existingBytes = null;

    public function __construct(
        public string $disk,
        public string $key,
        public string $op = 'write',
        public string $kind = self::CREATE,
        public ?int $bytes = null,
        public bool $strictName = true,
    ) {
    }
}
