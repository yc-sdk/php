<?php

declare(strict_types=1);

namespace YcSdk\Tests;

use Google\Protobuf\Any;
use Google\Rpc\ErrorInfo;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use YcSdk\CallOptions;
use YcSdk\Credentials;
use YcSdk\Exception\ApiException;
use YcSdk\Exception\OperationException;
use YcSdk\Exception\OperationTimeoutException;
use YcSdk\Exception\UsageException;
use YcSdk\Operation\Operation;
use YcSdk\Operation\OperationClient;
use YcSdk\Sdk;
use YcSdk\Tests\Support\FakeServer;
use YcSdk\TlsOptions;
use YcSdk\Vpc\V1\CreateNetworkMetadata;
use YcSdk\Vpc\V1\Network;
use YcSdk\Vpc\V1\NetworkClient;

final class OperationHandleTest extends TestCase
{
    private FakeServer $server;

    protected function setUp(): void
    {
        $this->server = FakeServer::start('operation');
    }

    protected function tearDown(): void
    {
        $this->server->stop();
    }

    private function sdk(float $pollInterval = 0.05): Sdk
    {
        return new Sdk(
            credentials: Credentials::iamToken('t'),
            endpointOverrides: ['yandex.cloud' => $this->server->address()],
            tls: new TlsOptions(rootCerts: FakeServer::rootCert()),
            pollInterval: $pollInterval,
        );
    }

    /** @return \YcSdk\OperationHandle<mixed, mixed> */
    private function create(string $name, ?Sdk $sdk = null): \YcSdk\OperationHandle
    {
        return (new NetworkClient($sdk ?? $this->sdk()))->create(folderId: 'f', name: $name);
    }

    private function journal(string $method): int
    {
        return \count(array_filter($this->server->calls(), static fn(array $c): bool => $c['method'] === $method));
    }

    private function gets(): int
    {
        return $this->journal('/yandex.cloud.operation.OperationService/Get');
    }

    public function testGetters(): void
    {
        $op = $this->create('never');
        self::assertSame('never', $op->id());
        self::assertSame('create', $op->description());
        self::assertSame(1700000000, $op->createdAt()?->getSeconds());
        self::assertFalse($op->done());
        $m = $op->metadata();
        self::assertInstanceOf(CreateNetworkMetadata::class, $m);
        self::assertSame('net1', $m->getNetworkId());
        self::assertInstanceOf(Operation::class, $op->raw());
    }

    public function testAlreadyDoneDoesNotPoll(): void
    {
        $r = $this->create('done-now')->wait();
        self::assertInstanceOf(Network::class, $r);
        self::assertSame('net1', $r->getId());
        self::assertSame(0, $this->gets());
    }

    public function testWaitPolls(): void
    {
        $op = $this->create('done-after-2');
        $r = $op->wait();
        self::assertInstanceOf(Network::class, $r);
        self::assertSame('net1', $r->getId());
        self::assertSame(2, $this->gets());
        self::assertTrue($op->done());
        self::assertTrue($op->raw()->getDone());
    }

    public function testSecondWaitDoesNotPoll(): void
    {
        $op = $this->create('done-after-2');
        $first = $op->wait();
        $second = $op->wait();
        self::assertEquals($first, $second);
        self::assertSame(2, $this->gets());
    }

    public function testDefaultPollIntervalFromSdk(): void
    {
        $op = $this->create('done-after-2', $this->sdk(0.3));
        $t = microtime(true);
        $op->wait();
        self::assertGreaterThanOrEqual(0.6, microtime(true) - $t);
    }

    public function testOperationError(): void
    {
        try {
            $this->create('fails')->wait();
            self::fail('expected OperationException');
        } catch (OperationException $e) {
            self::assertSame(9, $e->getCode());
            self::assertSame('boom', $e->getMessage());
            self::assertSame('fails', $e->operationId);
            $d = $e->decodedDetails()[0];
            self::assertInstanceOf(ErrorInfo::class, $d);
            self::assertSame('R', $d->getReason());
        }
    }

    public function testTimeout(): void
    {
        $op = $this->create('never');
        $t = microtime(true);
        try {
            $op->wait(timeout: 0.3);
            self::fail('expected OperationTimeoutException');
        } catch (OperationTimeoutException $e) {
            self::assertSame('never', $e->operationId);
        }
        self::assertLessThan(0.6, microtime(true) - $t);
    }

