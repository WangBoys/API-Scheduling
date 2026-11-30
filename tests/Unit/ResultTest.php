<?php

declare(strict_types=1);

namespace AX\ApiScheduling\Tests\Unit;

use AX\ApiScheduling\Common\ApiException;
use AX\ApiScheduling\Common\ErrorCode;
use AX\ApiScheduling\Common\Result;
use PHPUnit\Framework\TestCase;

class ResultTest extends TestCase
{
    public function testOkEnvelope(): void
    {
        $r = Result::ok(['id' => 1], 'trace-1', ['status' => 200]);
        $arr = $r->toArray();
        $this->assertTrue($arr['success']);
        $this->assertSame(ErrorCode::OK, $arr['code']);
        $this->assertSame('trace-1', $arr['trace_id']);
        $this->assertSame(['id' => 1], $arr['data']);
    }

    public function testFailUsesDefaultMessage(): void
    {
        $r = Result::fail(ErrorCode::RATE_LIMITED);
        $this->assertFalse($r->isSuccess());
        $this->assertSame(ErrorCode::message(ErrorCode::RATE_LIMITED), $r->getMessage());
    }

    public function testFromExceptionCarriesContext(): void
    {
        $e = ApiException::validation('bad', ['field' => 'x']);
        $r = Result::fromException($e, 't');
        $this->assertSame(ErrorCode::VALIDATION_FAILED, $r->getCode());
        $this->assertSame(['field' => 'x'], $r->getMeta());
    }

    /**
     * 回归守卫（P-016）：Result 的属性全是 private，若不 implements
     * JsonSerializable，json_encode() 会静默输出 "{}"，页面拿到的字段全丢。
     */
    public function testJsonEncodeUsesEnvelopeNotEmptyObject(): void
    {
        $json = json_encode(Result::ok(['id' => 7], 'trace-9'));
        $this->assertNotSame('{}', $json);
        $decoded = json_decode((string) $json, true);
        $this->assertIsArray($decoded);
        $this->assertTrue($decoded['success']);
        $this->assertSame(ErrorCode::OK, $decoded['code']);
        $this->assertSame('trace-9', $decoded['trace_id']);
        $this->assertSame(['id' => 7], $decoded['data']);
    }
}
