<?php

declare(strict_types=1);

namespace Webong\Cogent\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Fired when a cache entry is not found and the callback is about to run.
 */
final class CogentCacheMiss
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
