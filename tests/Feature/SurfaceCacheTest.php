<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Webong\Cogent\Cache\CacheKeyBuilder;
use Webong\Cogent\Cache\SurfaceCache;
use Webong\Cogent\Events\CogentCacheHit;
use Webong\Cogent\Events\CogentCacheMiss;
use Webong\Cogent\Events\CogentCacheSkipped;
use Webong\Cogent\Events\CogentCacheStored;
use Webong\Cogent\Events\CogentTagsInvalidated;

it('preserves zero and empty key segments', function (array $segments, string $expected): void {
    expect((new CacheKeyBuilder)->build('reports', 'exports', 'list', [], $segments))
        ->toBe($expected);
})->with([
    'named zero' => [['user' => 0], 'reports:user:0:exports:list'],
    'positional zero' => [['0'], 'reports:0:exports:list'],
    'empty value' => [['search' => ''], 'reports:search::exports:list'],
]);

it('reads and writes a custom payload format', function (bool $taggable): void {
    $repository = new class (new ArrayStore) extends Repository {
        public bool $taggable = true;

        public function supportsTags(): bool
        {
            return $this->taggable;
        }
    };
    $repository->taggable = $taggable;
    $storage = $taggable ? $repository->tags(['reports']) : $repository;
    $storage->put('legacy', ['__reports_payload_v1' => true, 'value' => null], 60);
    $cache = new SurfaceCache($repository, payloadMarker: '__reports_payload_v1');

    $result = $cache->remember('legacy', ['reports'], 60, fn (): string => 'unexpected');
    $cache->remember('fresh', ['reports'], 60, fn (): string => 'report');

    expect($result->hit)->toBeTrue()
        ->and($result->value)->toBeNull()
        ->and($storage->get('fresh'))->toBe(['__reports_payload_v1' => true, 'value' => 'report']);
})->with(['tagged' => true, 'tagless' => false]);

it('uses custom fallback index and lock prefixes', function (): void {
    $indexKey = 'reports:index:'.sha1('reports');
    $store = Mockery::mock(ArrayStore::class)->makePartial();
    $store->shouldReceive('lock')
        ->once()
        ->with('reports:index-lock:'.sha1($indexKey), 360)
        ->passthru();
    $repository = new class ($store) extends Repository {
        public function supportsTags(): bool
        {
            return false;
        }
    };
    $cache = new SurfaceCache($repository, indexPrefix: 'reports:index:', lockPrefix: 'reports:index-lock:');
    $cache->remember('report', ['reports'], 60, fn (): string => 'payload');

    expect($repository->get($indexKey))->toBe(['report'])
        ->and($repository->get('report'))->toBe(['__cogent_surface_cache_payload_v1' => true, 'value' => 'payload']);

    $cache->invalidateTags(['reports']);

    expect($repository->get('report'))->toBeNull()
        ->and($repository->get($indexKey))->toBeNull();
});

it('reuses a surface payload for the same cache key', function (): void {
    $cache = new SurfaceCache(Cache::store());
    $callbacks = 0;

    $first = $cache->remember('inbox:conversations:list', ['inbox:surface:list'], 60, function () use (&$callbacks): array {
        $callbacks++;

        return ['version' => 1];
    });
    $second = $cache->remember('inbox:conversations:list', ['inbox:surface:list'], 60, function () use (&$callbacks): array {
        $callbacks++;

        return ['version' => 2];
    });

    expect($first->value)->toBe(['version' => 1])
        ->and($first->hit)->toBeFalse()
        ->and($second->value)->toBe(['version' => 1])
        ->and($second->hit)->toBeTrue()
        ->and($callbacks)->toBe(1);
});

it('treats a cached null payload as a hit', function (): void {
    $cache = new SurfaceCache(Cache::store());
    $callbacks = 0;

    $cache->remember('inbox:conversations:empty', ['inbox:surface:list'], 60, function () use (&$callbacks): null {
        $callbacks++;

        return null;
    });
    $result = $cache->remember('inbox:conversations:empty', ['inbox:surface:list'], 60, function () use (&$callbacks): string {
        $callbacks++;

        return 'should not run';
    });

    expect($result->value)->toBeNull()
        ->and($result->hit)->toBeTrue()
        ->and($callbacks)->toBe(1);
});

