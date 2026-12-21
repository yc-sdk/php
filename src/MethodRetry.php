<?php

declare(strict_types=1);

namespace YcSdk;

final readonly class MethodRetry
{
    /** @param list<int>|null $codes gRPC status numbers */
    public function __construct(
        public ?int $maxAttempts = null,
        public ?array $codes = null,
        public ?float $initialBackoff = null,
        public ?float $maxBackoff = null,
    ) {}
}
