<?php

declare(strict_types=1);

namespace YcSdk\Tests\Exception;

use Google\Protobuf\Any;
use Google\Rpc\ErrorInfo;
use PHPUnit\Framework\TestCase;
use YcSdk\Exception\OperationException;
use YcSdk\Exception\OperationTimeoutException;

final class OperationExceptionTest extends TestCase
{
    public function testFields(): void
    {
        $any = (new Any())->setTypeUrl('type.googleapis.com/google.rpc.ErrorInfo')
            ->setValue((new ErrorInfo())->setReason('R')->serializeToString());
        $e = new OperationException(9, 'boom', 'op1', [$any]);
        self::assertSame(9, $e->getCode());
        self::assertSame('FAILED_PRECONDITION', $e->codeName());
        self::assertSame('boom', $e->getMessage());
        self::assertSame('op1', $e->operationId);
        self::assertSame($any, $e->details()[0]);
        $decoded = $e->decodedDetails()[0];
        self::assertInstanceOf(ErrorInfo::class, $decoded);
        self::assertSame('R', $decoded->getReason());
    }

    public function testUnknownCodeName(): void
    {
        self::assertSame('UNKNOWN', (new OperationException(99, 'x', 'op1'))->codeName());
    }

    public function testCorruptDetailSkipped(): void
    {
        $any = (new Any())->setTypeUrl('type.googleapis.com/google.rpc.ErrorInfo')->setValue("\x0a\x05ab");
        self::assertSame([], (new OperationException(2, 'x', 'op1', [$any]))->decodedDetails());
    }

    public function testTimeoutMessage(): void
    {
        $e = new OperationTimeoutException('op1', 2.5);
        self::assertSame('op1', $e->operationId);
        self::assertStringContainsString('op1', $e->getMessage());
        self::assertStringContainsString('2.5', $e->getMessage());
        self::assertNull($e->getPrevious());
    }
}
