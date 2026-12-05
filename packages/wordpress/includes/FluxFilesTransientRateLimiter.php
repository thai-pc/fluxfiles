<?php

defined('ABSPATH') || exit;

use FluxFiles\ApiException;
use FluxFiles\RateLimiterStorageInterface;

/**
 * Fixed-window counter in transients (the options table, or the object cache when
 * one is installed): the degraded fallback of FluxFilesRateLimiterStorage when its
 * table cannot be used. Coarser than the sliding window and not atomic under
 * concurrency, but it keeps a limit in force without writing to the filesystem.
 */
class FluxFilesTransientRateLimiter implements RateLimiterStorageInterface
{
    private int $readLimit;
    private int $writeLimit;
    private int $windowSeconds;

    public function __construct(int $readLimit, int $writeLimit, int $windowSeconds = 60)
    {
        $this->readLimit = $readLimit;
        $this->writeLimit = $writeLimit;
        $this->windowSeconds = max(1, $windowSeconds);
    }

    public function check(string $identifier, string $actionType): void
    {
        $limit = $actionType === 'read' ? $this->readLimit : $this->writeLimit;
        $slot = intdiv(time(), $this->windowSeconds);
        $key = 'fluxfiles_rl_' . md5($identifier . '|' . $actionType . '|' . $this->windowSeconds . '|' . $slot);
        $count = (int) get_transient($key);
        if ($count >= $limit) {
            if (!headers_sent()) {
                header('Retry-After: ' . $this->windowSeconds);
            }
            throw new ApiException('Too many requests. Please try again later.', 429, 'rate_limited');
        }
        set_transient($key, $count + 1, $this->windowSeconds);
    }
}
