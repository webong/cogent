<?php

declare(strict_types=1);

namespace Webong\Cogent;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Webong\Cogent\Broadcasting\BroadcastBatch;
use Webong\Cogent\Broadcasting\BroadcastRenderer;
use Webong\Cogent\Cache\CacheEvents;
use Webong\Cogent\Resources\BroadcastLimit;
use Webong\Cogent\Resources\RenderGuard;
use Webong\Cogent\Testing\BroadcastPayloads;

/**
 * Application wide Cogent settings, meant for a service provider's boot().
 *
 * Cogent is used through normal Laravel APIs (Post::interpret(), resources,
 * collections, events). This class only holds app-wide switches, like the
 * include parameter name or the render guard.
 */
final class Cogent
{
    private static string $includeParameter = 'include';

    /**
     * Read the relations a request asks for from another query parameter than ?include=.
     */
    public static function includeParameter(string $name): void
    {
        self::$includeParameter = $name;
    }

    public static function includeParameterName(): string
    {
        return self::$includeParameter;
    }

    /**
     * The relation paths a request asks for, from ?include=a,b.c or ?include[]=a.
     *
     * @return list<string>
     */
    public static function requestedIncludes(Request $request): array
    {
        $value = $request->query(self::$includeParameter);

        $paths = is_array($value) ? $value : explode(',', is_string($value) ? $value : '');

        return array_values(array_unique(array_filter(
            array_map(static fn (mixed $path): string => is_string($path) ? Str::trim($path) : '', $paths),
            static fn (string $path): bool => $path !== '',
        )));
    }

    /**
     * Report queries a prepared resource runs while it renders, like
     * Model::preventLazyLoading() does for lazy loads. Meant for local and testing.
     */
    public static function guardResources(bool $value = true): void
    {
        RenderGuard::enable($value);
    }

    /**
     * Handle a query while rendering instead of throwing QueryWhileRenderingException.
     *
     * @param  (Closure(class-string, QueryExecuted): void)|null  $handler
     */
    public static function handleResourceQueriesUsing(?Closure $handler): void
    {
        RenderGuard::handleUsing($handler);
    }

    /**
     * Check payloads built from resources for broadcasting against a size, in
     * bytes of JSON. Pusher accepts 10KB and Reverb 10,000 bytes by default.
     * Pass null to stop checking.
     */
    public static function limitBroadcasts(?int $bytes = 10_000): void
    {
        BroadcastLimit::set($bytes);
    }

    /**
     * Handle an oversized broadcast payload instead of throwing BroadcastTooLargeException.
     *
     * @param  (Closure(object, int, int): void)|null  $handler  Receives the event, its size and the limit.
     */
    public static function handleOversizedBroadcastsUsing(?Closure $handler): void
    {
        BroadcastLimit::handleUsing($handler);
    }

    /**
     * Hold model broadcasts back while the callback runs, then prepare every model
     * they render in one pass and send each one as a snapshot. Nothing is sent
     * when the callback throws.
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    public static function batchBroadcasts(Closure $callback): mixed
    {
        return BroadcastBatch::run($callback);
    }

    /**
     * Hold model broadcasts until the request, command or queue job ends, and send
     * each model event once with the model's latest state: updating an order three
     * times in one request broadcasts it once. Every model is prepared in one pass.
     */
    public static function coalesceBroadcasts(bool $value = true): void
    {
        BroadcastBatch::coalesce($value);
    }

    /**
     * Assert that a broadcast was dispatched and render its payload the way it is
     * sent: queued events go through serialization first, the render guard is on,
     * and the payload must fit the broadcast limit. Needs Event::fake().
     *
     *     Cogent::assertBroadcastPayload(PostUpdated::class, fn (array $payload) => $payload['post']['title'] === 'Hi');
     *
     * @param  class-string  $class  An event class, or a model class for model broadcasts.
     * @param  (Closure(array<mixed>, object): bool)|null  $callback
     */
    public static function assertBroadcastPayload(string $class, ?Closure $callback = null): void
    {
        BroadcastPayloads::assert($class, $callback);
    }

    /**
     * Forget cached output when an event is dispatched. The closure inspects the
     * event and returns the tags to forget; return null or [] to keep the cache.
     *
     *     Cogent::forgetOn(OrderUpdated::class, fn (OrderUpdated $event) =>
     *         $event->order->wasChanged('status') ? ['cogent:orders:'.$event->order->id] : []);
     *
     * Use the same attribute-free API for any event, including ones you don't own.
     *
     * @param  class-string  $event  The event class; subclasses and implementations match too.
     * @param  Closure(object): (string|list<string>|null)  $tags
     * @param  (Closure(object): (string|int|null))|null  $tenant  Tenant ID the entries were scoped by.
     */
    public static function forgetOn(string $event, Closure $tags, ?Closure $tenant = null): void
    {
        CacheEvents::forgetOn($event, $tags, $tenant);
    }

    /**
     * Re-render cached routes when an event is dispatched, so the next request is
     * a hit. The closure inspects the event and returns the URLs or requests to
     * warm; return null or [] to skip.
     *
     *     Cogent::warmOn(OrderShipped::class,
     *         fn (OrderShipped $event) => route('orders.show', $event->order),
     *         as: fn (OrderShipped $event) => $event->order->owner);
     *
     * @param  class-string  $event  The event class; subclasses and implementations match too.
     * @param  Closure(object): (string|Request|list<string|Request>|null)  $requests
     * @param  (Closure(object): (Authenticatable|null))|null  $as  User to render per-user entries as.
     */
    public static function warmOn(string $event, Closure $requests, ?Closure $as = null, bool $afterResponse = true): void
    {
        CacheEvents::warmOn($event, $requests, $as, $afterResponse);
    }

    public static function flush(): void
    {
        self::$includeParameter = 'include';
        RenderGuard::flush();
        CacheEvents::flush();

        // Broadcasting is an optional surface. A class that was never loaded holds no state to reset.
        if (class_exists(BroadcastLimit::class, false)) {
            BroadcastLimit::flush();
        }

        if (class_exists(BroadcastBatch::class, false)) {
            BroadcastBatch::reset();
        }

        if (class_exists(BroadcastRenderer::class, false)) {
            BroadcastRenderer::flush();
        }
    }
}
