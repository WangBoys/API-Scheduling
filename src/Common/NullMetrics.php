<?php

declare(strict_types=1);

namespace AX\ApiScheduling\Common;

/**
 * Default no-op metrics. Hosts may bind MetricsInterface to a real collector.
 */
class NullMetrics implements MetricsInterface
{
    public function increment(string $name, float $value = 1.0, array $tags = []): void
    {
    }

    public function timing(string $name, float $milliseconds, array $tags = []): void
    {
    }
}
