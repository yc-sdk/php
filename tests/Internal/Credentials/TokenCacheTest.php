<?php

declare(strict_types=1);

namespace YcSdk\Tests\Internal\Credentials;

use PHPUnit\Framework\TestCase;
use YcSdk\Exception\CredentialsException;
use YcSdk\Internal\Credentials\TokenCache;
use YcSdk\Tests\Support\ArrayCache;
use YcSdk\Tests\Support\RecordingLogger;

final class TokenCacheTest extends TestCase
{
    private RecordingLogger $log;

    protected function setUp(): void
    {
        $this->log = new RecordingLogger();
    }

    /** @return array{TokenCache, \Closure(): array{string, int}, object{n: int}} */
    private function make(int $expiresIn, ?ArrayCache $cache = null): array
    {
        $counter = new class {
            public int $n = 0;
        };

        return [new TokenCache('source', $cache, $this->log), static function () use ($counter, $expiresIn): array {
            $counter->n++;

            return ['tok-secret', time() + $expiresIn];
        }, $counter];
    }

    public function testCachedInMemory(): void
    {
        [$c, $f, $n] = $this->make(3600);
        self::assertSame($c->token($f), $c->token($f));
        self::assertSame(1, $n->n);
    }

    public function testRefreshInsideMargin(): void
    {
        [$c, $f, $n] = $this->make(200);
        $c->token($f);
        $c->token($f);
        self::assertSame(2, $n->n);
    }

    public function testRefreshFailureKeepsLiveToken(): void
    {
        $calls = 0;
        $c = new TokenCache('source', null, $this->log);
        $f = static function () use (&$calls): array {
            if (++$calls > 1) {
                throw new \RuntimeException('boom');
            }

            return ['a', time() + 200];
        };
        $c->token($f);
        self::assertSame('a', $c->token($f));
        self::assertSame('warning', $this->log->records[0][0]);
    }

    public function testRefreshFailureExpired(): void
    {
        $calls = 0;
        $c = new TokenCache('source', null, $this->log);
        $boom = new \RuntimeException('boom');
        $f = static function () use (&$calls, $boom): array {
            if (++$calls > 1) {
                throw $boom;
            }

            return ['a', time() - 1];
        };
        $c->token($f);
        try {
            $c->token($f);
            self::fail('expected exception');
        } catch (CredentialsException $e) {
            self::assertSame($boom, $e->getPrevious());
        }
    }

    public function testPsr16Shared(): void
    {
        $cache = new ArrayCache();
        [$c1, $f, $n] = $this->make(3600, $cache);
        $c2 = new TokenCache('source', $cache, $this->log);
        $c1->token($f);
        self::assertSame('tok-secret', $c2->token($f));
        self::assertSame(1, $n->n);
        $key = 'yc_sdk.token.' . substr(hash('sha256', 'source'), 0, 32);
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_.]{1,64}$/D', $key, 'PSR-16 guaranteed key alphabet and length');
        self::assertArrayHasKey($key, $cache->data);
        self::assertEqualsWithDelta(3300, $cache->ttl[$key], 1);
        self::assertStringNotContainsString('tok-secret', $key);
        self::assertSame([], $this->log->records);
    }

    public function testGarbageInCacheIsMiss(): void
    {
        foreach ([false, 'x', ['token' => 1]] as $garbage) {
            $cache = new ArrayCache();
            $cache->data['yc_sdk.token.' . substr(hash('sha256', 'source'), 0, 32)] = $garbage;
            [$c, $f, $n] = $this->make(3600, $cache);
            self::assertSame('tok-secret', $c->token($f));
            self::assertSame(1, $n->n);
        }
    }

    public function testCacheExceptionIsWarning(): void
    {
        $cache = new ArrayCache();
        $cache->throw = true;
        [$c, $f] = $this->make(3600, $cache);
        self::assertSame('tok-secret', $c->token($f));
        self::assertSame('warning', $this->log->records[0][0]);
    }
}
