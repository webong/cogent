<?php

declare(strict_types=1);

namespace Webong\Cogent\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Fired when a cache entry is found and returned without running the callback.
 */
final class CogentCacheHit
{
    use Dispatchable;

    public function __construct(
        public string $key,
        public array $tags,
        public string|null $surface = null,
        public string|null $tenantId = null,
    ) {
    }
}
