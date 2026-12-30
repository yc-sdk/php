<?php

declare(strict_types=1);

namespace YcSdk;

use Google\Protobuf\Internal\Message;
use YcSdk\Exception\ApiException;
use YcSdk\Exception\UsageException;

/**
 * @template TRequest of Message
 * @template TResponse of Message
 */
final class BidiStream
{
    private bool $done = false;
    private bool $started = false;
    private bool $closed = false;
    /** @var array<string, list<string>> */
    private array $initial = [];

    /**
     * @internal
     * @param class-string<TResponse> $response
     * @param \Closure(int, string, array<string, list<string>>, array<string, list<string>>, ?\Throwable=): ApiException $error
     * @param class-string<TRequest> $request
     * @param (\Closure(int): void)|null $end ends the tracing span with the final status
     */
    public function __construct(
        private readonly \Grpc\Call $call,
        private readonly string $response,
        private readonly \Closure $error,
        private readonly string $request,
        private readonly ?\Closure $end = null,
    ) {}

    /** @param TRequest $request */
    public function write(Message $request): void
    {
        $this->request === $request::class || $request instanceof $this->request
            || throw new UsageException(sprintf('BidiStream expects %s, got %s', $this->request, $request::class));
        $this->closed && throw new UsageException('write() after writesDone()');
        $this->call->startBatch([\Grpc\OP_SEND_MESSAGE => ['message' => $request->serializeToString()]]);
    }

    public function writesDone(): void
    {
        $this->closed && throw new UsageException('writesDone() already called');
        $this->closed = true;
        $this->call->startBatch([\Grpc\OP_SEND_CLOSE_FROM_CLIENT => true]);
    }

    /**
     * @return TResponse|null null at the end of the stream; a non-OK status throws
     * @throws ApiException
     */
    public function read(): ?Message
    {
        if ($this->done) {
            return null;
        }
        if (!$this->started) {
            $this->started = true;
            /** @var object{metadata: ?array<string, list<string>>} $im */
            $im = $this->call->startBatch([\Grpc\OP_RECV_INITIAL_METADATA => true]);
            $this->initial = $im->metadata ?? [];
        }
        /** @var object{message: ?string} $m */
        $m = $this->call->startBatch([\Grpc\OP_RECV_MESSAGE => true]);
        if (\is_string($m->message)) {
            try {
                $result = new $this->response();
                $result->mergeFromString($m->message);

                return $result;
            } catch (\Exception $e) {
                ($this->end)?->__invoke(13);
                throw ($this->error)(13, "cannot decode {$this->response}: " . $e->getMessage(), $this->initial, [], $e);
            }
        }
        $this->done = true;
        /** @var object{status: object{code: int, details: string, metadata: array<string, list<string>>}} $r */
        $r = $this->call->startBatch([\Grpc\OP_RECV_STATUS_ON_CLIENT => true]);
        ($this->end)?->__invoke($r->status->code);
        if ($r->status->code !== 0) {
            throw ($this->error)($r->status->code, $r->status->details, $this->initial, $r->status->metadata);
        }

        return null;
    }

    /** @return \Generator<int, TResponse, mixed, void> */
    public function responses(): \Generator
    {
        while (($m = $this->read()) !== null) {
            yield $m;
        }
    }

    public function cancel(): void
    {
        $this->call->cancel();
        if (!$this->done) {
            ($this->end)?->__invoke(1); // CANCELLED
        }
    }

    public function __destruct()
    {
        if (!$this->done) {
            $this->cancel();
        }
    }
}
