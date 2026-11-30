<?php

declare(strict_types=1);

namespace AX\ApiScheduling\Common;

use JsonSerializable;

/**
 * Uniform result wrapper. All exceptions from a supplier are normalized; the
 * supplier's raw error is never thrown directly to the caller.
 *
 * Implements JsonSerializable on purpose: without it json_encode($result) would
 * silently emit "{}" because every property is private, and jsonSerialize()
 * would never be called.
 */
final class Result implements JsonSerializable
{
    /** @var bool */
    private $success;

    /** @var int */
    private $code;

    /** @var string */
    private $message;

    /** @var mixed */
    private $data;

    /** @var string */
    private $traceId;

    /** @var array */
    private $meta;

    private function __construct(bool $success, int $code, string $message, $data, string $traceId, array $meta)
    {
        $this->success = $success;
        $this->code = $code;
        $this->message = $message;
        $this->data = $data;
        $this->traceId = $traceId;
        $this->meta = $meta;
    }

    public static function ok($data, string $traceId = '', array $meta = []): self
    {
        return new self(true, ErrorCode::OK, 'ok', $data, $traceId, $meta);
    }

    public static function fail(int $code, string $message = '', string $traceId = '', array $meta = []): self
    {
        if ($message === '') {
            $message = ErrorCode::message($code);
        }
        return new self(false, $code, $message, null, $traceId, $meta);
    }

    public static function fromException(ApiException $e, string $traceId = ''): self
    {
        return self::fail($e->getCode(), $e->getMessage(), $traceId, $e->context());
    }

    public function isSuccess(): bool
    {
        return $this->success;
    }

    public function getCode(): int
    {
        return $this->code;
    }

    public function getMessage(): string
    {
        return $this->message;
    }

    public function getData()
    {
        return $this->data;
    }

    public function getTraceId(): string
    {
        return $this->traceId;
    }

    public function getMeta(): array
    {
        return $this->meta;
    }

    public function toArray(): array
    {
        return [
            'success' => $this->success,
            'code' => $this->code,
            'message' => $this->message,
            'data' => $this->data,
            'trace_id' => $this->traceId,
            'meta' => $this->meta,
        ];
    }

    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
