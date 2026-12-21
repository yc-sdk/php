<?php

declare(strict_types=1);

namespace YcSdk\Tests\Internal;

use PHPUnit\Framework\TestCase;
use YcSdk\Endpoint\ListApiEndpointsRequest;
use YcSdk\Exception\ApiException;
use YcSdk\Internal\Discovery;
use YcSdk\Sdk;
use YcSdk\Tests\Support\FakeServer;
use YcSdk\TlsOptions;

final class DiscoveryTest extends TestCase
{
    private FakeServer $server;

    protected function setUp(): void
    {
        $this->server = FakeServer::start('discovery');
    }

    protected function tearDown(): void
    {
        $this->server->stop();
    }

    /** @param array<string, string> $headers */
    private function sdk(array $headers = []): Sdk
    {
        return new Sdk(
            discoveryUrl: $this->server->address(),
            tls: new TlsOptions(rootCerts: FakeServer::rootCert()),
            headers: $headers,
        );
    }

    public function testFetchAllPages(): void
    {
        $table = Discovery::fetch($this->sdk()->transport());

        self::assertSame(['compute' => 'c:443', 'kms-crypto' => 'k:443'], $table);
        $calls = $this->server->calls();
        self::assertCount(2, $calls);
        foreach ($calls as $call) {
            self::assertSame('/yandex.cloud.endpoint.ApiEndpointService/List', $call['method']);
            self::assertArrayNotHasKey('authorization', $call['metadata']);
        }
        $second = new ListApiEndpointsRequest();
        $second->mergeFromString($calls[1]['messages'][0]);
        self::assertSame('p2', $second->getPageToken());
    }

    public function testRepeatedPageTokenStopsPaging(): void
    {
        $table = Discovery::fetch($this->sdk(['x-loop' => '1'])->transport());

        self::assertSame(['compute' => 'c:443', 'kms-crypto' => 'k:443'], $table);
        self::assertCount(2, $this->server->calls());
    }

    public function testDeadline(): void
    {
        $start = microtime(true);
        try {
            Discovery::fetch($this->sdk(['x-sleep' => '1'])->transport());
            self::fail('expected ApiException');
        } catch (ApiException $e) {
            self::assertSame('DEADLINE_EXCEEDED', $e->codeName());
        }
        self::assertLessThan(3.5, microtime(true) - $start);
    }

    public function testSdkResolverUsesDiscovery(): void
    {
        $sdk = $this->sdk();

        self::assertSame($this->server->address(), $sdk->resolver()->resolve('yandex.cloud.endpoint.ApiEndpointService', 'List'));
    }
}
