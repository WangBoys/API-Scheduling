<?php

declare(strict_types=1);

namespace AX\ApiScheduling\Client;

use AX\ApiScheduling\Common\ApiException;
use AX\ApiScheduling\Common\Log;
use AX\ApiScheduling\Constants;
use Hyperf\Redis\RedisFactory;
use Throwable;

/**
 * Redis-counted circuit breaker at provider granularity.
 * 5 consecutive failures -> open; 30s cooldown -> half-open allowing one probe;
 * success -> closed, failure -> open again. Redis failure fails open (does not
 * block calls).
 */
class CircuitBreaker
{
    /** @var RedisFactory */
    private $redisFactory;

    public function __construct(RedisFactory $redisFactory)
    {
        $this->redisFactory = $redisFactory;
    }

    public function beforeCall(string $providerName, array $policies): void
    {
        $failThreshold = (int) ($policies['circuit_fail_threshold'] ?? 5);
        $cooldown = (int) ($policies['circuit_cooldown_sec'] ?? 30);
        $enabled = (int) ($policies['circuit_enabled'] ?? 1);
        if (!$enabled) {
            return;
        }

        $key = Constants::CIRCUIT_PREFIX . md5($providerName);
        $redis = $this->redis();
        if (!$redis) {
            return;
        }
        try {
            $state = $redis->hmGet($key, ['state', 'fails', 'opened_at']);
            $stateName = (string) ($state[0] ?? 'closed');
            if ($stateName === 'open') {
                $openedAt = (float) ($state[2] ?? 0);
                if (microtime(true) - $openedAt < $cooldown) {
                    throw ApiException::circuitOpen();
                }
                // half-open: allow exactly one probe
                $probe = (int) $redis->hIncrBy($key, 'probe', 1);
                if ($probe > 1) {
                    throw ApiException::circuitOpen();
                }
                $redis->hSet($key, 'state', 'half_open');
            }
        } catch (ApiException $e) {
            throw $e;
        } catch (Throwable $e) {
            Log::warning('circuit breaker read failed; failing open', ['error' => $e->getMessage()]);
        }
    }

    public function onSuccess(string $providerName): void
    {
        $this->clear($providerName);
    }

    public function onFailure(string $providerName, array $policies): void
    {
        $threshold = (int) ($policies['circuit_fail_threshold'] ?? 5);
        $key = Constants::CIRCUIT_PREFIX . md5($providerName);
        $redis = $this->redis();
        if (!$redis) {
            return;
        }
        try {
            $state = (string) $redis->hGet($key, 'state');
            if ($state === 'half_open') {
                $redis->hMSet($key, ['state' => 'open', 'fails' => $threshold, 'opened_at' => microtime(true), 'probe' => 0]);
                $redis->expire($key, 86400);
                return;
            }
            $fails = (int) $redis->hIncrBy($key, 'fails', 1);
            if ($fails >= $threshold) {
                $redis->hMSet($key, ['state' => 'open', 'opened_at' => microtime(true), 'probe' => 0]);
            }
            $redis->expire($key, 86400);
        } catch (Throwable $e) {
            Log::warning('circuit breaker write failed', ['error' => $e->getMessage()]);
        }
    }

    private function clear(string $providerName): void
    {
        $redis = $this->redis();
        if (!$redis) {
            return;
        }
        try {
            $redis->del(Constants::CIRCUIT_PREFIX . md5($providerName));
        } catch (Throwable $e) {
            Log::warning('circuit breaker reset failed', ['error' => $e->getMessage()]);
        }
    }

    private function redis()
    {
        try {
            return $this->redisFactory->get('default');
        } catch (Throwable $e) {
            Log::warning('redis unavailable for circuit breaker', ['error' => $e->getMessage()]);
            return null;
        }
    }
}