it('invalidates every payload assigned to a tag', function (): void {
    $cache = new SurfaceCache(Cache::store());
    $callbacks = 0;

    $cache->remember('inbox:conversations:one', ['inbox:conversation:1'], 60, function () use (&$callbacks): array {
        $callbacks++;

        return ['version' => 1];
    });
    $cache->remember('inbox:conversations:two', ['inbox:conversation:1'], 60, function () use (&$callbacks): array {
        $callbacks++;

        return ['version' => 1];
    });
    $cache->invalidateTags(['inbox:conversation:1']);

    $first = $cache->remember('inbox:conversations:one', ['inbox:conversation:1'], 60, function () use (&$callbacks): array {
        $callbacks++;

        return ['version' => 2];
    });
    $second = $cache->remember('inbox:conversations:two', ['inbox:conversation:1'], 60, function () use (&$callbacks): array {
        $callbacks++;

        return ['version' => 2];
    });

    expect($first->value)->toBe(['version' => 2])
        ->and($second->value)->toBe(['version' => 2])
        ->and($callbacks)->toBe(4);
});

it('builds stable keys for equivalent parameters', function (): void {
    $keys = new CacheKeyBuilder;

    $first = $keys->build('inbox', 'conversations', 'list', [
        'filters' => ['status' => 'open', 'teams' => [3, 1]],
        'page' => 1,
    ], ['user' => 7]);
    $second = $keys->build('inbox', 'conversations', 'list', [
        'page' => 1,
        'filters' => ['teams' => [1, 3], 'status' => 'open'],
    ], ['user' => 7]);

    expect($first)->toBe($second)
        ->and($first)->toStartWith('inbox:user:7:conversations:list:');
});

it('remembers a value with tags known only once it is built', function (): void {
    $cache = new SurfaceCache(Cache::store(), useStoreTags: false);
    $callbacks = 0;

    $build = function () use (&$callbacks): array {
        $callbacks++;

        return [['version' => $callbacks], ['post:1', 'user:1']];
    };

    $first = $cache->rememberUsing('posts:list', 60, $build);
    $second = $cache->rememberUsing('posts:list', 60, $build);

    $cache->invalidateTags(['user:1']);

    $third = $cache->rememberUsing('posts:list', 60, $build);

    expect($first->hit)->toBeFalse()
        ->and($second->hit)->toBeTrue()
        ->and($second->value)->toBe(['version' => 1])
        ->and($third->hit)->toBeFalse()
        ->and($third->value)->toBe(['version' => 2]);
});

it('keeps tags in the fallback index on a store that supports tags when told to', function (): void {
    $repository = new class (new ArrayStore) extends Repository {
        public function supportsTags(): bool
        {
            return true;
        }
    };
    $cache = new SurfaceCache($repository, useStoreTags: false);

    $cache->remember('report', ['reports'], 60, fn (): string => 'payload');
    $cache->invalidateTags(['reports']);

    expect($repository->get('report'))->toBeNull();
});

it('refuses tags known only after building on a cache that uses store tags', function (): void {
    (new SurfaceCache(Cache::store()))->rememberUsing('report', 60, fn (): array => ['payload', []]);
})->throws(LogicException::class);

