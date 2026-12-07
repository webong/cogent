<?php

declare(strict_types=1);

namespace Webong\Cogent\Cache;

use Closure;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Repository;
use LogicException;
use stdClass;
use Webong\Cogent\Events\CacheHit;
use Webong\Cogent\Events\CacheMiss;
use Webong\Cogent\Events\CacheSkipped;
use Webong\Cogent\Events\CacheStored;
use Webong\Cogent\Events\TagsInvalidated;

final class SurfaceCache
{
    private const CACHE_VALUE_MARKER = '__cogent_surface_cache_payload_v1';

    public function __construct(
        private readonly Repository $cache,
        private readonly string $indexPrefix = 'cogent:surface-cache:index:',
        private readonly string $payloadMarker = self::CACHE_VALUE_MARKER,
        private readonly ?string $lockPrefix = null,
        private readonly bool $useStoreTags = true,
    ) {
    }

    /**
     * @param  array<int, string>  $tags
     * @param  (Closure(): bool)|null  $shouldCache  Decided after the callback runs, so it may read state the callback set.
     * @param  string|null  $tenantId  Tenant ID to scope the key and tags by, for multi-tenant isolation.
     * @param  string|null  $surface  Surface name for event context.
     */
    public function remember(string $key, array $tags, int $ttl, Closure $callback, ?Closure $shouldCache = null, ?string $tenantId = null, ?string $surface = null): CacheResult
    {
        if ($ttl <= 0) {
            return new CacheResult($callback(), false);
        }

        $cached = $this->get($key, $tags, $tenantId, $surface);

        if ($cached !== null) {
            return $cached;
        }

        $value = $callback();

        if ($shouldCache === null || $shouldCache()) {
            $this->put($key, $tags, $ttl, $value, $tenantId, $surface);
        } else {
            $this->skipped($key, $tags, $tenantId, $surface);
        }

        return new CacheResult($value, false);
    }

    /**
     * Read an entry without building it: a hit returns the cached value, a miss
     * returns null. Dispatches CacheHit or CacheMiss.
     *
     * Use with {@see put()} when the value is stored later than it is read, for
     * example after the response has been sent.
     *
     * @param  array<int, string>  $tags  Needed on a store that uses store tags, where tags are part of the read.
     */
    public function get(string $key, array $tags = [], ?string $tenantId = null, ?string $surface = null): ?CacheResult
    {
        [$key, $tags] = $this->scope($key, $tags, $tenantId);
        $cacheMissSentinel = new stdClass;

        $cachedPayload = $this->usesStoreTags()
            ? $this->cache->tags($tags)->get($key, $cacheMissSentinel)
            : $this->cache->get($key, $cacheMissSentinel);

        if ($cachedPayload === $cacheMissSentinel) {
            event(new CacheMiss($key, $tags, $surface, $tenantId));

            return null;
        }

        event(new CacheHit($key, $tags, $surface, $tenantId));

        return new CacheResult($this->unwrapCachedPayload($cachedPayload), true);
    }

    /**
     * Store a value under the key and tags, overwriting any existing entry.
     * Dispatches CacheStored.
     *
     * @param  array<int, string>  $tags
     */
    public function put(string $key, array $tags, int $ttl, mixed $value, ?string $tenantId = null, ?string $surface = null): void
    {
        if ($ttl <= 0) {
            return;
        }

        [$key, $tags] = $this->scope($key, $tags, $tenantId);

        if ($this->usesStoreTags()) {
            $this->cache->tags($tags)->put($key, $this->wrapCachedPayload($value), $ttl);
        } else {
            $this->cache->put($key, $this->wrapCachedPayload($value), $ttl);
            $this->registerFallbackIndexes($key, $tags, $ttl);
        }

        event(new CacheStored($key, $tags, $ttl, $surface, $tenantId));
    }

    /**
     * Record that a built value was deliberately not stored. Dispatches CacheSkipped.
     *
     * @param  array<int, string>  $tags
     */
    public function skipped(string $key, array $tags = [], ?string $tenantId = null, ?string $surface = null): void
    {
        [$key, $tags] = $this->scope($key, $tags, $tenantId);

        event(new CacheSkipped($key, $tags, $surface, $tenantId));
    }

    /**
     * @param  array<int, string>  $tags
     * @return array{0: string, 1: list<string>}
     */
    private function scope(string $key, array $tags, ?string $tenantId): array
    {
        if ($tenantId !== null) {
            $key = "tenant:{$tenantId}:{$key}";
            $tags = array_map(static fn (string $tag): string => "tenant:{$tenantId}:{$tag}", $tags);
        }

        return [$key, array_values(array_unique($tags))];
    }

