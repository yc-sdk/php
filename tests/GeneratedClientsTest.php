<?php

declare(strict_types=1);

namespace YcSdk\Tests;

use PHPUnit\Framework\TestCase;
use YcSdk\CallOptions;
use YcSdk\Compute\V1\DiskClient;
use YcSdk\Compute\V1\Instancegroup\AllocationPolicy;
use YcSdk\Compute\V1\Instancegroup\DeployPolicy;
use YcSdk\Compute\V1\Instancegroup\InstanceGroupClient;
use YcSdk\Compute\V1\Instancegroup\InstanceTemplate;
use YcSdk\Compute\V1\Instancegroup\ScalePolicy;
use YcSdk\Compute\V1\InstanceClient;
use YcSdk\Exception\EndpointException;
use YcSdk\Exception\MissingRequiredFieldException;
use YcSdk\Exception\UsageException;
use YcSdk\Iam\V1\CreateIamTokenRequest;
use YcSdk\Iam\V1\IamTokenClient;
use YcSdk\Sdk;
use YcSdk\TlsOptions;
use YcSdk\Tests\Support\FakeServer;

final class GeneratedClientsTest extends TestCase
{
    private function createGroup(string $folderId): mixed
    {
        return (new InstanceGroupClient(new Sdk(endpointOverrides: ['yandex.cloud' => 'localhost:1'])))->create(
            folderId: $folderId,
            instanceTemplate: new InstanceTemplate(),
            scalePolicy: new ScalePolicy(),
            deployPolicy: new DeployPolicy(),
            allocationPolicy: new AllocationPolicy(),
            serviceAccountId: 'sa',
        );
    }

    public function testMissingRequiredFieldOfRequest(): void
    {
        try {
            $this->createGroup('');
            self::fail('expected exception');
        } catch (MissingRequiredFieldException $e) {
            self::assertSame('yandex.cloud.compute.v1.instancegroup.CreateInstanceGroupRequest', $e->messageName);
            self::assertSame('folder_id', $e->fieldName);
        }
    }

    public function testMissingRequiredFieldOfNestedMessage(): void
    {
        try {
            $this->createGroup('f');
            self::fail('expected exception');
        } catch (MissingRequiredFieldException $e) {
            self::assertSame('yandex.cloud.compute.v1.instancegroup.InstanceTemplate', $e->messageName);
            self::assertSame('platform_id', $e->fieldName);
        }
    }

    public function testListAllMakesNoCallUntilIterated(): void
    {
        $g = (new InstanceClient(new Sdk(endpointOverrides: ['yandex.cloud' => 'localhost:1'])))->listAll(folderId: 'f');
        self::assertInstanceOf(\Generator::class, $g);
    }

    public function testOneofConflict(): void
    {
        try {
            (new DiskClient(new Sdk(endpointOverrides: ['yandex.cloud' => 'localhost:1'])))->create(imageId: 'a', snapshotId: 'b');
            self::fail('expected exception');
        } catch (UsageException $e) {
            self::assertStringContainsString('yandex.cloud.compute.v1.CreateDiskRequest.source', $e->getMessage());
        }
    }

    public function testResolveIdRequiresName(): void
    {
        try {
            (new InstanceClient(new Sdk(endpointOverrides: ['yandex.cloud' => 'localhost:1'])))->resolveId(folderId: 'f', name: '');
            self::fail('expected exception');
        } catch (MissingRequiredFieldException $e) {
            self::assertSame('yandex.cloud.compute.v1.ListInstancesRequest', $e->messageName);
            self::assertSame('name', $e->fieldName);
        }
    }

    public function testOptionsFieldCollisionRenamed(): void
    {
        $params = [];
        foreach ((new \ReflectionMethod(\YcSdk\Cdn\V1\ResourceClient::class, 'create'))->getParameters() as $p) {
            $params[$p->getName()] = $p;
        }

        self::assertArrayHasKey('optionsField', $params);
        $type = $params['options']->getType();
        self::assertInstanceOf(\ReflectionNamedType::class, $type);
        self::assertSame(CallOptions::class, $type->getName());
        self::assertTrue($type->allowsNull());
    }

    public function testHelpersExist(): void
    {
        $class = new \ReflectionClass(InstanceClient::class);
        self::assertTrue($class->hasMethod('listAll'));
        self::assertTrue($class->hasMethod('resolveId'));
    }

    public function testUnaryThroughGeneratedClient(): void
    {
        $server = FakeServer::start('iam');
        $sdk = new Sdk(
            credentials: new class implements \YcSdk\CredentialsProvider {
                public function getToken(): string
                {
                    return 'tok';
                }
            },
            endpointOverrides: ['yandex.cloud' => $server->address()],
            tls: new TlsOptions(rootCerts: FakeServer::rootCert()),
        );
        self::assertSame('t', (new IamTokenClient($sdk))->create(jwt: 'j')->getIamToken());
        $request = new CreateIamTokenRequest();
        $request->mergeFromString($server->calls()[0]['messages'][0]);
        self::assertSame('j', $request->getJwt());
        $server->stop();
    }

    public function testConstructsWithoutOverrides(): void
    {
        self::assertInstanceOf(InstanceClient::class, new InstanceClient(new Sdk()));
    }

    public function testDiscoveryWiring(): void
    {
        $server = FakeServer::start('discovery');
        $sdk = new Sdk(
            credentials: new class implements \YcSdk\CredentialsProvider {
                public function getToken(): string
                {
                    return 'tok';
                }
            },
            discoveryUrl: $server->address(),
            tls: new TlsOptions(rootCerts: FakeServer::rootCert()),
        );
        self::assertSame('c:443', $sdk->resolver()->resolve('yandex.cloud.compute.v1.InstanceService', 'Get'));
        $server->stop();
    }
}
