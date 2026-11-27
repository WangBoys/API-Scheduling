<?php

declare(strict_types=1);

namespace DG\ApiScheduling\Tests\Unit;

use DG\ApiScheduling\Client\RetryPolicy;
use DG\ApiScheduling\Common\ErrorCode;
use PHPUnit\Framework\TestCase;

class RetryPolicyTest extends TestCase
{
    public function testOnlyTransientCodesAreRetried(): void
    {
        foreach ([ErrorCode::NETWORK_ERROR, ErrorCode::TIMEOUT, ErrorCode::UPSTREAM_5XX, ErrorCode::UPSTREAM_BAD_RESPONSE] as $code) {
            $this->assertTrue(RetryPolicy::shouldRetry($code, []), "code {$code} should retry");
        }
        foreach ([ErrorCode::UPSTREAM_4XX, ErrorCode::AUTH_FAILED, ErrorCode::VALIDATION_FAILED] as $code) {
            $this->assertFalse(RetryPolicy::shouldRetry($code, []), "code {$code} should not retry");
        }
    }

    public function testDisabledRetry(): void
    {
        $this->assertFalse(RetryPolicy::shouldRetry(ErrorCode::NETWORK_ERROR, ['retry_enabled' => 0]));
    }

    public function testMaxAttemptsBounds(): void
    {
        $this->assertSame(3, RetryPolicy::maxAttempts([]));
        $this->assertSame(10, RetryPolicy::maxAttempts(['retry_max_attempts' => 99]));
        $this->assertSame(1, RetryPolicy::maxAttempts(['retry_max_attempts' => 0]));
    }

    public function testBackoffGrowsAndCaps(): void
    {
        $a = RetryPolicy::backoffMs(1, ['retry_base_ms' => 100, 'retry_max_ms' => 1000]);
        $b = RetryPolicy::backoffMs(3, ['retry_base_ms' => 100, 'retry_max_ms' => 1000]);
        $this->assertGreaterThanOrEqual($a, $b);
        $this->assertLessThanOrEqual(1200, RetryPolicy::backoffMs(9, ['retry_base_ms' => 100, 'retry_max_ms' => 1000]));
    }
}