    /**
     * Remember a value whose tags are only known once it is built: the callback
     * returns the value and its tags. Tags are always kept in the fallback index,
     * since a tagged store needs them before the value is read.
     *
     * @param  Closure(): array{0: mixed, 1: array<int, string>}  $callback
     * @param  (Closure(): bool)|null  $shouldCache  Decided after the callback runs, so it may read state the callback set.
     * @param  string|null  $tenantId  Tenant ID to scope the key and tags by, for multi-tenant isolation.
     * @param  string|null  $surface  Surface name for event context.
     */
    public function rememberUsing(string $key, int $ttl, Closure $callback, ?Closure $shouldCache = null, ?string $tenantId = null, ?string $surface = null): CacheResult
    {
        if ($this->usesStoreTags()) {
            throw new LogicException('Tags known only after the value is built need a SurfaceCache that does not use store tags.');
        }

        if ($ttl <= 0) {
            return new CacheResult($callback()[0], false);
        }

        if ($tenantId !== null) {
            $key = "tenant:{$tenantId}:{$key}";
        }

        $cacheMissSentinel = new stdClass;
        $cachedPayload = $this->cache->get($key, $cacheMissSentinel);

        if ($cachedPayload !== $cacheMissSentinel) {
            event(new CacheHit($key, [], $surface, $tenantId));

            return new CacheResult($this->unwrapCachedPayload($cachedPayload), true);
        }

        event(new CacheMiss($key, [], $surface, $tenantId));

        [$value, $tags] = $callback();

        if ($tenantId !== null) {
            $tags = array_map(fn (string $tag): string => "tenant:{$tenantId}:{$tag}", $tags);
        }

        if ($shouldCache === null || $shouldCache()) {
            $this->cache->put($key, $this->wrapCachedPayload($value), $ttl);
            $this->registerFallbackIndexes($key, array_values(array_unique($tags)), $ttl);
            event(new CacheStored($key, $tags, $ttl, $surface, $tenantId));
        } else {
            event(new CacheSkipped($key, $tags, $surface, $tenantId));
        }

        return new CacheResult($value, false);
    }

    /**
     * @param  array<int, string>  $tags
     * @param  string|null  $tenantId  Tenant ID to scope the tags by, for multi-tenant isolation.
     */
    public function invalidateTags(array $tags, ?string $tenantId = null): void
    {
        $tags = array_values(array_unique($tags));

        if ($tenantId !== null) {
            $tags = array_map(fn (string $tag): string => "tenant:{$tenantId}:{$tag}", $tags);
        }

        if ($tags === []) {
            return;
        }

        if ($this->usesStoreTags()) {
            $this->cache->tags($tags)->flush();
        } else {
            $keys = [];

            foreach ($tags as $tag) {
                /** @var array<int, string> $indexedKeys */
                $indexedKeys = $this->cache->get($this->fallbackIndexKey($tag), []);
                $keys = [...$keys, ...$indexedKeys];
            }

            foreach (array_unique($keys) as $key) {
                $this->cache->forget($key);
            }

            foreach ($tags as $tag) {
                $this->cache->forget($this->fallbackIndexKey($tag));
            }
        }

        event(new TagsInvalidated($tags, $tenantId));
    }

    /**
     * @param  array<int, string>  $tags
     */
    private function registerFallbackIndexes(string $key, array $tags, int $ttl): void
    {
        foreach ($tags as $tag) {
            $indexKey = $this->fallbackIndexKey($tag);
            $lockName = ($this->lockPrefix ?? $this->indexPrefix.'lock:').sha1($indexKey);
            $lockTtl = max(5, $ttl + 300);
            $store = $this->cache instanceof CacheRepository ? $this->cache->getStore() : null;

            if (! $store instanceof LockProvider) {
                $this->addFallbackIndexKey($indexKey, $key, $ttl);

                continue;
            }

            try {
                $store->lock($lockName, $lockTtl)->block(5, function () use ($indexKey, $key, $ttl): void {
                    $this->addFallbackIndexKey($indexKey, $key, $ttl);
                });
            } catch (LockTimeoutException) {
                $this->addFallbackIndexKey($indexKey, $key, $ttl);
            }
        }
    }

    private function addFallbackIndexKey(string $indexKey, string $key, int $ttl): void
    {
        /** @var array<int, string> $existingKeys */
        $existingKeys = $this->cache->get($indexKey, []);
        $existingKeys[] = $key;

        $this->cache->put($indexKey, array_values(array_unique($existingKeys)), $ttl + 300);
    }

    private function usesStoreTags(): bool
    {
        return $this->useStoreTags && $this->cache->supportsTags();
    }

    private function fallbackIndexKey(string $tag): string
    {
        return $this->indexPrefix.sha1($tag);
    }

    /**
     * @return array<string, mixed>
     */
    private function wrapCachedPayload(mixed $value): array
    {
        return [
            $this->payloadMarker => true,
            'value' => $value,
        ];
    }

    private function unwrapCachedPayload(mixed $payload): mixed
    {
        if (is_array($payload)
            && ($payload[$this->payloadMarker] ?? false) === true
            && array_key_exists('value', $payload)) {
            return $payload['value'];
        }

        return $payload;
    }
}
