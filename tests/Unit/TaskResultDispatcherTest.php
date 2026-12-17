<?php

declare(strict_types=1);

namespace AX\ApiScheduling\Tests\Unit;

use AX\ApiScheduling\Common\Result;
use AX\ApiScheduling\Task\TaskResult;
use AX\ApiScheduling\Task\TaskResultDispatcher;
use AX\ApiScheduling\Task\TaskResultHandlerInterface;
use AX\ApiScheduling\Task\TaskResultHandlerProviderInterface;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

/**
 * 终态回调分发守卫：解析优先级、未命中降级、处理器异常不外抛。
 */
class TaskResultDispatcherTest extends TestCase
{
    private function provider(array $handlers, array $defaults): TaskResultHandlerProviderInterface
    {
        return new class($handlers, $defaults) implements TaskResultHandlerProviderInterface {
            /** @var array */
            private $handlers;
            /** @var array */
            private $defaults;

            public function __construct(array $handlers, array $defaults)
            {
                $this->handlers = $handlers;
                $this->defaults = $defaults;
            }

            public function handlers(): array
            {
                return $this->handlers;
            }

            public function defaults(): array
            {
                return $this->defaults;
            }
        };
    }

    private function handler(stdClass $collector, bool $throw = false): TaskResultHandlerInterface
    {
        return new class($collector, $throw) implements TaskResultHandlerInterface {
            /** @var stdClass */
            private $collector;
            /** @var bool */
            private $throw;

            public function __construct(stdClass $collector, bool $throw)
            {
                $this->collector = $collector;
                $this->throw = $throw;
            }

            public function handle(TaskResult $result): void
            {
                $this->collector->calls[] = $result;
                if ($this->throw) {
                    throw new RuntimeException('host handler boom');
                }
            }
        };
    }

    private function dispatcher($provider, callable $handlerResolver): TaskResultDispatcher
    {
        return new TaskResultDispatcher(
            static function () use ($provider) {
                return $provider;
            },
            $handlerResolver
        );
    }

    public function testHandlerKeyTakesPrecedenceOverRegistrationName(): void
    {
        $collector = new stdClass();
        $collector->calls = [];
        $collector->classes = [];
        $provider = $this->provider(
            ['order.replenish' => 'KeyHandler'],
            ['payment/createOrder' => 'DefaultHandler']
        );
        $handler = $this->handler($collector);
        $d = $this->dispatcher($provider, function (string $class) use ($collector, $handler) {
            $collector->classes[] = $class;
            return $handler;
        });

        $d->dispatch([
            'id' => '1',
            'registration_name' => 'payment/createOrder',
            'handler_key' => 'order.replenish',
        ], Result::ok(['ok' => true], 'tr', ['status' => 200]));

        $this->assertSame(['KeyHandler'], $collector->classes);
        $this->assertCount(1, $collector->calls);
    }

    public function testRegistrationNameMatchesDefaultsExactly(): void
    {
        $collector = new stdClass();
        $collector->calls = [];
        $collector->classes = [];
        $provider = $this->provider([], ['payment/createOrder' => 'DefaultHandler']);
        $handler = $this->handler($collector);
        $d = $this->dispatcher($provider, function (string $class) use ($collector, $handler) {
            $collector->classes[] = $class;
            return $handler;
        });

        $d->dispatch(['id' => '1', 'registration_name' => 'payment/queryOrder'], Result::ok([]));

        $this->assertSame([], $collector->classes);
        $this->assertCount(0, $collector->calls);

        $d->dispatch(['id' => '2', 'registration_name' => 'payment/createOrder'], Result::ok([]));
        $this->assertSame(['DefaultHandler'], $collector->classes);
        $this->assertCount(1, $collector->calls);
    }

    public function testProviderWildcardMatchesWhenNoExactDefault(): void
    {
        $collector = new stdClass();
        $collector->calls = [];
        $collector->classes = [];
        $provider = $this->provider([], ['payment/*' => 'WildcardHandler']);
        $handler = $this->handler($collector);
        $d = $this->dispatcher($provider, function (string $class) use ($collector, $handler) {
            $collector->classes[] = $class;
            return $handler;
        });

        $d->dispatch(['id' => '1', 'registration_name' => 'payment/queryOrder'], Result::ok([]));

        $this->assertSame(['WildcardHandler'], $collector->classes);
        $this->assertCount(1, $collector->calls);
    }

