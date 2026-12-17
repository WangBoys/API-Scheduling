<?php

declare(strict_types=1);

namespace AX\ApiScheduling\Task;

use AX\ApiScheduling\Common\Log;
use AX\ApiScheduling\Common\Result;
use Hyperf\Utils\ApplicationContext;

/**
 * 任务终态回调分发器：把已落库的终态结果路由到宿主注册的处理器。
 *
 * 设计边界（为什么这样拆）：
 * - 本类不依赖启动 Hyperf：provider 与 handler 的解析都可由构造参数注入，
 *   默认实现才去碰 ApplicationContext，方便单元测试直接 new。
 * - 回调是旁路：任何解析失败、未匹配、异常都只记日志并 return，
 *   绝不外抛、不重试、不改任务状态，避免宿主回调故障反过来拖垮任务执行。
 */
final class TaskResultDispatcher
{
    /** @var callable function(): ?TaskResultHandlerProviderInterface */
    private $providerResolver;

    /** @var callable function(string $class): object|null */
    private $handlerResolver;

    /**
     * @param callable|null $providerResolver function(): ?TaskResultHandlerProviderInterface；null 走容器默认解析
     * @param callable|null $handlerResolver  function(string $class): object 处理器实例；null 走容器 make
     */
    public function __construct(?callable $providerResolver = null, ?callable $handlerResolver = null)
    {
        // 默认 provider 解析：容器里没有绑定或根本拿不到容器时统一降级为 null，
        // 由 dispatch() 记 warning 后跳过——「没绑定」等价于「不回调」，不是错误。
        $this->providerResolver = $providerResolver ?? static function (): ?TaskResultHandlerProviderInterface {
            try {
                $container = ApplicationContext::getContainer();
                if ($container->has(TaskResultHandlerProviderInterface::class)) {
                    $provider = $container->get(TaskResultHandlerProviderInterface::class);

                    return $provider instanceof TaskResultHandlerProviderInterface ? $provider : null;
                }
            } catch (\Throwable $e) {
                // 无容器/无绑定/容器解析异常都视作未绑定，不在解析阶段外抛。
                return null;
            }

            return null;
        };

        // 默认处理器解析：用容器 make() 实例化宿主处理器类；
        // 无容器、容器不支持 make、类不存在或依赖解析失败都降级为 null。
        $this->handlerResolver = $handlerResolver ?? static function (string $class) {
            try {
                $container = ApplicationContext::getContainer();
                if (method_exists($container, 'make')) {
                    return $container->make($class);
                }
            } catch (\Throwable $e) {
                return null;
            }

            return null;
        };
    }

    /**
     * 路由并调用终态回调处理器；任何失败都在内部消化（只记日志）。
     *
     * 解析优先级（冻结契约，逐级回退、命中即停）：
     * 1. handler_key 非空 → handlers()[handler_key]
     * 2. registration_name → defaults() 精确匹配
     * 3. registration_name 含 '/' → 以第一个 '/' 前的 provider 段查 defaults()['provider/*']
     * 4. 全部未命中 → 只落库不回调
     *
     * @param array $task 任务表行（含 id/registration_name/handler_key 等）
     * @param Result $result 已经落库的终态执行结果
     */
    public function dispatch(array $task, Result $result): void
    {
        $taskId = (string) ($task['id'] ?? '');
        $handlerKey = (string) ($task['handler_key'] ?? '');
        $registrationName = (string) ($task['registration_name'] ?? '');

        try {
            $provider = ($this->providerResolver)();
        } catch (\Throwable $e) {
            // 注入的 resolver 也可能抛异常，这里同样兜住，保证回调旁路不影响主流程。
            Log::error('task result provider resolution failed', [
                'task_id' => $taskId,
                'error' => $e->getMessage(),
            ]);

            return;
        }

        if ($provider === null) {
            Log::warning('task result callback skipped: no provider bound', ['task_id' => $taskId]);

            return;
        }

        if (!$provider instanceof TaskResultHandlerProviderInterface) {
            // 绑定返回了非契约对象：属于宿主接线错误，记录后跳过，不抛出类型错误。
            Log::error('task result provider invalid', [
                'task_id' => $taskId,
                'error' => 'provider does not implement TaskResultHandlerProviderInterface',
            ]);

            return;
        }

        // provider 的 handlers()/defaults() 是宿主代码，可能抛异常；
        // 任何一步抛错都必须收口为「只落库不回调」，不能中断任务状态机。
        try {
            $class = null;

            if ($handlerKey !== '') {
                $handlers = $provider->handlers();
                if (isset($handlers[$handlerKey]) && is_string($handlers[$handlerKey]) && $handlers[$handlerKey] !== '') {
                    $class = $handlers[$handlerKey];
                }
            }

            if ($class === null) {
                $defaults = $provider->defaults();

                if ($registrationName !== '' && isset($defaults[$registrationName]) && is_string($defaults[$registrationName]) && $defaults[$registrationName] !== '') {
                    $class = $defaults[$registrationName];
                } elseif (strpos($registrationName, '/') !== false) {
                    // 只取第一个 '/' 之前的段作为 provider 前缀：registration_name 形如 "provider/action"。
                    $prefix = substr($registrationName, 0, (int) strpos($registrationName, '/'));
                    $wildcardKey = $prefix . '/*';
                    if ($prefix !== '' && isset($defaults[$wildcardKey]) && is_string($defaults[$wildcardKey]) && $defaults[$wildcardKey] !== '') {
                        $class = $defaults[$wildcardKey];
                    }
                }
            }
        } catch (\Throwable $e) {
            Log::error('task result handler lookup failed', [
                'task_id' => $taskId,
                'handler_key' => $handlerKey,
                'registration_name' => $registrationName,
                'error' => $e->getMessage(),
            ]);

            return;
        }

        if ($class === null || $class === '') {
            // 未匹配不是错误：只落库不回调，记录匹配键便于宿主排查映射是否漏配。
            Log::warning('no result handler matched, store only', [
                'task_id' => $taskId,
                'handler_key' => $handlerKey,
                'registration_name' => $registrationName,
            ]);

            return;
        }

        try {
            $handler = ($this->handlerResolver)($class);
        } catch (\Throwable $e) {
            Log::error('task result handler resolution failed', [
                'task_id' => $taskId,
                'handler_key' => $handlerKey,
                'registration_name' => $registrationName,
                'handler_class' => $class,
                'error' => $e->getMessage(),
            ]);

            return;
        }

        if (!is_object($handler) || !$handler instanceof TaskResultHandlerInterface) {
            // 实例化失败或宿主配置了未实现契约的类：属于接线错误，不调用、不外抛。
            Log::warning('task result handler unavailable or invalid', [
                'task_id' => $taskId,
                'handler_key' => $handlerKey,
                'registration_name' => $registrationName,
                'handler_class' => $class,
            ]);

            return;
        }

        try {
            $taskResult = TaskResult::fromTaskRow($task, $result);
            $handler->handle($taskResult);
        } catch (\Throwable $e) {
            // 宿主处理器异常：只记 error，不重试、不回滚、不改任务状态。
            Log::error('task result handler failed', [
                'task_id' => $taskId,
                'handler_key' => $handlerKey,
                'registration_name' => $registrationName,
                'handler_class' => $class,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