it('skips storing the payload when the cache guard declines', function (bool $taggable): void {
    $repository = new class (new ArrayStore) extends Repository {
        public bool $taggable = true;

        public function supportsTags(): bool
        {
            return $this->taggable;
        }
    };
    $repository->taggable = $taggable;
    $cache = new SurfaceCache($repository);
    $callbacks = 0;
    $allowed = false;

    $first = $cache->remember('report', ['reports'], 60, function () use (&$callbacks): string {
        $callbacks++;

        return 'first';
    }, function () use (&$allowed): bool {
        return $allowed;
    });

    $allowed = true;
    $second = $cache->remember('report', ['reports'], 60, function () use (&$callbacks): string {
        $callbacks++;

        return 'second';
    }, fn (): bool => $allowed);

    $third = $cache->remember('report', ['reports'], 60, function () use (&$callbacks): string {
        $callbacks++;

        return 'third';
    });

    expect($first->hit)->toBeFalse()
        ->and($first->value)->toBe('first')
        ->and($second->hit)->toBeFalse()
        ->and($second->value)->toBe('second')
        ->and($third->hit)->toBeTrue()
        ->and($third->value)->toBe('second')
        ->and($callbacks)->toBe(2);
})->with(['tagged' => true, 'tagless' => false]);

it('skips storing a value with late tags when the cache guard declines', function (): void {
    $cache = new SurfaceCache(Cache::store(), useStoreTags: false);
    $callbacks = 0;
    $allowed = false;

    $build = function () use (&$callbacks): array {
        $callbacks++;

        return [['version' => $callbacks], ['report:1']];
    };

    $cache->rememberUsing('report:late', 60, $build, function () use (&$allowed): bool {
        return $allowed;
    });
    $allowed = true;
    $second = $cache->rememberUsing('report:late', 60, $build, fn (): bool => $allowed);

    expect($second->hit)->toBeFalse()
        ->and($second->value)->toBe(['version' => 2])
        ->and($callbacks)->toBe(2);
});

it('scopes keys and tags by tenant when remembering', function (bool $taggable): void {
    $repository = new class (new ArrayStore) extends Repository {
        public bool $taggable = true;

        public function supportsTags(): bool
        {
            return $this->taggable;
        }
    };
    $repository->taggable = $taggable;
    $cache = new SurfaceCache($repository);

    $callbacks = 0;

    $tenantA = $cache->remember('report', ['reports'], 60, function () use (&$callbacks): string {
        $callbacks++;

        return 'tenant-a';
    }, null, 'tenant-1');

    $tenantB = $cache->remember('report', ['reports'], 60, function () use (&$callbacks): string {
        $callbacks++;

        return 'tenant-b';
    }, null, 'tenant-2');

    $tenantAAgain = $cache->remember('report', ['reports'], 60, function () use (&$callbacks): string {
        $callbacks++;

        return 'should-not-run';
    }, null, 'tenant-1');

    expect($tenantA->hit)->toBeFalse()
        ->and($tenantA->value)->toBe('tenant-a')
        ->and($tenantB->hit)->toBeFalse()
        ->and($tenantB->value)->toBe('tenant-b')
        ->and($tenantAAgain->hit)->toBeTrue()
        ->and($tenantAAgain->value)->toBe('tenant-a')
        ->and($callbacks)->toBe(2);
})->with(['tagged' => true, 'tagless' => false]);

it('scopes keys and tags by tenant when remembering with late tags', function (): void {
    $cache = new SurfaceCache(Cache::store(), useStoreTags: false);
    $callbacks = 0;

    $tenantA = $cache->rememberUsing('report:late', 60, function () use (&$callbacks): array {
        $callbacks++;

        return [['version' => 'a'], ['report:1']];
    }, null, 'tenant-1');

    $tenantB = $cache->rememberUsing('report:late', 60, function () use (&$callbacks): array {
        $callbacks++;

        return [['version' => 'b'], ['report:1']];
    }, null, 'tenant-2');

    $tenantAAgain = $cache->rememberUsing('report:late', 60, function () use (&$callbacks): array {
        $callbacks++;

        return [['version' => 'should-not-run'], ['report:1']];
    }, null, 'tenant-1');

    expect($tenantA->hit)->toBeFalse()
        ->and($tenantA->value)->toBe(['version' => 'a'])
        ->and($tenantB->hit)->toBeFalse()
        ->and($tenantB->value)->toBe(['version' => 'b'])
        ->and($tenantAAgain->hit)->toBeTrue()
        ->and($tenantAAgain->value)->toBe(['version' => 'a'])
        ->and($callbacks)->toBe(2);
});

