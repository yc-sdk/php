<?php

declare(strict_types=1);

namespace YcSdk\Tests\Fixtures;

use Google\Protobuf\Any;
use Google\Protobuf\Duration;
use Google\Protobuf\ListValue;
use Google\Protobuf\Timestamp;
use Google\Protobuf\Value;
use YcSdk\BidiStream;
use YcSdk\CallOptions;
use YcSdk\Internal\ServiceStub;
use YcSdk\OperationHandle;

/** Shape of generated clients (Task 7); never executed, only analysed by PHPStan. */
final class ContractSample
{
    public function __construct(private ServiceStub $stub) {}

    public function unary(Timestamp $request, ?CallOptions $options = null): Duration
    {
        return $this->stub->unary('Get', $request, Duration::class, $options);
    }

    /** @return OperationHandle<Timestamp, Duration> */
    public function opBoth(Timestamp $request, ?CallOptions $options = null): OperationHandle
    {
        return $this->stub->operation('Op', $request, Timestamp::class, Duration::class, $options);
    }

    /** @return OperationHandle<null, Duration> */
    public function opNoMetadata(Timestamp $request, ?CallOptions $options = null): OperationHandle
    {
        return $this->stub->operation('Op', $request, null, Duration::class, $options);
    }

    /** @return OperationHandle<Timestamp, null> */
    public function opNoResponse(Timestamp $request, ?CallOptions $options = null): OperationHandle
    {
        return $this->stub->operation('Op', $request, Timestamp::class, null, $options);
    }

    /** @return OperationHandle<Any, Any> */
    public function opAny(Timestamp $request, ?CallOptions $options = null): OperationHandle
    {
        return $this->stub->operation('Op', $request, Any::class, Any::class, $options);
    }

    /** @return \Generator<int, Duration, mixed, void> */
    public function serverStreaming(Timestamp $request, ?CallOptions $options = null): \Generator
    {
        return $this->stub->serverStreaming('Watch', $request, Duration::class, $options);
    }

    /** @param iterable<Timestamp> $requests */
    public function clientStreaming(iterable $requests, ?CallOptions $options = null): Duration
    {
        return $this->stub->clientStreaming('Up', $requests, Duration::class, $options);
    }

    /** @return BidiStream<Timestamp, Duration> */
    public function bidiStreaming(?CallOptions $options = null): BidiStream
    {
        return $this->stub->bidiStreaming('Chat', Timestamp::class, Duration::class, $options);
    }

    /** @return \Generator<int, Value, mixed, void> */
    public function paginate(Timestamp $request, ?CallOptions $options = null): \Generator
    {
        return $this->stub->paginate('List', $request, ListValue::class, static fn(ListValue $response) => $response->getValues(), $options);
    }

    public function resolveId(Timestamp $request, string $name, ?CallOptions $options = null): string
    {
        return $this->stub->resolveId('List', $request, $name, ListValue::class, static fn(ListValue $response) => $response->getValues(), $options);
    }
}
