<?php

declare(strict_types=1);

namespace Webong\Cogent\Attributes;

use Attribute;
use Closure;
use Illuminate\Http\Request;

/**
 * Cache what a resource renders for the given number of seconds. The entry is
 * forgotten when a model it rendered, or a row one of its relations or counts
 * read, is saved or deleted.
 *
 * Every authenticated user gets their own entry, unless the output is the same
 * for everyone and marked shared:
 *
 *     #[Remember(300)]
 *     #[Remember(300, shared: true)]
 *
 * Conditional caching — only cache when `when` returns true:
 *
 *     #[Remember(300, when: fn (Request $request) => $request->query('cache') === '1')]
 */
#[Attribute(Attribute::TARGET_CLASS)]
final class Remember
{
    public function __construct(
        public readonly int $ttl,
        public readonly bool $shared = false,
        public readonly ?Closure $when = null,
    ) {
    }
}
