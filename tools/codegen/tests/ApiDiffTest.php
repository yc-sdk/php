<?php

declare(strict_types=1);

namespace YcSdk\Codegen\Tests;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use YcSdk\Codegen\ApiDiff;

/**
 * @phpstan-import-type Param from ApiDiff
 * @phpstan-import-type Method from ApiDiff
 * @phpstan-import-type Property from ApiDiff
 * @phpstan-import-type ClassInfo from ApiDiff
 * @phpstan-import-type Dump from ApiDiff
 */
#[CoversClass(ApiDiff::class)]
final class ApiDiffTest extends TestCase
{
    /**
     * @param Dump $old
     * @param Dump $new
     * @param list<string> $expected
     */
    #[DataProvider('changes')]
    public function testBreaks(array $old, array $new, array $expected): void
    {
        self::assertSame($expected, ApiDiff::breaks($old, $new));
    }

    public function testUnion(): void
    {
        self::assertSame(['array<string, list<A|B>>', 'null'], ApiDiff::union('array<string, list<\A|\B>>|null'));
        self::assertSame(['string', 'null'], ApiDiff::union('?string'));
        self::assertSame(['A\B', 'array{a: int|C\D}'], ApiDiff::union('\A\B|array{a: int|\C\D}'));
    }

    /** @return iterable<string, array{Dump, Dump, list<string>}> */
    public static function changes(): iterable
    {
        $a = ['a' => self::param()];
        $ab = ['a' => self::param(), 'b' => self::param()];
        $opt = self::param(optional: true);

        // classes
        yield 'removed class' => [
            ['YcSdk\X' => self::cls(['methods' => ['m' => self::method()], 'constants' => ['C' => '1']])],
            [],
            ['`X` removed'],
        ];
        yield 'new class' => [[], ['YcSdk\X' => self::cls()], []];
        yield 'class became enum, members not compared' => self::one(
            ['methods' => ['m' => self::method()]],
            ['kind' => 'enum', 'final' => true],
            ['`X`: is now an enum'],
        );
        yield 'enum became class' => self::one(['kind' => 'enum'], [], ['`X`: is now a class']);
        yield 'class became interface' => self::one([], ['kind' => 'interface'], ['`X`: is now an interface']);
        yield 'interface became trait' => self::one(['kind' => 'interface'], ['kind' => 'trait'], ['`X`: is now a trait']);
        yield 'became final' => self::one([], ['final' => true], ['`X`: class became final']);
        yield 'no longer final' => self::one(['final' => true], [], []);
        yield 'became abstract' => self::one([], ['abstract' => true], ['`X`: class became abstract']);
        yield 'no longer abstract' => self::one(['abstract' => true], [], []);
        yield 'lost parent and interface' => self::one(
            ['parents' => ['YcSdk\Base', 'Countable']],
            [],
            ['`X`: no longer a `Base`', '`X`: no longer a `Countable`'],
        );
        yield 'gained parent' => self::one([], ['parents' => ['Countable']], []);
        yield 'interface gained a parent' => self::one(
            ['kind' => 'interface'],
            ['kind' => 'interface', 'parents' => ['Countable']],
            ['`X`: now extends `Countable`'],
        );
        yield 'trait follows the class rules' => self::one(
            ['kind' => 'trait', 'methods' => ['m' => self::method($a)]],
            ['kind' => 'trait', 'methods' => ['m' => self::method()]],
            ['`X::m()`: parameter `$a` removed'],
        );

        // methods
        yield 'methods removed' => self::one(
            ['methods' => ['getFoo' => self::method(), 'setFoo' => self::method()]],
            [],
            ['`X`: methods removed: getFoo, setFoo'],
        );
        yield 'new method' => self::one([], ['methods' => ['m' => self::method($a)]], []);
        yield 'method became static' => self::methods(
            self::method(),
            self::method(static: true),
            ['`X::m()`: became static'],
        );
        yield 'method became non-static' => self::methods(
            self::method(static: true),
            self::method(),
            ['`X::m()`: became non-static'],
        );

        // parameters
        yield 'parameter removed' => self::methods(self::method($ab), self::method($a), ['`X::m()`: parameter `$b` removed']);
        yield 'renamed' => self::methods(
            self::method(['a' => $opt]),
            self::method(['b' => $opt]),
            ['`X::m()`: parameter `$a` removed'],
        );
        yield 'new required parameter' => self::methods(self::method($a), self::method($ab), ['`X::m()`: new required parameter `$b`']);
        yield 'new optional parameter' => self::methods(self::method(), self::method(['a' => $opt]), []);
        yield 'new variadic parameter' => self::methods(self::method(), self::method(['a' => self::param(variadic: true)]), []);
        yield 'optional became required' => self::methods(
            self::method(['a' => $opt]),
            self::method($a),
            ['`X::m()`: parameter `$a` became required'],
        );
        yield 'required became optional' => self::methods(
            self::method(['a' => self::param('string', 'string')]),
            self::method(['a' => self::param('?string', 'string|null', optional: true)]),
            [],
        );
        yield 'reordered' => self::methods(self::method($ab), self::method(array_reverse($ab)), []);
        yield 'optional before $options' => self::methods(
            self::method(['a' => self::param(), 'options' => $opt]),
            self::method(['a' => self::param(), 'b' => $opt, 'options' => $opt]),
            [],
        );
        yield 'became by reference' => self::methods(
            self::method($a),
            self::method(['a' => self::param(byRef: true)]),
            ['`X::m()`: parameter `$a`: passing mode changed'],
        );
        yield 'no longer by reference' => self::methods(
            self::method(['a' => self::param(byRef: true)]),
            self::method($a),
            ['`X::m()`: parameter `$a`: passing mode changed'],
        );
        yield 'became variadic' => self::methods(
            self::method($a),
            self::method(['a' => self::param('int', variadic: true, optional: true)]),
            ['`X::m()`: parameter `$a`: passing mode changed'],
        );
        yield 'no longer variadic' => self::methods(
            self::method(['a' => self::param(variadic: true, optional: true)]),
            self::method($a),
            ['`X::m()`: parameter `$a`: passing mode changed'],
        );

        // parameter types
        yield 'param narrowed' => self::params('string|int', 'string', '`string|int` → `string`');
        yield 'param changed' => self::params('string', 'int', '`string` → `int`');
        yield 'param widened' => self::params('string', 'string|int');
        yield 'param widened to mixed' => self::params('string', 'mixed');
        yield 'param narrowed from mixed' => self::params('mixed', 'string', '`mixed` → `string`');
        yield 'param union reordered' => self::params('?string', 'null|string');
        yield 'param gained a native type' => self::params(null, 'string', '`mixed` → `string`');
        yield 'param lost its native type' => self::params('string', null);
        yield 'param gained mixed' => self::params(null, 'mixed');
        yield 'param gained a native type, docs compatible' => self::params(null, 'string', null, 'string', 'string');
        yield 'param gained a native type, docs narrowed' => self::params(null, 'string', '`int|string` → `string`', 'int|string', 'string');
        yield 'param doc narrowed, native same' => self::params('array', 'array', '`list<int|string>|null` → `list<int|string>`', 'list<int|string>|null', 'list<int|string>');
        yield 'param doc widened, native same' => self::params('array', 'array', null, 'list<int>', 'list<int>|null');
        yield 'param native and doc both narrowed print the doc' => self::params('?array', 'array', '`list<int>|null` → `list<int>`', 'list<int>|null', 'list<int>');
        yield 'param native narrowed, doc same' => self::params('?array', 'array', '`?array` → `array`', 'list<int>', 'list<int>');
        yield 'types are printed without the vendor prefix' => self::params('YcSdk\A', 'YcSdk\B', '`A` → `B`');

        // return types
        yield 'return widened' => self::returns('string', 'string|int', '`string` → `string|int`');
        yield 'return changed' => self::returns('string', 'int', '`string` → `int`');
        yield 'return narrowed' => self::returns('string|int', 'string');
        yield 'return widened to mixed' => self::returns('string', 'mixed', '`string` → `mixed`');
        yield 'return narrowed from mixed' => self::returns('mixed', 'string');
        yield 'return lost its native type' => self::returns('string', null, '`string` → `mixed`');
        yield 'return gained a native type' => self::returns(null, 'string');
        yield 'return lost its native type, docs compatible' => self::returns('string', null, null, 'string', 'string');
        yield 'return lost its native type, docs widened' => self::returns('string', null, '`string` → `int|string`', 'string', 'int|string');
        yield 'doc generic changed' => self::returns('OperationHandle', 'OperationHandle', '`OperationHandle<A, B>` → `OperationHandle<A, C>`', 'OperationHandle<A, B>', 'OperationHandle<A, C>');
        yield 'doc only on one side' => self::returns('string', 'string', null, null, 'string');
        yield 'doc dropped' => self::returns('string', 'string', null, 'string', null);
        yield 'native null, doc changed' => self::returns(null, null, '`string` → `int|string`', 'string', 'int|string');

        // protobuf fields
        yield 'field type changed' => self::methods(
            self::method(field: 'repeated .a.Disk disks'),
            self::method(field: 'repeated .b.Disk disks'),
            ['`X::m()`: field type `repeated .a.Disk disks` → `repeated .b.Disk disks`'],
        );
        yield 'field appeared' => self::methods(self::method(), self::method(field: 'string id'), []);
        yield 'field disappeared' => self::methods(self::method(field: 'string id'), self::method(), []);
        yield 'field unchanged' => self::methods(self::method(field: 'string id'), self::method(field: 'string id'), []);

        // constants and cases
        yield 'constant removed' => self::one(['constants' => ['RUNNING' => '2']], [], ['`X`: constant `RUNNING` removed']);
        yield 'constant changed' => self::one(
            ['constants' => ['RUNNING' => '2']],
            ['constants' => ['RUNNING' => '3']],
            ['`X`: constant `RUNNING` changed `2` → `3`'],
        );
        yield 'new constant' => self::one([], ['constants' => ['RUNNING' => '2']], []);

        // properties
        yield 'property removed' => self::one(['properties' => ['x' => self::property()]], [], ['`X`: property `$x` removed']);
        yield 'new property' => self::one([], ['properties' => ['x' => self::property()]], []);
        yield 'property type widened' => self::properties(
            self::property('string'),
            self::property('?string'),
            ['`X`: property `$x`: type `string` → `?string`'],
        );
        yield 'property type narrowed' => self::properties(
            self::property('?string'),
            self::property('string'),
            ['`X`: property `$x`: type `?string` → `string`'],
        );
        yield 'property union reordered' => self::properties(self::property('?string'), self::property('null|string'), []);
        yield 'readonly property narrowed' => self::properties(
            self::property('?string', readonly: true),
            self::property('string', readonly: true),
            [],
        );
        yield 'readonly property widened' => self::properties(
            self::property('string', readonly: true),
            self::property('?string', readonly: true),
            ['`X`: property `$x`: type `string` → `?string`'],
        );
        yield 'property became readonly' => self::properties(
            self::property(),
            self::property(readonly: true),
            ['`X`: property `$x` became readonly'],
        );
        yield 'property no longer readonly' => self::properties(self::property(readonly: true), self::property(), []);
        yield 'property became static' => self::properties(
            self::property(),
            self::property(static: true),
            ['`X::$x`: became static'],
        );
        yield 'property became non-static' => self::properties(
            self::property(static: true),
            self::property(),
            ['`X::$x`: became non-static'],
        );

        // interfaces
        $interface = static fn(array $methods): array => ['kind' => 'interface', 'methods' => $methods];
        yield 'interface method changed, even if compatible' => self::one(
            $interface(['m' => self::method(['a' => self::param('string')])]),
            $interface(['m' => self::method(['a' => self::param('mixed')])]),
            ['`X::m()`: interface method changed'],
        );
        yield 'interface parameters reordered' => self::one(
            $interface(['m' => self::method($ab)]),
            $interface(['m' => self::method(array_reverse($ab))]),
            ['`X::m()`: interface method changed'],
        );
        yield 'interface method added' => self::one(
            $interface([]),
            $interface(['m' => self::method()]),
            ['`X::m()`: interface method added'],
        );
        yield 'interface method removed' => self::one(
            $interface(['m' => self::method()]),
            $interface([]),
            ['`X`: methods removed: m'],
        );
        yield 'interface unchanged' => self::one($interface(['m' => self::method($ab)]), $interface(['m' => self::method($ab)]), []);
        yield 'interface constants and parents follow the common rules' => self::one(
            ['kind' => 'interface', 'parents' => ['Countable'], 'constants' => ['C' => '1']],
            ['kind' => 'interface', 'constants' => ['C' => '1', 'D' => '2']],
            ['`X`: no longer a `Countable`'],
        );

        yield 'sorted by class name' => [
            ['YcSdk\B' => self::cls(), 'YcSdk\A' => self::cls()],
            [],
            ['`A` removed', '`B` removed'],
        ];
    }

