<?php

declare(strict_types=1);

namespace Webong\Cogent\Broadcasting;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Eloquent\BroadcastableModelEventOccurred;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobProcessed;
use Throwable;
use Webong\Cogent\Resources\ResourcePlan;
use Webong\Cogent\Resources\ResourcePreparer;

/**
 * Holds model broadcasts back, then prepares every model they render in one
 * pass and sends each one as a snapshot.
 *
 * Inside Cogent::batchBroadcasts() they are held until the callback returns.
 * With Cogent::coalesceBroadcasts() they are held until the request, command or
 * queue job ends, and repeated broadcasts of one model event are sent once, with
 * the model's latest state.
 */
final class BroadcastBatch
{
    private static int $depth = 0;

    private static bool $coalescing = false;

    /**
     * The application the end-of-request flush is registered on.
     */
    private static ?int $registeredOn = null;

    /**
     * @var array<int|string, BroadcastableModelEventOccurred>
     */
    private static array $pending = [];

    /**
     * @template TReturn
     *
     * @param  Closure(): TReturn  $callback
     * @return TReturn
     */
    public static function run(Closure $callback): mixed
    {
        self::$depth++;

        try {
            $result = $callback();
        } catch (Throwable $exception) {
            if (--self::$depth === 0) {
                self::$pending = [];
            }

            throw $exception;
        }

        if (--self::$depth === 0) {
            self::flush();
        }

        return $result;
    }

    /**
     * Hold model broadcasts until the request, command or queue job ends, sending
     * each model event once with the model's latest state.
     */
    public static function coalesce(bool $value = true): void
    {
        self::$coalescing = $value;

        if (! $value) {
            return;
        }

        $app = Container::getInstance();

        if (! $app instanceof Application || self::$registeredOn === spl_object_id($app)) {
            return;
        }

        self::$registeredOn = spl_object_id($app);

        $app->terminating(static function (): void {
            self::flush();
        });

        $events = $app->make(Dispatcher::class);
        $events->listen(JobProcessed::class, static function (): void {
            self::flush();
        });
        $events->listen(JobExceptionOccurred::class, static function (): void {
            self::$pending = [];
        });
    }

    /**
     * Hold a model broadcast back, or return false to send it right away.
     */
    public static function defer(BroadcastableModelEventOccurred $event): bool
    {
        if ((self::$depth === 0 && ! self::$coalescing) || ResourcePlan::guessResource($event->model::class) === null) {
            return false;
        }

        if (self::$coalescing) {
            $key = $event->model::class.':'.$event->model->getKey().':'.$event->event();

            // Keep the first position, send the latest state.
            self::$pending[$key] = $event;
        } else {
            self::$pending[] = $event;
        }

        return true;
    }

    /**
     * Send everything held back. Runs when the outermost batch ends, and when
     * the request, command or queue job ends while coalescing.
     */
    public static function flush(): void
    {
        if (self::$depth > 0 || self::$pending === []) {
            return;
        }

        [$events, self::$pending] = [array_values(self::$pending), []];

        $preparer = Container::getInstance()->make(ResourcePreparer::class);
        $request = BroadcastRenderer::blankRequest();

        $models = [];

        foreach ($events as $event) {
            $models[$event->model::class][] = $event->model;
        }

        foreach ($models as $class => $group) {
            $resource = ResourcePlan::resourceFor($class);

            if ($resource !== null) {
                $preparer->prepare($group, $resource, $request, [], []);
            }
        }

        foreach ($events as $event) {
            broadcast(ModelBroadcastSnapshot::of($event, $event->broadcastWith() ?? []));
        }
    }

    /**
     * Stop coalescing and drop anything held back.
     */
    public static function reset(): void
    {
        self::$depth = 0;
        self::$coalescing = false;
        self::$pending = [];
    }
}
