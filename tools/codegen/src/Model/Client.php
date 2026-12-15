<?php

declare(strict_types=1);

namespace YcSdk\Codegen\Model;

final readonly class Client
{
    /**
     * @param list<Method> $methods
     * @param list<string> $requestProtos
     */
    public function __construct(
        public string $namespace,
        public string $className,
        public string $service,
        public string $protoFile,
        public string $doc,
        public array $methods,
        public array $requestProtos,
    ) {}
}
