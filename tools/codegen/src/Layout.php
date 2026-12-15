<?php

declare(strict_types=1);

namespace YcSdk\Codegen;

final class Layout
{
    private const PREFIX = 'yandex/cloud/';

    public static function isCore(string $protoPath): bool
    {
        return $protoPath === self::PREFIX . 'validation.proto'
            || $protoPath === self::PREFIX . 'iam/v1/iam_token_service.proto'
            || str_starts_with($protoPath, self::PREFIX . 'api/')
            || str_starts_with($protoPath, self::PREFIX . 'operation/')
            || str_starts_with($protoPath, self::PREFIX . 'endpoint/');
    }

    public static function area(string $protoPath): ?string
    {
        if (!str_starts_with($protoPath, self::PREFIX)) {
            throw new GeneratorException("Proto outside yandex/cloud/**: $protoPath");
        }
        if (self::isCore($protoPath)) {
            return null;
        }
        $parts = explode('/', substr($protoPath, strlen(self::PREFIX)));
        if (count($parts) < 2) {
            throw new GeneratorException("Proto in yandex/cloud/ root is not core and has no area: $protoPath");
        }

        return $parts[0];
    }

    public static function namespace(string $protoPath): string
    {
        if (!str_starts_with($protoPath, self::PREFIX)) {
            throw new GeneratorException("Proto outside yandex/cloud/**: $protoPath");
        }
        $dirs = array_slice(explode('/', substr($protoPath, strlen(self::PREFIX))), 0, -1);

        return implode('\\', ['YcSdk', ...array_map(self::segment(...), $dirs)]);
    }

    public static function segment(string $s): string
    {
        return implode('', array_map(ucfirst(...), explode('_', $s)));
    }
}
