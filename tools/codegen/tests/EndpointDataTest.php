<?php

declare(strict_types=1);

namespace YcSdk\Codegen\Tests;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use YcSdk\Codegen\EndpointData;
use YcSdk\Codegen\GeneratorException;

#[CoversClass(EndpointData::class)]
final class EndpointDataTest extends TestCase
{
    private const OVERRIDES = __DIR__ . '/../endpoints/overrides.json';

    public function testCanonicalFormat(): void
    {
        self::assertSame(
            "{\n  \"prefixes\": {\n    \"a\": \"y\",\n    \"b\": \"x\"\n  },\n  \"unreachable\": {}\n}\n",
            EndpointData::canonical(['prefixes' => ['b' => 'x', 'a' => 'y'], 'unreachable' => []]),
        );
    }

    public function testCanonicalKeepsUnicode(): void
    {
        $out = EndpointData::canonical(['unreachable' => ['a/b' => 'ушёл — 2026-12-23']]);
        self::assertStringContainsString('"a/b": "ушёл — 2026-12-23"', $out);
        self::assertStringNotContainsString('\\', $out);
    }

    public function testCanonicalRoundTripOfCommittedOverrides(): void
    {
        $json = EndpointData::load(self::OVERRIDES);
        /** @var array<string, array<string, string>> $data */
        $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($json, EndpointData::canonical($data));
        $parsed = EndpointData::parseOverrides($json, []);
        self::assertNotEmpty($parsed['prefixes']);
        self::assertNotEmpty($parsed['unreachable']);
    }

    public function testOverridesAllProblemsAtOnce(): void
    {
        $json = '{"extra":{},"unreachable":{},"prefixes":{"z":"ok","a.v1.S.Get":"Bad_Id"}}';
        try {
            EndpointData::parseOverrides($json, ['a.v1.S.Get']);
            self::fail('expected exception');
        } catch (GeneratorException $e) {
            foreach (['extra', 'Bad_Id', 'a.v1.S.Get', 'canonical'] as $part) {
                self::assertStringContainsString($part, $e->getMessage());
            }
        }
    }

    public function testOverridesAcceptsIdAndAddress(): void
    {
        $ok = EndpointData::canonical(['prefixes' => ['x' => 'compute', 'y' => 'h.example:443'], 'unreachable' => []]);
        self::assertSame(['x' => 'compute', 'y' => 'h.example:443'], EndpointData::parseOverrides($ok, [])['prefixes']);

        $this->expectException(GeneratorException::class);
        $this->expectExceptionMessage('h.example:abc');
        EndpointData::parseOverrides(
            EndpointData::canonical(['prefixes' => ['y' => 'h.example:abc'], 'unreachable' => []]),
            [],
        );
    }

    public function testHarvestedValidation(): void
    {
        self::assertSame(['map' => [], 'snapshot' => [], 'missing' => []], EndpointData::parseHarvested("{\n  \"map\": {},\n  \"snapshot\": {}\n}\n"));
        $withMissing = ['map' => [], 'missing' => ['a.v1.S' => 'no rule'], 'snapshot' => []];
        self::assertSame(
            ['map' => [], 'snapshot' => [], 'missing' => ['a.v1.S' => 'no rule']],
            EndpointData::parseHarvested(EndpointData::canonical($withMissing)),
        );

        foreach ([
            EndpointData::canonical(['map' => []]),
            EndpointData::canonical(['map' => ['a' => ''], 'snapshot' => []]),
            '{"snapshot":{},"map":{}}',
            EndpointData::canonical(['map' => [], 'snapshot' => [], 'extra' => []]),
        ] as $bad) {
            try {
                EndpointData::parseHarvested($bad);
                self::fail("expected exception for $bad");
            } catch (GeneratorException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testGoMap(): void
    {
        $src = "package endpoints\nvar m = map{\n\tprotoreflect.FullName(\"yandex.cloud.compute\"):   \"compute\",\n"
            . "\t// protoreflect.FullName(\"yandex.cloud.dead\"): \"dead\",\n}\n";
        self::assertSame(['yandex.cloud.compute' => 'compute'], EndpointData::parseGoMap($src));
    }

    public function testGoMapToleratesTabsAndCrlf(): void
    {
        $src = "x\r\n\tprotoreflect.FullName(\"a.b\"):\t\t\"ab\",\r\n\t//\tprotoreflect.FullName(\"c\"): \"c\",\r\n";
        self::assertSame(['a.b' => 'ab'], EndpointData::parseGoMap($src));
    }

    public function testGoMapNoRules(): void
    {
        $this->expectException(GeneratorException::class);
        $this->expectExceptionMessage('dynamic_endpoints.go: no prefix rules matched, format changed?');
        EndpointData::parseGoMap('package endpoints');
    }

    public function testLoadMissingFileNamesIt(): void
    {
        $this->expectException(GeneratorException::class);
        $this->expectExceptionMessage('/nonexistent/harvested.json');
        EndpointData::load('/nonexistent/harvested.json');
    }

    public function testIsAddress(): void
    {
        self::assertTrue(EndpointData::isAddress('h:1'));
        self::assertFalse(EndpointData::isAddress('compute'));
    }
}
