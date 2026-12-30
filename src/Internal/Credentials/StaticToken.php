<?php

declare(strict_types=1);

namespace YcSdk\Internal\Credentials;

use YcSdk\CredentialsProvider;
use YcSdk\Exception\CredentialsException;

/** @internal */
final class StaticToken implements CredentialsProvider
{
    public function __construct(#[\SensitiveParameter] private readonly string $token)
    {
        if ($token === '') {
            throw new CredentialsException('IAM token is empty');
        }
    }

    public function getToken(): string
    {
        return $this->token;
    }
}
