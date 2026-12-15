<?php

declare(strict_types=1);

namespace AX\ApiScheduling\Client;

use AX\ApiScheduling\Common\ApiException;
use AX\ApiScheduling\Common\Log;
use AX\ApiScheduling\Constants;
use AX\ApiScheduling\Registry\Model\RegistrationSnapshot;
use Hyperf\Redis\RedisFactory;
use Hyperf\Utils\Coroutine;
use Throwable;

/**
 * Redis-backed distributed concurrency control (shared across all host
 * services that point at the same Redis `default` pool).
 *
 * Capacity model (global, not per-process):
 *   total T = reserved R (interactive only) + shared (T-R) (everyone)
 *   - interactive (page click) takes reserved first, then shared
 *   - background/MQ calls take shared only
 *   - when reserved is full, an interactive waiter is placed at the HEAD of
 *     the shared queue (soft preemption): the next freed shared slot goes to
 *     it, no running call is interrupted and the hard cap T is never exceeded
 *   - waiting is bounded by the call timeout
 *
 * Redis keys (per scope, scope = provider or provider/endpoint):
 *   api_sched:cc:wait:<md5>  ZSET  waiters, score encodes priority+FIFO
 *   api_sched:cc:state:<md5> HASH  reserved/shared live counters
 *   api_sched:cc:seq:<md5>   INCR  FIFO sequence number
 *
 * Priority encoding: interactive score = seq (small), background score =
 * CUTOFF + seq. Interactive always sorts before background; within a class
 * ordering is FIFO. Lua scripts make grant/release atomic across processes.
 *
 * Redis outage degrades to fail-open (calls are not blocked).
 */
class ConcurrencyLimiter implements ConcurrencyLimiterInterface
{
    /** Score boundary: below = interactive, at/above = background. */
    private const INTERACTIVE_CUTOFF = 1000000000000;

    /** @var RedisFactory */
    private $redisFactory;

    public function __construct(RedisFactory $redisFactory)
    {
        $this->redisFactory = $redisFactory;
    }

    public function acquire(RegistrationSnapshot $snapshot, bool $interactive, float $timeoutSec): Lease
    {
        $scope = self::scopeKey($snapshot);
        $total = max(1, (int) $snapshot->policy('concurrency_total', 1));
        $reserved = max(0, min($total - 1, (int) $snapshot->policy('concurrency_reserved', 0)));
        $shared = $total - $reserved;

        $redis = $this->redis();
        if ($redis === null) {
            return $this->openLease();
        }

        $hash = md5($scope);
        $waitKey = Constants::CONCURRENCY_PREFIX . 'wait:' . $hash;
        $stateKey = Constants::CONCURRENCY_PREFIX . 'state:' . $hash;
        $seqKey = Constants::CONCURRENCY_PREFIX . 'seq:' . $hash;

        $id = uniqid('', true);
        try {
            // Register this waiter once; every loop only tries to claim a slot.
            try {
                $seq = (int) $redis->incr($seqKey);
                $score = $interactive ? $seq : self::INTERACTIVE_CUTOFF + $seq;
                $redis->zAdd($waitKey, $score, $id);
                $redis->expire($waitKey, 3600);
                $redis->expire($stateKey, 3600);
                $redis->expire($seqKey, 3600);
            } catch (Throwable $e) {
                Log::warning('redis concurrency register failed; failing open', ['error' => $e->getMessage()]);
                return $this->openLease();
            }

            $deadline = microtime(true) + max(0.001, $timeoutSec);
            while (true) {
                try {
                    $grant = $redis->eval(
                        self::ACQUIRE_LUA,
                        [$waitKey, $stateKey, $id, $reserved, $shared, self::INTERACTIVE_CUTOFF],
                        2
                    );
                } catch (Throwable $e) {
                    Log::warning('redis concurrency acquire failed; failing open', ['error' => $e->getMessage()]);
                    return $this->openLease();
                }

                if ($grant === 'reserved' || $grant === 'shared') {
                    return $this->grantedLease($redis, $stateKey, $grant);
                }

                if (microtime(true) >= $deadline) {
                    throw ApiException::concurrencyLimited();
                }
                // Coroutine-safe 2ms yield (never block the Swoole worker).
                Coroutine::sleep(0.002);
            }
        } finally {
            // Timeout / exception / already granted: removing a non-member is harmless.
            try {
                $redis->zRem($waitKey, $id);
            } catch (Throwable $e) {
                Log::warning('redis concurrency waiter cleanup failed', ['error' => $e->getMessage()]);
            }
        }
    }

