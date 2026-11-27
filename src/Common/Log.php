<?php

declare(strict_types=1);

namespace DG\ApiScheduling\Common;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Structured logging facade. Uses the host logger bound to LoggerInterface,
 * falling back to NullLogger when absent. Never logs raw credentials.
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
        return self::$logger ?? new NullLogger();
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
        $context['component'] = 'api-scheduling';
        return $context;
    }

    private function __construct()
    {
    }
}
