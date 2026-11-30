<?php

declare(strict_types=1);

/*
 * api-scheduling 专用日志 group（可选发布）。
 *
 * 大多数情况下无需发布本文件：包内 ConfigProvider 会在宿主未配置 logger.api-scheduling 时
 * 自动兜底一个输出到 php://stdout 的 group；宿主若已配置同名 group 或绑定了 LoggerInterface，
 * 则以宿主配置为准。
 *
 * 只有当你需要自定义 handler（例如写独立的 api-scheduling.log 文件、改级别或格式）时，
 * 才执行：
 *     php bin/hyperf.php vendor:publish ax-unityguard/api-scheduling --id=api-scheduling-logger
 * 然后把下面 'api-scheduling' 这一项合并进 config/autoload/logger.php 的顶层数组
 * （Hyperf 2.2 的 logger 配置是「顶层键 = group 名」的扁平结构，没有 channels 层；
 *   且 Hyperf 只从 config/autoload/logger.php 读取，仅 publish 不会自动生效）：
 *     return [
 *         'api-scheduling' => (require BASE_PATH . '/config/api_scheduling_logger.php')['api-scheduling'],
 *         'default' => [ ... 宿主原有的 default group ... ],
 *     ];
 */

use Monolog\Formatter\LineFormatter;
use Monolog\Handler\StreamHandler;
use Monolog\Logger;

return [
    // 下面这一项可直接合并进 config/autoload/logger.php 的顶层数组（顶层键即 group 名）：
    // 'api-scheduling' => [ ... ], 'default' => [ ... ]
    // 也可作为整份 logger.php 配置使用（default group 同名）。
    'api-scheduling' => [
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
    ],
    // 若直接作为整份 logger.php 使用，保留 default 项以免破坏其他 group。
    'default' => [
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
    ],
];
