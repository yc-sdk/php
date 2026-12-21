<?php

declare(strict_types=1);

namespace YcSdk\Internal;

use Google\Protobuf\Internal\Message;
use YcSdk\CallOptions;
use YcSdk\Exception\ApiException;
use YcSdk\Exception\UsageException;
use YcSdk\TlsOptions;

/** @internal */
final class Transport
{
    /** @var array<string, \Grpc\Channel> */
    private array $channels = [];

    /**
     * @param \Closure(): string $token
     * @param array<string, int|string> $channelOptions
     * @param array<string, string> $headers lower-cased
     */
    public function __construct(
        private readonly EndpointResolver $resolver,
        private readonly \Closure $token,
        private readonly ?TlsOptions $tls,
        private readonly array $channelOptions,
        private readonly string $serviceConfig,
        private readonly array $headers,
    ) {}

    /**
     * @template T of Message
     * @param class-string<T> $response
     * @return T
     */
    public function unary(string $service, string $method, Message $request, string $response, ?CallOptions $options, bool $auth = true): Message
    {
        $custom = self::customHeaders($options);
        $address = $this->resolver->resolve($service, $method);
        $path = "/$service/$method";

        $metadata = [];
        foreach ($this->headers as $name => $value) {
            $metadata[$name] = [$value];
        }
        foreach ($custom as $name => $value) {
            $metadata[$name] = [$value];
        }
        $requestId = $metadata['x-request-id'][0] ??= Uuid::v4();
        $metadata['x-client-trace-id'] ??= [Uuid::v4()];
        $metadata['idempotency-key'] = [$options->idempotencyKey ?? Uuid::v4()];
        if ($auth) {
            $metadata['authorization'] = ['Bearer ' . ($this->token)()];
        }

        $timeout = $options?->timeout;
        $deadline = $timeout === null
            ? \Grpc\Timeval::infFuture()
            : \Grpc\Timeval::now()->add(new \Grpc\Timeval((int) round($timeout * 1e6)));

        $call = new \Grpc\Call($this->channel($address), $path, $deadline);
        /** @var object{message: ?string, metadata: array<string, list<string>>, status: object{code: int, details: string, metadata: array<string, list<string>>}} $r */
        $r = $call->startBatch([
            \Grpc\OP_SEND_INITIAL_METADATA => $metadata,
            \Grpc\OP_SEND_MESSAGE => ['message' => $request->serializeToString()],
            \Grpc\OP_SEND_CLOSE_FROM_CLIENT => true,
            \Grpc\OP_RECV_INITIAL_METADATA => true,
            \Grpc\OP_RECV_MESSAGE => true,
            \Grpc\OP_RECV_STATUS_ON_CLIENT => true,
        ]);
        if ($r->status->code !== 0) {
            throw ApiException::fromStatus(
                $r->status->code,
                $r->status->details,
                $r->metadata,
                $r->status->metadata,
                $requestId,
                $path,
                $address,
            );
        }
        $result = new $response();
        $result->mergeFromString((string) $r->message);

        return $result;
    }

    /** @return array<string, string> lower-cased call headers */
    private static function customHeaders(?CallOptions $options): array
    {
        $out = [];
        foreach ($options->headers ?? [] as $name => $value) {
            $name = strtolower((string) $name);
            if ($name === 'authorization' || str_ends_with($name, '-bin')) {
                throw new UsageException("header '$name' is not allowed in CallOptions::headers");
            }
            $out[$name] = $value;
        }

        return $out;
    }

    private function channel(string $address): \Grpc\Channel
    {
        return $this->channels[$address] ??= new \Grpc\Channel($address, [
            'credentials' => \Grpc\ChannelCredentials::createSsl($this->tls?->rootCerts, $this->tls?->privateKey, $this->tls?->certChain),
            'grpc.service_config' => $this->serviceConfig,
            'grpc.service_config_disable_resolution' => 1,
            'grpc.enable_retries' => 1,
        ] + $this->channelOptions);
    }
}
