<?php

declare(strict_types=1);

namespace Webong\Cogent\Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Attributes\UseResource;
use Webong\Cogent\Attributes\BroadcastFallback;
use Webong\Cogent\Tests\Fixtures\Resources\PostResource;

#[UseResource(PostResource::class)]
#[BroadcastFallback(only: ['id', 'title'], flag: null)]
class SlimBroadcastingPost extends BroadcastingPost
{
}
