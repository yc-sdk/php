<?php

declare(strict_types=1);

namespace YcSdk\Tests\Internal;

use PHPUnit\Framework\TestCase;
use YcSdk\Internal\ServiceConfig;
use YcSdk\MethodRetry;
use YcSdk\RetryConfig;
use YcSdk\Throttling;

final class ServiceConfigTest extends TestCase
{
    private const POLICY = ['maxAttempts' => 4, 'initialBackoff' => '0.1s', 'maxBackoff' => '20s', 'backoffMultiplier' => 2, 'retryableStatusCodes' => ['UNAVAILABLE']];

    /** @return array{methodConfig: list<array<string, mixed>>, retryThrottling: array<string, mixed>} */
    private function decode(string $json): array
    {
        /** @var array{methodConfig: list<array<string, mixed>>, retryThrottling: array<string, mixed>} */
        return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    }

    public function testDefault(): void
    {
        self::assertJsonStringEqualsJsonString(json_encode([
            'methodConfig' => [
                ['name' => [new \stdClass()], 'retryPolicy' => self::POLICY],
                ['name' => [['service' => 's.R', 'method' => 'Stream']]],
            ],
            'retryThrottling' => ['maxTokens' => 6, 'tokenRatio' => 0.1],
        ], JSON_THROW_ON_ERROR), ServiceConfig::json(new RetryConfig(), [['s.R', 'Stream']]));
    }

    public function testPersistentThrottling(): void
    {
        $c = $this->decode(ServiceConfig::json(new RetryConfig(Throttling::Persistent), []));
        self::assertSame(['maxTokens' => 100, 'tokenRatio' => 0.1], $c['retryThrottling']);
    }

    public function testMethodOverrideMerges(): void
    {
        $c = $this->decode(ServiceConfig::json(new RetryConfig(methods: ['a.B/Get' => new MethodRetry(maxAttempts: 2, codes: [14, 4])]), []));
        self::assertSame([
            'name' => [['service' => 'a.B', 'method' => 'Get']],
            'retryPolicy' => ['maxAttempts' => 2, 'initialBackoff' => '0.1s', 'maxBackoff' => '20s', 'backoffMultiplier' => 2, 'retryableStatusCodes' => ['UNAVAILABLE', 'DEADLINE_EXCEEDED']],
        ], $c['methodConfig'][1]);
    }

    public function testServiceKey(): void
    {
        $c = $this->decode(ServiceConfig::json(new RetryConfig(methods: ['a.B' => new MethodRetry(maxAttempts: 3)]), []));
        self::assertSame([['service' => 'a.B']], $c['methodConfig'][1]['name']);
    }

    public function testMaxAttemptsOneHasNoPolicy(): void
    {
        $c = $this->decode(ServiceConfig::json(new RetryConfig(methods: ['a.B' => new MethodRetry(maxAttempts: 1)]), []));
        self::assertSame(['name' => [['service' => 'a.B']]], $c['methodConfig'][1]);
    }

    public function testUserEntryForStreamingDropped(): void
    {
        $c = $this->decode(ServiceConfig::json(new RetryConfig(methods: ['s.R/Stream' => new MethodRetry(maxAttempts: 3)]), [['s.R', 'Stream']]));
        self::assertCount(2, $c['methodConfig']);
        self::assertSame(['name' => [['service' => 's.R', 'method' => 'Stream']]], $c['methodConfig'][1]);
    }

    public function testDeterministic(): void
    {
        $a = new MethodRetry(maxAttempts: 2);
        $b = new MethodRetry(maxAttempts: 3);
        self::assertSame(
            ServiceConfig::json(new RetryConfig(methods: ['x.A' => $a, 'y.B' => $b]), []),
            ServiceConfig::json(new RetryConfig(methods: ['y.B' => $b, 'x.A' => $a]), []),
        );
    }
}
