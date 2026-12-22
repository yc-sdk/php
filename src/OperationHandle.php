<?php

declare(strict_types=1);

namespace YcSdk;

use Google\Protobuf\Any;
use Google\Protobuf\Internal\Message;
use Google\Protobuf\Timestamp;
use YcSdk\Exception\ApiException;
use YcSdk\Exception\OperationException;
use YcSdk\Exception\OperationTimeoutException;
use YcSdk\Exception\UsageException;
use YcSdk\Operation\CancelOperationRequest;
use YcSdk\Operation\GetOperationRequest;
use YcSdk\Operation\Operation;

/**
 * @template-covariant TMetadata
 * @template-covariant TResponse
 */
final class OperationHandle
{
    private const SERVICE = 'yandex.cloud.operation.OperationService';
    private const CALL_TIMEOUT = 30.0;

    /**
     * @internal
     * @param string $method full path of the originating call, `/pkg.Service/Method`
     * @param class-string<Message>|null $metadata null: no metadata; Any::class: undecoded
     * @param class-string<Message>|null $response null: Empty; Any::class: undecoded
     */
    public function __construct(
        private readonly Sdk $sdk,
        private Operation $operation,
        private readonly string $method,
        private readonly ?string $metadata,
        private readonly ?string $response,
    ) {}

    public function id(): string
    {
        return $this->operation->getId();
    }

    public function description(): string
    {
        return $this->operation->getDescription();
    }

    public function createdAt(): ?Timestamp
    {
        return $this->operation->getCreatedAt();
    }

    public function done(): bool
    {
        return $this->operation->getDone();
    }

    /** @return TMetadata|null */
    public function metadata(): mixed
    {
        return $this->decode($this->metadata, $this->operation->getMetadata());
    }

    /**
     * Polls until the operation is done; `timeout` bounds the whole wait, including polling sleeps.
     *
     * @return TResponse
     */
    public function wait(?float $pollInterval = null, ?float $timeout = null): mixed
    {
        $interval = $pollInterval ?? $this->sdk->pollInterval();
        if (!($interval > 0 && is_finite($interval))) {
            throw new UsageException('pollInterval must be > 0');
        }
        if ($timeout !== null && !($timeout > 0)) {
            throw new UsageException('timeout must be > 0');
        }
        $deadline = $timeout === null ? null : hrtime(true) / 1e9 + $timeout;
        $remaining = static fn(): float => $deadline === null ? INF : $deadline - hrtime(true) / 1e9;

        while (!$this->operation->getDone()) {
            if ($remaining() <= 0) {
                throw new OperationTimeoutException($this->id(), (float) $timeout);
            }
            usleep((int) (min($interval, $remaining()) * 1e6));
            $left = $remaining();
            if ($left <= 0) {
                throw new OperationTimeoutException($this->id(), (float) $timeout);
            }
            try {
                $this->operation = $this->sdk->transport()->unary(
                    self::SERVICE,
                    'Get',
                    (new GetOperationRequest())->setOperationId($this->id()),
                    Operation::class,
                    new CallOptions(timeout: min(self::CALL_TIMEOUT, $left)),
                );
            } catch (ApiException $e) {
                // The deadline was clipped to the remainder of wait(): this is our timeout, not the server's.
                if ($e->getCode() === 4 && $left < self::CALL_TIMEOUT) {
                    throw new OperationTimeoutException($this->id(), (float) $timeout, $e);
                }
                throw $e;
            }
        }

        $error = $this->operation->getError();
        if ($error !== null) {
            throw new OperationException($error->getCode(), $error->getMessage(), $this->id(), iterator_to_array($error->getDetails(), false));
        }
        if ($this->response === null) {
            return null; // @phpstan-ignore return.type
        }
        $any = $this->operation->getResponse();
        if ($any === null) {
            if ($this->response === Any::class) {
                // Any without a response is legitimately null; TResponse is documented as non-null for typed handles.
                return null; // @phpstan-ignore return.type
            }
            throw $this->internal('operation done without response');
        }

        return $this->decode($this->response, $any);
    }

    /** @return OperationHandle<TMetadata, TResponse> */
    public function cancel(?CallOptions $options = null): self
    {
        $options = $options === null
            ? new CallOptions(timeout: self::CALL_TIMEOUT)
            : new CallOptions($options->timeout ?? self::CALL_TIMEOUT, $options->headers, $options->idempotencyKey);
        $op = $this->sdk->transport()->unary(
            self::SERVICE,
            'Cancel',
            (new CancelOperationRequest())->setOperationId($this->id()),
            Operation::class,
            $options,
        );

        return new self($this->sdk, $op, $this->method, $this->metadata, $this->response);
    }

    public function raw(): Operation
    {
        return $this->operation;
    }

    /** @param class-string<Message>|null $class */
    private function decode(?string $class, ?Any $any): mixed
    {
        if ($class === null || $any === null) {
            return null;
        }
        if ($class === Any::class) {
            return $any;
        }
        try {
            $m = new $class();
            $m->mergeFromString($any->getValue());

            return $m;
        } catch (\Exception $e) {
            throw $this->internal('cannot decode ' . $class . ': ' . $e->getMessage(), $e);
        }
    }

    private function internal(string $message, ?\Throwable $previous = null): ApiException
    {
        return new ApiException(13, $message, '', null, $this->method, '', [], $previous);
    }
}
