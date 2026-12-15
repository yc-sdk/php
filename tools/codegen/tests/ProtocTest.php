<?php

declare(strict_types=1);

namespace YcSdk\Codegen\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use YcSdk\Codegen\GeneratorException;
use YcSdk\Codegen\Protoc;

final class ProtocTest extends TestCase
{
    /** @return iterable<int, array{string, string, string}> */
    public static function platforms(): iterable
    {
        yield ['Darwin', 'arm64', 'osx-aarch_64'];
        yield ['Darwin', 'x86_64', 'osx-x86_64'];
        yield ['Linux', 'x86_64', 'linux-x86_64'];
        yield ['Linux', 'aarch64', 'linux-aarch_64'];
        yield ['Linux', 'arm64', 'linux-aarch_64'];
    }

    #[DataProvider('platforms')]
    public function testPlatform(string $os, string $machine, string $expected): void
    {
        self::assertSame($expected, Protoc::platform($os, $machine));
    }

    public function testPlatformRejectsWindows(): void
    {
        $this->expectException(GeneratorException::class);
        Protoc::platform('Windows', 'x86_64');
    }

    public function testVerifyRejectsWrongChecksum(): void
    {
        $f = tempnam(sys_get_temp_dir(), 'ycv');
        self::assertNotFalse($f);
        file_put_contents($f, 'abc');
        $actual = hash('sha256', 'abc');
        try {
            Protoc::verify($f, 'deadbeef');
            self::fail('expected exception');
        } catch (GeneratorException $e) {
            self::assertStringContainsString('deadbeef', $e->getMessage());
            self::assertStringContainsString($actual, $e->getMessage());
        } finally {
            unlink($f);
        }
    }

    public function testEnsureGivesWorkingProtoc(): void
    {
        $protoc = Fixture::protoc();
        $protoc->run(['--version']);
        self::assertFileExists($protoc->includeDir() . '/google/protobuf/empty.proto');
    }

    public function testTargetsAreSortedRelativePaths(): void
    {
        self::assertSame(
            ['yandex/cloud/opts/v1/opts.proto'],
            Protoc::targets(Fixture::root() . '/tools/codegen/fixtures/options'),
        );
    }
}
