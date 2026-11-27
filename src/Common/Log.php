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
            $container = ApplicationContext::getContainer();
            if ($container->has(LoggerInterface::class)) {
                return $container->get(LoggerInterface::class);
            }
        }
        return new NullLogger();
    }

    public static function info(string $message, array $context = []): void
    {
        self::logger()->info($message, self::normalize($context));
    }

    public static function warning(string $message, array $context = []): void
    {
        self::logger()->warning($message, self::normalize($context));
    }

    public static function error(string $message, array $context = []): void
    {
        self::logger()->error($message, self::normalize($context));
    }

    public static function debug(string $message, array $context = []): void
    {
        self::logger()->debug($message, self::normalize($context));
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