it('invalidates tenant-scoped tags', function (): void {
    $cache = new SurfaceCache(Cache::store(), useStoreTags: false);
    $callbacks = 0;

    $cache->remember('report', ['reports'], 60, function () use (&$callbacks): string {
        $callbacks++;

        return 'value';
    }, null, 'tenant-1');

    $cache->invalidateTags(['reports'], 'tenant-1');

    $second = $cache->remember('report', ['reports'], 60, function () use (&$callbacks): string {
        $callbacks++;

        return 'new-value';
    }, null, 'tenant-1');

    expect($second->hit)->toBeFalse()
        ->and($second->value)->toBe('new-value')
        ->and($callbacks)->toBe(2);
});

it('dispatches CogentCacheHit when a cached entry is found', function (): void {
    Event::fake();

    $cache = new SurfaceCache(Cache::store());
    $cache->remember('report', ['reports'], 60, fn (): string => 'value');
    $cache->remember('report', ['reports'], 60, fn (): string => 'should-not-run');

    Event::assertDispatched(CogentCacheHit::class, fn (CogentCacheHit $e): bool => $e->key === 'report');
    Event::assertDispatched(CogentCacheMiss::class, fn (CogentCacheMiss $e): bool => $e->key === 'report');
});

it('dispatches CogentCacheMiss when a cached entry is not found', function (): void {
    Event::fake();

    $cache = new SurfaceCache(Cache::store());
    $cache->remember('report', ['reports'], 60, fn (): string => 'value');

    Event::assertDispatched(CogentCacheMiss::class, fn (CogentCacheMiss $e): bool => $e->key === 'report');
    Event::assertDispatched(CogentCacheStored::class, fn (CogentCacheStored $e): bool => $e->key === 'report');
});

it('dispatches CogentCacheStored after a value is written', function (): void {
    Event::fake();

    $cache = new SurfaceCache(Cache::store());
    $cache->remember('report', ['reports'], 60, fn (): string => 'value');

    Event::assertDispatched(CogentCacheStored::class, function (CogentCacheStored $e): bool {
        return $e->key === 'report' && $e->ttl === 60;
    });
});

it('dispatches CogentCacheSkipped when shouldCache declines', function (): void {
    Event::fake();

    $cache = new SurfaceCache(Cache::store());
    $cache->remember('report', ['reports'], 60, fn (): string => 'value', fn (): bool => false);

    Event::assertDispatched(CogentCacheSkipped::class, fn (CogentCacheSkipped $e): bool => $e->key === 'report');
    Event::assertNotDispatched(CogentCacheStored::class);
});

it('dispatches CogentTagsInvalidated after invalidateTags', function (): void {
    Event::fake();

    $cache = new SurfaceCache(Cache::store(), useStoreTags: false);
    $cache->invalidateTags(['reports', 'users:1']);

    Event::assertDispatched(CogentTagsInvalidated::class, function (CogentTagsInvalidated $e): bool {
        return $e->tags === ['reports', 'users:1'];
    });
});

it('dispatches tenant-scoped events when tenantId is provided', function (): void {
    Event::fake();

    $cache = new SurfaceCache(Cache::store(), useStoreTags: false);
    $cache->remember('report', ['reports'], 60, fn (): string => 'value', null, 'tenant-1');
    $cache->remember('report', ['reports'], 60, fn (): string => 'should-not-run', null, 'tenant-1');
    $cache->invalidateTags(['reports'], 'tenant-1');

    Event::assertDispatched(CogentCacheStored::class, fn (CogentCacheStored $e): bool => $e->tenantId === 'tenant-1');
    Event::assertDispatched(CogentCacheHit::class, fn (CogentCacheHit $e): bool => $e->tenantId === 'tenant-1');
    Event::assertDispatched(CogentTagsInvalidated::class, fn (CogentTagsInvalidated $e): bool => $e->tenantId === 'tenant-1');
});
