<?php

declare(strict_types=1);

namespace YcSdk\Tests\Support;

use Psr\Log\AbstractLogger;

final class RecordingLogger extends AbstractLogger
{
    /** @var list<array{string, string}> level, message */
    public array $records = [];

    public function log($level, string|\Stringable $message, array $context = []): void
    {
        \assert(\is_string($level));
        $this->records[] = [$level, (string) $message];
    }
}
