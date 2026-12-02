<?php

declare(strict_types=1);

namespace Webong\Cogent\Support;

use Closure;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;

final class EloquentBatchCounter
{
    /**
     * @var list<array-key>|null
     */
    private ?array $forParents = null;

    private ?string $forParentKey = null;

    /**
     * @var array<string, string>
     */
    private array $forCasts = [];

    private ?Closure $forPartitionBy = null;

    /**
     * Configure the counter with parent rows (or IDs) for a fluent count call.
     *
     * ```php
     * $counter->for(
     *     $parents,                 // IDs, or one row per parent
     *     'conversation_id',        // key column inside each row (nullable for plain ID lists)
     *     casts: ['conversation_id' => 'ulid'],
     *     partitionBy: fn (array $parent): string =>
     *         $parent['last_viewed_message_id'] === null ? 'unanchored' : 'anchored',
     * )->count(...);
     * ```
     *
     * The configured state is consumed by the next `count()` call and then
     * cleared, so a `for()->count()` chain is self-contained.
     *
     * @param  list<array>|list<int|string>  $parents
     * @param  array<string, string>  $casts
     * @return $this
     */
    public function for(
        array $parents,
        ?string $parentKey = null,
        array $casts = [],
        ?Closure $partitionBy = null,
    ): self {
        $counter = new self;
        $counter->forParents = $parents;
        $counter->forParentKey = $parentKey;
        $counter->forCasts = $casts;
        $counter->forPartitionBy = $partitionBy;

        return $counter;
    }

    /**
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @param  list<int|string>  $parentIds
     * @param  (Closure(Builder<TModel>): (Builder<TModel>|void))|(Closure(Builder<TModel>, string, int|string, ?int): (Builder<TModel>|void))|null  $constraints
     * @param  array<string, string>  $casts
     * @param  string|null  $parentTableAlias  Alias for the derived parent table when using joinLateral (issue #14).
     * @param  Builder|null  $parentTableQuery  Query producing the derived parent table rows.
     */
    public function count(
        Builder $query,
        string $groupBy,
        array $parentIds = [],
        ?int $cap = 100,
        ?Closure $constraints = null,
        ?string $cacheKey = null,
        int|DateTimeInterface|null $ttl = null,
        ?string $cacheContext = null,
        // Parent-row / cast / partition support (issue #12)
        ?array $parents = null,
        ?string $parentKey = null,
        array $casts = [],
        ?Closure $partitionBy = null,
        // Derived parent table support (issue #14)
        ?string $parentTableAlias = null,
        ?Builder $parentTableQuery = null,
    ): BatchCountResult {
        if ($cap !== null && $cap < 0) {
            throw new InvalidArgumentException('$countCap must be null or a non-negative integer.');
        }

        // scanLimit is what the counter actually scans per parent (cap + 1 for
        // capped counts), forwarded to constraints closures so they can set
        // their own row bound to match. null / PHP_INT_MAX pass through.
        $scanLimit = $cap === null ? null : ($cap === PHP_INT_MAX ? PHP_INT_MAX : $cap + 1);

        // Resolve parent keys from $parents (rows or IDs) when no explicit
        // $parentIds are given, falling back to for() state.
        if ($parentIds === [] && $parents === null && $this->forParents !== null) {
            $parents = $this->forParents;
            $parentKey ??= $this->forParentKey;
            $casts = $this->forCasts;
            $partitionBy ??= $this->forPartitionBy;
        }

        if ($parentIds === [] && $parents !== null) {
            $resolved = [];
            foreach ($parents as $parent) {
                $rawKey = is_array($parent) ? ($parent[$parentKey ?? $groupBy] ?? null) : $parent;
                $cast = $casts[$parentKey ?? $groupBy] ?? null;
                $resolved[] = $this->castParentKey($rawKey, $cast);
            }
            $parentIds = array_values(array_unique(array_filter($resolved, fn ($key) => $key !== null), SORT_REGULAR));

            // Consume for() state so it does not leak to the next count() call.
            $this->forParents = null;
            $this->forParentKey = '';
            $this->forCasts = [];
            $this->forPartitionBy = null;
        }

        if ($parentIds === []) {
            return BatchCountResult::empty();
        }

        // Partition support: run one count query per partition so each
        // constraints closure receives the correct partition value.
        if ($partitionBy !== null && $parents !== null) {
            return $this->countByPartition(
                $query,
                $groupBy,
                $parents,
                $parentKey,
                $casts,
                $partitionBy,
                $cap,
                $scanLimit,
                $constraints,
                $cacheKey,
                $ttl,
                $cacheContext,
            );
        }

        // Derived parent table support: joinLateral against parent rows so
        // constraints can reference per-parent columns (issue #14).
        if ($parentTableAlias !== null && $parentTableQuery !== null && $parents !== null) {
            return $this->countWithParentTable(
                $query,
                $groupBy,
                $parents,
                $parentKey,
                $casts,
                $partitionBy,
                $cap,
                $scanLimit,
                $constraints,
                $cacheKey,
                $ttl,
                $cacheContext,
                $parentTableAlias,
                $parentTableQuery,
            );
        }

        $query = clone $query;
        $query->whereIn($groupBy, array_values(array_unique($parentIds, SORT_REGULAR)));

        $query = $this->applyConstraints($query, $constraints, qualifiedGroupBy: $groupBy, partition: '', scanLimit: $scanLimit);

        if ($cacheKey !== null && $ttl !== null) {
            $identity = [
                'sql' => $query->toSql(),
                'bindings' => $query->getBindings(),
                'group_by' => $groupBy,
                'parent_ids' => $parentIds,
                'cap' => $cap,
                'context' => $cacheContext,
            ];
            $cacheKey = 'cogent:batch-aggregate:'.$cacheKey.':'.hash('sha256', serialize($identity));

            /** @var BatchCountResult $result */
            $result = Cache::remember($cacheKey, $ttl, fn (): BatchCountResult => $this->fetchCounts($query, $groupBy, $cap, $parentIds));

            return $result;
        }

        return $this->fetchCounts($query, $groupBy, $cap, $parentIds);
    }