    /**
     * 并发槽 scope：provider 默认，concurrency_scope=endpoint 时为 provider/endpoint。
     *
     * 提升为 public 供 TaskExecutionPool 复用同一口径（captain 确认 W-03 池隔离
     * 维度必须与全局并发槽一致）；本方法无副作用，仅做快照到字符串的映射。
     */
    public static function scopeKey(RegistrationSnapshot $snapshot): string
    {
        $scope = (string) $snapshot->policy('concurrency_scope', Constants::SCOPE_PROVIDER);
        return $scope === Constants::SCOPE_ENDPOINT
            ? $snapshot->provider->name . '/' . $snapshot->endpoint->name
            : $snapshot->provider->name;
    }

    /**
     * @return object|null Redis connection (phpredis or Predis) when available, else null
     */
    private function redis()
    {
        try {
            return $this->redisFactory->get('default');
        } catch (Throwable $e) {
            Log::warning('redis unavailable for concurrency control; failing open', ['error' => $e->getMessage()]);
            return null;
        }
    }

    private function openLease(): Lease
    {
        return new Lease(function (): void {
        }, false);
    }

    /**
     * @param mixed $redis
     */
    private function grantedLease($redis, string $stateKey, string $kind): Lease
    {
        $releaser = function () use ($redis, $stateKey, $kind): void {
            try {
                $redis->eval(self::RELEASE_LUA, [$stateKey, $kind], 1);
            } catch (Throwable $e) {
                Log::warning('redis concurrency release failed', ['error' => $e->getMessage()]);
            }
        };
        return new Lease($releaser, $kind === 'shared');
    }

    private const ACQUIRE_LUA = <<<'LUA'
local waitKey = KEYS[1]
local stateKey = KEYS[2]
local id = ARGV[1]
local reservedCap = tonumber(ARGV[2])
local sharedCap = tonumber(ARGV[3])
local cutoff = tonumber(ARGV[4])

local score = tonumber(redis.call('ZSCORE', waitKey, id))
if score == nil then return 'gone' end

local reserved = tonumber(redis.call('HGET', stateKey, 'reserved') or '0')
local shared = tonumber(redis.call('HGET', stateKey, 'shared') or '0')
local interactive = score < cutoff

-- Interactive soft preemption: first interactive waiter takes reserved.
if interactive and reserved < reservedCap then
    local first = redis.call('ZRANGEBYSCORE', waitKey, 0, cutoff - 1, 'LIMIT', 0, 1)
    if first[1] == id then
        redis.call('HINCRBY', stateKey, 'reserved', 1)
        redis.call('ZREM', waitKey, id)
        return 'reserved'
    end
end

-- Next freed shared slot goes to the head, which an interactive waiter
-- occupies ahead of all background waiters once reserved is full.
if shared < sharedCap then
    local head = redis.call('ZRANGE', waitKey, 0, 0)
    if head[1] == id then
        redis.call('HINCRBY', stateKey, 'shared', 1)
        redis.call('ZREM', waitKey, id)
        return 'shared'
    end
end

return 'none'
LUA;

    private const RELEASE_LUA = <<<'LUA'
local stateKey = KEYS[1]
local kind = ARGV[1]
local n = tonumber(redis.call('HGET', stateKey, kind) or '0')
if n > 0 then
    redis.call('HINCRBY', stateKey, kind, -1)
end
LUA;
}
