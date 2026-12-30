<?php

declare(strict_types=1);

namespace YcSdk\Codegen;

use Google\Protobuf\Internal\FileDescriptorSet;

/** Service list, rule resolution, resolve gate and map folding (endpoint-data design 5). */
final class EndpointMap
{
    private const ENDPOINT_PACKAGE = 'yandex.cloud.endpoint';

    /**
     * @param list<string> $targets file names as in the set
     * @return array<string, array{probe: string, methods: list<string>}>
     */
    public static function services(FileDescriptorSet $set, array $targets): array
    {
        $wanted = array_flip($targets);
        $out = [];
        foreach ($set->getFile() as $file) {
            $package = $file->getPackage();
            if (!isset($wanted[$file->getName()]) || $package === self::ENDPOINT_PACKAGE) {
                continue;
            }
            foreach ($file->getService() as $service) {
                $name = $package . '.' . $service->getName();
                $methods = [];
                $probe = null;
                $first = null;
                foreach ($service->getMethod() as $method) {
                    $methods[] = $name . '.' . $method->getName();
                    $first ??= $method->getName();
                    if ($probe === null && !$method->getClientStreaming() && !$method->getServerStreaming()) {
                        $probe = $method->getName();
                    }
                }
                $probe ??= $first;
                if ($probe === null) {
                    continue;
                }
                $out[$name] = ['probe' => $probe, 'methods' => $methods];
            }
        }
        ksort($out, SORT_STRING);

        return $out;
    }

    /** @param array<string, string> $rules longest key on segment boundaries */
    public static function match(string $name, array $rules): ?string
    {
        $best = null;
        foreach ($rules as $key => $_) {
            $key = (string) $key;
            if (($key === $name || str_starts_with($name, $key . '.')) && ($best === null || strlen($key) > strlen($best))) {
                $best = $key;
            }
        }

        return $best;
    }

    /**
     * @param array{prefixes: array<string, string>, unreachable: array<string, string>} $overrides
     * @param array{map: array<string, string>, snapshot: array<string, string>, missing: array<string, string>} $harvested
     */
    public static function resolve(string $service, array $overrides, array $harvested): Resolution
    {
        $rules = $overrides['prefixes'];
        $rule = self::match($service, $rules);
        if ($rule === null) {
            $rules = $harvested['map'];
            $rule = self::match($service, $rules);
        }
        if ($rule === null) {
            return new Resolution(null, null, null, 'no rule');
        }
        $value = $rules[$rule];
        if (EndpointData::isAddress($value)) {
            return new Resolution($rule, $value, $value, null);
        }
        if (!isset($harvested['snapshot'][$value])) {
            return new Resolution($rule, $value, null, "id \"$value\" is not in snapshot");
        }

        return new Resolution($rule, $value, $harvested['snapshot'][$value], null);
    }

    /** @param array{prefixes: array<string, string>, unreachable: array<string, string>} $overrides */
    public static function isUnreachable(string $service, array $overrides): bool
    {
        return self::match($service, $overrides['unreachable']) !== null;
    }

    /**
     * Services that the resolve gate lets through: no address now, none with the previous harvest either.
     *
     * @param array<string, array{probe: string, methods: list<string>}> $services
     * @param array{prefixes: array<string, string>, unreachable: array<string, string>} $overrides
     * @param array{map: array<string, string>, snapshot: array<string, string>, missing: array<string, string>} $harvested
     * @param ?array{map: array<string, string>, snapshot: array<string, string>, missing: array<string, string>} $previous
     * @return array<string, string> service => reason
     */
    public static function missing(array $services, array $overrides, array $harvested, ?array $previous): array
    {
        $out = [];
        if ($previous === null) {
            return $out;
        }
        foreach ($services as $service => $_) {
            $service = (string) $service;
            $error = self::resolve($service, $overrides, $harvested)->error;
            if ($error !== null && !self::isUnreachable($service, $overrides) && self::resolve($service, $overrides, $previous)->address === null) {
                $out[$service] = $error;
            }
        }

        return $out;
    }

    /**
     * @param array<string, array{probe: string, methods: list<string>}> $services
     * @param array{prefixes: array<string, string>, unreachable: array<string, string>} $overrides
     * @param array{map: array<string, string>, snapshot: array<string, string>, missing: array<string, string>} $harvested
     */
    public static function check(array $services, array $overrides, array $harvested): void
    {
        $lines = [];
        foreach ($services as $service => $_) {
            $error = self::resolve((string) $service, $overrides, $harvested)->error;
            if ($error !== null && !self::isUnreachable((string) $service, $overrides) && !isset($harvested['missing'][$service])) {
                $lines[] = "  $service: $error";
            }
        }
        if ($lines !== []) {
            throw new GeneratorException(implode("\n", [
                'Endpoint resolve gate failed:',
                ...$lines,
                'Add a rule to tools/codegen/endpoints/overrides.json (prefixes) or list the service in unreachable',
            ]));
        }
    }

    /**
     * @param array<string, array{probe: string, methods: list<string>}> $services
     * @param array{prefixes: array<string, string>, unreachable: array<string, string>} $overrides
     * @param array{map: array<string, string>, snapshot: array<string, string>, missing: array<string, string>} $harvested
     * @return array{prefixes: array<string, string>, snapshot: array<string, string>}
     */
    public static function fold(array $services, array $overrides, array $harvested): array
    {
        $prefixes = [];
        $dead = [];
        foreach ($services as $service => $_) {
            $r = self::resolve((string) $service, $overrides, $harvested);
            if ($r->rule === null || $r->value === null) {
                continue;
            }
            if ($r->error === null) {
                $prefixes[$r->rule] = $r->value;
            } elseif (self::isUnreachable((string) $service, $overrides) || isset($harvested['missing'][$service])) {
                $dead[(string) $service] = $r;
            }
        }
        // 5b: without its own rule the runtime walk would silently reach a shorter (parent) rule
        foreach ($dead as $service => $r) {
            if ($r->rule !== null && $r->value !== null && self::match($service, $prefixes) !== null) {
                $prefixes[$r->rule] = $r->value;
            }
        }
        ksort($prefixes, SORT_STRING);
        $snapshot = [];
        foreach ($prefixes as $value) {
            if (!EndpointData::isAddress($value) && isset($harvested['snapshot'][$value])) {
                $snapshot[$value] = $harvested['snapshot'][$value];
            }
        }
        ksort($snapshot, SORT_STRING);

        return ['prefixes' => $prefixes, 'snapshot' => $snapshot];
    }
}
