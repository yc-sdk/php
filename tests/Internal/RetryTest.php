<?php

declare(strict_types=1);

namespace YcSdk\Tests\Internal;

use Google\Protobuf\StringValue;
use PHPUnit\Framework\TestCase;
use YcSdk\CallOptions;
use YcSdk\CredentialsProvider;
use YcSdk\Exception\ApiException;
use YcSdk\MethodRetry;
use YcSdk\RetryConfig;
use YcSdk\Sdk;
use YcSdk\Tests\Support\FakeServer;
use YcSdk\Throttling;
use YcSdk\TlsOptions;

final class RetryTest extends TestCase
{
    private FakeServer $server;

    protected function setUp(): void
    {
        $this->server = FakeServer::start('retry');
    }

    protected function tearDown(): void
    {
        $this->server->stop();
    }

    private function sdk(?RetryConfig $retry = null): Sdk
    {
        return new Sdk(
            credentials: new class implements CredentialsProvider {
                public function getToken(): string
                {
                    return 'tok';
                }
            },
            endpointOverrides: ['test' => $this->server->address()],
            tls: new TlsOptions(rootCerts: FakeServer::rootCert()),
            retry: $retry ?? new RetryConfig(),
        );
    }

    private function call(Sdk $sdk, int $fail, string $method = 'FailN', ?float $timeout = null): StringValue
    {
        return $sdk->transport()->unary('test.Retry', $method, (new StringValue())->setValue('ping'), StringValue::class, new CallOptions(headers: ['x-fail' => (string) $fail], timeout: $timeout));
    }

    private function attempts(Sdk $sdk, int $fail): int
    {
        $before = count($this->server->calls());
        try {
            $this->call($sdk, $fail);
        } catch (ApiException) {
        }

        return count($this->server->calls()) - $before;
    }

    // Persistent throttling (100 tokens) in tests that need all 4 attempts: with Temporary (6) C-core stops after 3 failures.
    public function testRetriesUntilSuccess(): void
    {
        self::assertSame('ping', $this->call($this->sdk(new RetryConfig(Throttling::Persistent)), 3)->getValue());
        $calls = $this->server->calls();
        self::assertCount(4, $calls);
        self::assertCount(1, array_unique(array_map(static fn(array $c): string => $c['metadata']['x-request-id'][0], $calls)));
        self::assertCount(1, array_unique(array_map(static fn(array $c): string => $c['metadata']['idempotency-key'][0], $calls)));
    }

    public function testExhausted(): void
    {
        try {
            $this->call($this->sdk(new RetryConfig(Throttling::Persistent)), 4);
            self::fail('ApiException expected');
        } catch (ApiException $e) {
            self::assertSame(14, $e->getCode());
        }
        self::assertCount(4, $this->server->calls());
    }

    public function testNonRetriableCode(): void
    {
        try {
            $this->call($this->sdk(), 0, 'Internal');
            self::fail('ApiException expected');
        } catch (ApiException) {
        }
        self::assertCount(1, $this->server->calls());
    }

    public function testMethodMaxAttemptsOne(): void
    {
        try {
            $this->call($this->sdk(new RetryConfig(methods: ['test.Retry/FailN' => new MethodRetry(maxAttempts: 1)])), 1);
            self::fail('ApiException expected');
        } catch (ApiException) {
        }
        self::assertCount(1, $this->server->calls());
    }

    public function testDeadlineCoversAttempts(): void
    {
        $sdk = $this->sdk(new RetryConfig(methods: ['test.Retry' => new MethodRetry(initialBackoff: 1.0, maxBackoff: 1.0)]));
        $start = microtime(true);
        try {
            $this->call($sdk, 99, timeout: 1.5);
            self::fail('ApiException expected');
        } catch (ApiException $e) {
            self::assertSame(4, $e->getCode());
        }
        $elapsed = microtime(true) - $start;
        self::assertGreaterThan(1.4, $elapsed);
        self::assertLessThan(1.9, $elapsed);
    }

    public function testTemporaryBudget(): void
    {
        $sdk = $this->sdk();
        self::assertSame(3, $this->attempts($sdk, 99));
        self::assertSame(1, $this->attempts($sdk, 99));
    }

    public function testBudgetSharedBetweenSdks(): void
    {
        self::assertSame(3, $this->attempts($this->sdk(), 99));
        self::assertSame(1, $this->attempts($this->sdk(), 99));
    }
}
