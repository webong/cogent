<?php

declare(strict_types=1);

namespace Webong\Cogent\Http\Middleware;

use Closure;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Webong\Cogent\Attributes\RememberResponse;
use Webong\Cogent\Cache\CogentCacheNameBuilder;
use Webong\Cogent\Cache\SurfaceCache;

use function Illuminate\Support\defer;

/**
 * Reads #[RememberResponse] on controller methods and caches the response
 * using the CRM-style surface/domain/tag pattern.
 *
 * The cache key is built from the domain, surface, route-bound models, and
 * vary values (which can be request input keys or closures receiving the
 * request). Tags are used for automatic invalidation when models change.
 *
 * Runs after route model binding so bound models are available for the cache
 * key and tags.
 */
final class RememberResponseMiddleware
{
    /**
     * Request attribute that makes the middleware render and overwrite the
     * entry instead of reading it. Set by ResponseWarmer; request attributes
     * are server-side only, so clients cannot set it.
     */
    public const REFRESH = 'cogent.refresh';

    private const PAYLOAD_MARKER = '__cogent_response_v1';

    public function __construct(
        private readonly CacheRepository $cache,
        private readonly SurfaceCache $surface,
        private readonly CogentCacheNameBuilder $nameBuilder,
    ) {
    }

    public function handle(Request $request, Closure $next): SymfonyResponse
    {
        $route = $request->route();

        if ($route === null) {
            return $next($request);
        }

        $controller = $route->getActionName();

        if (! str_contains($controller, '@')) {
            return $next($request);
        }

        [$class, $method] = explode('@', $controller, 2);

        $attribute = null;

        try {
            $reflection = new \ReflectionMethod($class, $method);
            $attribute = $reflection->getAttributes(RememberResponse::class)[0] ?? null;
        } catch (\ReflectionException) {
            return $next($request);
        }

        if ($attribute === null) {
            return $next($request);
        }

        $config = $attribute->newInstance();

        // Conditional caching: skip if `when` returns false.
        if ($config->when !== null && ! ($config->when)($request)) {
            return $next($request);
        }

        // Auto-register domain/surface into the registry if not present.
        $this->ensureRegistryEntry($config->domain, $config->surface);

        // Check if this surface is enabled and get its TTL from config.
        $surfaces = config('cogent.surfaces', []);
        $surfaceConfig = $surfaces[$config->surface] ?? null;

        if (! $surfaceConfig || ! ($surfaceConfig['enabled'] ?? false)) {
            return $next($request);
        }

        // Resolve TTL: per-request closure takes precedence over surface config.
        if ($config->ttl instanceof Closure) {
            $ttl = (int) ($config->ttl)($request);
        } else {
            $ttl = (int) ($config->ttl ?? ($surfaceConfig['ttl'] ?? 60));
        }

        if ($ttl <= 0) {
            return $next($request);
        }

        // Vary values: request input keys or closures receiving the request.
        $varyValues = [];

        foreach ($config->vary as $vary) {
            if ($vary instanceof Closure) {
                $varyValues[get_class($vary)] = $vary($request);

                continue;
            }

            $varyValues[$vary] = $request->input($vary);
        }

        // If not shared, vary by the authenticated user.
        if (! $config->shared) {
            $user = $request->user();

            if ($user !== null) {
                $varyValues['user'] = $user->getAuthIdentifier();
            }
        }

        // Route-bound models from route model binding.
        $models = [];

        foreach ($route->parameters() as $parameter) {
            if ($parameter instanceof Model) {
                $models[] = $parameter;
            }
        }

        $modelSegments = [];

        foreach ($models as $model) {
            $modelSegments[$model::class] = $model->getKey();
        }

        $parameters = [
            'vary' => $varyValues,
            'models' => $modelSegments,
        ];

        $cacheKey = $this->nameBuilder->getKey(
            domain: $config->domain,
            surface: $config->surface,
            parameters: $parameters,
        );

        // Build tags for invalidation.
        $tags = [
            $this->nameBuilder->getSurfaceTag($config->surface),
        ];

        if (! $config->shared) {
            $user = $request->user();

            if ($user !== null) {
                $tags[] = $this->nameBuilder->getDomainTag('users', $user->getAuthIdentifier());
            }
        }

        // OutputCache-compatible tags so OutputCache::forget() can invalidate
        // entries stored by this middleware when models change.
        $watchPrefix = 'cogent:output:watch:';

        foreach ($models as $model) {
            $class = $model::class;
            $key = $model->getKey();

            // Surface-style tag: cogent:{domain}:{key}
            $tags[] = $this->nameBuilder->getDomainTag($config->domain, $key);

            // OutputCache-compatible tag: cogent:output:{class}:{key}
            $tags[] = 'cogent:output:' . $class . ':' . $key;

            // Persist watched columns so OutputCache::forget() can find them.
            $known = $this->cache->get($watchPrefix . $class, []);
            $known = is_array($known) ? $known : [];
            if (! isset($known['@key'])) {
                $known['@key'] = true;
                $this->cache->forever($watchPrefix . $class, $known);
            }
        }

        // A warming request (see ResponseWarmer) skips the read so it always
        // renders fresh output and overwrites the entry.
        $refresh = $request->attributes->getBoolean(self::REFRESH);

        if (! $refresh) {
            $cached = $this->surface->get($cacheKey, $tags, surface: $config->surface);

            if ($cached !== null) {
                return $this->restore($cached->value);
            }
        }

        $response = $next($request);

        if (! $this->cacheable($response)) {
            $this->surface->skipped($cacheKey, $tags, surface: $config->surface);

            return $response;
        }

        $payload = [
            self::PAYLOAD_MARKER => true,
            'status' => $response->getStatusCode(),
            'headers' => $this->storableHeaders($response),
            'content' => (string) $response->getContent(),
        ];

        $store = fn () => $this->surface->put($cacheKey, $tags, $ttl, $payload, surface: $config->surface);

        $afterResponse = $config->afterResponse ?? (bool) ($surfaceConfig['after_response'] ?? false);

        if ($afterResponse && ! $refresh) {
            defer($store);
        } else {
            $store();
        }

        return $response;
    }

