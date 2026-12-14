<?php

declare(strict_types=1);

namespace FluxFiles;

/**
 * A metadata backend that can serve one legal-hold check from a single read of
 * the holds. Without it every lookup inside the check reads them again.
 *
 * @internal
 */
interface PinnedHolds
{
    /**
     * Run $check with allHolds() answering from its first read of each disk.
     * Nothing is kept once $check returns or throws. $check must only read.
     *
     * @return mixed what $check returns
     */
    public function withPinnedHolds(callable $check);
}
