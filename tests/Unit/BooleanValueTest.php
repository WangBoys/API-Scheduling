<?php

declare(strict_types=1);

namespace AX\ApiScheduling\Tests\Unit;

use AX\ApiScheduling\Common\BooleanValue;
use PHPUnit\Framework\TestCase;

class BooleanValueTest extends TestCase
{
    /**
     * 回归守卫：`(bool) 'false'` 是 true，直接用 PHP 强转会静默把"禁用"变成"启用"。
     */
    public function testStringFalseIsNotTruthy(): void
    {
        $this->assertFalse(BooleanValue::parse('false', true));
        $this->assertFalse(BooleanValue::parse('0', true));
        $this->assertFalse(BooleanValue::parse('off', true));
        $this->assertFalse(BooleanValue::parse('no', true));
        $this->assertSame(0, BooleanValue::toFlag('false', 1));
        $this->assertSame(0, BooleanValue::toFlag('0', 1));
    }

    public function testStringTrueIsTruthy(): void
    {
        $this->assertTrue(BooleanValue::parse('true', false));
        $this->assertTrue(BooleanValue::parse('1', false));
        $this->assertTrue(BooleanValue::parse('on', false));
        $this->assertTrue(BooleanValue::parse('yes', false));
        $this->assertSame(1, BooleanValue::toFlag('true', 0));
    }

    public function testNativeTypesAndFallback(): void
    {
        $this->assertTrue(BooleanValue::parse(true, false));
        $this->assertFalse(BooleanValue::parse(false, true));
        $this->assertSame(1, BooleanValue::toFlag(1, 0));
        $this->assertSame(0, BooleanValue::toFlag(0, 1));

        // 缺省 / 空串 / 无法解析 → 用默认值，不抛异常
        $this->assertTrue(BooleanValue::parse(null, true));
        $this->assertFalse(BooleanValue::parse(null, false));
        $this->assertTrue(BooleanValue::parse('', true));
        $this->assertTrue(BooleanValue::parse('maybe', true));
        $this->assertSame(1, BooleanValue::toFlag('maybe', 1));
    }
}
