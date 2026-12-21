<?php

declare(strict_types=1);

namespace YcSdk\Tests\Support;

/**
 * Handler-side API inside the fake server child process.
 *
 * Journal: the entry is appended (JSONL, flushed) just BEFORE the status is sent, so a client that has
 * observed the response always finds its entry. Only `cancelled` is unknown by then; it is appended as a
 * separate marker line after the status batch completes (FakeServer::calls() merges it by id), so tests
 * that assert `cancelled` must poll calls().
 */
final class ServerCall
{
    private bool $initialSent = false;
    private bool $finished = false;
    /** @var list<string> */
    private array $messages = [];

    /**
     * @param array<string, list<string>> $metadata
     * @param resource                    $journal
     */
    public function __construct(
        private readonly \Grpc\Call $call,
        private readonly string $method,
        private readonly array $metadata,
        private readonly int $attempt,
        private readonly int $id,
        private $journal,
    ) {}

    public function method(): string
    {
        return $this->method;
    }

    /** @return array<string, list<string>> */
    public function metadata(): array
    {
        return $this->metadata;
    }

    public function attempt(): int
    {
        return $this->attempt;
    }

    public function isFinished(): bool
    {
        return $this->finished;
    }

    public function read(): ?string
    {
        $r = $this->call->startBatch([\Grpc\OP_RECV_MESSAGE => true]);
        $message = $r->message;
        if (!is_string($message)) {
            return null;
        }
        $this->messages[] = $message;

        return $message;
    }

    public function write(string $bytes): void
    {
        $ops = [\Grpc\OP_SEND_MESSAGE => ['message' => $bytes]];
        if (!$this->initialSent) {
            $ops = [\Grpc\OP_SEND_INITIAL_METADATA => []] + $ops;
            $this->initialSent = true;
        }
        $this->call->startBatch($ops);
    }

    /**
     * @param array<string, list<string>> $trailers
     * @param array<string, list<string>> $initial
     */
    public function finish(int $code = 0, string $details = '', array $trailers = [], array $initial = []): void
    {
        if ($this->finished) {
            return;
        }
        $this->finished = true;
        $this->journal([
            'id' => $this->id,
            'method' => $this->method,
            'metadata' => $this->metadata,
            'messages' => array_map(base64_encode(...), $this->messages),
            'cancelled' => false,
        ]);
        // One batch with initial metadata when it was not sent yet: otherwise an error status is never
        // delivered or is not retriable (design 9.1).
        $ops = [\Grpc\OP_SEND_STATUS_FROM_SERVER => ['metadata' => $trailers, 'code' => $code, 'details' => $details]];
        if (!$this->initialSent) {
            $ops = [\Grpc\OP_SEND_INITIAL_METADATA => $initial] + $ops;
            $this->initialSent = true;
        }
        $r = $this->call->startBatch($ops + [\Grpc\OP_RECV_CLOSE_ON_SERVER => true]);
        if ($r->cancelled ?? false) {
            $this->journal(['id' => $this->id, 'cancelled' => true]);
        }
    }

    /** @param array<string, mixed> $entry */
    private function journal(array $entry): void
    {
        fwrite($this->journal, json_encode($entry, JSON_THROW_ON_ERROR) . "\n");
        fflush($this->journal);
    }
}
