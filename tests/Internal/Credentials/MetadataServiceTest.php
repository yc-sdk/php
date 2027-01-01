<?php

declare(strict_types=1);

namespace YcSdk\Tests\Internal\Credentials;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use YcSdk\Credentials;
use YcSdk\CredentialsProvider;
use YcSdk\Exception\CredentialsException;
use YcSdk\Internal\Credentials\DefaultChain;
use YcSdk\Sdk;
use YcSdk\Tests\Support\ArrayCache;
use YcSdk\Tests\Support\HttpServer;
use YcSdk\Tests\Support\RecordingLogger;

final class MetadataServiceTest extends TestCase
{
    private ?HttpServer $server = null;

    protected function tearDown(): void
    {
        $this->server?->stop();
    }

    /** @param array<string, mixed> $config */
    private function server(array $config = []): HttpServer
    {
        return $this->server = HttpServer::start(__DIR__ . '/../../Support/metadata-router.php', $config);
    }

    public function testToken(): void
    {
        $s = $this->server();
        self::assertSame('m', Credentials::metadataService($s->url('/token'))->getToken());
        self::assertCount(1, $s->requests());
        self::assertSame('Google', $s->requests()[0]['headers']['metadata-flavor']);
    }

    public function testRetries5xx(): void
    {
        $s = $this->server(['fail' => 2]);
        self::assertSame('m', Credentials::metadataService($s->url('/token'))->getToken());
        self::assertCount(3, $s->requests());
    }

    public function testGivesUpAfterFive(): void
    {
        $s = $this->server(['fail' => 100]);
        try {
            Credentials::metadataService($s->url('/token'))->getToken();
            self::fail('CredentialsException expected');
        } catch (CredentialsException) {
        }
        self::assertCount(5, $s->requests());
    }

    public function testNoRetryOn404(): void
    {
        $s = $this->server(['fail' => 100, 'failStatus' => 404]);
        try {
            Credentials::metadataService($s->url('/token'))->getToken();
            self::fail('CredentialsException expected');
        } catch (CredentialsException) {
        }
        self::assertCount(1, $s->requests());
    }

    public function testInvalidJson(): void
    {
        $s = $this->server(['body' => 'not json']);
        $this->expectException(CredentialsException::class);
        Credentials::metadataService($s->url('/token'))->getToken();
    }

    private function bound(CredentialsProvider $credentials, ArrayCache $cache, ?RecordingLogger $logger = null): CredentialsProvider
    {
        $sdk = new Sdk(credentials: $credentials, cache: $cache, logger: $logger);
        $bound = (new \ReflectionProperty($sdk, 'credentials'))->getValue($sdk);
        self::assertInstanceOf(CredentialsProvider::class, $bound);

        return $bound;
    }

    public function testCachedInMemoryOnly(): void
    {
        $s = $this->server();
        $cache = new ArrayCache();
        $c = $this->bound(Credentials::metadataService($s->url('/token')), $cache);
        self::assertSame(['m', 'm'], [$c->getToken(), $c->getToken()]);
        self::assertCount(1, $s->requests());
        self::assertSame([], $cache->data);
    }

    /** @return iterable<string, array{\Closure(string): CredentialsProvider}> */
    public static function providers(): iterable
    {
        yield 'metadataService' => [Credentials::metadataService(...)];
        yield 'default chain' => [static fn(string $url): CredentialsProvider => new DefaultChain($url)];
    }

    /** @param \Closure(string): CredentialsProvider $make */
    #[DataProvider('providers')]
    public function testSharedCacheIsNotUsed(\Closure $make): void
    {
        putenv('YC_IAM_TOKEN');
        putenv('YC_SERVICE_ACCOUNT_KEY_FILE');
        // The metadata URL is the same on every VM, the service account is not.
        $s = $this->server(['body' => '{"access_token":"vm-A","expires_in":3600}']);
        $url = $s->url('/token');
        $cache = new ArrayCache();
        self::assertSame('vm-A', $this->bound($make($url), $cache)->getToken());
        $s->configure(['body' => '{"access_token":"vm-B","expires_in":3600}']);
        self::assertSame('vm-B', $this->bound($make($url), $cache)->getToken());
        self::assertSame([], $cache->data);

        // An entry written by a version that did share it.
        $old = ['yc_sdk.token.' . substr(hash('sha256', $url), 0, 32) => ['token' => 'vm-A', 'expiresAt' => time() + 3600]];
        $cache->data = $old;
        self::assertSame('vm-B', $this->bound($make($url), $cache)->getToken());
        self::assertSame($old, $cache->data);
    }

    public function testRefreshFailureKeepsLiveToken(): void
    {
        $s = $this->server(['body' => '{"access_token":"live","expires_in":200}']);
        $logger = new RecordingLogger();
        $c = $this->bound(Credentials::metadataService($s->url('/token')), new ArrayCache(), $logger);
        self::assertSame('live', $c->getToken());
        $s->configure(['status' => 404]);
        self::assertSame('live', $c->getToken());
        self::assertCount(2, $s->requests());
        self::assertSame('warning', $logger->records[0][0]);
    }
}
