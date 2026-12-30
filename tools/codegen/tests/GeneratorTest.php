<?php

declare(strict_types=1);

namespace YcSdk\Codegen\Tests;

use PHPUnit\Framework\TestCase;
use YcSdk\Codegen\AreaGraph;
use YcSdk\Codegen\EndpointData;
use YcSdk\Codegen\EndpointMap;
use YcSdk\Codegen\Generator;
use YcSdk\Codegen\GeneratorException;
use YcSdk\Codegen\Protoc;

final class GeneratorTest extends TestCase
{
    /** @var list<string> */
    private array $tmp = [];

    protected function tearDown(): void
    {
        foreach ($this->tmp as $d) {
            self::rmrf($d);
        }
        $this->tmp = [];
    }

    private function tmpDir(): string
    {
        $d = sys_get_temp_dir() . '/ycgen' . bin2hex(random_bytes(6));
        mkdir($d);

        return $this->tmp[] = $d;
    }

    private static function rmrf(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            if ($f instanceof \SplFileInfo) {
                $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
            }
        }
        rmdir($dir);
    }

    /** @return array{Generator, string} */
    private function generator(string $fixture = 'ok', ?string $out = null, ?string $src = null, ?string $endpoints = null): array
    {
        $root = Fixture::root();
        $out ??= $this->tmpDir() . '/generated';
        $vendor = [$root . '/vendor/google/protobuf/src', $root . '/vendor/google/common-protos/src'];
        $g = new Generator(
            Fixture::protoc(),
            $root . '/tools/codegen/fixtures/' . $fixture,
            [$root . '/cloudapi', $root . '/cloudapi/third_party/googleapis'],
            $src ?? $this->tmpDir(),
            $out,
            $vendor,
            $endpoints ?? $root . '/tools/codegen/fixtures/endpoints',
        );

        return [$g, $out];
    }

    /** @return array<string, string> relative path => content */
    private static function snapshot(string $dir): array
    {
        $r = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $f) {
            if ($f instanceof \SplFileInfo && $f->isFile()) {
                $r[substr($f->getPathname(), strlen($dir) + 1)] = (string) file_get_contents($f->getPathname());
            }
        }
        ksort($r);

        return $r;
    }

    public function testGeneratesCoreAndAreas(): void
    {
        [$g, $out] = $this->generator();
        $stats = $g->run();

        foreach (['core/Iam/V1/IamTokenClient.php', 'core/Iam/V1/GPBMetadata/IamTokenService.php', 'areas/Iam/V1/Key.php', 'areas/Sample/V1/WidgetClient.php', 'areas/Sample/V1/Widget/Color.php'] as $f) {
            self::assertFileExists("$out/$f");
        }
        self::assertSame(
            AreaGraph::render(['iam' => ['dir' => 'Iam', 'deps' => []], 'sample' => ['dir' => 'Sample', 'deps' => ['iam']]]),
            file_get_contents("$out/areas.php"),
        );
        self::assertSame(['areas' => 2, 'clients' => 4, 'files' => count(self::snapshot($out))], $stats);
    }

    public function testRuntimeStreamingMethods(): void
    {
        [$g, $out] = $this->generator();
        $g->run();
        /** @var array{prefixes: array<string, string>, snapshot: array<string, string>, streaming: list<array{string, string}>} $data */
        $data = require "$out/runtime.php";

        self::assertSame(['yandex.cloud' => 'cloud'], $data['prefixes']);
        self::assertSame(['cloud' => 'cloud.example:443'], $data['snapshot']);
        self::assertSame([
            ['yandex.cloud.sample.v1.CasesService', 'Streamed'],
            ['yandex.cloud.sample.v1.WidgetService', 'Chat'],
            ['yandex.cloud.sample.v1.WidgetService', 'Upload'],
            ['yandex.cloud.sample.v1.WidgetService', 'Watch'],
        ], $data['streaming']);
    }

    public function testDeterministic(): void
    {
        [$g1, $o1] = $this->generator();
        [$g2, $o2] = $this->generator();
        $g1->run();
        $g2->run();

        self::assertSame(self::snapshot($o1), self::snapshot($o2));
    }

    public function testStaleOutputIsRemoved(): void
    {
        [$g, $out] = $this->generator();
        mkdir("$out/areas/Stale", 0777, true);
        file_put_contents("$out/areas/Stale/X.php", '<?php');

        $g->run();

        self::assertFileDoesNotExist("$out/areas/Stale/X.php");
        self::assertDirectoryDoesNotExist("$out/areas/Stale");
    }

    public function testFailedRunLeavesOutputUntouched(): void
    {
        [$g, $out] = $this->generator('bad/client_class');
        mkdir($out);
        file_put_contents("$out/marker", 'x');

        try {
            $g->run();
            self::fail('expected GeneratorException');
        } catch (GeneratorException) {
            self::assertSame(['marker' => 'x'], self::snapshot($out));
        }
    }

    public function testResolveGateFailureKeepsOutput(): void
    {
        $ep = $this->tmpDir();
        file_put_contents("$ep/overrides.json", "{\n  \"prefixes\": {},\n  \"unreachable\": {}\n}\n");
        file_put_contents("$ep/harvested.json", "{\n  \"map\": {},\n  \"snapshot\": {}\n}\n");
        [$g, $out] = $this->generator('ok', null, null, $ep);
        mkdir($out);
        file_put_contents("$out/marker", 'x');

        try {
            $g->run();
            self::fail('expected GeneratorException');
        } catch (GeneratorException $e) {
            self::assertStringContainsString('Endpoint resolve gate failed', $e->getMessage());
            self::assertStringContainsString('no rule', $e->getMessage());
            self::assertSame(['marker' => 'x'], self::snapshot($out));
        }
    }

    public function testServicesInMissingDoNotBlockGeneration(): void
    {
        $root = Fixture::root() . '/tools/codegen/fixtures/ok';
        $services = EndpointMap::services(Fixture::compile($root), Protoc::targets($root));
        $ep = $this->tmpDir();
        file_put_contents("$ep/overrides.json", "{\n  \"prefixes\": {},\n  \"unreachable\": {}\n}\n");
        file_put_contents("$ep/harvested.json", EndpointData::canonical([
            'map' => [],
            'missing' => array_fill_keys(array_keys($services), 'no rule'),
            'snapshot' => [],
        ]));
        [$g, $out] = $this->generator('ok', null, null, $ep);

        $g->run();

        self::assertNotSame([], self::snapshot($out));
    }

    public function testMethodKeyInOverridesIsRejected(): void
    {
        $ep = $this->tmpDir();
        copy(__DIR__ . '/../fixtures/endpoints/harvested.json', "$ep/harvested.json");
        file_put_contents("$ep/overrides.json", EndpointData::canonical([
            'prefixes' => ['yandex.cloud.iam.v1.IamTokenService.Create' => 'cloud'],
            'unreachable' => [],
        ]));
        [$g, $out] = $this->generator('ok', null, null, $ep);
        mkdir($out);
        file_put_contents("$out/marker", 'x');

        try {
            $g->run();
            self::fail('expected GeneratorException');
        } catch (GeneratorException $e) {
            self::assertStringContainsString('yandex.cloud.iam.v1.IamTokenService.Create', $e->getMessage());
            self::assertStringContainsString("$ep/overrides.json: prefixes key", $e->getMessage());
            self::assertStringNotContainsString('overrides.json: overrides.json', $e->getMessage());
            self::assertSame(['marker' => 'x'], self::snapshot($out));
        }
    }

    public function testStagingFailureLeavesOutputUntouched(): void
    {
        $parent = $this->tmpDir();
        $out = "$parent/generated";
        mkdir($out);
        file_put_contents("$out/marker", 'x');
        [$g] = $this->generator('ok', $out);
        chmod($parent, 0555);

        try {
            $g->run();
            self::fail('expected GeneratorException');
        } catch (GeneratorException) {
            self::assertSame(['marker' => 'x'], self::snapshot($out));
        } finally {
            chmod($parent, 0755);
        }
    }

    public function testSrcCollision(): void
    {
        $src = $this->tmpDir();
        file_put_contents("$src/Sample.php", '<?php');
        [$g] = $this->generator('ok', null, $src);

        $this->expectException(GeneratorException::class);
        $this->expectExceptionMessage('Sample');
        $g->run();
    }

    /** @return iterable<string, array{string, string}> */
    public static function badFixtures(): iterable
    {
        yield 'client class' => ['client_class', 'ThingClient'];
        yield 'two packages' => ['two_packages', 'yandex/cloud/bad/v1'];
        yield 'core imports area' => ['core_imports_area', 'yandex/cloud/operation/x.proto'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badFixtures')]
    public function testBadFixtures(string $fixture, string $message): void
    {
        [$g] = $this->generator("bad/$fixture");

        $this->expectException(GeneratorException::class);
        $this->expectExceptionMessage($message);
        $g->run();
    }

    public function testMissingGoogleMetadataIsReported(): void
    {
        $d = $this->tmpDir();
        file_put_contents("$d/Ok.php", "<?php\n\\GPBMetadata\\Google\\Protobuf\\GPBEmpty::initOnce();\n");
        Generator::assertGoogleMetadata($d);

        file_put_contents("$d/Bad.php", "<?php\n\\GPBMetadata\\Google\\Nope::initOnce();\n");
        $this->expectException(GeneratorException::class);
        $this->expectExceptionMessage('Nope');
        Generator::assertGoogleMetadata($d);
    }
}
