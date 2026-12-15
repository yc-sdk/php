<?php

declare(strict_types=1);

namespace YcSdk\Codegen\Tests;

use Google\Protobuf\Internal\FieldDescriptorProto;
use Google\Protobuf\Internal\MethodDescriptorProto;
use PHPUnit\Framework\TestCase;
use YcSdk\Codegen\Options;

final class OptionsTest extends TestCase
{
    private static function fixtureFile(): \Google\Protobuf\Internal\FileDescriptorProto
    {
        $set = Fixture::compile(Fixture::root() . '/tools/codegen/fixtures/options');
        foreach ($set->getFile() as $f) {
            if ($f->getName() === 'yandex/cloud/opts/v1/opts.proto') {
                return $f;
            }
        }
        self::fail('fixture file missing');
    }

    private static function field(string $name): FieldDescriptorProto
    {
        foreach (self::fixtureFile()->getMessageType()[0]->getField() as $f) {
            if ($f->getName() === $name) {
                return $f;
            }
        }
        self::fail("no field $name");
    }

    private static function method(string $name): MethodDescriptorProto
    {
        foreach (self::fixtureFile()->getService()[0]->getMethod() as $m) {
            if ($m->getName() === $name) {
                return $m;
            }
        }
        self::fail("no method $name");
    }

    public function testIsRequired(): void
    {
        self::assertTrue(Options::isRequired(self::field('a')));
        self::assertFalse(Options::isRequired(self::field('b')));
    }

    public function testOperation(): void
    {
        self::assertSame(['metadata' => 'Meta', 'response' => 'Req'], Options::operation(self::method('Full')));
        self::assertSame(['metadata' => '', 'response' => 'google.protobuf.Empty'], Options::operation(self::method('NoMeta')));
        self::assertNull(Options::operation(self::method('Plain')));
    }
}
