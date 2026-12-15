<?php

declare(strict_types=1);

namespace YcSdk\Codegen;

/** Minimal protobuf wire reader: field number => values (varint as int, others as raw bytes). */
final class Wire
{
    /** @return array<int, list<int|string>> */
    public static function fields(string $bytes): array
    {
        $out = [];
        $pos = 0;
        $len = strlen($bytes);
        while ($pos < $len) {
            $tag = self::varint($bytes, $pos);
            $number = $tag >> 3;
            switch ($tag & 7) {
                case 0:
                    $value = self::varint($bytes, $pos);
                    break;
                case 1:
                    $value = self::take($bytes, $pos, 8);
                    break;
                case 2:
                    $value = self::take($bytes, $pos, self::varint($bytes, $pos));
                    break;
                case 5:
                    $value = self::take($bytes, $pos, 4);
                    break;
                default:
                    throw new GeneratorException(sprintf('Unsupported wire type %d', $tag & 7));
            }
            $out[$number][] = $value;
        }

        return $out;
    }

    private static function varint(string $bytes, int &$pos): int
    {
        $result = 0;
        for ($shift = 0; $shift < 70; $shift += 7) {
            if ($pos >= strlen($bytes)) {
                throw new GeneratorException('Truncated varint');
            }
            $b = ord($bytes[$pos++]);
            $result |= ($b & 0x7F) << $shift;
            if (($b & 0x80) === 0) {
                return $result;
            }
        }

        throw new GeneratorException('Varint too long');
    }

    private static function take(string $bytes, int &$pos, int $n): string
    {
        if ($n < 0 || $pos + $n > strlen($bytes)) {
            throw new GeneratorException('Truncated field');
        }
        $s = substr($bytes, $pos, $n);
        $pos += $n;

        return $s;
    }
}
