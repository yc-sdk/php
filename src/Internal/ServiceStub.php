<?php

declare(strict_types=1);

namespace YcSdk\Internal;

use Google\Protobuf\DescriptorPool;
use Google\Protobuf\Internal\Message;
use YcSdk\BidiStream;
use YcSdk\CallOptions;
use YcSdk\Exception\MissingRequiredFieldException;
use YcSdk\Exception\UsageException;
use YcSdk\OperationHandle;
use YcSdk\Sdk;

/** @internal */
final class ServiceStub
{
    /** @param array<class-string, array{string, list<array{string, string, bool, bool}>}> $required */
    public function __construct(
        public readonly Sdk $sdk,
        public readonly string $service,
        private readonly array $required,
    ) {
        $sdk->resolver()->assertResolvable($service);
    }

    /**
     * @template T of Message
     * @param class-string<T> $response
     * @return T
     */
    public function unary(string $method, Message $request, string $response, ?CallOptions $options): Message
    {
        $this->validate($request);

        return $this->sdk->transport()->unary($this->service, $method, $request, $response, $options);
    }

    /**
     * @template M of Message
     * @template R of Message
     * @param class-string<M>|null $metadata
     * @param class-string<R>|null $response
     * @return OperationHandle<($metadata is null ? null : M), ($response is null ? null : R)>
     */
    public function operation(string $method, Message $request, ?string $metadata, ?string $response, ?CallOptions $options): OperationHandle
    {
        $this->validate($request);
        $op = $this->sdk->transport()->unary($this->service, $method, $request, \YcSdk\Operation\Operation::class, $options);

        return new OperationHandle($this->sdk, $op, "/{$this->service}/$method", $metadata, $response);
    }

    /**
     * @template T of Message
     * @param class-string<T> $response
     * @return \Generator<int, T, mixed, void>
     */
    public function serverStreaming(string $method, Message $request, string $response, ?CallOptions $options): \Generator
    {
        $this->validate($request);

        return $this->sdk->transport()->serverStreaming($this->service, $method, $request, $response, $options);
    }

    /**
     * @template T of Message
     * @param iterable<Message> $requests
     * @param class-string<T> $response
     * @return T
     */
    public function clientStreaming(string $method, iterable $requests, string $response, ?CallOptions $options): Message
    {
        return $this->sdk->transport()->clientStreaming($this->service, $method, $requests, $response, $options);
    }

    /**
     * @template Q of Message
     * @template T of Message
     * @param class-string<Q> $request
     * @param class-string<T> $response
     * @return BidiStream<Q, T>
     */
    public function bidiStreaming(string $method, string $request, string $response, ?CallOptions $options): BidiStream
    {
        return $this->sdk->transport()->bidi($this->service, $method, $request, $response, $options);
    }

    /**
     * @template T of Message
     * @template I
     * @param class-string<T> $response
     * @param \Closure(T): iterable<I> $items
     * @return \Generator<int, I, mixed, void>
     */
    public function paginate(string $method, Message $request, string $response, \Closure $items, ?CallOptions $options): \Generator
    {
        $this->validate($request);

        return $this->pages($method, $request, $response, $items, $options);
    }

    /**
     * @template T of Message
     * @param class-string<T> $response
     * @param \Closure(T): iterable<Message> $items
     */
    public function resolveId(string $method, Message $request, string $name, string $response, \Closure $items, ?CallOptions $options): string
    {
        $this->validate($request);
        if ($name === '') {
            $full = DescriptorPool::getGeneratedPool()->getDescriptorByClassName($request::class)->getFullName();
            throw new MissingRequiredFieldException($full, 'name');
        }
        $this->call($request, 'setFilter', 'name="' . strtr($name, ['\\' => '\\\\', '"' => '\\"']) . '"');
        $found = null;
        foreach ($this->pages($method, $request, $response, $items, $options) as $item) {
            if ($this->call($item, 'getName') !== $name) {
                continue;
            }
            if ($found !== null) {
                throw new UsageException(sprintf('Name "%s" is ambiguous in %s: %s', $name, $this->path($method), $this->context($request)));
            }
            $found = $this->call($item, 'getId');
        }
        if ($found === null) {
            throw new UsageException(sprintf('Name "%s" not found in %s: %s', $name, $this->path($method), $this->context($request)));
        }

        return \is_string($found) ? $found : throw new \UnexpectedValueException('id is not a string');
    }

    /** Generated list requests/responses/items share these accessors by naming convention, not by a common type. */
    private function call(object $o, string $method, mixed ...$args): mixed
    {
        return $o->$method(...$args);
    }

    private function path(string $method): string
    {
        return "/{$this->service}/$method";
    }

    private function context(Message $request): string
    {
        $copy = clone $request;
        $this->call($copy, 'setFilter', '');
        $this->call($copy, 'setPageToken', '');

        return $copy->serializeToJsonString();
    }

    /**
     * @template T of Message
     * @template I
     * @param class-string<T> $response
     * @param \Closure(T): iterable<I> $items
     * @return \Generator<int, I, mixed, void>
     */
    private function pages(string $method, Message $request, string $response, \Closure $items, ?CallOptions $options): \Generator
    {
        $token = '';
        $seen = [];
        $i = 0;
        while (true) {
            $this->call($request, 'setPageToken', $token);
            $page = $this->sdk->transport()->unary($this->service, $method, $request, $response, $options);
            foreach ($items($page) as $item) {
                yield $i++ => $item;
            }
            $next = $this->call($page, 'getNextPageToken');
            if (!\is_string($next) || $next === '' || isset($seen[$next])) {
                return;
            }
            $token = $next;
            $seen[$token] = true;
        }
    }

    /** @param array<string, mixed> $variants имя параметра => значение */
    public function oneof(string $oneof, array $variants): void
    {
        $set = array_keys(array_filter($variants, static fn(mixed $v): bool => $v !== null));
        if (\count($set) > 1) {
            throw new UsageException(sprintf('Only one field of oneof %s may be set, got: %s', $oneof, implode(', ', $set)));
        }
    }

    private function validate(Message $m): void
    {
        [$name, $fields] = $this->required[$m::class] ?? [null, []];
        foreach ($fields as [$field, $getter, $required, $descend]) {
            /** @var mixed $v */
            $v = $m->$getter();
            $isDefault = $v === null || $v === '' || $v === 0 || $v === 0.0 || $v === false
                || ($v instanceof \Countable && \count($v) === 0);
            if ($required && $isDefault) {
                throw new MissingRequiredFieldException((string) $name, $field);
            }
            if (!$descend) {
                continue;
            }
            if ($v instanceof Message) {
                $this->validate($v);
            } elseif ($v instanceof \Traversable) {
                foreach ($v as $item) {
                    if ($item instanceof Message) {
                        $this->validate($item);
                    }
                }
            }
        }
    }
}
