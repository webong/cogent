<?php

declare(strict_types=1);

namespace Webong\Cogent\Support;

use Closure;
use DateTimeInterface;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;

final class EloquentBatchCounter
{
    /**
     * Alias of the one-row parent table that constraints receive in parent-row mode.
     */
    public const PARENT_ALIAS = 'batch_parents';

    private const PARENT_ROW_BATCH_SIZE = 500;

    /**
     * Casts accepted for parent-row columns, mapped to SQL types.
     */
    private const PARENT_ROW_CASTS = [
        'bigint' => 'bigint',
        'bool' => 'boolean',
        'boolean' => 'boolean',
        'int' => 'integer',
        'integer' => 'integer',
        'string' => 'text',
        'text' => 'text',
        'timestamp' => 'timestamp',
        'timestamptz' => 'timestamptz',
        'ulid' => 'char(26)',
        'uuid' => 'uuid',
        'varchar' => 'varchar',
    ];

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
     * @return self A fresh counter, so concurrent for() chains never share state.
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
     * @param  list<array<string, mixed>>|list<int|string>|null  $parents  Parent IDs, or one row per parent. With rows, constraints receive
     *                                                                   `batch_parents` as the parent alias and can read every row column through it.
     * @param  string|null  $parentTableAlias  Deprecated and ignored: parent rows always use the `batch_parents` alias.
     * @param  Builder|null  $parentTableQuery  Deprecated and ignored: the parent table is built from `$parents`.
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

