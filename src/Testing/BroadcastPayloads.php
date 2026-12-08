<?php

declare(strict_types=1);

namespace Webong\Cogent\Testing;

use Closure;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Database\Eloquent\BroadcastableModelEventOccurred;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Testing\Fakes\EventFake;
use PHPUnit\Framework\Assert;
use Webong\Cogent\Resources\BroadcastLimit;
use Webong\Cogent\Resources\RenderGuard;

/**
 * Renders the payloads of broadcasts captured by Event::fake() the way a real
 * broadcast would: queued events are serialized and restored first, the render
 * guard is on, and every payload is checked against the broadcast limit.
 */
final class BroadcastPayloads
{
    /**
     * Payloads are checked against this many bytes when Cogent::limitBroadcasts() set none (Pusher's limit).
     */
    public const DEFAULT_LIMIT = 10_000;

    /**
     * @param  class-string  $class  An event class, or a model class for model broadcasts.
     * @param  (Closure(array<mixed>, object): bool)|null  $callback  Receives the payload and the event; null accepts any payload.
     */
    public static function assert(string $class, ?Closure $callback = null): void
    {
        $fake = Event::getFacadeRoot();

        if (! $fake instanceof EventFake) {
            Assert::fail('Call Event::fake() before Cogent::assertBroadcastPayload().');
        }

        $events = self::dispatched($fake, $class);

        Assert::assertNotEmpty($events, "No [{$class}] broadcast was dispatched.");

        $limit = BroadcastLimit::bytes() ?? self::DEFAULT_LIMIT;
        $matched = false;

        foreach ($events as $event) {
            $payload = self::render($event);
            $bytes = BroadcastLimit::size($payload);

            Assert::assertLessThanOrEqual($limit, $bytes, "The [{$class}] broadcast payload is {$bytes} bytes, over the {$limit} byte limit.");

            $matched = $matched || $callback === null || $callback($payload, $event) === true;
        }

        Assert::assertTrue($matched, "No dispatched [{$class}] broadcast had a payload matching the callback.");
    }

    /**
     * @return list<object>
     */
    private static function dispatched(EventFake $fake, string $class): array
    {
        $events = [];

        foreach ($fake->dispatchedEvents() as $calls) {
            foreach ($calls as $arguments) {
                $event = $arguments[0] ?? null;

                if ($event instanceof $class
                    || ($event instanceof BroadcastableModelEventOccurred && $event->model instanceof $class)) {
                    $events[] = $event;
                }
            }
        }

        return $events;
    }

    /**
     * @return array<mixed>
     */
    private static function render(object $event): array
    {
        if (! method_exists($event, 'broadcastWith')) {
            Assert::fail(sprintf('[%s] has no broadcastWith() to render.', $event::class));
        }

        $wasGuarded = RenderGuard::enabled();
        RenderGuard::enable();

        try {
            // A queued broadcast renders in the worker, after a round trip through the queue.
            $rendered = $event instanceof ShouldBroadcastNow ? $event : unserialize(serialize($event));

            $payload = $rendered->broadcastWith();
        } finally {
            RenderGuard::enable($wasGuarded);
        }

        return is_array($payload) ? $payload : [];
    }
}
