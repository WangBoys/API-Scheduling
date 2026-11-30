<?php

declare(strict_types=1);

namespace AX\ApiScheduling\Common;

/**
 * Request-parameter boolean parsing.
 *
 * PHP's casts are a trap here: `(bool) 'false'` is true and `(bool) '0'` is
 * false, so a form-encoded or string-encoded JSON body would silently flip the
 * meaning of `enabled` / `log_body` / `schema_validation`. This class parses
 * the value the way a human reads it instead.
 *
 * Kept standalone (not a trait on the controller) so it is unit-testable
 * without booting Hyperf.
 */
final class BooleanValue
{
    private function __construct()
    {
    }

    /**
     * @param mixed $value null / '' / unparsable falls back to $default
     */
    public static function parse($value, bool $default): bool
    {
        if ($value === null || $value === '') {
            return $default;
        }
        if (is_bool($value)) {
            return $value;
        }
        $parsed = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        return $parsed === null ? $default : $parsed;
    }

    /**
     * Same semantics, returned as the 0/1 integer the DB columns store.
     *
     * @param mixed $value
     */
    public static function toFlag($value, int $default): int
    {
        if ($value === null || $value === '') {
            return $default;
        }
        return self::parse($value, $default !== 0) ? 1 : 0;
    }
}
