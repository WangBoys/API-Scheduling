<?php

declare(strict_types=1);

namespace DG\ApiScheduling\Tests\Unit;

use DG\ApiScheduling\Task\IdempotencyKey;
use PHPUnit\Framework\TestCase;

class IdempotencyKeyTest extends TestCase
{
    public function testBuildIsStableAndNormalized(): void
    {
        $a = IdempotencyKey::build('Order', 12345, 'Create');
        $b = IdempotencyKey::build(' order ', '12345', 'create');
        $this->assertSame($a, $b, 'case and whitespace must be normalized');
        $this->assertSame(64, strlen($a), 'sha256 hex length');
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $a);
    }

    public function testSuffixChangesKey(): void
    {
        $base = IdempotencyKey::build('order', 12345, 'create');
        $withSuffix = IdempotencyKey::build('order', 12345, 'create', 'batch1');
        $this->assertNotSame($base, $withSuffix);
    }

    public function testDifferentBusinessInputsDiffer(): void
    {
        $this->assertNotSame(
            IdempotencyKey::build('order', 1, 'create'),
            IdempotencyKey::build('order', 2, 'create')
        );
    }
}
