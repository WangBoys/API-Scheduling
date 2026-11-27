<?php

declare(strict_types=1);

namespace DG\ApiScheduling\Client;

use DG\ApiScheduling\Common\Result;

/**
 * SDK entry point injected into host services via the Hyperf container:
 *
 *   $this->apiClient->invoke('providerX/endpointY', $params);
 *   $this->apiClient->enqueue('providerX/endpointY', $params, ['idempotency_key' => ...]);
 *
 * Both paths share the SAME outbound pipeline (auth/rate limit/concurrency/
 * circuit/retry/call log). invoke() is synchronous (page click, highest
 * priority); enqueue() writes a DB task and publishes a RabbitMQ message.
 */
interface ApiClientInterface
{
    /**
     * Execute immediately, bypassing the task queue. Blocking, highest priority.
     *
     * @param array $envelope unified envelope: path/query/body/header
     * @param array $options  interactive(bool), trace_id, timeout_sec, ...
     */
    public function invoke(string $name, array $envelope, array $options = []): Result;

    /**
     * Submit an async task (DB task table is the source of truth).
     * Returns the task id. Duplicate idempotency keys return the existing task.
     *
     * @param array $envelope unified envelope: path/query/body/header
     * @param array $options  idempotency_key, priority, max_retry, trace_id, ...
     */
    public function enqueue(string $name, array $envelope, array $options = []): string;
}