    public function testNoMatchStoresOnlyAndDoesNotCallHandler(): void
    {
        $collector = new stdClass();
        $collector->calls = [];
        $collector->classes = [];
        $provider = $this->provider(['a.b' => 'A'], ['other/*' => 'Other']);
        $handler = $this->handler($collector);
        $d = $this->dispatcher($provider, function (string $class) use ($collector, $handler) {
            $collector->classes[] = $class;
            return $handler;
        });

        $d->dispatch(['id' => '1', 'registration_name' => 'payment/queryOrder', 'handler_key' => 'missing.key'], Result::ok([]));

        $this->assertSame([], $collector->classes);
        $this->assertCount(0, $collector->calls);
    }

    public function testNullProviderSkipsSilently(): void
    {
        $collector = new stdClass();
        $collector->calls = [];
        $d = $this->dispatcher(null, function (string $class) use ($collector) {
            $collector->calls[] = $class;
            return null;
        });

        $d->dispatch(['id' => '1', 'registration_name' => 'payment/createOrder'], Result::ok([]));

        $this->assertSame([], $collector->calls);
    }

    public function testHandlerExceptionIsSwallowed(): void
    {
        $collector = new stdClass();
        $collector->calls = [];
        $collector->classes = [];
        $provider = $this->provider([], ['payment/createOrder' => 'BoomHandler']);
        $handler = $this->handler($collector, true);
        $d = $this->dispatcher($provider, function (string $class) use ($collector, $handler) {
            $collector->classes[] = $class;
            return $handler;
        });

        $d->dispatch(['id' => '1', 'registration_name' => 'payment/createOrder'], Result::ok(['a' => 1]));

        $this->assertCount(1, $collector->calls);
        $this->assertSame(['BoomHandler'], $collector->classes);
    }

    public function testHandlerReceivesTaskResultBuiltFromRowAndResult(): void
    {
        $collector = new stdClass();
        $collector->calls = [];
        $collector->classes = [];
        $provider = $this->provider([], ['payment/createOrder' => 'H']);
        $handler = $this->handler($collector);
        $d = $this->dispatcher($provider, function (string $class) use ($collector, $handler) {
            $collector->classes[] = $class;
            return $handler;
        });

        $d->dispatch([
            'id' => '9',
            'registration_name' => 'payment/createOrder',
            'handler_key' => '',
            'idempotency_key' => 'k1',
            'trace_id' => 'tr9',
            'payload' => json_encode(['body' => ['x' => 1]]),
            'context_json' => json_encode(['order_id' => 7]),
        ], Result::ok(['tradeNo' => 'T9'], 'tr9', ['status' => 200, 'attempt' => 1]));

        $this->assertCount(1, $collector->calls);
        $r = $collector->calls[0];
        $this->assertSame('9', $r->getTaskId());
        $this->assertSame('payment/createOrder', $r->getRegistrationName());
        $this->assertSame('', $r->getHandlerKey());
        $this->assertSame('k1', $r->getIdempotencyKey());
        $this->assertSame('tr9', $r->getTraceId());
        $this->assertTrue($r->isSuccess());
        $this->assertSame(['tradeNo' => 'T9'], $r->getData());
        $this->assertSame(['order_id' => 7], $r->getContext());
    }

    public function testHandlerNotImplementingInterfaceIsNotCalled(): void
    {
        $collector = new stdClass();
        $collector->calls = [];
        $collector->classes = [];
        $provider = $this->provider([], ['payment/createOrder' => 'BadHandler']);
        $d = $this->dispatcher($provider, function (string $class) use ($collector) {
            $collector->classes[] = $class;
            return new stdClass();
        });

        $d->dispatch(['id' => '1', 'registration_name' => 'payment/createOrder'], Result::ok([]));

        $this->assertSame(['BadHandler'], $collector->classes);
        $this->assertCount(0, $collector->calls);
    }
}
