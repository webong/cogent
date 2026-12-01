<?php

declare(strict_types=1);

namespace Webong\Cogent\Attributes;

use Attribute;

/**
 * Declare the relation counts a resource renders. Each one is written to
 * {snake(relation)}_count, which is what {@see \Illuminate\Http\Resources\ConditionallyLoadsAttributes::whenCounted()} reads.
 *
 * Plain relation names:
 *
 *     #[Counts('comments', 'likes')]
 *
 * Per-relation config with a cap and truncation flag:
 *
 *     #[Counts(['comments' => ['cap' => 100, 'truncated' => 'counts_truncated']])]
 *
 * Both forms can be combined across repeatable attributes.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::IS_REPEATABLE)]
final class Counts
{
    /**
     * @var array<string, array{cap?: int, truncated?: string}>
     */
    public readonly array $relations;

    /**
     * @param  string|array{cap?: int, truncated?: string}|list<string|array{cap?: int, truncated?: string}>  ...$relations
     */
    public function __construct(string|array ...$relations)
    {
        $relationsMap = [];

        foreach ($relations as $relation) {
            if (is_string($relation)) {
                $relationsMap[$relation] = [];

                continue;
            }

            foreach ($relation as $name => $config) {
                if (is_int($name)) {
                    // Shorthand: #[Counts(['comments'])] — plain relation name inside an array.
                    $relationsMap[$config] = [];

                    continue;
                }

                $relationsMap[$name] = $config;
            }
        }

        $this->relations = $relationsMap;
    }
}
