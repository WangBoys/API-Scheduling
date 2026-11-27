<?php

declare(strict_types=1);

namespace DG\ApiScheduling\Client;

/**
 * A concurrency slot that must be released after the call finishes.
 */
final class Lease
{
    /** @var callable|null */
    private $releaser;

    /** @var bool */
    private $shared;

    public function __construct(callable $releaser, bool $shared)
    {
        $this->releaser = $releaser;
        $this->shared = $shared;
    }

    public function isShared(): bool
    {
        return $this->shared;
    }

    public function release(): void
    {
        if ($this->releaser !== null) {
            $releaser = $this->releaser;
            $this->releaser = null;
            $releaser();
        }
    }

    public function __destruct()
    {
        $this->release();
    }
}
