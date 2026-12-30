<?php

declare(strict_types=1);

namespace YcSdk\Tests\Internal;

use PHPUnit\Framework\TestCase;
use Psr\SimpleCache\CacheInterface;
use YcSdk\Exception\ApiException;
use YcSdk\Exception\EndpointException;
use YcSdk\Internal\EndpointResolver;
use YcSdk\Sdk;
use YcSdk\Tests\Support\ArrayCache;
use YcSdk\Tests\Support\RecordingLogger;

final class EndpointResolverTest extends TestCase
{
    private int $calls = 0;
    private RecordingLogger $logger;

    /**
     * @param array<string, string> $overrides
     * @param array<string, string> $prefixes
     * @param array<string, string> $snapshot
     * @param array<string, string>|\Closure(): array<string, string> $discover
     */
    private function resolver(array $overrides = [], array $prefixes = [], array $snapshot = [], array|\Closure $discover = [], string $url = Sdk::DEFAULT_DISCOVERY_URL, ?CacheInterface $cache = null): EndpointResolver
    {
        $this->calls = 0;
        $this->logger = new RecordingLogger();
        /** @var \Closure(): array<string, string> $fn */
        $fn = $discover instanceof \Closure ? $discover : static fn(): array => $discover;

        return new EndpointResolver($url, $overrides, $prefixes, $snapshot, function () use ($fn): array {
            ++$this->calls;

            return $fn();
        }, $cache, $this->logger);
    }

    private static function unavailable(): ApiException
    {
        return new ApiException(14, 'down', 'rid', null, '/a.B/C', 'h:443');
    }

    public function testLongestOverrideWins(): void
    {
        $r = $this->resolver(['yandex.cloud.compute' => 'a:1', 'yandex.cloud.compute.v1.InstanceService' => 'b:2']);
        self::assertSame('b:2', $r->resolve('yandex.cloud.compute.v1.InstanceService', 'Get'));
        self::assertSame('a:1', $r->resolve('yandex.cloud.compute.v1.DiskService', 'Get'));
    }

    public function testOverrideRespectsSegmentBoundary(): void
    {
        $this->expectException(EndpointException::class);
        $this->resolver(['yandex.cloud.comp' => 'a:1'])->resolve('yandex.cloud.compute.v1.InstanceService', 'Get');
    }

    public function testEndpointServiceGoesToDiscoveryUrl(): void
    {
        $r = $this->resolver(url: 'my:443');
        self::assertSame('my:443', $r->resolve('yandex.cloud.endpoint.ApiEndpointService', 'List'));
        self::assertSame(0, $this->calls);
    }

    public function testPrefixWalk(): void
    {
        $r = $this->resolver([], [
            'yandex.cloud.compute' => 'compute',
            'yandex.cloud.kms.v1.SymmetricCryptoService' => 'kms-crypto',
            'speechkit.stt.v3' => 'stt.api.cloud.yandex.net:443',
            'yandex.cloud.x.v1.S.M' => 'm:1',
        ], [], ['compute' => 'compute.api.cloud.yandex.net:443', 'kms-crypto' => 'kms.yandex:443']);
        self::assertSame('compute.api.cloud.yandex.net:443', $r->resolve('yandex.cloud.compute.v1.InstanceService', 'Get'));
        self::assertSame('kms.yandex:443', $r->resolve('yandex.cloud.kms.v1.SymmetricCryptoService', 'Encrypt'));
        self::assertSame('stt.api.cloud.yandex.net:443', $r->resolve('speechkit.stt.v3.Recognizer', 'RecognizeStreaming'));
        self::assertSame('m:1', $r->resolve('yandex.cloud.x.v1.S', 'M'));
    }

    public function testDiscoveryCalledOnce(): void
    {
        $r = $this->resolver([], ['yandex.cloud.compute' => 'compute'], [], ['compute' => 'c:1']);
        $r->resolve('yandex.cloud.compute.v1.A', 'X');
        $r->resolve('yandex.cloud.compute.v1.A', 'Y');
        $r->resolve('yandex.cloud.compute.v1.B', 'Z');
        self::assertSame(1, $this->calls);
    }

