<?php

declare(strict_types=1);

namespace AX\ApiScheduling\Task;

use AX\ApiScheduling\Constants;

/**
 * Fixed TTL delay levels for the DLX-based retry wake-up.
 *
 * Backoff seconds are rounded UP to the nearest configured level so that a
 * delayed message is routed to a queue whose x-message-ttl exactly matches the
 * intended wait. Messages in the same level share one queue, so there is no
 * per-message TTL head-of-line blocking.
 */
final class DelayLevel
{
    /**
     * Round up to the nearest delay level (seconds).
     */
    public static function pick(int $seconds): int
    {
        $seconds = max(1, $seconds);
        foreach (Constants::DELAY_LEVELS as $level) {
            if ($seconds <= $level) {
                return (int) $level;
            }
        }
        return (int) max(Constants::DELAY_LEVELS);
    }

    /**
     * Routing key used to publish to a delay queue.
     */
    public static function routingKey(int $level): string
    {
        return Constants::DELAY_ROUTING_PREFIX . $level;
    }

    /**
     * Delay queue name.
     */
    public static function queueName(int $level): string
    {
        return Constants::DELAY_QUEUE_PREFIX . $level;
    }
}
