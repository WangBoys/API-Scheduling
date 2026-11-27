<?php

declare(strict_types=1);

namespace AX\ApiScheduling\Common;

interface MetricsInterface
{
    public function increment(string $name, float $value = 1.0, array $tags = []): void;

    public function timing(string $name, float $milliseconds, array $tags = []): void;
}
