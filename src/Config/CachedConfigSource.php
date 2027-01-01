<?php

declare(strict_types=1);

namespace Traffical\Config;

use Psr\Log\LoggerInterface;
use Psr\SimpleCache\CacheInterface;
use Traffical\Types\BundleValidator;
use Traffical\Types\ConfigBundle;
use Traffical\Types\MalformedBundleException;

/**
 * Wraps another {@see ConfigSource} with a PSR-16 shared cache keyed by
 * projectId:env. Under PHP-FPM this lets all worker processes share a single
 * bundle and avoid refetching on every request: the inner source is only
 * consulted when the cache entry is missing or its TTL has lapsed (a lazy
 * refresh pattern with a short shared-cache TTL).
 */
final class CachedConfigSource implements ConfigSource
{
    private readonly string $cacheKey;

    public function __construct(
        private readonly ConfigSource $inner,
        private readonly CacheInterface $cache,
        string $projectId,
        string $env,
        /** Cache TTL in seconds before the inner source is consulted again. */
        private readonly int $ttlSeconds = 30,
        string $keyPrefix = 'traffical:config:',
        private readonly ?LoggerInterface $logger = null,
    ) {
        $this->cacheKey = $this->normalizeKey($keyPrefix . $projectId . ':' . $env);
    }

    public function load(): ?ConfigBundle
    {
        $cached = $this->loadCached();
        if ($cached !== null) {
            return $cached;
        }

        $bundle = $this->inner->load();
        if ($bundle !== null) {
            try {
                $this->cache->set($this->cacheKey, $bundle, $this->ttlSeconds());
            } catch (\Throwable $e) {
                // The bundle is still returned.
                $this->logger?->warning('[Traffical] Could not cache the config', ['error' => $e->getMessage()]);
            }
        }

        return $bundle;
    }

    /**
     * Returns the cached bundle if it is usable. Otherwise deletes it (S11), so
     * that it does not fail again in the next request. What a shared cache
     * returns may have been written by another version of the SDK.
     */
    private function loadCached(): ?ConfigBundle
    {
        try {
            $cached = $this->cache->get($this->cacheKey);
            if ($cached === null) {
                return null;
            }
            if (!$cached instanceof ConfigBundle) {
                throw new MalformedBundleException('not a config bundle but ' . get_debug_type($cached));
            }
            BundleValidator::validate($cached);

            return $cached;
        } catch (\Throwable $e) {
            $this->logger?->warning('[Traffical] Discarding unusable cached config', ['error' => $e->getMessage()]);
        }

        try {
            $this->cache->delete($this->cacheKey);
        } catch (\Throwable) {
            // The cache itself does not work.
        }

        return null;
    }

    /**
     * The server can suggest another TTL than the configured one.
     */
    private function ttlSeconds(): int
    {
        $suggestedMs = $this->inner instanceof HttpConfigSource ? $this->inner->suggestedRefreshMs() : null;

        return $suggestedMs !== null ? intdiv($suggestedMs, 1000) : $this->ttlSeconds;
    }

    /**
     * Replaces PSR-16 reserved characters ({}()/\@:) so any projectId/env is a
     * valid cache key.
     */
    private function normalizeKey(string $key): string
    {
        return (string) preg_replace('/[{}()\/\\\\@:]/', '_', $key);
    }
}
