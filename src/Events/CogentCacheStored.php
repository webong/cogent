<?php

declare(strict_types=1);

namespace Webong\Cogent\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Fired after a value is written to the cache.
 */
final class CogentCacheStored
{
    use Dispatchable;

    public function __construct(
        public string $key,
        public array $tags,
        public int $ttl,
        public string|null $surface = null,
        public string|null $tenantId = null,
    ) {
    }
}
