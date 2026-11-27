<?php

declare(strict_types=1);

namespace DG\ApiScheduling;

use DG\ApiScheduling\Client\ApiClient;
use DG\ApiScheduling\Client\ApiClientInterface;
use DG\ApiScheduling\Client\Auth\AuthInterface;
use DG\ApiScheduling\Client\Auth\AuthManager;
use DG\ApiScheduling\Client\ConcurrencyLimiter;
use DG\ApiScheduling\Client\ConcurrencyLimiterInterface;
use DG\ApiScheduling\Common\MetricsInterface;
use DG\ApiScheduling\Common\NullMetrics;
use DG\ApiScheduling\Registry\Registry;
use DG\ApiScheduling\Registry\RegistryInterface;
use DG\ApiScheduling\Task\RabbitTaskDispatcher;
use DG\ApiScheduling\Task\TaskDispatcherInterface;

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
                    'target' => BASE_PATH . '/migrations/api_scheduling_create_tables.sql',
                ],
            ],
        ];
    }
}
