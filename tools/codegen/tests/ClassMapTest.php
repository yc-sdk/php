<?php

declare(strict_types=1);

namespace YcSdk\Codegen\Tests;

use PHPUnit\Framework\TestCase;
use YcSdk\Codegen\ClassMap;
use YcSdk\Codegen\GeneratorException;

final class ClassMapTest extends TestCase
{
    /** @return list<string> */
    public static function dirs(): array
    {
        $ok = Fixture::root() . '/tools/codegen/fixtures/ok';

        return [
            Fixture::phpOut($ok),
            \Composer\InstalledVersions::getInstallPath('google/protobuf') . '/src',
            \Composer\InstalledVersions::getInstallPath('google/common-protos') . '/src',
        ];
    }

    public function testMapsMessagesEnumsAndVendorClasses(): void
    {
        $map = ClassMap::scan(self::dirs());
        self::assertSame('\YcSdk\Sample\V1\Widget', $map['yandex.cloud.sample.v1.Widget']);
        self::assertSame('\YcSdk\Sample\V1\Widget\Color', $map['yandex.cloud.sample.v1.Widget.Color']);
        self::assertSame('\Google\Protobuf\GPBEmpty', $map['google.protobuf.Empty']);
        self::assertSame('\Google\Protobuf\Int64Value', $map['google.protobuf.Int64Value']);
    }

    public function testDuplicateProtoNameThrows(): void
    {
        $dir = sys_get_temp_dir() . '/ycphp' . bin2hex(random_bytes(6));
        mkdir($dir);
        foreach (['A', 'B'] as $c) {
            file_put_contents("$dir/$c.php", "<?php\nnamespace N;\n/**\n * Generated from protobuf message <code>x.Dup</code>\n */\nclass $c {}\n");
        }
        try {
            $this->expectException(GeneratorException::class);
            ClassMap::scan([$dir]);
        } finally {
            array_map('unlink', glob("$dir/*.php") ?: []);
            rmdir($dir);
        }
    }
}
