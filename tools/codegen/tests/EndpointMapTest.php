<?php

declare(strict_types=1);

namespace YcSdk\Codegen\Tests;

use Google\Protobuf\Internal\FileDescriptorProto;
use Google\Protobuf\Internal\FileDescriptorSet;
use Google\Protobuf\Internal\MethodDescriptorProto;
use Google\Protobuf\Internal\ServiceDescriptorProto;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use YcSdk\Codegen\EndpointData;
use YcSdk\Codegen\EndpointMap;
use YcSdk\Codegen\GeneratorException;
use YcSdk\Codegen\Protoc;
use YcSdk\Codegen\Resolution;

#[CoversClass(EndpointMap::class)]
#[CoversClass(Resolution::class)]
final class EndpointMapTest extends TestCase
{
    private const NONE = ['prefixes' => [], 'unreachable' => []];

    /**
     * @param array<string, string> $map
     * @param array<string, string> $snapshot
     * @return array{map: array<string, string>, snapshot: array<string, string>, missing: array<string, string>}
     */
    private static function h(array $map, array $snapshot = []): array
    {
        return ['map' => $map, 'snapshot' => $snapshot, 'missing' => []];
    }

    /**
     * @param list<string> $names
     * @return array<string, array{probe: string, methods: list<string>}>
     */
    private static function svc(array $names): array
    {
        return array_fill_keys($names, ['probe' => 'Get', 'methods' => []]);
    }

    /**
     * @param array<string, string> $prefixes
     * @param array<string, string> $unreachable
     * @return array{prefixes: array<string, string>, unreachable: array<string, string>}
     */
    private static function o(array $prefixes = [], array $unreachable = []): array
    {
        return ['prefixes' => $prefixes, 'unreachable' => $unreachable];
    }

    public function testServicesFromFixture(): void
    {
        $root = Fixture::root() . '/tools/codegen/fixtures/ok';
        $services = EndpointMap::services(Fixture::compile($root), Protoc::targets($root));

        self::assertArrayHasKey('yandex.cloud.sample.v1.WidgetService', $services);
        self::assertArrayHasKey('yandex.cloud.sample.v1.Echo', $services);
        self::assertSame('Say', $services['yandex.cloud.sample.v1.Echo']['probe']);
        self::assertSame('Create', $services['yandex.cloud.iam.v1.IamTokenService']['probe']);
        self::assertSame(['yandex.cloud.iam.v1.IamTokenService.Create'], $services['yandex.cloud.iam.v1.IamTokenService']['methods']);
    }

    public function testServicesPickAndSkip(): void
    {
        $method = static fn(string $n, bool $c, bool $s): MethodDescriptorProto => (new MethodDescriptorProto())->setName($n)->setClientStreaming($c)->setServerStreaming($s);
        $set = (new FileDescriptorSet())->setFile([
            self::file('t.proto', 't.v1', [
                (new ServiceDescriptorProto())->setName('S')->setMethod([$method('Watch', false, true), $method('Get', false, false)]),
                (new ServiceDescriptorProto())->setName('B')->setMethod([$method('Chat', true, true)]),
            ]),
            self::file('e.proto', 'yandex.cloud.endpoint', [(new ServiceDescriptorProto())->setName('ApiEndpointService')->setMethod([$method('List', false, false)])]),
        ]);

        $services = EndpointMap::services($set, ['t.proto', 'e.proto']);

        self::assertSame('Get', $services['t.v1.S']['probe']);
        self::assertSame('Chat', $services['t.v1.B']['probe']);
        self::assertArrayNotHasKey('yandex.cloud.endpoint.ApiEndpointService', $services);
        self::assertSame([], EndpointMap::services($set, ['other.proto']));
    }

    /** @param list<ServiceDescriptorProto> $services */
    private static function file(string $name, string $pkg, array $services): FileDescriptorProto
    {
        return (new FileDescriptorProto())->setName($name)->setPackage($pkg)->setService($services);
    }

    public function testMatchSegmentBoundary(): void
    {
        self::assertNull(EndpointMap::match('a.bc.S', ['a.b' => 'x']));
        self::assertSame('a.b', EndpointMap::match('a.b.S', ['a' => 'x', 'a.b' => 'y']));
    }

    public function testShortOverrideBeatsDeepGoRule(): void
    {
        $r = EndpointMap::resolve(
            'yandex.cloud.ai.foundation_models.v1.TextGenerationService',
            self::o(['yandex.cloud.ai.foundation_models' => 'llm']),
            self::h(['yandex.cloud.ai.foundation_models.v1' => 'ai-foundatation-models'], ['llm' => 'llm.h:443']),
        );

        self::assertSame('llm.h:443', $r->address);
        self::assertSame('yandex.cloud.ai.foundation_models', $r->rule);
    }

    public function testDeepOverrideNextToParentGoRule(): void
    {
        $o = self::o(['a.v1.S2' => 'h2:443']);
        $h = self::h(['a' => 'id1'], ['id1' => 'h1:443']);
        $services = self::svc(['a.v1.S1', 'a.v1.S2']);

        self::assertSame('id1', EndpointMap::resolve('a.v1.S1', $o, $h)->value);
        self::assertSame('h2:443', EndpointMap::resolve('a.v1.S2', $o, $h)->value);
        self::assertSame(
            ['prefixes' => ['a' => 'id1', 'a.v1.S2' => 'h2:443'], 'snapshot' => ['id1' => 'h1:443']],
            EndpointMap::fold($services, $o, $h),
        );
    }

