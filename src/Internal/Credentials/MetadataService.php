<?php

declare(strict_types=1);

namespace YcSdk\Internal\Credentials;

use Psr\Log\NullLogger;
use YcSdk\CredentialsProvider;
use YcSdk\Exception\CredentialsException;
use YcSdk\Sdk;

/** @internal */
final class MetadataService implements CredentialsProvider, Bindable
{
    public const DEFAULT_URL = 'http://169.254.169.254/computeMetadata/v1/instance/service-accounts/default/token';
    private const ATTEMPTS = 5;

    private readonly string $url;
    private readonly TokenCache $cache;

    public function __construct(?string $url = null, ?Sdk $sdk = null)
    {
        $this->url = $url ?? self::DEFAULT_URL;
        $this->cache = new TokenCache($this->url, $sdk?->cache(), $sdk?->logger() ?? new NullLogger());
    }

    public function bind(Sdk $sdk): CredentialsProvider
    {
        return new self($this->url, $sdk);
    }

    public function getToken(): string
    {
        return $this->cache->token(function (): array {
            $error = '';
            for ($n = 0; $n < self::ATTEMPTS; ++$n) {
                if ($n > 0) {
                    usleep((int) (100_000 * 2 ** ($n - 1)));
                }
                $r = $this->request();
                if (\is_array($r)) {
                    return $r;
                }
                $error = $r;
                if (!str_starts_with($error, 'retry:')) {
                    break;
                }
            }

            throw new CredentialsException('metadata service ' . $this->url . ': ' . preg_replace('/^retry:/', '', $error));
        });
    }

    /** @return array{string, int}|string token and expiry, or an error ("retry:" prefix means retryable) */
    private function request(): array|string
    {
        $ctx = stream_context_create(['http' => [
            'method' => 'GET',
            'header' => "Metadata-Flavor: Google\r\n",
            'timeout' => 2,
            'ignore_errors' => true,
        ]]);
        $body = @file_get_contents($this->url, false, $ctx);
        $headers = \function_exists('http_get_last_response_headers') ? http_get_last_response_headers() : ($http_response_header ?? null); // @phpstan-ignore nullCoalesce.variable
        $first = \is_array($headers) ? ($headers[0] ?? null) : null;
        if ($body === false || !\is_string($first) || preg_match('{^HTTP/\S+ (\d{3})}', $first, $m) !== 1) {
            return 'retry:request failed';
        }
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
