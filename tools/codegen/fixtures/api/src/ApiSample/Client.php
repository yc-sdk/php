<?php

declare(strict_types=1);

namespace YcSdk\ApiSample;

class Client
{
    public const LIMIT = 10;

    public string $region = '';

    /**
     * @param list<string>|null $names
     * @return \YcSdk\OperationHandle<\YcSdk\ApiSample\Message, \YcSdk\ApiSample\Message>
     */
    public function create(?array $names = null, string &...$rest): object
    {
        return new \stdClass();
    }

    /** @internal */
    public function hidden(): void {}

    protected function secret(): void {}
}
