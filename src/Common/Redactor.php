<?php

declare(strict_types=1);

namespace AX\ApiScheduling\Common;

use AX\ApiScheduling\Constants;

/**
 * Masks sensitive values and truncates payloads for call-log summaries.
 */
final class Redactor
{
    private static $sensitiveKeys = [
        'password', 'passwd', 'secret', 'token', 'access_token', 'refresh_token',
        'api_key', 'apikey', 'authorization', 'credential', 'signature', 'sign',
    ];

    /**
     * @param mixed $data
     * @return mixed
     */
    public static function sanitize($data)
    {
        if (!is_array($data)) {
            return is_string($data) ? self::truncateString($data) : $data;
        }
        $out = [];
        foreach ($data as $key => $value) {
            if (is_string($key) && self::isSensitive($key)) {
                $out[$key] = '***';
            } elseif (is_array($value)) {
                $out[$key] = self::sanitize($value);
            } elseif (is_string($value)) {
                $out[$key] = self::truncateString($value);
            } else {
                $out[$key] = $value;
            }
        }
        return $out;
    }

    /**
     * Produce a bounded JSON summary (~4KB) of a payload.
     *
     * @param mixed $data
     */
    public static function summary($data): string
    {
        $sanitized = self::sanitize($data);
        $json = json_encode($sanitized, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            return '';
        }
        return self::truncateString($json);
    }

    private static function isSensitive(string $key): bool
    {
        $lower = strtolower($key);
        foreach (self::$sensitiveKeys as $needle) {
            if (strpos($lower, $needle) !== false) {
                return true;
            }
        }
        return false;
    }

    private static function truncateString(string $value): string
    {
        if (strlen($value) <= Constants::LOG_SUMMARY_MAX_BYTES) {
            return $value;
        }
        return substr($value, 0, Constants::LOG_SUMMARY_MAX_BYTES) . '...[truncated]';
    }

    private function __construct()
    {
    }
}
