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
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @param  list<int|string>  $parentIds
     * @param  (Closure(Builder<TModel>): (Builder<TModel>|void))|null  $constraints
     */
    public function count(
        Builder $query,
        string $groupBy,
        array $parentIds,
        ?int $cap = 100,
        ?Closure $constraints = null,
        ?string $cacheKey = null,
        int|DateTimeInterface|null $ttl = null,
        ?string $cacheContext = null,
    ): BatchCountResult {
        if ($cap !== null && $cap < 0) {
            throw new InvalidArgumentException('$countCap must be null or a non-negative integer.');
        }

        if ($parentIds === []) {
            return BatchCountResult::empty();
        }

        $query = clone $query;
        $query->whereIn($groupBy, array_values(array_unique($parentIds, SORT_REGULAR)));

        if ($constraints !== null) {
            $constrained = $constraints($query);

            if ($constrained instanceof Builder) {
                $query = $constrained;
            }
        }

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
        if ($cap < 0) {
            throw new InvalidArgumentException('$countCap must be null or a non-negative integer.');
        }

        if ($cap === 0) {
            return 0;
        }

        $boundedRows = (clone $query)->reorder()->selectRaw('1')->limit($cap);

        return (int) $query->getModel()->getConnection()->query()
            ->fromSub($boundedRows->toBase(), 'capped_rows')
            ->count();
    }

    /**
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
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
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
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
}
