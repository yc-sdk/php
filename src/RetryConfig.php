<?php

declare(strict_types=1);

namespace YcSdk;

final readonly class RetryConfig
{
    /** @param array<string, MethodRetry> $methods 'package.Service' | 'package.Service/Method' */
    public function __construct(
        public Throttling $throttling = Throttling::Temporary,
        public array $methods = [],
    ) {}
}
