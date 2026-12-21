<?php

declare(strict_types=1);

namespace YcSdk\Internal\Credentials;

use YcSdk\Credentials;
use YcSdk\CredentialsProvider;
use YcSdk\Exception\CredentialsException;
use YcSdk\Sdk;

/** @internal YC_IAM_TOKEN, then YC_SERVICE_ACCOUNT_KEY_FILE, then the metadata service; the first that yields a token is remembered */
final class DefaultChain implements CredentialsProvider, Bindable
{
    private ?CredentialsProvider $chosen = null;

    public function __construct(private readonly ?string $metadataUrl = null, private readonly ?Sdk $sdk = null) {}

    public function bind(Sdk $sdk): CredentialsProvider
    {
        return new self($this->metadataUrl, $sdk);
    }

    public function getToken(): string
    {
        if ($this->chosen !== null) {
            return $this->chosen->getToken();
        }
        $sources = [
            'YC_IAM_TOKEN' => function (): CredentialsProvider {
                $t = getenv('YC_IAM_TOKEN');

                return $t === false || $t === '' ? throw new CredentialsException('not set') : new StaticToken($t);
            },
            'YC_SERVICE_ACCOUNT_KEY_FILE' => function (): CredentialsProvider {
                $f = getenv('YC_SERVICE_ACCOUNT_KEY_FILE');

                return $f === false || $f === '' ? throw new CredentialsException('not set') : $this->bound(Credentials::serviceAccountKeyFile($f));
            },
            'metadata service' => fn(): CredentialsProvider => $this->bound(new MetadataService($this->metadataUrl)),
        ];
        $tried = [];
        foreach ($sources as $name => $make) {
            try {
                $provider = $make();
            } catch (CredentialsException $e) {
                $tried[] = "$name: " . $e->getMessage();
                continue;
            }
            if (!$provider instanceof MetadataService) { // a configured source is chosen; its errors propagate
                $this->chosen = $provider;

                return $provider->getToken();
            }
            try {
                $token = $provider->getToken();
            } catch (CredentialsException $e) {
                $tried[] = "$name: " . $e->getMessage();
                continue;
            }
            $this->chosen = $provider;

            return $token;
        }

        throw new CredentialsException('No credentials source worked (' . implode('; ', $tried) . ')');
    }

    private function bound(CredentialsProvider $p): CredentialsProvider
    {
        return $this->sdk !== null && $p instanceof Bindable ? $p->bind($this->sdk) : $p;
    }
}