    public function testGetDeadlineClippedToRemaining(): void
    {
        $op = $this->create('slow');
        $t = microtime(true);
        try {
            $op->wait(pollInterval: 0.05, timeout: 0.3);
            self::fail('expected OperationTimeoutException');
        } catch (OperationTimeoutException $e) {
            $p = $e->getPrevious();
            self::assertInstanceOf(ApiException::class, $p);
            self::assertSame(4, $p->getCode());
        }
        self::assertLessThan(0.8, microtime(true) - $t);
    }

    public function testGetDeadlineWithoutTimeoutPropagates(): void
    {
        $this->expectException(ApiException::class);
        $this->expectExceptionCode(4);
        $this->create('deadline')->wait();
    }

    public function testTypedWaitIsNonNull(): void
    {
        // No null-check: PHPStan max flags a regression to `Network|null`.
        $id = (new NetworkClient($this->sdk()))->create(folderId: 'f', name: 'done-now')->wait()->getId();
        self::assertSame('net1', $id);
    }

    public function testCancelKeepsHeaders(): void
    {
        $c = $this->create('never')->cancel(new CallOptions(headers: ['x-trace' => 'abc']));
        self::assertTrue($c->done());
        $calls = array_values(array_filter(
            $this->server->calls(),
            static fn(array $c): bool => $c['method'] === '/yandex.cloud.operation.OperationService/Cancel',
        ));
        self::assertSame(['abc'], $calls[0]['metadata']['x-trace']);
    }

    public function testGetErrorPropagates(): void
    {
        $this->expectException(ApiException::class);
        $this->expectExceptionCode(5);
        $this->create('gone')->wait();
    }

    /** @return iterable<string, array{float|null, float|null}> */
    public static function invalidWaitArguments(): iterable
    {
        yield 'interval 0' => [0.0, null];
        yield 'interval -1' => [-1.0, null];
        yield 'timeout 0' => [null, 0.0];
        yield 'timeout -1' => [null, -1.0];
        yield 'interval NAN' => [NAN, null];
        yield 'interval INF' => [INF, null];
        yield 'timeout NAN' => [null, NAN];
    }

    #[DataProvider('invalidWaitArguments')]
    public function testInvalidWaitArguments(?float $interval, ?float $timeout): void
    {
        $op = $this->create('never');
        try {
            $op->wait($interval, $timeout);
            self::fail('expected UsageException');
        } catch (UsageException) {
            self::assertSame(0, $this->gets());
        }
    }

    public function testEmptyResponseIsNull(): void
    {
        self::assertSame([null], [(new NetworkClient($this->sdk()))->delete(networkId: 'x')->wait()]);
    }

    public function testUnannotatedIsAny(): void
    {
        $op = (new OperationClient($this->sdk()))->get(operationId: 'done-after-2');
        self::assertInstanceOf(Any::class, $op->metadata());
        $r = $op->wait();
        self::assertInstanceOf(Any::class, $r);
        self::assertStringEndsWith('Network', $r->getTypeUrl());
    }

    public function testBadMetadataIsLazy(): void
    {
        $op = $this->create('bad-metadata');
        try {
            $op->metadata();
            self::fail('expected ApiException');
        } catch (ApiException $e) {
            self::assertSame(13, $e->getCode());
            self::assertSame('/yandex.cloud.vpc.v1.NetworkService/Create', $e->method);
            self::assertNotNull($e->getPrevious());
        }
    }

    public function testBadResponse(): void
    {
        $this->expectException(ApiException::class);
        $this->expectExceptionCode(13);
        $this->create('bad-response')->wait();
    }

    public function testDoneWithoutResponse(): void
    {
        $this->expectException(ApiException::class);
        $this->expectExceptionCode(13);
        $this->create('no-response')->wait();
    }

    public function testCancelReturnsNewHandle(): void
    {
        $op = $this->create('never');
        $c = $op->cancel();
        self::assertNotSame($op, $c);
        self::assertTrue($c->done());
        self::assertFalse($op->done());
        try {
            $c->wait();
            self::fail('expected OperationException');
        } catch (OperationException $e) {
            self::assertSame(1, $e->getCode());
        }
        self::assertSame(1, $this->journal('/yandex.cloud.operation.OperationService/Cancel'));
    }
}
