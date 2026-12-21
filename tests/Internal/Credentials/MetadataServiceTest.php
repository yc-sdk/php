<?php

declare(strict_types=1);

namespace YcSdk\Tests\Internal\Credentials;

use PHPUnit\Framework\TestCase;
use YcSdk\Credentials;
use YcSdk\Exception\CredentialsException;
use YcSdk\Sdk;
use YcSdk\Tests\Support\ArrayCache;
use YcSdk\Tests\Support\HttpServer;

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

    public function testCachedByUrl(): void
    {
        $s = $this->server();
        $url = $s->url('/token');
        $cache = new ArrayCache();
        $sdk = new Sdk(credentials: Credentials::metadataService($url), cache: $cache);
        $c = (new \ReflectionProperty($sdk, 'credentials'))->getValue($sdk);
        self::assertInstanceOf(\YcSdk\CredentialsProvider::class, $c);
        self::assertSame($c->getToken(), $c->getToken());
        self::assertCount(1, $s->requests());
        $stored = $cache->get('yc_sdk.token.' . substr(hash('sha256', $url), 0, 32));
        self::assertIsArray($stored);
        self::assertSame('m', $stored['token']);
    }
}
