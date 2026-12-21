<?php

declare(strict_types=1);

namespace YcSdk\Internal;

use YcSdk\Exception\ApiException;
use YcSdk\RetryConfig;

/** @internal */
final class ServiceConfig
{
    /** @param list<array{string, string}> $streaming [service, method] */
    public static function json(RetryConfig $retry, array $streaming): string
    {
        $skip = [];
        foreach ($streaming as [$service, $method]) {
            $skip["$service/$method"] = true;
        }
        $entries = [self::entry([new \stdClass()], 4, ['UNAVAILABLE'], 0.1, 20.0)];
        $methods = $retry->methods;
        ksort($methods);
        foreach ($methods as $key => $m) {
            if (isset($skip[$key])) {
                continue;
            }
            $parts = explode('/', (string) $key, 2);
            $name = ['service' => $parts[0]];
            if (isset($parts[1])) {
                $name['method'] = $parts[1];
            }
            $entries[] = self::entry(
                [$name],
                $m->maxAttempts ?? 4,
                $m->codes === null ? ['UNAVAILABLE'] : array_map(static fn(int $c): string => ApiException::NAMES[$c] ?? 'UNKNOWN', $m->codes),
                $m->initialBackoff ?? 0.1,
                $m->maxBackoff ?? 20.0,
            );
        }
        foreach ($streaming as [$service, $method]) {
            $entries[] = ['name' => [['service' => $service, 'method' => $method]]];
        }

        return json_encode([
            'methodConfig' => $entries,
            'retryThrottling' => ['maxTokens' => $retry->throttling->maxTokens(), 'tokenRatio' => 0.1],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    /**
     * @param list<mixed> $name
     * @param list<string> $codes
     * @return array<string, mixed>
     */
    private static function entry(array $name, int $attempts, array $codes, float $initial, float $max): array
    {
        $entry = ['name' => $name];
        if ($attempts > 1) {
            $entry['retryPolicy'] = [
                'maxAttempts' => $attempts,
                'initialBackoff' => self::seconds($initial),
                'maxBackoff' => self::seconds($max),
                'backoffMultiplier' => 2,
                'retryableStatusCodes' => $codes,
            ];
        }

        return $entry;
    }

    private static function seconds(float $s): string
    {
        return rtrim(rtrim(number_format($s, 9, '.', ''), '0'), '.') . 's';
    }
}
