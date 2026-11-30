<?php

declare(strict_types=1);

namespace AX\ApiScheduling\Common;

use AX\ApiScheduling\Constants;
use Hyperf\Utils\ApplicationContext;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Structured logging facade.
 *
 * Resolution order:
 *   1. logger injected via setLogger() (explicit override, highest priority);
 *   2. LoggerInterface bound in the container (host binding or the package's
 *      own fallback binding in ConfigProvider);
 *   3. NullLogger as the last resort (bootstrap / non-Hyperf contexts such as tests).
 *
 * Never logs raw credentials; all records carry component=api-scheduling.
 */
final class Log
{
    /** @var LoggerInterface|null */
    private static $logger;

    public static function setLogger(?LoggerInterface $logger): void
    {
        self::$logger = $logger;
    }

    public static function logger(): LoggerInterface
    {
        if (self::$logger !== null) {
            return self::$logger;
        }
        if (ApplicationContext::hasContainer()) {
            try {
                $container = ApplicationContext::getContainer();
                if ($container->has(LoggerInterface::class)) {
                    return $container->get(LoggerInterface::class);
                }
            } catch (\Throwable $e) {
                // 日志永远不能反过来打断业务流程：容器里没有可用 logger、
                // 或宿主 logger 配置非法（如 logger 配置缺少 group）时静默降级。
                return new NullLogger();
            }
        }
        return new NullLogger();
    }

    public static function info(string $message, array $context = []): void
    {
        self::write('info', $message, $context);
    }

    public static function warning(string $message, array $context = []): void
    {
        self::write('warning', $message, $context);
    }

    public static function error(string $message, array $context = []): void
    {
        self::write('error', $message, $context);
    }

    public static function debug(string $message, array $context = []): void
    {
        self::write('debug', $message, $context);
    }

    /**
     * Logging is a side channel: neither logger resolution nor the handler itself
     * may ever break the caller. Everything is swallowed here on purpose.
     */
    private static function write(string $level, string $message, array $context): void
    {
        try {
            self::logger()->{$level}($message, self::normalize($context));
        } catch (\Throwable $e) {
            // swallow: a failing handler (full disk, broken stream, bad config)
            // must not surface as a business error.
        }
    }

    private static function normalize(array $context): array
    {
        $context['component'] = Constants::LOG_CHANNEL;
        return $context;
    }

    private function __construct()
    {
    }
}
