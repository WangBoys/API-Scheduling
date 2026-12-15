<?php

declare(strict_types=1);

namespace AX\ApiScheduling\Tests\Unit;

use AX\ApiScheduling\Registry\Model\EndpointConfig;
use AX\ApiScheduling\Registry\Model\ProviderConfig;
use AX\ApiScheduling\Registry\Model\RegistrationSnapshot;
use AX\ApiScheduling\Task\TaskConfig;
use AX\ApiScheduling\Task\TaskHeartbeat;
use PHPUnit\Framework\TestCase;

/**
 * W-07 守卫：心跳间隔必须显著小于任务超时阈值，避免 running 超时扫描误杀在跑任务。
 */
class TaskHeartbeatIntervalTest extends TestCase
{
    private function snap(int $timeout): RegistrationSnapshot
    {
        $provider = ProviderConfig::fromArray([
            'name' => 'p',
            'policies' => ['task_stale_timeout_sec' => $timeout],
        ]);
        return new RegistrationSnapshot($provider, new EndpointConfig());
    }

    public function testIntervalIsWellBelowTimeout(): void
    {
        // 默认 1200s → 上限 60s（1/20）
        $this->assertSame(60, TaskHeartbeat::intervalFor($this->snap(1200)));
        $this->assertSame(60, TaskHeartbeat::intervalFor(null));
        // 自定义阈值按 1/3，且不超 60s
        $this->assertSame(30, TaskHeartbeat::intervalFor($this->snap(90)));
        $this->assertSame(10, TaskHeartbeat::intervalFor($this->snap(30)));
        $this->assertSame(1, TaskHeartbeat::intervalFor($this->snap(3)));
    }

    public function testIntervalAlwaysLessThanTimeout(): void
    {
        foreach ([3, 9, 30, 90, 300, 1200, 7200] as $timeout) {
            $this->assertLessThan(
                $timeout,
                TaskHeartbeat::intervalFor($this->snap($timeout)),
                'timeout=' . $timeout . ' 时心跳间隔必须小于阈值'
            );
        }
    }

    public function testEndpointOverridesProviderTimeout(): void
    {
        $provider = ProviderConfig::fromArray([
            'name' => 'p',
            'policies' => [
                'task_stale_timeout_sec' => 1200,
                'concurrency_total' => 8,
                'concurrency_reserved' => 3,
            ],
        ]);
        $endpoint = new EndpointConfig();
        $endpoint->policies = ['task_stale_timeout_sec' => 90];
        $snapshot = new RegistrationSnapshot($provider, $endpoint);
        $this->assertSame(90, TaskConfig::staleTimeoutSec($snapshot));
        $this->assertSame(30, TaskHeartbeat::intervalFor($snapshot));
        $this->assertSame(5, TaskConfig::poolSize($snapshot));
    }
}
