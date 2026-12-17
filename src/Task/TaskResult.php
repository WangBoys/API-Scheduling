<?php

declare(strict_types=1);

namespace AX\ApiScheduling\Task;

use AX\ApiScheduling\Common\Result;

/**
 * 异步任务进入终态后的回调入参（不可变值对象）。
 *
 * 语义边界：
 * - 终态快照：回调发生在任务终态落库之后，字段取自任务行与执行结果，构造后不再变化。
 * - meta 是管道诊断信息（来自 Result::getMeta()，如 status/attempt/registration，失败时含 response_summary）。
 * - context 是宿主业务上下文（来自 task.context_json，由 enqueue 的 context 选项落库）。
 * 两者来源不同、语义不同，不得合并或互相覆盖。
 *
 * 不可变性：全部属性 private，仅构造注入与 getter，不提供 setter（PHP 7.4 无 readonly）。
 */
final class TaskResult
{
    /** @var string 任务表主键 */
    private $taskId;

    /** @var string 任务表 registration_name */
    private $registrationName;

    /** @var string 任务表 handler_key（调用方 enqueue 时显式指定的业务场景键，未传为 ''） */
    private $handlerKey;

    /** @var string 任务表 idempotency_key 原值 */
    private $idempotencyKey;

    /** @var string 任务表 trace_id */
    private $traceId;

    /** @var bool 执行结果是否成功（Result::isSuccess()） */
    private $success;

    /** @var int 结果码（Result::getCode()） */
    private $code;

    /** @var string 结果消息（Result::getMessage()） */
    private $message;

    /** @var mixed 结果数据（Result::getData()，仅成功时有值） */
    private $data;

    /** @var array 管道诊断信息（Result::getMeta() 原样透传） */
    private $meta;

    /** @var array 任务原始入参 envelope（任务表 payload 解码结果） */
    private $payload;

    /** @var array 宿主业务上下文（任务表 context_json 解码结果） */
    private $context;

    public function __construct(
        string $taskId,
        string $registrationName,
        string $handlerKey,
        string $idempotencyKey,
        string $traceId,
        bool $success,
        int $code,
        string $message,
        $data = null,
        array $meta = [],
        array $payload = [],
        array $context = []
    ) {
        $this->taskId = $taskId;
        $this->registrationName = $registrationName;
        $this->handlerKey = $handlerKey;
        $this->idempotencyKey = $idempotencyKey;
        $this->traceId = $traceId;
        $this->success = $success;
        $this->code = $code;
        $this->message = $message;
        $this->data = $data;
        $this->meta = $meta;
        $this->payload = $payload;
        $this->context = $context;
    }

    /**
     * 便利工厂：由任务行与执行结果组装终态入参，不改变任何字段语义。
     *
     * 行字段：id、registration_name、handler_key、idempotency_key、trace_id、payload、context_json。
     * meta 只取 Result::getMeta()，context 只取 task.context_json，两者不混。
     *
     * @param array $task 任务表行（关联数组）
     * @param Result $result 执行结果
     */
    public static function fromTaskRow(array $task, Result $result): self
    {
        return new self(
            (string) ($task['id'] ?? ''),
            (string) ($task['registration_name'] ?? ''),
            (string) ($task['handler_key'] ?? ''),
            (string) ($task['idempotency_key'] ?? ''),
            (string) ($task['trace_id'] ?? ''),
            $result->isSuccess(),
            $result->getCode(),
            $result->getMessage(),
            $result->getData(),
            $result->getMeta(),
            self::decodeArray($task['payload'] ?? null),
            self::decodeArray($task['context_json'] ?? null)
        );
    }

    /**
     * 将 JSON 文本解码为数组；空值、非法 JSON、非数组结果统一降级为 []，避免回调入口抛类型错误。
     *
     * @param mixed $raw
     */
    private static function decodeArray($raw): array
    {
        if (!is_string($raw) || $raw === '') {
            return [];
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : [];
    }

    public function getTaskId(): string
    {
        return $this->taskId;
    }

    public function getRegistrationName(): string
    {
        return $this->registrationName;
    }

    public function getHandlerKey(): string
    {
        return $this->handlerKey;
    }

    public function getIdempotencyKey(): string
    {
        return $this->idempotencyKey;
    }

    public function getTraceId(): string
    {
        return $this->traceId;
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

    /**
     * @return mixed
     */
    public function getData()
    {
        return $this->data;
    }

    public function getMeta(): array
    {
        return $this->meta;
    }

    public function getPayload(): array
    {
        return $this->payload;
    }

    public function getContext(): array
    {
        return $this->context;
    }
}
