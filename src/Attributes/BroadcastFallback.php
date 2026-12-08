<?php

declare(strict_types=1);

namespace Webong\Cogent\Attributes;

use Attribute;

/**
 * Send a smaller payload instead of failing when a broadcast is over the limit
 * set with Cogent::limitBroadcasts(), so the client can refetch what it needs.
 *
 *     #[BroadcastFallback(only: ['post.id', 'reason'])]   // on an event
 *     #[BroadcastFallback(only: ['id'])]                   // on a model using BroadcastsAsResource
 *
 * `only` lists dot paths kept from the full payload. `flag` is a key set to
 * true in the fallback payload, so the client knows it was cut down; pass null
 * to leave it out. A fallback still over the limit is reported as before.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final class BroadcastFallback
{
    /**
     * @param  list<string>  $only  Dot paths kept from the full payload.
     * @param  string|null  $flag  Key set to true in the fallback payload.
     */
    public function __construct(
        public readonly array $only,
        public readonly ?string $flag = 'truncated',
    ) {
    }
}