    /**
     * Apply a constraints closure, supporting both the single-argument
     * `(Builder): void` signature and the four-argument
     * `(Builder, string parentAlias, int|string partition, ?int scanLimit)`
     * signature used when counting against parent rows.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    private function applyConstraints(
        Builder $query,
        ?Closure $constraints,
        string $qualifiedGroupBy,
        string|int $partition = '',
        ?int $scanLimit = null,
    ): Builder {
        if ($constraints === null) {
            return $query;
        }

        $reflection = new \ReflectionFunction($constraints);
        $paramCount = $reflection->getNumberOfParameters();

        if ($paramCount >= 4) {
            $constrained = $constraints($query, $qualifiedGroupBy, $partition, $scanLimit);
        } else {
            $constrained = $constraints($query);
        }

        return $constrained instanceof Builder ? $constrained : $query;
    }

    /**
     * Count a scoped query without scanning more than `cap` rows, using a
     * `LIMIT` subquery. Useful for badge counts where you only need to know
     * whether a total is over `N`.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     */
    public function countUpTo(Builder $query, int $cap = 100): int
    {
        return $this->countUpToResult($query, $cap)['count'];
    }

    /**
     * Count a scoped query without scanning more than `cap + 1` rows, and
     * report whether the real count exceeded the cap.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @return array{count: int, truncated: bool}
     */
    public function countUpToResult(Builder $query, int $cap = 100): array
    {
        if ($cap < 0) {
            throw new InvalidArgumentException('$countCap must be null or a non-negative integer.');
        }

        if ($cap === 0) {
            return ['count' => 0, 'truncated' => false];
        }

        $boundedRows = (clone $query)->reorder()->selectRaw('1')->limit($cap + 1);

        $count = (int) $query->getModel()->getConnection()->query()
            ->fromSub($boundedRows->toBase(), 'capped_rows')
            ->count();

        return [
            'count' => min($count, $cap),
            'truncated' => $count > $cap,
        ];
    }

