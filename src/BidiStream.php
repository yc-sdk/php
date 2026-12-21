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
    /** @var array<string, list<string>> */
    private array $initial = [];

    /**
     * @internal
     * @param class-string<TResponse> $response
     * @param \Closure(int, string, array<string, list<string>>, array<string, list<string>>): ApiException $error
     * @param class-string<TRequest> $request
     */
    public function __construct(
        private readonly \Grpc\Call $call,
        private readonly string $response,
        private readonly \Closure $error,
        private readonly string $request,
    ) {}

    /** @param TRequest $request */
    public function write(Message $request): void
    {
        $this->request === $request::class || $request instanceof $this->request
            || throw new UsageException(sprintf('BidiStream expects %s, got %s', $this->request, $request::class));
        $this->call->startBatch([\Grpc\OP_SEND_MESSAGE => ['message' => $request->serializeToString()]]);
    }

    public function writesDone(): void
    {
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
            $result = new $this->response();
            $result->mergeFromString($m->message);

            return $result;
        }
        $this->done = true;
        /** @var object{status: object{code: int, details: string, metadata: array<string, list<string>>}} $r */
        $r = $this->call->startBatch([\Grpc\OP_RECV_STATUS_ON_CLIENT => true]);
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
    }

    public function __destruct()
    {
        if (!$this->done) {
            $this->call->cancel();
        }
    }
}
