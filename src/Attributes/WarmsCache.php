<?php

declare(strict_types=1);

namespace Webong\Cogent\Attributes;

use Attribute;

/**
 * Re-render a cached route whenever this event is dispatched, so the next
 * request is a cache hit.
 *
 * Put it on an event class. The named route is requested internally through the
 * HTTP kernel, with every middleware, and #[RememberResponse] overwrites its
 * entry with the fresh response:
 *
 *     #[WarmsCache(route: 'orders.show', parameters: ['order' => 'order'])]
 *     #[WarmsCache(route: 'orders.index', query: ['team' => 'order.team_id'], as: 'order.owner')]
 *     #[WarmsCache(route: 'orders.show', parameters: ['order' => 'order'], when: 'isPublished')]
 *
 * `parameters` and `query` map a route or query parameter to an event path
 * (data_get()). `as` is an event path to the user to render as: per-user
 * entries are only warmed for that user, so leave it out for shared entries.
 * `when` names a public method on the event returning bool.
 *
 * Warming runs after the response is sent by default. Combine it with
 * #[ForgetsCache] to also drop entries that cannot be re-rendered here.
 * For logic that needs a closure, use Cogent::warmOn() instead.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::IS_REPEATABLE)]
final class WarmsCache
{
    /**
     * @param  string  $route  Name of the route to re-render.
     * @param  array<string, string>  $parameters  Route parameter => event path.
     * @param  array<string, string>  $query  Query parameter => event path.
     * @param  string|null  $as  Event path to the Authenticatable user to render as.
     * @param  string|null  $when  Name of a public method on the event; warm only when it returns true.
     * @param  bool  $afterResponse  Warm after the response is sent (via defer()) instead of immediately.
     */
    public function __construct(
        public readonly string $route,
        public readonly array $parameters = [],
        public readonly array $query = [],
        public readonly ?string $as = null,
        public readonly ?string $when = null,
        public readonly bool $afterResponse = true,
    ) {
    }
}
