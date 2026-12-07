<?php

declare(strict_types=1);

namespace Webong\Cogent\Attributes;

use Attribute;

/**
 * Forget cached output whenever this event is dispatched.
 *
 * Put it on an event class. Tags are resolved from the event, so one attribute
 * can forget exactly the entries the event made stale:
 *
 *     #[ForgetsCache(domain: 'orders', key: 'order')]          // cogent:orders:{order id}
 *     #[ForgetsCache(surfaces: ['list', 'counts'])]             // every list and counts entry
 *     #[ForgetsCache(tags: ['cogent:team:{order.team_id}'])]    // raw tags, {path} read from the event
 *     #[ForgetsCache(domain: 'orders', key: 'order', when: 'changedStatus')]
 *
 * Paths are read with data_get(), and a model resolves to its key. `when` names
 * a public method on the event returning bool; return false to keep the cache.
 * `tenant` is a path to the tenant ID entries were scoped by.
 *
 * Reaches both #[RememberResponse] entries and OutputCache/#[Remember] entries.
 * For logic that needs a closure, use Cogent::forgetOn() instead.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::IS_REPEATABLE)]
final class ForgetsCache
{
    /**
     * @param  list<string>  $surfaces  Surfaces to forget entirely (cogent:surface:{surface}).
     * @param  string|null  $domain  Domain whose entry for `key` is forgotten (cogent:{domain}:{key}).
     * @param  string|null  $key  Event path to the domain key, a model, or a list of either. Required with `domain`.
     * @param  list<string>  $tags  Raw tags; `{path}` placeholders are read from the event.
     * @param  string|null  $when  Name of a public method on the event; forget only when it returns true.
     * @param  string|null  $tenant  Event path to the tenant ID the entries were scoped by.
     */
    public function __construct(
        public readonly array $surfaces = [],
        public readonly ?string $domain = null,
        public readonly ?string $key = null,
        public readonly array $tags = [],
        public readonly ?string $when = null,
        public readonly ?string $tenant = null,
    ) {
    }
}
