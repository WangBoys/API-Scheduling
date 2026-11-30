<?php

declare(strict_types=1);

namespace AX\ApiScheduling\Task;

use AX\ApiScheduling\Constants;
use Hyperf\Amqp\Message\ProducerMessage;

/**
 * Lightweight wake-up message: DB is the source of truth, only the task id is
 * carried.
 *
 * Intentionally NOT annotated with Hyperf's producer annotation:
 * Producer::injectMessageProperty() would overwrite the exchange/routingKey set
 * by the dispatcher, breaking per-delay-level routing. Keeping this class
 * annotation-free preserves the dispatcher's explicit routing choices.
 *
 * NOTE: never write annotation names prefixed with "@" inside free-form
 * comments. The Doctrine annotation reader parses docblocks, and an unimported
 * annotation name would abort the scan with
 * "The annotation ... was never imported".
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
