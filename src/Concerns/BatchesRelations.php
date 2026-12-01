<?php

declare(strict_types=1);

namespace Webong\Cogent\Concerns;

use Closure;
use DateTimeInterface;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOneOrMany;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Webong\Cogent\Contracts\ParentCounts;
use Webong\Cogent\Support\BatchCountResult;
use Webong\Cogent\Support\EloquentBatchCounter;

/**
 * Batch-loads counts onto every model in the collection with a single grouped query.
 *
 * @template TModel of Model
 *
 * @mixin \Illuminate\Database\Eloquent\Collection<int, TModel>
 */
trait BatchesRelations
{
    /**
     * Batch-load {snake(relation)}_count onto models with one grouped query (same constraints as the relation).
     *
     * Uses {@see Relation::noConstraints()} and {@see Relation::addEagerConstraints()} like eager loading,
     * instead of per-row correlated subselects from {@see \Illuminate\Database\Eloquent\Builder::withCount()}.
     *
     * Supports {@see HasOneOrMany} (including {@see \Illuminate\Database\Eloquent\Relations\MorphOneOrMany}).
     *
     * @return $this
     */
    public function batchCount(string $relationship): static
    {
        if ($this->isEmpty()) {
            return $this;
        }

        $first = $this->first();

        $attribute = Str::snake($relationship).'_count';

        /** @var Collection<int|string, int|string> $counts */
        $counts = Relation::noConstraints(function () use ($first, $relationship): Collection {
            /** @var Relation<Model, Model, mixed> $relation */
            $relation = $first->{$relationship}();

            if (! $relation instanceof HasOneOrMany) {
                throw new InvalidArgumentException(
                    sprintf('Relationship [%s] must be a has-one-or-many style relation.', $relationship),
                );
            }

            $relation->addEagerConstraints($this->all());

            $related = $relation->getRelated();
            $qualifiedForeignKey = $related->qualifyColumn($relation->getForeignKeyName());

            return $relation->getQuery()
                ->selectRaw($qualifiedForeignKey.' as batch_parent_id, COUNT(*) as aggregate')
                ->groupBy($qualifiedForeignKey)
                ->pluck('aggregate', 'batch_parent_id');
        });

        foreach ($this as $model) {
            $key = $model->getKey();
            $model->setAttribute(
                $attribute,
                (int) ($counts[$key] ?? $counts[(string) $key] ?? 0),
            );
        }

        return $this;
    }

