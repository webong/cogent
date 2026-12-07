<?php

declare(strict_types=1);

namespace Webong\Cogent\Cache;

use BackedEnum;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Webong\Cogent\Attributes\ForgetsCache;
use Webong\Cogent\Attributes\WarmsCache;

/**
 * Listens to every dispatched event and forgets or warms cached output for the
 * ones that declare #[ForgetsCache] / #[WarmsCache] or were registered through
 * Cogent::forgetOn() / Cogent::warmOn(). Forgetting always runs before warming.
 */
final class CacheEventListener
{
    public function __construct(
        private readonly Container $container,
    ) {
    }

    /**
     * @param  array<int, mixed>  $payload
     */
    public function handle(string $eventName, array $payload): void
    {
        $event = $payload[0] ?? null;

        if (! is_object($event)) {
            return;
        }

        $attributes = CacheEvents::attributesFor($event);
        $forgets = CacheEvents::forgetsFor($event);
        $warms = CacheEvents::warmsFor($event);

        if ($attributes['forgets'] === [] && $attributes['warms'] === [] && $forgets === [] && $warms === []) {
            return;
        }

        foreach ($attributes['forgets'] as $attribute) {
            if ($this->passes($event, $attribute->when)) {
                $this->forget($this->tagsFor($event, $attribute), $this->tenantFor($event, $attribute->tenant));
            }
        }

        foreach ($forgets as $forget) {
            $tenant = $forget['tenant'] === null ? null : ($forget['tenant'])($event);

            $this->forget($this->strings(($forget['tags'])($event)), $tenant === null ? null : (string) $tenant);
        }

        foreach ($attributes['warms'] as $attribute) {
            if (! $this->passes($event, $attribute->when)) {
                continue;
            }

            $as = $attribute->as === null ? null : data_get($event, $attribute->as);

            $this->warmer()->warm(
                [$this->urlFor($event, $attribute)],
                $as instanceof Authenticatable ? $as : null,
                $attribute->afterResponse,
            );
        }

        foreach ($warms as $warm) {
            $requests = ($warm['requests'])($event);
            $as = $warm['as'] === null ? null : ($warm['as'])($event);

            $this->warmer()->warm(
                array_values(array_filter(
                    is_array($requests) ? $requests : [$requests],
                    static fn (mixed $request): bool => is_string($request) || $request instanceof Request,
                )),
                $as instanceof Authenticatable ? $as : null,
                $warm['afterResponse'],
            );
        }
    }

    /**
     * @param  list<string>  $tags
     */
    private function forget(array $tags, ?string $tenantId): void
    {
        if ($tags !== []) {
            $this->container->make(CogentCacheInvalidator::class)->invalidateTags($tags, $tenantId);
        }
    }

    private function warmer(): ResponseWarmer
    {
        return $this->container->make(ResponseWarmer::class);
    }

    private function passes(object $event, ?string $when): bool
    {
        if ($when === null) {
            return true;
        }

        if (! method_exists($event, $when)) {
            throw new InvalidArgumentException(sprintf('The cache condition [%s] is not a method on [%s].', $when, $event::class));
        }

        return (bool) $event->{$when}();
    }

    /**
     * @return list<string>
     */
    private function tagsFor(object $event, ForgetsCache $attribute): array
    {
        $names = $this->container->make(CogentCacheNameBuilder::class);
        $tags = array_map($names->getSurfaceTag(...), $attribute->surfaces);

        if ($attribute->domain !== null) {
            if ($attribute->key === null) {
                throw new InvalidArgumentException(sprintf('#[ForgetsCache] on [%s] needs a key path to forget domain [%s].', $event::class, $attribute->domain));
            }

            $keys = data_get($event, $attribute->key);

            foreach (is_iterable($keys) ? $keys : [$keys] as $key) {
                $key = $this->scalar($key);

                if ($key !== null) {
                    $tags[] = $names->getDomainTag($attribute->domain, $key);
                }
            }
        }

        foreach ($attribute->tags as $template) {
            $missing = false;

            $tag = (string) preg_replace_callback('/\{([^{}]+)\}/', function (array $match) use ($event, &$missing): string {
                $value = $this->scalar(data_get($event, $match[1]));
                $missing = $missing || $value === null;

                return (string) $value;
            }, $template);

            // A placeholder the event cannot fill would forget the wrong tag.
            if (! $missing) {
                $tags[] = $tag;
            }
        }

        return array_values(array_unique($tags));
    }

    private function tenantFor(object $event, ?string $path): ?string
    {
        if ($path === null) {
            return null;
        }

        $tenant = $this->scalar(data_get($event, $path));

        return $tenant === null ? null : (string) $tenant;
    }

    private function urlFor(object $event, WarmsCache $attribute): string
    {
        $parameters = [];

        foreach ([...$attribute->parameters, ...$attribute->query] as $name => $path) {
            $parameters[$name] = data_get($event, $path);
        }

        return $this->container->make(UrlGenerator::class)->route($attribute->route, $parameters);
    }

    private function scalar(mixed $value): string|int|null
    {
        $value = match (true) {
            $value instanceof Model => $value->getKey(),
            $value instanceof BackedEnum => $value->value,
            default => $value,
        };

        return is_string($value) || is_int($value) ? $value : null;
    }

    /**
     * @return list<string>
     */
    private function strings(mixed $tags): array
    {
        return array_values(array_filter(
            is_array($tags) ? $tags : [$tags],
            static fn (mixed $tag): bool => is_string($tag) && $tag !== '',
        ));
    }
}
