<?php

declare(strict_types=1);

namespace AX\ApiScheduling\Task;

use AX\ApiScheduling\Client\ConcurrencyLimiter;
use AX\ApiScheduling\Common\Log;
use AX\ApiScheduling\Registry\Model\RegistrationSnapshot;
use Hyperf\Utils\Coroutine;
use Swoole\Coroutine\Channel;
use Throwable;

/**
 * 进程内协程池：consumer 把任务投进来立即 ACK，真正的业务执行在独立协程里跑。
 *
 * 设计要点（W-03，captain 确认的隔离口径）：
 *   - 池实例按 snapshot 的 scope key 隔离，与 ConcurrencyLimiter::scopeKey 同一函数：
 *     concurrency_scope=provider（默认）→ provider 名；=endpoint → provider/endpoint。
 *     不能只按 provider 名隔离，否则 endpoint 粒度配置会串额度；
 *   - submit() 接受 W-04 claim 阶段 resolve 出的 RegistrationSnapshot，池大小
 *     = TaskConfig::poolSize(snapshot) = concurrency_total - concurrency_reserved。
 *     每次提交现读配置（Q4=A），配置变更对"下一任务"立即生效，不重启服务；
 *   - 并发上限用整型计数 + Channel 交接：Swoole 协程单线程协作调度，计数器的
 *     "判断 + 自增"之间没有 yield 点，等价于原子操作；排队者阻塞在 Channel::pop()
 *     上（协程让出，不阻塞 worker 线程），有槽时由释放者 push 唤醒并把槽位预留给它；
 *   - 任务抛异常只记日志、不影响其他任务，也不回抛给 consumer（投池即 ACK）。
 *
 * 本类只管"本地并发闸门 + 触发 callable"，不替代 Redis 分布式并发控制
 * （ConcurrencyLimiter 仍由 OutboundPipeline 在真实调用前执行），失败分流由 W-05
 * 在 callable 内部处理。
 */
class TaskExecutionPool
{
    /**
     * @var array<string, self> scope key => pool instance
     */
    private static $pools = [];

    /**
     * @var string
     */
    private $scope;

    /**
     * 当前生效的池大小（每次 submit 从配置重算）。
     *
     * @var int
     */
    private $currentSize = 1;

    /**
     * 已占槽的任务数（含已唤醒但尚未真正开跑的协程）。
     *
     * @var int
     */
    private $running = 0;

    /**
     * 等待槽位的协程队列，元素为 ['task_id' => string, 'wake' => Channel, 'job' => callable]。
     *
     * @var array
     */
    private $waiters = [];

    /**
     * @var array<string, string> 已准入的 taskId 标记（去重交给 DB claim，池不做幂等）
     */
    private $active = [];

    private function __construct(string $scope)
    {
        $this->scope = $scope;
    }

    /**
     * 取某 scope 的进程内池；scope 口径与 Redis 全局并发槽完全一致。
     */
    public static function forSnapshot(RegistrationSnapshot $snapshot): self
    {
        $scope = ConcurrencyLimiter::scopeKey($snapshot);
        if (!isset(self::$pools[$scope])) {
            self::$pools[$scope] = new self($scope);
        }
        return self::$pools[$scope];
    }

    /**
     * W-04 推荐调用入口：submitFor(snapshot, taskId, callable)。
     */
    public static function submitFor(RegistrationSnapshot $snapshot, string $taskId, callable $job): void
    {
        self::forSnapshot($snapshot)->submit($taskId, $job, $snapshot);
    }

    /**
     * 投池并立即返回；真正的执行在独立协程里完成。
     *
     * snapshot 为空时沿用该池当前大小（仅供无快照的兼容调用，不推荐）。
     */
    public function submit(string $taskId, callable $job, ?RegistrationSnapshot $snapshot = null): void
    {
        $size = $snapshot !== null ? TaskConfig::poolSize($snapshot) : $this->currentSize;
        $this->applySize(max(1, $size));

        // 快速路径：有空闲槽。"判断 + running++" 之间没有 yield，协程内原子。
        if ($this->running < $this->currentSize) {
            $this->running++;
            Coroutine::create(function () use ($taskId, $job): void {
                $this->run($taskId, $job);
            });
            return;
        }

        // 慢路径：不丢任务，排在 Channel 上等槽；pop() 让出当前协程，不阻塞 worker。
        $wake = new Channel(1);
        $this->waiters[] = ['task_id' => $taskId, 'wake' => $wake, 'job' => $job];
        Coroutine::create(function () use ($wake, $taskId, $job): void {
            $wake->pop(); // 由 releaseSlot()/applySize() 唤醒；槽位已在唤醒侧预留
            $this->run($taskId, $job);
        });
    }

    /**
     * 当前池状态（供观测/单测）。
     */
    public function stats(): array
    {
        return [
            'scope' => $this->scope,
            'size' => $this->currentSize,
            'running' => $this->running,
            'queued' => count($this->waiters),
            'active' => array_values($this->active),
        ];
    }

    /**
     * 仅供单测/宿主清理进程内缓存；运行期不要调用。
     */
    public static function reset(): void
    {
        self::$pools = [];
    }

    /**
     * 动态生效：配置变大时立刻唤醒排队者；变小不杀在跑任务，
     * 而是让后续 submit 因 running >= size 自动排队，直到在跑数降下来。
     */
    private function applySize(int $size): void
    {
        $this->currentSize = $size;
        while ($this->waiters !== [] && $this->running < $size) {
            $next = array_shift($this->waiters);
            $this->running++; // 先把槽预留给被唤醒者，避免连续唤醒导致超额
            $next['wake']->push(true);
        }
    }

    private function run(string $taskId, callable $job): void
    {
        try {
            $this->active[$taskId] = $taskId;
            $job($taskId);
        } catch (Throwable $e) {
            Log::warning('task execution pool job failed', [
                'scope' => $this->scope,
                'task_id' => $taskId,
                'error' => $e->getMessage(),
            ]);
        } finally {
            unset($this->active[$taskId]);
            $this->releaseSlot();
        }
    }

    private function releaseSlot(): void
    {
        $this->running--;
        if ($this->waiters !== [] && $this->running < $this->currentSize) {
            $next = array_shift($this->waiters);
            $this->running++; // 直接把刚释放的槽交给队首，running 净不变
            $next['wake']->push(true);
        }
    }
}
