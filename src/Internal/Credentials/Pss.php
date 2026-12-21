<?php

declare(strict_types=1);

namespace YcSdk\Internal\Credentials;

use YcSdk\Exception\CredentialsException;

/** @internal RSASSA-PSS, SHA-256, MGF1-SHA-256, 32-byte salt (RFC 8017 9.1.1) */
final class Pss
{
    private const SALT_LEN = 32;
    private const H_LEN = 32;

    public static function sign(string $data, #[\SensitiveParameter] \OpenSSLAsymmetricKey $key): string
    {
        $details = openssl_pkey_get_details($key);
        if ($details === false || !isset($details['bits']) || !\is_int($details['bits'])) {
            throw new CredentialsException('Cannot read RSA key size');
        }
        $modBits = $details['bits'];
        $emBits = $modBits - 1;
        $emLen = intdiv($emBits + 7, 8);
        $k = intdiv($modBits + 7, 8);
        if ($emLen < self::H_LEN + self::SALT_LEN + 2) {
            throw new CredentialsException('RSA key is too short for PS256');
        }

        $salt = random_bytes(self::SALT_LEN);
        $h = hash('sha256', str_repeat("\0", 8) . hash('sha256', $data, true) . $salt, true);
        $db = str_repeat("\0", $emLen - self::SALT_LEN - self::H_LEN - 2) . "\x01" . $salt;
        $masked = $db ^ self::mgf1($h, $emLen - self::H_LEN - 1);
        $masked[0] = \chr(\ord($masked[0]) & (0xFF >> (8 * $emLen - $emBits)));
        $em = str_pad($masked . $h . "\xbc", $k, "\0", STR_PAD_LEFT);

        if (!openssl_private_encrypt($em, $sig, $key, OPENSSL_NO_PADDING) || !\is_string($sig)) {
            throw new CredentialsException('RSA signing failed');
        }

        return $sig;
    }

    private static function mgf1(string $seed, int $len): string
    {
        $out = '';
        for ($i = 0; \strlen($out) < $len; $i++) {
            $out .= hash('sha256', $seed . pack('N', $i), true);
        }

        return substr($out, 0, $len);
    }
}
