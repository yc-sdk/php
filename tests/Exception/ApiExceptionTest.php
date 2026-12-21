<?php

declare(strict_types=1);

namespace YcSdk\Tests\Exception;

use Google\Protobuf\Any;
use Google\Rpc\ErrorInfo;
use Google\Rpc\Status;
use PHPUnit\Framework\TestCase;
use YcSdk\Exception\ApiException;

final class ApiExceptionTest extends TestCase
{
    public function testFromStatusDecodesDetails(): void
    {
        $info = (new ErrorInfo())->setReason('QUOTA')->setDomain('compute');
        $status = (new Status())->setCode(8)->setMessage('quota')->setDetails([
            (new Any())->setTypeUrl('type.googleapis.com/google.rpc.ErrorInfo')->setValue($info->serializeToString()),
            (new Any())->setTypeUrl('type.googleapis.com/x.Unknown')->setValue('zz'),
        ]);
        $e = ApiException::fromStatus(8, 'quota', ['x-server-trace-id' => ['init']], ['grpc-status-details-bin' => [$status->serializeToString()], 'x-server-trace-id' => ['trl']], 'rid', '/a.B/C', 'h:443');
        self::assertSame(8, $e->getCode());
        self::assertSame('RESOURCE_EXHAUSTED', $e->codeName());
        self::assertSame('quota', $e->getMessage());
        self::assertCount(2, $e->details());
        self::assertCount(1, $e->decodedDetails());
        self::assertInstanceOf(ErrorInfo::class, $e->decodedDetails()[0]);
        self::assertSame('QUOTA', $e->decodedDetails()[0]->getReason());
        self::assertSame(['rid', 'init', '/a.B/C', 'h:443'], [$e->requestId, $e->serverTraceId, $e->method, $e->endpoint]);
    }

    public function testServerTraceIdFromTrailers(): void
    {
        $e = ApiException::fromStatus(14, 'down', [], ['x-server-trace-id' => ['trl']], 'rid', '/a.B/C', 'h:443');
        self::assertSame('trl', $e->serverTraceId);
    }

    public function testNoServerTraceId(): void
    {
        $e = ApiException::fromStatus(14, 'down', [], [], 'rid', '/a.B/C', 'h:443');
        self::assertNull($e->serverTraceId);
    }

    public function testMalformedKnownDetailSkipped(): void
    {
        $status = (new Status())->setDetails([
            (new Any())->setTypeUrl('type.googleapis.com/google.rpc.ErrorInfo')->setValue("\x0a\x05ab"),
        ]);
        $e = ApiException::fromStatus(8, 'q', [], ['grpc-status-details-bin' => [$status->serializeToString()]], 'rid', '/a.B/C', 'h:443');
        self::assertCount(1, $e->details());
        self::assertSame([], $e->decodedDetails());
    }

    public function testMalformedDetailsIgnored(): void
    {
        $e = ApiException::fromStatus(13, 'bad', [], ['grpc-status-details-bin' => ["\xff\xff"]], 'rid', '/a.B/C', 'h:443');
        self::assertSame([], $e->details());
    }

    public function testTruncatedDetailsIgnored(): void
    {
        $e = ApiException::fromStatus(13, 'bad', [], ['grpc-status-details-bin' => ["\x12\x05ab"]], 'rid', '/a.B/C', 'h:443');
        self::assertSame([], $e->details());
    }
}
