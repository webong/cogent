# Changelog

## Unreleased

### Added
- Composer surfaces `broadcasting`, `query-builder`, `api-docs` and `phpstan`: with `webong/composer-source-plugin`, an app can leave each of them out of `core` (see the README)
- API version migrations (`version.migrate` middleware): older clients send and receive their pinned version's shape while controllers use the current one. Each migration's `up()` upgrades the request and `down()` downgrades the response or webhook data through a `Payload` with `rename()`, `split()`, `combine()` and `map()`. See `docs/api-versioning.md`
- Composer surfaces `core` and `api-versioning`: with `webong/composer-source-plugin`, an app can install Cogent without the API version migrations (see the README)
- `#[Snapshot]`: render a queued broadcast's payload at dispatch with `BroadcastsResources` + `SerializesPreparedModels`; the worker runs no query
- `#[BroadcastFallback(only: [...])]` on an event or model: send a smaller payload (with `truncated: true`) instead of failing when it is over `Cogent::limitBroadcasts()`
- `#[RenderAs(user: 'path')]`: choose the user a broadcast payload renders as; with `Cogent::guardResources()` on, reading the user in a broadcast without it throws `UserReadWhileBroadcastingException`
- `Cogent::assertBroadcastPayload()`: render faked broadcasts the way they are sent (serialization round trip for queued events, render guard on, size checked)
- `Cogent::coalesceBroadcasts()`: hold model broadcasts until the request, command or queue job ends and send each model event once with its latest state
- `#[ForgetsCache]` and `#[WarmsCache]` event attributes, plus `Cogent::forgetOn()` / `Cogent::warmOn()` closures: forget cached output or re-render a route through the HTTP kernel when an event is dispatched, conditionally on the event payload (`when:` names an event method; closures may return `[]`/`null` to skip)
- `#[RememberResponse(afterResponse: true)]` and the `after_response` surface config: store a miss after the response is sent, via `defer()`
- `SurfaceCache::get()`, `put()` and `skipped()` for reading and storing separately; `remember()` is built on them
- `#[RememberResponse]` replays the cached status code and headers on a hit

### Fixed
- A save that changes nothing (an update with identical values) no longer forgets output cache entries that rendered the model; only real changes, creates and deletes do
- `remember.response` threw `Method Route::action does not exist` on every routed request; it now reads the action with `getActionName()`
- `#[RememberResponse]` no longer caches error (non-2xx), streamed or file responses
- Saving or deleting a model now forgets `#[RememberResponse]` entries tagged with it; they lived in a separate index that `OutputCache::forget()` never reached
- `CogentCacheInvalidator::invalidateTags()` and the preset `invalidate*()` methods now reach `#[RememberResponse]` entries, and the presets go through the tag index instead of store tags the entries were never written with

