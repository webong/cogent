<?php

declare(strict_types=1);

namespace Webong\Cogent\Tests\Fixtures\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Webong\Cogent\Attributes\RememberResponse;
use Webong\Cogent\Tests\Fixtures\Models\Post;

/**
 * Routes cached with #[RememberResponse], counting how often each one renders.
 */
final class OrderController
{
    public static int $calls = 0;

    public static int $status = 200;

    #[RememberResponse(surface: 'detail', domain: 'posts', shared: true)]
    public function show(Post $post): JsonResponse
    {
        self::$calls++;

        return new JsonResponse(
            ['title' => $post->title, 'call' => self::$calls],
            self::$status,
            ['x-order' => 'yes'],
        );
    }

    #[RememberResponse(surface: 'list', domain: 'posts', shared: true, afterResponse: true)]
    public function index(): JsonResponse
    {
        self::$calls++;

        return new JsonResponse(['call' => self::$calls]);
    }

    #[RememberResponse(surface: 'list', domain: 'posts')]
    public function mine(Request $request): JsonResponse
    {
        self::$calls++;

        return new JsonResponse(['user' => $request->user()?->getAuthIdentifier(), 'call' => self::$calls]);
    }
}
