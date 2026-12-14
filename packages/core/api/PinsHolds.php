<?php

declare(strict_types=1);

namespace FluxFiles;

/**
 * PinnedHolds for a handler that reads its holds in readHolds().
 *
 * @internal
 */
trait PinsHolds
{
    /** @var array<string,array<string,array>>|null disk => holds, only during a pinned check */
    private ?array $pinnedHolds = null;

    public function withPinnedHolds(callable $check)
    {
        if ($this->pinnedHolds !== null) {
            return $check();
        }
        $this->pinnedHolds = [];
        try {
            return $check();
        } finally {
            $this->pinnedHolds = null;
        }
    }

    public function allHolds(string $disk): array
    {
        if ($this->pinnedHolds === null) {
            return $this->readHolds($disk);
        }
        // A failed read throws and is not remembered.
        return $this->pinnedHolds[$disk] ??= $this->readHolds($disk);
    }
}
