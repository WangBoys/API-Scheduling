<?php

declare(strict_types=1);

namespace AX\ApiScheduling\Task;

use AX\ApiScheduling\Client\CallContext;
use AX\ApiScheduling\Client\OutboundPipeline;
use AX\ApiScheduling\Common\ErrorCode;
use AX\ApiScheduling\Common\Log;
use AX\ApiScheduling\Common\Result;
use AX\ApiScheduling\Constants;
use AX\ApiScheduling\Registry\RegistryInterface;

/**
 * Executes one claimed task through the shared outbound pipeline.
 *
 * W-04 拆分（consumer 线程 / 池内两条路径）：
 *   - claim($taskId)：只在 consumer 线程跑——DB claimById 置 running、resolve
 *     快照、构造 CallContext；仍不信任 MQ payload，只拿 task id 回源；
 *   - executeInPool($claimed)：设计为由 TaskExecutionPool 在池内调用——跑
 *     pipeline->execute 并把 result 落库（succeed / 失败分流）。
 *
 * handle($taskId) 保留为同步兼容入口（W-06 之前 TaskConsumer 仍调它）：
 * 先 claim 再同步 executeInPool，不在池内跑。W-06 会把 TaskConsumer 改成
 * claim → TaskExecutionPool::submitFor(snapshot, callable) → 立即 ACK。
 *
 * $claimed 是关联数组：
 *   ['task' => array DB 行, 'context' => CallContext|null, 'snapshot' => RegistrationSnapshot|null]
 *   context/snapshot 为 null 表示 resolve 失败（配置不存在/禁用），此时只落失败、
 *   不投池（池需要 snapshot 算 scope/大小）。
 */
class TaskWorker
{
    /** @var TaskRepository */
    private $tasks;

    /** @var RegistryInterface */
    private $registry;

    /** @var OutboundPipeline */
    private $pipeline;

    /** @var TaskDispatcherInterface */
    private $dispatcher;

    /** @var TaskResultDispatcher|null 终态回调分发器；可为 null（未接线时只落库不回调） */
    private $resultDispatcher;

    public function __construct(
        TaskRepository $tasks,
        RegistryInterface $registry,
        OutboundPipeline $pipeline,
        TaskDispatcherInterface $dispatcher,
        ?TaskResultDispatcher $resultDispatcher = null
    ) {
        $this->tasks = $tasks;
        $this->registry = $registry;
        $this->pipeline = $pipeline;
        $this->dispatcher = $dispatcher;
        $this->resultDispatcher = $resultDispatcher;
    }

    /**
     * 兼容入口：consumer 线程同步跑完整条链（W-06 之前使用）。
     *
     * @return bool claimById 跳过重复消息时 true；executeInPool 的成功/失败结果
     */
    public function handle(string $taskId): bool
    {
        $claimed = $this->claim($taskId);
        if ($claimed === null) {
            // already claimed/running/success, or unknown: skip duplicate message
            return true;
        }
        return $this->executeInPool($claimed);
    }

    /**
     * consumer 线程：只拿 task id 回源 DB，置 running 并准备池内执行所需上下文。
     *
     * @return array|null null 表示 claimById 未拿到任务（重复/未知），跳过
     */
    public function claim(string $taskId): ?array
    {
        $task = $this->tasks->claimById($taskId);
        if (!$task) {
            return null;
        }

        $snapshot = $this->registry->resolve((string) $task['registration_name']);
        if (!$snapshot) {
            // 配置不存在/禁用：无法构造 CallContext，也不投池；由池内入口统一落失败。
            return [
                'task' => $task,
                'context' => null,
                'snapshot' => null,
            ];
        }

        $context = new CallContext(
            $snapshot,
            (string) ($task['trace_id'] ?? ''),
            false, // async task: background priority, shared pool only
            (array) $task['payload'],
            $taskId
        );

        return [
            'task' => $task,
            'context' => $context,
            'snapshot' => $snapshot,
        ];
    }