    /**
     * @param  Builder  $query
     * @param  list<int|string>  $parentIds
     */
    private function fetchCounts(Builder $query, string $groupBy, ?int $cap, array $parentIds): BatchCountResult
    {
        if ($cap !== null) {
            return $this->fetchCappedCounts($query, $groupBy, $cap, $parentIds);
        }

        $rows = $query
            ->reorder()
            ->groupBy($groupBy)
            ->selectRaw("{$groupBy} as batch_parent_id, COUNT(*) as aggregate")
            ->get();

        /** @var Collection<int|string, int> $counts */
        $counts = new Collection;
        /** @var Collection<int|string, bool> $truncated */
        $truncated = new Collection;

        foreach ($rows as $row) {
            $key = (string) $row->getAttribute('batch_parent_id');
            $aggregate = (int) $row->getAttribute('aggregate');
            $counts[$key] = $aggregate;
            $truncated[$key] = false;
        }

        return new BatchCountResult($counts, $truncated);
    }

    /**
     * Run one bounded subquery per parent (`LIMIT cap + 1`) combined with
     * `UNION ALL`, so capped counting never scans more than `cap + 1` rows
     * per parent.
     *
     * @param  Builder  $query
     * @param  list<int|string>  $parentIds
     */
    private function fetchCappedCounts(Builder $query, string $groupBy, int $cap, array $parentIds): BatchCountResult
    {
        $connection = $query->getModel()->getConnection();

        $batch = null;

        foreach ($parentIds as $parentId) {
            // A fresh builder per parent keeps the union branches independent;
            // reusing one builder would add it to its own unions.
            $builder = $connection->query();

            $boundedRows = (clone $query)
                ->reorder()
                ->where($groupBy, $parentId)
                ->selectRaw('1')
                ->limit($cap + 1);

            $count = $builder
                ->fromSub($boundedRows->toBase(), 'capped_rows')
                ->selectRaw('CAST(? AS TEXT) as batch_parent_id, COUNT(*) as aggregate', [(string) $parentId]);

            $batch = $batch === null ? $count : $batch->unionAll($count);
        }

        $rows = $batch->get();

        /** @var Collection<int|string, int> $counts */
        $counts = new Collection;
        /** @var Collection<int|string, bool> $truncated */
        $truncated = new Collection;

        foreach ($rows as $row) {
            $attributes = (array) $row;
            $key = (string) ($attributes['batch_parent_id'] ?? null);
            $aggregate = (int) ($attributes['aggregate'] ?? 0);
            $counts[$key] = min($aggregate, $cap);
            $truncated[$key] = $aggregate > $cap;
        }

        return new BatchCountResult($counts, $truncated);
    }

    /**
     * Run one count query per partition so each constraints closure receives
     * the correct partition value, then merge the per-partition results.
     *
     * @param  Builder  $query
     * @param  list<array|int|string>  $parents
     * @param  array<string, string>  $casts
     * @param  ?int  $scanLimit
     */
    private function countByPartition(
        Builder $query,
        string $groupBy,
        array $parents,
        ?string $parentKey,
        array $casts,
        Closure $partitionBy,
        ?int $cap,
        ?int $scanLimit,
        ?Closure $constraints,
        ?string $cacheKey,
        int|DateTimeInterface|null $ttl,
        ?string $cacheContext,
    ): BatchCountResult {
        $partitionGroups = [];

        foreach ($parents as $index => $parent) {
            $partition = ($partitionBy)($parent);
            $partitionGroups[$partition][] = $index;
        }

        $mergedCounts = new Collection;
        $mergedTruncated = new Collection;

        foreach ($partitionGroups as $partition => $indices) {
            $partitionParentIds = [];
            foreach ($indices as $index) {
                $parent = $parents[$index];
                $rawKey = is_array($parent) ? ($parent[$parentKey ?? $groupBy] ?? null) : $parent;
                $cast = $casts[$parentKey ?? $groupBy] ?? null;
                $key = $this->castParentKey($rawKey, $cast);
                if ($key !== null) {
                    $partitionParentIds[] = $key;
                }
            }

            $partitionParentIds = array_values(array_unique($partitionParentIds, SORT_REGULAR));

            if ($partitionParentIds === []) {
                continue;
            }

            $partitionQuery = clone $query;
            $partitionQuery->whereIn($groupBy, $partitionParentIds);

            $partitionQuery = $this->applyConstraints(
                $partitionQuery,
                $constraints,
                qualifiedGroupBy: $groupBy,
                partition: $partition,
                scanLimit: $scanLimit,
            );

            $partitionResult = $this->fetchCounts($partitionQuery, $groupBy, $cap, $partitionParentIds);

            foreach ($partitionResult->counts() as $key => $value) {
                $mergedCounts->put($key, $value);
            }
            foreach ($partitionResult->truncated() as $key => $value) {
                $mergedTruncated->put($key, $value);
            }
        }

        return new BatchCountResult($mergedCounts, $mergedTruncated);
    }

