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
}
