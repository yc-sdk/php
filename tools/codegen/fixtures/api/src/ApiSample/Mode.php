<?php

declare(strict_types=1);

namespace YcSdk\ApiSample;

enum Mode
{
    case A;
    case B;

    public const DEF = self::B;
}
