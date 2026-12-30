<?php

declare(strict_types=1);

namespace YcSdk\Codegen\Tests;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use YcSdk\Codegen\EndpointData;
use YcSdk\Codegen\GeneratorException;
use YcSdk\Codegen\Harvest;
use YcSdk\Codegen\Verdict;
use YcSdk\Tests\Support\FakeServer;
use YcSdk\Tests\Support\HttpServer;

#[CoversClass(Harvest::class)]
final class HarvestTest extends TestCase
{
    public function testListEndpoints(): void
    {
        $server = FakeServer::start('harvest-list');
        try {
            self::assertSame(
                ['compute' => 'c:443', 'iam' => 'i:443'],
                Harvest::listEndpoints($server->address(), FakeServer::rootCert()),
            );
        } finally {
            $server->stop();
        }
    }

    public function testListRejectsPaginated(): void
    {
        $server = FakeServer::start('discovery');
        try {
            $this->expectException(GeneratorException::class);
            $this->expectExceptionMessage('next_page_token is set');
            Harvest::listEndpoints($server->address(), FakeServer::rootCert());
        } finally {
            $server->stop();
        }
    }

    public function testExitCode(): void
    {
        $ok = new Verdict('ok', '');
        $missing = new Verdict('missing', '');

        self::assertSame(0, Harvest::exitCode(['a' => $ok, 'b' => new Verdict('warn', '')]));
        self::assertSame(2, Harvest::exitCode(['a' => $ok, 'b' => $missing]));
        self::assertSame(2, Harvest::exitCode(['a' => $ok, 'b' => new Verdict('stale', '')]));
        self::assertSame(1, Harvest::exitCode(['a' => $missing, 'b' => new Verdict('fail', '')]));
    }

    public function testFetchGoMap(): void
    {
        $body = "var m = map[protoreflect.FullName]string{\n\tprotoreflect.FullName(\"yandex.cloud.iam\"): \"iam\",\n}\n";
        $server = HttpServer::start(__DIR__ . '/../../../tests/Support/metadata-router.php', ['status' => 200, 'body' => $body]);
        try {
            $text = Harvest::fetchGoMap($server->url('/x'));
            self::assertSame($body, $text);
            self::assertSame(['yandex.cloud.iam' => 'iam'], EndpointData::parseGoMap($text));
        } finally {
            $server->stop();
        }
    }

    public function testFetchGoMapNon200(): void
    {
        $server = HttpServer::start(__DIR__ . '/../../../tests/Support/metadata-router.php', ['status' => 404]);
        try {
            $this->expectException(GeneratorException::class);
            $this->expectExceptionMessage('404');
            Harvest::fetchGoMap($server->url('/x'));
        } finally {
            $server->stop();
        }
    }

    public function testFetchGoMapUnreachable(): void
    {
        $this->expectException(GeneratorException::class);
        Harvest::fetchGoMap('http://127.0.0.1:1/', []);
    }

    public function testFetchGoMapRetries429(): void
    {
        $body = "var m = map[protoreflect.FullName]string{}\n";
        $server = HttpServer::start(__DIR__ . '/../../../tests/Support/metadata-router.php', ['fail' => 2, 'failStatus' => 429, 'status' => 200, 'body' => $body]);
        try {
            self::assertSame($body, Harvest::fetchGoMap($server->url('/x'), [0.0, 0.0, 0.0]));
            self::assertCount(3, $server->requests());
        } finally {
            $server->stop();
        }
    }

    public function testFetchGoMapGivesUp(): void
    {
        $server = HttpServer::start(__DIR__ . '/../../../tests/Support/metadata-router.php', ['fail' => 9, 'failStatus' => 503]);
        try {
            $this->expectException(GeneratorException::class);
            $this->expectExceptionMessage('503');
            try {
                Harvest::fetchGoMap($server->url('/x'), [0.0, 0.0]);
            } finally {
                self::assertCount(3, $server->requests());
            }
        } finally {
            $server->stop();
        }
    }

    public function testFetchGoMapDoesNotRetry404(): void
    {
        $server = HttpServer::start(__DIR__ . '/../../../tests/Support/metadata-router.php', ['status' => 404]);
        try {
            $this->expectException(GeneratorException::class);
            try {
                Harvest::fetchGoMap($server->url('/x'), [0.0, 0.0]);
            } finally {
                self::assertCount(1, $server->requests());
            }
        } finally {
            $server->stop();
        }
    }

    public function testListRetriesUnavailable(): void
    {
        // the pause only elapses when there is a second attempt
        $start = hrtime(true);
        try {
            Harvest::listEndpoints('localhost:1', null, [0.3]);
            self::fail('expected GeneratorException');
        } catch (GeneratorException $e) {
            self::assertStringContainsString('List failed: UNAVAILABLE', $e->getMessage());
        }
        self::assertGreaterThanOrEqual(0.3, (hrtime(true) - $start) / 1e9);
    }

    private const REL = 'tools/codegen/endpoints/harvested.json';

    private static function harvestedJson(string $id): string
    {
        return EndpointData::canonical(['map' => ['a.B' => $id], 'snapshot' => [$id => "$id.example:443"]]);
    }

    private static function tmpRepo(): string
    {
        $d = sys_get_temp_dir() . '/ycbase' . bin2hex(random_bytes(6));
        mkdir("$d/tools/codegen/endpoints", 0777, true);

        return $d;
    }

    private static function rmrf(string $d): void
    {
        exec('rm -rf ' . escapeshellarg($d));
    }

    public function testBaselinePrefersHead(): void
    {
        $d = self::tmpRepo();
        try {
            file_put_contents("$d/" . self::REL, self::harvestedJson('head'));
            $git = 'git -c user.name=t -c user.email=t@t -C ' . escapeshellarg($d);
            exec("git init -q " . escapeshellarg($d) . " && $git add . && $git commit -q -m x");
            file_put_contents("$d/" . self::REL, self::harvestedJson('disk'));

            $b = Harvest::baseline($d);
            self::assertSame('HEAD:' . self::REL, $b['source']);
            self::assertSame(['a.B' => 'head'], $b['data']['map'] ?? null);
        } finally {
            self::rmrf($d);
        }
    }

    public function testBaselineFallsBackToDisk(): void
    {
        $d = self::tmpRepo();
        try {
            file_put_contents("$d/" . self::REL, self::harvestedJson('disk'));

            $b = Harvest::baseline($d);
            self::assertStringEndsWith('(on disk)', $b['source']);
            self::assertSame(['a.B' => 'disk'], $b['data']['map'] ?? null);
        } finally {
            self::rmrf($d);
        }
    }

    public function testBaselineNone(): void
    {
        $d = self::tmpRepo();
        try {
            self::assertSame(['source' => 'none (absolute gate)', 'data' => null], Harvest::baseline($d));
        } finally {
            self::rmrf($d);
        }
    }
}
