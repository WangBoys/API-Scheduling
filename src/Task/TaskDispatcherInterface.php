<?php

declare(strict_types=1);

namespace AX\ApiScheduling\Task;

interface TaskDispatcherInterface
{
    /**
     * Publish a lightweight wake-up message carrying only the task id.
     * DB is the source of truth; consumers re-read the row before executing.
     */
    public function publish(string $taskId, array $options = []): void;

    /**
     * Publish a delayed wake-up via the DLX + fixed-TTL delay queues.
     * The delay is rounded up to the nearest configured level.
     */
    public function publishDelayed(string $taskId, int $delaySec): void;

    /** Route failed tasks to the dead-letter queue for manual intervention. */
    public function publishDeadLetter(string $taskId, array $context = []): void;
}