        if ($parentIds === [] && $parents !== null && $this->containsParentRows($parents)) {
            $this->forParents = null;
            $this->forParentKey = '';
            $this->forCasts = [];
            $this->forPartitionBy = null;

            return $this->countParentRows(
                $query,
                $groupBy,
                $parents,
                $parentKey ?? $groupBy,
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

        // Closures ignore surplus arguments, so one call serves every arity.
        $constrained = $constraints($query, $qualifiedGroupBy, $partition, $scanLimit);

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
     * @param  list<array<mixed>|int|string>  $parents
     */
    private function containsParentRows(array $parents): bool
    {
        foreach ($parents as $parent) {
            return is_array($parent);
        }

        return false;
    }

    /**
     * Count related rows per parent row, exposing each row's columns to the
     * constraints closure through the `batch_parents` alias.
     *
     * Every parent becomes one `UNION ALL` branch whose bounded subquery
     * cross-joins a one-row derived table holding that parent's columns, so
     * constraints can compare against per-parent values (read cursors,
     * thresholds) without `LATERAL` support. Rows are grouped by partition
     * and counted with one query per partition and chunk.
     *
     * @param  list<array<array-key, mixed>|int|string>  $parents  Validated here: rows and IDs must not be mixed.
     * @param  array<string, string>  $casts
     */
    private function countParentRows(
        Builder $query,
        string $groupBy,
        array $parents,
        string $parentKey,
        array $casts,
        ?Closure $partitionBy,
        ?int $cap,
        ?int $scanLimit,
        ?Closure $constraints,
        ?string $cacheKey,
        int|DateTimeInterface|null $ttl,
        ?string $cacheContext,
    ): BatchCountResult {
        $rowsByKey = [];

        foreach ($parents as $parent) {
            if (! is_array($parent)) {
                throw new InvalidArgumentException('Parent rows and parent IDs cannot be mixed.');
            }

            $key = $this->castParentKey($parent[$parentKey] ?? null, $casts[$parentKey] ?? null);

            if ($key !== null) {
                $rowsByKey[(string) $key] ??= [$key, $parent];
            }
        }

        $partitions = [];

        foreach ($rowsByKey as [$key, $row]) {
            $partition = $partitionBy !== null ? $partitionBy($row) : '';
            $partitions[$partition][] = [$key, $row];
        }

        /** @var Collection<int|string, int> $counts */
        $counts = new Collection;
        /** @var Collection<int|string, bool> $truncated */
        $truncated = new Collection;

        foreach ($partitions as $partition => $partitionRows) {
            foreach (array_chunk($partitionRows, self::PARENT_ROW_BATCH_SIZE) as $chunk) {
                $batch = $this->parentRowBatch($query, $groupBy, $chunk, $casts, $partition, $scanLimit, $constraints);

                $rows = $cacheKey !== null && $ttl !== null
                    ? Cache::remember(
                        'cogent:batch-aggregate:'.$cacheKey.':'.hash('sha256', serialize([
                            'sql' => $batch->toSql(),
                            'bindings' => $batch->getBindings(),
                            'cap' => $cap,
                            'context' => $cacheContext,
                        ])),
                        $ttl,
                        static fn (): array => $batch->get()->map(static fn (object $row): array => (array) $row)->all(),
                    )
                    : $batch->get()->map(static fn (object $row): array => (array) $row)->all();

                foreach ($rows as $row) {
                    $key = (string) $row['batch_parent_id'];
                    $aggregate = (int) $row['aggregate'];
                    $counts[$key] = $cap !== null ? min($aggregate, $cap) : $aggregate;
                    $truncated[$key] = $cap !== null && $aggregate > $cap;
                }
            }
        }

        return new BatchCountResult($counts, $truncated);
    }

    /**
     * @param  list<array{0: int|string, 1: array<array-key, mixed>}>  $chunk
     * @param  array<string, string>  $casts
     */
    private function parentRowBatch(
        Builder $query,
        string $groupBy,
        array $chunk,
        array $casts,
        int|string $partition,
        ?int $scanLimit,
        ?Closure $constraints,
    ): QueryBuilder {
        $connection = $query->getModel()->getConnection();
        $batch = null;

        foreach ($chunk as [$key, $row]) {
            $matches = (clone $query)
                ->reorder()
                ->crossJoinSub($this->parentRowQuery($connection, $row, $casts), self::PARENT_ALIAS)
                ->where($groupBy, $key)
                ->selectRaw('1');

            $matches = $this->applyConstraints($matches, $constraints, self::PARENT_ALIAS, $partition, $scanLimit);

            if ($scanLimit !== null) {
                $matches->limit($scanLimit);
            }

            $count = $connection->query()
                ->fromSub($matches->toBase(), 'capped_rows')
                ->selectRaw('CAST(? AS TEXT) as batch_parent_id, COUNT(*) as aggregate', [(string) $key]);

            $batch = $batch === null ? $count : $batch->unionAll($count);
        }

        return $batch;
    }

    /**
     * Build a one-row query selecting a parent row's columns, typed by `$casts`.
     *
     * @param  array<array-key, mixed>  $row  Keys are validated as SQL identifiers below.
     * @param  array<string, string>  $casts
     */
    private function parentRowQuery(Connection $connection, array $row, array $casts): QueryBuilder
    {
        $query = $connection->query();
        $grammar = $query->getGrammar();
        $columns = [];

        foreach ($casts as $column => $cast) {
            if (! array_key_exists($column, $row)) {
                throw new InvalidArgumentException("Cast provided for unknown parent column: {$column}");
            }
        }

        foreach ($row as $column => $value) {
            if (! is_string($column) || preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $column) !== 1) {
                throw new InvalidArgumentException('Invalid parent row column: '.$column);
            }

            $placeholder = '?';

            if (isset($casts[$column])) {
                $sqlType = self::PARENT_ROW_CASTS[mb_strtolower(mb_trim($casts[$column]))]
                    ?? throw new InvalidArgumentException("Invalid SQL cast for parent column {$column}: {$casts[$column]}");
                $placeholder = "CAST(? AS {$sqlType})";
            }

            $columns[] = $placeholder.' as '.$grammar->wrap($column);
        }

        return $query->selectRaw(implode(', ', $columns), array_values($row));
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
