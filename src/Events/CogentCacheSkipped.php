<?php

declare(strict_types=1);

namespace Webong\Cogent\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Fired when `shouldCache` returns false and nothing is stored.
 */
final class CogentCacheSkipped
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
