<?php

declare(strict_types=1);

namespace YcSdk\Tests\Internal\Credentials;

use PHPUnit\Framework\TestCase;
use YcSdk\Credentials;
use YcSdk\CredentialsProvider;
use YcSdk\Exception\CredentialsException;
use YcSdk\Iam\V1\CreateIamTokenRequest;
use YcSdk\Sdk;
use YcSdk\Tests\Support\ArrayCache;
use YcSdk\Tests\Support\FakeServer;
use YcSdk\Tests\Support\RecordingLogger;
use YcSdk\TlsOptions;

final class ServiceAccountKeyTest extends TestCase
{
    private FakeServer $server;
    private string $pem;

    protected function setUp(): void
    {
        $this->server = FakeServer::start('iam');
        $this->pem = self::newPem();
    }

    protected function tearDown(): void
    {
        $this->server->stop();
    }

    private static function newPem(): string
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048]);
        self::assertNotFalse($key);
        openssl_pkey_export($key, $pem);
        self::assertIsString($pem);

        return $pem;
    }

    /** The same public key (n, e) with every private number damaged: what anyone who knows the public key can build. */
    private static function forgedPem(string $pem): string
    {
        $key = openssl_pkey_get_private($pem);
        self::assertNotFalse($key);
        $details = openssl_pkey_get_details($key);
        self::assertIsArray($details);
        self::assertIsArray($details['rsa']);
        $der = (string) base64_decode((string) preg_replace('/-----.*?-----|\s/', '', $pem), true);
        foreach (['d', 'p', 'q', 'dmp1', 'dmq1', 'iqmp'] as $part) {
            $number = $details['rsa'][$part];
            self::assertIsString($number);
            $der = str_replace($number, substr_replace($number, 'damaged!', 8, 8), $der, $count);
            self::assertSame(1, $count);
        }
        $forged = "-----BEGIN PRIVATE KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PRIVATE KEY-----\n";
        $forgedKey = openssl_pkey_get_private($forged);
        self::assertNotFalse($forgedKey);
        self::assertSame($details['key'], openssl_pkey_get_details($forgedKey)['key'] ?? null, 'the public key is the same');

        return $forged;
    }

    /** @return array<string, string> */
    private function keyData(?string $pem = null): array
    {
        return ['id' => 'kid1', 'service_account_id' => 'sa1', 'private_key' => $pem ?? $this->pem];
    }

    /** @param array<string, string> $headers */
    private function sdk(CredentialsProvider $c, ?ArrayCache $cache = null, array $headers = []): Sdk
    {
        return new Sdk(
            credentials: $c,
            endpointOverrides: ['yandex.cloud.iam' => $this->server->address()],
            tls: new TlsOptions(rootCerts: FakeServer::rootCert()),
            headers: $headers,
            cache: $cache ?? new ArrayCache(),
            logger: new RecordingLogger(),
        );
    }

    /** @param array<string, string> $headers */
    private function token(CredentialsProvider $c, ArrayCache $cache, array $headers = []): string
    {
        $sdk = $this->sdk($c, $cache, $headers);
        $bound = (new \ReflectionProperty($sdk, 'credentials'))->getValue($sdk);
        self::assertInstanceOf(CredentialsProvider::class, $bound);

        return $bound->getToken();
    }

    public function testExchange(): void
    {
        $sdk = $this->sdk(Credentials::serviceAccountKey($this->keyData()));
        $token = (new \ReflectionProperty($sdk, 'credentials'))->getValue($sdk);
        self::assertInstanceOf(CredentialsProvider::class, $token);
        self::assertSame('t', $token->getToken());
        $call = $this->server->calls()[0];
        self::assertArrayNotHasKey('authorization', $call['metadata']);
        $req = new CreateIamTokenRequest();
        $req->mergeFromString($call['messages'][0]);
        $parts = explode('.', $req->getJwt());
        self::assertCount(3, $parts);
        $header = json_decode((string) base64_decode(strtr($parts[0], '-_', '+/'), true), true);
        self::assertIsArray($header);
        self::assertSame('kid1', $header['kid']);
    }

    public function testKeyFromArrayAndFile(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'yc-key');
        self::assertNotFalse($file);
        file_put_contents($file, json_encode($this->keyData(), JSON_THROW_ON_ERROR));
        foreach ([Credentials::serviceAccountKey($this->keyData()), Credentials::serviceAccountKey((string) json_encode($this->keyData())), Credentials::serviceAccountKeyFile($file)] as $c) {
            self::assertInstanceOf(CredentialsProvider::class, $c);
        }
        unlink($file);
    }

    public function testKeyWithPrefixLineAndCrlf(): void
    {
        $pem = "PLEASE DO NOT REMOVE THIS LINE! Yandex.Cloud SA Key ID <kid1>\r\n" . str_replace("\n", "\r\n", $this->pem);
        $sdk = $this->sdk(Credentials::serviceAccountKey($this->keyData($pem)));
        $c = (new \ReflectionProperty($sdk, 'credentials'))->getValue($sdk);
        self::assertInstanceOf(CredentialsProvider::class, $c);
        self::assertSame('t', $c->getToken());
    }

    public function testSharedCacheDoesNotLeakTokenToAnotherKey(): void
    {
        $others = [
            'another private key' => $this->keyData(self::newPem()),
            'forged key with the public key of the owner' => $this->keyData(self::forgedPem($this->pem)),
            'another service account' => ['service_account_id' => 'sa2'] + $this->keyData(),
            'another split of the same characters' => ['id' => 'kid1s', 'service_account_id' => 'a1'] + $this->keyData(),
        ];
        foreach ($others as $name => $other) {
            $cache = new ArrayCache();
            $before = \count($this->server->calls());
            self::assertSame('owner', $this->token(Credentials::serviceAccountKey($this->keyData()), $cache, ['x-token' => 'owner']));
            self::assertSame('other', $this->token(Credentials::serviceAccountKey($other), $cache, ['x-token' => 'other']), $name);
            self::assertCount($before + 2, $this->server->calls(), $name);
            self::assertCount(2, $cache->data, $name);
        }
    }

    public function testSharedCacheIsUsedBySameKey(): void
    {
        $cache = new ArrayCache();
        $crlf = str_replace("\n", "\r\n", $this->pem);
        $prefix = 'PLEASE DO NOT REMOVE THIS LINE! Yandex.Cloud SA Key ID <kid1>';
        $file = tempnam(sys_get_temp_dir(), 'yc-key');
        self::assertNotFalse($file);
        file_put_contents($file, json_encode($this->keyData("$prefix\n" . $this->pem), JSON_THROW_ON_ERROR));
        $same = [
            Credentials::serviceAccountKey($this->keyData()),
            Credentials::serviceAccountKey($this->keyData($crlf)),
            Credentials::serviceAccountKey($this->keyData("$prefix\r\n$crlf")),
            Credentials::serviceAccountKeyFile($file),
        ];
        unlink($file);
        foreach ($same as $c) {
            self::assertSame('t', $this->token($c, $cache));
        }
        self::assertCount(1, $this->server->calls());
        self::assertCount(1, $cache->data);
        self::assertMatchesRegularExpression('/^yc_sdk\.token\.[0-9a-f]{32}$/D', (string) array_key_first($cache->data));
    }

    public function testBadKeyJson(): void
    {
        foreach (['not json', '[]', '{"id":"a"}', (string) json_encode($this->keyData('garbage'))] as $bad) {
            try {
                Credentials::serviceAccountKey($bad);
                self::fail("accepted: $bad");
            } catch (CredentialsException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->expectException(CredentialsException::class);
        Credentials::serviceAccountKeyFile('/nonexistent/key.json');
    }

    public function testNonRsaKeyRejectedAtCreation(): void
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        self::assertNotFalse($key);
        openssl_pkey_export($key, $pem);
        self::assertIsString($pem);
        $this->expectException(CredentialsException::class);
        $this->expectExceptionMessage('RSA');
        Credentials::serviceAccountKey($this->keyData($pem));
    }

    public function testUnboundProviderThrows(): void
    {
        $this->expectException(CredentialsException::class);
        Credentials::serviceAccountKey($this->keyData())->getToken();
    }
}
