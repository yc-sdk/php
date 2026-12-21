<?php

declare(strict_types=1);

namespace YcSdk\Tests\Internal\Credentials;

use PHPUnit\Framework\TestCase;
use YcSdk\Internal\Credentials\Jwt;

final class JwtTest extends TestCase
{
    public function testStructure(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048]);
        self::assertNotFalse($key);
        $jwt = Jwt::ps256('kid1', 'sa1', $key, 1000);
        $parts = explode('.', $jwt);
        self::assertCount(3, $parts);
        $dec = static fn(string $s): string => (string) base64_decode(strtr($s, '-_', '+/'), true);
        self::assertSame(['alg' => 'PS256', 'typ' => 'JWT', 'kid' => 'kid1'], json_decode($dec($parts[0]), true));
        self::assertSame(['iss' => 'sa1', 'aud' => 'https://iam.api.cloud.yandex.net/iam/v1/tokens', 'iat' => 1000, 'exp' => 4600], json_decode($dec($parts[1]), true));
        self::assertSame('Verified OK', PssTest::verify("$parts[0].$parts[1]", $dec($parts[2]), $key));
    }
}
