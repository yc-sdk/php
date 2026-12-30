<?php

declare(strict_types=1);

namespace YcSdk\Codegen;

use YcSdk\Endpoint\ListApiEndpointsResponse;

/** `composer harvest`: go-sdk endpoint map + ApiEndpointService.List + probe gate (endpoint-data design 4). */
final class Harvest
{
    public const GO_MAP_URL = 'https://raw.githubusercontent.com/yandex-cloud/go-sdk/v2/services/endpoints/dynamic_endpoints.go';
    public const DISCOVERY = 'api.cloud.yandex.net:443';

    /** Pauses in seconds between attempts: four attempts in all. */
    public const DELAYS = [10.0, 30.0, 60.0];

    /**
     * Fetches the go-sdk map; a connection failure, a timeout, HTTP 429 or 5xx are retried.
     *
     * @param list<float> $delays
     */
    public static function fetchGoMap(string $url = self::GO_MAP_URL, array $delays = self::DELAYS): string
    {
        return self::withRetries($delays, static function () use ($url): array {
            // fopen + wrapper_data instead of $http_response_header: it is undefined on a failed connect and deprecated in PHP 8.4
            $stream = @fopen($url, 'r', false, stream_context_create(['http' => ['timeout' => 30, 'ignore_errors' => true]]));
            if ($stream === false) {
                $why = error_get_last()['message'] ?? '';

                return [null, rtrim("Cannot download $url: $why", ': ')];
            }
            $meta = stream_get_meta_data($stream);
            $body = (string) stream_get_contents($stream);
            $timedOut = stream_get_meta_data($stream)['timed_out'];
            fclose($stream);
            if ($timedOut) {
                return [null, "Cannot download $url: timed out"];
            }
            $status = '';
            foreach (is_array($meta['wrapper_data'] ?? null) ? $meta['wrapper_data'] : [] as $line) {
                if (is_string($line) && str_starts_with($line, 'HTTP/')) {
                    $status = $line; // the last one: redirects add earlier status lines
                }
            }
            if (preg_match('#^HTTP/\S+ 200\b#', $status) === 1) {
                return [$body, null];
            }
            $code = preg_match('#^HTTP/\S+ (\d{3})\b#', $status, $m) === 1 ? (int) $m[1] : 0;
            if ($code === 429 || $code >= 500) {
                return [null, "Cannot download $url: $status"];
            }

            throw new GeneratorException("Cannot download $url: $status");
        });
    }

    /**
     * @param list<float> $delays
     * @return array<string, string> id => address
     */
    public static function listEndpoints(string $address = self::DISCOVERY, ?string $rootCert = null, array $delays = self::DELAYS): array
    {
        $r = self::withRetries($delays, static function () use ($address, $rootCert): array {
            $channel = ProbeWorker::channel($address, $rootCert);
            try {
                $call = ProbeWorker::call($channel, '/yandex.cloud.endpoint.ApiEndpointService/List', 30.0);
            } finally {
                $channel->close();
            }
            if ($call['code'] === 14 || $call['code'] === 4) { // UNAVAILABLE, DEADLINE_EXCEEDED
                return [null, 'List failed: ' . Probe::codeName($call['code']) . ' ' . $call['details']];
            }

            return [$call, null];
        });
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

    /**
     * Runs $attempt until it returns a value, or returns [null, $reason] for a transient failure.
     * A transient failure is retried after the next pause; after the last one it throws with $reason.
     * Any GeneratorException from $attempt is final.
     *
     * @template T
     * @param list<float> $delays
     * @param \Closure(): (array{T, null}|array{null, string}) $attempt
     * @return T
     */
    private static function withRetries(array $delays, \Closure $attempt): mixed
    {
        $result = $attempt();
        foreach ($delays as $delay) {
            if ($result[1] === null) {
                break;
            }
            fwrite(STDERR, "harvest: {$result[1]}; retrying in {$delay} s\n");
            usleep((int) ($delay * 1e6));
            $result = $attempt();
        }
        if ($result[1] !== null) {
            throw new GeneratorException($result[1]);
        }

        return $result[0];
    }

    /**
     * The previous harvest for the probe gate: the committed file, else the file on disk, else none.
     *
     * @return array{source: string, data: ?array{map: array<string, string>, snapshot: array<string, string>, missing: array<string, string>}}
     */
    public static function baseline(string $root): array
    {
        $rel = 'tools/codegen/endpoints/harvested.json';
        $proc = @proc_open(
            ['git', '-C', $root, 'show', "HEAD:$rel"],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
        );
        if (\is_resource($proc)) {
            $blob = (string) stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            if (proc_close($proc) === 0) {
                return ['source' => "HEAD:$rel", 'data' => self::parseBaseline($blob, "HEAD:$rel")];
            }
        }
        $file = "$root/$rel";
        if (is_file($file)) {
            return ['source' => "$file (on disk)", 'data' => self::parseBaseline(EndpointData::load($file), $file)];
        }

        return ['source' => 'none (absolute gate)', 'data' => null];
    }

    /** @return array{map: array<string, string>, snapshot: array<string, string>, missing: array<string, string>} */
    private static function parseBaseline(string $json, string $source): array
    {
        try {
            return EndpointData::parseHarvested($json);
        } catch (GeneratorException $e) {
            throw EndpointData::inFile($source, $e);
        }
    }

    /** @return int 0: the gate is green, 1: there are fails, 2: only missing or stale (release, then go red) */
    public static function run(string $root, ProbeRunner $runner): int
    {
        $started = microtime(true);
        $api = $root . '/cloudapi';
        $targets = array_values(array_filter(Protoc::targets($api), static fn(string $f): bool => str_starts_with($f, 'yandex/')));
        $set = Protoc::ensure(__DIR__ . '/../protoc.json', __DIR__ . '/../.cache')->descriptorSet([$api, $api . '/third_party/googleapis'], $targets);
        $services = EndpointMap::services($set, $targets);
        $methods = array_merge(...array_column($services, 'methods'));

        $dir = $root . '/tools/codegen/endpoints';
        try {
            $overrides = EndpointData::parseOverrides(EndpointData::load("$dir/overrides.json"), $methods);
        } catch (GeneratorException $e) {
            throw EndpointData::inFile("$dir/overrides.json", $e);
        }
        $baseline = self::baseline($root);
        echo "Baseline: {$baseline['source']}\n";
        $previous = $baseline['data'];

        $map = EndpointData::parseGoMap(self::fetchGoMap());
        $snapshot = self::listEndpoints();
        ksort($map, SORT_STRING);
        $harvested = ['map' => $map, 'snapshot' => $snapshot, 'missing' => []];
        $harvested['missing'] = EndpointMap::missing($services, $overrides, $harvested, $previous);
        if (file_put_contents("$dir/harvested.json", EndpointData::canonical($harvested)) === false) {
            throw new GeneratorException("Cannot write $dir/harvested.json");
        }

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

        return self::exitCode($verdicts);
    }

    /** @param array<string, Verdict> $verdicts */
    public static function exitCode(array $verdicts): int
    {
        $levels = array_column($verdicts, 'level');
        if (in_array('fail', $levels, true)) {
            return 1;
        }

        return array_intersect(['missing', 'stale'], $levels) !== [] ? 2 : 0;
    }
}