    public function testDiscoveryCachedInPsr16(): void
    {
        $cache = new ArrayCache();
        $p = ['yandex.cloud.compute' => 'compute'];
        $this->resolver([], $p, [], ['compute' => 'c:1'], cache: $cache)->resolve('yandex.cloud.compute.v1.A', 'X');
        $first = $this->calls;
        $r = $this->resolver([], $p, [], ['compute' => 'zzz:9'], cache: $cache);
        self::assertSame('c:1', $r->resolve('yandex.cloud.compute.v1.A', 'X'));
        self::assertSame([1, 0], [$first, $this->calls]);
        $key = 'yc_sdk.endpoints.' . substr(hash('sha256', 'api.cloud.yandex.net:443'), 0, 32);
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_.]{1,64}$/D', $key, 'PSR-16 guaranteed key alphabet and length');
        self::assertSame(['compute' => 'c:1'], $cache->data[$key]);
        self::assertSame(3600, $cache->ttl[$key]);
    }

    public function testGarbageDiscoveryCacheIsMiss(): void
    {
        $key = 'yc_sdk.endpoints.' . substr(hash('sha256', 'api.cloud.yandex.net:443'), 0, 32);
        foreach ([false, 'str', []] as $garbage) {
            $cache = new ArrayCache();
            $cache->data[$key] = $garbage;
            $r = $this->resolver([], ['yandex.cloud.compute' => 'compute'], [], ['compute' => 'c:1'], cache: $cache);
            self::assertSame('c:1', $r->resolve('yandex.cloud.compute.v1.A', 'X'));
            self::assertSame(1, $this->calls);
        }
    }

    public function testCacheExceptionIsWarning(): void
    {
        $cache = new ArrayCache();
        $cache->throw = true;
        $r = $this->resolver([], ['yandex.cloud.compute' => 'compute'], [], ['compute' => 'c:1'], cache: $cache);
        self::assertSame('c:1', $r->resolve('yandex.cloud.compute.v1.A', 'X'));
        self::assertContains('warning', array_column($this->logger->records, 0));
    }

    public function testFallbackToSnapshotOnDefaultUrl(): void
    {
        $r = $this->resolver([], ['yandex.cloud.compute' => 'compute'], ['compute' => 's:443'], static fn() => throw self::unavailable());
        self::assertSame('s:443', $r->resolve('yandex.cloud.compute.v1.A', 'X'));
        self::assertSame('s:443', $r->resolve('yandex.cloud.compute.v1.A', 'Y'));
        self::assertCount(1, $this->logger->records);
        self::assertSame('warning', $this->logger->records[0][0]);
    }

    public function testNoFallbackOnCustomUrl(): void
    {
        $r = $this->resolver([], ['yandex.cloud.compute' => 'compute'], ['compute' => 's:443'], static fn() => throw self::unavailable(), 'my:443');
        try {
            $r->resolve('yandex.cloud.compute.v1.A', 'X');
            self::fail('expected EndpointException');
        } catch (EndpointException $e) {
            self::assertInstanceOf(ApiException::class, $e->getPrevious());
        }
    }

    public function testIdMissingFromDiscovery(): void
    {
        $r = $this->resolver([], ['yandex.cloud.compute' => 'compute'], [], []);
        $this->expectException(EndpointException::class);
        $this->expectExceptionMessage('compute');
        $r->resolve('yandex.cloud.compute.v1.A', 'X');
    }

    public function testEmptyDiscoveryIsNotRemembered(): void
    {
        $cache = new ArrayCache();
        $tables = [[], ['compute' => 'c:1']];
        $r = $this->resolver([], ['yandex.cloud.compute' => 'compute'], [], static function () use (&$tables): array {
            return array_shift($tables) ?? [];
        }, cache: $cache);
        try {
            $r->resolve('yandex.cloud.compute.v1.A', 'X');
            self::fail('expected EndpointException');
        } catch (EndpointException) {
        }
        self::assertSame([], $cache->data);
        self::assertSame('c:1', $r->resolve('yandex.cloud.compute.v1.A', 'X'));
        self::assertSame(2, $this->calls);
    }

    public function testAssertResolvable(): void
    {
        $r = $this->resolver(['yandex.cloud.o' => 'o:1'], ['yandex.cloud.x.v1.S.M' => 'm:1']);
        $r->assertResolvable('yandex.cloud.x.v1.S');
        $r->assertResolvable('yandex.cloud.o.v1.S');
        $r->assertResolvable('yandex.cloud.endpoint.ApiEndpointService');
        self::assertSame(0, $this->calls);
        try {
            $r->assertResolvable('yandex.cloud.none.v1.S');
            self::fail('expected EndpointException');
        } catch (EndpointException $e) {
            self::assertStringContainsString('endpointOverrides', $e->getMessage());
        }
    }
}
