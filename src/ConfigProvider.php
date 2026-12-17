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
use Monolog\Formatter\LineFormatter;
use Monolog\Handler\RotatingFileHandler;
use Monolog\Logger;

class ConfigProvider
{
    public function __invoke(): array
    {
        // env() 在 Hyperf ClassLoader::init() 的 loadDotenv 阶段已写入 getenv，此处可读；
        // 纯 CLI 只 require autoload 时读不到属正常（回落 default，不会走运行期日志路径）。
        $appName = (string) env('APP_NAME', 'default');
        if ($appName === '') {
            $appName = 'default';
        }

        return [
            'dependencies' => [
                ApiClientInterface::class => ApiClient::class,
                AuthInterface::class => AuthManager::class,
                RegistryInterface::class => Registry::class,
                TaskDispatcherInterface::class => RabbitTaskDispatcher::class,
                ConcurrencyLimiterInterface::class => ConcurrencyLimiter::class,
                MetricsInterface::class => NullMetrics::class,
            ],
            'logger' => [
                // 启动期用 Hyperf 标准 ConfigProvider 机制往内存配置声明一个具名 group：
                // 不写宿主磁盘配置文件、不占全局 LoggerInterface 键（P-051）。宿主 autoload
                // 后载入，若配了同名 group 会与本段递归合并（同名标量宿主值优先，需留意）。
                'api-scheduling' => [
                    'handler' => [
                        // 只能用 Monolog 自带的 RotatingFileHandler（按天轮转，maxFiles=30
                        // 与宿主一致）；宿主的 HourlyRotatingFileHandler 是宿主自定义类，组件不能依赖。
                        'class' => RotatingFileHandler::class,
                        'constructor' => [
                            'filename' => '/data/storage/' . $appName . '/logs/api-scheduling/' . $appName . '-api-scheduling.log',
                            'maxFiles' => 30,
                            'level' => Logger::INFO,
                        ],
                        'formatter' => [
                            'class' => LineFormatter::class,
                            'constructor' => [
                                'format' => null,
                                'dateFormat' => 'Y-m-d H:i:s',
                                'allowInlineLineBreaks' => true,
                                'ignoreEmptyContextAndExtra' => true,
                            ],
                        ],
                    ],
                    'level' => Logger::INFO,
                ],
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
                [
                    'id' => 'api-scheduling-audit-call-unique',
                    'description' => 'Alter migration: add unique keys for audit/call log idempotency (with dedup backup)',
                    'source' => dirname(__DIR__) . '/migrations/alter_audit_call_unique.sql',
                    // P-014：字段名必须是 destination，写 target 会被 vendor:publish 静默跳过。
                    'destination' => BASE_PATH . '/migrations/api_scheduling_alter_audit_call_unique.sql',
                ],
                [
                    'id' => 'api-scheduling-migrations-task-result-handler',
                    'description' => 'Alter migration: add handler_key, context_json, result_json to api_scheduling_task',
                    'source' => dirname(__DIR__) . '/migrations/alter_task_result_handler.sql',
                    // P-014：字段名必须是 destination，写 target 会被 vendor:publish 静默跳过。
                    'destination' => BASE_PATH . '/migrations/api_scheduling_alter_task_result_handler.sql',
                ],
            ],
        ];
    }
}
