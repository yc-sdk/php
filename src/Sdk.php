<?php

declare(strict_types=1);

namespace YcSdk;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Psr\SimpleCache\CacheInterface;
use YcSdk\Exception\ConfigException;
use YcSdk\Exception\CredentialsException;
use YcSdk\Exception\EndpointException;
use YcSdk\Internal\Credentials\Bindable;
use YcSdk\Internal\Discovery;
use YcSdk\Internal\EndpointResolver;
use YcSdk\Internal\ServiceConfig;
use YcSdk\Internal\Tracing;
use YcSdk\Internal\Transport;

final class Sdk
{
    public const DEFAULT_DISCOVERY_URL = 'api.cloud.yandex.net:443';

    private const HOST_PORT = '/^[^\s:]+:\d+$/D';

    private const FORBIDDEN_CHANNEL_OPTIONS = [
        'credentials', 'force_new', 'grpc.service_config',
        'grpc.service_config_disable_resolution', 'grpc.enable_retries',
    ];

    /** @var array<string, string> lower-case header names */
    private readonly array $headers;
    private readonly LoggerInterface $logger;
    private readonly CredentialsProvider $credentials;
    private ?Transport $transport = null;
    private ?EndpointResolver $resolver = null;

    /**
     * @param array<string, string> $endpointOverrides
     * @param array<string, int|string> $channelOptions
     * @param array<string, string> $headers
     */
    public function __construct(
        ?CredentialsProvider $credentials = null,
        private readonly string $discoveryUrl = self::DEFAULT_DISCOVERY_URL,
        private readonly array $endpointOverrides = [],
        private readonly ?TlsOptions $tls = null,
        private readonly array $channelOptions = [],
        array $headers = [],
        private readonly RetryConfig $retry = new RetryConfig(),
        private readonly float $pollInterval = 1.0,
        private readonly ?CacheInterface $cache = null,
        ?LoggerInterface $logger = null,
        private readonly bool $tracing = false,
    ) {
        $lower = [];
        foreach ($headers as $name => $value) {
            $name = strtolower((string) $name);
            if ($name === 'authorization' || str_ends_with($name, '-bin')) {
                throw new ConfigException("header '$name' is not allowed in headers");
            }
            if (preg_match('/^[0-9a-z_.-]+$/D', $name) !== 1) {
                throw new ConfigException("header '$name': invalid header name");
            }
            if (!is_string($value) || preg_match('/^[\x20-\x7e]*$/D', $value) !== 1) { // @phpstan-ignore function.alreadyNarrowedType
                throw new ConfigException("header '$name': value must be a printable ASCII string");
            }
            $lower[$name] = $value;
        }
        $this->headers = $lower;
        $this->logger = $logger ?? new NullLogger();
        $credentials ??= Credentials::default();
        $this->credentials = $credentials instanceof Bindable ? $credentials->bind($this) : $credentials;

        foreach ($channelOptions as $key => $value) {
            $key = (string) $key;
            if (in_array($key, self::FORBIDDEN_CHANNEL_OPTIONS, true) || str_starts_with($key, 'grpc.internal.')) {
                throw new ConfigException("channelOptions: '$key' is managed by the SDK");
            }
            if (!is_int($value) && !is_string($value)) { // @phpstan-ignore booleanAnd.alwaysFalse, function.alreadyNarrowedType
                throw new ConfigException("channelOptions: value of '$key' must be int or string");
            }
        }

        foreach ($retry->methods as $key => $m) {
            $key = (string) $key;
            if (preg_match('/^[A-Za-z_]\w*(\.[A-Za-z_]\w*)+(\/[A-Za-z_]\w*)?$/D', $key) !== 1) {
                throw new ConfigException("retry: bad method key '$key', expected 'package.Service' or 'package.Service/Method'");
            }
            if ($m->maxAttempts !== null && ($m->maxAttempts < 1 || $m->maxAttempts > 5)) {
                throw new ConfigException("retry '$key': maxAttempts must be 1..5");
            }
            if ($m->initialBackoff !== null && $m->initialBackoff < 0.001) {
                throw new ConfigException("retry '$key': initialBackoff must be >= 0.001");
            }
            if ($m->maxBackoff !== null && $m->maxBackoff < 0.001) {
                throw new ConfigException("retry '$key': maxBackoff must be >= 0.001");
            }
            if ($m->codes === []) {
                throw new ConfigException("retry '$key': codes must not be empty");
            }
            foreach ($m->codes ?? [] as $code) {
                if (!is_int($code) || $code < 1 || $code > 16) { // @phpstan-ignore function.alreadyNarrowedType
                    throw new ConfigException("retry '$key': codes must be integers 1..16, got " . json_encode($code));
                }
            }
        }

        foreach ($endpointOverrides as $prefix => $addr) {
            if (preg_match(self::HOST_PORT, $addr) !== 1) {
                throw new ConfigException("endpointOverrides['$prefix']: '$addr' is not host:port");
            }
        }

        if (preg_match(self::HOST_PORT, $discoveryUrl) !== 1) {
            throw new ConfigException("discoveryUrl: '$discoveryUrl' is not host:port");
        }

        if (!($pollInterval > 0 && is_finite($pollInterval))) {
            throw new ConfigException('pollInterval must be > 0');
        }

        if ($tracing && !interface_exists(\OpenTelemetry\API\Trace\TracerProviderInterface::class)) {
            throw new ConfigException('tracing requires open-telemetry/api: composer require open-telemetry/api');
        }
    }

    /** @internal */
    public function pollInterval(): float
    {
        return $this->pollInterval;
    }

    /** @internal */
    public function transport(): Transport
    {
        return $this->transport ??= new Transport($this->resolver(), $this->token(...), $this->tls, $this->channelOptions, ServiceConfig::json($this->retry, self::runtime()['streaming']), $this->headers, $this->tracing ? new Tracing() : null);
    }

    /** @return array{prefixes: array<string, string>, snapshot: array<string, string>, streaming: list<array{string, string}>} */
    private static function runtime(): array
    {
        /** @var array{prefixes: array<string, string>, snapshot: array<string, string>, streaming: list<array{string, string}>} */
        static $data = require dirname(__DIR__) . '/generated/runtime.php';

        return $data;
    }

    /** @internal */
    public function cache(): ?CacheInterface
    {
        return $this->cache;
    }

    /** @internal */
    public function logger(): LoggerInterface
    {
        return $this->logger;
    }

    /** @internal */
    public function resolver(): EndpointResolver
    {
        $data = self::runtime();

        return $this->resolver ??= new EndpointResolver(
            $this->discoveryUrl,
            $this->endpointOverrides,
            $data['prefixes'],
            $data['snapshot'],
            fn(): array => Discovery::fetch($this->transport()),
            $this->cache,
            $this->logger,
        );
    }

    private function token(): string
    {
        $provider = $this->credentials;
        try {
            return $provider->getToken();
        } catch (CredentialsException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new CredentialsException('Credentials provider failed: ' . $e->getMessage(), 0, $e);
        }
    }
}
