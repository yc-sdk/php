<?php

declare(strict_types=1);

namespace YcSdk\Internal;

use Google\Protobuf\Internal\Message;
use YcSdk\BidiStream;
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
        private readonly ?Tracing $tracing = null,
    ) {}

    /**
     * @template T of Message
     * @param class-string<T> $response
     * @return T
     */
    public function unary(string $service, string $method, Message $request, string $response, ?CallOptions $options, bool $auth = true): Message
    {
        [$metadata, $requestId, $address, $path, $call, $end] = $this->open($service, $method, $options, $auth, true);
        try {
            /** @var object{message: ?string, metadata: array<string, list<string>>, status: object{code: int, details: string, metadata: array<string, list<string>>}} $r */
            $r = $call->startBatch([
                \Grpc\OP_SEND_INITIAL_METADATA => $metadata,
                \Grpc\OP_SEND_MESSAGE => ['message' => $request->serializeToString()],
                \Grpc\OP_SEND_CLOSE_FROM_CLIENT => true,
                \Grpc\OP_RECV_INITIAL_METADATA => true,
                \Grpc\OP_RECV_MESSAGE => true,
                \Grpc\OP_RECV_STATUS_ON_CLIENT => true,
            ]);
        } catch (\Throwable $e) {
            $end(2); // UNKNOWN: no status arrived
            throw $e;
        }
        if ($r->status->code !== 0) {
            $end($r->status->code);
            throw ApiException::fromStatus($r->status->code, $r->status->details, $r->metadata, $r->status->metadata, $requestId, $path, $address);
        }
        $result = self::decode($response, (string) $r->message, $r->metadata, $r->status->metadata, $requestId, $path, $address, $end);
        $end(0);

        return $result;
    }

    /**
     * @template T of Message
     * @param class-string<T> $response
     * @return \Generator<int, T, mixed, void>
     */
    public function serverStreaming(string $service, string $method, Message $request, string $response, ?CallOptions $options): \Generator
    {
        [$metadata, $requestId, $address, $path, $call, $end] = $this->open($service, $method, $options, true, false);
        try {
            $call->startBatch([
                \Grpc\OP_SEND_INITIAL_METADATA => $metadata,
                \Grpc\OP_SEND_MESSAGE => ['message' => $request->serializeToString()],
                \Grpc\OP_SEND_CLOSE_FROM_CLIENT => true,
            ]);
        } catch (\Throwable $e) {
            $call->cancel();
            $end(2);
            throw $e;
        }
        // A generator that is never started does not run its finally block; this guard, owned by the
        // generator, cancels the call and ends the span when the generator is destroyed.
        $guard = new class ($call, $end) {
            public function __construct(private readonly \Grpc\Call $call, private readonly \Closure $end) {}

            public function __destruct()
            {
                $this->call->cancel();
                ($this->end)(1);
            }
        };

        return $this->receive($call, $response, $requestId, $path, $address, $end, $guard);
    }

    /**
     * @template T of Message
     * @param class-string<T> $response
     * @return \Generator<int, T, mixed, void>
     */
    private function receive(\Grpc\Call $call, string $response, string $requestId, string $path, string $address, \Closure $end, object $guard): \Generator
    {
        $code = null; // null: no status arrived; break / destroy then means CANCELLED
        try {
            /** @var object{metadata: ?array<string, list<string>>} $im */
            $im = $call->startBatch([\Grpc\OP_RECV_INITIAL_METADATA => true]);
            while (true) {
                /** @var object{message: ?string} $m */
                $m = $call->startBatch([\Grpc\OP_RECV_MESSAGE => true]);
                if (!\is_string($m->message)) {
                    break;
                }
                yield self::decode($response, $m->message, $im->metadata ?? [], [], $requestId, $path, $address, $end);
            }
            /** @var object{status: object{code: int, details: string, metadata: array<string, list<string>>}} $r */
            $r = $call->startBatch([\Grpc\OP_RECV_STATUS_ON_CLIENT => true]);
            $code = $r->status->code;
            if ($code !== 0) {
                throw ApiException::fromStatus($code, $r->status->details, $im->metadata ?? [], $r->status->metadata, $requestId, $path, $address);
            }
        } catch (\Throwable $e) {
            $code ??= 2; // transport failure before any status: UNKNOWN
            throw $e;
        } finally {
            $call->cancel(); // no-op after a finished call; on break/destroy cancels the stream
            $end($code ?? 1); // @phpstan-ignore nullCoalesce.variable
        }
    }

    /**
     * @template T of Message
     * @param iterable<Message> $requests
     * @param class-string<T> $response
     * @return T
     */
    public function clientStreaming(string $service, string $method, iterable $requests, string $response, ?CallOptions $options): Message
    {
        [$metadata, $requestId, $address, $path, $call, $end] = $this->open($service, $method, $options, true, false);
        try {
            $call->startBatch([\Grpc\OP_SEND_INITIAL_METADATA => $metadata]);
            foreach ($requests as $request) {
                $call->startBatch([\Grpc\OP_SEND_MESSAGE => ['message' => $request->serializeToString()]]);
            }
            /** @var object{message: ?string, metadata: array<string, list<string>>, status: object{code: int, details: string, metadata: array<string, list<string>>}} $r */
            $r = $call->startBatch([
                \Grpc\OP_SEND_CLOSE_FROM_CLIENT => true,
                \Grpc\OP_RECV_INITIAL_METADATA => true,
                \Grpc\OP_RECV_MESSAGE => true,
                \Grpc\OP_RECV_STATUS_ON_CLIENT => true,
            ]);
        } catch (\Throwable $e) {
            $call->cancel();
            $end(2);
            throw $e;
        }
        if ($r->status->code !== 0) {
            $end($r->status->code);
            throw ApiException::fromStatus($r->status->code, $r->status->details, $r->metadata, $r->status->metadata, $requestId, $path, $address);
        }
        $result = self::decode($response, (string) $r->message, $r->metadata, $r->status->metadata, $requestId, $path, $address, $end);
        $end(0);

        return $result;
    }

    /**
     * @template Q of Message
     * @template T of Message
     * @param class-string<Q> $request only carries the request type for static analysis
     * @param class-string<T> $response
     * @return BidiStream<Q, T>
     */
    public function bidi(string $service, string $method, string $request, string $response, ?CallOptions $options): BidiStream
    {
        [$metadata, $requestId, $address, $path, $call, $end] = $this->open($service, $method, $options, true, false);
        try {
            $call->startBatch([\Grpc\OP_SEND_INITIAL_METADATA => $metadata]);
        } catch (\Throwable $e) {
            $call->cancel();
            $end(2);
            throw $e;
        }

        return new BidiStream(
            $call,
            $response,
            static fn(int $code, string $details, array $initial, array $trailers, ?\Throwable $previous = null): ApiException => ApiException::fromStatus($code, $details, $initial, $trailers, $requestId, $path, $address, $previous),
            $request,
            $end,
        );
    }

    /**
     * @template T of Message
     * @param class-string<T> $class
     * @param array<string, list<string>> $initial
     * @param array<string, list<string>> $trailers
     * @param \Closure(int): void $end ends the span with INTERNAL on failure
     * @return T
     */
    private static function decode(string $class, string $bytes, array $initial, array $trailers, string $requestId, string $path, string $address, \Closure $end): Message
    {
        try {
            $m = new $class();
            $m->mergeFromString($bytes);

            return $m;
        } catch (\Exception $e) {
            $end(13);
            throw ApiException::fromStatus(13, "cannot decode $class: " . $e->getMessage(), $initial, $trailers, $requestId, $path, $address, $e);
        }
    }

    /** @return array{array<string, list<string>>, string, string, string, \Grpc\Call, \Closure(int): void} metadata, request id, address, path, call, span end.
     *  The span starts last, after everything that can throw before a status (bad headers, token, endpoint): such failures produce no span. */
    private function open(string $service, string $method, ?CallOptions $options, bool $auth, bool $idempotent): array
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
        if ($idempotent) {
            $metadata['idempotency-key'] = [$options->idempotencyKey ?? Uuid::v4()];
        }
        if ($auth) {
            $metadata['authorization'] = ['Bearer ' . ($this->token)()];
        }

        $timeout = $options?->timeout;
        $deadline = $timeout === null
            ? \Grpc\Timeval::infFuture()
            : \Grpc\Timeval::now()->add(new \Grpc\Timeval((int) round($timeout * 1e6)));

        $call = new \Grpc\Call($this->channel($address), $path, $deadline);
        $end = $this->tracing?->start($service, $method, $address, $metadata) ?? static function (int $code): void {};

        return [$metadata, $requestId, $address, $path, $call, $end];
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
            if (preg_match('/^[0-9a-z_.-]+$/D', $name) !== 1) {
                throw new UsageException("header '$name': invalid header name");
            }
            if (!\is_string($value) || preg_match('/^[\x20-\x7e]*$/D', $value) !== 1) { // @phpstan-ignore function.alreadyNarrowedType
                throw new UsageException("header '$name': value must be a printable ASCII string");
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
