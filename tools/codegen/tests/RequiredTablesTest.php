<?php

declare(strict_types=1);

namespace YcSdk\Codegen\Tests;

use PHPUnit\Framework\TestCase;
use YcSdk\Codegen\ClassMap;
use YcSdk\Codegen\Index;
use YcSdk\Codegen\RequiredTables;
use YcSdk\Codegen\ServiceModeler;

final class RequiredTablesTest extends TestCase
{
    private static function tables(): RequiredTables
    {
        return new RequiredTables(new Index(Fixture::compile(Fixture::root() . '/tools/codegen/fixtures/ok')), ClassMap::scan(ClassMapTest::dirs()));
    }

    public function testWidgetClientTable(): void
    {
        $index = new Index(Fixture::compile(Fixture::root() . '/tools/codegen/fixtures/ok'));
        $client = (new ServiceModeler($index, ClassMap::scan(ClassMapTest::dirs())))->clients('yandex/cloud/sample/v1/widget_service.proto')[0];
        self::assertSame('WidgetClient', $client->className);
        self::assertSame([
            '\YcSdk\Sample\V1\CreateWidgetRequest' => ['yandex.cloud.sample.v1.CreateWidgetRequest', [
                ['folder_id', 'getFolderId', true, false],
                ['part', 'getPart', false, true],
                ['main_part', 'getMainPart', true, true],
            ]],
            '\YcSdk\Sample\V1\GetWidgetRequest' => ['yandex.cloud.sample.v1.GetWidgetRequest', [['widget_id', 'getWidgetId', true, false]]],
            '\YcSdk\Sample\V1\ListWidgetsRequest' => ['yandex.cloud.sample.v1.ListWidgetsRequest', [['folder_id', 'getFolderId', true, false]]],
            '\YcSdk\Sample\V1\Part' => ['yandex.cloud.sample.v1.Part', [
                ['code', 'getCode', true, false],
                ['children', 'getChildren', false, true],
                ['named', 'getNamed', false, true],
            ]],
        ], self::tables()->table($client->requestProtos));
    }

    public function testRequestWithoutRequiredIsEmpty(): void
    {
        self::assertSame([], self::tables()->table(['yandex.cloud.sample.v1.DeleteWidgetRequest']));
    }
}
