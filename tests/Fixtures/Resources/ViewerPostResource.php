<?php

declare(strict_types=1);

namespace Webong\Cogent\Tests\Fixtures\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Renders who is looking at the post, like a resource with permission fields.
 *
 * @mixin \Webong\Cogent\Tests\Fixtures\Models\Post
 */
final class ViewerPostResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'viewer' => $request->user()?->getAuthIdentifier(),
        ];
    }
}
