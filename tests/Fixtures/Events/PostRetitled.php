<?php

declare(strict_types=1);

namespace Webong\Cogent\Tests\Fixtures\Events;

use Webong\Cogent\Attributes\ForgetsCache;
use Webong\Cogent\Tests\Fixtures\Models\Post;

#[ForgetsCache(tags: ['cogent:posts:{post.id}', 'cogent:team:{team}'], tenant: 'tenant')]
final class PostRetitled
{
    public function __construct(
        public Post $post,
        public ?string $team = null,
        public ?string $tenant = null,
    ) {
    }
}
