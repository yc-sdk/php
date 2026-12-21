<?php

declare(strict_types=1);

namespace YcSdk\Internal\Credentials;

use Psr\Log\LoggerInterface;
use Psr\SimpleCache\CacheInterface;
use YcSdk\Exception\CredentialsException;

/** @internal memory -> PSR-16 -> fetch, refreshed 300 s before expiry */
final class TokenCache
{
    private const MARGIN = 300;

    /** @var array{token: string, expiresAt: int}|null */
    private ?array $entry = null;
    private readonly string $key;

    public function __construct(string $source, private readonly ?CacheInterface $cache, private readonly LoggerInterface $logger)
    {
        $this->key = 'yc_sdk.token.' . substr(hash('sha256', $source), 0, 32);
    }

    /** @param \Closure(): array{string, int} $fetch [token, expiresAt unix seconds] */
    public function token(\Closure $fetch): string
    {
        $mine = $this->entry;
        if ($mine !== null && self::fresh($mine)) {
            return $mine['token'];
        }
        $shared = $this->load();
        if ($shared !== null && self::fresh($shared)) {
            return ($this->entry = $shared)['token'];
        }
        $stale = $mine ?? $shared;

        try {
            [$token, $expiresAt] = $fetch();
        } catch (\Throwable $e) {
            if ($stale !== null && time() < $stale['expiresAt']) {
                $this->logger->warning('Token refresh failed, using the current token: ' . $e->getMessage());
                $this->entry = $stale;

                return $stale['token'];
            }
            throw new CredentialsException('Cannot get IAM token: ' . $e->getMessage(), 0, $e);
        }

        $this->entry = ['token' => $token, 'expiresAt' => $expiresAt];
        $ttl = $expiresAt - self::MARGIN - time();
        if ($this->cache !== null && $ttl > 0) {
            try {
                $this->cache->set($this->key, $this->entry, $ttl);
            } catch (\Throwable $e) {
                $this->logger->warning('Token cache write failed: ' . $e->getMessage());
            }
        }

        return $token;
    }

    /** @param array{token: string, expiresAt: int} $e */
    private static function fresh(array $e): bool
    {
        return time() < $e['expiresAt'] - self::MARGIN;
    }

    /** @return array{token: string, expiresAt: int}|null */
    private function load(): ?array
    {
        if ($this->cache === null) {
            return null;
        }
        try {
            $v = $this->cache->get($this->key);
        } catch (\Throwable $e) {
            $this->logger->warning('Token cache read failed: ' . $e->getMessage());

            return null;
        }
        if (\is_array($v) && isset($v['token'], $v['expiresAt']) && \is_string($v['token']) && \is_int($v['expiresAt'])) {
            return ['token' => $v['token'], 'expiresAt' => $v['expiresAt']];
        }

        return null;
    }
}
