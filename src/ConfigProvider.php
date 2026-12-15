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
use AX\ApiScheduling\Constants;
use AX\ApiScheduling\Registry\Registry;
use AX\ApiScheduling\Registry\RegistryInterface;
use AX\ApiScheduling\Task\RabbitTaskDispatcher;
use AX\ApiScheduling\Task\TaskDispatcherInterface;
use Hyperf\Contract\ConfigInterface;
use Hyperf\Logger\LoggerFactory;
use Monolog\Formatter\LineFormatter;
use Monolog\Handler\StreamHandler;
use Monolog\Logger;
use Psr\Log\LoggerInterface;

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
                // 日志兜底：宿主未绑定 LoggerInterface 时，库内自建 api-scheduling group。
                // Hyperf 中宿主 config/autoload/dependencies.php 的同名绑定优先于此处的包绑定，
                // 因此宿主一旦绑定 LoggerInterface，下面的闭包不会被使用，完全以宿主为准。
                //
                // 注意 Hyperf 2.2 的 LoggerFactory::make($name, $group) 读的是 logger[$group]，
                // group 缺省恒为 'default'；因此必须显式传 group，否则这里 set 的
                // logger.api-scheduling 永远不会被读取。
                LoggerInterface::class => static function ($container) {
                    /** @var ConfigInterface $config */
                    $config = $container->get(ConfigInterface::class);
                    $channel = Constants::LOG_CHANNEL;
                    // 宿主若已配置 api-scheduling group（顶层 group 键），则完全以宿主配置为准。
                    if (!$config->has('logger.' . $channel)) {
                        $config->set('logger.' . $channel, [
                            'handler' => [
                                'class' => StreamHandler::class,
                                'constructor' => [
                                    'stream' => 'php://stdout',
                                    'level' => Logger::DEBUG,
                                ],
                            ],
                            'formatter' => [
                                'class' => LineFormatter::class,
                                'constructor' => [
                                    'format' => "[%datetime%] %channel%.%level_name%: %message% %context% %extra%\n",
                                    'dateFormat' => 'Y-m-d H:i:s',
                                    'allowInlineLineBreaks' => true,
                                    'ignoreEmptyContextAndExtra' => true,
                                ],
                            ],
                        ]);
                    }
                    // name = group = api-scheduling：Hyperf 2.2 的 group 缺省是 'default'，
                    // 必须显式传第二个参数，否则读不到上面设置的 logger.api-scheduling。
                    return $container->get(LoggerFactory::class)->get($channel, $channel);
                },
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
                    'id' => 'api-scheduling-logger',
                    'description' => 'Optional logger group config for api-scheduling (customize handler)',
                    'source' => dirname(__DIR__) . '/publish/logger.php',
                    'destination' => BASE_PATH . '/config/api_scheduling_logger.php',
                ],
            ],
        ];
    }
}