    /**
     * 池内执行：跑 pipeline->execute 并把结果落到任务事实源。
     *
     * 由 TaskExecutionPool 的 callable 调用（W-06 起），失败分流仍在这里做；
     * W-05 会在本方法内细化"业务失败直接 failed + 详细原因"的分类。
     *
     * @param array $claimed claim() 的返回值
     * @return bool 成功 true；失败（含 resolve 失败）false
     */
    public function executeInPool(array $claimed): bool
    {
        $task = $claimed['task'];
        $context = $claimed['context'];
        if ($context === null) {
            // resolve 失败时没有 pipeline Result：构造失败 Result 统一走 markFailure，
            // 让落库（失败/退避）与终态回调共用同一条路径，避免两套分支行为漂移。
            $result = Result::fail(
                ErrorCode::CONFIG_NOT_FOUND,
                'registration not found or disabled',
                (string) ($task['trace_id'] ?? ''),
                ['registration' => (string) ($task['registration_name'] ?? '')]
            );
            $this->markFailure($task, $result);
            return false;
        }

        // W-07：池内正常执行的任务开心跳刷新 updated_at，避免被 running 超时
        // 扫描误回收；无论成功/失败/异常，finally 都停掉心跳协程。
        $snapshot = $claimed['snapshot'] ?? null;
        $interval = TaskHeartbeat::intervalFor($snapshot);
        $stopHeartbeat = TaskHeartbeat::start($this->tasks, (string) $task['id'], $interval);
        try {
            $result = $this->pipeline->execute($context);
        } finally {
            $stopHeartbeat();
        }
        if ($result->isSuccess()) {
            // 先落库（含 result_json 持久化），再回调：回调读到的任务行必已是终态，
            // 且回调异常不影响任务事实源。
            $this->tasks->succeed((string) $task['id'], $this->encodeResult($result));
            $this->dispatchResult($task, $result);
            return true;
        }

        // W-05 分流：业务失败（4xx）确定性错误，直接 failed + 详细原因，
        // 不重试、不重投 MQ；调用类失败才走现有退避/DLQ 链。
        if (TaskFailureDetail::isBusinessFailure($result)) {
            $detail = TaskFailureDetail::build($result);
            $this->tasks->failBusiness((string) $task['id'], $detail, $this->encodeResult($result));
            Log::warning('task business failure, marked failed without retry', [
                'task_id' => $task['id'],
                'detail' => $detail,
            ]);
            // 业务失败直接终态，属于终态回调范围。
            $this->dispatchResult($task, $result);
            return false;
        }

        $this->markFailure($task, $result);
        return false;
    }

    /**
     * 落库失败结果；仅当 fail() 判定已进入终态时才回调，
     * 排队退避中的中间态不回调（宿主只关心终态）。
     *
     * @param array $task
     */
    private function markFailure(array $task, Result $result): void
    {
        $error = $result->getMessage() . ' (code ' . $result->getCode() . ')';
        $resultJson = $this->encodeResult($result);
        $outcome = $this->tasks->fail(
            (string) $task['id'],
            (int) ($task['retry_count'] ?? 0),
            (int) ($task['max_retry'] ?? 3),
            $error,
            $resultJson
        );
        if ($outcome['status'] === Constants::TASK_FAILED) {
            Log::warning('task exhausted retries, routed to DLQ', [
                'task_id' => $task['id'],
                'error' => $error,
            ]);
            $this->dispatcher->publishDeadLetter((string) $task['id'], ['error' => $error]);
            $this->dispatchResult($task, $result);
            return;
        }
        // Retry scheduled: wake it via a DLX fixed-TTL delay queue.
        $this->dispatcher->publishDelayed((string) $task['id'], (int) $outcome['delay']);
    }

    /**
     * 把 Result 序列化为 result_json 字符串；编码失败或非法 UTF-8 返回 null，
     * 由仓储层存 null，不让编码问题阻断任务落库。
     */
    private function encodeResult(Result $result): ?string
    {
        $json = json_encode(
            $result->toArray(),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );

        return is_string($json) ? $json : null;
    }

    /**
     * 终态回调入口：未注入 dispatcher 时静默跳过（兼容既有实例化/测试）；
     * 再兜一层 Throwable，确保回调任何意外都不影响任务执行结果。
     */
    private function dispatchResult(array $task, Result $result): void
    {
        if ($this->resultDispatcher === null) {
            return;
        }

        try {
            $this->resultDispatcher->dispatch($task, $result);
        } catch (\Throwable $e) {
            Log::error('task result dispatch failed unexpectedly', [
                'task_id' => $task['id'] ?? '',
                'error' => $e->getMessage(),
            ]);
        }
    }
}
