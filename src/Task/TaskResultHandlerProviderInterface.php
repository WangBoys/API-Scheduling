<?php

declare(strict_types=1);

namespace AX\ApiScheduling\Task;

/**
 * 宿主侧处理器映射提供者契约：由宿主绑定到容器，供调度层解析终态回调处理器。
 *
 * 解析优先级（已冻结，逐级回退，命中即停）：
 * 1. handler_key → handlers() 映射（调用方 enqueue 时显式指定业务场景）；
 * 2. registration_name → defaults() 精确匹配（端点默认处理器）；
 * 3. provider/* 通配 → defaults() 中以 provider 段开头的通配兜底；
 * 4. 全部未命中 → 只落库不回调（记 warning，不阻断任务执行）。
 */
interface TaskResultHandlerProviderInterface
{
    /** handler_key => 处理器类名；调用方 enqueue 时显式指定业务场景时的映射 */
    public function handlers(): array;

    /** registration_name => 处理器类名；端点默认处理器，支持 'provider/*' 通配兜底 */
    public function defaults(): array;
}
