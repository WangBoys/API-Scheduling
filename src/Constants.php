<?php

declare(strict_types=1);

namespace AX\ApiScheduling;

final class Constants
{
    /**
     * Version of the last released tag. Release-managed: bump it in the same
     * commit that adds the release tag (see docs/checklists.md C-3), otherwise it
     * silently drifts and any host reading it for debugging gets a wrong answer.
     */
    public const VERSION = '1.0.11';

    public const DEFAULT_TENANT_ID = 'default';

    public const CACHE_TTL = 300; // 5 min

    public const CACHE_PREFIX = 'api_sched:cfg:';

    public const RATE_LIMIT_PREFIX = 'api_sched:rl:';

    public const CONCURRENCY_PREFIX = 'api_sched:cc:';

    public const CIRCUIT_PREFIX = 'api_sched:cb:';

    public const OAUTH_TOKEN_PREFIX = 'api_sched:oauth:';

    public const EXCHANGE = 'third-api-scheduling.exchange';

    // Naming convention for the main task queue. The queue name itself cannot be
    // derived from this constant because Hyperf's consumer annotation requires a
    // literal string (see TaskConsumer); it is kept as documentation/BC surface.
    public const QUEUE_PREFIX = 'third-api-scheduling.queue.';

    public const DLQ_QUEUE = 'third-api-scheduling.dlq';

    // failed-task retry: fixed TTL delay levels (seconds); backoff rounds up to nearest level
    public const DELAY_LEVELS = [1, 5, 30, 300, 3600];

    public const DELAY_ROUTING_PREFIX = 'delay.';

    public const DELAY_QUEUE_PREFIX = 'third-api-scheduling.delay.';

    // dead-letter routing key: expired delayed messages route back to the main task queue
    public const DLX_ROUTING_KEY = 'task';

    // routing key for exhausted tasks routed to the dead-letter queue
    public const DLQ_ROUTING_KEY = 'dlq';

    public const LOG_CHANNEL = 'api-scheduling';

    // task status
    public const TASK_PENDING = 'pending';

    public const TASK_RUNNING = 'running';

    public const TASK_SUCCESS = 'success';

    public const TASK_FAILED = 'failed';

    // 异步任务 running 超时回收阈值（秒）：超过该时间仍为 running 的任务视为
    // stale，由超时扫描重置为 pending 并重投。provider/endpoint 可在 policies
    // 里用 task_stale_timeout_sec 覆盖，缺省取此默认值。
    public const TASK_STALE_TIMEOUT_SEC = 1200;

    // idempotency scope
    public const SCOPE_PROVIDER = 'provider';

    public const SCOPE_ENDPOINT = 'endpoint';

    // max body summary bytes in call log
    public const LOG_SUMMARY_MAX_BYTES = 4096;

    // default call log retention days
    public const LOG_RETENTION_DAYS = 365;

    private function __construct()
    {
    }
}
