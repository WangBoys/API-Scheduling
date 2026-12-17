<?php

declare(strict_types=1);

namespace AX\ApiScheduling\Tests\Unit;

use AX\ApiScheduling\Common\ErrorCode;
use AX\ApiScheduling\Common\Result;
use AX\ApiScheduling\Task\TaskResult;
use PHPUnit\Framework\TestCase;

/**
 * TaskResult 值对象守卫：12 个字段全量透传，meta（管道诊断）与 context（宿主业务上下文）语义分离。
 */
class TaskResultTest extends TestCase
{
    public function testConstructorExposesAllFields(): void
    {
        $r = new TaskResult(
            't1',
            'payment/createOrder',
            'order.create',
            'idem-hash',
            'trace-1',
            true,
            0,
            'ok',
            ['tradeNo' => 'T123'],
            ['status' => 200, 'attempt' => 1],
            ['body' => ['amount' => 1]],
            ['order_id' => 9, 'scene' => 'create']
        );
        $this->assertSame('t1', $r->getTaskId());
        $this->assertSame('payment/createOrder', $r->getRegistrationName());
        $this->assertSame('order.create', $r->getHandlerKey());
        $this->assertSame('idem-hash', $r->getIdempotencyKey());
        $this->assertSame('trace-1', $r->getTraceId());
        $this->assertTrue($r->isSuccess());
        $this->assertSame(0, $r->getCode());
        $this->assertSame('ok', $r->getMessage());
        $this->assertSame(['tradeNo' => 'T123'], $r->getData());
        $this->assertSame(['status' => 200, 'attempt' => 1], $r->getMeta());
        $this->assertSame(['body' => ['amount' => 1]], $r->getPayload());
        $this->assertSame(['order_id' => 9, 'scene' => 'create'], $r->getContext());
    }

    public function testFromTaskRowMapsRowAndResultAndKeepsMetaAndContextSeparate(): void
    {
        $task = [
            'id' => '42',
            'registration_name' => 'payment/createOrder',
            'handler_key' => 'order.replenish',
            'idempotency_key' => 'hash-abc',
            'trace_id' => 'tr-1',
            'payload' => json_encode(['body' => ['amount' => 1]]),
            'context_json' => json_encode(['order_id' => 123, 'scene' => 'replenish']),
        ];
        $result = Result::ok(['tradeNo' => 'T123'], 'tr-1', [
            'status' => 200,
            'attempt' => 1,
            'registration' => 'payment/createOrder',
        ]);

        $r = TaskResult::fromTaskRow($task, $result);

        $this->assertSame('42', $r->getTaskId());
        $this->assertSame('payment/createOrder', $r->getRegistrationName());
        $this->assertSame('order.replenish', $r->getHandlerKey());
        $this->assertSame('hash-abc', $r->getIdempotencyKey());
        $this->assertSame('tr-1', $r->getTraceId());
        $this->assertTrue($r->isSuccess());
        $this->assertSame(0, $r->getCode());
        $this->assertSame('ok', $r->getMessage());
        $this->assertSame(['tradeNo' => 'T123'], $r->getData());
        $this->assertSame(['status' => 200, 'attempt' => 1, 'registration' => 'payment/createOrder'], $r->getMeta());
        $this->assertSame(['body' => ['amount' => 1]], $r->getPayload());
        $this->assertSame(['order_id' => 123, 'scene' => 'replenish'], $r->getContext());
        $this->assertArrayNotHasKey('order_id', $r->getMeta());
        $this->assertArrayNotHasKey('status', $r->getContext());
    }

    public function testDataCanBeNullArrayOrString(): void
    {
        $failed = Result::fail(ErrorCode::UPSTREAM_4XX, 'upstream returned 400');
        $r1 = TaskResult::fromTaskRow(['id' => '1'], $failed);
        $this->assertNull($r1->getData());
        $this->assertFalse($r1->isSuccess());
        $this->assertSame(ErrorCode::UPSTREAM_4XX, $r1->getCode());
        $this->assertSame('upstream returned 400', $r1->getMessage());

        $r2 = TaskResult::fromTaskRow(['id' => '2'], Result::ok(['a' => 1]));
        $this->assertSame(['a' => 1], $r2->getData());

        $r3 = TaskResult::fromTaskRow(['id' => '3'], Result::ok('raw-body'));
        $this->assertSame('raw-body', $r3->getData());
    }

    public function testInvalidJsonDegradesToEmptyArrayAndMissingHandlerKeyIsEmptyString(): void
    {
        $r = TaskResult::fromTaskRow([
            'id' => '1',
            'context_json' => '{not json',
            'payload' => '',
        ], Result::ok([]));

        $this->assertSame([], $r->getContext());
        $this->assertSame([], $r->getPayload());
        $this->assertSame('', $r->getHandlerKey());
        $this->assertSame('', $r->getIdempotencyKey());
        $this->assertSame('', $r->getTraceId());
    }
}
