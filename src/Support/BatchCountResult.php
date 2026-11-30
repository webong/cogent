<?php

declare(strict_types=1);

namespace Webong\Cogent\Support;

use Illuminate\Support\Collection;
use Webong\Cogent\Contracts\ParentCounts;

final readonly class BatchCountResult implements ParentCounts
{
    /**
     * @param  Collection<int|string, int>  $counts
     * @param  Collection<int|string, bool>  $truncated
     */
    public function __construct(
        private Collection $counts,
        private Collection $truncated,
    ) {
    }

    public static function empty(): self
    {
        return new self(new Collection, new Collection);
    }

    /**
     * Get the aggregate count for a parent key.
     *
     * @inheritDoc
     */
    public function get(int|string $key): int
    {
        return (int) ($this->counts->get((string) $key) ?? $this->counts->get($key) ?? 0);
    }

    /**
     * Get the aggregate count for a parent key.
     *
     * Kept as an alias of {@see get()} for backwards compatibility.
     */
    public function countFor(int|string $key): int
    {
        return $this->get($key);
    }

    /**
     * @inheritDoc
     */
    public function isTruncated(int|string $key): bool
    {
        return (bool) ($this->truncated->get((string) $key) ?? $this->truncated->get($key) ?? false);
    }

    /**
     * @return Collection<int|string, int>
     */
    public function counts(): Collection
    {
        return $this->counts;
    }

    /**
     * @return Collection<int|string, bool>
     */
    public function truncated(): Collection
    {
        return $this->truncated;
    }
}
