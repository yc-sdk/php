<?php

declare(strict_types=1);

namespace YcSdk\Internal\Credentials;

use Psr\Log\NullLogger;
use YcSdk\CredentialsProvider;
use YcSdk\Exception\CredentialsException;
use YcSdk\Sdk;

/**
 * @internal
 *
 * In probe mode (used by the default chain) the very first request gets a 1 s timeout and no retries on a network
 * error: off-cloud the metadata address usually drops packets, and 5 attempts would cost ~11.5 s on every call.
 * Once the service has answered at all, requests are retried as usual.
 *
 * The token stays in memory and never goes to the shared cache of the Sdk: the URL is the same on every VM, so it does
 * not tell whose token it is.
 */
final class MetadataService implements CredentialsProvider, Bindable
{
    public const DEFAULT_URL = 'http://169.254.169.254/computeMetadata/v1/instance/service-accounts/default/token';
    private const ATTEMPTS = 5;
    private const TIMEOUT = 2;
    private const PROBE_TIMEOUT = 1;
    private const NO_RESPONSE = 'retry:request failed';

    private readonly string $url;
    private readonly TokenCache $cache;
    private bool $answered = false;
    private bool $unreachable = false;

    public function __construct(?string $url = null, ?Sdk $sdk = null, private readonly bool $probe = false)
    {
        $this->url = $url ?? self::DEFAULT_URL;
        $this->cache = new TokenCache($this->url, null, $sdk?->logger() ?? new NullLogger());
    }

    public function bind(Sdk $sdk): CredentialsProvider
    {
        return new self($this->url, $sdk, $this->probe);
    }

    /** True once a probe-mode first request failed without any HTTP response. */
    public function unreachable(): bool
    {
        return $this->unreachable;
    }

    public function getToken(): string
    {
        return $this->cache->token(function (): array {
            $error = '';
            for ($n = 0; $n < self::ATTEMPTS; ++$n) {
                if ($n > 0) {
                    usleep((int) (100_000 * 2 ** ($n - 1)));
                }
                $probing = $this->probe && !$this->answered;
                $r = $this->request($probing ? self::PROBE_TIMEOUT : self::TIMEOUT);
                if (\is_array($r)) {
                    return $r;
                }
                $error = $r;
                if ($probing && $error === self::NO_RESPONSE) {
                    $this->unreachable = true;
                    break;
                }
                if (!str_starts_with($error, 'retry:')) {
                    break;
                }
            }

            throw new CredentialsException('metadata service ' . $this->url . ': ' . preg_replace('/^retry:/', '', $error));
        });
    }

    /** @return array{string, int}|string token and expiry, or an error ("retry:" prefix means retryable) */
    private function request(int $timeout): array|string
    {
        $ctx = stream_context_create(['http' => [
            'method' => 'GET',
            'header' => "Metadata-Flavor: Google\r\n",
            'timeout' => $timeout,
            'ignore_errors' => true,
        ]]);
        $body = @file_get_contents($this->url, false, $ctx);
        $headers = \function_exists('http_get_last_response_headers') ? http_get_last_response_headers() : ($http_response_header ?? null); // @phpstan-ignore nullCoalesce.variable
        $first = \is_array($headers) ? ($headers[0] ?? null) : null;
        if ($body === false || !\is_string($first) || preg_match('{^HTTP/\S+ (\d{3})}', $first, $m) !== 1) {
            return self::NO_RESPONSE;
        }
        $this->answered = true;
        $status = (int) $m[1];
        if ($status >= 500) {
            return "retry:HTTP $status";
        }
        if ($status !== 200) {
            return "HTTP $status";
        }
        $json = json_decode($body, true);
        $token = \is_array($json) ? ($json['access_token'] ?? null) : null;
        $ttl = \is_array($json) ? ($json['expires_in'] ?? null) : null;
        if (!\is_string($token) || $token === '' || !\is_int($ttl)) {
            return 'invalid response';
        }

        return [$token, time() + $ttl];
    }
}
