<?php

declare(strict_types=1);

namespace YcSdk\Codegen\Tests;

use Google\Protobuf\Internal\FileDescriptorSet;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use YcSdk\Codegen\ClassMap;
use YcSdk\Codegen\GeneratorException;
use YcSdk\Codegen\Index;
use YcSdk\Codegen\Model\Client;
use YcSdk\Codegen\Model\Kind;
use YcSdk\Codegen\Model\Method;
use YcSdk\Codegen\Model\OneofGroup;
use YcSdk\Codegen\Model\Paging;
use YcSdk\Codegen\Model\Param;
use YcSdk\Codegen\ServiceModeler;

final class ServiceModelerTest extends TestCase
{
    private const FILE = 'yandex/cloud/sample/v1/widget_service.proto';
    private const NS = '\YcSdk\Sample\V1\\';

    private static function ok(): string
    {
        return Fixture::root() . '/tools/codegen/fixtures/ok';
    }

    private static function set(): FileDescriptorSet
    {
        return Fixture::compile(self::ok());
    }

    /** @return list<Client> */
    private static function clients(): array
    {
        return (new ServiceModeler(new Index(self::set()), ClassMap::scan(ClassMapTest::dirs())))->clients(self::FILE);
    }

    private static function method(string $client, string $name): Method
    {
        foreach (self::clients() as $c) {
            if ($c->className === $client) {
                foreach ($c->methods as $m) {
                    if ($m->name === $name) {
                        return $m;
                    }
                }
            }
        }
        self::fail("no $client::$name");
    }

    private static function param(Method $m, string $name): Param
    {
        foreach ($m->params as $p) {
            if ($p->name === $name) {
                return $p;
            }
        }
        self::fail("no param $name");
    }

    public function testClients(): void
    {
        $clients = self::clients();
        self::assertSame(['WidgetClient', 'CasesClient', 'EchoClient'], array_map(static fn(Client $c) => $c->className, $clients));
        self::assertSame('YcSdk\Sample\V1', $clients[0]->namespace);
        self::assertSame('yandex.cloud.sample.v1.WidgetService', $clients[0]->service);
        self::assertSame('Widget service comment.', $clients[0]->doc);
        self::assertSame('say', $clients[2]->methods[0]->name);
    }

    public function testKindsAndClasses(): void
    {
        $get = self::method('WidgetClient', 'get');
        self::assertSame(Kind::Unary, $get->kind);
        self::assertSame(self::NS . 'Widget', $get->responseClass);
        self::assertSame('Returns a widget.', $get->doc);

        $create = self::method('WidgetClient', 'create');
        self::assertSame(Kind::Operation, $create->kind);
        self::assertSame([self::NS . 'CreateWidgetMetadata', self::NS . 'Widget'], [$create->metadataClass, $create->operationResponseClass]);
        $delete = self::method('WidgetClient', 'delete');
        self::assertSame([self::NS . 'DeleteWidgetMetadata', null], [$delete->metadataClass, $delete->operationResponseClass]);
        $touch = self::method('WidgetClient', 'touch');
        self::assertSame([null, self::NS . 'Widget'], [$touch->metadataClass, $touch->operationResponseClass]);
        $raw = self::method('WidgetClient', 'raw');
        self::assertSame(['\Google\Protobuf\Any', '\Google\Protobuf\Any'], [$raw->metadataClass, $raw->operationResponseClass]);

        self::assertSame(Kind::ServerStreaming, self::method('WidgetClient', 'watch')->kind);
        $upload = self::method('WidgetClient', 'upload');
        self::assertSame([Kind::ClientStreaming, []], [$upload->kind, $upload->params]);
        $chat = self::method('WidgetClient', 'chat');
        self::assertSame([Kind::Bidi, []], [$chat->kind, $chat->params]);
        $ping = self::method('WidgetClient', 'ping');
        self::assertSame([Kind::Unary, '\Google\Protobuf\GPBEmpty', []], [$ping->kind, $ping->requestClass, $ping->params]);
        self::assertTrue(self::method('WidgetClient', 'old')->deprecated);
        self::assertFalse($get->deprecated);
    }

    public function testCreateParams(): void
    {
        $create = self::method('WidgetClient', 'create');
        self::assertSame(
            ['folderId', 'mainPart', 'size', 'tags', 'labels', 'imageId', 'part', 'optionsField', 'config11X', 'limit', 'legacy', 'requestField'],
            array_map(static fn(Param $p) => $p->name, $create->params),
        );
        $folder = self::param($create, 'folderId');
        self::assertSame(['string', true, 'setFolderId'], [$folder->nativeType, $folder->required, $folder->setter]);
        $main = self::param($create, 'mainPart');
        self::assertSame([self::NS . 'Part', true], [$main->nativeType, $main->required]);
        $size = self::param($create, 'size');
        self::assertSame(['int', false, 'setSizeUnwrapped'], [$size->nativeType, $size->required, $size->setter]);
        $tags = self::param($create, 'tags');
        self::assertSame(['array', 'list<string>'], [$tags->nativeType, $tags->docType]);
        $labels = self::param($create, 'labels');
        self::assertSame(['array', 'array<string, string>'], [$labels->nativeType, $labels->docType]);
        self::assertFalse(self::param($create, 'part')->required);
        self::assertSame('setConfig11X', self::param($create, 'config11X')->setter);
        self::assertTrue(self::param($create, 'legacy')->deprecated);
        self::assertEquals([new OneofGroup('yandex.cloud.sample.v1.CreateWidgetRequest.source', ['imageId', 'part'])], $create->oneofs);
    }

