<?php

declare(strict_types=1);

namespace YcSdk\Tests\Support;

use Psr\SimpleCache\CacheInterface;

final class ArrayCache implements CacheInterface
{
    /** @var array<string, mixed> */
    public array $data = [];
    /** @var array<string, int|null> */
    public array $ttl = [];
    public bool $throw = false;

    private function guard(): void
    {
        if ($this->throw) {
            throw new class ('cache down') extends \RuntimeException implements \Psr\SimpleCache\CacheException {};
        }
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $this->guard();

        return \array_key_exists($key, $this->data) ? $this->data[$key] : $default;
    }

    public function set(string $key, mixed $value, int|\DateInterval|null $ttl = null): bool
    {
        $this->guard();
        $this->data[$key] = $value;
        $this->ttl[$key] = \is_int($ttl) ? $ttl : null;

        return true;
    }

    public function delete(string $key): bool
    {
        $this->guard();
        unset($this->data[$key], $this->ttl[$key]);

        return true;
    }

    public function clear(): bool
    {
        $this->guard();
        $this->data = $this->ttl = [];

        return true;
    }

    public function getMultiple(iterable $keys, mixed $default = null): iterable
    {
        $out = [];
        foreach ($keys as $k) {
            $out[$k] = $this->get($k, $default);
        }

        return $out;
    }

    /** @param iterable<string, mixed> $values */
    public function setMultiple(iterable $values, int|\DateInterval|null $ttl = null): bool
    {
        foreach ($values as $k => $v) {
            $this->set($k, $v, $ttl);
        }

        return true;
    }

    public function deleteMultiple(iterable $keys): bool
    {
        foreach ($keys as $k) {
            $this->delete($k);
        }

        return true;
    }

    public function has(string $key): bool
    {
        $this->guard();

        return \array_key_exists($key, $this->data);
    }
}
