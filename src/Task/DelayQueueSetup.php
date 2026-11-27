<?php

declare(strict_types=1);

namespace AX\ApiScheduling\Task;

use AX\ApiScheduling\Constants;
use Hyperf\Amqp\ConnectionFactory;

/**
 * Declares the DLX-based delay queues and their bindings.
 *
 * Hyperf 2.2's QueueBuilder has no setArguments() entry point, so queue
 * arguments (x-message-ttl / x-dead-letter-exchange / x-dead-letter-routing-key)
 * must be declared through php-amqplib directly. MainWorkerStartListener only
 * declares the exchange, never the queues or bindings, so this class fills that
 * gap for the delay topology.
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
            // Idempotent: same parameters as the @Producer annotation declares.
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
