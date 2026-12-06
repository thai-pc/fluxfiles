<?php

declare(strict_types=1);

namespace FluxFiles;

/**
 * "Has this warning been logged in the last N seconds?" for warnings that would
 * otherwise repeat on every request (the large-index notice). Standalone, the state
 * is an empty marker file in TempDir whose mtime is the last time the warning went
 * out; losing it only means one extra log line. The WordPress build replaces this
 * class with a transient-backed one (packages/wordpress/core-overrides/WarnThrottle.php).
 */
final class WarnThrottle
{
    /**
     * True (and the window restarts) when $key has not fired within $seconds;
     * false while it is still inside its window.
     */
    public static function due(string $key, int $seconds): bool
    {
        $marker = TempDir::path() . DIRECTORY_SEPARATOR . 'fluxfiles-warn-' . substr(hash('sha256', $key), 0, 16);
        $last = @filemtime($marker);
        if ($last !== false && time() - $last < $seconds) {
            return false;
        }
        @touch($marker);
        return true;
    }
}
