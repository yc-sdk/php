<?php

declare(strict_types=1);

namespace YcSdk\Tests;

use PHPUnit\Framework\TestCase;
use YcSdk\CallOptions;
use YcSdk\Credentials;
use YcSdk\Exception\UsageException;
use YcSdk\Sdk;
use YcSdk\Tests\Support\FakeServer;
use YcSdk\TlsOptions;
use YcSdk\Vpc\V1\ListNetworksRequest;
use YcSdk\Vpc\V1\NetworkClient;

final class PaginationTest extends TestCase
{
    private const LIST = '/yandex.cloud.vpc.v1.NetworkService/List';

    private FakeServer $server;
    private NetworkClient $client;

    protected function setUp(): void
    {
        $this->server = FakeServer::start('paging');
        $this->client = new NetworkClient(new Sdk(
            credentials: Credentials::iamToken('t'),
            endpointOverrides: ['yandex.cloud' => $this->server->address()],
            tls: new TlsOptions(rootCerts: FakeServer::rootCert()),
        ));
    }

    protected function tearDown(): void
    {
        $this->server->stop();
    }

    /** @return list<ListNetworksRequest> */
    private function requests(): array
    {
        $out = [];
        foreach ($this->server->calls() as $c) {
            if ($c['method'] === self::LIST) {
                $r = new ListNetworksRequest();
                $r->mergeFromString($c['messages'][0]);
                $out[] = $r;
            }
        }

        return $out;
    }

    public function testListAllAllPages(): void
    {
        $all = iterator_to_array($this->client->listAll(folderId: 'pages', pageSize: 2));
        self::assertSame([0, 1, 2], array_keys($all));
        self::assertSame(['a', 'b', 'c'], array_map(static fn($n) => $n->getName(), $all));
        $reqs = $this->requests();
        self::assertSame(['', 'p2', 'p3'], array_map(static fn($r) => $r->getPageToken(), $reqs));
        foreach ($reqs as $r) {
            self::assertSame(2, $r->getPageSize());
        }
    }

    public function testLazy(): void
    {
        $g = $this->client->listAll(folderId: 'pages');
        self::assertCount(0, $this->requests());
        $g->current();
        self::assertCount(1, $this->requests());
    }

    public function testBreakStopsPaging(): void
    {
        foreach ($this->client->listAll(folderId: 'pages') as $n) {
            break;
        }
        self::assertCount(1, $this->requests());
    }

    public function testRepeatedTokenStops(): void
    {
        iterator_to_array($this->client->listAll(folderId: 'loop'));
        self::assertSame(['', 'same'], array_map(static fn($r) => $r->getPageToken(), $this->requests()));
    }

    public function testOptionsOnEveryPage(): void
    {
        iterator_to_array($this->client->listAll(folderId: 'pages', options: new CallOptions(headers: ['x-t' => 'v'])));
        $calls = array_values(array_filter($this->server->calls(), static fn($c) => $c['method'] === self::LIST));
        self::assertCount(3, $calls);
        foreach ($calls as $c) {
            self::assertSame(['v'], $c['metadata']['x-t'] ?? null);
        }
    }

    public function testResolveIdOnSecondPage(): void
    {
        self::assertSame('id-web', $this->client->resolveId(name: 'web', folderId: 'similar'));
        self::assertSame('name="web"', $this->requests()[0]->getFilter());
    }

    public function testResolveIdEscapesFilter(): void
    {
        try {
            $this->client->resolveId(name: 'a"b\c', folderId: 'none');
            self::fail('UsageException expected');
        } catch (UsageException) {
        }
        self::assertSame('name="a\\"b\\\\c"', $this->requests()[0]->getFilter());
    }

    public function testResolveIdNotFound(): void
    {
        try {
            $this->client->resolveId(name: 'web', folderId: 'none');
            self::fail('UsageException expected');
        } catch (UsageException $e) {
            self::assertStringContainsString('web', $e->getMessage());
            self::assertStringContainsString(self::LIST, $e->getMessage());
            self::assertStringContainsString('"folderId":"none"', $e->getMessage());
            self::assertStringNotContainsString('filter', $e->getMessage());
        }
    }

    public function testResolveIdAmbiguous(): void
    {
        try {
            $this->client->resolveId(name: 'web', folderId: 'dup');
            self::fail('UsageException expected');
        } catch (UsageException $e) {
            self::assertStringContainsString('web', $e->getMessage());
            self::assertStringContainsString('"folderId":"dup"', $e->getMessage());
        }
    }
}
