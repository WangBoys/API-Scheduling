<?php

declare(strict_types=1);

namespace AX\ApiScheduling\Task;

/**
 * 异步任务终态回调处理器契约：实现类在宿主侧，由 SDK 在任务终态落库后调用。
 */
interface TaskResultHandlerInterface
{
    /** 任务进入终态时由 SDK 回调；实现类在宿主侧，异常由宿主自行负责。 */
    public function handle(TaskResult $result): void;
}
