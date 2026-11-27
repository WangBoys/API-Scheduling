<?php

declare(strict_types=1);

namespace AX\ApiScheduling\Task;

use AX\ApiScheduling\Client\CallContext;
use AX\ApiScheduling\Client\OutboundPipeline;
use AX\ApiScheduling\Common\Log;
use AX\ApiScheduling\Common\Result;
use AX\ApiScheduling\Constants;
use AX\ApiScheduling\Registry\RegistryInterface;

/**
 * Executes one claimed task through the shared outbound pipeline. The worker
 * never trusts the MQ payload beyond the task id: config, envelope and policies
 * are re-read from the DB snapshot at execution start.
 */
class TaskWorker
{
    /** @var TaskRepository */
    private $tasks;

    /** @var RegistryInterface */
    private $registry;

    /** @var OutboundPipeline */
    private $pipeline;

    /** @var TaskDispatcherInterface */
    private $dispatcher;

    public function __construct(
        TaskRepository $tasks,
        RegistryInterface $registry,
        OutboundPipeline $pipeline,
        TaskDispatcherInterface $dispatcher
    ) {
        $this->tasks = $tasks;
        $this->registry = $registry;
        $this->pipeline = $pipeline;
        $this->dispatcher = $dispatcher;
    }

    /**
     * Called by the AMQP consumer with the task id from the message.
     */
    public function handle(string $taskId): bool
    {
        $task = $this->tasks->claimById($taskId);
        if (!$task) {
            // already claimed/running/success, or unknown: skip duplicate message
            return true;
        }

        $snapshot = $this->registry->resolve((string) $task['registration_name']);
        if (!$snapshot) {
            $this->markFailure($task, 'registration not found or disabled');
            return false;
        }

        $context = new CallContext(
            $snapshot,
            (string) ($task['trace_id'] ?? ''),
            false, // async task: background priority, shared pool only
            (array) $task['payload'],
            $taskId
        );

        $result = $this->pipeline->execute($context);
        if ($result->isSuccess()) {
            $this->tasks->succeed($taskId);
            return true;
        }

        $this->markFailure($task, $result->getMessage() . ' (code ' . $result->getCode() . ')');
        return false;
    }

    private function markFailure(array $task, string $error): void
    {
        $outcome = $this->tasks->fail(
            (string) $task['id'],
            (int) ($task['retry_count'] ?? 0),
            (int) ($task['max_retry'] ?? 3),
            $error
        );
        if ($outcome['status'] === Constants::TASK_FAILED) {
            Log::warning('task exhausted retries, routed to DLQ', [
                'task_id' => $task['id'],
                'error' => $error,
            ]);
            $this->dispatcher->publishDeadLetter((string) $task['id'], ['error' => $error]);
            return;
        }
        // Retry scheduled: wake it via a DLX fixed-TTL delay queue.
        $this->dispatcher->publishDelayed((string) $task['id'], (int) $outcome['delay']);
    }
}
