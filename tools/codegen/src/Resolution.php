<?php

declare(strict_types=1);

namespace YcSdk\Codegen;

/** Outcome of resolving one service against the endpoint data (endpoint-data design 5). */
final readonly class Resolution
{
    public function __construct(
        public ?string $rule,
        public ?string $value,
        public ?string $address,
        public ?string $error,
    ) {}
}
