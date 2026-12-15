<?php

declare(strict_types=1);

namespace YcSdk\Codegen\Tests;

use Google\Protobuf\Internal\FileDescriptorSet;
use YcSdk\Codegen\Protoc;
use YcSdk\Codegen\Rewriter;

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

    /** @var array<string, string> */
    private static array $phpOut = [];

    public static function compile(string $fixtureRoot): FileDescriptorSet
    {
        return self::$cache[$fixtureRoot] ??= self::protoc()->descriptorSet(
            self::includes($fixtureRoot),
            Protoc::targets($fixtureRoot),
        );
    }

    public static function phpOut(string $fixtureRoot): string
    {
        if (isset(self::$phpOut[$fixtureRoot])) {
            return self::$phpOut[$fixtureRoot];
        }
        // compile() caches and Rewriter is idempotent, so reusing the cached set is fine
        $set = self::compile($fixtureRoot);
        $targets = Protoc::targets($fixtureRoot);
        Rewriter::apply($set, $targets);
        $dir = sys_get_temp_dir() . '/ycphp' . bin2hex(random_bytes(6));
        mkdir($dir);
        self::protoc()->phpOut($set, $targets, $dir);
        register_shutdown_function(static fn() => self::rmrf($dir));

        return self::$phpOut[$fixtureRoot] = $dir;
    }

    private static function rmrf(string $dir): void
    {
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            if ($f instanceof \SplFileInfo) {
                $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
            }
        }
        rmdir($dir);
    }
}
