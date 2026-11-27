<?php

declare(strict_types=1);

namespace DG\ApiScheduling\Tests\Unit;

use DG\ApiScheduling\Common\Redactor;
use DG\ApiScheduling\Constants;
use PHPUnit\Framework\TestCase;

class RedactorTest extends TestCase
{
    public function testMasksSensitiveKeysRecursively(): void
    {
        $out = Redactor::sanitize([
            'api_key' => 'secret-value',
            'nested' => ['access_token' => 'abc', 'safe' => 'visible'],
        ]);
        $this->assertSame('***', $out['api_key']);
        $this->assertSame('***', $out['nested']['access_token']);
        $this->assertSame('visible', $out['nested']['safe']);
    }

    public function testSummaryTruncates(): void
    {
        $long = str_repeat('a', Constants::LOG_SUMMARY_MAX_BYTES + 100);
        $summary = Redactor::summary(['body' => $long]);
        $this->assertStringContainsString('[truncated]', $summary);
        $this->assertLessThanOrEqual(Constants::LOG_SUMMARY_MAX_BYTES + 20, strlen($summary));
    }
}
