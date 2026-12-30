<?php

declare(strict_types=1);

namespace YcSdk\Tests\Internal;

use Google\Protobuf\StringValue;
use PHPUnit\Framework\TestCase;
use YcSdk\CallOptions;
use YcSdk\Credentials;
use YcSdk\CredentialsProvider;
use YcSdk\Exception\ApiException;
use YcSdk\Exception\CredentialsException;
use YcSdk\Exception\UsageException;
use YcSdk\Sdk;
use YcSdk\Tests\Support\FakeServer;
use YcSdk\TlsOptions;

final class TransportTest extends TestCase
{
    private FakeServer $server;
    public int $tokenCalls = 0;

    protected function setUp(): void
    {
        $this->server = FakeServer::start('transport');
    }

    protected function tearDown(): void
    {
        $this->server->stop();
    }

    private function sdk(?CredentialsProvider $credentials = null, bool $tls = true): Sdk
    {
        $test = $this;

        return new Sdk(
            credentials: $credentials ?? new class ($test) implements CredentialsProvider {
                public function __construct(private readonly TransportTest $t) {}

                public function getToken(): string
                {
                    $this->t->tokenCalls++;

                    return 'tok';
                }
            },
            endpointOverrides: ['test' => $this->server->address()],
            tls: $tls ? new TlsOptions(rootCerts: FakeServer::rootCert()) : null,
            headers: ['X-Cfg' => 'c'],
        );
    }

    private function call(Sdk $sdk, string $method = 'Unary', ?CallOptions $options = null, string $body = 'ping', bool $auth = true): StringValue
    {
        return $sdk->transport()->unary('test.Echo', $method, (new StringValue())->setValue($body), StringValue::class, $options, $auth);
    }

    /** @return array<string, list<string>> */
    private function metadata(): array
    {
        return $this->server->calls()[0]['metadata'];
    }

    public function testUnaryEchoAndHeaders(): void
    {
        self::assertSame('ping', $this->call($this->sdk())->getValue());
        $m = $this->metadata();
        self::assertSame(['Bearer tok'], $m['authorization']);
        self::assertSame(['c'], $m['x-cfg']);
        foreach (['x-request-id', 'x-client-trace-id', 'idempotency-key'] as $h) {
            self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $m[$h][0]);
        }
    }

    public function testCallHeadersOverrideAndIdsKept(): void
    {
        $this->call($this->sdk(), options: new CallOptions(headers: ['X-Cfg' => 'o', 'x-request-id' => 'r1'], idempotencyKey: 'k1'));
        $m = $this->metadata();
        self::assertSame(['o'], $m['x-cfg']);
        self::assertSame(['r1'], $m['x-request-id']);
        self::assertSame(['k1'], $m['idempotency-key']);
    }

    public function testCallHeaderAuthorizationAnyCaseRejected(): void
    {
        foreach (['Authorization', 'x-a-bin'] as $name) {
            try {
                $this->call($this->sdk(), options: new CallOptions(headers: [$name => 'x']));
                self::fail('UsageException expected');
            } catch (UsageException) {
            }
        }
        self::assertCount(0, $this->server->calls());
    }

    public function testInvalidCallHeadersRejectedWithoutLeakingToken(): void
    {
        foreach ([['a b' => 'x'], ['x-a' => "v\nw"], ['x-a' => 5], ['x-a' => "v\n"]] as $headers) {
            try {
                $this->call($this->sdk(), options: new CallOptions(headers: $headers)); // @phpstan-ignore argument.type
                self::fail('UsageException expected');
            } catch (UsageException $e) {
                $trace = print_r($e->getTrace(), true) . json_encode($e->getTrace(), JSON_PARTIAL_OUTPUT_ON_ERROR);
                self::assertStringNotContainsString("'tok'", $trace);
                self::assertStringNotContainsString('Bearer', $trace);
            }
        }
        self::assertCount(0, $this->server->calls());
    }

    public function testNoAuthForInternalCalls(): void
    {
        $this->call($this->sdk(), auth: false);
        self::assertArrayNotHasKey('authorization', $this->metadata());
        self::assertSame(0, $this->tokenCalls);
    }

    public function testApiException(): void
    {
        try {
            $this->call($this->sdk(), 'Fail');
            self::fail('ApiException expected');
        } catch (ApiException $e) {
            self::assertSame(5, $e->getCode());
            self::assertSame('nf', $e->getMessage());
            self::assertSame('st', $e->serverTraceId);
            self::assertSame('/test.Echo/Fail', $e->method);
            self::assertSame($this->server->address(), $e->endpoint);
            self::assertSame($this->metadata()['x-request-id'][0], $e->requestId);
        }
    }

    public function testEmptyIamTokenRejected(): void
    {
        $this->expectException(CredentialsException::class);
        Credentials::iamToken('');
    }

    public function testUndecodableResponseIsApiException(): void
    {
        try {
            $this->call($this->sdk(), 'Garbage');
            self::fail('ApiException expected');
        } catch (ApiException $e) {
            self::assertSame('INTERNAL', $e->codeName());
            self::assertSame('/test.Echo/Garbage', $e->method);
            self::assertSame('st', $e->serverTraceId);
            self::assertSame($this->metadata()['x-request-id'][0], $e->requestId);
            self::assertNotNull($e->getPrevious());
        }
    }

    public function testTimeout(): void
    {
        $start = microtime(true);
        try {
            $this->call($this->sdk(), 'Sleep', new CallOptions(timeout: 0.1));
            self::fail('ApiException expected');
        } catch (ApiException $e) {
            self::assertSame('DEADLINE_EXCEEDED', $e->codeName());
        }
        self::assertLessThan(0.4, microtime(true) - $start);
    }

    public function testTlsIsUsed(): void
    {
        try {
            $this->call($this->sdk(tls: false));
            self::fail('ApiException expected');
        } catch (ApiException $e) {
            self::assertSame('UNAVAILABLE', $e->codeName());
        }
    }

    public function testProviderErrorWrapped(): void
    {
        $provider = new class implements CredentialsProvider {
            public function getToken(): string
            {
                throw new \RuntimeException('boom');
            }
        };
        try {
            $this->call($this->sdk($provider));
            self::fail('CredentialsException expected');
        } catch (CredentialsException $e) {
            self::assertSame('boom', $e->getPrevious()?->getMessage());
        }
    }
}
