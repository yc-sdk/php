<?php

declare(strict_types=1);

namespace YcSdk\Tests\Support;

use PHPUnit\Framework\TestCase;

final class FakeServerTest extends TestCase
{
    /** @return array{message: ?string, code: int, details: string, trailers: array<string, list<string>>} */
    private function call(FakeServer $server, string $method, string $body, string $serviceConfig = '{}', string $rid = 'rid-1'): array
    {
        $channel = new \Grpc\Channel($server->address(), [
            'credentials' => \Grpc\ChannelCredentials::createSsl(FakeServer::rootCert()),
            'grpc.service_config' => $serviceConfig,
        ]);
        $call = new \Grpc\Call($channel, $method, \Grpc\Timeval::now()->add(new \Grpc\Timeval(10_000_000)));
        $r = $call->startBatch([
            \Grpc\OP_SEND_INITIAL_METADATA => ['x-a' => ['b'], 'x-request-id' => [$rid]],
            \Grpc\OP_SEND_MESSAGE => ['message' => $body],
            \Grpc\OP_SEND_CLOSE_FROM_CLIENT => true,
            \Grpc\OP_RECV_INITIAL_METADATA => true,
            \Grpc\OP_RECV_MESSAGE => true,
            \Grpc\OP_RECV_STATUS_ON_CLIENT => true,
        ]);
        $channel->close();

        return [
            'message' => $r->message,
            'code' => $r->status->code,
            'details' => $r->status->details,
            'trailers' => $r->status->metadata,
        ];
    }

    public function testEcho(): void
    {
        $server = FakeServer::start('echo');
        $r = $this->call($server, '/test.Echo/Unary', 'ping');
        self::assertSame('ping', $r['message']);
        self::assertSame(0, $r['code']);
        $calls = $server->calls();
        self::assertSame('/test.Echo/Unary', $calls[0]['method']);
        self::assertSame(['b'], $calls[0]['metadata']['x-a']);
        self::assertSame(['ping'], $calls[0]['messages']);
        $server->stop();
    }

    public function testErrorIsRetriable(): void
    {
        $server = FakeServer::start('echo');
        $config = (string) json_encode(['methodConfig' => [[
            'name' => [['service' => 'test.Echo']],
            'retryPolicy' => ['maxAttempts' => 4, 'initialBackoff' => '0.01s', 'maxBackoff' => '1s', 'backoffMultiplier' => 2, 'retryableStatusCodes' => ['UNAVAILABLE']],
        ]]]);
        $r = $this->call($server, '/test.Echo/FailTwice', 'x', $config, 'retry-1');
        self::assertSame(0, $r['code']);
        self::assertSame('x', $r['message']);
        $calls = $server->calls();
        self::assertCount(3, $calls);
        foreach ($calls as $c) {
            self::assertSame(['retry-1'], $c['metadata']['x-request-id']);
        }
    }

    public function testTrailersAndInitialMetadata(): void
    {
        $server = FakeServer::start('echo');
        $r = $this->call($server, '/test.Echo/Fail', 'x');
        self::assertSame(5, $r['code']);
        self::assertSame('nf', $r['details']);
        self::assertSame(['1'], $r['trailers']['x-t']);
    }

    public function testUnknownMethodIsUnimplemented(): void
    {
        $server = FakeServer::start('echo');
        self::assertSame(12, $this->call($server, '/test.Echo/Nope', 'x')['code']);
    }
}
