<?php

declare(strict_types=1);

namespace YcSdk\Internal\Credentials;

/** @internal */
final class Jwt
{
    public const AUDIENCE = 'https://iam.api.cloud.yandex.net/iam/v1/tokens';

    public static function ps256(string $keyId, string $serviceAccountId, #[\SensitiveParameter] \OpenSSLAsymmetricKey $key, int $now): string
    {
        $input = self::b64(json_encode(['alg' => 'PS256', 'typ' => 'JWT', 'kid' => $keyId], JSON_THROW_ON_ERROR))
            . '.' . self::b64(json_encode(['iss' => $serviceAccountId, 'aud' => self::AUDIENCE, 'iat' => $now, 'exp' => $now + 3600], JSON_THROW_ON_ERROR));

        return $input . '.' . self::b64(Pss::sign($input, $key));
    }

    private static function b64(string $s): string
    {
        return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    }
}
