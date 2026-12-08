<?php

declare(strict_types=1);

namespace Webong\Cogent\Tests\Fixtures\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Webong\Cogent\Attributes\WithResource;
use Webong\Cogent\Concerns\BroadcastsResources;
use Webong\Cogent\Tests\Fixtures\Models\Post;
use Webong\Cogent\Tests\Fixtures\Resources\ViewerPostResource;

/**
 * Laravel's make:event traits plus BroadcastsResources, with no #[RenderAs].
 */
final class PostViewed implements ShouldBroadcastNow
{
    use BroadcastsResources;
    use Dispatchable;
    use InteractsWithSockets;
    use SerializesModels;

    public function __construct(
        #[WithResource(ViewerPostResource::class)] public Post $post,
    ) {
    }

    /**
     * @return list<PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [new PrivateChannel('posts.'.$this->post->id)];
    }
}
