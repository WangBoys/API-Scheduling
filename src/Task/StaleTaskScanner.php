<?php

declare(strict_types=1);

namespace AX\ApiScheduling\Task;

use AX\ApiScheduling\Common\Log;
use AX\ApiScheduling\Constants;
use AX\ApiScheduling\Registry\RegistryInterface;

/**
 * W-07 running 超时扫描与重投（纯 service，宿主注入定时调用）。
 *
 * 逻辑：扫 status=running 且 updated_at < now - task_stale_timeout_sec 的任务，
 * CAS 重置为 pending 并重新 publish 到主队列。池内正常执行的任务由 TaskHeartbeat
 * 持续刷新 updated_at，不会被误回收。
 *
 * 超时阈值口径（W-01）：优先读该任务 registration_name 对应 endpoint 的
 * task_stale_timeout_sec（endpoint 覆盖 provider），读不到配置时用默认
 * Constants::TASK_STALE_TIMEOUT_SEC(1200)。这样 provider/endpoint 级自定义超时
 * 对扫描同样生效；配置已删除/禁用时回落到默认值，不卡住回收。
 *
 * 接入方式：宿主在 config/autoload/crontab.php 加一条 callback=
 * [AX\ApiScheduling\Task\StaleTaskScanner::class, 'scan']，rule 设为每分钟执行
 * （cron 表达式见交付说明；此处不内联星斜杠序列以免提前闭合本注释块）。
 */
class StaleTaskScanner
{
    /** @var TaskRepository */
    private $tasks;

    /** @var TaskDispatcherInterface */
    private $dispatcher;

    /** @var RegistryInterface */
    private $registry;

    /** @var int 单次扫描最多处理多少条，防止一次扫爆 */
    private $batchLimit;

    public function __construct(
        TaskRepository $tasks,
        TaskDispatcherInterface $dispatcher,
        RegistryInterface $registry,
        int $batchLimit = 500
    ) {
        $this->tasks = $tasks;
        $this->dispatcher = $dispatcher;
        $this->registry = $registry;
        $this->batchLimit = max(1, $batchLimit);
    }

    /**
     * 扫描一次，返回统计：{'scanned': int, 'reclaimed': int, 'skipped': int}。
     *
     * @return array{scanned: int, reclaimed: int, skipped: int}
     */
    public function scan(): array
    {
        $stats = ['scanned' => 0, 'reclaimed' => 0, 'skipped' => 0];
        $running = $this->tasks->listRunning($this->batchLimit);
        $stats['scanned'] = count($running);

        foreach ($running as $row) {
            $id = (string) ($row['id'] ?? '');
            $updatedAt = (string) ($row['updated_at'] ?? '');
            if ($id === '' || $updatedAt === '') {
                $stats['skipped']++;
                continue;
            }
            $updatedTs = strtotime($updatedAt);
            if ($updatedTs === false) {
                Log::warning('stale scan: bad updated_at, skip', ['task_id' => $id, 'updated_at' => $updatedAt]);
                $stats['skipped']++;
                continue;
            }

            $timeout = $this->timeoutFor((string) ($row['registration_name'] ?? ''));
            if (time() - $updatedTs < $timeout) {
                // 未超时（或心跳刚刷新过），不动。
                $stats['skipped']++;
                continue;
            }

            // CAS：只有任务仍为 running 且 updated_at 仍是扫描读到的值时才重置。
            // 期间心跳刷新过 → 更新失败 → 本次放弃，不重投，避免误杀在跑任务。
            if (!$this->tasks->resetStaleToPending($id, $updatedAt)) {
                $stats['skipped']++;
                continue;
            }

            try {
                $this->dispatcher->publish($id);
                $stats['reclaimed']++;
            } catch (\Throwable $e) {
                // DB 已重置 pending：即使 publish 失败也交给宿主 MQ 重试/告警，
                // 这里只记日志，避免异常中断整批扫描。
                Log::error('stale scan republish failed', [
                    'task_id' => $id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $stats;
    }

    /**
     * 读任务的超时阈值：resolve 快照（endpoint 优先）→ 默认 1200。
     * 配置已删除/禁用的任务用默认值，保证仍可被回收。
     */
    private function timeoutFor(string $registrationName): int
    {
        if ($registrationName === '') {
            return Constants::TASK_STALE_TIMEOUT_SEC;
        }
        $snapshot = $this->registry->resolve($registrationName);
        if ($snapshot !== null) {
            return TaskConfig::staleTimeoutSec($snapshot);
        }
        return Constants::TASK_STALE_TIMEOUT_SEC;
    }
}
