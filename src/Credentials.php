<?php

declare(strict_types=1);

namespace YcSdk;

use YcSdk\Internal\Credentials\DefaultChain;
use YcSdk\Internal\Credentials\MetadataService;
use YcSdk\Internal\Credentials\ServiceAccountKey;
use YcSdk\Internal\Credentials\StaticToken;

final class Credentials
{
    public static function iamToken(#[\SensitiveParameter] string $token): CredentialsProvider
    {
        return new StaticToken($token);
    }

    /** @param string|array<string, mixed> $key JSON of the authorized key or its decoded array */
    public static function serviceAccountKey(#[\SensitiveParameter] string|array $key): CredentialsProvider
    {
        return ServiceAccountKey::fromJson($key);
    }

    public static function serviceAccountKeyFile(string $path): CredentialsProvider
    {
        $json = @file_get_contents($path);
        if ($json === false) {
            throw new Exception\CredentialsException("Cannot read service account key file '$path'");
        }

        return ServiceAccountKey::fromJson($json);
    }

    /** Token of the VM / function / container service account; null URL means the standard metadata address. */
    public static function metadataService(?string $url = null): CredentialsProvider
    {
        return new MetadataService($url);
    }

    /** First working source: YC_IAM_TOKEN, YC_SERVICE_ACCOUNT_KEY_FILE, metadata service; chosen on the first call. */
    public static function default(): CredentialsProvider
    {
        return new DefaultChain();
    }
}
