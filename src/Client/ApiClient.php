<?php

declare(strict_types=1);

namespace AX\ApiScheduling\Client;

use AX\ApiScheduling\Common\ApiException;
use AX\ApiScheduling\Common\BooleanValue;
use AX\ApiScheduling\Common\ErrorCode;
use AX\ApiScheduling\Common\Log;
use AX\ApiScheduling\Common\Result;
use AX\ApiScheduling\Common\Trace;
use AX\ApiScheduling\Constants;
use AX\ApiScheduling\Registry\RegistryInterface;
use AX\ApiScheduling\Task\TaskDispatcherInterface;
use AX\ApiScheduling\Task\TaskRepository;

/**
 * Default SDK implementation.
 */
class ApiClient implements ApiClientInterface
{
    /** @var RegistryInterface */
    private $registry;

    /** @var OutboundPipeline */
    private $pipeline;

    /** @var TaskRepository */
    private $tasks;

    /** @var TaskDispatcherInterface */
    private $dispatcher;

    public function __construct(
        RegistryInterface $registry,
        OutboundPipeline $pipeline,
        TaskRepository $tasks,
        TaskDispatcherInterface $dispatcher
    ) {
        $this->registry = $registry;
        $this->pipeline = $pipeline;
        $this->tasks = $tasks;
        $this->dispatcher = $dispatcher;
    }

    public function invoke(string $name, array $envelope, array $options = []): Result
    {
        $snapshot = $this->registry->resolve($name);
        if (!$snapshot) {
            return Result::fail(ErrorCode::CONFIG_NOT_FOUND, "api registration [{$name}] not found", (string) ($options['trace_id'] ?? ''));
        }
        $context = new CallContext(
            $snapshot,
            (string) ($options['trace_id'] ?? Trace::newId()),
            // 走 BooleanValue 而不是 (bool)：宿主可能从配置/环境变量传入 "false"，
            // 而 (bool) 'false' 是 true，会静默把异步调用当成交互式调用（P-018）。
            BooleanValue::parse($options['interactive'] ?? null, true),
            $envelope,
            null
        );
        return $this->pipeline->execute($context);
    }

    public function enqueue(string $name, array $envelope, array $options = []): string
    {
        $snapshot = $this->registry->resolve($name);
        if (!$snapshot) {
            throw ApiException::configNotFound($name);
        }
        $idempotencyKey = (string) ($options['idempotency_key'] ?? '');
        if ($idempotencyKey === '') {
            throw ApiException::validation('idempotency_key is required for enqueue');
        }

        $priority = (int) ($options['priority'] ?? 100); // lower = higher priority

        // 回调处理器标识由调用方经 options 透传：只接受字符串，类型不符时降级为空串并告警，
        // 不抛异常——这是可选扩展字段，脏数据不应阻断入队主流程。
        $handlerKey = $options['handler_key'] ?? '';
        if (!is_string($handlerKey)) {
            Log::warning('enqueue handler_key must be string, ignored', ['handler_key_type' => gettype($handlerKey)]);
            $handlerKey = '';
        }

        // 回调上下文在这里就序列化成 JSON 字符串，TaskRepository 收到的始终是字符串或 null，
        // 避免在仓储层对非字符串做二次编码；非数组（非 null）视为调用方传错，降级为无上下文。
        $context = $options['context'] ?? null;
        if ($context !== null && !is_array($context)) {
            Log::warning('enqueue context must be array, ignored', ['context_type' => gettype($context)]);
            $context = null;
        }

        $contextJson = null;
        // 空数组没有回调上下文语义，统一落 null，避免库里出现无意义的 '[]'。
        if (is_array($context) && $context !== []) {
            $encoded = json_encode($context, JSON_UNESCAPED_UNICODE);
            if ($encoded === false) {
                // 编码失败（如非法 UTF-8）降级为 null，任务照常入队，回调方按无上下文处理。
                Log::warning('enqueue context encode failed', ['error' => json_last_error_msg()]);
            } else {
                $contextJson = $encoded;
                $bytes = strlen($contextJson);
                // 超限只告警不截断：截断会留下无法解析的半截 JSON，宁可原样入库交由存储层判定。
                if ($bytes > 65536) {
                    Log::warning('enqueue context too large', ['bytes' => $bytes]);
                }
            }
        }

        // Insert with unique (endpoint_id, idempotency_key); duplicate = no-op.
        $existing = $this->tasks->findByIdempotencyKey($snapshot->endpoint->id, $idempotencyKey);
        if ($existing) {
            return (string) $existing['id'];
        }

        $taskId = $this->tasks->create([
            'tenant_id' => Constants::DEFAULT_TENANT_ID,
            'registration_name' => $name,
            'provider_name' => $snapshot->provider->name,
            'endpoint_id' => $snapshot->endpoint->id,
            'idempotency_key' => $idempotencyKey,
            'handler_key' => $handlerKey,
            'context_json' => $contextJson,
            'payload' => $envelope,
            'status' => Constants::TASK_PENDING,
            'priority' => $priority,
            'next_execute_at' => date('Y-m-d H:i:s'),
            'max_retry' => (int) ($options['max_retry'] ?? (int) $snapshot->policy('retry_max_attempts', 3)),
            'trace_id' => (string) ($options['trace_id'] ?? Trace::newId()),
        ]);

        $this->dispatcher->publish($taskId);
        return $taskId;
    }
}
