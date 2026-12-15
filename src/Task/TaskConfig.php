<?php

declare(strict_types=1);

namespace AX\ApiScheduling\Task;

use AX\ApiScheduling\Constants;
use AX\ApiScheduling\Registry\Model\RegistrationSnapshot;

/**
 * 异步任务并发/超时的配置读取入口（纯函数，无副作用、不依赖容器）。
 *
 * W-01 只定义"取什么值"，不改任何现有执行流程：
 *   - 本地协程池大小 = 共享并发额度 = concurrency_total - concurrency_reserved，
 *     边界口径与 ConcurrencyLimiter::acquire() 的 $shared 完全一致
 *     （总额度至少 1，保留额度钳制到 [0, total-1]，保证至少留 1 个共享位）；
 *   - running 任务超时阈值 = policies.task_stale_timeout_sec，缺省 1200 秒。
 *
 * 后续任务（W-03 池、W-07 超时扫描）从这里取值，避免各自硬编码口径造成漂移。
 */
final class TaskConfig
{
    private const KEY_TOTAL = 'concurrency_total';

    private const KEY_RESERVED = 'concurrency_reserved';

    private const KEY_STALE_TIMEOUT = 'task_stale_timeout_sec';

    private function __construct()
    {
    }

    /**
     * 本地协程池大小 = 共享并发额度（concurrency_total - concurrency_reserved）。
     *
     * 与 ConcurrencyLimiter 的共享额度同口径：总额度至少 1，保留额度钳制到
     * [0, total-1]，因此池大小至少为 1，不会把总额度全留给同步请求。
     */
    public static function poolSize(RegistrationSnapshot $snapshot): int
    {
        $total = max(1, (int) $snapshot->policy(self::KEY_TOTAL, 1));
        $reserved = max(0, min($total - 1, (int) $snapshot->policy(self::KEY_RESERVED, 0)));
        return $total - $reserved;
    }

    /**
     * running 任务超时阈值（秒）：从快照读取，endpoint 可覆盖 provider，缺省 1200。
     */
    public static function staleTimeoutSec(RegistrationSnapshot $snapshot): int
    {
        return self::normalizeStaleTimeout($snapshot->policy(self::KEY_STALE_TIMEOUT, null));
    }

    /**
     * 从一组 policies 读取超时阈值（供无快照场景，如 W-07 按 provider 配置扫描）。
     *
     * @param array $policies
     */
    public static function staleTimeoutSecFrom(array $policies): int
    {
        return self::normalizeStaleTimeout($policies[self::KEY_STALE_TIMEOUT] ?? null);
    }

    /**
     * @param mixed $value
     */
    private static function normalizeStaleTimeout($value): int
    {
        if ($value === null) {
            return Constants::TASK_STALE_TIMEOUT_SEC;
        }
        // 至少 1 秒：0/负数会让所有 running 任务被立刻回收，属危险配置。
        return max(1, (int) $value);
    }
}
