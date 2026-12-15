<?php

declare(strict_types=1);

namespace YcSdk\Codegen;

use Google\Protobuf\Internal\FieldDescriptorProto;
use Google\Protobuf\Internal\Message;
use Google\Protobuf\Internal\MethodDescriptorProto;

/** Reads Yandex custom options from the unknown-field bytes of descriptor options. */
final class Options
{
    private const REQUIRED = 101501;
    private const OPERATION = 87334;

    public static function assertPureProtobuf(): void
    {
        if (extension_loaded('protobuf')) {
            throw new GeneratorException('ext-protobuf is loaded: custom options would not stay in unknown fields; run the generator without it');
        }
    }

    public static function unknownBytes(Message $m): string
    {
        $unknown = \Closure::bind(static fn(Message $m): mixed => $m->unknown, null, Message::class)($m);
        if (!is_string($unknown)) {
            throw new GeneratorException('Message::$unknown is not a string');
        }

        return $unknown;
    }

    public static function isRequired(FieldDescriptorProto $f): bool
    {
        self::assertPureProtobuf();
        $options = $f->getOptions();
        if ($options === null) {
            return false;
        }

        return (Wire::fields(self::unknownBytes($options))[self::REQUIRED][0] ?? 0) === 1;
    }

    /** @return array{metadata: string, response: string}|null */
    public static function operation(MethodDescriptorProto $m): ?array
    {
        self::assertPureProtobuf();
        $options = $m->getOptions();
        if ($options === null) {
            return null;
        }
        $raw = Wire::fields(self::unknownBytes($options))[self::OPERATION][0] ?? null;
        if (!is_string($raw)) {
            return null;
        }
        $f = Wire::fields($raw);
        $metadata = $f[1][0] ?? '';
        $response = $f[2][0] ?? '';

        return ['metadata' => (string) $metadata, 'response' => (string) $response];
    }
}
