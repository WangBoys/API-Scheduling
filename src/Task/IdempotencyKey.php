<?php

declare(strict_types=1);

namespace AX\ApiScheduling\Task;

/**
 * Business idempotency key helper. Produces a stable, normalized key instead of
 * a raw UUID (Q35/Q42):
 *
 *   IdempotencyKey::build('order', 12345, 'create', 'batch1');
 */
final class IdempotencyKey
{
    public static function build(string $businessType, $businessId, string $action, ?string $suffix = null): string
    {
        $parts = [
            strtolower(trim($businessType)),
            strtolower(trim((string) $businessId)),
            strtolower(trim($action)),
        ];
        if ($suffix !== null && trim($suffix) !== '') {
            $parts[] = strtolower(trim($suffix));
        }
        return hash('sha256', implode(':', $parts));
    }

    private function __construct()
    {
    }
}
