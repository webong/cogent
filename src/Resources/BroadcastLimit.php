<?php

declare(strict_types=1);

namespace Webong\Cogent\Resources;

use Illuminate\Support\Arr;
use ReflectionClass;
use Webong\Cogent\Attributes\BroadcastFallback;
use Closure;
use Webong\Cogent\Exceptions\BroadcastTooLargeException;

/**
 * Checks the size of payloads built by BroadcastsResources and BroadcastsAsResource
 * against what the broadcasting driver accepts.
 */
final class BroadcastLimit
{
    private static ?int $bytes = null;

    /**
     * @var (Closure(object, int, int): void)|null
     */
    private static ?Closure $handler = null;

    public static function set(?int $bytes): void
    {
        self::$bytes = $bytes;
    }

    /**
     * @param  (Closure(object, int, int): void)|null  $handler
     */
    public static function handleUsing(?Closure $handler): void
    {
        self::$handler = $handler;
    }

    /**
     * @param  array<mixed>  $payload
     * @return array<mixed>
     */
    public static function check(object $event, array $payload): array
    {
        if (self::$bytes === null) {
            return $payload;
        }

        $bytes = self::size($payload);

        if ($bytes <= self::$bytes) {
            return $payload;
        }

        $fallback = self::fallbackFor($event);

        if ($fallback !== null) {
            $payload = self::shrink($payload, $fallback);
            $bytes = self::size($payload);

            if ($bytes <= self::$bytes) {
                return $payload;
            }
        }

        if (self::$handler !== null) {
            (self::$handler)($event, $bytes, self::$bytes);

            return $payload;
        }

        throw new BroadcastTooLargeException($event, $bytes, self::$bytes);
    }

    /**
     * The limit set with Cogent::limitBroadcasts(), or null when payloads are not checked.
     */
    public static function bytes(): ?int
    {
        return self::$bytes;
    }

    /**
     * @param  array<mixed>  $payload
     */
    public static function size(array $payload): int
    {
        return mb_strlen(json_encode($payload, JSON_THROW_ON_ERROR), '8bit');
    }

    private static function fallbackFor(object $event): ?BroadcastFallback
    {
        $attribute = (new ReflectionClass($event))->getAttributes(BroadcastFallback::class)[0] ?? null;

        return $attribute?->newInstance();
    }

    /**
     * @param  array<mixed>  $payload
     * @return array<mixed>
     */
    private static function shrink(array $payload, BroadcastFallback $fallback): array
    {
        $kept = [];

        foreach ($fallback->only as $path) {
            if (Arr::has($payload, $path)) {
                Arr::set($kept, $path, Arr::get($payload, $path));
            }
        }

        if ($fallback->flag !== null) {
            $kept[$fallback->flag] = true;
        }

        return $kept;
    }

    public static function flush(): void
    {
        self::$bytes = null;
        self::$handler = null;
    }
}
