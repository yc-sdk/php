<?php

declare(strict_types=1);

namespace YcSdk;

final readonly class TlsOptions
{
    public function __construct(
        public ?string $rootCerts = null,
        public ?string $privateKey = null,
        public ?string $certChain = null,
    ) {}
}
