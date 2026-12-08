<?php

declare(strict_types=1);

namespace Webong\Cogent\Tests\Fixtures\Events;

use Webong\Cogent\Attributes\ForgetsCache;
use Webong\Cogent\Attributes\WarmsCache;
use Webong\Cogent\Tests\Fixtures\Models\Post;

#[ForgetsCache(surfaces: ['list'])]
#[ForgetsCache(domain: 'posts', key: 'post', when: 'isPublic')]
#[WarmsCache(route: 'posts.show', parameters: ['post' => 'post'], when: 'isPublic', afterResponse: false)]
final class PostPublished
{
    public function __construct(
        public Post $post,
        public bool $public = true,
    ) {
    }

    public function isPublic(): bool
    {
        return $this->public;
    }
}
