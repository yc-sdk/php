<?php

declare(strict_types=1);

namespace YcSdk\Internal\Credentials;

use YcSdk\CallOptions;
use YcSdk\CredentialsProvider;
use YcSdk\Exception\CredentialsException;
use YcSdk\Iam\V1\CreateIamTokenRequest;
use YcSdk\Iam\V1\CreateIamTokenResponse;
use YcSdk\Sdk;

/** @internal */
final class ServiceAccountKey implements CredentialsProvider, Bindable
{
    private function __construct(
        private readonly string $keyId,
        private readonly string $serviceAccountId,
        #[\SensitiveParameter]
        private readonly \OpenSSLAsymmetricKey $key,
        private readonly ?Sdk $sdk = null,
        private readonly ?TokenCache $cache = null,
    ) {}

    /** @param string|array<string, mixed> $json */
    public static function fromJson(#[\SensitiveParameter] string|array $json): self
    {
        if (\is_string($json)) {
            $json = json_decode($json, true);
        }
        if (!\is_array($json)) {
            throw new CredentialsException('Service account key is not a valid JSON object');
        }
        $id = $json['id'] ?? null;
        $sa = $json['service_account_id'] ?? null;
        $pem = $json['private_key'] ?? null;
        if (!\is_string($id) || !\is_string($sa) || !\is_string($pem) || $id === '' || $sa === '') {
            throw new CredentialsException("Service account key must have string fields 'id', 'service_account_id' and 'private_key'");
        }
        // `yc iam key create` prefixes the PEM with a "PLEASE DO NOT REMOVE THIS LINE!" line; CRLF may appear too.
        $begin = strpos($pem, '-----BEGIN');
        $key = $begin === false ? false : openssl_pkey_get_private(str_replace("\r\n", "\n", substr($pem, $begin)));
        if ($key === false) {
            throw new CredentialsException('Service account private key cannot be parsed');
        }
        if ((openssl_pkey_get_details($key)['type'] ?? null) !== OPENSSL_KEYTYPE_RSA) {
            throw new CredentialsException('Service account private key is not an RSA key');
        }

        return new self($id, $sa, $key);
    }

    public function bind(Sdk $sdk): CredentialsProvider
    {
        return new self($this->keyId, $this->serviceAccountId, $this->key, $sdk, new TokenCache($this->keyId, $sdk->cache(), $sdk->logger()));
    }

    public function getToken(): string
    {
        if ($this->sdk === null || $this->cache === null) {
            throw new CredentialsException('Service account key credentials work only through Sdk');
        }
        $sdk = $this->sdk;

        return $this->cache->token(function () use ($sdk): array {
            $jwt = Jwt::ps256($this->keyId, $this->serviceAccountId, $this->key, time());
            $r = $sdk->transport()->unary(
                'yandex.cloud.iam.v1.IamTokenService',
                'Create',
                new CreateIamTokenRequest(['jwt' => $jwt]),
                CreateIamTokenResponse::class,
                new CallOptions(timeout: 30.0),
                auth: false,
            );

            return [$r->getIamToken(), (int) ($r->getExpiresAt()?->getSeconds() ?? time() + 3600)];
        });
    }
}
