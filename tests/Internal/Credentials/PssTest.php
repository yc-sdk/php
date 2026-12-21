<?php

declare(strict_types=1);

namespace YcSdk\Tests\Internal\Credentials;

use PHPUnit\Framework\TestCase;
use YcSdk\Internal\Credentials\Pss;

final class PssTest extends TestCase
{
    /** Verifies a PS256 signature with the openssl CLI. */
    public static function verify(string $data, string $sig, \OpenSSLAsymmetricKey $key): string
    {
        $dir = sys_get_temp_dir() . '/yc-pss-' . bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents("$dir/d", $data);
        file_put_contents("$dir/s", $sig);
        $details = openssl_pkey_get_details($key);
        self::assertIsArray($details);
        self::assertIsString($details['key']);
        file_put_contents("$dir/p", $details['key']);
        $out = (string) shell_exec(sprintf('openssl dgst -sha256 -sigopt rsa_padding_mode:pss -sigopt rsa_pss_saltlen:32 -signature %s -verify %s %s 2>&1', "$dir/s", "$dir/p", "$dir/d"));
        array_map('unlink', glob("$dir/*") ?: []);
        rmdir($dir);

        return trim($out);
    }

    public function testVerifiesWithOpensslCli(): void
    {
        foreach ([2048, 2049] as $bits) {
            $key = openssl_pkey_new(['private_key_bits' => $bits]);
            self::assertNotFalse($key);
            $a = Pss::sign('hello', $key);
            self::assertSame('Verified OK', self::verify('hello', $a, $key), "bits $bits");
            self::assertNotSame($a, Pss::sign('hello', $key));
        }
    }
}
