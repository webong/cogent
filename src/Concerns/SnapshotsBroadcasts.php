<?php

declare(strict_types=1);

namespace Webong\Cogent\Concerns;

/**
 * Render the broadcast payload when the event is queued, in the request that
 * already loaded its models, instead of restoring them in the worker.
 *
 * @deprecated Use BroadcastsResources with SerializesPreparedModels and put
 *             #[Snapshot] on the event; this trait is that combination.
 */
trait SnapshotsBroadcasts
{
    use BroadcastsResources;
    use SerializesPreparedModels;
}