### Changed
- **Broadcast payloads render as a guest with a blank request by default** (no query string, no user), instead of with the dispatching request. Resources reading `$request->user()` or `?include=` in broadcasts need `#[RenderAs]`
- Broadcast size is measured in bytes; it was measured in characters, undercounting multibyte payloads
- `SnapshotsBroadcasts` is deprecated: it is now `BroadcastsResources` + `SerializesPreparedModels` with `#[Snapshot]`
- `CogentCacheInvalidator`'s constructor no longer takes the cache repository; it is resolved from the container as before
- `OutputCache::remember()` accepts `array $tags = []`: caller-defined surface/domain tags are merged (tenant-scoped) into the entry's fallback index, so `CogentCacheInvalidator::invalidateTags()` with a surface or domain tag forgets matching output entries, including `models: []` entries (#30)
- Cache lifecycle events dispatched from `SurfaceCache` (and forwarded through `OutputCache`): `CacheHit`, `CacheMiss`, `CacheStored`, `CacheSkipped`, `TagsInvalidated` (#27)
- `SurfaceCache::remember()` and `rememberUsing()` accept a `shouldCache` closure, evaluated after the callback and before storing, so callers can skip caching output that depends on state computed during rendering (#21)
- `OutputCache::remember()` accepts a `$shouldCache` closure and forwards it to `SurfaceCache` (#21)
- `Remember` attribute accepts a `when` closure; `PreparesResources::remember()` accepts a `when` argument; `resolve()` skips caching when `when` returns false (#15)
- `RememberResponse` attribute accepts `ttl` as `int|Closure(Request): int|null`; the middleware resolves the closure per request and treats `ttl <= 0` as "do not cache" (#18)
- `Counts` attribute accepts per-relation config: `#[Counts(['comments' => ['cap' => 100, 'truncated' => 'counts_truncated']])]`, applied through `batchAggregateCount()` (#20)
- `ResourcePlan::counts()` is now `array<string, array{cap?: int, truncated?: string}>` instead of `list<string>` (#20)
- `EloquentBatchCounter::countUpToResult()` returns `['count' => int, 'truncated' => bool]`; `countUpTo(): int` kept as BC alias (#16)
- `EloquentBatchCounter::for()` accepts nullable `$parentKey` for plain ID lists (#22)
- `PlugsRelations::collectLoadedRelationModels()` handles `SupportCollection` relations in addition to `Model` and `EloquentCollection` (#17)
- `IncludesRelations::includeMissingMorph()` resolves each relation through `CachedRelationRegistry` and uses `loadMissingCached()` when cacheable, falling back to `loadMissing()` (#19)
- `CachedRelationResolver::resolve(Model $parent, Builder $query, array $localValues)` receives the parent model; `CachedRelationDefinition::resolve()` accepts a parent model; `resolverCallback()` supports 2-param (BC) and 3-param closures (#23)
- `BatchesRelations::batchAggregateCount()` parent-row mode builds a derived parent table and passes the parent table alias as the 2nd argument to constraints closures instead of `$qualifiedGroupBy` (#14)
- `SurfaceCache::remember()`, `rememberUsing()`, and `invalidateTags()` accept a `tenantId` to scope keys and tags by tenant for multi-tenant isolation (#26)
- `OutputCache::remember()` accepts `array|Closure $models` — a closure resolves models after the build, so paginated lists can pass the page's models once they are known (#25)
- `OutputCache::remember()` accepts `?string $tenantId` and forwards it to `SurfaceCache` (#26)
- `CogentCacheInvalidator::invalidateTags(array $tags, ?string $tenantId = null)` exposes arbitrary tag-based invalidation (#24)
- `CogentServiceProvider` binds a scoped `SurfaceCache` for cache invalidation (#24)

### Fixed
- The `cogent.store` setting is honoured: `OutputCache`, `SurfaceCache`, `CogentCacheInvalidator`, `RememberResponseMiddleware` and the `remember` response macro use that cache store (default store when unset). `CogentServiceProvider::cacheRepository()` resolves it, so an application can point Cogent at a store of its own, such as one that namespaces keys per tenant
- Parent-row counting (`EloquentBatchCounter::for($rows)` / `count(parents: $rows)` and `batchAggregateCount(parents: $rows)`) now cross-joins each parent's row as `batch_parents`, so constraints can read every row column, typed by `$casts`. Previously the alias was never in the query. `parentTableAlias` / `parentTableQuery` are deprecated and ignored (#29)
- Constraints closures always receive `(Builder, parentAlias, partition, scanLimit)`; closures with fewer parameters ignore the extras (#29)
- `batchAggregateCount()` passes `cap + 1` (not `cap`) as `scanLimit` to constraints closures, matching `fetchCappedCounts()` so truncation is correctly detected when a constraint applies `limit($scanLimit)` (#13)

## [v0.10.0] — 2026-11-30

### Added
- `#[WithResponse]` attribute — per-property HTTP response serialization control (`resource`, `wrap`, `with`, `appends`, `hidden`, `visible`), applied by `BroadcastsResources` and `SerializesPreparedModels`
- `EloquentBatchCounter::countUpTo()` — count a scoped query without scanning more than `cap` rows via a `LIMIT` subquery
- `EloquentBatchCounter::count()` capped mode — per-parentId `UNION ALL` of bounded subqueries (`LIMIT cap + 1`), so capped counting never scans more than `cap + 1` rows per parent
- `PlugsRelations::loaded(string $relation)` — collect already-loaded related models across the collection into a single deduplicated collection, walking nested relation paths
- `PlugsRelations::deduplicateLoadedRelation(string $relation)` — collapse duplicate already-loaded relation instances to a single canonical model instance
- `Collection::macro('toResourceCollection')` — build a preparing resource collection from any Eloquent collection
- `config/cogent.php` — configurable cache surfaces with domains, registry, and per-surface enabled/TTL
- `CogentCacheNameBuilder` — CRM-style cache key/tag construction (`cogent:{domain}:{surface}:...`)
- `CogentCacheInvalidator` — tag-based cache invalidation (user, post, comment, surface, domain)
- `RememberResponse` attribute — declarative controller response caching with `surface`, `domain`, `vary`, `shared`, `when`
- `remember.response` middleware — reads `#[RememberResponse]` and caches responses via `SurfaceCache`
- `$request->remember()` macro — controller-level input/output caching with build closure
- `response()->remember()` macro — cache already-built response content
- Unified `cogent:plans --format` command (table, json, openapi, asyncapi)
- `docs/` directory — user-facing documentation (index.md, caching.md)
- `Model::interpret()` / `Builder::interpret()` macro — model-first Cogent queries that read the resource's `#[Filterable]`, `#[Sortable]` and `#[Includable]` declarations
- `QueryBuilder::explainer()` — access the underlying query builder
- `Webong\\Cogent\\Contracts\\ParentCounts` — contract for per-parent aggregate counts (`get()`, `isTruncated()`), implemented by `BatchCountResult` with `countFor()` kept as a BC alias
- `BatchesRelations::batchAggregateCount()` — accepts parent rows (`$parents` + `$parentKey`), per-parent casts (`$casts`), and partition closures (`$partitionBy`); constraints closure supports `(Builder, string parentAlias, int|string partition, ?int scanLimit)` signature when counting against parent rows
- `EloquentBatchCounter::for()` — fluent API to configure parent rows, key column, casts, and partition before calling `count()`
- `applyBatchCountResult()` — typed against `ParentCounts` contract instead of concrete `BatchCountResult`, so application-specific count results can be applied to collections

### Changed
- `cogent:asyncapi` command merged into `cogent:plans --format=asyncapi`
- Removed `Cogent::query()` in favour of `Model::interpret()`; `Cogent::` is now settings-only
- Renamed `QueryBuilder::spatie()` to `explainer()`
- `RememberResponse` attribute now uses `surface`/`domain` instead of `ttl`/`shared` as primary config
- `#[Remember]` on resources now works alongside controller-level caching macros

### Fixed
- `cogent:plans --format=openapi` and `--format=asyncapi` require `dedoc/scramble` (documented)

## [1.0.0] — Initial release

See `ROADMAP.md` for the full feature history.
