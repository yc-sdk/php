<?php

declare(strict_types=1);

namespace YcSdk\Codegen\Model;

final readonly class Paging
{
    public function __construct(public string $itemsGetter, public string $itemClass) {}
}
