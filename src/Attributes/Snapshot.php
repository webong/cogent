<?php

declare(strict_types=1);

namespace Webong\Cogent\Attributes;

use Attribute;

/**
 * Render a queued broadcast's payload when the event is dispatched, in the
 * request that already loaded its models, instead of in the queue worker.
 *
 * Put it on an event that uses BroadcastsResources and SerializesPreparedModels:
 *
 *     #[Snapshot]
 *     final class PostUpdated implements ShouldBroadcast
 *     {
 *         use BroadcastsResources, SerializesPreparedModels;
 *     }
 *
 * The models are serialized whole, so broadcastOn() still reads them and the
 * worker runs no query. The payload shows the models as they were at dispatch.
 * Without it, the worker restores the models and renders the payload then.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final class Snapshot
{
}
