# Changelog

## Unreleased

### Added
- `SurfaceCache::remember()` and `rememberUsing()` accept a `shouldCache` closure, evaluated after the callback and before storing, so callers can skip caching output that depends on state computed during rendering (#21)

### Fixed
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
- `CogentQueryBuilder::explainer()` — access the underlying query builder
- `Webong\\Cogent\\Contracts\\ParentCounts` — contract for per-parent aggregate counts (`get()`, `isTruncated()`), implemented by `BatchCountResult` with `countFor()` kept as a BC alias
- `BatchesRelations::batchAggregateCount()` — accepts parent rows (`$parents` + `$parentKey`), per-parent casts (`$casts`), and partition closures (`$partitionBy`); constraints closure supports `(Builder, string parentAlias, int|string partition, ?int scanLimit)` signature when counting against parent rows
- `EloquentBatchCounter::for()` — fluent API to configure parent rows, key column, casts, and partition before calling `count()`
- `applyBatchCountResult()` — typed against `ParentCounts` contract instead of concrete `BatchCountResult`, so application-specific count results can be applied to collections

### Changed
- `cogent:asyncapi` command merged into `cogent:plans --format=asyncapi`
- Removed `Cogent::query()` in favour of `Model::interpret()`; `Cogent::` is now settings-only
- Renamed `CogentQueryBuilder::spatie()` to `explainer()`
- `RememberResponse` attribute now uses `surface`/`domain` instead of `ttl`/`shared` as primary config
- `#[Remember]` on resources now works alongside controller-level caching macros

### Fixed
- `cogent:plans --format=openapi` and `--format=asyncapi` require `dedoc/scramble` (documented)

## [1.0.0] — Initial release

See `ROADMAP.md` for the full feature history.
