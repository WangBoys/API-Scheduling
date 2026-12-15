<?php

declare(strict_types=1);

namespace AX\ApiScheduling\Tests\Unit;

use AX\ApiScheduling\Common\ErrorCode;
use AX\ApiScheduling\Common\Result;
use AX\ApiScheduling\Task\TaskFailureDetail;
use PHPUnit\Framework\TestCase;

/**
 * W-05 失败分流守卫：业务失败（4xx）才直接 failed，其余错误走调用失败退避链。
 */
class TaskFailureDetailTest extends TestCase
{
    public function testOnlyUpstream4xxIsBusinessFailure(): void
    {
        $this->assertTrue(TaskFailureDetail::isBusinessFailure(
            Result::fail(ErrorCode::UPSTREAM_4XX, 'upstream returned 400')
        ));
        foreach ([
            ErrorCode::UPSTREAM_5XX,
            ErrorCode::NETWORK_ERROR,
            ErrorCode::TIMEOUT,
            ErrorCode::UPSTREAM_BAD_RESPONSE,
            ErrorCode::AUTH_FAILED,
            ErrorCode::RATE_LIMITED,
        ] as $code) {
            $this->assertFalse(TaskFailureDetail::isBusinessFailure(
                Result::fail($code, 'x')
            ), 'code ' . $code . ' 应判为调用类失败');
        }
        $this->assertFalse(TaskFailureDetail::isBusinessFailure(Result::ok([])));
    }

    public function testDetailContainsCodeMessageStatusAndResponseSummary(): void
    {
        $r = Result::fail(ErrorCode::UPSTREAM_4XX, 'upstream returned 400', 'tr', [
            'status' => 400,
            'response_summary' => '{"error":"bad request","token":"***"}',
            'registration' => 'p/e',
            'attempt' => 1,
        ]);
        $detail = json_decode(TaskFailureDetail::build($r), true);
        $this->assertSame(ErrorCode::UPSTREAM_4XX, $detail['code']);
        $this->assertSame('upstream returned 400', $detail['message']);
        $this->assertSame(400, $detail['status']);
        $this->assertSame('{"error":"bad request","token":"***"}', $detail['response_summary']);
        $this->assertSame('p/e', $detail['registration']);
        $this->assertSame(1, $detail['attempt']);
    }

    public function testDetailWithoutOptionalMetaStillHasCodeAndMessage(): void
    {
        $detail = json_decode(TaskFailureDetail::build(
            Result::fail(ErrorCode::UPSTREAM_4XX, 'boom')
        ), true);
        $this->assertSame(ErrorCode::UPSTREAM_4XX, $detail['code']);
        $this->assertSame('boom', $detail['message']);
        $this->assertArrayNotHasKey('status', $detail);
        $this->assertArrayNotHasKey('response_summary', $detail);
    }
}
