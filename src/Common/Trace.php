<?php

declare(strict_types=1);

namespace AX\ApiScheduling\Common;

final class Trace
{
    public static function newId(): string
    {
        return bin2hex(random_bytes(16));
    }

    private function __construct()
    {
    }
}
