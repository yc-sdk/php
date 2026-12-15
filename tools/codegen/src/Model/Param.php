<?php

declare(strict_types=1);

namespace YcSdk\Codegen\Model;

final readonly class Param
{
    /**
     * @param string $nativeType 'string'|'int'|'float'|'bool'|'array'|'\Ns\Msg'
     * @param ?string $docType 'list<...>'|'array<K, V>'|null
     * @param ?string $setter null: the parameter is not written to the request ($name of resolveId)
     */
    public function __construct(
        public string $name,
        public string $protoField,
        public string $nativeType,
        public ?string $docType,
        public bool $required,
        public ?string $setter,
        public string $doc,
        public bool $deprecated,
        public ?string $enumClass,
    ) {}
}
