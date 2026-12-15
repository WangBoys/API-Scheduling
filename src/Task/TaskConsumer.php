<?php

declare(strict_types=1);

namespace AX\ApiScheduling\Task;

use AX\ApiScheduling\Common\Log;
use Hyperf\Amqp\Annotation\Consumer;
use Hyperf\Amqp\Message\ConsumerMessage;
use Hyperf\Amqp\Message\ConsumerMessageInterface;
use Hyperf\Amqp\Result;
use PhpAmqpLib\Message\AMQPMessage;

/**
 * AMQP consumer. Receives only a task id; the worker re-reads the row from the
 * DB source of truth. Consumer count == configured concurrency (Q37): queues
 * are named per concurrency scope, so the same consumer class handles both.
 *
 * W-06 投池即 ACK：consumeMessage 只做 claim（consumer 线程）→ 投本地协程池
 * → 立即 ACK；不再同步等待 pipeline 执行完。任务终态（success/failed/退避重投）
 * 由池内的 TaskWorker::executeInPool 落库 + 主动 publishDelayed/ DLQ，MQ 的
 * ACK/REQUEUE 只表达"这条消息层"的确认，不承载业务执行结果。
 *
 * @Consumer(exchange="third-api-scheduling.exchange", routingKey="task", queue="third-api-scheduling.queue.task", name="ApiSchedulingTaskConsumer", nums=1)
 */
class TaskConsumer extends ConsumerMessage implements ConsumerMessageInterface
{
    /** @var TaskWorker */
    private $worker;

    public function __construct(TaskWorker $worker)
    {
        $this->worker = $worker;
    }

    public function consumeMessage($data, AMQPMessage $message): string
    {
        $taskId = '';
        if (is_array($data)) {
            $taskId = (string) ($data['task_id'] ?? '');
        } elseif (is_string($data)) {
            $decoded = json_decode($data, true);
            $taskId = (string) ($decoded['task_id'] ?? '');
        }

        if ($taskId === '') {
            // Malformed message: acknowledge so it is not redelivered forever.
            Log::warning('AMQP message missing task_id, dropping');
            return Result::ACK;
        }

        // claim 阶段异常：任务尚未进入执行链，REQUEUE 让 MQ 重投再试（claimById
        // 乐观锁保证重复 claim 只会返回 null，不会产生副作用）。
        try {
            $claimed = $this->worker->claim($taskId);
        } catch (\Throwable $e) {
            Log::error('task consumer claim failed', ['task_id' => $taskId, 'error' => $e->getMessage()]);
            return Result::REQUEUE;
        }

        if ($claimed === null) {
            // 重复/未知消息（claimById 未拿到 pending 任务）：直接 ACK。
            return Result::ACK;
        }

        $snapshot = $claimed['snapshot'];
        if ($snapshot === null) {
            // resolve 失败（配置不存在/禁用）：无 snapshot 算不出池 scope/大小，
            // 不能投池；在 consumer 线程直接落失败（markFailure 走退避/DLQ），
            // 再 ACK。这里只有 DB update + publish，无业务 HTTP 调用，不会阻塞 worker。
            try {
                $this->worker->executeInPool($claimed);
            } catch (\Throwable $e) {
                Log::error('task resolve-failure handling failed', ['task_id' => $taskId, 'error' => $e->getMessage()]);
            }
            return Result::ACK;
        }

        // 投池即 ACK：callable 捕获 $claimed（含 DB 行 + snapshot + context），
        // 忽略 pool 回传的 taskId；业务执行与失败分流全在池内协程完成。
        try {
            TaskExecutionPool::submitFor($snapshot, $taskId, function () use ($claimed): void {
                $this->worker->executeInPool($claimed);
            });
        } catch (\Throwable $e) {
            // 投池本身异常（极罕见）：任务已被 claim 成 running，重投会被
            // claimById 跳过，故不 REQUEUE；靠 W-07 running 超时扫描兜底回收。
            Log::error('task pool submit failed', ['task_id' => $taskId, 'error' => $e->getMessage()]);
        }
        return Result::ACK;
    }
}
