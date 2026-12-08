<?php

declare(strict_types=1);

namespace Webong\Cogent\Cache;

use Closure;
use ReflectionClass;
use Webong\Cogent\Attributes\ForgetsCache;
use Webong\Cogent\Attributes\WarmsCache;

/**
 * What to forget and warm when an event is dispatched: the #[ForgetsCache] and
 * #[WarmsCache] attributes on the event class, plus the closures registered
 * through Cogent::forgetOn() and Cogent::warmOn().
 */
final class CacheEvents
{
    /**
     * @var list<array{event: class-string, tags: Closure, tenant: Closure|null}>
     */
    private static array $forgets = [];

    /**
     * @var list<array{event: class-string, requests: Closure, as: Closure|null, afterResponse: bool}>
     */
    private static array $warms = [];

    /**
     * Attributes read per event class, so an event without any costs one lookup.
     *
     * @var array<class-string, array{forgets: list<ForgetsCache>, warms: list<WarmsCache>}>
     */
    private static array $attributes = [];

    /**
     * @param  class-string  $event
     */
    public static function forgetOn(string $event, Closure $tags, ?Closure $tenant = null): void
    {
        self::$forgets[] = ['event' => $event, 'tags' => $tags, 'tenant' => $tenant];
    }

    /**
     * @param  class-string  $event
     */
    public static function warmOn(string $event, Closure $requests, ?Closure $as = null, bool $afterResponse = true): void
    {
        self::$warms[] = ['event' => $event, 'requests' => $requests, 'as' => $as, 'afterResponse' => $afterResponse];
    }

    /**
     * @return list<array{event: class-string, tags: Closure, tenant: Closure|null}>
     */
    public static function forgetsFor(object $event): array
    {
        return array_values(array_filter(self::$forgets, static fn (array $forget): bool => $event instanceof $forget['event']));
    }

    /**
     * @return list<array{event: class-string, requests: Closure, as: Closure|null, afterResponse: bool}>
     */
    public static function warmsFor(object $event): array
    {
        return array_values(array_filter(self::$warms, static fn (array $warm): bool => $event instanceof $warm['event']));
    }

    /**
     * @return array{forgets: list<ForgetsCache>, warms: list<WarmsCache>}
     */
    public static function attributesFor(object $event): array
    {
        return self::$attributes[$event::class] ??= self::read($event::class);
    }

    public static function flush(): void
    {
        self::$forgets = [];
        self::$warms = [];
        self::$attributes = [];
    }

    /**
     * @param  class-string  $class
     * @return array{forgets: list<ForgetsCache>, warms: list<WarmsCache>}
     */
    private static function read(string $class): array
    {
        $reflection = new ReflectionClass($class);

        return [
            'forgets' => array_map(
                static fn ($attribute): ForgetsCache => $attribute->newInstance(),
                $reflection->getAttributes(ForgetsCache::class),
            ),
            'warms' => array_map(
                static fn ($attribute): WarmsCache => $attribute->newInstance(),
                $reflection->getAttributes(WarmsCache::class),
            ),
        ];
    }
}
