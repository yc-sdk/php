<?php

declare(strict_types=1);

namespace YcSdk\Codegen\Tests;

use Google\Protobuf\Internal\FileDescriptorProto;
use Google\Protobuf\Internal\FileDescriptorSet;
use Google\Protobuf\Internal\FileOptions;
use PHPUnit\Framework\TestCase;
use YcSdk\Codegen\GeneratorException;
use YcSdk\Codegen\Rewriter;

final class RewriterTest extends TestCase
{
    /** @param list<FileDescriptorProto> $files */
    private static function set(array $files): FileDescriptorSet
    {
        $s = new FileDescriptorSet();
        $s->setFile($files);

        return $s;
    }

    public function testRewritesTargetsOnly(): void
    {
        $opts = new FileOptions();
        $opts->setGoPackage('x/y');
        $t = new FileDescriptorProto(['name' => 'yandex/cloud/compute/v1/disk.proto', 'package' => 'yandex.cloud.compute.v1']);
        $t->setOptions($opts);
        $g = new FileDescriptorProto(['name' => 'google/protobuf/empty.proto', 'package' => 'google.protobuf']);
        $set = self::set([$g, $t]);

        Rewriter::apply($set, ['yandex/cloud/compute/v1/disk.proto']);

        $o = $t->getOptions();
        self::assertNotNull($o);
        self::assertSame('YcSdk\Compute\V1', $o->getPhpNamespace());
        self::assertSame('YcSdk\Compute\V1\GPBMetadata', $o->getPhpMetadataNamespace());
        self::assertSame('x/y', $o->getGoPackage());
        self::assertNull($g->getOptions());
    }

    public function testTwoPackagesInOneFolder(): void
    {
        $set = self::set([
            new FileDescriptorProto(['name' => 'yandex/cloud/compute/v1/a.proto', 'package' => 'p.one']),
            new FileDescriptorProto(['name' => 'yandex/cloud/compute/v1/b.proto', 'package' => 'p.two']),
        ]);

        try {
            Rewriter::apply($set, ['yandex/cloud/compute/v1/a.proto', 'yandex/cloud/compute/v1/b.proto']);
            self::fail('expected exception');
        } catch (GeneratorException $e) {
            self::assertStringContainsString('yandex/cloud/compute/v1', $e->getMessage());
            self::assertStringContainsString('p.one', $e->getMessage());
            self::assertStringContainsString('p.two', $e->getMessage());
        }
    }

    public function testCoreImportingAreaFails(): void
    {
        $set = self::set([
            new FileDescriptorProto([
                'name' => 'yandex/cloud/operation/x.proto',
                'package' => 'yandex.cloud.operation',
                'dependency' => ['yandex/cloud/compute/v1/disk.proto'],
            ]),
            new FileDescriptorProto(['name' => 'yandex/cloud/compute/v1/disk.proto', 'package' => 'yandex.cloud.compute.v1']),
        ]);

        $this->expectException(GeneratorException::class);
        Rewriter::apply($set, ['yandex/cloud/operation/x.proto', 'yandex/cloud/compute/v1/disk.proto']);
    }

    public function testPhpOutUsesRewrittenNamespace(): void
    {
        $dir = Fixture::phpOut(Fixture::root() . '/tools/codegen/fixtures/options');

        self::assertFileExists($dir . '/YcSdk/Opts/V1/Req.php');
        self::assertFileExists($dir . '/YcSdk/Opts/V1/GPBMetadata/Opts.php');
    }
}
