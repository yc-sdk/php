<?php

declare(strict_types=1);

namespace YcSdk\Internal\Credentials;

use YcSdk\CredentialsProvider;

/** @internal */
final class StaticToken implements CredentialsProvider
{
    public function __construct(#[\SensitiveParameter] private readonly string $token) {}

    public function getToken(): string
    {
        return $this->token;
    }
}
