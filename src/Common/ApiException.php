<?php

declare(strict_types=1);

namespace AX\ApiScheduling\Common;

use RuntimeException;
use Throwable;

class ApiException extends RuntimeException
{
    /** @var int */
    protected $code;

    /** @var array */
    protected $context;

    public function __construct(int $code, string $message = '', array $context = [], ?Throwable $previous = null)
    {
        if ($message === '') {
            $message = ErrorCode::message($code);
        }
        parent::__construct($message, $code, $previous);
        $this->context = $context;
    }

    public function context(): array
    {
        return $this->context;
    }

    public static function configNotFound(string $name): self
    {
        return new self(ErrorCode::CONFIG_NOT_FOUND, "api registration [{$name}] not found");
    }

    public static function validation(string $message, array $context = []): self
    {
        return new self(ErrorCode::VALIDATION_FAILED, $message, $context);
    }

    public static function rateLimited(): self
    {
        return new self(ErrorCode::RATE_LIMITED);
    }

    public static function concurrencyLimited(): self
    {
        return new self(ErrorCode::CONCURRENCY_LIMITED);
    }

    public static function circuitOpen(): self
    {
        return new self(ErrorCode::CIRCUIT_OPEN);
    }

    public static function fromThrowable(Throwable $e): self
    {
        if ($e instanceof self) {
            return $e;
        }
        return new self(ErrorCode::INTERNAL_ERROR, $e->getMessage(), [], $e);
    }
}
