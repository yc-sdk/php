<?php

declare(strict_types=1);

namespace YcSdk\Codegen;

/** Endpoint data files (endpoint-data design 3, 4): canonical JSON, overrides, harvested, go-map. */
final class EndpointData
{
    private const ID = '/^[a-z0-9-]+$/D';
    private const ADDRESS = '/^[^\s:\/]+:\d+$/D';

    /** @param array<string, array<string, string>> $data */
    public static function canonical(array $data): string
    {
        ksort($data, SORT_STRING);
        foreach ($data as $name => $section) {
            ksort($section, SORT_STRING);
            $data[$name] = $section === [] ? new \stdClass() : $section;
        }
        $json = json_encode(
            $data,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        );

        return preg_replace_callback('/^( +)/m', static fn(array $m): string => str_repeat(' ', intdiv(strlen($m[1]), 2)), $json) . "\n";
    }

    public static function load(string $file): string
    {
        $json = @file_get_contents($file);
        if ($json === false) {
            throw new GeneratorException("Cannot read $file");
        }

        return $json;
    }

    /**
     * @param list<string> $methods full `<service>.<Method>` names
     * @return array{prefixes: array<string, string>, unreachable: array<string, string>}
     */
    public static function parseOverrides(string $json, array $methods): array
    {
        $errors = [];
        $sections = self::sections($json, ['prefixes', 'unreachable'], $errors);
        $methodSet = array_flip($methods);
        foreach ($sections['prefixes'] ?? [] as $key => $value) {
            if (isset($methodSet[$key])) {
                $errors[] = "prefixes key '$key' is a method, only service level is supported";
            }
            if (!self::isAddress($value) ? preg_match(self::ID, $value) !== 1 : preg_match(self::ADDRESS, $value) !== 1) {
                $errors[] = "prefixes '$key': '$value' is neither an endpoint id nor host:port";
            }
        }
        self::fail($errors);

        return ['prefixes' => $sections['prefixes'] ?? [], 'unreachable' => $sections['unreachable'] ?? []];
    }

    /** @return array{map: array<string, string>, snapshot: array<string, string>, missing: array<string, string>} */
    public static function parseHarvested(string $json): array
    {
        $errors = [];
        $sections = self::sections($json, ['map', 'snapshot'], $errors, ['missing']);
        self::fail($errors);

        return ['map' => $sections['map'] ?? [], 'snapshot' => $sections['snapshot'] ?? [], 'missing' => $sections['missing'] ?? []];
    }

    /** @return array<string, string> */
    public static function parseGoMap(string $source): array
    {
        $map = [];
        foreach (explode("\n", str_replace("\r", '', $source)) as $line) {
            if (str_starts_with(ltrim($line), '//')) {
                continue;
            }
            if (preg_match('/protoreflect\.FullName\("([^"]+)"\)\s*:\s*"([^"]+)"/', $line, $m) === 1) {
                $map[$m[1]] = $m[2];
            }
        }
        if ($map === []) {
            throw new GeneratorException('dynamic_endpoints.go: no prefix rules matched, format changed?');
        }

        return $map;
    }

    /** Convention of design 7: a value with ':' is an address, otherwise an id. */
    public static function isAddress(string $value): bool
    {
        return str_contains($value, ':');
    }

    /**
     * Decodes and checks a file of string-to-string sections; collects every problem into $errors.
     *
     * @param list<string> $names required sections
     * @param list<string> $errors
     * @param list<string> $optional
     * @return array<string, array<string, string>>
     */
    private static function sections(string $json, array $names, array &$errors, array $optional = []): array
    {
        try {
            $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            $errors[] = $e->getMessage();

            return [];
        }
        if (!is_array($data) || ($data !== [] && array_is_list($data))) {
            $errors[] = "expected a JSON object";

            return [];
        }
        $out = [];
        $shapeOk = true;
        foreach ($names as $name) {
            if (!array_key_exists($name, $data)) {
                $errors[] = "missing section '$name'";
                $shapeOk = false;
            }
        }
        foreach ($data as $name => $section) {
            $name = (string) $name;
            if (!in_array($name, [...$names, ...$optional], true)) {
                $errors[] = "unexpected section '$name'";
            }
            if (!is_array($section) || ($section !== [] && array_is_list($section))) {
                $errors[] = "section '$name' must be an object";
                $shapeOk = false;
                continue;
            }
            foreach ($section as $k => $v) {
                if ((string) $k === '' || !is_string($v) || $v === '') {
                    $errors[] = "$name: keys and values must be non-empty strings";
                    $shapeOk = false;
                    continue 2;
                }
            }
            $out[$name] = array_combine(array_map('strval', array_keys($section)), $section);
        }
        if ($shapeOk && self::canonical($out) !== $json) {
            $errors[] = "not in canonical form (sorted keys, 2-space indent, trailing newline)";
        }

        return $out;
    }

    /** Prefixes every line of a parse error with the file it came from. */
    public static function inFile(string $file, GeneratorException $e): GeneratorException
    {
        return new GeneratorException(preg_replace('/^/m', "$file: ", $e->getMessage()) ?? $e->getMessage(), 0, $e);
    }

    /** @param list<string> $errors */
    private static function fail(array $errors): void
    {
        if ($errors !== []) {
            throw new GeneratorException(implode("\n", $errors));
        }
    }
}
