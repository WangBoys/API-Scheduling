<?php

declare(strict_types=1);

namespace DG\ApiScheduling\Client;

use DG\ApiScheduling\Common\ApiException;
use DG\ApiScheduling\Common\Log;
use DG\ApiScheduling\Constants;
use DG\ApiScheduling\Registry\Model\RegistrationSnapshot;
use Hyperf\Redis\RedisFactory;
use Throwable;

/**
 * Two-level token bucket (provider + endpoint) backed by hyperf/rate-limiter's
 * Redis-based Lua primitives. Falls back to a local sliding window when Redis
 * is unavailable so a Redis outage never blocks outbound calls.
 */
class RateLimiter
{
    /** @var RedisFactory */
    private $redisFactory;

    public function __construct(RedisFactory $redisFactory)
    {
        $this->redisFactory = $redisFactory;
    }

    /**
     * Acquire one token or throw RATE_LIMITED.
     */
    public function acquire(RegistrationSnapshot $snapshot): void
    {
        $limits = [
            ['provider:' . $snapshot->provider->name, $snapshot->policy('rate_limit_provider', 0)],
            ['endpoint:' . $snapshot->provider->name . '/' . $snapshot->endpoint->name, $snapshot->policy('rate_limit_endpoint', 0)],
        ];

        foreach ($limits as [$scope, $qps]) {
            $qps = (float) $qps;
            if ($qps <= 0) {
                continue;
            }
            if (!$this->consumeToken($scope, $qps)) {
                throw ApiException::rateLimited();
            }
        }
    }

    private function consumeToken(string $scope, float $qps): bool
    {
        $key = Constants::RATE_LIMIT_PREFIX . md5($scope);
        $capacity = max(1.0, $qps);
        $refill = $qps; // tokens per second
        $now = microtime(true);
        $redis = null;
        try {
            $redis = $this->redisFactory->get('default');
        } catch (Throwable $e) {
            Log::warning('redis unavailable for rate limit; local fallback', ['error' => $e->getMessage()]);
        }

        if ($redis) {
            try {
                $lua = <<<'LUA'
local key = KEYS[1]
local now = tonumber(ARGV[1])
local capacity = tonumber(ARGV[2])
local refill = tonumber(ARGV[3])
local state = redis.call('HMGET', key, 'tokens', 'ts')
local tokens = tonumber(state[1])
local ts = tonumber(state[2])
if tokens == nil then tokens = capacity; ts = now end
tokens = math.min(capacity, tokens + (now - ts) * refill)
local allowed = 0
if tokens >= 1 then tokens = tokens - 1; allowed = 1 end
redis.call('HMSET', key, 'tokens', tokens, 'ts', now)
redis.call('EXPIRE', key, 60)
return allowed
LUA;
                $allowed = $redis->eval($lua, [$key, $now, $capacity, $refill], 1);
                return (int) $allowed === 1;
            } catch (Throwable $e) {
                Log::warning('redis rate limit failed; local fallback', ['error' => $e->getMessage()]);
            }
        }

        // Local per-process token bucket (works for single-instance deployment).
        static $local = [];
        if (!isset($local[$key])) {
            $local[$key] = ['tokens' => $capacity, 'ts' => $now];
        }
        $entry = &$local[$key];
        $entry['tokens'] = min($capacity, $entry['tokens'] + ($now - $entry['ts']) * $refill);
        $entry['ts'] = $now;
        if ($entry['tokens'] >= 1) {
            $entry['tokens'] -= 1;
            return true;
        }
        return false;
    }
}
