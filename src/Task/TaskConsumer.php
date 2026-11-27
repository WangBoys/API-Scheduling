<?php

declare(strict_types=1);

namespace DG\ApiScheduling\Task;

use DG\ApiScheduling\Common\Log;
use Hyperf\Amqp\Annotation\Consumer;
use Hyperf\Amqp\Message\ConsumerMessage;
use Hyperf\Amqp\Message\ConsumerMessageInterface;
use Hyperf\Amqp\Result;
use PhpAmqpLib\Message\AMQPMessage;

/**
 * AMQP consumer. Receives only a task id; the worker re-reads the row from the
 * DB source of truth. Consumer count == configured concurrency (Q37): queues
 * are named per concurrency scope, so the same consumer class handles both.
 *
 * @Consumer(exchange="third-api-scheduling.exchange", routingKey="task", queue="third-api-scheduling.queue.task", name="ApiSchedulingTaskConsumer", nums=1)
 */
class TaskConsumer extends ConsumerMessage implements ConsumerMessageInterface
{
    /** @var TaskWorker */
    private $worker;

    public function __construct(TaskWorker $worker)
    {
        $this->worker = $worker;
    }

    public function consumeMessage($data, AMQPMessage $message): string
    {
        $taskId = '';
        if (is_array($data)) {
            $taskId = (string) ($data['task_id'] ?? '');
        } elseif (is_string($data)) {
            $decoded = json_decode($data, true);
            $taskId = (string) ($decoded['task_id'] ?? '');
        }

        if ($taskId === '') {
            // Malformed message: acknowledge so it is not redelivered forever.
            Log::warning('AMQP message missing task_id, dropping');
            return Result::ACK;
        }

        try {
            $this->worker->handle($taskId);
            // Task state (success/failed/retry) is persisted in DB by the worker,
            // regardless of whether the outbound call itself succeeded.
            return Result::ACK;
        } catch (\Throwable $e) {
            Log::error('task consumer failed', ['task_id' => $taskId, 'error' => $e->getMessage()]);
            return Result::REQUEUE;
        }
    }
}
