<?php

declare(strict_types=1);

namespace YcSdk\Tests\Internal;

use Google\Protobuf\StringValue;
use OpenTelemetry\API\Globals;
use OpenTelemetry\API\Trace\Propagation\TraceContextPropagator;
use OpenTelemetry\Context\ScopeInterface;
use OpenTelemetry\SDK\Sdk as OtelSdk;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use YcSdk\Credentials;
use YcSdk\CredentialsProvider;
use YcSdk\Exception\ApiException;
use YcSdk\Internal\Transport;
use YcSdk\Sdk;
use YcSdk\Tests\Support\ArrayCache;
use YcSdk\Tests\Support\FakeServer;
use YcSdk\TlsOptions;

final class TracingTest extends TestCase
{
    private ?FakeServer $server = null;
    private InMemoryExporter $exporter;
    private ScopeInterface $scope;

    protected function setUp(): void
    {
        $this->exporter = new InMemoryExporter();
        $this->scope = OtelSdk::builder()
            ->setTracerProvider(new TracerProvider(new SimpleSpanProcessor($this->exporter)))
            ->setPropagator(TraceContextPropagator::getInstance())
            ->setAutoShutdown(false)
            ->buildAndRegisterGlobal();
    }

    protected function tearDown(): void
    {
        $this->scope->detach();
        Globals::reset();
        $this->server?->stop();
    }

    private function sdk(bool $tracing = true, ?CredentialsProvider $credentials = null, string $scenario = 'transport'): Sdk
    {
        $this->server = FakeServer::start($scenario);
        return new Sdk(
            credentials: $credentials ?? new class implements CredentialsProvider {
                public function getToken(): string
                {
                    return 'tok';
                }
            },
            endpointOverrides: ['test' => $this->server()->address(), 'yandex.cloud.iam' => $this->server()->address()],
            tls: new TlsOptions(rootCerts: FakeServer::rootCert()),
            tracing: $tracing,
            cache: new ArrayCache(),
        );
    }

    /** @return list<SpanDataInterface> */
    private function spans(): array
    {
        /** @var list<SpanDataInterface> */
        return array_values($this->exporter->getSpans());
    }

    private function server(): FakeServer
    {
        return $this->server ?? throw new \LogicException('sdk() first');
    }

    private static function str(string $s): StringValue
    {
        return (new StringValue())->setValue($s);
    }

    public function testUnarySpan(): void
    {
        $this->sdk()->transport()->unary('test.Echo', 'Unary', self::str('p'), StringValue::class, null);
        $spans = $this->spans();
        self::assertCount(1, $spans);
        $s = $spans[0];
        self::assertSame('test.Echo/Unary', $s->getName());
        self::assertSame(\OpenTelemetry\API\Trace\SpanKind::KIND_CLIENT, $s->getKind());
        $port = (int) substr($this->server()->address(), (int) strrpos($this->server()->address(), ':') + 1);
        self::assertSame([
            'rpc.system' => 'grpc',
            'rpc.service' => 'test.Echo',
            'rpc.method' => 'Unary',
            'server.address' => 'localhost',
            'server.port' => $port,
            'rpc.grpc.status_code' => 0,
        ], $s->getAttributes()->toArray());
        $tp = $this->server()->calls()[0]['metadata']['traceparent'][0] ?? '';
        self::assertStringContainsString($s->getTraceId(), $tp);
        self::assertStringContainsString($s->getSpanId(), $tp);
    }

    public function testErrorSpan(): void
    {
        try {
            $this->sdk()->transport()->unary('test.Echo', 'Fail', self::str('p'), StringValue::class, null);
            self::fail('ApiException expected');
        } catch (ApiException) {
        }
        $s = $this->spans()[0];
        self::assertSame(5, $s->getAttributes()->get('rpc.grpc.status_code'));
        self::assertSame(\OpenTelemetry\API\Trace\StatusCode::STATUS_ERROR, $s->getStatus()->getCode());
    }

    /** @param \Closure(Transport): mixed $call */
    #[DataProvider('undecodableCalls')]
    public function testUndecodableMessageEndsInternal(\Closure $call): void
    {
        try {
            $call($this->sdk(scenario: 'stream')->transport());
            self::fail('ApiException expected');
        } catch (ApiException $e) {
            self::assertSame(13, $e->getCode());
        }
        self::assertCount(1, $this->spans());
        self::assertSame(13, $this->spans()[0]->getAttributes()->get('rpc.grpc.status_code'));
        self::assertSame(\OpenTelemetry\API\Trace\StatusCode::STATUS_ERROR, $this->spans()[0]->getStatus()->getCode());
    }

