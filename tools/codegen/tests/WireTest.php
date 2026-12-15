<?php

declare(strict_types=1);

namespace YcSdk\Codegen\Tests;

use PHPUnit\Framework\TestCase;
use YcSdk\Codegen\GeneratorException;
use YcSdk\Codegen\Wire;

final class WireTest extends TestCase
{
    public function testVarint(): void
    {
        self::assertSame([1 => [150]], Wire::fields("\x08\x96\x01"));
    }

    public function testRepeatedLengthDelimited(): void
    {
        self::assertSame([2 => ['abc', 'd']], Wire::fields("\x12\x03abc\x12\x01d"));
    }

    public function testMixed(): void
    {
        self::assertSame([1 => [1], 3 => ['xy']], Wire::fields("\x08\x01" . "\x1a\x02xy"));
    }

    public function testFixedWidths(): void
    {
        self::assertSame([1 => ['12345678']], Wire::fields("\x09" . '12345678'));
        self::assertSame([1 => ['1234']], Wire::fields("\x0d" . '1234'));
    }

    public function testGroupsRejected(): void
    {
        $this->expectException(GeneratorException::class);
        Wire::fields("\x0b");
    }
}