    /**
     * @param array<string, mixed> $old
     * @param array<string, mixed> $new
     * @param list<string> $expected
     * @return array{Dump, Dump, list<string>}
     */
    private static function one(array $old, array $new, array $expected): array
    {
        return [['YcSdk\X' => self::cls($old)], ['YcSdk\X' => self::cls($new)], $expected];
    }

    /**
     * @param Method $old
     * @param Method $new
     * @param list<string> $expected
     * @return array{Dump, Dump, list<string>}
     */
    private static function methods(array $old, array $new, array $expected): array
    {
        return self::one(['methods' => ['m' => $old]], ['methods' => ['m' => $new]], $expected);
    }

    /**
     * @param Property $old
     * @param Property $new
     * @param list<string> $expected
     * @return array{Dump, Dump, list<string>}
     */
    private static function properties(array $old, array $new, array $expected): array
    {
        return self::one(['properties' => ['x' => $old]], ['properties' => ['x' => $new]], $expected);
    }

    /** @return array{Dump, Dump, list<string>} */
    private static function params(?string $old, ?string $new, ?string $change = null, ?string $oldDoc = null, ?string $newDoc = null): array
    {
        return self::methods(
            self::method(['a' => self::param($old, $oldDoc)]),
            self::method(['a' => self::param($new, $newDoc)]),
            $change === null ? [] : ['`X::m()`: parameter `$a`: type ' . $change],
        );
    }

