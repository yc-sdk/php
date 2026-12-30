<?php

declare(strict_types=1);

namespace YcSdk\Codegen;

/** Per-service probe verdict (endpoint-data design 6.4). */
final readonly class Verdict
{
    /** @param 'ok'|'warn'|'missing'|'stale'|'fail' $level */
    public function __construct(
        public string $level,
        public string $reason,
    ) {}
}
