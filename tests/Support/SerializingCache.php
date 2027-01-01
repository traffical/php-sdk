<?php

declare(strict_types=1);

namespace Traffical\Tests\Support;

use DateInterval;
use Psr\SimpleCache\CacheInterface;

/**
 * In-memory PSR-16 cache that stores serialized values, like a cache shared
 * between processes does, and records the TTL and the deleted keys.
 */
final class SerializingCache implements CacheInterface
{
    /** @var array<string, string> */
    public array $entries = [];

    /** @var array<string, int|DateInterval|null> */
    public array $ttls = [];

    /** @var list<string> */
    public array $deleted = [];

    public function get(string $key, mixed $default = null): mixed
    {
        return isset($this->entries[$key]) ? unserialize($this->entries[$key]) : $default;
    }

    public function set(string $key, mixed $value, null|int|DateInterval $ttl = null): bool
    {
        $this->entries[$key] = serialize($value);
        $this->ttls[$key] = $ttl;

        return true;
    }

    public function delete(string $key): bool
    {
        unset($this->entries[$key], $this->ttls[$key]);
        $this->deleted[] = $key;

        return true;
    }

    public function clear(): bool
    {
        $this->entries = [];
        $this->ttls = [];

        return true;
    }

    /**
     * @param iterable<string> $keys
     * @return iterable<string, mixed>
     */
    public function getMultiple(iterable $keys, mixed $default = null): iterable
    {
        foreach ($keys as $key) {
            yield $key => $this->get($key, $default);
        }
    }

    /**
     * @param iterable<string, mixed> $values
     */
    public function setMultiple(iterable $values, null|int|DateInterval $ttl = null): bool
    {
        foreach ($values as $key => $value) {
            $this->set($key, $value, $ttl);
        }

        return true;
    }

    /**
     * @param iterable<string> $keys
     */
    public function deleteMultiple(iterable $keys): bool
    {
        foreach ($keys as $key) {
            $this->delete($key);
        }

        return true;
    }

    public function has(string $key): bool
    {
        return isset($this->entries[$key]);
    }
}
