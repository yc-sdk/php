<?php

declare(strict_types=1);

namespace YcSdk\Codegen\Model;

final readonly class Method
{
    /**
     * @param list<Param> $params
     * @param list<OneofGroup> $oneofs
     */
    public function __construct(
        public string $rpc,
        public string $name,
        public Kind $kind,
        public string $requestClass,
        public string $responseClass,
        public array $params,
        public array $oneofs,
        public ?string $metadataClass,
        public ?string $operationResponseClass,
        public ?Paging $paging,
        public string $doc,
        public bool $deprecated,
    ) {}
}