    /**
     * Only successful, fully buffered responses are cached: errors must not be
     * served to later requests, and streamed or file responses have no content.
     */
    private function cacheable(SymfonyResponse $response): bool
    {
        return $response->isSuccessful()
            && ! $response instanceof StreamedResponse
            && ! $response instanceof BinaryFileResponse
            && $response->getContent() !== false;
    }

    /**
     * Headers worth replaying on a hit. Cookies belong to the request that set
     * them, and the date is regenerated for every response.
     *
     * @return array<string, list<string|null>>
     */
    private function storableHeaders(SymfonyResponse $response): array
    {
        $headers = $response->headers->all();

        unset($headers['set-cookie'], $headers['date']);

        return $headers;
    }

    private function restore(mixed $cached): SymfonyResponse
    {
        if (is_array($cached) && ($cached[self::PAYLOAD_MARKER] ?? false) === true) {
            /** @var array{status: int, headers: array<string, list<string|null>>, content: string} $cached */
            return new SymfonyResponse($cached['content'], $cached['status'], $cached['headers']);
        }

        // Entries stored before v0.15 hold only the body.
        return new SymfonyResponse(is_string($cached) ? $cached : '', 200, ['content-type' => 'application/json']);
    }

    /**
     * Ensure the domain/surface combination exists in the registry so
     * config lookups don't throw. This lets attributes declare new
     * domains/surfaces without manually editing config/cogent.php.
     */
    private function ensureRegistryEntry(string $domain, string $surface): void
    {
        $registry = config('cogent.registry', []);

        if (isset($registry[$domain]) && in_array($surface, $registry[$domain], true)) {
            return;
        }

        $registry[$domain] = array_values(array_unique([
            ...($registry[$domain] ?? []),
            $surface,
        ]));

        config(['cogent.registry' => $registry]);

        $domains = config('cogent.domains', []);

        if (! in_array($domain, $domains, true)) {
            config(['cogent.domains' => array_values(array_unique([...$domains, $domain]))]);
        }
    }
}