    public function testEnumAndComment(): void
    {
        $get = self::method('WidgetClient', 'get');
        $color = self::param($get, 'color');
        self::assertSame(['int', self::NS . 'Widget\Color'], [$color->nativeType, $color->enumClass]);
        self::assertSame('ID of the widget.', self::param($get, 'widgetId')->doc);
    }

    public function testSettersExistInProtocOutput(): void
    {
        $out = Fixture::phpOut(self::ok());
        $n = 0;
        foreach (self::clients() as $c) {
            foreach ($c->methods as $m) {
                $file = $out . '/' . str_replace('\\', '/', ltrim($m->requestClass, '\\')) . '.php';
                foreach ($m->params as $p) {
                    if ($p->setter === null) {
                        continue;
                    }
                    self::assertFileExists($file);
                    self::assertStringContainsString('function ' . $p->setter . '(', (string) file_get_contents($file), "{$m->requestClass}::{$p->setter}");
                    $n++;
                }
            }
        }
        self::assertGreaterThan(10, $n);
    }

    public function testAccessorSuffix(): void
    {
        self::assertSame('PostgresqlConfig11', ServiceModeler::accessorSuffix('postgresql_config_11'));
        self::assertSame('AB', ServiceModeler::accessorSuffix('a__b'));
        self::assertSame('Config11X', ServiceModeler::accessorSuffix('config_11_x'));
        self::assertSame('A1B', ServiceModeler::accessorSuffix('a1b'));
    }

    public function testPaginate(): void
    {
        $widget = null;
        foreach (self::clients() as $c) {
            if ($c->className === 'WidgetClient') {
                $widget = $c;
            }
        }
        self::assertNotNull($widget);
        $names = array_map(static fn(Method $m) => $m->name, $widget->methods);
        $i = array_search('list', $names, true);
        self::assertSame('listAll', $names[$i + 1]);
        self::assertSame('resolveId', $names[$i + 2]);

        $all = self::method('WidgetClient', 'listAll');
        self::assertSame([Kind::Paginate, 'List'], [$all->kind, $all->rpc]);
        self::assertSame(['folderId', 'pageSize', 'filter'], array_map(static fn(Param $p) => $p->name, $all->params));
        self::assertEquals(new Paging('getWidgets', self::NS . 'Widget'), $all->paging);
        self::assertSame('Lazily iterates over all items of {@see self::list()}, requesting pages on demand.', $all->doc);

        $resolve = self::method('WidgetClient', 'resolveId');
        self::assertSame(Kind::ResolveId, $resolve->kind);
        self::assertSame(['folderId', 'name'], array_map(static fn(Param $p) => $p->name, $resolve->params));
        $name = self::param($resolve, 'name');
        self::assertSame(['string', true, null, 'Resource name.'], [$name->nativeType, $name->required, $name->setter, $name->doc]);
        self::assertEquals(new Paging('getWidgets', self::NS . 'Widget'), $resolve->paging);
        self::assertSame('Returns the ID of the resource with the given name, found via {@see self::list()}.', $resolve->doc);

        $cases = array_map(static fn(Method $m) => $m->name, self::clients()[1]->methods);
        foreach (['twoListsAll', 'mapItemsAll', 'noTokenAll', 'streamedAll', 'resolveId'] as $n) {
            self::assertNotContains($n, $cases);
        }
        self::assertContains('listAll', $cases);
        self::assertSame(
            1,
            array_count_values($widget->requestProtos)['yandex.cloud.sample.v1.ListWidgetsRequest'],
        );
    }

    /** @return iterable<string, array{string, string}> */
    public static function badFixtures(): iterable
    {
        yield 'name in List request' => ['name_in_list', 'ListXRequest'];
        yield 'method collision' => ['method_collision', 'listAll'];
        yield 'this field' => ['this_field', 'this'];
        yield 'parameter collision after Field suffix' => ['param_collision', 'options_field'];
        yield 'operation type missing' => ['op_type_missing', 'Nope'];
    }

    #[DataProvider('badFixtures')]
    public function testBadFixtures(string $fixture, string $needle): void
    {
        $root = Fixture::root() . '/tools/codegen/fixtures/bad/' . $fixture;
        $dirs = ClassMapTest::dirs();
        $dirs[0] = Fixture::phpOut($root);
        $modeler = new ServiceModeler(new Index(Fixture::compile($root)), ClassMap::scan($dirs));
        try {
            $modeler->clients('yandex/cloud/bad/v1/bad.proto');
            self::fail('GeneratorException expected');
        } catch (GeneratorException $e) {
            self::assertStringContainsString($needle, $e->getMessage());
            self::assertStringContainsString('yandex/cloud/bad/v1/bad.proto', $e->getMessage());
        }
    }
}
