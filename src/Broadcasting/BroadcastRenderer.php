<?php

declare(strict_types=1);

namespace Webong\Cogent\Broadcasting;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use ReflectionClass;
use Webong\Cogent\Attributes\RenderAs;
use Webong\Cogent\Exceptions\UserReadWhileBroadcastingException;
use Webong\Cogent\Resources\RenderGuard;

/**
 * Renders broadcast payloads against a request of their own: no query string,
 * and the user #[RenderAs] names (a guest by default), so a payload is the same
 * whether it renders in the dispatching request or in a queue worker.
 */
final class BroadcastRenderer
{
    /**
     * @var array<class-string, RenderAs|false>
     */
    private static array $attributes = [];

    /**
     * @template TResult
     *
     * @param  object  $source  The event or model whose #[RenderAs] applies.
     * @param  Closure(): TResult  $render
     * @return TResult
     */
    public static function render(object $source, Closure $render): mixed
    {
        $container = Container::getInstance();
        $original = $container->bound('request') ? $container->make('request') : null;

        $request = self::blankRequest();
        $container->instance('request', $request);
        Facade::clearResolvedInstance('request');

        // Rebinding the request makes Laravel's AuthServiceProvider point its user
        // resolver at the auth guard, so the broadcast's user is set afterwards.
        $request->setUserResolver(self::userResolverFor($source));

        try {
            return $render();
        } finally {
            if ($original !== null) {
                $container->instance('request', $original);
            } else {
                $container->forgetInstance('request');
            }

            Facade::clearResolvedInstance('request');
        }
    }

    /**
     * A request with no input, for preparing models a broadcast renders.
     */
    public static function blankRequest(): Request
    {
        return Request::create('/');
    }

    public static function flush(): void
    {
        self::$attributes = [];
    }

    private static function userResolverFor(object $source): Closure
    {
        $attribute = self::$attributes[$source::class] ??= ((new ReflectionClass($source))->getAttributes(RenderAs::class)[0] ?? null)?->newInstance() ?? false;

        $user = $attribute instanceof RenderAs && $attribute->user !== null ? data_get($source, $attribute->user) : null;
        $user = $user instanceof Authenticatable ? $user : null;
        $explicit = $attribute instanceof RenderAs;
        $name = $source::class;

        return static function () use ($user, $explicit, $name): ?Authenticatable {
            if (! $explicit && RenderGuard::enabled()) {
                throw new UserReadWhileBroadcastingException($name);
            }

            return $user;
        };
    }
}
