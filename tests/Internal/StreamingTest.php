<?php

declare(strict_types=1);

namespace YcSdk\Tests\Internal;

use Google\Protobuf\StringValue;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use YcSdk\CredentialsProvider;
use YcSdk\Exception\ApiException;
use YcSdk\Exception\MissingRequiredFieldException;
use YcSdk\Internal\ServiceStub;
use YcSdk\Internal\Transport;
use YcSdk\Sdk;
use YcSdk\Tests\Support\FakeServer;
use YcSdk\TlsOptions;

final class StreamingTest extends TestCase
{
    private FakeServer $server;

    protected function setUp(): void
    {
        $this->server = FakeServer::start('stream');
    }

    protected function tearDown(): void
    {
        $this->server->stop();
    }

    private function sdk(): Sdk
    {
        return new Sdk(
            credentials: new class implements CredentialsProvider {
                public function getToken(): string
                {
                    return 'tok';
                }
            },
            endpointOverrides: ['test' => $this->server->address(), 'speechkit' => $this->server->address()],
            tls: new TlsOptions(rootCerts: FakeServer::rootCert()),
        );
    }

    private static function str(string $s): StringValue
    {
        return (new StringValue())->setValue($s);
    }

    public function testServerStreaming(): void
    {
        $stream = $this->sdk()->transport()->serverStreaming('test.S', 'Three', self::str('q'), StringValue::class, null);
        self::assertSame(['1', '2', '3'], array_map(static fn(StringValue $m): string => $m->getValue(), iterator_to_array($stream, false)));
        self::assertArrayNotHasKey('idempotency-key', $this->server->calls()[0]['metadata']);
    }

    public function testErrorDuringIteration(): void
    {
        $got = [];
        try {
            foreach ($this->sdk()->transport()->serverStreaming('test.S', 'TwoThenFail', self::str('q'), StringValue::class, null) as $m) {
                $got[] = $m->getValue();
            }
            self::fail('ApiException expected');
        } catch (ApiException $e) {
            self::assertSame(13, $e->getCode());
            self::assertNotSame('', (string) $e->requestId);
        }
        self::assertSame(['1', '2'], $got);
    }

    public function testValidationAtCallNotIteration(): void
    {
        $stub = new ServiceStub($this->sdk(), 'test.S', [StringValue::class => ['google.protobuf.StringValue', [['value', 'getValue', true, false]]]]);
        $this->expectException(MissingRequiredFieldException::class);
        try {
            $stub->serverStreaming('Three', new StringValue(), StringValue::class, null);
        } finally {
            self::assertCount(0, $this->server->calls());
        }
    }

    public function testBreakCancelsStream(): void
    {
        $sdk = $this->sdk();
        $stream = $sdk->transport()->serverStreaming('test.S', 'Infinite', self::str('q'), StringValue::class, null);
        foreach ($stream as $_) {
            break;
        }
        unset($stream, $_);
        $start = microtime(true);
        $r = $sdk->transport()->unary('test.S', 'Unary', self::str('u'), StringValue::class, null);
        self::assertSame('u', $r->getValue());
        self::assertLessThan(1.0, microtime(true) - $start);

        $cancelled = false;
        for ($i = 0; $i < 50 && !$cancelled; ++$i) {
            $cancelled = $this->server->calls()[0]['cancelled'];
            $cancelled || usleep(100_000);
        }
        self::assertTrue($cancelled);
    }

    public function testClientStreaming(): void
    {
        $r = $this->sdk()->transport()->clientStreaming('test.S', 'Sum', [self::str('a'), self::str('bb'), self::str('ccc')], StringValue::class, null);
        self::assertSame('6', $r->getValue());
    }

    public function testBidi(): void
    {
        $bidi = $this->sdk()->transport()->bidi('test.S', 'Echo', StringValue::class, StringValue::class, null);
        $bidi->write(self::str('x'));
        self::assertSame('x', $bidi->read()?->getValue());
        $bidi->write(self::str('y'));
        self::assertSame('y', $bidi->read()?->getValue());
        $bidi->writesDone();
        self::assertNull($bidi->read());
    }

    public function testBidiError(): void
    {
        $bidi = $this->sdk()->transport()->bidi('test.S', 'Fail9', StringValue::class, StringValue::class, null);
        $bidi->write(self::str('x'));
        try {
            $bidi->read();
            self::fail('ApiException expected');
        } catch (ApiException $e) {
            self::assertSame(9, $e->getCode());
        }
    }

    public function testBidiCancel(): void
    {
        $bidi = $this->sdk()->transport()->bidi('test.S', 'Echo', StringValue::class, StringValue::class, null);
        $bidi->cancel();
        try {
            $bidi->read();
            self::fail('ApiException expected');
        } catch (ApiException $e) {
            self::assertSame(1, $e->getCode());
        }
    }

    public function testServerStreamTraceIdFromInitialMetadata(): void
    {
        try {
            iterator_to_array($this->sdk()->transport()->serverStreaming('test.S', 'FailTraced', self::str('q'), StringValue::class, null));
            self::fail('ApiException expected');
        } catch (ApiException $e) {
            self::assertSame(13, $e->getCode());
            self::assertSame("st1", $e->serverTraceId);
        }
    }

    public function testBidiMisuse(): void
    {
        $bidi = $this->sdk()->transport()->bidi('test.S', 'Echo', StringValue::class, StringValue::class, null);
        $bidi->writesDone();
        try {
            $bidi->write(self::str('x'));
            self::fail('UsageException expected');
        } catch (\YcSdk\Exception\UsageException) {
        }
        $this->expectException(\YcSdk\Exception\UsageException::class);
        $bidi->writesDone();
    }

    /** @param \Closure(Transport): mixed $call */
    #[DataProvider('streamingCalls')]
    public function testUndecodableMessageIsApiException(\Closure $call): void
    {
        try {
            $call($this->sdk()->transport());
            self::fail('ApiException expected');
        } catch (ApiException $e) {
            self::assertSame('INTERNAL', $e->codeName());
            self::assertSame('/test.S/Garbage', $e->method);
            self::assertNotNull($e->getPrevious());
        }
    }

    /** @return iterable<string, array{\Closure(Transport): mixed}> */
    public static function streamingCalls(): iterable
    {
        yield 'server' => [static fn(Transport $t): array => iterator_to_array($t->serverStreaming('test.S', 'Garbage', self::str('q'), StringValue::class, null))];
        yield 'client' => [static fn(Transport $t): StringValue => $t->clientStreaming('test.S', 'Garbage', [self::str('q')], StringValue::class, null)];
        yield 'bidi' => [static function (Transport $t): ?StringValue {
            $bidi = $t->bidi('test.S', 'Garbage', StringValue::class, StringValue::class, null);
            $bidi->write(self::str('q'));

            return $bidi->read();
        }];
    }

    public function testStreamingNotRetried(): void
    {
        try {
            iterator_to_array($this->sdk()->transport()->serverStreaming('speechkit.stt.v3.AsyncRecognizer', 'GetRecognition', self::str('q'), StringValue::class, null));
            self::fail('ApiException expected');
        } catch (ApiException $e) {
            self::assertSame(14, $e->getCode());
        }
        self::assertCount(1, $this->server->calls());
    }
}