    public function testCheckListsAllFailures(): void
    {
        try {
            EndpointMap::check(self::svc(['x.v1.A', 'y.v1.B']), self::NONE, self::h(['y' => 'gone']));
            self::fail('expected failure');
        } catch (GeneratorException $e) {
            self::assertSame(
                "Endpoint resolve gate failed:\n  x.v1.A: no rule\n  y.v1.B: id \"gone\" is not in snapshot\n"
                . 'Add a rule to tools/codegen/endpoints/overrides.json (prefixes) or list the service in unreachable',
                $e->getMessage(),
            );
        }
    }

    public function testUnreachablePassesGate(): void
    {
        $o = self::o([], ['x.v1' => 'down']);
        $services = self::svc(['x.v1.A']);
        $h = self::h([]);

        EndpointMap::check($services, $o, $h);
        self::assertSame(['prefixes' => [], 'snapshot' => []], EndpointMap::fold($services, $o, $h));
        self::assertTrue(EndpointMap::isUnreachable('x.v1.A', $o));
        self::assertFalse(EndpointMap::isUnreachable('x.v2.A', $o));
    }

    public function testUnreachableWithWorkingRuleStaysInMap(): void
    {
        $o = self::o([], ['x.v1.A' => 'down']);
        $h = self::h(['x' => 'id1'], ['id1' => 'h:443']);

        self::assertSame(
            ['prefixes' => ['x' => 'id1'], 'snapshot' => ['id1' => 'h:443']],
            EndpointMap::fold(self::svc(['x.v1.A']), $o, $h),
        );
    }

    public function testFoldKeepsDeadRuleUnderParent(): void
    {
        $o = self::o([], ['a.v1.Dead' => 'down']);
        $h = self::h(['a' => 'id1', 'a.v1.Dead' => 'gone'], ['id1' => 'h:443']);

        self::assertSame(
            ['prefixes' => ['a' => 'id1', 'a.v1.Dead' => 'gone'], 'snapshot' => ['id1' => 'h:443']],
            EndpointMap::fold(self::svc(['a.v1.Live', 'a.v1.Dead']), $o, $h),
        );
    }

    public function testFoldDropsDeadRuleWithoutParent(): void
    {
        $o = self::o([], ['a.v1.Dead' => 'down']);
        $h = self::h(['a.v1.Dead' => 'gone'], ['id1' => 'h:443']);

        self::assertSame(
            ['prefixes' => [], 'snapshot' => []],
            EndpointMap::fold(self::svc(['a.v1.Dead']), $o, $h),
        );
    }

    public function testMissingPassesGateAndKeepsDeadRuleUnderParent(): void
    {
        $h = ['missing' => ['a.v1.Dead' => 'id "gone" is not in snapshot']] + self::h(['a' => 'id1', 'a.v1.Dead' => 'gone'], ['id1' => 'h:443']);
        $services = self::svc(['a.v1.Live', 'a.v1.Dead']);

        EndpointMap::check($services, self::NONE, $h);
        self::assertSame(['a' => 'id1', 'a.v1.Dead' => 'gone'], EndpointMap::fold($services, self::NONE, $h)['prefixes']);
    }

    public function testMissingComputation(): void
    {
        $services = self::svc(['x.v1.Listed', 'x.v1.Lost', 'x.v1.New', 'x.v1.Ok']);
        $o = self::o([], ['x.v1.Listed' => 'down']);
        $h = self::h(['x.v1.Ok' => 'h:443']);
        $previous = self::h(['x.v1.Lost' => 'h:443']);

        self::assertSame(['x.v1.New' => 'no rule'], EndpointMap::missing($services, $o, $h, $previous));
        self::assertSame([], EndpointMap::missing($services, $o, $h, null));
    }

    public function testFoldDropsUnusedRulesAndIds(): void
    {
        $o = self::o(['b.v1.S' => 'direct:443']);
        $h = self::h(['a' => 'id1', 'unused' => 'id2'], ['id1' => 'h1:443', 'id2' => 'h2:443']);

        self::assertSame(
            ['prefixes' => ['a' => 'id1', 'b.v1.S' => 'direct:443'], 'snapshot' => ['id1' => 'h1:443']],
            EndpointMap::fold(self::svc(['a.v1.S', 'b.v1.S']), $o, $h),
        );
    }

    public function testCommittedOverridesHaveNoMethodKeys(): void
    {
        $root = Fixture::root();
        $targets = array_values(array_filter(Protoc::targets($root . '/cloudapi'), static fn(string $f): bool => str_starts_with($f, 'yandex/')));
        $set = Fixture::protoc()->descriptorSet([$root . '/cloudapi', $root . '/cloudapi/third_party/googleapis'], $targets);
        $methods = array_merge(...array_column(EndpointMap::services($set, $targets), 'methods'));

        $parsed = EndpointData::parseOverrides(EndpointData::load($root . '/tools/codegen/endpoints/overrides.json'), $methods);
        self::assertArrayHasKey('unreachable', $parsed);
    }
}
