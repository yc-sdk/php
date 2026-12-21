<?php

declare(strict_types=1);

namespace YcSdk;

enum Throttling
{
    case Temporary;
    case Persistent;

    public function maxTokens(): int
    {
        return match ($this) {
            self::Temporary => 8,
            self::Persistent => 100,
        };
    }
}
