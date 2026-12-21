<?php

declare(strict_types=1);

namespace YcSdk\Codegen\Tests;

use PHPUnit\Framework\TestCase;
use YcSdk\Codegen\GeneratorException;
use YcSdk\Codegen\RuntimeData;

final class RuntimeDataTest extends TestCase
{
    public function testRenderIsLoadableAndSorted(): void
    {
        $args = [['b' => 'x', 'a' => 'y:1'], ['x' => 'h:443'], [['s.B', 'M'], ['s.A', 'N']]];
        $php = RuntimeData::render(...$args);
        self::assertSame($php, RuntimeData::render(...$args));

        $f = tempnam(sys_get_temp_dir(), 'rt');
        self::assertIsString($f);
        file_put_contents($f, $php);
        /** @var array{prefixes: array<string, string>, snapshot: array<string, string>, streaming: list<array{string, string}>} $data */
        $data = require $f;
        unlink($f);

        self::assertSame(['a', 'b'], array_keys($data['prefixes']));
        self::assertSame(['x' => 'h:443'], $data['snapshot']);
        self::assertSame([['s.A', 'N'], ['s.B', 'M']], $data['streaming']);
    }

    public function testBadJsonFails(): void
    {
        $d = sys_get_temp_dir() . '/ycrt' . bin2hex(random_bytes(6));
        mkdir($d);
        file_put_contents("$d/prefixes.json", '{"a": 1}');
        file_put_contents("$d/snapshot.json", '{}');
        try {
            RuntimeData::loadEndpoints($d);
            self::fail('expected GeneratorException');
        } catch (GeneratorException $e) {
            self::assertStringContainsString('prefixes.json', $e->getMessage());
        } finally {
            unlink("$d/prefixes.json");
            unlink("$d/snapshot.json");
            rmdir($d);
        }
    }
}
