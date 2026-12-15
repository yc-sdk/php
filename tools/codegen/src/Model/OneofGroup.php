<?php

declare(strict_types=1);

namespace YcSdk\Codegen\Model;

final readonly class OneofGroup
{
    /** @param list<string> $params */
    public function __construct(public string $protoName, public array $params) {}
}
