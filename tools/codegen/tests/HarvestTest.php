<?php

declare(strict_types=1);

namespace YcSdk\Codegen\Tests;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use YcSdk\Codegen\EndpointData;
use YcSdk\Codegen\GeneratorException;
use YcSdk\Codegen\Harvest;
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
        Harvest::fetchGoMap('http://127.0.0.1:1/');
    }
}
