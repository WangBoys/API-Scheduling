<?php

declare(strict_types=1);

namespace AX\ApiScheduling\Task;

use AX\ApiScheduling\Constants;
use Hyperf\Amqp\ConnectionFactory;

/**
 * Declares the DLX-based delay queues and their bindings.
 *
 * Queue arguments (x-message-ttl / x-dead-letter-exchange /
 * x-dead-letter-routing-key) cannot be expressed through Hyperf's consumer
 * annotation: ConsumerMessage::getQueueBuilder() only sets the queue name, and
 * Hyperf\Amqp\Builder\QueueBuilder injects its own default arguments
 * (x-ha-policy) that would clash with ours. So the delay topology is declared
 * through php-amqplib directly. MainWorkerStartListener only declares the
 * exchange, never the queues or bindings, so this class fills that gap.
 *
 * NOTE: never write annotation names prefixed with "@" inside a docblock
 * unless the class is imported - Doctrine parses them and throws
 * "was never imported" at scan time (see pitfalls P-003).
 */
class DelayQueueSetup
{
    /** @var ConnectionFactory */
    private $factory;

    /** @var bool process-local guard: declare once */
    private $declared = false;

    public function __construct(ConnectionFactory $factory)
    {
        $this->factory = $factory;
    }

    public function ensureDeclared(): void
    {
        if ($this->declared) {
            return;
        }
        $connection = $this->factory->getConnection('default');
        $channel = $connection->getChannel();
        try {
            // Idempotent: declaring an already-existing exchange/queue with the
            // same arguments is a no-op, so repeated calls are safe.
            $channel->exchange_declare(Constants::EXCHANGE, 'topic', false, true, false);

            foreach (Constants::DELAY_LEVELS as $level) {
                $level = (int) $level;
                $queue = DelayLevel::queueName($level);
                $arguments = [
                    'x-message-ttl' => ['I', $level * 1000],
                    'x-dead-letter-exchange' => ['S', Constants::EXCHANGE],
                    'x-dead-letter-routing-key' => ['S', Constants::DLX_ROUTING_KEY],
                ];
                $channel->queue_declare($queue, false, true, false, false, false, $arguments);
                $channel->queue_bind($queue, Constants::EXCHANGE, DelayLevel::routingKey($level));
            }

            // Dead-letter queue for exhausted tasks; no consumer, only manual drain.
            $channel->queue_declare(Constants::DLQ_QUEUE, false, true, false, false, false);
            $channel->queue_bind(Constants::DLQ_QUEUE, Constants::EXCHANGE, Constants::DLQ_ROUTING_KEY);

            $this->declared = true;
        } finally {
            $connection->releaseChannel($channel);
        }
    }
}
