<?php

declare(strict_types=1);

namespace Webong\Cogent\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Fired after `invalidateTags()` flushes cache entries for the given tags.
 */
final class CogentTagsInvalidated
{
    use Dispatchable;

    public function __construct(
        public array $tags,
        public string|null $tenantId = null,
    ) {
    }
}
