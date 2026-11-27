<?php

declare(strict_types=1);

namespace DG\ApiScheduling\Task;

use DG\ApiScheduling\Constants;
use Hyperf\Amqp\Producer;

/**
 * RabbitMQ publisher. Reuses the host's amqp connection configuration and
 * uses the dedicated third-api-scheduling.* exchange/queues.
 */
class RabbitTaskDispatcher implements TaskDispatcherInterface
{
    /** @var Producer */
    private $producer;

    /** @var DelayQueueSetup */
    private $setup;

    public function __construct(Producer $producer, DelayQueueSetup $setup)
    {
        $this->producer = $producer;
        $this->setup = $setup;
    }

    public function publish(string $taskId, array $options = []): void
    {
        $message = new TaskMessage($taskId, Constants::DLX_ROUTING_KEY);
        $this->producer->produce($message);
    }

    public function publishDelayed(string $taskId, int $delaySec): void
    {
        $level = DelayLevel::pick($delaySec);
        $this->setup->ensureDeclared();
        $message = new TaskMessage($taskId, DelayLevel::routingKey($level));
        $this->producer->produce($message);
    }

    public function publishDeadLetter(string $taskId, array $context = []): void
    {
        $this->setup->ensureDeclared();
        $message = new TaskMessage($taskId, Constants::DLQ_ROUTING_KEY, $context);
        $this->producer->produce($message);
    }
}
