<?php

declare(strict_types=1);

namespace YcSdk\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use YcSdk\Exception\ConfigException;
use YcSdk\MethodRetry;
use YcSdk\RetryConfig;
use YcSdk\Sdk;
use YcSdk\Throttling;
use YcSdk\TlsOptions;

final class SdkConfigTest extends TestCase
{
    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function invalidConfigs(): iterable
    {
        yield 'authorization header' => [['headers' => ['Authorization' => 'x']], 'authorization'];
        yield 'bin header' => [['headers' => ['x-a-bin' => 'x']], 'x-a-bin'];
        foreach (['credentials', 'force_new', 'grpc.service_config', 'grpc.service_config_disable_resolution', 'grpc.enable_retries', 'grpc.internal.foo'] as $k) {
            yield "channel option $k" => [['channelOptions' => [$k => 1]], $k];
        }
        yield 'channel option float' => [['channelOptions' => ['grpc.x' => 1.5]], 'grpc.x'];
        yield 'maxAttempts 0' => [['retry' => new RetryConfig(methods: ['a.B' => new MethodRetry(maxAttempts: 0)])], 'maxAttempts'];
        yield 'maxAttempts 6' => [['retry' => new RetryConfig(methods: ['a.B' => new MethodRetry(maxAttempts: 6)])], 'maxAttempts'];
        yield 'backoff 0' => [['retry' => new RetryConfig(methods: ['a.B' => new MethodRetry(initialBackoff: 0.0)])], 'initialBackoff'];
        yield 'maxBackoff 0' => [['retry' => new RetryConfig(methods: ['a.B' => new MethodRetry(maxBackoff: 0.0)])], 'maxBackoff'];
        yield 'bad method key' => [['retry' => new RetryConfig(methods: ['bad key' => new MethodRetry()])], 'bad key'];
        yield 'one-segment key' => [['retry' => new RetryConfig(methods: ['Service' => new MethodRetry()])], 'Service'];
        yield 'unknown code' => [['retry' => new RetryConfig(methods: ['a.B' => new MethodRetry(codes: [99])])], '99'];
        yield 'override without port' => [['endpointOverrides' => ['yandex.cloud' => 'host']], 'host'];
        yield 'header name space' => [['headers' => ['a b' => 'x']], 'a b'];
        yield 'header value newline' => [['headers' => ['x-a' => "v\nw"]], 'x-a'];
        yield 'header value trailing newline' => [['headers' => ['x-a' => "v\n"]], 'x-a'];
        yield 'header value non-string' => [['headers' => ['x-a' => 1]], 'x-a'];
        yield 'codes empty' => [['retry' => new RetryConfig(methods: ['a.B' => new MethodRetry(codes: [])])], 'codes'];
        yield 'codes 0' => [['retry' => new RetryConfig(methods: ['a.B' => new MethodRetry(codes: [0])])], 'codes'];
        yield 'codes string' => [['retry' => new RetryConfig(methods: ['a.B' => new MethodRetry(codes: ['14'])])], 'codes']; // @phpstan-ignore argument.type
        yield 'tiny backoff' => [['retry' => new RetryConfig(methods: ['a.B' => new MethodRetry(initialBackoff: 1e-12)])], 'initialBackoff'];
        yield 'tiny maxBackoff' => [['retry' => new RetryConfig(methods: ['a.B' => new MethodRetry(maxBackoff: 1e-12)])], 'maxBackoff'];
        yield 'method key trailing newline' => [['retry' => new RetryConfig(methods: ["a.B\n" => new MethodRetry()])], 'a.B'];
        yield 'override trailing newline' => [['endpointOverrides' => ['yandex.cloud' => "h:1\n"]], 'h:1'];
        yield 'discoveryUrl no port' => [['discoveryUrl' => 'host'], 'discoveryUrl'];
        yield 'pollInterval 0' => [['pollInterval' => 0.0], 'pollInterval'];
        yield 'pollInterval NAN' => [['pollInterval' => NAN], 'pollInterval'];
        yield 'pollInterval INF' => [['pollInterval' => INF], 'pollInterval'];
    }

    /** @param array<string, mixed> $args */
    #[DataProvider('invalidConfigs')]
    public function testInvalidConfig(array $args, string $needle): void
    {
        try {
            new Sdk(...$args); // @phpstan-ignore argument.type
            self::fail('ConfigException expected');
        } catch (ConfigException $e) {
            self::assertStringContainsString($needle, $e->getMessage());
        }
    }

    #[DoesNotPerformAssertions]
    public function testValidConfigConstructs(): void
    {
        new Sdk(
            discoveryUrl: 'localhost:443',
            endpointOverrides: ['yandex.cloud' => 'localhost:1'],
            tls: new TlsOptions(),
            channelOptions: ['grpc.keepalive_time_ms' => 10000, 'grpc.primary_user_agent' => 'x'],
            headers: ['X-Foo' => 'bar'],
            retry: new RetryConfig(Throttling::Persistent, [
                'yandex.cloud.compute.v1.InstanceService' => new MethodRetry(maxAttempts: 5),
                'yandex.cloud.compute.v1.InstanceService/Get' => new MethodRetry(maxAttempts: 1, codes: [14], initialBackoff: 0.1, maxBackoff: 1.0),
            ]),
            pollInterval: 0.5,
            logger: new NullLogger(),
        );
    }

    public function testPollIntervalGetter(): void
    {
        self::assertSame(0.25, (new Sdk(pollInterval: 0.25))->pollInterval());
        self::assertSame(1.0, (new Sdk())->pollInterval());
    }

    public function testThrottlingTokens(): void
    {
        self::assertSame(8, Throttling::Temporary->maxTokens());
        self::assertSame(100, Throttling::Persistent->maxTokens());
    }

    public function testTracingWithoutOpenTelemetry(): void
    {
        $root = dirname(__DIR__);
        $code = '$l = require ' . var_export($root . '/vendor/autoload.php', true) . ';'
            . '$l->setPsr4("OpenTelemetry\\\\API\\\\", []);'
            . 'try { new YcSdk\Sdk(tracing: true); echo "NO EXCEPTION"; } catch (YcSdk\Exception\ConfigException $e) { echo $e->getMessage(); }';
        $out = shell_exec('ZEND_DONT_UNLOAD_MODULES=1 ' . escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code) . ' 2>&1');
        self::assertIsString($out);
        self::assertStringContainsString('composer require open-telemetry/api', $out);
    }

    #[DoesNotPerformAssertions]
    public function testTracingWithOpenTelemetry(): void
    {
        new Sdk(tracing: true);
    }
}
