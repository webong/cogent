<?php

declare(strict_types=1);

namespace Webong\Cogent\Cache;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use Webong\Cogent\Http\Middleware\RememberResponseMiddleware;

use function Illuminate\Support\defer;

/**
 * Re-renders routes through the HTTP kernel so #[RememberResponse] stores a
 * fresh entry and the next real request is a hit.
 *
 * Each request runs every middleware of its route, flagged so the response
 * cache renders and overwrites instead of reading. The current request and
 * authenticated user are restored afterwards.
 */
final class ResponseWarmer
{
    private static bool $warming = false;

    public function __construct(
        private readonly Container $container,
    ) {
    }

    /**
     * @param  list<string|Request>  $requests  URLs (requested with GET) or prepared requests.
     * @param  Authenticatable|null  $as  User to render as, for per-user entries. Set on the default guard.
     * @param  bool  $afterResponse  Run after the response is sent (via defer()) instead of now.
     */
    public function warm(array $requests, ?Authenticatable $as = null, bool $afterResponse = true): void
    {
        // An event dispatched while a warm renders must not start another warm.
        if ($requests === [] || self::$warming) {
            return;
        }

        $run = fn () => $this->run($requests, $as);

        if ($afterResponse) {
            defer($run);

            return;
        }

        $run();
    }

    /**
     * @param  list<string|Request>  $requests
     */
    private function run(array $requests, ?Authenticatable $as): void
    {
        $kernel = $this->container->make(HttpKernel::class);
        $original = $this->container->bound('request') ? $this->container->make('request') : null;
        $guard = $as === null ? null : $this->container->make('auth')->guard();
        $previous = $guard?->hasUser() ? $guard->user() : null;

        self::$warming = true;

        try {
            foreach ($requests as $request) {
                $request = is_string($request) ? Request::create($request) : $request;
                $request->attributes->set(RememberResponseMiddleware::REFRESH, true);

                if ($guard !== null) {
                    $guard->setUser($as);
                }

                $kernel->handle($request);
            }
        } finally {
            self::$warming = false;

            if ($original !== null) {
                $this->container->instance('request', $original);
                Facade::clearResolvedInstance('request');
            }

            if ($guard !== null) {
                if ($previous !== null) {
                    $guard->setUser($previous);
                } elseif (method_exists($guard, 'forgetUser')) {
                    $guard->forgetUser();
                }
            }
        }
    }
}
