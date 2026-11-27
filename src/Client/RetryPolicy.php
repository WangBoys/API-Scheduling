<?php

declare(strict_types=1);

namespace DG\ApiScheduling\Client;

use DG\ApiScheduling\Common\ErrorCode;

final class RetryPolicy
{
    /**
     * Decide whether a failed attempt is retryable.
     * Network errors / timeouts / 5xx: retry. 4xx: never retry (Q9).
     */
    public static function shouldRetry(int $code, array $policies): bool
    {
        if ((int) ($policies['retry_enabled'] ?? 1) !== 1) {
            return false;
        }
        return in_array($code, [
            ErrorCode::NETWORK_ERROR,
            ErrorCode::TIMEOUT,
            ErrorCode::UPSTREAM_5XX,
            ErrorCode::UPSTREAM_BAD_RESPONSE,
        ], true);
    }

    public static function maxAttempts(array $policies): int
    {
        return max(1, min(10, (int) ($policies['retry_max_attempts'] ?? 3)));
    }

    /**
     * Exponential backoff with jitter, in milliseconds.
     */
    public static function backoffMs(int $attempt, array $policies): int
    {
        $base = max(1, (int) ($policies['retry_base_ms'] ?? 200));
        $cap = max($base, (int) ($policies['retry_max_ms'] ?? 5000));
        $ms = min($cap, $base * (2 ** max(0, $attempt - 1)));
        $jitter = random_int(0, (int) ($ms * 0.2));
        return (int) ($ms + $jitter);
    }
}
