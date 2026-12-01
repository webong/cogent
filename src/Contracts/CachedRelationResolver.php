<?php

declare(strict_types=1);

namespace Webong\Cogent\Contracts;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * Resolve the related models for a batch of cache keys that missed.
 */
interface CachedRelationResolver
{
    /**
     * @param  Model  $parent  The parent model the relation is being resolved for.
     * @param  Builder  $query  Base query for the related model, already constrained to the relation.
     * @param  list<mixed>  $localValues
     * @return Collection<array-key, mixed>
     */
    public function resolve(Model $parent, Builder $query, array $localValues): Collection;
}
