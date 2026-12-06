<?php

declare(strict_types=1);

namespace FluxFiles;

/**
 * The WordPress build's replacement for core's WarnThrottle (scripts/build-wordpress.sh
 * copies it over api/WarnThrottle.php): the "logged recently" state is a transient,
 * not a file. Same public API as core's class.
 */
final class WarnThrottle
{
    public static function due(string $key, int $seconds): bool
    {
        $name = 'fluxfiles_warn_' . substr(hash('sha256', $key), 0, 32);
        if (get_transient($name) !== false) {
            return false;
        }
        set_transient($name, 1, max(1, $seconds));
        return true;
    }
}
