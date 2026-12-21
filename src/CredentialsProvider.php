<?php

declare(strict_types=1);

namespace YcSdk;

interface CredentialsProvider
{
    public function getToken(): string;
}