    /** @return array{Dump, Dump, list<string>} */
    private static function returns(?string $old, ?string $new, ?string $change = null, ?string $oldDoc = null, ?string $newDoc = null): array
    {
        return self::methods(
            self::method(return: $old, doc: $oldDoc),
            self::method(return: $new, doc: $newDoc),
            $change === null ? [] : ['`X::m()`: return type ' . $change],
        );
    }

    /**
     * @param array<string, mixed> $overrides
     * @return ClassInfo
     */
    private static function cls(array $overrides = []): array
    {
        /** @var ClassInfo */
        return $overrides + [
            'kind' => 'class',
            'final' => false,
            'abstract' => false,
            'parents' => [],
            'methods' => [],
            'constants' => [],
            'properties' => [],
        ];
    }

    /**
     * @param array<string, Param> $params
     * @return Method
     */
    private static function method(array $params = [], bool $static = false, ?string $return = null, ?string $doc = null, ?string $field = null): array
    {
        return ['static' => $static, 'params' => $params, 'return' => $return, 'doc' => $doc, 'field' => $field];
    }

    /** @return Param */
    private static function param(?string $type = 'string', ?string $doc = null, bool $optional = false, bool $variadic = false, bool $byRef = false): array
    {
        return ['type' => $type, 'doc' => $doc, 'optional' => $optional, 'variadic' => $variadic, 'byRef' => $byRef];
    }

    /** @return Property */
    private static function property(?string $type = 'string', bool $readonly = false, bool $static = false): array
    {
        return ['type' => $type, 'readonly' => $readonly, 'static' => $static];
    }
}
