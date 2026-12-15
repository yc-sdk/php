<?php

declare(strict_types=1);

namespace YcSdk;

final readonly class CallOptions
{
    /** @param array<string, string> $headers */
    public function __construct(
        public ?float $timeout = null,
        public array $headers = [],
        public ?string $idempotencyKey = null,
    ) {}
}
