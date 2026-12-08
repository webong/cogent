<?php

declare(strict_types=1);

namespace Webong\Cogent\Attributes;

use Attribute;

/**
 * Choose the user a broadcast payload renders as, so resources that read
 * $request->user() give the same output wherever the broadcast is rendered.
 *
 * Broadcasts render as a guest by default, never as whoever dispatched the
 * event, because one payload reaches every subscriber of the channel.
 *
 *     #[RenderAs(user: 'post.owner')]   // a path on the event (or on the model, for model broadcasts)
 *     #[RenderAs]                       // a guest, declared explicitly
 *
 * With Cogent::guardResources() on, a resource that reads the user while a
 * broadcast without this attribute renders throws, so the choice is visible.
 * Only $request->user() is controlled; auth()->user() reads the guard directly.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final class RenderAs
{
    /**
     * @param  string|null  $user  Path to the Authenticatable to render as, read with data_get(). Null renders as a guest.
     */
    public function __construct(
        public readonly ?string $user = null,
    ) {
    }
}
