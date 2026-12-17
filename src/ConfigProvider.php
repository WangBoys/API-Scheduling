<?php

declare(strict_types=1);

namespace AX\ApiScheduling;

use AX\ApiScheduling\Client\ApiClient;
use AX\ApiScheduling\Client\ApiClientInterface;
use AX\ApiScheduling\Client\Auth\AuthInterface;
use AX\ApiScheduling\Client\Auth\AuthManager;
use AX\ApiScheduling\Client\ConcurrencyLimiter;
use AX\ApiScheduling\Client\ConcurrencyLimiterInterface;
use AX\ApiScheduling\Common\MetricsInterface;
use AX\ApiScheduling\Common\NullMetrics;
use AX\ApiScheduling\Registry\Registry;
use AX\ApiScheduling\Registry\RegistryInterface;
use AX\ApiScheduling\Task\RabbitTaskDispatcher;
use AX\ApiScheduling\Task\TaskDispatcherInterface;

class ConfigProvider
{
    public function __invoke(): array
    {
        return [
            'dependencies' => [
                ApiClientInterface::class => ApiClient::class,
                AuthInterface::class => AuthManager::class,
                RegistryInterface::class => Registry::class,
                TaskDispatcherInterface::class => RabbitTaskDispatcher::class,
                ConcurrencyLimiterInterface::class => ConcurrencyLimiter::class,
                MetricsInterface::class => NullMetrics::class,
            ],
            'annotations' => [
                'scan' => [
                    'paths' => [
                        __DIR__ . '/Api',
                        __DIR__ . '/Task',
                    ],
                ],
            ],
            'publish' => [
                [
                    'id' => 'api-scheduling-migrations',
                    'description' => 'SQL migrations for api-scheduling middleware',
                    'source' => dirname(__DIR__) . '/migrations/create_tables.sql',
                    // 字段名必须是 destination：Hyperf\Devtool\VendorPublishCommand::copy()
                    // 只认 id/source/destination，写成 target 会被静默跳过（不复制也不报错）。
                    'destination' => BASE_PATH . '/migrations/api_scheduling_create_tables.sql',
                ],
                [
                    'id' => 'api-scheduling-migrations-call-log-endpoint-name',
                    'description' => 'Alter migration: add endpoint_name to api_scheduling_call_log',
                    'source' => dirname(__DIR__) . '/migrations/alter_call_log_endpoint_name.sql',
                    // 字段名必须是 destination（P-014）：写成 target 会被静默跳过。
                    'destination' => BASE_PATH . '/migrations/api_scheduling_alter_call_log_endpoint_name.sql',
                ],
                [
                    'id' => 'api-scheduling-migrations-auth-ownership',
                    'description' => 'Alter migration: add auth ownership columns to provider and endpoint',
                    'source' => dirname(__DIR__) . '/migrations/alter_auth_columns.sql',
                    'destination' => BASE_PATH . '/migrations/api_scheduling_alter_auth_columns.sql',
                ],
                [
                    'id' => 'api-scheduling-migrations-task-last-error-text',
                    'description' => 'Alter migration: widen api_scheduling_task.last_error to TEXT',
                    'source' => dirname(__DIR__) . '/migrations/alter_task_last_error_text.sql',
                    // P-014：字段名必须是 destination，写 target 会被 vendor:publish 静默跳过。
                    'destination' => BASE_PATH . '/migrations/api_scheduling_alter_task_last_error_text.sql',
                ],
            ],
        ];
    }
}
