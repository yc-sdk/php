<?php

declare(strict_types=1);

namespace YcSdk\Internal;

use Psr\Log\LoggerInterface;
use Psr\SimpleCache\CacheInterface;
use YcSdk\Exception\ApiException;
use YcSdk\Exception\EndpointException;
use YcSdk\Sdk;

/** @internal */
final class EndpointResolver
{
    private const ENDPOINT_SERVICE_PREFIX = 'yandex.cloud.endpoint.';
    private const CACHE_TTL = 3600;

    /** @var array<string, string>|null */
    private ?array $table = null;

    /**
     * @param array<string, string> $overrides
     * @param array<string, string> $prefixes proto-prefix => id | host:port
     * @param array<string, string> $snapshot id => host:port
     * @param \Closure(): array<string, string> $discover id => host:port; throws ApiException
     */
    public function __construct(
        private readonly string $discoveryUrl,
        private readonly array $overrides,
        private readonly array $prefixes,
        private readonly array $snapshot,
        private readonly \Closure $discover,
        private readonly ?CacheInterface $cache,
        private readonly LoggerInterface $logger,
    ) {}

    /** @return string host:port */
    public function resolve(string $service, string $method): string
    {
        if (str_starts_with($service, self::ENDPOINT_SERVICE_PREFIX)) {
            return $this->discoveryUrl;
        }
        $full = "$service.$method";
        $best = null;
        foreach ($this->overrides as $prefix => $address) {
            $prefix = (string) $prefix;
            if (self::covers($prefix, $full) && ($best === null || \strlen($prefix) > \strlen($best))) {
                $best = $prefix;
            }
        }
        if ($best !== null) {
            return $this->overrides[$best];
        }
        for ($p = $full;; $p = substr($p, 0, $dot)) {
            if (isset($this->prefixes[$p])) {
                $value = $this->prefixes[$p];

                return str_contains($value, ':') ? $value : $this->lookup($value, $full);
            }
            $dot = strrpos($p, '.');
            if ($dot === false) {
                break;
            }
        }

        throw new EndpointException("No endpoint for $full: add it to endpointOverrides");
    }

    public function assertResolvable(string $service): void
    {
        if (str_starts_with($service, self::ENDPOINT_SERVICE_PREFIX)) {
            return;
        }
        foreach ([$this->overrides, $this->prefixes] as $map) {
            foreach ($map as $prefix => $_) {
                $prefix = (string) $prefix;
                if (self::covers($prefix, $service) || str_starts_with($prefix, $service . '.')) {
                    return;
                }
            }
        }

        throw new EndpointException("No endpoint known for service $service: add it to endpointOverrides");
    }

    private static function covers(string $prefix, string $full): bool
    {
        return $prefix === $full || str_starts_with($full, $prefix . '.');
    }

    private function lookup(string $id, string $full): string
    {
        $table = $this->table ?? $this->loadTable();
        if ($table !== []) { // an empty answer is not remembered: the next call asks discovery again
            $this->table = $table;
        }

        return $table[$id] ?? throw new EndpointException("Endpoint id '$id' (for $full) is missing from the discovery response");
    }

    /** @return array<string, string> */
    private function loadTable(): array
    {
        $key = 'yc_sdk.endpoints.' . substr(hash('sha256', $this->discoveryUrl), 0, 32);
        if ($this->cache !== null) {
            try {
                $hit = $this->cache->get($key);
                if (self::isTable($hit)) {
                    return $hit;
                }
            } catch (\Throwable $e) {
                $this->logger->warning('Endpoint cache read failed: ' . $e->getMessage());
            }
        }
        try {
            $table = ($this->discover)();
        } catch (ApiException $e) {
            if ($this->discoveryUrl !== Sdk::DEFAULT_DISCOVERY_URL) {
                throw new EndpointException("Endpoint discovery at {$this->discoveryUrl} failed: " . $e->getMessage(), 0, $e);
            }
            $this->logger->warning('Endpoint discovery failed, using built-in snapshot: ' . $e->getMessage());

            return $this->snapshot;
        }
        if ($this->cache !== null && $table !== []) {
            try {
                $this->cache->set($key, $table, self::CACHE_TTL);
            } catch (\Throwable $e) {
                $this->logger->warning('Endpoint cache write failed: ' . $e->getMessage());
            }
        }

        return $table;
    }

    /** @phpstan-assert-if-true array<string, string> $v */
    private static function isTable(mixed $v): bool
    {
        if (!\is_array($v) || $v === []) {
            return false;
        }
        foreach ($v as $id => $address) {
            if (!\is_string($id) || !\is_string($address)) {
                return false;
            }
        }

        return true;
    }
}