    /** @return iterable<string, array{\Closure(Transport): mixed}> */
    public static function undecodableCalls(): iterable
    {
        yield 'unary' => [static fn(Transport $t): StringValue => $t->unary('test.S', 'Garbage', self::str('q'), StringValue::class, null)];
        yield from StreamingTest::streamingCalls();
    }

    public function testStreamSpanEndsWithStream(): void
    {
        $stream = $this->sdk(scenario: 'stream')->transport()->serverStreaming('test.S', 'Three', self::str('q'), StringValue::class, null);
        $n = 0;
        foreach ($stream as $_) {
            self::assertCount(0, $this->spans());
            ++$n;
        }
        self::assertSame(3, $n);
        self::assertCount(1, $this->spans());
        self::assertSame(0, $this->spans()[0]->getAttributes()->get('rpc.grpc.status_code'));
    }

    public function testStreamBreakEndsCancelled(): void
    {
        $stream = $this->sdk(scenario: 'stream')->transport()->serverStreaming('test.S', 'Infinite', self::str('q'), StringValue::class, null);
        foreach ($stream as $_) {
            break;
        }
        unset($stream, $_);
        self::assertSame(1, $this->spans()[0]->getAttributes()->get('rpc.grpc.status_code'));
    }

    public function testUniteratedStreamEndsCancelled(): void
    {
        $stream = $this->sdk(scenario: 'stream')->transport()->serverStreaming('test.S', 'Infinite', self::str('q'), StringValue::class, null);
        self::assertCount(0, $this->spans());
        unset($stream);
        self::assertCount(1, $this->spans());
        self::assertSame(1, $this->spans()[0]->getAttributes()->get('rpc.grpc.status_code'));
    }

    public function testRealCancelledStatusRecorded(): void
    {
        try {
            $this->sdk(scenario: 'stream')->transport()->unary('test.S', 'Cancelled', self::str('p'), StringValue::class, null);
            self::fail('ApiException expected');
        } catch (ApiException $e) {
            self::assertSame(1, $e->getCode());
        }
        self::assertSame(1, $this->spans()[0]->getAttributes()->get('rpc.grpc.status_code'));
    }

    public function testServerStreamRealCancelledStatus(): void
    {
        try {
            iterator_to_array($this->sdk(scenario: 'stream')->transport()->serverStreaming('test.S', 'Cancelled', self::str('q'), StringValue::class, null));
            self::fail('ApiException expected');
        } catch (ApiException) {
        }
        self::assertSame(1, $this->spans()[0]->getAttributes()->get('rpc.grpc.status_code'));
    }

    public function testInternalCallsTraced(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048]);
        self::assertNotFalse($key);
        openssl_pkey_export($key, $pem);
        $sdk = $this->sdk(true, Credentials::serviceAccountKey(['id' => 'k', 'service_account_id' => 'sa', 'private_key' => $pem]), 'iam');
        $provider = (new \ReflectionProperty($sdk, 'credentials'))->getValue($sdk);
        self::assertInstanceOf(CredentialsProvider::class, $provider);
        self::assertSame('t', $provider->getToken());
        $names = array_map(static fn($s) => $s->getName(), $this->spans());
        self::assertContains('yandex.cloud.iam.v1.IamTokenService/Create', $names);
    }

    public function testNoSecretsInSpans(): void
    {
        $this->sdk()->transport()->unary('test.Echo', 'Unary', self::str('p'), StringValue::class, null);
        foreach ($this->spans() as $s) {
            foreach ($s->getAttributes()->toArray() as $v) {
                self::assertStringNotContainsString('tok', \is_scalar($v) ? (string) $v : '');
            }
        }
    }

    public function testDisabledByDefault(): void
    {
        $this->sdk(false)->transport()->unary('test.Echo', 'Unary', self::str('p'), StringValue::class, null);
        self::assertCount(0, $this->spans());
        self::assertArrayNotHasKey('traceparent', $this->server()->calls()[0]['metadata']);
    }
}
