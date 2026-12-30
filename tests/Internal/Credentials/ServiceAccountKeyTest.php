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
        $key = openssl_pkey_new(['private_key_bits' => 2048]);
        self::assertNotFalse($key);
        openssl_pkey_export($key, $pem);
        self::assertIsString($pem);
        $this->pem = $pem;
    }

    protected function tearDown(): void
    {
        $this->server->stop();
    }

    /** @return array<string, string> */
    private function keyData(?string $pem = null): array
    {
        return ['id' => 'kid1', 'service_account_id' => 'sa1', 'private_key' => $pem ?? $this->pem];
    }

    private function sdk(CredentialsProvider $c): Sdk
    {
        return new Sdk(
            credentials: $c,
            endpointOverrides: ['yandex.cloud.iam' => $this->server->address()],
            tls: new TlsOptions(rootCerts: FakeServer::rootCert()),
            cache: new ArrayCache(),
            logger: new RecordingLogger(),
        );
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
