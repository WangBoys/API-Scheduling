<?php

declare(strict_types=1);

namespace DG\ApiScheduling\Task;

use DG\ApiScheduling\Common\ApiException;
use DG\ApiScheduling\Common\ErrorCode;
use DG\ApiScheduling\Constants;
use Hyperf\DbConnection\Db;

/**
 * Task table is the source of truth. MQ messages carry only taskId; workers
 * re-read the row and claim it with an optimistic pending->running update.
 */
class TaskRepository
{
    public function findById(string $id): ?array
    {
        $row = Db::table('api_scheduling_task')->where('id', $id)->first();
        return $row ? (array) $row : null;
    }

    public function findByIdempotencyKey(int $endpointId, string $key): ?array
    {
        $row = Db::table('api_scheduling_task')
            ->where('endpoint_id', $endpointId)
            ->where('idempotency_key', $key)
            ->first();
        return $row ? (array) $row : null;
    }

    /**
     * @param array $data tenant_id, registration_name, provider_name,
     *                    endpoint_id, idempotency_key, payload, status,
     *                    priority, next_execute_at, max_retry, trace_id
     */
    public function create(array $data): string
    {
        $now = date('Y-m-d H:i:s');
        return (string) Db::table('api_scheduling_task')->insertGetId([
            'tenant_id' => $data['tenant_id'] ?? Constants::DEFAULT_TENANT_ID,
            'registration_name' => $data['registration_name'] ?? '',
            'provider_name' => $data['provider_name'] ?? '',
            'endpoint_id' => (int) ($data['endpoint_id'] ?? 0),
            'idempotency_key' => (string) ($data['idempotency_key'] ?? ''),
            'payload' => json_encode($data['payload'] ?? [], JSON_UNESCAPED_UNICODE),
            'status' => $data['status'] ?? Constants::TASK_PENDING,
            'priority' => (int) ($data['priority'] ?? 100),
            'retry_count' => 0,
            'max_retry' => (int) ($data['max_retry'] ?? 3),
            'next_execute_at' => $data['next_execute_at'] ?? $now,
            'trace_id' => $data['trace_id'] ?? '',
            'last_error' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function claimById(string $id): ?array
    {
        $now = date('Y-m-d H:i:s');
        $row = null;
        Db::transaction(function () use ($id, $now, &$row) {
            $candidate = Db::table('api_scheduling_task')
                ->where('id', $id)
                ->where('status', Constants::TASK_PENDING)
                ->lockForUpdate()
                ->first();
            if (!$candidate) {
                return;
            }
            $updated = Db::table('api_scheduling_task')
                ->where('id', $id)
                ->where('status', Constants::TASK_PENDING)
                ->update(['status' => Constants::TASK_RUNNING, 'updated_at' => $now]);
            if ($updated === 1) {
                $row = (array) $candidate;
                $row['payload'] = json_decode((string) $row['payload'], true) ?: [];
            }
        });
        return $row;
    }

    public function succeed(string $id): void
    {
        Db::table('api_scheduling_task')->where('id', $id)->update([
            'status' => Constants::TASK_SUCCESS,
            'last_error' => null,
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * On failure either schedule the next retry (exponential backoff) or mark
     * the task failed when max_retry is exhausted.
     *
     * @return array{status: string, delay: int} delay is the backoff seconds
     *               (0 when the task is terminally failed); the worker uses it
     *               to publish a delayed wake-up via the DLX delay queues.
     */
    public function fail(string $id, int $retryCount, int $maxRetry, string $error): array
    {
        $now = time();
        if ($retryCount >= $maxRetry) {
            Db::table('api_scheduling_task')->where('id', $id)->update([
                'status' => Constants::TASK_FAILED,
                'retry_count' => $retryCount,
                'last_error' => mb_substr($error, 0, 500),
                'updated_at' => date('Y-m-d H:i:s', $now),
            ]);
            return ['status' => Constants::TASK_FAILED, 'delay' => 0];
        }
        $delay = min(3600, 2 ** $retryCount); // seconds, exponential
        Db::table('api_scheduling_task')->where('id', $id)->update([
            'status' => Constants::TASK_PENDING,
            'retry_count' => $retryCount + 1,
            'next_execute_at' => date('Y-m-d H:i:s', $now + $delay),
            'last_error' => mb_substr($error, 0, 500),
            'updated_at' => date('Y-m-d H:i:s', $now),
        ]);
        return ['status' => Constants::TASK_PENDING, 'delay' => $delay];
    }

    public function resetForRetry(string $id): bool
    {
        $task = $this->findById($id);
        if (!$task) {
            throw ApiException::validation('task not found: ' . $id, ['id' => $id]);
        }
        $updated = Db::table('api_scheduling_task')
            ->where('id', $id)
            ->whereIn('status', [Constants::TASK_FAILED, Constants::TASK_SUCCESS])
            ->update([
                'status' => Constants::TASK_PENDING,
                'retry_count' => 0,
                'next_execute_at' => date('Y-m-d H:i:s'),
                'last_error' => null,
                'updated_at' => date('Y-m-d H:i:s'),
            ]);
        return $updated === 1;
    }

    /** @return array<int,array> */
    public function list(array $filters, int $page, int $pageSize): array
    {
        $query = Db::table('api_scheduling_task');
        if (!empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (!empty($filters['registration_name'])) {
            $query->where('registration_name', $filters['registration_name']);
        }
        if (!empty($filters['idempotency_key'])) {
            $query->where('idempotency_key', $filters['idempotency_key']);
        }
        $total = (int) (clone $query)->count();
        $rows = $query->orderBy('id', 'desc')
            ->forPage($page, $pageSize)
            ->get();
        return ['total' => $total, 'items' => array_map(static function ($row) {
            return (array) $row;
        }, $rows->toArray())];
    }
}
