<?php

declare(strict_types=1);

namespace AX\ApiScheduling\Client;

use AX\ApiScheduling\Common\ApiException;
use AX\ApiScheduling\Common\BooleanValue;
use AX\ApiScheduling\Common\ErrorCode;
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