    /**
     * Batch-load a count from any query onto every model, grouped by a column.
     *
     * Pass a cap to clamp the value, and truncatedAttribute to record which counts
     * were clamped so a UI can show "100+".
     *
     * Parent rows may be passed instead of IDs via `$parents`. When rows are used,
     * `$parentKey` names the column inside each row, `$casts` applies per-column
     * casts to the extracted key, and `$partitionBy` splits parents into partition
     * groups that are forwarded to the constraints closure.
     *
     * @template TRelatedModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TRelatedModel>  $query
     * @param  (Closure(Builder<TRelatedModel>): (Builder<TRelatedModel>|void))|(Closure(Builder<TRelatedModel>, string, int|string, ?int): (Builder<TRelatedModel>|void))|null  $constraints
     */
    public function batchAggregateCount(
        string $attribute,
        Builder $query,
        string $groupBy,
        ?int $cap = 100,
        ?Closure $constraints = null,
        ?string $truncatedAttribute = null,
        ?string $parentKey = null,
        ?string $cacheKey = null,
        int|DateTimeInterface|null $ttl = null,
        ?string $cacheContext = null,
        // Parent-row / cast / partition support (issue #12)
        ?array $parents = null,
        array $casts = [],
        ?Closure $partitionBy = null,
    ): BatchCountResult {
        if ($cap !== null && $cap < 0) {
            throw new InvalidArgumentException('$countCap must be null or a non-negative integer.');
        }

        // scanLimit is what the counter actually scans per parent (cap + 1 for
        // capped counts), forwarded to constraints closures so they can set
        // their own row bound to match. null / PHP_INT_MAX pass through.
        $scanLimit = $cap === null ? null : ($cap === PHP_INT_MAX ? PHP_INT_MAX : $cap + 1);

        if ($this->isEmpty()) {
            return BatchCountResult::empty();
        }

        if (($cacheKey === null) !== ($ttl === null)) {
            throw new InvalidArgumentException('Both $cacheKey and $ttl must be provided to cache aggregate counts.');
        }

        if ($cacheContext !== null && $cacheKey === null) {
            throw new InvalidArgumentException('$cacheContext can only be used when aggregate count caching is enabled.');
        }

        /** @var Model $first */
        $first = $this->first();

        $parentKey ??= $first->getKeyName();

        // Resolve the per-model parent key. When $parents is supplied (rows or IDs)
        // use it; otherwise fall back to the model's own attribute. Casts are
        // applied per the $casts map so keys match what the counter stores.
        $modelKeys = [];
        foreach ($this as $index => $model) {
            $rawKey = $parents[$index] ?? $model->getAttribute($parentKey);

            if (is_array($rawKey)) {
                $rawKey = $rawKey[$parentKey] ?? null;
            }

            $modelKeys[$index] = $this->castParentKey($rawKey, $casts[$parentKey] ?? null);
        }

        // Unique non-null keys for the counter query.
        $ids = array_values(array_unique(array_filter($modelKeys, fn ($key) => $key !== null), SORT_REGULAR));

        if ($ids === []) {
            $result = BatchCountResult::empty();
            $this->applyBatchCountResult($attribute, $result, $cap, $modelKeys, $truncatedAttribute);

            return $result;
        }

        $qualifiedGroupBy = $query->getModel()->qualifyColumn($groupBy);

        // When parent rows are provided, build a derived parent table so
        // constraints can reference per-parent columns (issue #14). The parent
        // table alias is passed to constraints instead of $qualifiedGroupBy.
        $parentTableAlias = null;
        $parentTableQuery = null;
        $constraintsParentAlias = $qualifiedGroupBy;

        if ($parents !== null) {
            $parentTableAlias = 'batch_parents';
            $constraintsParentAlias = $parentTableAlias;

            $parentKeyColumn = $parentKey;
            $parentTableQuery = null;

            foreach ($parents as $parent) {
                $rawKey = is_array($parent) ? ($parent[$parentKey] ?? null) : $parent;
                $cast = $casts[$parentKey] ?? null;
                $key = $this->castParentKey($rawKey, $cast);

                if ($key === null) {
                    continue;
                }

                // Build a single-row subquery selecting the parent key value.
                $rowQuery = $query->getModel()->newQuery()
                    ->selectRaw('? as batch_parent_key', [(string) $key]);

                $parentTableQuery = $parentTableQuery === null
                    ? $rowQuery
                    : $parentTableQuery->unionAll($rowQuery);
            }
        }

        $constraintsWithPartition = $constraints !== null && $partitionBy !== null
            ? static function (Builder $query) use ($constraints, $constraintsParentAlias, $scanLimit): void {
                // The partition is resolved per-parent in the caller; here we
                // pass a placeholder that the per-partition call overrides.
                $constraints($query, $constraintsParentAlias, '', $scanLimit);
            }
        : $constraints;

        if ($partitionBy !== null) {
            // Group models by partition and run one count query per partition so
            // each constraints closure receives the correct partition value.
            $partitionGroups = [];
            foreach ($this as $index => $model) {
                $row = $parents[$index] ?? [];
                $partition = is_array($row) ? ($partitionBy)($row) : '';
                $partitionGroups[$partition][] = $index;
            }

            $mergedCounts = new Collection;
            $mergedTruncated = new Collection;

            foreach ($partitionGroups as $partition => $indices) {
                $partitionKeys = array_filter(
                    array_intersect_key($modelKeys, array_flip($indices)),
                    fn ($key) => $key !== null,
                );
                $partitionIds = array_values(array_unique($partitionKeys, SORT_REGULAR));

                if ($partitionIds === []) {
                    continue;
                }

                $partitionResult = Container::getInstance()->make(EloquentBatchCounter::class)->count(
                    query: $query,
                    groupBy: $qualifiedGroupBy,
                    parentIds: $partitionIds,
                    cap: $cap,
                    constraints: $constraints !== null
                        ? static function (Builder $q) use ($constraints, $constraintsParentAlias, $partition, $scanLimit): void {
                            $constraints($q, $constraintsParentAlias, $partition, $scanLimit);
                        }
                    : null,
                    cacheKey: $cacheKey,
                    ttl: $ttl,
                    cacheContext: $cacheContext,
                );

                foreach ($partitionResult->counts() as $key => $value) {
                    $mergedCounts->put($key, $value);
                }
                foreach ($partitionResult->truncated() as $key => $value) {
                    $mergedTruncated->put($key, $value);
                }
            }

            $result = new BatchCountResult($mergedCounts, $mergedTruncated);
        } elseif ($parentTableAlias !== null && $parentTableQuery !== null) {
            // Parent-row mode with derived table: joinLateral so constraints
            // can reference per-parent columns.
            $result = Container::getInstance()->make(EloquentBatchCounter::class)->count(
                query: $query,
                groupBy: $qualifiedGroupBy,
                parentIds: $ids,
                cap: $cap,
                constraints: $constraintsWithPartition,
                cacheKey: $cacheKey,
                ttl: $ttl,
                cacheContext: $cacheContext,
                parents: $parents,
                parentKey: $parentKey,
                casts: $casts,
                parentTableAlias: $parentTableAlias,
                parentTableQuery: $parentTableQuery,
            );
        } else {
            $result = Container::getInstance()->make(EloquentBatchCounter::class)->count(
                query: $query,
                groupBy: $qualifiedGroupBy,
                parentIds: $ids,
                cap: $cap,
                constraints: $constraintsWithPartition,
                cacheKey: $cacheKey,
                ttl: $ttl,
                cacheContext: $cacheContext,
            );
        }

        $this->applyBatchCountResult($attribute, $result, $cap, $modelKeys, $truncatedAttribute);

        return $result;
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

    protected function applyBatchCountResult(
        string $attribute,
        ParentCounts $result,
        ?int $cap,
        array $parentKeys,
        ?string $truncatedAttribute = null,
    ): void {
        foreach ($this as $index => $model) {
            /** @var Model $model */
            $key = $parentKeys[$index] ?? null;
            if ($key === null) {
                $model->setAttribute($attribute, 0);

                if ($cap !== null && $truncatedAttribute !== null) {
                    $this->mergeBatchCountTruncatedFlag($model, $truncatedAttribute, $attribute, false);
                }

                continue;
            }

            $model->setAttribute($attribute, $result->get($key));

            if ($cap !== null && $truncatedAttribute !== null) {
                $this->mergeBatchCountTruncatedFlag($model, $truncatedAttribute, $attribute, $result->isTruncated($key));
            }
        }
    }

    private function mergeBatchCountTruncatedFlag(Model $model, string $truncatedAttribute, string $field, bool $truncated): void
    {
        $existing = $model->getAttribute($truncatedAttribute);
        /** @var array<string, bool> $map */
        $map = is_array($existing) ? $existing : [];
        $map[$field] = $truncated;
        $model->setAttribute($truncatedAttribute, $map);
    }
}
