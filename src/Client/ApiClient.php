<?php

declare(strict_types=1);

namespace DG\ApiScheduling\Client;

use DG\ApiScheduling\Common\ApiException;
use DG\ApiScheduling\Common\ErrorCode;
use DG\ApiScheduling\Common\Result;
use DG\ApiScheduling\Common\Trace;
use DG\ApiScheduling\Constants;
use DG\ApiScheduling\Registry\RegistryInterface;
use DG\ApiScheduling\Task\TaskDispatcherInterface;
use DG\ApiScheduling\Task\TaskRepository;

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
            (bool) ($options['interactive'] ?? true),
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
