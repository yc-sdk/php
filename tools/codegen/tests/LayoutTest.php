<?php

declare(strict_types=1);

namespace YcSdk\Codegen\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use YcSdk\Codegen\GeneratorException;
use YcSdk\Codegen\Layout;

final class LayoutTest extends TestCase
{
    /** @return iterable<string, array{string, bool}> */
    public static function coreCases(): iterable
    {
        foreach ([
            'yandex/cloud/validation.proto',
            'yandex/cloud/api/operation.proto',
            'yandex/cloud/operation/operation.proto',
            'yandex/cloud/endpoint/api_endpoint.proto',
            'yandex/cloud/iam/v1/iam_token_service.proto',
        ] as $p) {
            yield $p => [$p, true];
        }
        foreach (['yandex/cloud/iam/v1/key.proto', 'yandex/cloud/compute/v1/disk.proto'] as $p) {
            yield $p => [$p, false];
        }
    }

    #[DataProvider('coreCases')]
    public function testIsCore(string $path, bool $expected): void
    {
        self::assertSame($expected, Layout::isCore($path));
    }

    public function testArea(): void
    {
        self::assertSame('ai', Layout::area('yandex/cloud/ai/stt/v3/stt.proto'));
        self::assertSame('access', Layout::area('yandex/cloud/access/access.proto'));
        self::assertNull(Layout::area('yandex/cloud/validation.proto'));
    }

    #[DataProvider('badAreas')]
    public function testAreaRejects(string $path): void
    {
        $this->expectException(GeneratorException::class);
        Layout::area($path);
    }

    /** @return iterable<string, array{string}> */
    public static function badAreas(): iterable
    {
        yield 'google' => ['google/api/http.proto'];
        yield 'root' => ['yandex/cloud/other.proto'];
    }

    public function testNamespace(): void
    {
        self::assertSame('YcSdk\Compute\V1\Instancegroup', Layout::namespace('yandex/cloud/compute/v1/instancegroup/x.proto'));
        self::assertSame('YcSdk\Ai\FoundationModels\V1\TextGeneration', Layout::namespace('yandex/cloud/ai/foundation_models/v1/text_generation/x.proto'));
        self::assertSame('YcSdk\K8s\V1', Layout::namespace('yandex/cloud/k8s/v1/x.proto'));
        self::assertSame('YcSdk', Layout::namespace('yandex/cloud/validation.proto'));
    }
}
