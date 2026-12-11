<?php

declare(strict_types=1);

namespace FluxFiles;

/** Page sizes read from a query string, clamped the same way in core and the adapters. */
final class QueryLimit
{
    /**
     * $raw (e.g. `$_GET['limit']`) as an int in 1..$max; $default when missing or not
     * a scalar. A search page is capped at 200 (the UI asks for 200): unclamped, a
     * `?limit=` set the SQL row cap (limit × 20) to anything.
     */
    public static function clamp(mixed $raw, int $default = 50, int $max = 200): int
    {
        if ($raw === null || $raw === '' || !is_scalar($raw)) {
            return $default;
        }
        return max(1, min($max, (int) $raw));
    }
}
