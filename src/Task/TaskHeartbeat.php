<?php

declare(strict_types=1);

namespace AX\ApiScheduling\Task;

use AX\ApiScheduling\Common\Log;
use AX\ApiScheduling\Constants;
use AX\ApiScheduling\Registry\Model\RegistrationSnapshot;
use Hyperf\Utils\Coroutine;
use Swoole\Coroutine\Channel;
use Throwable;

/**
 * W-07 心跳：池内正常执行的任务定期刷新 updated_at，防止被 running 超时扫描误回收。
 *
 * 间隔取 min(60s, 该任务 task_stale_timeout_sec / 3)，显著小于阈值；
 * 任务结束调用 stopper 立即唤醒并退出心跳协程（可中断 sleep，不留孤儿协程）。
 *
 * 心跳只写 updated_at，且 TaskRepository::touchRunning 带 status=running 条件，
 * 任务终态后迟到的心跳不会改动任何行。心跳失败只记日志，绝不影响业务执行。
 */
final class TaskHeartbeat
{
    /** 心跳间隔上限（秒）：默认超时 1200s 时取 60s，为阈值的 1/20。 */
    public const MAX_INTERVAL_SEC = 60;

    private function __construct()
    {
    }

    /**
     * 按任务的超时阈值算心跳间隔；无快照（配置已禁用）时按默认 1200s 算。
     */
    public static function intervalFor(?RegistrationSnapshot $snapshot): int
    {
        $timeout = $snapshot !== null
            ? TaskConfig::staleTimeoutSec($snapshot)
            : Constants::TASK_STALE_TIMEOUT_SEC;
        // 至少 1 秒；最大 60 秒；再取阈值的 1/3 以覆盖自定义的小阈值。
        return max(1, min(self::MAX_INTERVAL_SEC, intdiv($timeout, 3)));
    }

    /**
     * 启动心跳协程，返回 stopper（幂等，调用后心跳协程立即唤醒退出）。
     *
     * @return callable void 无参 stopper
     */
    public static function start(TaskRepository $tasks, string $taskId, int $intervalSec): callable
    {
        $flag = new \stdClass();
        $flag->stop = false;
        $wake = new Channel(1);

        Coroutine::create(function () use ($tasks, $taskId, $intervalSec, $flag, $wake): void {
            while (!$flag->stop) {
                // 可中断等待：stopper push 会立刻唤醒，避免任务结束后还空转 interval 秒。
                $wake->pop($intervalSec);
                if ($flag->stop) {
                    break;
                }
                try {
                    $tasks->touchRunning($taskId);
                } catch (Throwable $e) {
                    // 心跳是旁路，任何异常都不能影响池内业务执行。
                    Log::warning('task heartbeat failed', [
                        'task_id' => $taskId,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        });

        return static function () use ($flag, $wake): void {
            if ($flag->stop) {
                return;
            }
            $flag->stop = true;
            try {
                $wake->push(true);
            } catch (Throwable $e) {
                // 通道满/已关闭都忽略：stop 标志已置，心跳协程下一轮自会退出。
            }
        };
    }
}