    /**
     * Count related rows per parent using a derived parent table and a
     * correlated bounded subquery, so constraints can reference per-parent
     * columns through the parent table alias.
     *
     * @param  Builder  $query
     * @param  list<array|int|string>  $parents
     * @param  array<string, string>  $casts
     * @param  string  $parentTableAlias
     * @param  Builder  $parentTableQuery
     */
    /**
     * Count related rows per parent using per-parent bounded subqueries with
     * UNION ALL. The parent table alias is forwarded to constraints closures
     * so they can reference per-parent columns in their own SQL construction.
     *
     * @param  Builder  $query
     * @param  list<array|int|string>  $parents
     * @param  array<string, string>  $casts
     * @param  string  $parentTableAlias
     */
    private function countWithParentTable(
        Builder $query,
        string $groupBy,
        array $parents,
        ?string $parentKey,
        array $casts,
        ?Closure $partitionBy,
        ?int $cap,
        ?int $scanLimit,
        ?Closure $constraints,
        ?string $cacheKey,
        int|DateTimeInterface|null $ttl,
        ?string $cacheContext,
        string $parentTableAlias,
        Builder $parentTableQuery,
    ): BatchCountResult {
        $connection = $query->getModel()->getConnection();
        $parentKeyColumn = $parentKey ?? $groupBy;

        $batch = null;

        foreach ($parents as $parent) {
            $rawKey = is_array($parent) ? ($parent[$parentKeyColumn] ?? null) : $parent;
            $cast = $casts[$parentKeyColumn] ?? null;
            $key = $this->castParentKey($rawKey, $cast);
            if ($key === null) {
                continue;
            }

            $builder = $connection->query();

            $boundedRows = (clone $query)
                ->reorder()
                ->where($groupBy, $key)
                ->selectRaw('1')
                ->limit($scanLimit ?? ($cap ?? PHP_INT_MAX));

            // Apply constraints with the parent table alias so closures can
            // reference per-parent columns (e.g. $alias.last_viewed_message_id).
            if ($constraints !== null) {
                $boundedRows = $this->applyConstraints(
                    $boundedRows,
                    $constraints,
                    qualifiedGroupBy: $parentTableAlias,
                    partition: '',
                    scanLimit: $scanLimit,
                );
            }

            $count = $builder
                ->fromSub($boundedRows->toBase(), 'capped_rows')
                ->selectRaw('CAST(? AS TEXT) as batch_parent_id, COUNT(*) as aggregate', [(string) $key]);

            $batch = $batch === null ? $count : $batch->unionAll($count);
        }

        if ($batch === null) {
            return BatchCountResult::empty();
        }

        $rows = $batch->get();

        /** @var Collection<int|string, int> $counts */
        $counts = new Collection;
        /** @var Collection<int|string, bool> $truncated */
        $truncated = new Collection;

        foreach ($rows as $row) {
            $attributes = (array) $row;
            $key = (string) ($attributes['batch_parent_id'] ?? null);
            $aggregate = (int) ($attributes['aggregate'] ?? 0);
            $counts[$key] = $cap !== null ? min($aggregate, $cap) : $aggregate;
            $truncated[$key] = $cap !== null && $aggregate > $cap;
        }

        return new BatchCountResult($counts, $truncated);
    }

    /**
     * Cast a parent key value according to a cast type.
     *
     * Supported casts: `int`, `integer`, `string`, `ulid`. Unknown casts pass
     * the value through unchanged.
     */
    private function castParentKey(mixed $value, ?string $cast): mixed
    {
        if ($value === null || $cast === null) {
            return $value;
        }

        return match (mb_strtolower($cast)) {
            'int', 'integer' => (int) $value,
            'string' => (string) $value,
            'ulid' => (string) $value,
            default => $value,
        };
    }
}
