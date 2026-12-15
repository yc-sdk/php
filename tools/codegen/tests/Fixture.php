<?php

declare(strict_types=1);

namespace YcSdk\Codegen\Tests;

use Google\Protobuf\Internal\FileDescriptorSet;
use YcSdk\Codegen\Protoc;

final class Fixture
{
    /** @var array<string, FileDescriptorSet> */
    private static array $cache = [];

    public static function root(): string
    {
        return dirname(__DIR__, 3);
    }

    public static function protoc(): Protoc
    {
        $dir = self::root() . '/tools/codegen';

        return Protoc::ensure($dir . '/protoc.json', $dir . '/.cache');
    }

    /** @return list<string> */
    public static function includes(string $fixtureRoot): array
    {
        return [$fixtureRoot, self::root() . '/cloudapi', self::root() . '/cloudapi/third_party/googleapis'];
    }

    public static function compile(string $fixtureRoot): FileDescriptorSet
    {
        return self::$cache[$fixtureRoot] ??= self::protoc()->descriptorSet(
            self::includes($fixtureRoot),
            Protoc::targets($fixtureRoot),
        );
    }
}
