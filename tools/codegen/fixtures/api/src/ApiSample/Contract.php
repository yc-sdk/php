<?php

declare(strict_types=1);

namespace YcSdk\ApiSample;

interface Contract
{
    public function run(int $times = 1): ?string;
}
