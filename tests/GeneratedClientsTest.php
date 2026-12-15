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
use YcSdk\Exception\MissingRequiredFieldException;
use YcSdk\Exception\UsageException;
use YcSdk\Sdk;

final class GeneratedClientsTest extends TestCase
{
    private function createGroup(string $folderId): mixed
    {
        return (new InstanceGroupClient(new Sdk()))->create(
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

    public function testCallIsStubbed(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Not implemented yet (subproject 3)');
        (new InstanceClient(new Sdk()))->get(instanceId: 'i');
    }

    public function testOneofConflict(): void
    {
        try {
            (new DiskClient(new Sdk()))->create(imageId: 'a', snapshotId: 'b');
            self::fail('expected exception');
        } catch (UsageException $e) {
            self::assertStringContainsString('yandex.cloud.compute.v1.CreateDiskRequest.source', $e->getMessage());
        }
    }

    public function testResolveIdRequiresName(): void
    {
        try {
            (new InstanceClient(new Sdk()))->resolveId(folderId: 'f', name: '');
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
}
