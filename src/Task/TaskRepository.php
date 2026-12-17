<?php

declare(strict_types=1);

namespace AX\ApiScheduling\Task;

use AX\ApiScheduling\Common\ApiException;
use AX\ApiScheduling\Constants;
use Hyperf\DbConnection\Db;

/**
 * Task table is the source of truth. MQ messages carry only taskId; workers
 * re-read the row and claim it with an optimistic pending->running update.
 */
class TaskRepository
{
    /**
     * last_error 安全上限（字符数）：TEXT 列可存约 64KB，这里保守取 60000，
     * 既容纳完整详细原因 JSON，又防止单条异常超长写爆列。
     */
    private const LAST_ERROR_MAX_CHARS = 60000;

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
     *                    priority, next_execute_at, max_retry, trace_id,
     *                    handler_key, context_json
     */
    public function create(array $data): string
    {
        $now = date('Y-m-d H:i:s');
        // handler_key 标识结果回调处理器；context_json 保存回调上下文（上层通常已编码为 JSON 字符串）。
        // 兼容直接传数组的调用方：非字符串且非 null 时在此编码；空字符串原样写入，避免被误转为 "[]" 或 null。
        $contextJson = $data['context_json'] ?? null;
        if ($contextJson !== null && !is_string($contextJson)) {
            $encoded = json_encode($contextJson, JSON_UNESCAPED_UNICODE);
            if ($encoded === false) {
                // 上层传入不可编码的值（如非法 UTF-8）时不让整条任务创建失败：降级为 null 并记 warning。
                error_log('TaskRepository::create context_json encode failed: ' . json_last_error_msg());
                $encoded = null;
            }
            $contextJson = $encoded;
        }
        return (string) Db::table('api_scheduling_task')->insertGetId([
            'tenant_id' => $data['tenant_id'] ?? Constants::DEFAULT_TENANT_ID,
            'registration_name' => $data['registration_name'] ?? '',
            'provider_name' => $data['provider_name'] ?? '',
            'endpoint_id' => (int) ($data['endpoint_id'] ?? 0),
            'idempotency_key' => (string) ($data['idempotency_key'] ?? ''),
            'handler_key' => (string) ($data['handler_key'] ?? ''),
            'context_json' => $contextJson,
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

    /**
     * 置终态为成功并落 result_json：成功响应的完整 JSON 原文。
     * 终态回调统一从库里读取该列，保证跨机部署下回调进程与执行进程看到同一份结果。
     */
    public function succeed(string $id, ?string $resultJson = null): void
    {
        Db::table('api_scheduling_task')->where('id', $id)->update([
            'status' => Constants::TASK_SUCCESS,
            'last_error' => null,
            'result_json' => $resultJson,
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
     * @param string|null $resultJson 失败时归一的 Result JSON，落库供终态回调跨机读取；
     *                                重试分支同样写入，终态以最后一次执行为准。
     */
    public function fail(string $id, int $retryCount, int $maxRetry, string $error, ?string $resultJson = null): array
    {
        $now = time();
        if ($retryCount >= $maxRetry) {
            Db::table('api_scheduling_task')->where('id', $id)->update([
                'status' => Constants::TASK_FAILED,
                'retry_count' => $retryCount,
                // W-02 已把 last_error 扩为 TEXT；旧 500 字符截断会让业务失败的
                // 详细原因（code/message/status/响应摘要）再次被截掉，放宽到安全上限。
                'last_error' => mb_substr($error, 0, self::LAST_ERROR_MAX_CHARS),
                'result_json' => $resultJson,
                'updated_at' => date('Y-m-d H:i:s', $now),
            ]);
            return ['status' => Constants::TASK_FAILED, 'delay' => 0];
        }
        $delay = min(3600, 2 ** $retryCount); // seconds, exponential
        Db::table('api_scheduling_task')->where('id', $id)->update([
            'status' => Constants::TASK_PENDING,
            'retry_count' => $retryCount + 1,
            'next_execute_at' => date('Y-m-d H:i:s', $now + $delay),
            'last_error' => mb_substr($error, 0, self::LAST_ERROR_MAX_CHARS),
            'result_json' => $resultJson,
            'updated_at' => date('Y-m-d H:i:s', $now),
        ]);
        return ['status' => Constants::TASK_PENDING, 'delay' => $delay];
    }

    /**
     * 业务失败（4xx / 权力失败）：直接落 failed + 详细原因，不重试、不退避、不重投 MQ。
     *
     * 与 fail() 的区别：fail() 是"调用类失败"的退避链（可能还在 retry_count < max
     * 时置回 pending）；业务失败是确定性错误，重试无意义，因此一次性置终态。
     * 调用方据此**不要**再 publishDelayed/publishDeadLetter。
     *
     * @param string|null $resultJson 失败时归一的 Result JSON，落库供终态回调跨机读取。
     */
    public function failBusiness(string $id, string $detail, ?string $resultJson = null): void
    {
        Db::table('api_scheduling_task')->where('id', $id)->update([
            'status' => Constants::TASK_FAILED,
            'last_error' => mb_substr($detail, 0, self::LAST_ERROR_MAX_CHARS),
            'result_json' => $resultJson,
            'updated_at' => date('Y-m-d H:i:s'),
        ]);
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

    /**
     * W-07：列出运行中的任务，最旧的优先（超时扫描用）。
     *
     * @return array<int, array> 每行含 id / registration_name / updated_at 等
     */
    public function listRunning(int $limit = 500): array
    {
        $rows = Db::table('api_scheduling_task')
            ->where('status', Constants::TASK_RUNNING)
            ->orderBy('updated_at', 'asc')
            ->limit(max(1, $limit))
            ->get();
        return array_map(static function ($row) {
            return (array) $row;
        }, $rows->toArray());
    }

    /**
     * W-07：池内任务 heartbeat——只更新 updated_at，不动 status。
     *
     * 带 WHERE status=running，保证任务已 succeed/fail 后迟到的 heartbeat
     * 不会把终态行的 updated_at 改掉（也就不会干扰任何终态语义）。
     */
    public function touchRunning(string $id): bool
    {
        $updated = Db::table('api_scheduling_task')
            ->where('id', $id)
            ->where('status', Constants::TASK_RUNNING)
            ->update(['updated_at' => date('Y-m-d H:i:s')]);
        return $updated >= 1;
    }

    /**
     * W-07：把超时 running 任务原子重置为 pending（CAS）。
     *
     * 三个 WHERE 条件缺一不可：
     *   - status=running：任务可能已被池内正常完成，不能覆盖；
     *   - updated_at=扫描读到的旧值：期间 heartbeat 若刚刷新过，说明任务还活着，
     *     本次回收必须放弃，避免误杀正在跑的任务。
     * 返回 true 才允许调用方 republish（DB 没改就不投消息，防止重复执行）。
     */
    public function resetStaleToPending(string $id, string $expectedUpdatedAt): bool
    {
        $updated = Db::table('api_scheduling_task')
            ->where('id', $id)
            ->where('status', Constants::TASK_RUNNING)
            ->where('updated_at', $expectedUpdatedAt)
            ->update([
                'status' => Constants::TASK_PENDING,
                'last_error' => 'reclaimed: running task stale timeout',
                'updated_at' => date('Y-m-d H:i:s'),
            ]);
        return $updated === 1;
    }

    /** @return array{total: int, items: array<int, array>} */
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
