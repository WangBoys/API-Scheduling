<?php

declare(strict_types=1);

namespace AX\ApiScheduling\Common;

/**
 * Standard error codes. Suppliers' raw errors are never propagated directly;
 * they are normalized into one of these codes.
 */
final class ErrorCode
{
    public const OK = 0;

    // configuration / registration
    public const CONFIG_NOT_FOUND = 1001;
    public const CONFIG_INVALID = 1002;

    // input
    public const VALIDATION_FAILED = 2001;

    // auth
    public const AUTH_FAILED = 3001;
    public const AUTH_TOKEN_ERROR = 3002;

    // flow control
    public const RATE_LIMITED = 4001;
    public const CONCURRENCY_LIMITED = 4002;
    public const CIRCUIT_OPEN = 4003;

    // transport / upstream
    public const NETWORK_ERROR = 5001;
    public const TIMEOUT = 5002;
    public const UPSTREAM_5XX = 5003;
    public const UPSTREAM_4XX = 5004;
    public const UPSTREAM_BAD_RESPONSE = 5005;
    public const RETRY_EXHAUSTED = 5006;

    // task
    public const TASK_DUPLICATE = 6001;
    public const TASK_NOT_FOUND = 6002;
    public const TASK_STATE_CONFLICT = 6003;
    public const TASK_MAX_RETRY = 6004;

    // query (management API reads)
    public const RECORD_NOT_FOUND = 7001;

    // internal
    public const INTERNAL_ERROR = 9999;

    private function __construct()
    {
    }

    public static function messages(): array
    {
        return [
            self::OK => 'ok',
            self::CONFIG_NOT_FOUND => 'api registration not found',
            self::CONFIG_INVALID => 'api registration invalid',
            self::VALIDATION_FAILED => 'parameter validation failed',
            self::AUTH_FAILED => 'authentication failed',
            self::AUTH_TOKEN_ERROR => 'token acquisition failed',
            self::RATE_LIMITED => 'rate limit exceeded',
            self::CONCURRENCY_LIMITED => 'concurrency limit exceeded',
            self::CIRCUIT_OPEN => 'circuit breaker open',
            self::NETWORK_ERROR => 'network error',
            self::TIMEOUT => 'request timeout',
            self::UPSTREAM_5XX => 'upstream server error',
            self::UPSTREAM_4XX => 'upstream client error',
            self::UPSTREAM_BAD_RESPONSE => 'upstream bad response',
            self::RETRY_EXHAUSTED => 'retry exhausted',
            self::TASK_DUPLICATE => 'duplicate task',
            self::TASK_NOT_FOUND => 'task not found',
            self::TASK_STATE_CONFLICT => 'task state conflict',
            self::TASK_MAX_RETRY => 'task max retry exceeded',
            self::RECORD_NOT_FOUND => 'record not found',
            self::INTERNAL_ERROR => 'internal error',
        ];
    }

    public static function message(int $code): string
    {
        return self::messages()[$code] ?? 'unknown error';
    }
}
