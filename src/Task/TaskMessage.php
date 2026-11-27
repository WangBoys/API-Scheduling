<?php

declare(strict_types=1);

namespace DG\ApiScheduling\Task;

use DG\ApiScheduling\Constants;
use Hyperf\Amqp\Message\ProducerMessage;

/**
 * Lightweight wake-up message: DB is the source of truth, only the task id is
 * carried. No @Producer annotation on purpose — Producer::injectMessageProperty()
 * overrides manually set exchange/routingKey when an annotation is present;
 * without one, the dispatcher's explicit routing choices are preserved.
 */
class TaskMessage extends ProducerMessage
{
    /** @var string */
    public $taskId;

    /** @var array */
    public $context;

    public function __construct(string $taskId, string $routingKey, array $context = [])
    {
        $this->taskId = $taskId;
        $this->context = $context;
        $this->setExchange(Constants::EXCHANGE);
        $this->setRoutingKey($routingKey);
        $this->payload = [
            'task_id' => $taskId,
            'context' => $context,
        ];
    }
}
