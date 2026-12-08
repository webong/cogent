<?php

declare(strict_types=1);

namespace Webong\Cogent\Tests\Fixtures\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Webong\Cogent\Attributes\RenderAs;
use Webong\Cogent\Attributes\WithResource;
use Webong\Cogent\Concerns\BroadcastsResources;
use Webong\Cogent\Tests\Fixtures\Models\Post;
use Webong\Cogent\Tests\Fixtures\Resources\ViewerPostResource;

#[RenderAs(user: 'post.author')]
final class PostViewedByOwner implements ShouldBroadcastNow
{
    use BroadcastsResources;

    public function __construct(
        #[WithResource(ViewerPostResource::class)] public Post $post,
    ) {
    }

    /**
     * @return list<PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [new PrivateChannel('users.'.$this->post->user_id)];
    }
}
