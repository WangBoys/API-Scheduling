<?php

declare(strict_types=1);

namespace DG\ApiScheduling\Registry\Cache;

use DG\ApiScheduling\Common\Log;
use DG\ApiScheduling\Constants;
use Hyperf\Redis\RedisFactory;
use Redis;
use Throwable;

/**
 * Redis config cache with graceful degradation: a Redis failure never blocks
 * a call; it falls through to MySQL and emits a warning.
 */
class ConfigCache
{
    /** @var RedisFactory */
    private $redisFactory;

    public function __construct(RedisFactory $redisFactory)
    {
        $this->redisFactory = $redisFactory;
    }

    /**
     * @return mixed|null
     */
    public function get(string $key, callable $loader)
    {
        $redis = $this->redis();
        if ($redis !== null) {
            try {
                $raw = $redis->get(Constants::CACHE_PREFIX . $key);
                if (is_string($raw) && $raw !== '') {
                    $data = json_decode($raw, true);
                    if (is_array($data)) {
                        return $data;
                    }
                }
            } catch (Throwable $e) {
                Log::warning('config cache read failed; falling back to db', [
                    'key' => $key,
                    'error' => $e->getMessage(),
                ]);
            }
        }
        $data = $loader();
        if ($data !== null) {
            $this->set($key, $data);
        }
        return $data;
    }

    /**
     * @param mixed $data
     */
    public function set(string $key, $data): void
    {
        $redis = $this->redis();
        if ($redis === null) {
            return;
        }
        try {
            $redis->setex(Constants::CACHE_PREFIX . $key, Constants::CACHE_TTL, json_encode(
                $data,
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            ));
        } catch (Throwable $e) {
            Log::warning('config cache write failed; db remains source of truth', [
                'key' => $key,
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function delete(string $key): void
    {
        $redis = $this->redis();
        if ($redis === null) {
            return;
        }
        try {
            $redis->del(Constants::CACHE_PREFIX . $key);
        } catch (Throwable $e) {
            Log::warning('config cache delete failed', ['key' => $key, 'error' => $e->getMessage()]);
        }
    }

    private function redis(): ?Redis
    {
        try {
            return $this->redisFactory->get('default');
        } catch (Throwable $e) {
            Log::warning('redis unavailable for config cache', ['error' => $e->getMessage()]);
            return null;
        }
    }
}
