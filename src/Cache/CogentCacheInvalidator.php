<?php

declare(strict_types=1);

namespace Webong\Cogent\Cache;

use Illuminate\Contracts\Cache\Repository;

/**
 * Invalidates Cogent cache entries by domain, surface, or tag.
 *
 * Mirrors the CRM's InboxCacheInvalidator so both packages share the same
 * mental model for cache invalidation.
 *
 * Example:
 *
 *     $invalidator->invalidateUser($userId);
 *     $invalidator->invalidatePost($postId);
 *     $invalidator->invalidateSurface('list');
 *     $invalidator->invalidateTags(['custom:tag', 'another:tag']);
 */
final class CogentCacheInvalidator
{
    public function __construct(
        private readonly Repository $cache,
        private readonly CogentCacheNameBuilder $keyBuilder,
        private readonly SurfaceCache $surface,
    ) {
    }

    /**
     * Invalidate every cache entry assigned to any of the given tags.
     *
     * @param  array<int, string>  $tags
     * @param  string|null  $tenantId  Tenant ID to scope the tags by, for multi-tenant isolation.
     */
    public function invalidateTags(array $tags, ?string $tenantId = null): void
    {
        $this->surface->invalidateTags($tags, $tenantId);
    }

    public function invalidateUser(string|int $userId): void
    {
        $this->cache->tags([$this->keyBuilder->getDomainTag('users', $userId)])->flush();
    }

    public function invalidatePost(string|int $postId): void
    {
        $tags = [
            $this->keyBuilder->getDomainTag('posts', $postId),
            $this->keyBuilder->getDomainSurfaceTag('posts', 'detail'),
            $this->keyBuilder->getSurfaceTag('list'),
            $this->keyBuilder->getSurfaceTag('counts'),
        ];

        $this->cache->tags($tags)->flush();
    }

    public function invalidateComment(string|int $commentId): void
    {
        $tags = [
            $this->keyBuilder->getDomainTag('comments', $commentId),
            $this->keyBuilder->getSurfaceTag('list'),
            $this->keyBuilder->getSurfaceTag('counts'),
        ];

        $this->cache->tags($tags)->flush();
    }

    public function invalidateSurface(string $surface): void
    {
        $this->cache->tags([$this->keyBuilder->getSurfaceTag($surface)])->flush();
    }

    public function invalidateDomain(string $domain): void
    {
        $registry = config('cogent.registry', []);
        $surfaces = $registry[$domain] ?? [];

        $tags = [];

        foreach ($surfaces as $surface) {
            $tags[] = $this->keyBuilder->getDomainSurfaceTag($domain, $surface);
        }

        $tags[] = $this->keyBuilder->getSurfaceTag('list');
        $tags[] = $this->keyBuilder->getSurfaceTag('counts');

        $this->cache->tags($tags)->flush();
    }
}
