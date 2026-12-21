<?php

declare(strict_types=1);

namespace YcSdk\Tests\Internal\Credentials;

use PHPUnit\Framework\TestCase;
use YcSdk\Credentials;
use YcSdk\CredentialsProvider;
use YcSdk\Exception\CredentialsException;
use YcSdk\Internal\Credentials\DefaultChain;
use YcSdk\Sdk;
use YcSdk\Tests\Support\FakeServer;
use YcSdk\Tests\Support\HttpServer;
use YcSdk\TlsOptions;

final class DefaultChainTest extends TestCase
{
    private ?HttpServer $http = null;
    private ?FakeServer $grpc = null;
    /** @var list<string> */
    private array $files = [];

    protected function setUp(): void
    {
        putenv('YC_IAM_TOKEN');
        putenv('YC_SERVICE_ACCOUNT_KEY_FILE');
    }

    protected function tearDown(): void
    {
        putenv('YC_IAM_TOKEN');
        putenv('YC_SERVICE_ACCOUNT_KEY_FILE');
        $this->http?->stop();
        $this->grpc?->stop();
        array_map('unlink', $this->files);
    }

    private function metadata(): string
    {
        return ($this->http = HttpServer::start(__DIR__ . '/../../Support/metadata-router.php'))->url('/token');
    }

    private function closedPort(): string
    {
        $s = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($s);
        $name = (string) stream_socket_get_name($s, false);
        fclose($s);

        return "http://$name/token";
    }

    private function keyFile(): string
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048]);
        self::assertNotFalse($key);
        openssl_pkey_export($key, $pem);
        $f = tempnam(sys_get_temp_dir(), 'yc-key');
        self::assertNotFalse($f);
        $this->files[] = $f;
        file_put_contents($f, json_encode(['id' => 'kid1', 'service_account_id' => 'sa1', 'private_key' => $pem], JSON_THROW_ON_ERROR));

        return $f;
    }

    public function testIamTokenEnv(): void
    {
        putenv('YC_IAM_TOKEN=e');
        self::assertSame('e', (new DefaultChain($this->closedPort()))->getToken());
    }

    public function testEmptyIamTokenSkipped(): void
    {
        putenv('YC_IAM_TOKEN=');
        self::assertSame('m', (new DefaultChain($this->metadata()))->getToken());
    }

    public function testKeyFileEnv(): void
    {
        $this->grpc = FakeServer::start('iam');
        putenv('YC_SERVICE_ACCOUNT_KEY_FILE=' . $this->keyFile());
        $sdk = new Sdk(
            credentials: new DefaultChain($this->closedPort()),
            endpointOverrides: ['yandex.cloud.iam' => $this->grpc->address()],
            tls: new TlsOptions(rootCerts: FakeServer::rootCert()),
        );
        $c = (new \ReflectionProperty($sdk, 'credentials'))->getValue($sdk);
        self::assertInstanceOf(CredentialsProvider::class, $c);
        self::assertSame('t', $c->getToken());
    }

    public function testFailingKeyExchangeDoesNotFallThrough(): void
    {
        $this->grpc = FakeServer::start('iam');
        $metadata = $this->metadata();
        putenv('YC_SERVICE_ACCOUNT_KEY_FILE=' . $this->keyFile());
        $sdk = new Sdk(
            credentials: new DefaultChain($metadata),
            endpointOverrides: ['yandex.cloud.iam' => $this->grpc->address()],
            tls: new TlsOptions(rootCerts: FakeServer::rootCert()),
            headers: ['x-fail' => '1'],
        );
        $c = (new \ReflectionProperty($sdk, 'credentials'))->getValue($sdk);
        self::assertInstanceOf(CredentialsProvider::class, $c);
        for ($i = 0; $i < 2; ++$i) {
            try {
                $c->getToken();
                self::fail('CredentialsException expected');
            } catch (CredentialsException) {
            }
        }
        self::assertCount(2, $this->grpc->calls());
        self::assertNotNull($this->http);
        self::assertSame([], $this->http->requests());
    }

    public function testBrokenKeyFileSkipped(): void
    {
        putenv('YC_SERVICE_ACCOUNT_KEY_FILE=/nonexistent/key.json');
        self::assertSame('m', (new DefaultChain($this->metadata()))->getToken());
    }

    public function testNothingWorks(): void
    {
        putenv('YC_SERVICE_ACCOUNT_KEY_FILE=/nonexistent/key.json');
        try {
            (new DefaultChain($this->closedPort()))->getToken();
            self::fail('CredentialsException expected');
        } catch (CredentialsException $e) {
            foreach (['YC_IAM_TOKEN', 'YC_SERVICE_ACCOUNT_KEY_FILE', 'metadata', '/nonexistent/key.json'] as $part) {
                self::assertStringContainsString($part, $e->getMessage());
            }
        }
    }

    public function testUnreachableMetadataIsProbedOnce(): void
    {
        $chain = new DefaultChain($this->closedPort());
        $start = microtime(true);
        try {
            $chain->getToken();
            self::fail('CredentialsException expected');
        } catch (CredentialsException $e) {
            self::assertStringContainsString('request failed', $e->getMessage());
        }
        self::assertLessThan(0.5, microtime(true) - $start, 'no retries for an unreachable metadata service');

        $start = microtime(true);
        try {
            $chain->getToken();
            self::fail('CredentialsException expected');
        } catch (CredentialsException $e) {
            self::assertStringContainsString('not reachable (probed once)', $e->getMessage());
        }
        self::assertLessThan(0.05, microtime(true) - $start);

        putenv('YC_IAM_TOKEN=e');
        self::assertSame('e', $chain->getToken(), 'env sources are re-read after a failed probe');
    }

    public function testReachableMetadataRetries5xx(): void
    {
        $this->http = HttpServer::start(__DIR__ . '/../../Support/metadata-router.php', ['fail' => 2]);
        self::assertSame('m', (new DefaultChain($this->http->url('/token')))->getToken());
        self::assertCount(3, $this->http->requests());
    }

    public function testSourceIsRemembered(): void
    {
        $chain = new DefaultChain($this->closedPort());
        putenv('YC_IAM_TOKEN=e');
        self::assertSame('e', $chain->getToken());
        putenv('YC_IAM_TOKEN');
        self::assertSame('e', $chain->getToken());
    }

    public function testSdkDefaultsToChain(): void
    {
        putenv('YC_IAM_TOKEN=e');
        $this->grpc = FakeServer::start('echo');
        $sdk = new Sdk(endpointOverrides: ['test' => $this->grpc->address()], tls: new TlsOptions(rootCerts: FakeServer::rootCert()));
        $sdk->transport()->unary('test.Echo', 'Unary', (new \Google\Protobuf\StringValue())->setValue('p'), \Google\Protobuf\StringValue::class, null);
        self::assertSame(['Bearer e'], $this->grpc->calls()[0]['metadata']['authorization']);
        self::assertInstanceOf(CredentialsProvider::class, Credentials::default());
    }
}
