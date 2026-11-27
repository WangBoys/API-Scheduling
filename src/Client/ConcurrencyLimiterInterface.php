<?php

declare(strict_types=1);

namespace AX\ApiScheduling\Client;

use AX\ApiScheduling\Registry\Model\RegistrationSnapshot;

/**
 * Concurrency slot store boundary. The default implementation is process-local;
 * hosts that run multiple instances can bind a Redis-backed implementation here
 * without changing the pipeline.
 */
interface ConcurrencyLimiterInterface
{
    /**
     * Acquire a slot; throws ApiException(CONCURRENCY_LIMITED) on timeout.
     * Interactive calls (page clicks) may use the reserved pool and softly
     * preempt the shared pool by jumping to its head.
     */
    public function acquire(RegistrationSnapshot $snapshot, bool $interactive, float $timeoutSec): Lease;
}
