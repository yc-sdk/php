<?php

declare(strict_types=1);

namespace YcSdk\Codegen;

use YcSdk\Endpoint\ListApiEndpointsResponse;

/** `composer harvest`: go-sdk endpoint map + ApiEndpointService.List + probe gate (endpoint-data design 4). */
final class Harvest
{
    public const GO_MAP_URL = 'https://raw.githubusercontent.com/yandex-cloud/go-sdk/v2/services/endpoints/dynamic_endpoints.go';
    public const DISCOVERY = 'api.cloud.yandex.net:443';

    public static function fetchGoMap(string $url = self::GO_MAP_URL): string
    {
        // fopen + wrapper_data instead of $http_response_header: it is undefined on a failed connect and deprecated in PHP 8.4
        $stream = @fopen($url, 'r', false, stream_context_create(['http' => ['timeout' => 30, 'ignore_errors' => true]]));
        if ($stream === false) {
            throw new GeneratorException("Cannot download $url");
        }
        $wrapper = stream_get_meta_data($stream)['wrapper_data'] ?? [];
        $status = is_array($wrapper) && is_string($wrapper[0] ?? null) ? $wrapper[0] : '';
        $body = (string) stream_get_contents($stream);
        fclose($stream);
        if (!str_contains($status, ' 200 ')) {
            throw new GeneratorException("Cannot download $url: $status");
        }

        return $body;
    }

    /** @return array<string, string> id => address */
    public static function listEndpoints(string $address = self::DISCOVERY, ?string $rootCert = null): array
    {
        $channel = ProbeWorker::channel($address, $rootCert);
        try {
            $r = ProbeWorker::call($channel, '/yandex.cloud.endpoint.ApiEndpointService/List', 30.0);
        } finally {
            $channel->close();
        }
        if ($r['code'] !== 0 || $r['message'] === null) {
            throw new GeneratorException('List failed: ' . Probe::codeName($r['code']) . ' ' . $r['details']);
        }
        $response = new ListApiEndpointsResponse();
        $response->mergeFromString($r['message']);
        if ($response->getNextPageToken() !== '') {
            throw new GeneratorException('List response: next_page_token is set, the list is paginated');
        }
        $snapshot = [];
        foreach ($response->getEndpoints() as $endpoint) {
            $snapshot[$endpoint->getId()] = $endpoint->getAddress();
        }
        if ($snapshot === []) {
            throw new GeneratorException('List returned no endpoints');
        }
        ksort($snapshot, SORT_STRING);

        return $snapshot;
    }

    /** @return int 0: the gate is green, 1: there are fails */
    public static function run(string $root, ProbeRunner $runner): int
    {
        $started = microtime(true);
        $api = $root . '/cloudapi';
        $targets = array_values(array_filter(Protoc::targets($api), static fn(string $f): bool => str_starts_with($f, 'yandex/')));
        $set = Protoc::ensure(__DIR__ . '/../protoc.json', __DIR__ . '/../.cache')->descriptorSet([$api, $api . '/third_party/googleapis'], $targets);
        $services = EndpointMap::services($set, $targets);
        $methods = array_merge(...array_column($services, 'methods'));

        $dir = $root . '/tools/codegen/endpoints';
        $overrides = EndpointData::parseOverrides(EndpointData::load("$dir/overrides.json"), $methods);
        $previous = is_file("$dir/harvested.json") ? EndpointData::parseHarvested(EndpointData::load("$dir/harvested.json")) : null;

        $map = EndpointData::parseGoMap(self::fetchGoMap());
        $snapshot = self::listEndpoints();
        ksort($map, SORT_STRING);
        $harvested = ['map' => $map, 'snapshot' => $snapshot];
        file_put_contents("$dir/harvested.json", EndpointData::canonical($harvested));

        $verdicts = ProbeGate::run($services, $overrides, $harvested, $previous, $runner);
        $summary = Probe::summary($verdicts);
        $line = sprintf(
            "%d go-map rules, %d List ids, %d services, %.1f s\n",
            count($map),
            count($snapshot),
            count($services),
            microtime(true) - $started,
        );
        echo $line, $summary, "\n";
        $stepSummary = getenv('GITHUB_STEP_SUMMARY');
        if (is_string($stepSummary) && $stepSummary !== '') {
            file_put_contents($stepSummary, "### composer harvest\n\n```\n$line$summary\n```\n", FILE_APPEND);
        }

        foreach ($verdicts as $verdict) {
            if ($verdict->level === 'fail') {
                return 1;
            }
        }

        return 0;
    }
}
